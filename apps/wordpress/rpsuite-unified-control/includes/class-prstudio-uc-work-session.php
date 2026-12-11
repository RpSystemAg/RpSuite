<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/**
 * RpSuite 2.0.0 ephemeral work state.
 *
 * Each active objective owns an isolated work record and an isolated rollback
 * container. ACTIVE_OPTION is only a pointer to the foreground work; it is not
 * the storage location for the work itself. This prevents unrelated chats or
 * objectives from overwriting each other's checkpoints or rollback material.
 */
final class PRSTUDIO_UC_Work_Session {
    public const RANK_MATH_REDIRECT = 'legacy.direct.rank-math-redirect-upsert';
    private const ACTIVE_OPTION = 'prstudio_uc_active_work';
    private const WORKS_OPTION = 'prstudio_uc_active_works';
    private const PRECHANGE_MAX_BYTES = 33554432; // 32 MiB per work.
    private const PRECHANGE_MAX_AGE = 7200;
    private const COMPLETION_RECEIPT_TTL = 7200;
    private const COMPLETION_RECEIPT_AREA = 'work-completion';
    private const MAX_ACTIVE_STATE_BYTES = 524288; // per work.
    private const MAX_ACTIVE_STRING_BYTES = 16384;
    private const MAX_ACTIVE_WORKS = 16;

    private static int $lifecycle_mutex_depth=0;

    /** Serialize primary work-bound dispatch and administrative reconciliation.
     * The database connection releases this lock if PHP is interrupted.
     * A busy lock means an in-flight request, not an orphan to be discarded.
     */
    public static function with_lifecycle_mutex(callable $action) {
        if(self::$lifecycle_mutex_depth>0)return $action();
        global $wpdb;
        if(!is_object($wpdb)||!defined('DB_NAME')||!method_exists($wpdb,'get_var'))
            return new WP_Error('prstudio_work_lifecycle_unavailable','Work lifecycle mutex unavailable.',array('status'=>503,'executed'=>false,'mutated'=>false));
        $name='rpsuite-work-'.substr(hash('sha256',DB_NAME.'|'.$wpdb->prefix),0,40);
        if('1'!==(string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$name)))
            return new WP_Error('prstudio_work_lifecycle_busy','A work-bound request is still in flight.',array('status'=>409,'executed'=>false,'mutated'=>false,'retryable'=>true));
        self::$lifecycle_mutex_depth++;
        try{
            foreach(array(self::WORKS_OPTION,self::ACTIVE_OPTION,'alloptions','notoptions') as $key)wp_cache_delete($key,'options');
            return $action();
        }finally{
            self::$lifecycle_mutex_depth--;
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));
        }
    }

    public static function root(): string { return PRSTUDIO_UC_Storage::root(); }
    public static function backup_root(): string { return PRSTUDIO_UC_Storage::root(); }
    public static function cache_root(): string { return PRSTUDIO_UC_Storage::root(); }
    private static function id(): string { return 'work_' . gmdate( 'Ymd_His' ) . '_' . substr( hash( 'sha256', wp_generate_uuid4() ), 0, 12 ); }
    private static function objective_fingerprint( string $objective ): string { $objective=trim(preg_replace('/\\s+/u',' ',strtolower($objective))); if(function_exists('remove_accents'))$objective=remove_accents($objective); return ''===$objective?'':hash('sha256',$objective); }
    private static function clean_id( string $work_id ): string { return sanitize_file_name(trim($work_id)); }
    private static function prechange_path( string $work_id = '' ): string {
        $work_id=self::clean_id($work_id);
        if(''===$work_id)$work_id='unbound';
        return PRSTUDIO_UC_Storage::root() . '/work/' . $work_id . '/prechange.json';
    }

    private static function write_json_atomic( string $path, array $payload ): bool {
        $json=wp_json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE); if(!is_string($json)||strlen($json)>self::PRECHANGE_MAX_BYTES)return false;
        $dir=dirname($path); if(!is_dir($dir)&&!wp_mkdir_p($dir))return false;
        $tmp=$path.'.tmp-'.substr(hash('sha256',wp_generate_uuid4()),0,8); if(false===@file_put_contents($tmp,$json,LOCK_EX))return false; @chmod($tmp,0600); if(@rename($tmp,$path))return true; @unlink($tmp); return false;
    }
    private static function read_prechange( string $work_id ): array {
        $work_id=self::clean_id($work_id);$p=self::prechange_path($work_id); if(!is_readable($p))return array('version'=>2,'work_id'=>$work_id,'created_gmt'=>gmdate('c'),'files'=>array());
        $raw=(string)@file_get_contents($p);$x=json_decode($raw,true);
        if(!is_array($x)||!hash_equals((string)($x['work_id']??''),$work_id))return array('version'=>2,'work_id'=>$work_id,'created_gmt'=>gmdate('c'),'files'=>array());
        return$x;
    }
    private static function delete_prechange( string $work_id = '' ): bool { $p=self::prechange_path($work_id); $ok=!is_file($p)||@unlink($p); $dir=dirname($p); if($ok&&is_dir($dir))@rmdir($dir); return $ok; }
    private static function bound_active_value( $value, int $depth = 0 ) {
        if ( $depth > 8 ) { return '[DEPTH_LIMIT]'; }
        if ( is_string( $value ) ) { return strlen($value) > self::MAX_ACTIVE_STRING_BYTES ? substr($value,0,self::MAX_ACTIVE_STRING_BYTES) . '[TRUNCATED]' : $value; }
        if ( is_object( $value ) ) { $value = get_object_vars($value); }
        if ( ! is_array( $value ) ) { return $value; }
        $out=array(); $count=0;
        foreach ( $value as $key=>$item ) { if($count++>=128)break; $out[$key]=self::bound_active_value($item,$depth+1); }
        return $out;
    }
    private static function all_works(): array {
        $all=get_option(self::WORKS_OPTION,array()); if(!is_array($all))$all=array();
        // One-time compatibility migration from the old single-work option.
        $legacy=get_option(self::ACTIVE_OPTION,'');
        if(is_array($legacy)&&!empty($legacy['work_id'])){
            $id=self::clean_id((string)$legacy['work_id']); if(''!==$id&&!isset($all[$id]))$all[$id]=$legacy;
            update_option(self::WORKS_OPTION,$all,false); update_option(self::ACTIVE_OPTION,$id,false);
        }
        return $all;
    }
    private static function compact_work( array $work ): array {
        $work['updated_gmt']=gmdate('c');$work=self::bound_active_value($work);
        $json=wp_json_encode($work,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        if(!is_string($json)||strlen($json)>self::MAX_ACTIVE_STATE_BYTES){
            foreach(array('step_journal','changes') as $section){if(!isset($work[$section])||!is_array($work[$section]))continue;foreach($work[$section] as $key=>$row){if(is_array($row)){$row['details']=array('truncated'=>true,'reason'=>'active_state_byte_cap');$work[$section][$key]=$row;}}}
            if(isset($work['plan'])&&is_array($work['plan']))foreach($work['plan'] as $i=>$row){if(is_array($row))unset($work['plan'][$i]['command']);}
            $json=wp_json_encode($work,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        }
        if(!is_string($json)||strlen($json)>self::MAX_ACTIVE_STATE_BYTES){$work=array_intersect_key($work,array_flip(array('work_id','_owner_hash','description','objective','objective_fingerprint','scope','status','started_gmt','updated_gmt','captured_files','changes','completion_contract','checkpoint','anti_crash','storage_policy','finalization_gate','recovery_required','automatic_rollback','effect_may_have_occurred','state_compacted','history_incomplete','prior_effects_verified')));$work['state_compacted']=true;}
        return $work;
    }
    private static function save( array $work, bool $activate = true ): void {
        $id=self::clean_id((string)($work['work_id']??''));if(''===$id)return;$work['work_id']=$id;$work=self::compact_work($work);$all=self::all_works();$all[$id]=$work;
        // Never evict a live work handle to make room for a different objective.
        update_option(self::WORKS_OPTION,$all,false);
        if((self::all_works()[$id]??null)!==$work)throw new RuntimeException('prstudio_work_checkpoint_not_persisted');
        if($activate)update_option(self::ACTIVE_OPTION,$id,false);
    }
    private static function remove_work( string $work_id ): void {
        $work_id=self::clean_id($work_id);$all=self::all_works();unset($all[$work_id]);if($all)update_option(self::WORKS_OPTION,$all,false);else delete_option(self::WORKS_OPTION);
        $active=get_option(self::ACTIVE_OPTION,'');if(is_array($active))$active=(string)($active['work_id']??'');if((string)$active===$work_id){$next='';foreach($all as $id=>$row){if('active'===(string)($row['status']??'')){$next=(string)$id;break;}}if(''!==$next)update_option(self::ACTIVE_OPTION,$next,false);else delete_option(self::ACTIVE_OPTION);}
    }
    private static function rollback_work( array $work ): array {
        $wid=self::clean_id((string)($work['work_id']??''));if(''===$wid)return array('restored'=>0,'failed'=>0,'available'=>false);$c=self::read_prechange($wid);$restored=0;$failed=0;$files=(array)($c['files']??array());
        foreach($files as $entry){$meta=is_array($entry)?($entry['meta']??null):null;if(!is_array($meta)||empty($meta['path']))continue;$absolute=wp_normalize_path(trailingslashit(ABSPATH).ltrim((string)$meta['path'],'/'));
            if(!empty($meta['existed'])){$data=base64_decode((string)($entry['data_b64']??''),true);if(false===$data){$failed++;continue;}wp_mkdir_p(dirname($absolute));if(false===file_put_contents($absolute,$data,LOCK_EX)){$failed++;continue;}}elseif(is_file($absolute)&&!@unlink($absolute)){$failed++;continue;}$restored++;}
        if(0===$failed)self::delete_prechange($wid);return array('restored'=>$restored,'failed'=>$failed,'available'=>!empty($files),'work_id'=>$wid);
    }

    public static function active(): array {
        $all=self::all_works();$id=get_option(self::ACTIVE_OPTION,'');if(is_array($id))$id=(string)($id['work_id']??'');$id=self::clean_id((string)$id);if(''!==$id&&isset($all[$id])&&is_array($all[$id])&&'active'===($all[$id]['status']??''))return$all[$id];
        foreach($all as $wid=>$work){if(is_array($work)&&'active'===(string)($work['status']??'')){update_option(self::ACTIVE_OPTION,(string)$wid,false);return$work;}}return array();
    }
    public static function get( string $work_id ): array { $work_id=self::clean_id($work_id);if(''===$work_id)return array();$all=self::all_works();return is_array($all[$work_id]??null)?$all[$work_id]:array(); }
    public static function resolve( string $work_id = '' ): array { return ''!==trim($work_id)?self::get($work_id):self::active(); }
    public static function activate( string $work_id ): array { $w=self::get($work_id);if(!$w||'active'!==(string)($w['status']??''))return array();update_option(self::ACTIVE_OPTION,self::clean_id($work_id),false);return$w; }

    public static function begin( array $args ): array {
        $current=self::active(); if($current&&'active'===($current['status']??'')&&empty($args['force']))return$current;
        if(count(self::all_works())>=self::MAX_ACTIVE_WORKS)throw new RuntimeException('prstudio_active_work_capacity');
        $id=self::id();$scope=array_values(array_unique(array_filter(array_map('sanitize_key',(array)($args['scope']??array('wordpress'))))));$objective=sanitize_text_field((string)($args['objective']??$args['description']??''));
        $work=array(
            'work_id'=>$id,'description'=>sanitize_text_field((string)($args['description']??'Lavoro MCP')),
            'objective'=>$objective,'objective_fingerprint'=>self::objective_fingerprint($objective),'scope'=>$scope?:array('wordpress'),
            'target_sha256'=>preg_replace('/[^a-f0-9]/','',strtolower((string)($args['target_sha256']??''))),
            'status'=>'active','started_gmt'=>gmdate('c'),'updated_gmt'=>gmdate('c'),'captured_files'=>array(),'changes'=>array(),
            'anti_crash'=>array('status'=>'pending','evidence'=>array()),'storage_policy'=>'ephemeral_wp_per_work_prechange_v2',
            'automatic_rollback'=>false,'recovery_required'=>false,
            'finalization_gate'=>array('state'=>'idle','ready'=>false,'expected_files'=>0,'verified_files'=>0,'files'=>array()),
        );
        if (!empty($args['_owner_hash'])) $work['_owner_hash'] = (string)$args['_owner_hash'];
        self::save($work,true);return$work;
    }
    private static function scopes_conflict( array $existing_scope, array $requested_scope ): bool {
        $clean=static function(array $scope): array {
            $out=array();
            foreach($scope as $item){$key=sanitize_key((string)$item);if(''!==$key)$out[$key]=true;}
            return array_keys($out);
        };
        $existing=$clean($existing_scope);$requested=$clean($requested_scope);
        if(!$existing||!$requested)return true;
        // Browser session state is isolated from persistent WordPress/WooCommerce state.
        // WordPress and WooCommerce intentionally share a conflict domain because
        // WooCommerce persists through WordPress tables/options/files.
        $persistent=static function(array $scope): bool {return in_array('wordpress',$scope,true)||in_array('woocommerce',$scope,true);};
        if($persistent($existing)&&$persistent($requested))return true;
        if(in_array('browser',$existing,true)&&in_array('browser',$requested,true))return true;
        foreach($existing as $item)if(in_array($item,$requested,true))return true;
        return false;
    }
    private static function checkpoint_outcome( array $entry ): string {
        $state=(string)($entry['state']??'');$details=(array)($entry['details']??array());
        if('verified'===$state)return empty($details['read_only'])?'verified_effect':'no_effect';
        if(!empty($details['read_only'])&&'completed'===$state)return 'no_effect';
        if(in_array($state,array('failed','cancelled','expired','technical_error','error','interrupted'),true)
            && false!==($details['terminal']??null) && false===($details['execution_observed']??null)
            && true!==($details['mutated']??null) && true!==($details['committed']??null))return 'no_effect';
        return 'uncertain';
    }

    /** A bounded journal must never erase the fact that an effect is unresolved. */
    private static function settled_effects( array $work ): ?array {
        if(!empty($work['state_compacted'])||!empty($work['history_incomplete']))return null;
        $prior_verified=!empty($work['prior_effects_verified']);
        foreach((array)($work['step_journal']??array()) as $entry){
            if(!is_array($entry))return null;
            $outcome=self::checkpoint_outcome($entry);
            if('uncertain'===$outcome)return null;
            if('verified_effect'===$outcome)$prior_verified=true;
        }
        return array('prior_effects_verified'=>$prior_verified);
    }

    private static function has_special_completion_gate( array $work, bool $include_changes=true ): bool {
        $gate=(array)($work['finalization_gate']??array());$contract=(array)($work['completion_contract']??array());
        return !empty($work['recovery_required'])||!empty($work['captured_files'])||($include_changes&&!empty($work['changes']))
            ||is_file(self::prechange_path((string)($work['work_id']??'')))||!empty($gate['files'])
            ||(int)($gate['expected_files']??0)>0||!empty($contract['visual_evidence_required'])
            ||'visual_change'===($contract['type']??'')||self::is_redirect_operation((string)($work['checkpoint']['last_details']['capability']??''));
    }

    private static function settled_failure( array $work ): ?array {
        if(self::has_special_completion_gate($work))return null;
        $checkpoint=(array)($work['checkpoint']??array());
        $last=array('state'=>$checkpoint['last_state']??'','details'=>$checkpoint['last_details']??array());
        if(!in_array($last['state'],array('failed','cancelled','expired','technical_error','error','interrupted'),true))return null;
        if('no_effect'!==self::checkpoint_outcome($last))return null;
        // Pending/uncertain earlier phases are not canceled by a later failure.
        $settled=self::settled_effects($work);
        if(null===$settled)return null;
        if(!empty($work['effect_may_have_occurred'])&&empty($settled['prior_effects_verified']))return null;
        return $settled;
    }

    private static function release_settled_failure( array $work ): array {
        $settled=self::settled_failure($work);
        if(null===$settled)return array();
        $id=(string)$work['work_id'];$owner=(string)($work['_owner_hash']??'');
        $work['status']='failed';$work['completed_gmt']=gmdate('c');
        $work['termination_reason']=!empty($settled['prior_effects_verified'])?'settled_partial_failure':'definitive_pre_execution_failure';
        $work['prior_effects_verified']=$settled['prior_effects_verified'];
        $args=array('_owner_hash'=>$owner,'_release_pending'=>true);
        $receipt=self::store_completion_receipt($work,$args);
        if(empty($receipt['receipt_saved']))return array();
        self::remove_work($id);
        if(self::get($id))return array();
        $receipt=self::store_completion_receipt($work,array('_owner_hash'=>$owner));
        $work['completion_receipt']=$receipt;$work['auto_reaped']=true;
        return $work;
    }

    /** Only persisted terminal evidence is sufficient for owner-independent release.
     * File, visual, redirect, compacted and uncertain work requires its own verifier.
     */
    private static function verified_terminal_ready(array $work): bool {
        if('active'!==($work['status']??'')||self::has_special_completion_gate($work,false)||empty($work['step_journal'])||null===self::settled_effects($work))return false;
        $last=(array)($work['checkpoint']??array());
        if('verified'!==($last['last_state']??'')&&!(('completed'===($last['last_state']??''))&&!empty($last['last_details']['read_only'])))return false;
        foreach((array)($work['plan']??array()) as $row){
            if(!is_array($row))return false;
            if('verified'===($row['status']??''))continue;
            if('read'===($row['requested_effect']??'')&&'completed'===($row['status']??''))continue;
            return false;
        }
        foreach((array)$work['step_journal'] as $entry){
            if(!empty($entry['details']['read_only']))continue;
            if('verified_effect'!==self::checkpoint_outcome($entry))return false;
        }
        return true;
    }

    /** A rendered proof is valid only for the exact persistent effects observed.
     * Readback metadata may change later; mutations, plans or contracts may not.
     */
    private static function visual_effect_fingerprint(array $work): string {
        $writes=array();
        foreach((array)($work['step_journal']??array()) as $key=>$entry)
            if(is_array($entry)&&empty($entry['details']['read_only']))$writes[$key]=$entry;
        $plan=array();
        foreach((array)($work['plan']??array()) as $row)
            if(is_array($row)&&'read'!==($row['requested_effect']??''))$plan[]=$row;
        $files=array();
        foreach((array)($work['finalization_gate']['files']??array()) as $key=>$row)
            if(is_array($row))$files[$key]=array('resource'=>$row['resource']??'','after_sha256'=>$row['after_sha256']??'');
        return hash('sha256',(string)wp_json_encode(array($writes,$plan,$files,$work['changes']??array(),
            $work['captured_files']??array(),$work['completion_contract']??array()),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    }

    private static function visual_effects_settled(array $work): bool {
        if(!empty($work['state_compacted'])||!empty($work['history_incomplete'])||!empty($work['recovery_required']))return false;
        $writes=0;$awaiting=0;$awaiting_step='';
        foreach((array)($work['step_journal']??array()) as $entry){
            if(!is_array($entry))return false;
            if(!empty($entry['details']['read_only']))continue;
            $writes++;
            if('verified_effect'===self::checkpoint_outcome($entry))continue;
            if('awaiting_verification'!==($entry['state']??'')||true!==($entry['details']['execution_observed']??null))return false;
            if(++$awaiting>1)return false;
            $awaiting_step=(string)($entry['step_id']??'');
        }
        if(!$writes)return false;
        foreach((array)($work['plan']??array()) as $row){
            if(!is_array($row))return false;
            if('read'===($row['requested_effect']??''))continue;
            if('verified'===($row['status']??''))continue;
            if('awaiting_verification'===($row['status']??'')&&$awaiting===1&&($row['id']??'')===$awaiting_step)continue;
            return false;
        }
        return true;
    }

    private static function visual_reconciliation_arguments(array $work): ?array {
        $contract=(array)($work['completion_contract']??array());
        if(empty($contract['visual_evidence_required'])&&'visual_change'!==($contract['type']??''))return null;
        $proof=(array)($work['visual_completion_proof']??array());
        if('active'!==($work['status']??'')||empty($proof['effect_fingerprint'])||!self::visual_effects_settled($work)
            ||!hash_equals($proof['effect_fingerprint'],self::visual_effect_fingerprint($work)))return null;
        $gate=(array)($work['finalization_gate']??array());
        if(!empty($work['captured_files'])&&empty($gate['files']))return null;
        if(!empty($gate['files'])||!empty($gate['expected_files'])){
            $verified=self::refresh_finalization_gate($work);
            if(empty($verified['ready']))return null;
            $registered=array_column((array)$verified['files'],'resource');
            foreach((array)($work['captured_files']??array()) as $file)
                if(!is_array($file)||!in_array(self::normalize_resource((string)($file['path']??'')),$registered,true))return null;
        }
        return array('work_id'=>(string)$work['work_id'],'postcondition_verified'=>true,'visual_evidence_verified'=>true,
            'connectivity_verified'=>true,'verified'=>true,'_owner_hash'=>(string)($work['_owner_hash']??''),
            'public_url'=>(string)($proof['public_url']??''),'public_expected_text'=>(string)($proof['public_expected_text']??''),
            'public_previous_text'=>(string)($proof['public_previous_text']??''));
    }

    /** Invoked by the MCP rendered-postcondition verifier, not by a client assertion. */
    public static function complete_verified_visual(string $id,string $owner_hash,array $witness) {
        $work=self::get($id);
        if(!$work||'active'!==($work['status']??'')||!self::matches_owner($work,$owner_hash))
            return new WP_Error('prstudio_work_missing','Active work not found.',array('status'=>404));
        if(!self::visual_effects_settled($work))
            return new WP_Error('prstudio_work_evidence_required','Other work effects still require reconciliation.',array('status'=>409,'work_id'=>$id));
        $proof=array('effect_fingerprint'=>self::visual_effect_fingerprint($work),'observed_gmt'=>gmdate('c'));
        foreach(array('public_url','public_expected_text','public_previous_text') as $key)
            $proof[$key]=substr((string)($witness[$key]??''),0,2048);
        $work['visual_completion_proof']=$proof;
        self::save($work,false);
        $args=self::visual_reconciliation_arguments(self::get($id));
        if(null===$args)return new WP_Error('prstudio_file_readback_required','Rendered proof persisted; remaining file/effect verification is required.',array('status'=>409,'work_id'=>$id));
        return self::finalize($args);
    }

    private static function reconcile_terminal_work(array $work): array {
        if(self::settled_failure($work))return self::release_settled_failure($work);
        $visual=self::visual_reconciliation_arguments($work);
        if(null!==$visual){
            $done=self::finalize($visual);
            return is_wp_error($done)?array():$done;
        }
        if(!self::verified_terminal_ready($work))return array();
        $done=self::finalize(array('work_id'=>(string)$work['work_id'],'postcondition_verified'=>true,
            'connectivity_verified'=>true,'verified'=>true,'_owner_hash'=>(string)($work['_owner_hash']??'')));
        return is_wp_error($done)?array():$done;
    }

    private static function recovery_revision(array $work): string {
        return hash('sha256',(string)wp_json_encode($work,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    }

    /** Administrator-only diagnostics; do not expose OAuth identities or rollback bytes. */
    public static function admin_recovery_rows(): array {
        if(!current_user_can('manage_options'))return array();
        $rows=array();
        foreach(self::all_works() as $work){
            if(!is_array($work)||'active'!==($work['status']??''))continue;
            $rows[]=array('work_id'=>(string)$work['work_id'],'scope'=>array_values((array)($work['scope']??array())),
                'updated_gmt'=>(string)($work['updated_gmt']??''),'last_state'=>(string)($work['checkpoint']['last_state']??'unknown'),
                'file_count'=>(int)($work['finalization_gate']['expected_files']??0),
                'gate_state'=>(string)($work['finalization_gate']['state']??'unknown'),
                'can_reconcile'=>null!==self::settled_failure($work)||self::verified_terminal_ready($work)||null!==self::visual_reconciliation_arguments($work),
                'revision'=>self::recovery_revision($work));
        }
        return $rows;
    }

    public static function admin_reconcile_work(string $work_id,string $revision) {
        if(!current_user_can('manage_options'))return new WP_Error('prstudio_work_admin_required','Administrator required.',array('status'=>403));
        return self::with_lifecycle_mutex(static function()use($work_id,$revision){
            $work=self::get($work_id);
            if(!$work||'active'!==($work['status']??''))return new WP_Error('prstudio_work_missing','Active work not found.',array('status'=>404));
            if(!hash_equals(self::recovery_revision($work),$revision))return new WP_Error('prstudio_work_revision_conflict','Work changed; inspect it again.',array('status'=>409));
            if(null===self::settled_failure($work)&&!self::verified_terminal_ready($work)&&null===self::visual_reconciliation_arguments($work))
                return new WP_Error('prstudio_work_evidence_required','Terminal proof is incomplete. Keep the work and rollback material.',array('status'=>409));
            $done=self::reconcile_terminal_work($work);
            if(!$done||self::get($work_id))return new WP_Error('prstudio_work_release_failed','Reconciliation did not release the work.',array('status'=>503));
            return array('ok'=>true,'work_id'=>$work_id,'status'=>(string)$done['status'],'work_released'=>true);
        });
    }

    public static function ensure_for_objective( string $objective, string $requested_work_id = '', array $scope = array('wordpress'), string $owner_hash = '' ) {
        $requested_work_id=self::clean_id($requested_work_id);
        if(''!==$requested_work_id){
            $r=self::get($requested_work_id);
            if($r&&'active'===(string)($r['status']??'')&&self::matches_owner($r,$owner_hash))return self::activate($requested_work_id);
            return new WP_Error('prstudio_work_id_invalid','Il work_id richiesto non identifica un lavoro attivo.',array('status'=>409,'work_id'=>$requested_work_id,'automatic_rollback'=>false));
        }
        $fp=self::objective_fingerprint($objective);$active_other=array();$requested_scope=array_values(array_unique(array_filter(array_map('sanitize_key',$scope))));
        foreach(self::all_works() as $wid=>$c){
            if(!is_array($c)||'active'!==(string)($c['status']??''))continue;
            if(self::$lifecycle_mutex_depth>0&&self::reconcile_terminal_work($c))continue;
            $cf=(string)($c['objective_fingerprint']??self::objective_fingerprint((string)($c['objective']??'')));
            if(''!==$fp&&''!==$cf&&hash_equals($cf,$fp)&&self::matches_owner($c,$owner_hash))return self::activate((string)$wid);
            // A terminal browser/session-only failure with no persistent mutation
            // must never poison the next objective. Discard only its ephemeral
            // work container; site changes are never rolled back implicitly.
            if(self::settled_failure($c)){
                if(self::release_settled_failure($c))continue;
            }
            if(!self::scopes_conflict((array)($c['scope']??array('wordpress')),$requested_scope))continue;
            $active_other=$c;break;
        }
        if($active_other){
            if(!self::matches_owner($active_other,$owner_hash)){
                return new WP_Error('prstudio_foreign_work_conflict',
                    'Another authorization has an overlapping, unfinished persistent change. Inspect it using the original authorization or the WordPress administrator; unrelated browser and Local operations remain available.',
                    array('status'=>409,'executed'=>false,'mutated'=>false,'committed'=>false,'retryable'=>false,'administrator_review_required'=>true,'automatic_rollback'=>false,'administrator_review_page'=>'tools.php?page=prstudio-unified-browser#prstudio-work-recovery'));
            }
            return new WP_Error(
                'prstudio_active_work_requires_verification',
                'Esiste già un lavoro attivo non finalizzato. Verificarlo/finalizzarlo o abortirlo esplicitamente prima di iniziare una nuova objective.',
                array(
                    'status'=>409,'work_id'=>(string)($active_other['work_id']??''),'active_objective'=>(string)($active_other['objective']??''),
                    'requested_objective'=>sanitize_text_field($objective),'automatic_rollback'=>false,
                    'recovery_required'=>!empty($active_other['recovery_required']),'finalization_gate'=>(array)($active_other['finalization_gate']??array()),
                    'executed'=>false,'mutated'=>false,'committed'=>false,'retryable'=>false,
                )
            );
        }
        if(count(self::all_works())>=self::MAX_ACTIVE_WORKS)return new WP_Error('prstudio_active_work_capacity','Active work capacity reached; reconcile existing work without eviction.',array('status'=>409,'executed'=>false,'mutated'=>false));
        return self::begin(array('description'=>''!==trim($objective)?$objective:'RpSuite work','objective'=>$objective,'scope'=>$scope,'force'=>true,'_owner_hash'=>$owner_hash));
    }
    public static function matches_owner( array $work, string $owner_hash ): bool {
        return empty($work['_owner_hash']) || ($owner_hash!=='' && hash_equals((string)$work['_owner_hash'],$owner_hash));
    }
    public static function work_dir( string $id ): string { return dirname(self::prechange_path($id)); }
    public static function rollback_for( string $work_id ): array { $w=self::get($work_id);if(!$w)return array('restored'=>0,'failed'=>0,'available'=>false,'reason'=>'work_not_found');$result=self::rollback_work($w);if(0===(int)($result['failed']??0)){$w['captured_files']=array();$w['rollback_gmt']=gmdate('c');self::save($w,false);}return$result; }
    public static function set_anti_crash( array $anti_crash ): array { return self::set_anti_crash_for((string)(self::active()['work_id']??''),$anti_crash); }
    public static function set_anti_crash_for( string $work_id, array $anti_crash ): array { $w=self::resolve($work_id);if(!$w)return array();$w['anti_crash']=$anti_crash;if('active'===(string)($w['status']??''))self::save($w,false);return$w; }

    public static function set_plan( array $workstreams, string $objective = '', string $work_id = '' ): array {
        $w=''!==trim($work_id)?self::get($work_id):self::active();
        if(!$w){$candidate=self::ensure_for_objective($objective,'',array('wordpress'));if(is_wp_error($candidate))return array();$w=$candidate;}
        if(!$w)return array();self::activate((string)$w['work_id']);
        $normalized=array();foreach(array_slice($workstreams,0,64) as $stream){if(!is_array($stream)||empty($stream['id']))continue;$workflow_id=(string)($stream['workflows'][0]['id']??'');$capability_id=(string)($stream['capabilities'][0]['id']??'');$execution=(string)($stream['execution_objective']??(''!==$workflow_id?$workflow_id:(''!==$capability_id?$capability_id:(string)($stream['query']??$stream['id']))));$row=array('id'=>sanitize_key((string)$stream['id']),'phase'=>sanitize_key((string)($stream['phase']??'current')),'status'=>'pending','query'=>sanitize_text_field((string)($stream['query']??'')),'requested_effect'=>sanitize_key((string)($stream['requested_effect']??'auto')),'execution_objective'=>sanitize_text_field($execution));if(is_array($stream['command']??null))$row['command']=$stream['command'];$normalized[]=$row;}
        $w['objective']=sanitize_text_field($objective);$w['objective_fingerprint']=self::objective_fingerprint($objective);$w['plan']=$normalized;$w['checkpoint']=array('next_index'=>0,'last_step'=>'','last_state'=>'planned','updated_gmt'=>gmdate('c'));self::save($w,false);return$w;
    }
    public static function set_completion_contract( string $work_id, array $contract ): array { $w=self::resolve($work_id);if(!$w)return array();$w['completion_contract']=$contract;if('active'===(string)($w['status']??''))self::save($w,false);return$w; }
    public static function checkpoint( string $step_id,string $state,array $details=array(),string $idempotency_key='' ): array { return self::checkpoint_for((string)(self::active()['work_id']??''),$step_id,$state,$details,$idempotency_key); }
    public static function checkpoint_for( string $work_id,string $step_id,string $state,array $details=array(),string $idempotency_key='',string $owner_hash='' ): array {
        $w=self::get($work_id);if(!$w||'active'!==(string)($w['status']??'')||!self::matches_owner($w,$owner_hash))return array();$step_id=sanitize_key($step_id);$state=sanitize_key($state);if(!isset($w['step_journal'])||!is_array($w['step_journal']))$w['step_journal']=array();$key=''!==$idempotency_key?hash('sha256',$step_id.'|'.$idempotency_key):hash('sha256',$step_id);// Preserve evidence across same-key replacement and bounded journal retention.
        foreach($w['step_journal'] as $entry){
            $prior=(array)($entry['details']??array());
            if(empty($prior['read_only'])&&(false!==($prior['execution_observed']??null)||true===($prior['mutated']??null)||true===($prior['committed']??null)))$w['effect_may_have_occurred']=true;
        }
        if(empty($details['read_only'])&&(false!==($details['execution_observed']??null)||true===($details['mutated']??null)||true===($details['committed']??null)))$w['effect_may_have_occurred']=true;
        $next_entry=array('step_id'=>$step_id,'state'=>$state,'details'=>$details,'gmt'=>gmdate('c'));
        if(isset($w['step_journal'][$key])){
            $prior_outcome=self::checkpoint_outcome($w['step_journal'][$key]);$next_outcome=self::checkpoint_outcome($next_entry);
            if('verified_effect'===$prior_outcome)$w['prior_effects_verified']=true;
            if('uncertain'===$prior_outcome&&'no_effect'===$next_outcome)$w['history_incomplete']=true;
        }
        $w['step_journal'][$key]=$next_entry;
        if(count($w['step_journal'])>32){
            foreach(array_slice($w['step_journal'],0,count($w['step_journal'])-32,true) as $entry){
                $outcome=self::checkpoint_outcome($entry);
                if('verified_effect'===$outcome)$w['prior_effects_verified']=true;
                if('uncertain'===$outcome)$w['history_incomplete']=true;
            }
            $w['step_journal']=array_slice($w['step_journal'],-32,null,true);
        }
        foreach((array)($w['plan']??array()) as $i=>$stream){if((string)($stream['id']??'')!==$step_id)continue;$w['plan'][$i]['status']=$state;if(in_array($state,array('completed','verified','skipped'),true))$w['checkpoint']['next_index']=max((int)($w['checkpoint']['next_index']??0),$i+1);break;}$w['checkpoint']['last_step']=$step_id;$w['checkpoint']['last_state']=$state;$w['checkpoint']['last_details']=$details;$w['checkpoint']['updated_gmt']=gmdate('c');self::save($w,false);
        // A definitive pre-execution failure owns no persistent effect and must
        // not poison the next objective with an active work lock.
        if(in_array($state,array('failed','cancelled','expired','technical_error','error','interrupted'),true)){$closed=self::release_settled_failure($w);if($closed)return $closed;}
        // Verified WordPress/native mutations that have no file readback gate or
        // pending plan are complete now. File writes still finalize exclusively
        // through register_file_readback(), and visual contracts retain their
        // stronger rendered postcondition gate.
        if(('verified'===$state||('completed'===$state&&!empty($details['read_only'])))&&!empty($w['work_id'])&&empty($w['recovery_required'])){
            $gate=(array)($w['finalization_gate']??array());$contract=(array)($w['completion_contract']??array());$visual=!empty($contract['visual_evidence_required'])||'visual_change'===(string)($contract['type']??'');
            $pending=false;foreach((array)($w['plan']??array()) as $row){if(is_array($row)&&!in_array((string)($row['status']??'pending'),array('completed','verified','skipped'),true)){$pending=true;break;}}
            if(!$visual&&!$pending&&self::verified_terminal_ready($w)){$done=self::finalize(array('work_id'=>(string)$w['work_id'],'postcondition_verified'=>true,'connectivity_verified'=>true,'verified'=>true,'_owner_hash'=>$owner_hash));if(!is_wp_error($done))return$done;}
        }
        return$w;
    }

    public static function capture_original( string $relative, string $absolute ): array {
        $w=self::active();if(!$w)$w=self::begin(array('description'=>'Sessione implicita per modifica controllata','scope'=>array('wordpress')));$key=hash('sha256',$relative);if(isset($w['captured_files'][$key]))return array('ok'=>true,'backup_id'=>'pending:'.$w['work_id'].':'.$key,'work_id'=>$w['work_id'],'captured'=>false,'single_container'=>false,'isolated_per_work'=>true);
        $exists=is_file($absolute);$original=$exists?@file_get_contents($absolute):'';if(false===$original)return array('ok'=>false,'error'=>'prechange_read_failed','path'=>$relative);
        $wid=(string)$w['work_id'];$container=self::read_prechange($wid);$entry=array('meta'=>array('path'=>$relative,'existed'=>$exists,'sha256'=>$exists?hash('sha256',$original):null,'size'=>strlen($original),'captured_gmt'=>gmdate('c')),'data_b64'=>base64_encode($original));$container['files'][$key]=$entry;
        if(!self::write_json_atomic(self::prechange_path($wid),$container))return array('ok'=>false,'error'=>'prechange_container_limit_or_write_failed','max_bytes'=>self::PRECHANGE_MAX_BYTES,'path'=>$relative,'work_id'=>$wid);
        $w['captured_files'][$key]=$entry['meta'];self::save($w,false);return array('ok'=>true,'backup_id'=>'pending:'.$wid.':'.$key,'work_id'=>$wid,'captured'=>true,'single_container'=>false,'isolated_per_work'=>true,'container'=>self::prechange_path($wid));
    }
    private static function normalize_resource( string $resource ): string { return ltrim(wp_normalize_path(trim($resource)),'/'); }
    private static function refresh_finalization_gate( array $w ): array {
        $gate=is_array($w['finalization_gate']??null)?$w['finalization_gate']:array();$files=is_array($gate['files']??null)?$gate['files']:array();$verified=0;$mismatches=array();
        foreach($files as $key=>$row){
            if(!is_array($row))continue;$resource=self::normalize_resource((string)($row['resource']??''));$expected=strtolower((string)($row['after_sha256']??''));
            $readback=strtolower((string)($row['readback_sha256']??''));
            $absolute=wp_normalize_path(trailingslashit(ABSPATH).$resource);$actual=is_file($absolute)?strtolower((string)@hash_file('sha256',$absolute)):'';
            $ok=!empty($row['readback_gmt'])&&preg_match('/^[a-f0-9]{64}$/',$expected)&&hash_equals($expected,$readback)&&hash_equals($expected,$actual);
            $row['resource']=$resource;$row['actual_sha256']=$actual;$row['verified']=$ok;$row['checked_gmt']=gmdate('c');$files[$key]=$row;
            if($ok)$verified++;else$mismatches[]=array('resource'=>$resource,'expected_sha256'=>$expected,'actual_sha256'=>$actual);
        }
        $expected=count($files);$gate['files']=$files;$gate['expected_files']=$expected;$gate['verified_files']=$verified;$gate['mismatches']=$mismatches;
        $gate['ready']=$expected>0&&$verified===$expected;$gate['state']=$gate['ready']?'ready':($expected>0?'awaiting_postcondition':'idle');$gate['updated_gmt']=gmdate('c');
        return$gate;
    }
    public static function record_change( string $type,string $resource,array $details=array() ): void {
        $w=self::active();if(!$w)return;$type=sanitize_key($type);$resource=self::normalize_resource($resource);
        $w['changes'][]=array('type'=>$type,'resource'=>sanitize_text_field($resource),'details'=>$details,'gmt'=>gmdate('c'));$w['changes']=array_slice($w['changes'],-40);
        $after=strtolower((string)($details['after_sha256']??''));
        if('file_write'===$type&&preg_match('/^[a-f0-9]{64}$/',$after)){
            if(!isset($w['finalization_gate'])||!is_array($w['finalization_gate']))$w['finalization_gate']=array('files'=>array());
            if(!isset($w['finalization_gate']['files'])||!is_array($w['finalization_gate']['files']))$w['finalization_gate']['files']=array();
            $key=hash('sha256',$resource);$w['finalization_gate']['files'][$key]=array('resource'=>$resource,'after_sha256'=>$after,'verified'=>false,'registered_gmt'=>gmdate('c'));
            // Registration is not verification. Do not hash the live file here
            // and then overwrite `ready`; wait for an explicit complete readback.
            $files=(array)$w['finalization_gate']['files'];$verified=0;foreach($files as $row){if(is_array($row)&&!empty($row['verified']))$verified++;}
            $w['finalization_gate']['expected_files']=count($files);$w['finalization_gate']['verified_files']=$verified;$w['finalization_gate']['mismatches']=array();$w['finalization_gate']['ready']=false;$w['finalization_gate']['state']='awaiting_postcondition';$w['finalization_gate']['updated_gmt']=gmdate('c');
        }
        self::save($w,false);
    }
    public static function owned_file_work(string $resource,string $owner_hash): string {
        if($owner_hash==='')return '';
        $resource=self::normalize_resource($resource);
        $matches=array();
        foreach(self::all_works() as $id=>$work){
            if(!is_array($work)||'active'!==($work['status']??'')||empty($work['_owner_hash'])||!self::matches_owner($work,$owner_hash))continue;
            foreach((array)($work['finalization_gate']['files']??array()) as $row){
                if(is_array($row)&&self::normalize_resource((string)($row['resource']??''))===$resource){$matches[]=(string)$id;break;}
            }
        }
        return count($matches)===1?$matches[0]:'';
    }

    public static function register_file_readback( string $work_id,string $resource,string $sha256,bool $complete=true,bool $consistent=true,string $owner_hash='' ): array {
        $wid=self::clean_id($work_id);if(''===$wid)return array('recognized'=>false,'reason'=>'work_id_required');$w=self::get($wid);
        if(!$w||'active'!==(string)($w['status']??'')||!self::matches_owner($w,$owner_hash))return array('recognized'=>false,'reason'=>'work_not_active_or_not_owned');
        $resource=self::normalize_resource($resource);$sha256=strtolower(trim($sha256));$gate=(array)($w['finalization_gate']??array());$files=(array)($gate['files']??array());$match='';
        foreach($files as $key=>$row){if(is_array($row)&&hash_equals(self::normalize_resource((string)($row['resource']??'')),$resource)){$match=(string)$key;break;}}
        if(''===$match)return array('recognized'=>false,'reason'=>'resource_not_modified','work_id'=>$wid,'resource'=>$resource);
        if(!$complete||!$consistent)return array('recognized'=>true,'verified'=>false,'reason'=>'incomplete_or_inconsistent_readback','work_id'=>$wid,'resource'=>$resource);
        $expected=strtolower((string)($files[$match]['after_sha256']??''));
        if(!preg_match('/^[a-f0-9]{64}$/',$sha256)||!preg_match('/^[a-f0-9]{64}$/',$expected)||!hash_equals($expected,$sha256)){
            $files[$match]['readback_sha256']=$sha256;$files[$match]['verified']=false;$files[$match]['readback_gmt']=gmdate('c');$gate['files']=$files;$gate['ready']=false;$gate['state']='sha_mismatch';$gate['updated_gmt']=gmdate('c');$w['finalization_gate']=$gate;self::save($w,false);
            return array('recognized'=>true,'verified'=>false,'reason'=>'sha_mismatch','work_id'=>$wid,'resource'=>$resource,'expected_sha256'=>$expected,'readback_sha256'=>$sha256,'finalization_gate'=>$gate);
        }
        $files[$match]['readback_sha256']=$sha256;$files[$match]['readback_gmt']=gmdate('c');$gate['files']=$files;$w['finalization_gate']=$gate;$w['finalization_gate']=self::refresh_finalization_gate($w);$w['finalization_gate']['trigger_resource']=$resource;self::save($w,false);
        $ready=!empty($w['finalization_gate']['ready']);
        $verified=!empty($w['finalization_gate']['files'][$match]['verified']);
        if(!$ready)return array('recognized'=>true,'verified'=>$verified,'ready'=>false,'auto_finalized'=>false,'work_id'=>$wid,'resource'=>$resource,'finalization_gate'=>$w['finalization_gate']);
        $contract=(array)($w['completion_contract']??array());
        if(!empty($contract['visual_evidence_required'])||'visual_change'===($contract['type']??'')){
            $args=self::visual_reconciliation_arguments($w);
            if(null===$args)return array('recognized'=>true,'verified'=>true,'ready'=>true,'auto_finalized'=>false,'work_id'=>$wid,'resource'=>$resource,'reason'=>'rendered_postcondition_required','finalization_gate'=>$w['finalization_gate']);
            $done=self::finalize($args);
        }else $done=self::finalize(array('work_id'=>$wid,'postcondition_verified'=>true,'connectivity_verified'=>true,'verified'=>true,'_owner_hash'=>$owner_hash));
        if(is_wp_error($done))return array('recognized'=>true,'verified'=>true,'ready'=>true,'auto_finalized'=>false,'work_id'=>$wid,'resource'=>$resource,'error'=>$done->get_error_code(),'finalization_gate'=>$w['finalization_gate']);
        return array('recognized'=>true,'verified'=>true,'ready'=>true,'auto_finalized'=>true,'work_id'=>$wid,'resource'=>$resource,'finalized_status'=>(string)($done['status']??'completed'),'completion_receipt'=>$done['completion_receipt']??array());
    }
    public static function restore_pending( string $backup_id, ?string $expected_current_sha256 = null ) {
        if(!preg_match('/^pending:([a-zA-Z0-9_-]+):([a-f0-9]{64})$/',$backup_id,$m))return new WP_Error('prstudio_pending_backup_invalid','Riferimento rollback non valido.');$c=self::read_prechange($m[1]);$entry=$c['files'][$m[2]]??null;if(!is_array($entry)||!is_array($entry['meta']??null))return new WP_Error('prstudio_pending_backup_missing','Originale temporaneo non trovato.');$meta=$entry['meta'];$absolute=wp_normalize_path(trailingslashit(ABSPATH).ltrim((string)$meta['path'],'/'));if(null!==$expected_current_sha256&&is_file($absolute)&&!hash_equals($expected_current_sha256,hash_file('sha256',$absolute)))return new WP_Error('wpaib_file_conflict','Il file è cambiato dopo la modifica.',array('status'=>409));
        if(!empty($meta['existed'])){$data=base64_decode((string)($entry['data_b64']??''),true);if(false===$data)return new WP_Error('prstudio_pending_restore_failed','Rollback temporaneo corrotto.');wp_mkdir_p(dirname($absolute));if(false===file_put_contents($absolute,$data,LOCK_EX))return new WP_Error('prstudio_pending_restore_failed','Ripristino temporaneo non riuscito.');}elseif(is_file($absolute))@unlink($absolute);return array('restored'=>true,'path'=>$meta['path'],'source'=>'per_work_prechange_container','work_id'=>$m[1]);
    }

    private static function verification_ok( array $work, array $args ): bool {$contract=(array)($work['completion_contract']??array());$visual=!empty($contract['visual_evidence_required'])||'visual_change'===(string)($contract['type']??'');if($visual)return !empty($args['postcondition_verified'])&&!empty($args['visual_evidence_verified'])&&!empty($args['connectivity_verified']);return(!empty($args['postcondition_verified'])||!empty($args['verified']))&&!empty($args['connectivity_verified']);}

    public static function is_redirect_operation( string $capability ): bool {
        return in_array($capability,array(self::RANK_MATH_REDIRECT,'legacy.content-seo.seo-manage.create-redirect','legacy.content-seo.seo-manage.update-redirect'),true);
    }

    public static function redirect_target( array $row ): array {
        $sources = $row['sources'] ?? array();
        if (!is_array($sources) || count($sources)!==1) return array();
        $source = reset($sources);
        if (!is_array($source) || 'exact'!==($source['comparison']??'') || !empty($source['ignore'])) return array();
        $path = ltrim((string)($source['pattern']??''),'/');
        $destination = (string)($row['url_to']??'');
        $code = (int)($row['header_code']??0);
        $id = (int)($row['id']??0);
        if ($id<1 || $path==='' || strpbrk($path,"?#:\\ \r\n\t")!==false || !in_array($code,array(301,302,307),true)
            || 'active'!==($row['status']??'') || !preg_match('#^(?:https?://[^/\s]+|/(?!/))#i',$destination)) return array();
        return array('redirect_id'=>$id,'source_path'=>'/'.$path,'destination'=>$destination,'http_status'=>$code);
    }

    public static function finalize_redirect( array $work, array $args, string $owner_hash ) {
        $wid = (string)$work['work_id'];
        $details = (array)($work['checkpoint']['last_details']??array());
        $state = (string)($work['checkpoint']['last_state']??'');
        $executed_unverified = ($details['status']??'')==='execution_result_unverified' || ($details['write_outcome']??'')==='executed_unverified';
        if (!self::is_redirect_operation((string)($details['capability']??'')) || false===($details['execution_observed']??null)
            || (!in_array($state,array('completed','completed_unverified','awaiting_verification','verified'),true) && !($state==='pending' && $executed_unverified))) {
            return new WP_Error('prstudio_redirect_work_unbound','The original work has no matching redirect execution checkpoint.',array('status'=>409,'work_id'=>$wid));
        }
        $last_step = (string)($work['checkpoint']['last_step']??'');
        foreach ((array)($work['plan']??array()) as $phase) {
            if (($phase['id']??null)!==$last_step && !in_array($phase['status']??'',array('completed','verified','skipped'),true)) {
                return new WP_Error('prstudio_work_has_pending_steps','This work still has other pending steps.',array('status'=>409,'work_id'=>$wid));
            }
        }
        foreach ((array)($work['step_journal']??array()) as $entry) {
            if (false===($entry['details']['execution_observed']??null)) continue;
            if (($entry['step_id']??'')!==$last_step || ($entry['details']['capability']??'')!==($details['capability']??'')
                || ($entry['details']['redirect']??array())!==($details['redirect']??array())) {
                return new WP_Error('prstudio_redirect_work_ambiguous','Other effects must be reconciled before this work can be finalized.',array('status'=>409,'work_id'=>$wid));
            }
        }
        $contract = (array)($work['completion_contract']??array());
        if (!empty($work['state_compacted']) || !empty($work['recovery_required']) || !empty($work['captured_files']) || !empty($work['finalization_gate']['files'])
            || !empty($work['finalization_gate']['expected_files']) || !empty($contract['visual_evidence_required']) || 'visual_change'===($contract['type']??'')) {
            return new WP_Error('prstudio_redirect_other_evidence_required','This work requires additional recovery, visual or file evidence.',array('status'=>409,'work_id'=>$wid));
        }
        $expected = (array)($details['redirect']??array());
        if (!$expected) {
            // Pre-upgrade work has no saved target. The caller must provide the
            // exact tuple from the original write, which is reverified below.
            $expected = array_intersect_key($args,array_flip(array('redirect_id','source_path','destination','http_status')));
        }
        $id = $expected['redirect_id']??0;
        if (!is_int($id) || $id<1 || count($expected)!==4) {
            return new WP_Error('prstudio_redirect_target_required','Supply redirect_id, source_path, destination and http_status from the original redirect receipt.',array('status'=>400,'work_id'=>$wid));
        }
        $row = WPAIB_Enterprise::rank_math_redirects(array('action'=>'get','id'=>$id));
        if (is_wp_error($row)) return $row;
        $stored = self::redirect_target($row);
        if (!$stored || array_diff_assoc($stored,$expected) || array_diff_assoc($expected,$stored)) {
            return new WP_Error('prstudio_redirect_provider_mismatch','The stored Rank Math redirect does not match the expected source, target and status.',array('status'=>409,'work_id'=>$wid));
        }
        $public = PRSTUDIO_UC_HTTP_Verifier::redirect_header(home_url($stored['source_path']),$stored['http_status'],$stored['destination']);
        if (is_wp_error($public)) return $public;
        if (empty($public['ok'])) return new WP_Error('prstudio_redirect_public_mismatch','The public redirect status or Location does not match.',array('status'=>409,'work_id'=>$wid,'evidence'=>$public));
        // A provider/HTTP read can be slow. A concurrent write must invalidate
        // the observed checkpoint before the work record can be released.
        wp_cache_delete(self::WORKS_OPTION,'options');
        $current = self::get($wid);
        if ($current!==$work) return new WP_Error('prstudio_work_changed_during_verification','The work changed during verification. Inspect the original handle before continuing.',array('status'=>409,'work_id'=>$wid,'retryable'=>true));
        $work['status']='completed';$work['completed_gmt']=gmdate('c');
        $work['post_finalize_consistency'] = $public + array('provider'=>'rank_math','redirect'=>$stored);
        $receipt = self::store_completion_receipt($work,array('_owner_hash'=>$owner_hash));
        if (empty($receipt['receipt_saved'])) return new WP_Error('prstudio_work_receipt_write_failed','The terminal receipt could not be saved.',array('status'=>503,'work_id'=>$wid,'retryable'=>true));
        self::remove_work($wid);
        return $receipt;
    }
    public static function finalize( array $args = array() ) {
        $wid=self::clean_id((string)($args['work_id']??''));
        if(''===$wid)return new WP_Error('prstudio_work_id_required','work_id è obbligatorio per finalizzare un lavoro.',array('status'=>400));
        $w=self::get($wid);if(!$w||'active'!==(string)($w['status']??''))return new WP_Error('prstudio_work_missing','Il work_id non identifica un lavoro attivo.',array('status'=>404,'work_id'=>$wid));
        if(!self::matches_owner($w,(string)($args['_owner_hash']??'')))return new WP_Error('prstudio_work_missing','Active work not found.',array('status'=>404));
        if(self::is_redirect_operation((string)($w['checkpoint']['last_details']['capability']??'')))return new WP_Error('prstudio_redirect_evidence_required','Use finalize_redirect on the original work to verify the Rank Math row and the public response.',array('status'=>409,'work_id'=>$wid));
        if(!hash_equals((string)$w['work_id'],$wid))return new WP_Error('prstudio_work_id_mismatch','Il work_id non corrisponde al lavoro da finalizzare.',array('status'=>409,'work_id'=>$wid));
        if(!self::verification_ok($w,$args))return new WP_Error('prstudio_completion_verification_required','Il rollback temporaneo non può essere eliminato finché postcondizione e connettività richieste non sono verificate.',array('status'=>409,'work_id'=>$w['work_id'],'completion_contract'=>$w['completion_contract']??array(),'required'=>array('postcondition_verified','connectivity_verified','visual_evidence_verified_if_visual')));
        if ( ! empty( $w['finalization_gate']['files'] ) || ! empty( $w['finalization_gate']['expected_files'] ) ) {
            $w['finalization_gate'] = self::refresh_finalization_gate( $w );
            if ( empty( $w['finalization_gate']['ready'] ) ) {
                self::save( $w, false );
                return new WP_Error( 'prstudio_file_readback_required', 'Ogni file modificato richiede una rilettura completa e coerente.', array( 'status'=>409, 'work_id'=>$wid, 'finalization_gate'=>$w['finalization_gate'] ) );
            }
        }
        $wid=(string)$w['work_id'];
        $contract=(array)($w['completion_contract']??array());
        $public_required=!empty($contract['visual_evidence_required'])||'visual_change'===($contract['type']??'')
            ||!empty($w['captured_files'])||!empty($w['finalization_gate']['expected_files'])
            ||!empty($args['public_url'])||!empty($args['public_expected_text'])||!empty($args['public_previous_text']);
        $w['status']=$public_required?'completed_with_unverified_public_check':'completed';
        $w['completed_gmt']=gmdate('c');
        // Persist the proof before discarding the rollback container or handle.
        $pending_receipt=self::store_completion_receipt($w,array_replace($args,array('_release_pending'=>true)));
        if(empty($pending_receipt['receipt_saved']))return new WP_Error('prstudio_work_receipt_write_failed','Unable to persist terminal work receipt.',array('status'=>503,'work_id'=>$wid));
        if(!self::delete_prechange($wid))return new WP_Error('prstudio_prechange_delete_failed','Temporary rollback could not be removed.',array('status'=>500,'work_id'=>$wid));
        self::remove_work($wid);
        if(self::get($wid))return new WP_Error('prstudio_work_release_failed','Work state could not be released.',array('status'=>503,'work_id'=>$wid));
        $w['retention']=array('policy'=>'prechange_zero_screenshot_short_ttl','prechange_deleted'=>true,'screenshots_purged'=>0,'screenshots_ttl_seconds'=>300,'history_persisted'=>false,'backup_archive_created'=>false);
        if ( $public_required && class_exists( 'WPAIB_REST' ) && method_exists( 'WPAIB_REST', 'post_finalize_consistency' ) ) {
            $w['status'] = 'completed_with_unverified_public_check';
            self::store_completion_receipt( $w, $args );
            try {
                $w['post_finalize_consistency'] = WPAIB_REST::post_finalize_consistency( (string) ( $args['public_url'] ?? '' ), (string) ( $args['public_expected_text'] ?? '' ), (string) ( $args['public_previous_text'] ?? '' ) );
            } catch ( Throwable $error ) {
                $w['post_finalize_consistency'] = array( 'ok'=>false, 'reason'=>'public_check_interrupted' );
            }
            if ( ! empty( $w['post_finalize_consistency']['ok'] ) ) { $w['status'] = 'completed'; }
        }
        $w['completion_receipt'] = self::store_completion_receipt( $w, $args );
        return$w;
    }

    private static function store_completion_receipt( array $work, array $args ): array {
        $id = (string) $work['work_id'];
        $public = (array) ( $work['post_finalize_consistency'] ?? array() );
        $files = array();
        foreach ( (array) ( $work['finalization_gate']['files'] ?? array() ) as $file ) {
            if ( empty( $file['verified'] ) ) { continue; }
            $files[] = array( 'resource'=>$file['resource'], 'sha256'=>$file['readback_sha256'], 'observed_gmt'=>$file['readback_gmt'] );
        }
        $receipt = array(
            'work_id'=>$id, 'status'=>$work['status'], 'work_released'=>empty($args['_release_pending']),
            'release_pending'=>!empty($args['_release_pending']),
            'prior_effects_verified'=>!empty($work['prior_effects_verified']),
            'termination_reason'=>(string)($work['termination_reason']??''),
            'verified'=>'completed' === $work['status'],
            'public_verified'=>!empty( $public['ok'] ), 'postcondition_verified'=>'failed'!==$work['status'],
            'completed_gmt'=>$work['completed_gmt'], 'expires_at'=>time() + self::COMPLETION_RECEIPT_TTL,
            'file_readbacks'=>$files, 'post_finalize_consistency'=>$public,
        );
        $owner = (string) ( $args['_owner_hash'] ?? '' );
        $stored = $receipt + array(
            '_owner_hash'=>preg_match( '/^[a-f0-9]{64}$/', $owner ) ? $owner : '',
            '_expected_sha256'=>hash( 'sha256', (string) ( $args['public_expected_text'] ?? '' ) ),
            '_previous_sha256'=>hash( 'sha256', (string) ( $args['public_previous_text'] ?? '' ) ),
        );
        $receipt['receipt_saved'] = self::persist_completion_receipt( $stored );
        return $receipt;
    }

    private static function receipt_path( string $id ): string {
        return PRSTUDIO_UC_Storage::ephemeral_area( self::COMPLETION_RECEIPT_AREA ) . '/' . hash( 'sha256', $id ) . '.json';
    }

    private static function persist_completion_receipt( array $receipt ): bool {
        try {
            return self::write_json_atomic( self::receipt_path( (string) $receipt['work_id'] ), $receipt );
        } catch ( Throwable $error ) {
            return false;
        }
    }

    private static function read_completion_receipt( string $id, string $owner_hash ): array {
        $id = self::clean_id( $id );
        if ( '' === $id || '' === $owner_hash ) { return array(); }
        $path = self::receipt_path( $id );
        if ( ! is_readable( $path ) ) { return array(); }
        $receipt = json_decode( (string) @file_get_contents( $path ), true );
        if ( ! is_array( $receipt ) || $id !== ( $receipt['work_id'] ?? '' ) || ! hash_equals( (string) ( $receipt['_owner_hash'] ?? '' ), $owner_hash ) ) { return array(); }
        if ( time() >= (int) ( $receipt['expires_at'] ?? 0 ) ) { @unlink( $path ); return array(); }
        if(!empty($receipt['release_pending'])){
            if(self::get($id)||is_file(self::prechange_path($id)))return array();
            // The final receipt update may have been interrupted after release.
            $receipt['work_released']=true;$receipt['release_pending']=false;
        }
        return $receipt;
    }

    private static function public_receipt( array $receipt ): array {
        unset( $receipt['_owner_hash'], $receipt['_expected_sha256'], $receipt['_previous_sha256'] );
        return $receipt;
    }

    public static function completion_receipt( string $id, string $owner_hash ): array {
        return self::public_receipt( self::read_completion_receipt( $id, $owner_hash ) );
    }

    public static function verify_public_completion( string $id, string $owner_hash, array $args = array() ) {
        $receipt = self::read_completion_receipt( $id, $owner_hash );
        if ( ! $receipt ) { return new WP_Error( 'prstudio_work_receipt_missing', 'Ricevuta di chiusura non trovata.', array( 'status'=>404 ) ); }
        $handle = @fopen( self::receipt_path( $id ) . '.lock', 'c' );
        if ( false === $handle ) {
            return new WP_Error( 'prstudio_work_receipt_lock_failed', 'Impossibile aprire la ricevuta di chiusura.', array( 'status'=>503, 'work_id'=>$id ) );
        }
        try {
            if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
                return new WP_Error( 'prstudio_work_receipt_busy', 'La verifica della ricevuta è già in corso.', array( 'status'=>409, 'work_id'=>$id ) );
            }
            return self::recheck_completion_receipt( $id, $owner_hash, $args );
        } finally {
            fclose( $handle );
        }
    }

    private static function recheck_completion_receipt( string $id, string $owner_hash, array $args ) {
        $receipt = self::read_completion_receipt( $id, $owner_hash );
        if ( ! $receipt ) { return new WP_Error( 'prstudio_work_receipt_missing', 'Ricevuta di chiusura non trovata.', array( 'status'=>404 ) ); }
        if ('failed'===($receipt['status']??''))return new WP_Error('prstudio_work_failed','A failed work cannot be promoted by public verification.',array('status'=>409));
        if ( ! empty( $receipt['public_verified'] ) ) { return self::public_receipt( $receipt ); }
        $prior = (array) ( $receipt['post_finalize_consistency'] ?? array() );
        $expected = (string) ( $args['public_expected_text'] ?? '' );
        $previous = (string) ( $args['public_previous_text'] ?? '' );
        if ( empty( $prior['canonical_url'] ) || empty( $prior['public_change_witness_available'] ) || '' === trim( $expected ) || '' === trim( $previous )
            || strlen( $expected ) > 2048 || strlen( $previous ) > 2048
            || ! hash_equals( $receipt['_expected_sha256'], hash( 'sha256', $expected ) )
            || ! hash_equals( $receipt['_previous_sha256'], hash( 'sha256', $previous ) ) ) {
            return new WP_Error( 'prstudio_public_witness_required', 'Fornire le stesse evidenze attese e precedenti registrate alla chiusura.', array( 'status'=>409, 'work_id'=>$id ) );
        }
        try {
            $check = WPAIB_REST::post_finalize_consistency( $prior['canonical_url'], $expected, $previous, $prior );
        } catch ( Throwable $error ) {
            return new WP_Error( 'prstudio_public_check_interrupted', 'Verifica pubblica interrotta, riprovare la stessa verifica.', array( 'status'=>503, 'work_id'=>$id ) );
        }
        $receipt['post_finalize_consistency'] = $check;
        $receipt['checked_gmt'] = gmdate( 'c' );
        if ( ! empty( $check['ok'] ) ) {
            $receipt['status'] = 'completed';
            $receipt['verified'] = true;
            $receipt['public_verified'] = true;
        }
        if ( ! self::persist_completion_receipt( $receipt ) ) {
            return new WP_Error( 'prstudio_work_receipt_update_failed', 'Verifica eseguita, ma aggiornamento della ricevuta non riuscito.', array( 'status'=>500, 'work_id'=>$id ) );
        }
        return self::public_receipt( $receipt );
    }
    public static function abort( array $args = array() ): array {
        $wid=self::clean_id((string)($args['work_id']??''));$w=''!==$wid?self::get($wid):self::active();if(!$w)return array('aborted'=>false,'reason'=>'no_active_work');$wid=(string)$w['work_id'];
        // Cancelling a work session must not silently undo already-applied site changes.
        $restore=!empty($args['restore_changes']);
        $rollback=$restore?self::rollback_work($w):array('restored'=>0,'failed'=>0,'available'=>is_file(self::prechange_path($wid)),'discarded'=>true);
        if($restore&&0<(int)($rollback['failed']??0))return array('aborted'=>false,'reason'=>'rollback_failed','work_id'=>$wid,'rollback'=>$rollback);
        if(!self::delete_prechange($wid))return array('aborted'=>false,'reason'=>'prechange_delete_failed','work_id'=>$wid,'rollback'=>$rollback);
        self::remove_work($wid);return array('aborted'=>true,'work_id'=>$wid,'rollback'=>$rollback,'rollback_container_deleted'=>true,'screenshots_ttl_seconds'=>300);
    }
    public static function cleanup_stale_prechange( int $max_age = self::PRECHANGE_MAX_AGE ): int {
        $receipt_area = PRSTUDIO_UC_Storage::ephemeral_area( self::COMPLETION_RECEIPT_AREA );
        foreach ( array_merge( glob( $receipt_area . '/*.json' ) ?: array(), glob( $receipt_area . '/*.json.lock' ) ?: array() ) as $receipt ) {
            if ( (int) @filemtime( $receipt ) <= time() - self::COMPLETION_RECEIPT_TTL ) { @unlink( $receipt ); }
        }
        $marked=0;$threshold=time()-max(300,$max_age);
        foreach(self::all_works() as $wid=>$w){
            $p=self::prechange_path((string)$wid);if(!is_file($p)||(int)@filemtime($p)>=$threshold||!is_array($w))continue;
            // Age alone is never authority to restore or discard rollback material.
            // Preserve both the modified files and the prechange until a human or
            // verified postcondition explicitly finalizes/aborts the work.
            $w['recovery_required']=true;$w['automatic_rollback']=false;$w['recovery_detected_gmt']=gmdate('c');
            if(isset($w['finalization_gate'])&&is_array($w['finalization_gate'])){$w['finalization_gate']['state']='recovery_required';$w['finalization_gate']['ready']=false;$w['finalization_gate']['updated_gmt']=gmdate('c');}
            self::save($w,false);$marked++;
        }
        return$marked;
    }
}
