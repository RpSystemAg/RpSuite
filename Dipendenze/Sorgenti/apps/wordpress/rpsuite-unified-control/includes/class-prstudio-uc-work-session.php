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


    // Serialize work-state finalization, cancellation, readback and expiry.
    // The lock is scoped to the WordPress installation, not an OAuth owner.
    private static int $lifecycle_lock_depth=0;
    private static function with_lifecycle_lock(callable $fn, $busy, int $timeout=5) {
        if (self::$lifecycle_lock_depth>0) return $fn();
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) return $busy;
        $lock='prstudio-recover-'.substr(hash('sha256',ABSPATH),0,32);
        if ('1'!==(string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)',$lock,$timeout))) return $busy;
        self::$lifecycle_lock_depth=1;
        try {
            // A second PHP process may have loaded these options before the
            // previous holder completed. Re-read state after taking the lock.
            if (function_exists('wp_cache_delete')) {
                foreach (array(self::WORKS_OPTION,self::ACTIVE_OPTION,'alloptions','notoptions') as $key) wp_cache_delete($key,'options');
            }
            return $fn();
        } finally {
            self::$lifecycle_lock_depth=0;
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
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
        $tmp=$path.'.tmp-'.substr(hash('sha256',wp_generate_uuid4()),0,8); if(strlen($json)!==@file_put_contents($tmp,$json,LOCK_EX)){@unlink($tmp);return false;} @chmod($tmp,0600); if(@rename($tmp,$path))return true; @unlink($tmp); return false;
    }
    private static function read_prechange( string $work_id ): array {
        $work_id=self::clean_id($work_id);$p=self::prechange_path($work_id); if(!is_readable($p))return array('version'=>2,'work_id'=>$work_id,'created_gmt'=>gmdate('c'),'files'=>array());
        $raw=(string)@file_get_contents($p);$x=json_decode($raw,true);
        if(!is_array($x)||!hash_equals((string)($x['work_id']??''),$work_id))return array('version'=>2,'work_id'=>$work_id,'created_gmt'=>gmdate('c'),'files'=>array());
        return$x;
    }
    private static function delete_prechange( string $work_id = '' ): bool { $p=self::prechange_path($work_id); $ok=!is_file($p)||@unlink($p); $dir=dirname($p); if($ok&&is_dir($dir))@rmdir($dir); return $ok; }
    private static function all_works(): array {
        $all=get_option(self::WORKS_OPTION,array()); if(!is_array($all))throw new RuntimeException('Invalid work store. Preserve existing records.');
        // One-time compatibility migration from the old single-work option.
        $legacy=get_option(self::ACTIVE_OPTION,'');
        if(is_array($legacy)&&!empty($legacy['work_id'])){
            $id=self::clean_id((string)$legacy['work_id']); if(''!==$id&&!isset($all[$id]))$all[$id]=$legacy;
            self::persist_works($all); update_option(self::ACTIVE_OPTION,$id,false);
        }
        return $all;
    }
    private static function persist_works(array $all): void {
        // An unchanged value and a failed UPDATE both return false. Never
        // acknowledge a failed write or silently discard evidence to make it fit.
        if (!update_option(self::WORKS_OPTION,$all,false) && get_option(self::WORKS_OPTION,null)!==$all)
            throw new RuntimeException('Work persistence failed. Read back before retrying.');
    }
    private static function save(array $work,bool $activate=true): void {
        $id=self::clean_id((string)($work['work_id']??''));
        if($id==='')throw new RuntimeException('Work identifier required.');
        $work['work_id']=$id;
        $work['updated_gmt']=gmdate('c');
        $json=wp_json_encode($work,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        if(!is_string($json)||strlen($json)>self::MAX_ACTIVE_STATE_BYTES)
            throw new RuntimeException('Work state exceeds safe storage. Prior evidence retained. Reconcile before retry.');
        $all=self::all_works();
        $all[$id]=$work;
        self::persist_works($all);
        if($activate)update_option(self::ACTIVE_OPTION,$id,false);
    }
    private static function remove_work( string $work_id ): void {
        $work_id=self::clean_id($work_id);$all=self::all_works();unset($all[$work_id]);if($all)self::persist_works($all);elseif(!delete_option(self::WORKS_OPTION)&&get_option(self::WORKS_OPTION,[]))throw new RuntimeException('Cannot release work. Read back before retrying.');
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
        $work=self::with_lifecycle_lock(static fn()=>self::begin_locked($args),null);
        if(!is_array($work))throw new RuntimeException('Work lifecycle busy.');
        return $work;
    }
    private static function begin_locked( array $args ): array {
        $current=self::active(); if($current&&'active'===($current['status']??'')&&empty($args['force']))return$current;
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
        if (!empty($args['_resource'])) $work['_resource']=$args['_resource'];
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
    private static function terminal_nonpersistent_work( array $work ): bool {
        $scope=array_values(array_unique(array_filter(array_map('sanitize_key',(array)($work['scope']??array())))));
        if(!empty($work['recovery_required'])||!empty($work['nonfile_recovery'])||!empty($work['captured_files'])||!empty($work['changes']))return false;
        $gate=is_array($work['finalization_gate']??null)?$work['finalization_gate']:array();
        if(!empty($gate['files'])||(int)($gate['expected_files']??0)>0)return false;
        $checkpoint=is_array($work['checkpoint']??null)?$work['checkpoint']:array();
        $state=sanitize_key((string)($checkpoint['last_state']??''));
        if(!in_array($state,array('failed','cancelled','expired','technical_error','error','interrupted'),true))return false;
        // Browser-only failures are ephemeral by definition. Persistent scopes may
        // also be reaped, but only with explicit evidence that execution never
        // started. This preserves fail-closed behavior for ambiguous failures.
        if($scope===array('browser'))return true;
        $details=is_array($checkpoint['last_details']??null)?$checkpoint['last_details']:array();
        if (($details['execution_observed']??null)!==false || !empty($work['plan']) ||
            !empty($work['prior_effect_observed'])) return false;
        // A refusal only describes the current step. Earlier or still-running
        // steps may have effects even without a file backup or change log.
        foreach ((array)($work['step_journal']??array()) as $entry) {
            if (!is_array($entry) ||
                !in_array($entry['state']??'',array('failed','cancelled','expired','technical_error','error','interrupted'),true) ||
                ($entry['details']['execution_observed']??null)!==false ||
                ($entry['details']['mutated']??false)!==false) return false;
        }
        return true;
    }

    private static function finalize_verified_checkpoint(array $work, string $owner_hash) {
        if (($work['checkpoint']['last_state']??'')!=='verified' || !empty($work['recovery_required']) ||
            !empty($work['captured_files']) || !empty($work['finalization_gate']['files']) ||
            (int)($work['finalization_gate']['expected_files']??0)>0 ||
            !empty($work['completion_contract']['visual_evidence_required']) ||
            ($work['completion_contract']['type']??'')==='visual_change') return null;
        foreach ((array)($work['plan']??array()) as $step) {
            if (!is_array($step) || !in_array($step['status']??'',array('completed','verified','skipped'),true)) return null;
        }
        return self::finalize_locked(array('work_id'=>(string)$work['work_id'],
            'postcondition_verified'=>true,'connectivity_verified'=>true,'verified'=>true,'_owner_hash'=>$owner_hash));
    }

    /** Preserve uncertain external effects and the original journal; release only
     * the browser-work reservation after an explicit owner acknowledgement.
     * An idle queue is not proof that a previous browser action had no effect. */
    public static function park_browser_work(string $work_id,string $owner_hash,bool $acknowledged) {
        return self::with_lifecycle_lock(static function() use($work_id,$owner_hash,$acknowledged) {
            $w=self::get($work_id);
            if(!$w||$owner_hash===''||empty($w['_owner_hash'])||!self::matches_owner($w,$owner_hash))
                return new WP_Error('job_not_found','Work session not found.',array('status'=>404));
            if(!$acknowledged)
                return new WP_Error('prstudio_browser_park_ack_required','Acknowledge that prior browser effects may be unknown and require independent readback.',array('status'=>409,'executed'=>false));
            if(!empty($w['browser_reservation_released'])&&!empty($w['recovery_required']))
                return array('ok'=>true,'status'=>'recovery_required','terminal'=>false,'work_id'=>$work_id,'reservation_released'=>true,'idempotent_replay'=>true,'verified'=>false,'readback_required_before_retry'=>true,'do_not_repeat_mutation'=>true);
            if(($w['status']??'')!=='active'||($w['scope']??array())!==array('browser')||
                !empty($w['recovery_required'])||!empty($w['nonfile_recovery'])||
                !empty($w['captured_files'])||!empty($w['changes'])||!empty($w['plan'])||
                !empty($w['finalization_gate']['files'])||(int)($w['finalization_gate']['expected_files']??0)>0||
                is_file(self::prechange_path($work_id))||
                ($w['checkpoint']['last_state']??'')!=='pending'||empty($w['step_journal']))
                return new WP_Error('prstudio_browser_park_ineligible','Only an unplanned pending browser-only work without persistent recovery material can be parked.',array('status'=>409,'executed'=>false));
            foreach($w['step_journal'] as $entry){
                if(!is_array($entry)||($entry['state']??'')!=='pending'||
                    ($entry['details']['status']??'')!=='queued'||
                    ($entry['details']['execution_observed']??null)!==false||
                    ($entry['details']['mutated']??null)!==false)
                    return new WP_Error('prstudio_browser_park_ineligible','Journal contains other or uncertain dispatch states; reconcile the original work.',array('status'=>409,'executed'=>false));
            }
            if(!self::recovery_queues_idle())
                return new WP_Error('prstudio_browser_park_busy','Execution queues or leases are active or cannot be verified.',array('status'=>409,'executed'=>false));
            $w['browser_reservation_released']=true;
            $w['browser_reservation_released_gmt']=gmdate('c');
            $w['recovery_required']=true;
            $w['automatic_rollback']=false;
            $w['finalization_gate']['state']='recovery_required';
            $w['finalization_gate']['ready']=false;
            self::save($w,false);
            $persisted=self::get($work_id);
            if(empty($persisted['browser_reservation_released'])||empty($persisted['recovery_required'])||
                ($persisted['step_journal']??null)!==$w['step_journal'])
                throw new RuntimeException('Browser recovery reservation was not persisted; read back before retry.');
            return array('ok'=>true,'status'=>'recovery_required','terminal'=>false,'work_id'=>$work_id,'reservation_released'=>true,'verified'=>false,'readback_required_before_retry'=>true,'do_not_repeat_mutation'=>true);
        },new WP_Error('prstudio_work_lifecycle_busy','Work lifecycle busy; retry after reading original state.',array('status'=>409,'executed'=>false)));
    }

    /** Owner-bound discovery: never return foreign or unowned legacy work. */
    public static function owned_active_work_ids(string $owner_hash): array {
        if($owner_hash==='')return array();
        $ids=array();
        foreach(self::all_works() as $id=>$w){
            if(is_array($w)&&($w['status']??'')==='active'&&!empty($w['_owner_hash'])&&self::matches_owner($w,$owner_hash))
                $ids[]=(string)$id;
        }
        sort($ids,SORT_STRING);
        return $ids;
    }

    private static function target_resource(array $target): string {
        $id=(int)($target['id']??0);
        if($id<1)return '';
        return match($target['kind']??''){
            'object_meta'=>in_array($target['type']??'',array('post','term'),true)?$target['type'].':'.$id:'',
            'product_content','product_commerce'=>'post:'.$id,
            'term_description'=>'term:'.$id,
            'order_note'=>'order:'.$id,
            default=>'',
        };
    }
    private static function route_resource(array $route): string {
        if(($route['kind']??'')!=='capability')return '';
        $target=self::nonfile_target((string)($route['capability']??''),(array)($route['arguments']??array()));
        return self::target_resource($target['target']??array());
    }
    public static function ensure_for_objective( string $objective, string $requested_work_id = '', array $scope = array('wordpress'), string $owner_hash = '', array $route = array() ) {
        return self::with_lifecycle_lock(static fn()=>self::ensure_for_objective_locked($objective,$requested_work_id,$scope,$owner_hash,$route),new WP_Error('prstudio_work_lifecycle_busy','Work lifecycle busy; retry after reading original state.',array('status'=>409,'executed'=>false)));
    }
    private static function ensure_for_objective_locked( string $objective, string $requested_work_id = '', array $scope = array('wordpress'), string $owner_hash = '', array $route = array() ) {
        $resource=self::route_resource($route);
        $requested_work_id=self::clean_id($requested_work_id);
        if(''!==$requested_work_id){
            $r=self::get($requested_work_id);
            if($r&&'active'===(string)($r['status']??'')&&self::matches_owner($r,$owner_hash)){
                if(!empty($r['recovery_required'])||!empty($r['nonfile_recovery']))return new WP_Error('prstudio_active_work_requires_verification','Recovery-required work must be reconciled before new writes.',array('status'=>409,'work_id'=>$requested_work_id,'executed'=>false,'mutated'=>false,'committed'=>false,'retryable'=>false,'automatic_rollback'=>false));
                if(!empty($r['_resource'])&&$r['_resource']!==$resource)
                    return new WP_Error('prstudio_work_resource_mismatch','Requested work is reserved for a different resource.',array('status'=>409,'executed'=>false));
                return self::activate($requested_work_id);
            }
            return new WP_Error('prstudio_work_id_invalid','Il work_id richiesto non identifica un lavoro attivo.',array('status'=>409,'work_id'=>$requested_work_id,'automatic_rollback'=>false));
        }
        $fp=self::objective_fingerprint($objective);$active_other=array();$requested_scope=array_values(array_unique(array_filter(array_map('sanitize_key',$scope))));
        foreach(self::all_works() as $wid=>$c){
            if(!is_array($c)||'active'!==(string)($c['status']??''))continue;
            // Only isolated single native operations can have disjoint footprints.
            // Legacy or unknown work stays exclusive until reconciled.
            $reserved=$c['_resource']??'';
            if($reserved===''&&empty($c['changes'])&&empty($c['captured_files'])&&empty($c['plan']))
                $reserved=self::target_resource((array)($c['nonfile_recovery']['target']??array()));
            if($resource!==''&&$reserved!==''&&$resource!==$reserved)continue;
            $cf=(string)($c['objective_fingerprint']??self::objective_fingerprint((string)($c['objective']??'')));
            // Retry only finalization that the original server checkpoint
            // already authorized. No new effect, proposal or rollback.
            if ($owner_hash!=='' && !empty($c['_owner_hash']) && self::matches_owner($c,$owner_hash) &&
                $fp!=='' && $cf!=='' && !hash_equals($fp,$cf) &&
                self::scopes_conflict((array)($c['scope']??array('wordpress')),$requested_scope)) {
                $closed=self::finalize_verified_checkpoint($c,$owner_hash);
                if (is_array($closed) && !self::get((string)$wid)) continue;
            }
            if($reserved!==''&&$resource===''&&self::scopes_conflict((array)($c['scope']??['wordpress']),$requested_scope)){
                $active_other=$c;break;
            }
            if(''!==$fp&&''!==$cf&&hash_equals($cf,$fp)&&self::matches_owner($c,$owner_hash)){
                if(!empty($c['recovery_required'])||!empty($c['nonfile_recovery']))return new WP_Error('prstudio_active_work_requires_verification','Recovery-required work must be reconciled before new writes.',array('status'=>409,'work_id'=>(string)$wid,'executed'=>false,'mutated'=>false,'committed'=>false,'retryable'=>false,'automatic_rollback'=>false));
                return self::activate((string)$wid);
            }
            // A parked browser reservation is not a successful or cancelled work.
            // Keep the original owner/handle/journal and block implicit replay of
            // the same objective. Only a distinct browser objective can proceed.
            if(!empty($c['browser_reservation_released'])&&!empty($c['recovery_required'])&&
                ($c['scope']??array())===array('browser')&&$requested_scope===array('browser')&&
                $fp!==''&&$cf!==''&&!hash_equals($cf,$fp))continue;
            // A terminal browser/session-only failure with no persistent mutation
            // must never poison the next objective. Discard only its ephemeral
            // work container; site changes are never rolled back implicitly.
            if(self::terminal_nonpersistent_work($c)){
                $closed=self::abort(array('work_id'=>(string)$wid,'restore_changes'=>false,'reason'=>'terminal_nonpersistent_work_superseded'));
                if(!empty($closed['aborted']))continue;
                return new WP_Error('prstudio_work_release_failed','Previous work could not be released; inspect the original handle.',array('status'=>409,'executed'=>false,'work_id'=>(string)$wid));
            }
            if(!self::scopes_conflict((array)($c['scope']??array('wordpress')),$requested_scope))continue;
            $active_other=$c;break;
        }
        if($active_other){
            if(!self::matches_owner($active_other,$owner_hash)){
                return new WP_Error('prstudio_foreign_work_conflict',
                    'Another authorization has an overlapping, unfinished persistent change. Recover using the original authorization or the installation administrator under Tools > PR STUDIO. Unrelated browser and Local operations remain available.',
                    array('status'=>409,'executed'=>false,'mutated'=>false,'committed'=>false,'retryable'=>false,'administrator_review_required'=>true,'automatic_rollback'=>false));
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
        return self::begin(array('description'=>''!==trim($objective)?$objective:'RpSuite work','objective'=>$objective,'scope'=>$scope,'force'=>true,'_resource'=>$resource,'_owner_hash'=>$owner_hash));
    }
    public static function matches_owner( array $work, string $owner_hash ): bool {
        return empty($work['_owner_hash']) || ($owner_hash!=='' && hash_equals((string)$work['_owner_hash'],$owner_hash));
    }
    public static function work_dir( string $id ): string { return dirname(self::prechange_path($id)); }
    public static function rollback_for( string $work_id ): array {
        return self::with_lifecycle_lock(static fn()=>self::rollback_for_locked($work_id),array('restored'=>0,'failed'=>1,'available'=>false,'reason'=>'work_lifecycle_busy'));
    }
    private static function rollback_for_locked( string $work_id ): array { $w=self::get($work_id);if(!$w)return array('restored'=>0,'failed'=>0,'available'=>false,'reason'=>'work_not_found');$result=self::rollback_work($w);if(0===(int)($result['failed']??0)){$w['captured_files']=array();$w['rollback_gmt']=gmdate('c');self::save($w,false);}return$result; }
    public static function set_anti_crash( array $anti_crash ): array { return self::set_anti_crash_for((string)(self::active()['work_id']??''),$anti_crash); }
    public static function set_anti_crash_for( string $work_id, array $anti_crash ): array {
        return self::with_lifecycle_lock(static fn()=>self::set_anti_crash_for_locked($work_id,$anti_crash),array());
    }
    private static function set_anti_crash_for_locked( string $work_id, array $anti_crash ): array { $w=self::resolve($work_id);if(!$w)return array();$w['anti_crash']=$anti_crash;if('active'===(string)($w['status']??''))self::save($w,false);return$w; }

    public static function set_plan( array $workstreams, string $objective = '', string $work_id = '' ): array {
        return self::with_lifecycle_lock(static fn()=>self::set_plan_locked($workstreams,$objective,$work_id),array());
    }
    private static function set_plan_locked( array $workstreams, string $objective = '', string $work_id = '' ): array {
        $w=''!==trim($work_id)?self::get($work_id):self::active();
        if(!$w){$candidate=self::ensure_for_objective($objective,'',array('wordpress'));if(is_wp_error($candidate))return array();$w=$candidate;}
        if(!$w)return array();self::activate((string)$w['work_id']);
        $normalized=array();foreach($workstreams as $stream){if(!is_array($stream)||empty($stream['id']))continue;$workflow_id=(string)($stream['workflows'][0]['id']??'');$capability_id=(string)($stream['capabilities'][0]['id']??'');$execution=(string)($stream['execution_objective']??(''!==$workflow_id?$workflow_id:(''!==$capability_id?$capability_id:(string)($stream['query']??$stream['id']))));$row=array('id'=>sanitize_key((string)$stream['id']),'phase'=>sanitize_key((string)($stream['phase']??'current')),'status'=>'pending','query'=>sanitize_text_field((string)($stream['query']??'')),'requested_effect'=>sanitize_key((string)($stream['requested_effect']??'auto')),'execution_objective'=>sanitize_text_field($execution));if(is_array($stream['command']??null))$row['command']=$stream['command'];$normalized[]=$row;}
        $w['objective']=sanitize_text_field($objective);$w['objective_fingerprint']=self::objective_fingerprint($objective);$w['plan']=$normalized;$w['checkpoint']=array('next_index'=>0,'last_step'=>'','last_state'=>'planned','updated_gmt'=>gmdate('c'));self::save($w,false);return$w;
    }
    public static function set_completion_contract( string $work_id, array $contract ): array {
        return self::with_lifecycle_lock(static fn()=>self::set_completion_contract_locked($work_id,$contract),array());
    }
    private static function set_completion_contract_locked( string $work_id, array $contract ): array { $w=self::resolve($work_id);if(!$w)return array();$w['completion_contract']=$contract;if('active'===(string)($w['status']??''))self::save($w,false);return$w; }
    public static function checkpoint( string $step_id,string $state,array $details=array(),string $idempotency_key='' ): array { return self::checkpoint_for((string)(self::active()['work_id']??''),$step_id,$state,$details,$idempotency_key); }
    public static function checkpoint_for( string $work_id,string $step_id,string $state,array $details=array(),string $idempotency_key='',string $owner_hash='' ): array {
        return self::with_lifecycle_lock(static fn()=>self::checkpoint_for_locked($work_id,$step_id,$state,$details,$idempotency_key,$owner_hash),array('status'=>'work_lifecycle_busy','verified'=>false));
    }
    private static function checkpoint_for_locked( string $work_id,string $step_id,string $state,array $details=array(),string $idempotency_key='',string $owner_hash='' ): array {
        $w=self::get($work_id);if(!$w||'active'!==(string)($w['status']??'')||!self::matches_owner($w,$owner_hash))return array();$step_id=sanitize_key($step_id);$state=sanitize_key($state);if(!isset($w['step_journal'])||!is_array($w['step_journal']))$w['step_journal']=array();$key=''!==$idempotency_key?hash('sha256',$step_id.'|'.$idempotency_key):hash('sha256',$step_id);
        $prior=$w['step_journal'][$key]??array();
        if (($prior['details']['execution_observed']??null)===true || ($prior['details']['mutated']??null)===true ||
            in_array($prior['state']??'',array('completed','completed_unverified','awaiting_verification','verified'),true))
            $w['prior_effect_observed']=true;
        $w['step_journal'][$key]=array('step_id'=>$step_id,'state'=>$state,'details'=>$details,'gmt'=>gmdate('c'));
        foreach((array)($w['plan']??array()) as $i=>$stream){if((string)($stream['id']??'')!==$step_id)continue;$w['plan'][$i]['status']=$state;if(in_array($state,array('completed','verified','skipped'),true))$w['checkpoint']['next_index']=max((int)($w['checkpoint']['next_index']??0),$i+1);break;}$w['checkpoint']['last_step']=$step_id;$w['checkpoint']['last_state']=$state;$w['checkpoint']['last_details']=$details;$w['checkpoint']['updated_gmt']=gmdate('c');self::save($w,false);
        // A definitive pre-execution failure owns no persistent effect and must
        // not poison the next objective with an active work lock.
        if(in_array($state,array('failed','cancelled','expired','technical_error','error','interrupted'),true)&&self::terminal_nonpersistent_work($w)){
            $closed=self::abort(array('work_id'=>(string)$w['work_id'],'restore_changes'=>false,'reason'=>'definitive_pre_execution_failure'));
            if(!empty($closed['aborted']))return array_merge($w,array('status'=>'aborted_no_effect','auto_reaped'=>true));
            return array_merge($w,array('status'=>'recovery_required','auto_reaped'=>false,'closure_error'=>$closed['reason']??'unknown'));
        }
        // Verified WordPress/native mutations that have no file readback gate or
        // pending plan are complete now. File writes still finalize exclusively
        // through register_file_readback(), and visual contracts retain their
        // stronger rendered postcondition gate.
        $done=self::finalize_verified_checkpoint($w,$owner_hash);
        if(is_array($done))return $done;
        return$w;
    }

    public static function capture_original( string $relative, string $absolute ): array {
        return self::with_lifecycle_lock(static fn()=>self::capture_original_locked($relative,$absolute),array('ok'=>false,'error'=>'work_lifecycle_busy'));
    }
    private static function capture_original_locked( string $relative, string $absolute ): array {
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
        $ok=self::with_lifecycle_lock(static function()use($type,$resource,$details){self::record_change_locked($type,$resource,$details);return true;},false);
        if(!$ok)throw new RuntimeException('Work lifecycle busy during change recording.');
    }
    private static function record_change_locked( string $type,string $resource,array $details=array() ): void {
        $w=self::active();if(!$w)return;$type=sanitize_key($type);$resource=self::normalize_resource($resource);
        $w['changes'][]=array('type'=>$type,'resource'=>sanitize_text_field($resource),'details'=>$details,'gmt'=>gmdate('c'));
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
        return self::with_lifecycle_lock(static fn()=>self::register_file_readback_locked($work_id,$resource,$sha256,$complete,$consistent,$owner_hash),array('recognized'=>false,'verified'=>false,'reason'=>'work_lifecycle_busy'));
    }
    private static function register_file_readback_locked( string $work_id,string $resource,string $sha256,bool $complete=true,bool $consistent=true,string $owner_hash='' ): array {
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
        $done=self::finalize(array('work_id'=>$wid,'postcondition_verified'=>true,'connectivity_verified'=>true,'verified'=>true,'_owner_hash'=>$owner_hash));
        if(is_wp_error($done))return array('recognized'=>true,'verified'=>true,'ready'=>true,'auto_finalized'=>false,'work_id'=>$wid,'resource'=>$resource,'error'=>$done->get_error_code(),'finalization_gate'=>$w['finalization_gate']);
        return array('recognized'=>true,'verified'=>true,'ready'=>true,'auto_finalized'=>true,'work_id'=>$wid,'resource'=>$resource,'finalized_status'=>(string)($done['status']??'completed'),'completion_receipt'=>$done['completion_receipt']??array());
    }
    public static function restore_pending( string $backup_id, ?string $expected_current_sha256 = null ) {
        return self::with_lifecycle_lock(static fn()=>self::restore_pending_locked($backup_id,$expected_current_sha256),new WP_Error('prstudio_work_lifecycle_busy','Work lifecycle busy.',array('status'=>409,'executed'=>false)));
    }
    private static function restore_pending_locked( string $backup_id, ?string $expected_current_sha256 = null ) {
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
    public static function finalize( array $args = array(), bool $read_recorded_files = false ) {
        return self::with_lifecycle_lock(static fn()=>self::finalize_locked($args,$read_recorded_files),new WP_Error('prstudio_work_lifecycle_busy','Work lifecycle busy.',array('status'=>409,'executed'=>false)));
    }
    private static function finalize_locked( array $args = array(), bool $read_recorded_files = false ) {
        $wid=self::clean_id((string)($args['work_id']??''));
        if(''===$wid)return new WP_Error('prstudio_work_id_required','work_id è obbligatorio per finalizzare un lavoro.',array('status'=>400));
        $w=self::get($wid);if(!$w||'active'!==(string)($w['status']??''))return new WP_Error('prstudio_work_missing','Il work_id non identifica un lavoro attivo.',array('status'=>404,'work_id'=>$wid));
        if(self::is_redirect_operation((string)($w['checkpoint']['last_details']['capability']??'')))return new WP_Error('prstudio_redirect_evidence_required','Use finalize_redirect on the original work to verify the Rank Math row and the public response.',array('status'=>409,'work_id'=>$wid));
        if(!hash_equals((string)$w['work_id'],$wid))return new WP_Error('prstudio_work_id_mismatch','Il work_id non corrisponde al lavoro da finalizzare.',array('status'=>409,'work_id'=>$wid));
        if(!self::verification_ok($w,$args))return new WP_Error('prstudio_completion_verification_required','Il rollback temporaneo non può essere eliminato finché postcondizione e connettività richieste non sono verificate.',array('status'=>409,'work_id'=>$w['work_id'],'completion_contract'=>$w['completion_contract']??array(),'required'=>array('postcondition_verified','connectivity_verified','visual_evidence_verified_if_visual')));
        if (!empty($w['nonfile_recovery'])) {
            $nonfile=self::nonfile_observation($w);if(is_wp_error($nonfile))return $nonfile;
            $w['nonfile_readback']=$nonfile;
        }
        if ( ! empty( $w['finalization_gate']['files'] ) || ! empty( $w['finalization_gate']['expected_files'] ) ) {
            $w['finalization_gate'] = self::refresh_finalization_gate( $w );
            if ($read_recorded_files && empty($w['finalization_gate']['ready']) && class_exists('WPAIB_Files')) {
                // Verification belongs to the server. Re-read only files the
                // original work recorded, with the guarded native reader. A
                // one-byte page still streams and checks the entire file hash.
                foreach ($w['finalization_gate']['files'] as &$file) {
                    if (!is_array($file) || !empty($file['verified']) || empty($file['resource'])) continue;
                    $observed = WPAIB_Files::read_file($file['resource'], 0, 1);
                    if (!is_array($observed) || ($observed['consistent']??null)!==true ||
                        self::normalize_resource((string)($observed['path']??''))!==$file['resource'] ||
                        !is_string($observed['sha256']??null) ||
                        !hash_equals((string)($file['after_sha256']??''),$observed['sha256'])) continue;
                    $file['readback_sha256']=$observed['sha256'];
                    $file['readback_gmt']=gmdate('c');
                }
                unset($file);
                $w['finalization_gate'] = self::refresh_finalization_gate( $w );
            }
            if ( empty( $w['finalization_gate']['ready'] ) ) {
                self::save( $w, false );
                return new WP_Error( 'prstudio_file_readback_required', 'Ogni file modificato richiede una rilettura completa e coerente.', array( 'status'=>409, 'work_id'=>$wid, 'finalization_gate'=>$w['finalization_gate'] ) );
            }
        }
        $wid=(string)$w['work_id'];
        // Stage evidence before releasing either the backup or the active row.
        // Readers ignore this receipt while the work remains open.
        $w['completed_gmt']=gmdate('c');
        $w['status']='completed_with_unverified_public_check';
        $staged=self::store_completion_receipt($w,$args);
        if(empty($staged['receipt_saved']))return new WP_Error('prstudio_receipt_write_failed','Cannot persist completion evidence. Work retained.',array('status'=>503,'work_id'=>$wid,'do_not_repeat_mutation'=>true));
        if(!self::delete_prechange($wid))return new WP_Error('prstudio_prechange_delete_failed','Il rollback temporaneo non è stato eliminato; il lavoro rimane attivo.',array('status'=>500,'work_id'=>$wid));
        $w['status']='completed';$w['completed_gmt']=gmdate('c');self::remove_work($wid);$w['retention']=array('policy'=>'prechange_zero_screenshot_short_ttl','prechange_deleted'=>true,'screenshots_purged'=>0,'screenshots_ttl_seconds'=>300,'history_persisted'=>false,'backup_archive_created'=>false);
        if ( class_exists( 'WPAIB_REST' ) && method_exists( 'WPAIB_REST', 'post_finalize_consistency' ) ) {
            $w['status'] = 'completed_with_unverified_public_check';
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
            'work_id'=>$id, 'status'=>$work['status'], 'work_released'=>true,
            'verified'=>'completed' === $work['status'],
            'public_verified'=>!empty( $public['ok'] ), 'postcondition_verified'=>true,
            'completed_gmt'=>$work['completed_gmt'], 'expires_at'=>time() + self::COMPLETION_RECEIPT_TTL,
            'file_readbacks'=>$files, 'nonfile_readback'=>$work['nonfile_readback']??null, 'post_finalize_consistency'=>$public,
        );
        $owner = (string) ( $work['_owner_hash'] ?? $args['_owner_hash'] ?? '' );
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
        if ( '' === $id || '' === $owner_hash || self::get($id) ) { return array(); }
        $path = self::receipt_path( $id );
        if ( ! is_readable( $path ) ) { return array(); }
        $receipt = json_decode( (string) @file_get_contents( $path ), true );
        if ( ! is_array( $receipt ) || $id !== ( $receipt['work_id'] ?? '' ) || ! hash_equals( (string) ( $receipt['_owner_hash'] ?? '' ), $owner_hash ) ) { return array(); }
        if ( time() >= (int) ( $receipt['expires_at'] ?? 0 ) ) { @unlink( $path ); return array(); }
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

    /**
     * Explicit WordPress administrator recovery of stale, file-only work.
     * This is not an OAuth owner transfer and is not exposed as an MCP command.
     * Uncertain effects, active jobs and mismatches fail closed.
     */
    private static function administrator_recovery_allowed(): bool {
        return is_admin() && is_user_logged_in() && current_user_can('manage_options')
            && current_user_can('update_plugins') && (!is_multisite() || is_super_admin());
    }

    private static function recovery_queues_idle(): bool {
        if (!class_exists('PRSTUDIO_UC_Standalone_Gateway') || !class_exists('PRSTUDIO_UC_Store')) return false;
        $state=PRSTUDIO_UC_Standalone_Gateway::state();
        if (!isset($state['jobs'], $state['leases']) || !is_array($state['jobs']) || !is_array($state['leases'])) return false;
        foreach ($state['jobs'] as $job) {
            if (!is_array($job)) return false;
            if (!in_array((string)($job['status']??''), array('completed','failed','cancelled','dead_letter','execution_result_unverified'), true)) return false;
        }
        foreach ($state['leases'] as $lease) {
            if (!is_array($lease) || (int)($lease['expires_at']??0)>time()) return false;
        }
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) return false;
        foreach (array(PRSTUDIO_UC_Store::jobs_table(), PRSTUDIO_UC_Store::tasks_table()) as $i=>$table) {
            if (!preg_match('/^[A-Za-z0-9_]+$/D',$table)) return false;
            $statuses=$wpdb->get_col("SELECT DISTINCT status FROM $table");
            if (!is_array($statuses) || !empty($wpdb->last_error)) return false;
            foreach ($statuses as $status) {
                if ($i===0) {
                    if (!PRSTUDIO_UC_Store::terminal_job_state((string)$status)) return false;
                } elseif (!in_array(strtolower((string)$status),array('completed','failed','technical_error','cancelled','expired'),true)) return false;
            }
        }
        return true;
    }


    // Non-file recovery v1: explicit native adapters, direct database readback,
    // a bounded pre-dispatch intent, and no replay of the original mutation.
    private static function nonfile_digest(array $value): ?string {
        $json=wp_json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        return is_string($json)&&strlen($json)<=262144?hash('sha256',$json):null;
    }
    private static function nonfile_target(string $cap,array $args): ?array {
        if('legacy.direct.update-object-meta'===$cap) {
            $type=$args['object_type']??'post';$id=$args['object_id']??0;$key=$args['key']??'';
            $action=$args['action']??'set';
            $keys=array('rank_math_title','rank_math_description','rank_math_focus_keyword','_yoast_wpseo_title','_yoast_wpseo_metadesc','_wp_attachment_image_alt');
            if(array_diff(array_keys($args),array('object_type','object_id','key','action','value','expected_before'))||
                !in_array($type,array('post','term'),true)||!is_int($id)||$id<1||!in_array($key,$keys,true)||
                !in_array($action,array('set','delete'),true)||('_wp_attachment_image_alt'===$key&&'post'!==$type))return null;
            if(isset($args['expected_before'])&&!is_string($args['expected_before']))return null;
            if('delete'===$action)$values=array();
            else{
                $value=WPAIB_Enterprise::recovery_meta_value($args);
                if(null===$value)return null;
                $values=array($value);
            }
            return array('target'=>array('kind'=>'object_meta','type'=>$type,'id'=>$id,'key'=>$key),'expected'=>$values);
        }
        if('legacy.direct.upsert-term'===$cap && !array_diff(array_keys($args),array('taxonomy','id','description'))
            && is_int($args['id']??null)&&$args['id']>0 && is_string($args['taxonomy']??null)
            && taxonomy_exists($args['taxonomy']) && is_string($args['description']??null)){
            return ['target'=>['kind'=>'term_description','id'=>$args['id'],'taxonomy'=>$args['taxonomy']],
                'expected'=>['description'=>wp_kses_post($args['description'])]];
        }
        if('legacy.security-identity.settings-manage.update-settings'===$cap && count($args)===1){
            $values=$args['values']??$args['body']??null;
            if(!is_array($values)||!$values||array_diff(array_keys($values),['blogname','blogdescription']))return null;
            foreach($values as $v)if(!is_string($v)||$v===''||sanitize_text_field($v)!==$v)return null;
            return ['target'=>['kind'=>'site_identity','id'=>get_current_blog_id()],'expected'=>$values];
        }
        if('legacy.orders-customers.orders-manage.update-note'===$cap
            && !array_diff(array_keys($args),['order_id','note_id','content'])
            && is_int($args['order_id']??null)&&$args['order_id']>0 && is_int($args['note_id']??null)&&$args['note_id']>0
            && is_string($args['content']??null)&&$args['content']!==''&&sanitize_text_field($args['content'])===$args['content']){
            return ['target'=>['kind'=>'order_note','id'=>$args['order_id'],'note'=>$args['note_id']],
                'expected'=>['comment_content'=>$args['content']]];
        }
        if('legacy.direct.update-product'===$cap && (isset($args['regular_price'])||isset($args['stock_quantity']))){
            if(!is_int($args['id']??null)||$args['id']<1||array_diff(array_keys($args),['id','regular_price','stock_quantity','expected_modified_gmt'])
                ||!function_exists('wc_get_product'))return null;
            $p=wc_get_product($args['id']);
            if(!$p||$p->get_type()!=='simple'||$p->get_slug()==='')return null;
            $expected=[];
            if(array_key_exists('regular_price',$args)){
                $price=$args['regular_price'];
                if(!is_string($price)||!preg_match('/^(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,4})?$/D',$price)
                    ||$p->get_sale_price('edit')!==''||$p->get_date_on_sale_from()||$p->get_date_on_sale_to())return null;
                $expected['regular_price']=$price;
            }
            if(array_key_exists('stock_quantity',$args)){
                $stock=$args['stock_quantity'];
                if(!is_int($stock)||$stock<=max(0,(int)get_option('woocommerce_notify_no_stock_amount',0))
                    ||!$p->managing_stock()||$p->get_stock_status('edit')!=='instock')return null;
                $expected['stock_quantity']=$stock;
            }
            return ['target'=>['kind'=>'product_commerce','id'=>$args['id']],'expected'=>$expected];
        }
        if('legacy.direct.update-product'===$cap) {
            $id=$args['id']??0;
            $map=array('name'=>'post_title','description'=>'post_content','short_description'=>'post_excerpt');
            if(!is_int($id)||$id<1||array_diff(array_keys($args),array_merge(array('id','expected_modified_gmt'),array_keys($map))))return null;
            $expected=array();
            foreach($map as $arg=>$column) {
                if(!array_key_exists($arg,$args))continue;
                $value=$args[$arg];
                if(!is_string($value)||strlen($value)>8192||strpos($value,"\0")!==false||strpos($value,'\\')!==false)return null;
                if('name'===$arg){if($value===''||trim($value)!==$value||wp_strip_all_tags($value)!==$value)return null;}
                else $value=wp_kses_post($value);
                $expected[$column]=$value;
            }
            if(!$expected||!function_exists('wc_get_product'))return null;
            // Do not change the ordinary execution path for product types or
            // conditions for which this adapter has no complete verifier.
            $product=wc_get_product($id);
            if(!$product||'simple'!==$product->get_type()||$product->get_slug()==='')return null;
            return array('target'=>array('kind'=>'product_content','id'=>$id),'expected'=>$expected);
        }
        return null;
    }
    private static function nonfile_snapshot(array $target) {
        global $wpdb;
        if(!isset($wpdb)||!is_object($wpdb))return new WP_Error('prstudio_nonfile_readback','Database unavailable.');
        $id=(int)($target['id']??0);
        if($id<1)return new WP_Error('prstudio_nonfile_readback','Invalid target.');
        $kind=$target['kind']??'';
        // Fixed WordPress table identifiers; every dynamic value is prepared.
        if('object_meta'===$kind) {
            $type=$target['type']??'';$key=$target['key']??'';
            if(!in_array($type,array('post','term'),true)||!in_array($key,array('rank_math_title','rank_math_description','rank_math_focus_keyword','_yoast_wpseo_title','_yoast_wpseo_metadesc','_wp_attachment_image_alt'),true))return new WP_Error('prstudio_nonfile_readback','Unsupported metadata target.');
            if('post'===$type){
                $identity=$wpdb->get_results($wpdb->prepare("SELECT ID,post_type,post_status FROM {$wpdb->posts} WHERE ID=%d",$id),ARRAY_A);
                $table=$wpdb->postmeta;$col='post_id';
            }else{
                $identity=$wpdb->get_results($wpdb->prepare("SELECT term_id,term_taxonomy_id,taxonomy FROM {$wpdb->term_taxonomy} WHERE term_id=%d ORDER BY term_taxonomy_id LIMIT 2",$id),ARRAY_A);
                $table=$wpdb->termmeta;$col='term_id';
            }
            if(!is_array($identity)||count($identity)!==1||!empty($wpdb->last_error)||('post'===$type&&'_wp_attachment_image_alt'===$key&&'attachment'!==$identity[0]['post_type']))return new WP_Error('prstudio_nonfile_readback','Missing or ambiguous object.');
            $rows=$wpdb->get_results($wpdb->prepare("SELECT meta_key,meta_value FROM {$table} WHERE {$col}=%d AND meta_key=%s ORDER BY meta_id LIMIT 2",$id,$key),ARRAY_A);
            if(!is_array($rows)||count($rows)>1||!empty($wpdb->last_error))return new WP_Error('prstudio_nonfile_readback','Duplicate or unreadable metadata.');
            $values=array();
            if($rows){
                $v=$rows[0]['meta_value'];
                if($rows[0]['meta_key']!==$key||!is_string($v)||strlen($v)>8192||is_serialized($v,false))return new WP_Error('prstudio_nonfile_readback','Unsupported metadata representation.');
                $values[]=$v;
            }
            return array('identity'=>$identity,'values'=>$values);
        }
        if('term_description'===$kind){
            $row=$wpdb->get_row($wpdb->prepare("SELECT t.term_id,t.name,t.slug,tt.term_taxonomy_id,tt.taxonomy,tt.description,tt.parent FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id=t.term_id WHERE t.term_id=%d AND tt.taxonomy=%s",$id,$target['taxonomy']??''),ARRAY_A);
            if(!$row||$wpdb->last_error||$row['taxonomy']!==$target['taxonomy'])return new WP_Error('prstudio_nonfile_readback','Term identity unavailable.');
            return ['row'=>$row];
        }
        if('site_identity'===$kind){
            $row=[];
            foreach(['blogname','blogdescription'] as $name){
                $value=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$name));
                if($wpdb->last_error||$id!==get_current_blog_id()||!is_string($value)||is_serialized($value,false))return new WP_Error('prstudio_nonfile_readback','Cannot verify site identity.');
                $row[$name]=$value;
            }
            return ['row'=>$row];
        }
        if('order_note'===$kind){
            $row=$wpdb->get_row($wpdb->prepare("SELECT comment_ID,comment_post_ID,comment_type,comment_content,comment_approved,user_id FROM {$wpdb->comments} WHERE comment_ID=%d AND comment_post_ID=%d AND comment_type='order_note'",$target['note']??0,$id),ARRAY_A);
            if(!$row||$wpdb->last_error||!function_exists('wc_get_order')||!wc_get_order($id))return new WP_Error('prstudio_nonfile_readback','Order or matching note unavailable.');
            return ['row'=>$row];
        }
        if(in_array($kind,['product_content','product_commerce'],true)){
            $row=$wpdb->get_row($wpdb->prepare("SELECT ID,post_type,post_status,post_title,post_content,post_excerpt,post_name,post_parent,post_author,menu_order FROM {$wpdb->posts} WHERE ID=%d",$id),ARRAY_A);
            if(!is_array($row)||!empty($wpdb->last_error)||'product'!==$row['post_type']||empty($row['post_name'])||!class_exists('WooCommerce'))return new WP_Error('prstudio_nonfile_readback','Existing WooCommerce product required.');
            $product=wc_get_product($id);
            if(!$product||'simple'!==$product->get_type())return new WP_Error('prstudio_nonfile_readback','Only simple product content is supported.');
            $meta=$wpdb->get_results($wpdb->prepare("SELECT meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN ('_sku','_global_unique_id','_regular_price','_sale_price','_price','_stock','_stock_status','_manage_stock','_backorders','_tax_status','_tax_class','_product_attributes','_thumbnail_id','_product_image_gallery','_sale_price_dates_from','_sale_price_dates_to') ORDER BY meta_key,meta_id LIMIT 129",$id),ARRAY_A);
            if(!is_array($meta)||count($meta)>128||!empty($wpdb->last_error))return new WP_Error('prstudio_nonfile_readback','Product critical metadata unavailable.');
            $terms=$wpdb->get_col($wpdb->prepare("SELECT term_taxonomy_id FROM {$wpdb->term_relationships} WHERE object_id=%d ORDER BY term_taxonomy_id LIMIT 257",$id));
            if(!is_array($terms)||count($terms)>256||!empty($wpdb->last_error))return new WP_Error('prstudio_nonfile_readback','Product taxonomy state unavailable.');
            $lookup=$wpdb->prefix.'wc_product_meta_lookup';
            $critical=$wpdb->get_row($wpdb->prepare("SELECT product_id,sku,min_price,max_price,stock_quantity,stock_status FROM {$lookup} WHERE product_id=%d",$id),ARRAY_A);
            if(!is_array($critical)||!empty($wpdb->last_error))return new WP_Error('prstudio_nonfile_readback','Product lookup unavailable.');
            if($kind==='product_commerce'&&count(array_unique(array_column($meta,'meta_key')))!==count($meta))
                return new WP_Error('prstudio_nonfile_readback','Ambiguous product metadata.');
            return array('row'=>$row,'critical_meta'=>$meta,'terms'=>$terms,'lookup'=>$critical);
        }
        return new WP_Error('prstudio_nonfile_readback','Unknown recovery adapter.');
    }
    private static function nonfile_observation(array $w) {
        $proof=$w['nonfile_recovery']??null;
        if(!is_array($proof)||1!==($proof['version']??0)||!preg_match('/^[a-f0-9]{64}$/D',(string)($w['_owner_hash']??''))||!empty($w['state_compacted'])||
            !empty($w['captured_files'])||!empty($w['changes'])||!empty($w['finalization_gate']['expected_files'])||!empty($w['plan'])||
            !preg_match('/^[a-f0-9]{64}$/D',(string)($proof['expected_digest']??''))||
            !preg_match('/^[a-f0-9]{64}$/D',(string)($proof['before_digest']??'')))return new WP_Error('prstudio_nonfile_uncertain','Missing, mixed or unsupported non-file evidence.');
        $target=(array)($proof['target']??array());
        $cap=$proof['capability']??'';
        $adapters=[
            'legacy.direct.update-object-meta'=>['object_meta'],
            'legacy.direct.update-product'=>['product_content','product_commerce'],
            'legacy.direct.upsert-term'=>['term_description'],
            'legacy.security-identity.settings-manage.update-settings'=>['site_identity'],
            'legacy.orders-customers.orders-manage.update-note'=>['order_note'],
        ];
        if(!in_array($target['kind']??'', $adapters[$cap]??[],true))return new WP_Error('prstudio_nonfile_uncertain','Adapter mismatch.');
        $a=self::nonfile_snapshot($target);if(is_wp_error($a))return $a;
        $first=self::nonfile_digest($a);
        $b=self::nonfile_snapshot($target);if(is_wp_error($b))return $b;
        $second=self::nonfile_digest($b);
        if(!$first||!$second||!hash_equals($first,$second)||!hash_equals($proof['expected_digest'],$second))return new WP_Error('prstudio_nonfile_mismatch','Current persisted state does not match the recorded target. No replay or automatic rollback.');
        return array('target'=>$target,'sha256'=>$second,'postcondition_verified'=>true,'execution_attribution_verified'=>false,'observed_gmt'=>gmdate('c'));
    }
    public static function execute_nonfile_recoverable(string $work_id,string $owner,string $cap,array $args,callable $execute) {
        $target=self::nonfile_target($cap,$args);
        $reservation=self::get($work_id)['_resource']??'';
        if($reservation!==''&&self::target_resource($target['target']??array())!==$reservation)
            return new WP_Error('prstudio_work_resource_mismatch','Adapted arguments changed the reserved resource.',array('status'=>409,'executed'=>false,'mutated'=>false));
        if($target){
            $contract=PRSTUDIO_UC_Capability_Registry::get($cap);
            if(!$contract||!empty($contract['read_only'])||PRSTUDIO_UC_Schema_Validator::validate($args,(array)$contract['input_schema']))return $execute();
        }
        // Unknown/compound effects retain their existing behavior and cannot
        // be administratively finalized by this adapter.
        if(!$target||$work_id===''||$owner==='')return $execute();
        return self::with_lifecycle_lock(static function()use($work_id,$owner,$cap,$args,$target,$execute){
            $w=self::get($work_id);
            if(!$w||'active'!==($w['status']??'')||empty($w['_owner_hash'])||!self::matches_owner($w,$owner))return new WP_Error('prstudio_nonfile_owner','Original authorized active work required.',array('status'=>409,'executed'=>false,'mutated'=>false));
            if(!empty($w['nonfile_recovery'])||!empty($w['recovery_required']))return new WP_Error('prstudio_nonfile_pending','Previous effect requires readback, not replay.',array('status'=>409,'executed'=>false,'mutated'=>false,'do_not_repeat_mutation'=>true));
            // Do not infer completion of a plan containing other effects.
            if(!empty($w['plan'])||!empty($w['step_journal'])||!empty($w['changes'])||!empty($w['captured_files'])||!empty($w['completion_contract']['visual_evidence_required'])||'visual_change'===($w['completion_contract']['type']??''))return $execute();
            $before=self::nonfile_snapshot($target['target']);
            if(is_wp_error($before))return new WP_Error('prstudio_nonfile_prepare_failed',$before->get_error_message(),array('status'=>409,'executed'=>false,'mutated'=>false));
            if('object_meta'===$target['target']['kind']){
                // Preserve the executor's existing expected-before error.
                if(isset($args['expected_before'])&&$args['expected_before']!==($before['values'][0]??''))return new WP_Error('wpaib_meta_conflict','Valore meta cambiato.',array('status'=>409,'executed'=>false,'mutated'=>false));
                $expected=$before;$expected['values']=$target['expected'];
            }else{
                if(!empty($args['expected_modified_gmt'])){
                    global $wpdb;
                    $raw_modified=$wpdb->get_var($wpdb->prepare("SELECT post_modified_gmt FROM {$wpdb->posts} WHERE ID=%d",$target['target']['id']));
                    $modified=is_string($raw_modified)?strtotime($raw_modified.' UTC'):false;
                    if(!$modified||!empty($wpdb->last_error)||gmdate(DATE_ATOM,$modified)!==(string)$args['expected_modified_gmt'])return new WP_Error('wpaib_product_conflict','Prodotto modificato nel frattempo.',array('status'=>409,'executed'=>false,'mutated'=>false));
                }
                $expected=$before;
                if($target['target']['kind']==='product_commerce'){
                    $meta=array_column($before['critical_meta'],'meta_value','meta_key');
                    $changes=[];
                    if(isset($target['expected']['regular_price'])){
                        if(!isset($meta['_price'],$meta['_regular_price'])||($meta['_sale_price']??'')!==''||$meta['_price']!==$meta['_regular_price']
                            ||!empty($meta['_sale_price_dates_from'])||!empty($meta['_sale_price_dates_to']))
                            return new WP_Error('prstudio_nonfile_prepare_failed','Price basis changed.', ['executed'=>false,'mutated'=>false]);
                        $price=$target['expected']['regular_price'];
                        $changes['_price']=$changes['_regular_price']=$price;
                        $expected['lookup']['min_price']=$expected['lookup']['max_price']=explode('.',$price)[0].'.'.str_pad(explode('.',$price)[1]??'',4,'0');
                    }
                    if(isset($target['expected']['stock_quantity'])){
                        if(!isset($meta['_stock'])||($meta['_manage_stock']??'')!=='yes'||($meta['_stock_status']??'')!=='instock')
                            return new WP_Error('prstudio_nonfile_prepare_failed','Stock basis changed.', ['executed'=>false,'mutated'=>false]);
                        $changes['_stock']=$expected['lookup']['stock_quantity']=(string)$target['expected']['stock_quantity'];
                    }
                    foreach($expected['critical_meta'] as $index=>$pair)
                        if(isset($changes[$pair['meta_key']]))$expected['critical_meta'][$index]['meta_value']=$changes[$pair['meta_key']];
                }else foreach($target['expected'] as $k=>$v)$expected['row'][$k]=$v;
            }
            $b=self::nonfile_digest($before);$e=self::nonfile_digest($expected);
            if(!$b||!$e)return new WP_Error('prstudio_nonfile_prepare_failed','Cannot persist bounded evidence.',array('status'=>409,'executed'=>false,'mutated'=>false));
            // Already-satisfied targets follow normal verification, but are
            // not eligible for crash recovery based on a claimed mutation.
            if(hash_equals($b,$e))return $execute();
            $proof=array('version'=>1,'capability'=>$cap,'target'=>$target['target'],'before_digest'=>$b,'expected_digest'=>$e,'prepared_gmt'=>gmdate('c'));
            $w['nonfile_recovery']=$proof;
            self::save($w,false);
            // Verify persisted option bytes before starting any effect.
            global $wpdb;
            $raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",self::WORKS_OPTION));
            $persisted=is_string($raw)?maybe_unserialize($raw):null;
            if(!is_array($persisted)||($persisted[$work_id]['nonfile_recovery']??null)!==$proof||!empty($wpdb->last_error))return new WP_Error('prstudio_nonfile_prepare_failed','Evidence persistence could not be verified.',array('status'=>503,'executed'=>false,'mutated'=>false));
            // The same server-owned callback is executed once, inside the lifecycle
            // lock. A lost response leaves only intent and evidence, never replayable credentials.
            $result=$execute();
            if(is_wp_error($result)){
                $d=(array)$result->get_error_data();
                $current=self::nonfile_snapshot($target['target']);
                if(false===($d['executed']??null)&&false===($d['mutated']??false)&&!is_wp_error($current)&&self::nonfile_digest($current)===$b){
                    $latest=self::get($work_id);if(($latest['nonfile_recovery']??null)===$proof){unset($latest['nonfile_recovery']);self::save($latest,false);}
                }
                return $result;
            }
            $observed=self::nonfile_observation(self::get($work_id));
            if(is_wp_error($observed))return new WP_Error('prstudio_nonfile_mismatch','Native write returned but independent persisted state is unverified.',array('status'=>409,'do_not_repeat_mutation'=>true,'readback_required_before_retry'=>true,'retryable'=>false,'work_id'=>$work_id));
            return $result;
        },new WP_Error('prstudio_work_lifecycle_busy','Work lifecycle busy.',array('status'=>409,'executed'=>false,'mutated'=>false)));
    }
    private static function administrator_nonfile_preview(array $w) {
        $proof=(array)$w['nonfile_recovery'];
        $stamp=strtotime((string)($proof['prepared_gmt']??''));
        $last=strtotime((string)($w['checkpoint']['updated_gmt']??''));
        if(!$stamp||max($stamp,(int)$last)>time()-self::PRECHANGE_MAX_AGE)return new WP_Error('prstudio_admin_recovery_recent','Recovery is not available for a recent non-file effect.');
        if(($proof['before_digest']??'')===($proof['expected_digest']??''))return new WP_Error('prstudio_nonfile_uncertain','No distinct effect to reconcile.');
        $observed=self::nonfile_observation($w);if(is_wp_error($observed))return $observed;
        if(!self::recovery_queues_idle())return new WP_Error('prstudio_admin_recovery_busy','Execution queues are not idle or cannot be verified.');
        $fingerprint=self::nonfile_digest(array('work_id'=>$w['work_id'],'objective'=>$w['objective_fingerprint']??'','proof'=>$proof,'checkpoint'=>$w['checkpoint']??array(),'observed_sha256'=>$observed['sha256']));
        if(!$fingerprint)return new WP_Error('prstudio_nonfile_uncertain','Recovery fingerprint unavailable.');
        return array('work_id'=>$w['work_id'],'objective'=>(string)($w['objective']??''),'kind'=>'nonfile','files'=>array(),'nonfile'=>array('target'=>$observed['target'],'sha256'=>$observed['sha256'],'execution_attribution_verified'=>false),'fingerprint'=>$fingerprint);
    }

    public static function administrator_recovery_candidates(): array {
        if (!self::administrator_recovery_allowed()) return array();
        $out=array();
        foreach (self::all_works() as $id=>$w) {
            if (is_array($w) && 'active'===($w['status']??'') && !empty($w['recovery_required'])) {
                $out[]=array('work_id'=>(string)$id,'objective'=>(string)($w['objective']??''));
            }
        }
        return $out;
    }

    public static function administrator_recovery_preview(string $work_id) {
        if (!self::administrator_recovery_allowed()) return new WP_Error('prstudio_admin_recovery_forbidden','Administrator recovery requires a WordPress installation administrator.');
        if (!preg_match('/^work_[0-9]{8}_[0-9]{6}_[a-f0-9]{12}$/D',$work_id)) return new WP_Error('prstudio_admin_recovery_id_invalid','Invalid work identifier.');
        $w=self::get($work_id);
        if (!$w || 'active'!==($w['status']??'') || empty($w['recovery_required'])) return new WP_Error('prstudio_admin_recovery_not_stale','No active recovery-required work.');
        $contract=(array)($w['completion_contract']??array());
        if (!empty($contract['visual_evidence_required']) || 'visual_change'===($contract['type']??'')) return new WP_Error('prstudio_admin_recovery_visual','Visual verification must be completed through the original work.');
        foreach ((array)($w['plan']??array()) as $row) {
            if (!is_array($row) || !in_array((string)($row['status']??''),array('completed','verified','skipped'),true)) return new WP_Error('prstudio_admin_recovery_plan','Unfinished plan requires explicit reconciliation.');
        }
        if(!empty($w['nonfile_recovery']))return self::administrator_nonfile_preview($w);
        $checkpoint=(array)($w['checkpoint']??array());
        $details=(array)($checkpoint['last_details']??array());
        if (empty($details['execution_observed']) || empty($details['mutated']) || 'executed_unverified'!==($details['write_outcome']??'')) return new WP_Error('prstudio_admin_recovery_uncertain','Missing evidence of an executed file write.');
        $time=strtotime((string)($checkpoint['updated_gmt']??''));
        if (!$time || $time>time()-self::PRECHANGE_MAX_AGE) return new WP_Error('prstudio_admin_recovery_recent','Recovery is not available for a recently executed work.');
        $files=(array)($w['finalization_gate']['files']??array());
        $captured=(array)($w['captured_files']??array());
        $changes=(array)($w['changes']??array());
        if (!$files || !$changes || count($files)!==count($captured) || count($files)!==(int)($w['finalization_gate']['expected_files']??0)) return new WP_Error('prstudio_admin_recovery_incomplete','Incomplete file evidence.');
        $last=array();
        foreach ($changes as $change) {
            if (!is_array($change) || 'file_write'!==($change['type']??'') || empty($change['resource']) || empty($change['details']['after_sha256'])) return new WP_Error('prstudio_admin_recovery_mixed','Mixed or unknown changes cannot be closed by file recovery.');
            $last[(string)$change['resource']]=(string)$change['details']['after_sha256'];
            $stamp=strtotime((string)($change['gmt']??''));
            if (!$stamp || $stamp>time()-self::PRECHANGE_MAX_AGE) return new WP_Error('prstudio_admin_recovery_recent','A recent file change requires normal verification.');
        }
        if (count($last)!==count($files)) return new WP_Error('prstudio_admin_recovery_incomplete','Untracked change.');
        $base=realpath(ABSPATH);
        if (false===$base) return new WP_Error('prstudio_admin_recovery_root','WordPress root unavailable.');
        $base=rtrim(wp_normalize_path($base),'/').'/';
        $observed=array();
        foreach ($files as $key=>$row) {
            $resource=(string)($row['resource']??'');
            $expected=(string)($row['after_sha256']??'');
            if ($resource==='' || !preg_match('/^[a-f0-9]{64}$/D',$expected) || hash('sha256',$resource)!==$key
                || ($last[$resource]??'')!==$expected || ($captured[$key]['path']??'')!==$resource
                || str_starts_with($resource,'/') || strpos($resource,'\\')!==false || preg_match('~(?:^|/)\.\.?(?:/|$)~',$resource)) return new WP_Error('prstudio_admin_recovery_evidence','Invalid or conflicting file evidence.');
            $resolved=realpath($base.$resource);
            if (false===$resolved || wp_normalize_path($resolved)!==$base.$resource || !is_file($resolved) || !is_readable($resolved)) return new WP_Error('prstudio_admin_recovery_path','Recovery file is not a regular file inside WordPress.');
            clearstatcache(true,$resolved);
            $size=filesize($resolved);
            if (false===$size || $size>self::PRECHANGE_MAX_BYTES) return new WP_Error('prstudio_admin_recovery_size','Recovery file exceeds the bounded verification size.');
            $before=hash_file('sha256',$resolved);
            clearstatcache(true,$resolved);
            $after=hash_file('sha256',$resolved);
            if (!is_string($before) || !is_string($after) || !hash_equals($expected,$before) || !hash_equals($before,$after) || filesize($resolved)!==$size) return new WP_Error('prstudio_admin_recovery_hash','Current file does not match the recorded write. Preserve rollback and investigate.');
            $observed[$key]=array('resource'=>$resource,'sha256'=>$after,'bytes'=>$size);
        }
        if (!self::recovery_queues_idle()) return new WP_Error('prstudio_admin_recovery_busy','Execution queues are not idle or cannot be verified.');
        $fingerprint=hash('sha256',wp_json_encode(array($work_id,$w['objective_fingerprint']??'',$captured,$changes,$checkpoint,$contract,$observed)));
        return array('work_id'=>$work_id,'objective'=>(string)($w['objective']??''),'files'=>$observed,'fingerprint'=>$fingerprint);
    }

    public static function administrator_finalize_file_recovery(string $work_id,string $fingerprint,string $nonce,bool $reviewed) {
        if (!self::administrator_recovery_allowed() || !$reviewed || !wp_verify_nonce($nonce,'prstudio_admin_recover:'.$work_id.':'.$fingerprint)) return new WP_Error('prstudio_admin_recovery_forbidden','Administrator review and valid nonce required.');
        return self::with_lifecycle_lock(static function() use ($work_id,$fingerprint) {
            $preview=self::administrator_recovery_preview($work_id);
            if (is_wp_error($preview)) return $preview;
            if (!hash_equals($preview['fingerprint'],$fingerprint)) return new WP_Error('prstudio_admin_recovery_changed','Work changed after review. Reload and verify again.');
            $w=self::get($work_id);
            if (!$w || 'active'!==($w['status']??'') || empty($w['recovery_required'])) return new WP_Error('prstudio_admin_recovery_changed','Work no longer eligible.');
            if('nonfile'===($preview['kind']??''))return self::finalize(array('work_id'=>$work_id,'postcondition_verified'=>true,'connectivity_verified'=>true,'public_url'=>home_url('/'),'_owner_hash'=>(string)($w['_owner_hash']??'')));
            foreach ($preview['files'] as $key=>$row) {
                $w['finalization_gate']['files'][$key]['readback_sha256']=$row['sha256'];
                $w['finalization_gate']['files'][$key]['readback_gmt']=gmdate('c');
            }
            $w['finalization_gate']=self::refresh_finalization_gate($w);
            if (empty($w['finalization_gate']['ready'])) return new WP_Error('prstudio_admin_recovery_hash','Final file verification failed.');
            self::save($w,false);
            // Keep the original owner binding. This is an administrative finalization,
            // not a grant to read or impersonate another OAuth client.
            return self::finalize(array('work_id'=>$work_id,'postcondition_verified'=>true,'connectivity_verified'=>true,'public_url'=>home_url('/'),'_owner_hash'=>(string)($w['_owner_hash']??'')));
        },new WP_Error('prstudio_admin_recovery_busy','Another work lifecycle operation is running.'),0);
    }

    public static function abort( array $args = array() ): array {
        return self::with_lifecycle_lock(static fn()=>self::abort_locked($args),array('aborted'=>false,'reason'=>'work_lifecycle_busy'));
    }
    private static function abort_locked( array $args = array() ): array {
        $wid=self::clean_id((string)($args['work_id']??''));$w=''!==$wid?self::get($wid):self::active();if(!$w)return array('aborted'=>false,'reason'=>'no_active_work');$wid=(string)$w['work_id'];
        // Cancelling a work session must not silently undo already-applied site changes.
        $restore=!empty($args['restore_changes']);
        $rollback=$restore?self::rollback_work($w):array('restored'=>0,'failed'=>0,'available'=>is_file(self::prechange_path($wid)),'discarded'=>true);
        if($restore&&0<(int)($rollback['failed']??0))return array('aborted'=>false,'reason'=>'rollback_failed','work_id'=>$wid,'rollback'=>$rollback);
        if(!self::delete_prechange($wid))return array('aborted'=>false,'reason'=>'prechange_delete_failed','work_id'=>$wid,'rollback'=>$rollback);
        self::remove_work($wid);return array('aborted'=>true,'work_id'=>$wid,'rollback'=>$rollback,'rollback_container_deleted'=>true,'screenshots_ttl_seconds'=>300);
    }
    public static function cleanup_stale_prechange( int $max_age = self::PRECHANGE_MAX_AGE ): int {
        return self::with_lifecycle_lock(static fn()=>self::cleanup_stale_prechange_locked($max_age),0);
    }
    private static function cleanup_stale_prechange_locked( int $max_age = self::PRECHANGE_MAX_AGE ): int {
        $receipt_area = PRSTUDIO_UC_Storage::ephemeral_area( self::COMPLETION_RECEIPT_AREA );
        foreach ( array_merge( glob( $receipt_area . '/*.json' ) ?: array(), glob( $receipt_area . '/*.json.lock' ) ?: array() ) as $receipt ) {
            if ( (int) @filemtime( $receipt ) <= time() - self::COMPLETION_RECEIPT_TTL ) { @unlink( $receipt ); }
        }
        $marked=0;$threshold=time()-max(300,$max_age);
        foreach(self::all_works() as $wid=>$w){
            if(!is_array($w)||'active'!==($w['status']??''))continue;
            $p=self::prechange_path((string)$wid);
            $proof=(array)($w['nonfile_recovery']??array());
            $prepared=strtotime((string)($proof['prepared_gmt']??''));
            $checkpoint=strtotime((string)($w['checkpoint']['updated_gmt']??''));
            $stale_nonfile=$proof&&$prepared&&max($prepared,(int)$checkpoint)<$threshold;
            if(!$stale_nonfile&&(!is_file($p)||(int)@filemtime($p)>=$threshold))continue;
            // Age alone is never authority to restore or discard rollback material.
            // Preserve both the modified files and the prechange until a human or
            // verified postcondition explicitly finalizes/aborts the work.
            if(!empty($w['recovery_required']))continue;
            $w['recovery_required']=true;$w['automatic_rollback']=false;$w['recovery_detected_gmt']=gmdate('c');
            if(isset($w['finalization_gate'])&&is_array($w['finalization_gate'])){$w['finalization_gate']['state']='recovery_required';$w['finalization_gate']['ready']=false;$w['finalization_gate']['updated_gmt']=gmdate('c');}
            self::save($w,false);$marked++;
        }
        return$marked;
    }
}
