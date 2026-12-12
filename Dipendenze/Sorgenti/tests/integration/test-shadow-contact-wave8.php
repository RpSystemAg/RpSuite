<?php
declare(strict_types=1);
// Persistent-effect checks. Run only on the dedicated synthetic DB.
if(PHP_SAPI!=='cli'||$argc!==4)exit(2);
require $argv[1];
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||DB_HOST!=='127.0.0.1:39473'||!in_array(wp_parse_url(home_url(),PHP_URL_HOST),['localhost','127.0.0.1'],true)||!class_exists('WC_Product_Simple'))throw new RuntimeException('isolated fixture required');
$phase=$argv[2];$statefile=$argv[3];$option='prstudio_agency_semantic_state_v10';
$rpc=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'dispatch_rpc');
$auth=['client_id'=>'shadow-wave8-'.substr(hash('sha256',$statefile),0,24),'scope'=>'prstudio.read prstudio.write','scopes'=>['wp_ai_bridge.read','wp_ai_bridge.write']];
global $wpdb;
$countTasks=static fn()=>(int)$wpdb->get_var('SELECT COUNT(*) FROM '.PRSTUDIO_UC_Store::tasks_table());
$baseline=$countTasks();$fail=0;
function observe($op,$ok,$stage){global $fail;if(!$ok)$fail++;echo 'OBSERVATION ',json_encode(['op'=>$op,'stage'=>$stage,'pass'=>(bool)$ok],JSON_THROW_ON_ERROR),PHP_EOL;}
$invoke=static function($name,$args)use($rpc,$auth){return $rpc->invoke(null,['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>$args]],$auth);};
$run=static function($op,$payload,$read,$negative=false)use($invoke,$countTasks,$baseline,$statefile){
    $cap='legacy.direct.'.str_replace('_','-',$op);
    $wire=$invoke('prstudio_command',['domain'=>'operations','operation_kind'=>'capability','operation'=>$cap,'args'=>['execution_mode'=>'run','payload'=>$payload],'read_only'=>$read,'idempotency_key'=>wp_generate_uuid4(),'objective'=>'Synthetic wave8 contact scheduling '.basename($statefile)]);
    $e=$wire['result']['structuredContent']??[];
    for($i=0;$i<12&&($e['terminal']??true)===false;$i++){
        $next=$e['next_action']??[];if(($next['tool']??'')!=='prstudio_job')break;
        $wire=$invoke('prstudio_job',$next['arguments']);$e=$wire['result']['structuredContent']??[];
    }
    $backend=$e['result']??[];$inner=$backend['result']??[];$d=$backend['data']??($inner['result']??$inner);if(!is_array($d))$d=[];
    $out=$d['job']['result']['output']??$d;
    $ok=$countTasks()===$baseline&&($negative?(($e['ok']??null)===false&&!($e['verified']??false)):(($e['ok']??false)===true&&($e['terminal']??false)===true&&($e['verified']??false)===true&&($e['executor']??null)==='wordpress_native'&&($e['resolved_operation']??null)===$cap));
    observe($op,$ok,$negative?'denial':'dispatch');
    echo 'ROUTING ',json_encode(['op'=>$op,'ok'=>$ok,'status'=>$e['status']??null,'error'=>$e['error']['code']??$wire['error']['code']??null,'keys'=>array_keys($out)],JSON_THROW_ON_ERROR),PHP_EOL;
    return $out;
};
$save=static function($s)use($statefile){if(file_put_contents($statefile,json_encode($s,JSON_THROW_ON_ERROR),LOCK_EX)===false)throw new RuntimeException('fixture state write');};


$hook='prstudio_agency_send_order_contact';
$ops=['review_request_automate'=>'review','csat_nps_survey_send'=>'survey'];
$blocked=0;
add_filter('pre_wp_mail',static function()use(&$blocked){$blocked++;return false;},PHP_INT_MAX);
add_filter('pre_http_request',static fn()=>new WP_Error('qa_external_http_forbidden','Fixture forbids external HTTP.'),PHP_INT_MAX);
if($phase==='setup'){
    if(file_exists($statefile))throw new RuntimeException('fixture state exists');
    $s=['order_id'=>0,'events'=>[]];$save($s);
    $o=wc_create_order();$id=$o->get_id();$s['order_id']=$id;$save($s);
    $o->set_billing_email('qa-only@example.invalid');$o->save();
    foreach($ops as $op=>$kind){
        $p=['order_id'=>$id,'send_at'=>time()+3600,'email'=>'qa-only@example.invalid','message'=>'synthetic only'];
        $s['events'][$op]=['type'=>$kind,'payload'=>$p+['_scheduled_execution'=>true]];$save($s);
        $r=$run($op,$p,false);
        observe($op,($r['next_run']??null)===$p['send_at'],'scheduled_time');
        $next=wp_next_scheduled($hook,[$id,$kind,$s['events'][$op]['payload']]);
        observe($op,$next===$p['send_at'],'independent_cron_readback');
    }
    observe('mail_guard',$blocked===0,'no_email_during_schedule');
    $near=['order_id'=>$id,'send_at'=>time()+20,'email'=>'qa-only@example.invalid','message'=>'synthetic near-time'];
    $args=[$id,'review',$near+['_scheduled_execution'=>true]];
    $s['near']=$args;$save($s);
    $priorBlocked=$blocked;
    $r=$run('review_request_automate',$near,false);
    observe('review_request_automate',($r['next_run']??null)===$near['send_at']&&wp_next_scheduled($hook,$args)===$near['send_at']&&$blocked===$priorBlocked,'future_near_time_never_sends_immediately');
    wp_clear_scheduled_hook($hook,$args);
    observe('review_request_automate',wp_next_scheduled($hook,$args)===false,'near_event_removed');
    foreach([['send_at'=>time()-60],['send_at_iso'=>'not-a-valid-date']] as $invalid){
        $priorBlocked=$blocked;
        $run('review_request_automate',['order_id'=>$id,'email'=>'qa-only@example.invalid','message'=>'synthetic invalid']+$invalid,false,true);
        observe('review_request_automate',$blocked===$priorBlocked,'invalid_or_elapsed_time_no_immediate_mail');
    }


}elseif($phase==='verify'){
    $s=json_decode(file_get_contents($statefile),true,512,JSON_THROW_ON_ERROR);
    $id=$s['order_id'];
    foreach($s['events'] as $op=>$event){
        $p=$event['payload'];$kind=$event['type'];$args=[$id,$kind,$p];
        observe($op,wp_next_scheduled($hook,$args)===$p['send_at'],'fresh_process_cron_readback');
        $original=$p;unset($original['_scheduled_execution']);
        $r=$run($op,$original,false);
        observe($op,($r['next_run']??null)===$p['send_at']&&($r['idempotent_reuse']??null)===true&&($r['mutated']??null)===false,'identical_schedule_replay');
        $count=0;foreach(_get_cron_array() as $ts=>$events){foreach(($events[$hook]??[]) as $e){if(($e['args']??null)===$args)$count++;}}
        observe($op,$count===1,'no_duplicate_cron_event');
    }
    observe('mail_guard',$blocked===0,'no_email_during_replay');
    $before=count(wc_get_order_notes(['order_id'=>$id]));
    $r=$run('delivery_tracking_notify',['order_id'=>$id,'email'=>'qa-only@example.invalid','tracking_number'=>'SYNTHETIC'],false,true);
    observe('delivery_tracking_notify',($r['sent']??null)===false&&$blocked===1&&count(wc_get_order_notes(['order_id'=>$id]))===$before,'blocked_transport_no_success_note');

}elseif($phase==='cleanup'){
    $s=json_decode(file_get_contents($statefile),true,512,JSON_THROW_ON_ERROR);
    $id=$s['order_id'];
    foreach($s['events'] as $op=>$event){$args=[$id,$event['type'],$event['payload']];wp_clear_scheduled_hook($hook,$args);observe('cleanup',wp_next_scheduled($hook,$args)===false,'remove_'.$op);}
    if(isset($s['near'])){wp_clear_scheduled_hook($hook,$s['near']);observe('cleanup',wp_next_scheduled($hook,$s['near'])===false,'near_event_removed');}
    if($id){$o=wc_get_order($id);if($o)$o->delete(true);}
    observe('cleanup',!$id||!wc_get_order($id),'order_removed');
    $work=PRSTUDIO_UC_Work_Session::active();
    if($work && ($work['objective']??null)==='Synthetic wave8 contact scheduling '.basename($statefile)){
        if(!empty($work['captured_files'])||!empty($work['changes']))throw new RuntimeException('unexpected fixture work effects');
        PRSTUDIO_UC_Work_Session::abort(['work_id'=>$work['work_id'],'restore_changes'=>false,'reason'=>'isolated contact fixture cleanup']);
        observe('cleanup',empty(PRSTUDIO_UC_Work_Session::active()),'fixture_work_closed');
    }
}else throw new RuntimeException('unknown phase');
exit($fail?1:0);
