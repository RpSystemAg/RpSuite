<?php
if(!defined('ABSPATH')&&!defined('PRSTUDIO_UC_TESTING'))exit;
/**
 * R89 durable flow checkpoints. No replay on uncertain dispatch.
 * Identity is server-side HMAC of authenticated client and caller's request_id.
 * Normalization and original task evidence remain owned by MCP_V5.
 */
final class PRSTUDIO_UC_Flow_Continuation {
    private static function owner(array $auth): string {
        $id=trim((string)($auth['client_id']??''));
        return $id!==''?hash_hmac('sha256',$id,wp_salt('auth').'|rpsuite-r89-flow-owner'):'';
    }
    public static function key(string $request_id,array $auth): string {
        $owner=self::owner($auth);
        if(!$owner||!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/',$request_id))return '';
        return 'prstudio_r89_flow_'.hash_hmac('sha256',$request_id,$owner);
    }
    public static function fetch(string $key): ?array {
        $r=$key!==''?get_option($key,false):false;
        return is_array($r)&&($r['schema']??'')==='r89'?$r:null;
    }
    public static function begin(string $request_id,array $auth,array $steps,array $args): array {
        $key=self::key($request_id,$auth);
        if(!$key)return array('ok'=>false,'reason'=>'authenticated_request_id_required');
        $owner=self::owner($auth);
        $digest=hash('sha256',wp_json_encode(array('steps'=>$steps,'scope'=>(string)($args['workflow_id']??''),'authorization'=>!empty($args['authorize_storage_snapshot_write']))));
        $record=array('schema'=>'r89','owner'=>$owner,'request_id'=>$request_id,'fingerprint'=>$digest,
            'state'=>'starting','created_at'=>time(),'lease_until'=>time()+120,'revision'=>1,
            'steps'=>$steps,'args'=>array_intersect_key($args,array_flip(array('authorize_storage_snapshot_write','work_id','idempotency_key','workflow_id'))),
            'cursor'=>0,'rows'=>array(),'vars'=>array(),'handle'=>array(),'result'=>null);
        if(strlen(wp_json_encode($record))>140000)return array('ok'=>false,'reason'=>'checkpoint_too_large');
        if(add_option($key,$record,'','no'))return array('ok'=>true,'created'=>true,'key'=>$key,'record'=>$record);
        $current=self::fetch($key);
        if(!$current||!hash_equals((string)($current['owner']??''),$owner))return array('ok'=>false,'reason'=>'owner_mismatch');
        if(!hash_equals((string)$current['fingerprint'],$digest))return array('ok'=>false,'reason'=>'request_id_payload_conflict');
        return array('ok'=>true,'created'=>false,'key'=>$key,'record'=>$current);
    }
    /** Compare-and-swap. WordPress MySQL option row is unique and serialized.
     * On failed comparison the lease is not acquired; never retry effects.
     */
    public static function cas(string $key,array $old,array $new): bool {
        if($key==='')return false;
        $new['revision']=((int)($old['revision']??0))+1;
        if(defined('PRSTUDIO_UC_TESTING')&&function_exists('r89_test_cas'))return r89_test_cas($key,$old,$new);
        global $wpdb;
        if(!isset($wpdb)||!is_object($wpdb)||empty($wpdb->options))return false;
        $before=maybe_serialize($old);$after=maybe_serialize($new);
        $sql=$wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND option_value=%s",$after,$key,$before);
        $changed=$wpdb->query($sql);
        if(1===(int)$changed){
            wp_cache_delete($key,'options');
            wp_cache_delete('notoptions','options');
            return true;
        }
        return false;
    }
    public static function record_result(string $key,array $old,array $value,array $rows,int $cursor,array $vars): bool {
        $next=$old;
        $next['rows']=$rows;$next['cursor']=$cursor;$next['vars']=$vars;
        $next['result']=$value;
        $next['state']=($value['status']??'')==='waiting_external'?'waiting':((!empty($value['ok'])&&($value['terminal']??true)!==false)?'completed':'blocked');
        $next['lease_until']=0;
        $next['handle']=array();
        if($next['state']==='waiting'){
            $kind=!empty($value['original_task_id'])?'browser_task':(!empty($value['original_job_id'])?'gateway_job':'');
            $id=(string)($kind==='browser_task'?($value['original_task_id']??''):($value['original_job_id']??''));
            if(!$id||!$kind)return false;
            $next['handle']=array('kind'=>$kind,'id'=>$id);
        }
        return self::cas($key,$old,$next);
    }
    public static function claim_resume(string $request_id,array $auth): array {
        $key=self::key($request_id,$auth);
        $r=self::fetch($key);
        if(!$r||!hash_equals((string)($r['owner']??''),self::owner($auth)))return array('ok'=>false,'reason'=>'checkpoint_not_found_or_owner_mismatch');
        if(($r['state']??'')==='completed')return array('ok'=>true,'terminal'=>true,'key'=>$key,'record'=>$r);
        if(($r['state']??'')==='blocked')return array('ok'=>false,'reason'=>'previous_execution_blocked_no_replay');
        if(($r['state']??'')==='starting'||($r['state']??'')==='dispatching')
            return array('ok'=>false,'reason'=>'dispatch_in_progress_or_uncertain_do_not_replay');
        if(($r['state']??'')==='polling'&&time()<=(int)($r['lease_until']??0))
            return array('ok'=>false,'reason'=>'already_polling');
        if(!in_array((string)$r['state'],array('waiting','polling'),true))return array('ok'=>false,'reason'=>'invalid_checkpoint_state');
        $next=$r;$next['state']='polling';$next['lease_until']=time()+25;
        if(!self::cas($key,$r,$next))return array('ok'=>false,'reason'=>'checkpoint_claim_conflict');
        $next['revision']=(int)$r['revision']+1;
        return array('ok'=>true,'terminal'=>false,'key'=>$key,'record'=>$next);
    }
}
