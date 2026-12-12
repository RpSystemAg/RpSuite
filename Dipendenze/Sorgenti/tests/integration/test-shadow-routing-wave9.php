<?php
declare(strict_types=1);
// Persistent-effect checks. Run only on the dedicated synthetic DB.
if(PHP_SAPI!=='cli'||$argc!==4)exit(2);
require $argv[1];
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||DB_HOST!=='127.0.0.1:39473'||!in_array(wp_parse_url(home_url(),PHP_URL_HOST),['localhost','127.0.0.1'],true)||!class_exists('WC_Product_Simple'))throw new RuntimeException('isolated fixture required');
$phase=$argv[2];$statefile=$argv[3];$option='prstudio_agency_semantic_state_v10';
$rpc=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'dispatch_rpc');
$auth=['client_id'=>'shadow-wave9-'.substr(hash('sha256',$statefile),0,24),'scope'=>'prstudio.read prstudio.write','scopes'=>['wp_ai_bridge.read','wp_ai_bridge.write']];
global $wpdb;
$countTasks=static fn()=>(int)$wpdb->get_var('SELECT COUNT(*) FROM '.PRSTUDIO_UC_Store::tasks_table());
$baseline=$countTasks();$fail=0;
function observe($op,$ok,$stage){global $fail;if(!$ok)$fail++;echo 'OBSERVATION ',json_encode(['op'=>$op,'stage'=>$stage,'pass'=>(bool)$ok],JSON_THROW_ON_ERROR),PHP_EOL;}
$invoke=static function($name,$args,$identity=null)use($rpc,$auth){
    $identity=$identity??$auth;
    PRSTUDIO_UC_Execution_Guard::enter_authorization($identity);
    PRSTUDIO_UC_Execution_Guard::enter(['read_only'=>!in_array('prstudio.write',preg_split('/\s+/',(string)$identity['scope']),true)]);
    try{return $rpc->invoke(null,['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>$args]],$identity);}
    finally{PRSTUDIO_UC_Execution_Guard::leave();PRSTUDIO_UC_Execution_Guard::leave_authorization();}
};
$run=static function($op,$payload,$read,$negative=false)use($invoke,$countTasks,$baseline,$statefile){
    $cap='legacy.direct.'.str_replace('_','-',$op);
    $wire=$invoke('prstudio_command',['domain'=>'operations','operation_kind'=>'capability','operation'=>$cap,'args'=>['execution_mode'=>'run','payload'=>$payload],'read_only'=>$read,'idempotency_key'=>wp_generate_uuid4(),'objective'=>'Synthetic wave9 routing '.basename($statefile)]);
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



add_filter('pre_wp_mail',static fn()=>false,PHP_INT_MAX);
add_filter('pre_http_request',static fn()=>new WP_Error('qa_external_http_forbidden','Fixture forbids external HTTP.'),PHP_INT_MAX);
$config='prstudio_agency_config';
$tickets='prstudio_agency_records_v1_support_tickets';
$jobid=static fn($out)=>(string)($out['target_job']['job']['job_uuid']??$out['target_job']['job']['id']??'');
$job_ok=static function($id,$target)use($auth){
    $j=PRSTUDIO_UC_Store::get_owned_agency_job($id,$auth['client_id']);
    return $j&&($j['status']??null)==='COMPLETED'&&($j['capability']??null)==='agency.native_route_inline'&&($j['verification']['ok']??null)===true&&($j['result']['target_action']??null)===$target&&($j['attempts']??null)===1;
};
if($phase==='setup'){
    if(file_exists($statefile))throw new RuntimeException('fixture state exists');
    $tag='qa-wave9-'.wp_generate_uuid4();
    $s=['old'=>get_option($config,false),'old_tickets'=>get_option($tickets,false),'tag'=>$tag,'jobs'=>[],'requests'=>[]];$save($s);
    $payload=['text'=>'synthetic fraud and scam','keywords'=>['fraud','scam','other']];
    $s['requests']['route']=['target_action'=>'crisis_alert_detect','payload'=>$payload,'idempotency_key'=>$tag.'-route'];
    $s['requests']['escalation']=['operation'=>'create','escalation_id'=>$tag,'severity'=>'low','target_action'=>'crisis_alert_detect','reason'=>'synthetic','payload'=>$payload];
    $s['requests']['write']=['target_action'=>'support_ticket_create_route','payload'=>['ticket_id'=>$tag,'subject'=>$tag,'message'=>'synthetic only','route'=>'support','priority'=>'normal'],'idempotency_key'=>$tag.'-write'];
    $save($s);
    foreach(['route'=>'task_assign_route','escalation'=>'escalation_handle','write'=>'task_assign_route'] as $label=>$op){
        $out=$run($op,$s['requests'][$label],false);
        $id=$jobid($out);$s['jobs'][$label]=$id;$save($s);
        $target=$s['requests'][$label]['target_action'];
        observe($op,$id!==''&&($out['routed']??null)===true&&$job_ok($id,$target),'durable_target_'.$label);
        if($label==='write'){
            $row=get_option($tickets,[])[$tag]??[];
            observe($op,($row['id']??null)===$tag&&($row['subject']??null)===$tag&&($row['status']??null)==='open','actual_target_ticket_created');
        }else{
            $j=PRSTUDIO_UC_Store::get_job($id);$result=$j['result']['output']??[];
            observe($op,($result['hits']??null)===['fraud','scam']&&($result['score']??null)===40,'actual_target_crisis_score');
        }
    }
    $state=get_option($config,[]);
    observe('escalation_handle',($state['escalation_handle']['data']['items'][$tag]['target_job_id']??null)===$s['jobs']['escalation'],'independent_config_target');
}elseif($phase==='verify'){
    $s=json_decode(file_get_contents($statefile),true,512,JSON_THROW_ON_ERROR);
    $tag=$s['tag'];
    foreach(['route'=>'task_assign_route','escalation'=>'escalation_handle','write'=>'task_assign_route'] as $label=>$op){
        $id=$s['jobs'][$label]??'';$target=$s['requests'][$label]['target_action'];
        observe($op,$id!==''&&$job_ok($id,$target),'fresh_process_target_job_'.$label);
        if(''===$id)continue;
        $wire=$invoke('prstudio_job',['job_id'=>$id]);
        $e=$wire['result']['structuredContent']??[];
        echo 'QA_FIXTURE owned_job ',json_encode(['keys'=>array_keys($e),'status'=>$e['status']??null,'job_uuid'=>$e['job_uuid']??null]),PHP_EOL;
        $visible=($e['job_uuid']??$e['job_id']??$e['job']['job_uuid']??$e['result']['job_uuid']??null)===$id;
        observe($op,$visible&&!($wire['result']['isError']??false),'public_owner_lookup_'.$label);
        $foreign=$auth;$foreign['client_id'].='-foreign';
        $wire=$invoke('prstudio_job',['job_id'=>$id],$foreign);
        $e=$wire['result']['structuredContent']??[];
        observe($op,!empty($wire['error'])||!empty($wire['result']['isError'])||($e['ok']??null)===false,'foreign_lookup_denied_'.$label);
        $out=$run($op,$s['requests'][$label],false);
        observe($op,$jobid($out)===$id&&($out['target_job']['idempotent_reuse']??null)===true&&$job_ok($id,$target),'same_job_replayed_'.$label);
    }
    $row=get_option($tickets,[])[$tag]??[];
    observe('task_assign_route',($row['id']??null)===$tag&&($row['subject']??null)===$tag&&($row['status']??null)==='open','fresh_process_target_ticket');
    $state=get_option($config,[]);
    observe('escalation_handle',($state['escalation_handle']['data']['items'][$tag]['target_job_id']??null)===$s['jobs']['escalation'],'fresh_process_escalation_record');
    $changed=$s['requests']['route'];$changed['payload']['text']='synthetic unrelated';
    $run('task_assign_route',$changed,false,true);
    $changed=$s['requests']['escalation'];$changed['reason']='conflicting replay';
    $run('escalation_handle',$changed,false,true);
    $run('task_assign_route',['target_action'=>'escalation_handle','payload'=>[]],false,true);
    $run('escalation_handle',['operation'=>'create','target_action'=>'task_assign_route','payload'=>[]],false,true);
    $run('task_assign_route',$s['requests']['write'],true,true);
    $before=get_option($config,[]);
    $foreign=$auth;$foreign['client_id'].='-foreign';
    PRSTUDIO_UC_Execution_Guard::enter_authorization($foreign);
    try{$result=PRSTUDIO_Agency::execute('escalation_handle',['execution_mode'=>'run','payload'=>$s['requests']['escalation'],'idempotency_key'=>$tag.'-foreign']);}
    finally{PRSTUDIO_UC_Execution_Guard::leave_authorization();}
    observe('escalation_handle',is_wp_error($result)||($result['error']['code']??null)==='prstudio_escalation_owner_conflict','foreign_escalation_rejected');
    observe('escalation_handle',get_option($config,[])===$before,'foreign_escalation_no_change');
}elseif($phase==='cleanup'){
    $s=json_decode(file_get_contents($statefile),true,512,JSON_THROW_ON_ERROR);
    foreach([$config=>$s['old'],$tickets=>$s['old_tickets']] as $opt=>$old){if($old===false)delete_option($opt);else update_option($opt,$old,false);observe('cleanup',get_option($opt,false)===$old,'restore_'.$opt);}
    // Only delete rows owned by this unique synthetic client, never shared rows.
    $ids=$wpdb->get_col($wpdb->prepare('SELECT job_uuid FROM '.PRSTUDIO_UC_Store::jobs_table().' WHERE owner_client_id=%s AND capability=%s',$auth['client_id'],'agency.native_route_inline'));
    foreach($ids as $id){$wpdb->delete(PRSTUDIO_UC_Store::dead_letters_table(),['job_uuid'=>$id]);$wpdb->delete(PRSTUDIO_UC_Store::events_table(),['task_uuid'=>'job:'.$id]);$wpdb->delete(PRSTUDIO_UC_Store::jobs_table(),['job_uuid'=>$id,'owner_client_id'=>$auth['client_id']]);}
    observe('cleanup',!(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.PRSTUDIO_UC_Store::jobs_table().' WHERE owner_client_id=%s AND capability=%s',$auth['client_id'],'agency.native_route_inline')),'fixture_route_jobs_removed');
    $work=PRSTUDIO_UC_Work_Session::active();
    if($work && ($work['objective']??null)==='Synthetic wave9 routing '.basename($statefile)){
        if(!empty($work['captured_files'])||!empty($work['changes']))throw new RuntimeException('unexpected fixture work effects');
        PRSTUDIO_UC_Work_Session::abort(['work_id'=>$work['work_id'],'restore_changes'=>false,'reason'=>'isolated routing fixture cleanup']);
        observe('cleanup',empty(PRSTUDIO_UC_Work_Session::active()),'fixture_work_closed');
    }
}else throw new RuntimeException('unknown phase');
exit($fail?1:0);
