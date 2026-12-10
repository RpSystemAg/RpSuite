<?php
declare(strict_types=1);
// Persistent-effect checks. Run only on the dedicated synthetic DB.
if(PHP_SAPI!=='cli'||$argc!==4)exit(2);
require $argv[1];
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||DB_HOST!=='127.0.0.1:39473'||!in_array(wp_parse_url(home_url(),PHP_URL_HOST),['localhost','127.0.0.1'],true)||!class_exists('WC_Product_Simple'))throw new RuntimeException('isolated fixture required');
$phase=$argv[2];$statefile=$argv[3];$option='prstudio_agency_semantic_state_v10';
$rpc=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'dispatch_rpc');
$auth=['client_id'=>'shadow-fixture-'.wp_generate_uuid4(),'scope'=>'prstudio.read prstudio.write','scopes'=>['wp_ai_bridge.read','wp_ai_bridge.write']];
global $wpdb;
$countTasks=static fn()=>(int)$wpdb->get_var('SELECT COUNT(*) FROM '.PRSTUDIO_UC_Store::tasks_table());
$baseline=$countTasks();$fail=0;
function observe($op,$ok,$stage){global $fail;if(!$ok)$fail++;echo 'OBSERVATION ',json_encode(['op'=>$op,'stage'=>$stage,'pass'=>(bool)$ok],JSON_THROW_ON_ERROR),PHP_EOL;}
$invoke=static function($name,$args)use($rpc,$auth){return $rpc->invoke(null,['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>$args]],$auth);};
$run=static function($op,$payload,$read,$negative=false)use($invoke,$countTasks,$baseline){
    $cap='legacy.direct.'.str_replace('_','-',$op);
    $wire=$invoke('prstudio_command',['domain'=>'operations','operation_kind'=>'capability','operation'=>$cap,'args'=>['execution_mode'=>'run','payload'=>$payload],'read_only'=>$read,'idempotency_key'=>wp_generate_uuid4(),'objective'=>'Synthetic shadow persistence verification']);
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

$records=[
 ['marketplace_onboarding','marketplaces','marketplace'],
 ['affiliate_program_manage','affiliate_programs','program_id'],
 ['influencer_collab_track','influencer_collabs','collab_id'],
 ['vendor_contract_manage','vendor_contracts','contract_id']
];
$sections=array_merge(array_column($records,1),['support_tickets','chat_handoffs']);
$opt=static fn($section)=>'prstudio_agency_records_v1_'.$section;
$read=static fn($section)=>(array)get_option($opt($section),[]);
add_filter('pre_wp_mail',static function(){throw new RuntimeException('fixture forbids email');},PHP_INT_MAX);
if($phase==='setup'){
    if(file_exists($statefile))throw new RuntimeException('fixture state exists');
    $tag='qa-wave6-'.wp_generate_uuid4();
    $s=['old'=>get_option($option,false),'records'=>[],'tag'=>$tag,'post_id'=>0];
    foreach($sections as $section)$s['records'][$section]=get_option($opt($section),false);
    $save($s);
    foreach($records as [$op,$section,$key]){
        $out=$run($op,[$key=>$tag,'operation'=>'upsert','status'=>'draft','name'=>$tag,'api_key'=>'fake-fixture-only'],false);
        observe($op,($out['record']['data']['api_key']??null)==='[REDACTED]','secret_redacted');
    }
    $run('support_ticket_create_route',['ticket_id'=>$tag,'subject'=>$tag,'message'=>'synthetic only','route'=>'support','priority'=>'normal'],false);
    if(has_filter('prstudio_enterprise_provider_execute_live_chat_handoff'))throw new RuntimeException('handoff provider unexpectedly present');
    $run('live_chat_handoff',['handoff_id'=>$tag,'target'=>$tag,'context'=>'synthetic only','notify_email'=>''],false);
    $r=$run('market_entry_compliance_check',['country'=>'IT','requirements'=>['label','tax'],'evidence'=>['label'=>'synthetic']],true);
    observe('market_entry_compliance_check',($r['missing']??null)===['tax']&&($r['passed']??null)===false,'independent_missing_requirement');
    $r=$run('crisis_alert_detect',['text'=>'synthetic fraud and scam','keywords'=>['fraud','scam','other']],true);
    observe('crisis_alert_detect',($r['hits']??null)===['fraud','scam']&&($r['score']??null)===40&&($r['severity']??null)==='medium','independent_keyword_score');
    $r=$run('press_release_distribute',['title'=>$tag,'content'=>'<p>Synthetic draft only</p>','status'=>'draft','distribute'=>false],false);
    $s['post_id']=(int)($r['post_id']??0);$save($s);
    $p=$s['post_id']?get_post($s['post_id']):null;
    observe('press_release_distribute',$p&&$p->post_title===$tag&&$p->post_status==='draft'&&($r['distributed']??null)===false,'draft_only');
    foreach(['accounting_software_sync','ad_campaign_create','ad_budget_pacing_adjust','bid_optimize','creative_ab_test','retargeting_audience_sync'] as $op){
        if(has_filter('prstudio_enterprise_provider_execute_'.$op))throw new RuntimeException('external provider unexpectedly present');
        $run($op,['name'=>$tag],false,true);
    }
    if(has_filter('prstudio_enterprise_provider_execute_press_release_distribute'))throw new RuntimeException('press provider unexpectedly present');
    $run('press_release_distribute',['title'=>$tag.'-external','content'=>'synthetic','status'=>'draft','distribute'=>true],false,true);
    observe('press_release_distribute',!get_posts(['post_type'=>'post','post_status'=>'any','title'=>$tag.'-external','numberposts'=>1]),'no_implicit_draft');
    if(function_exists('wcs_get_subscription'))throw new RuntimeException('subscription dependency unexpectedly present');
    $run('subscription_billing_manage',['subscription_id'=>987654321,'mode'=>'get'],false,true);
}elseif($phase==='verify'){
    $s=json_decode(file_get_contents($statefile),true,512,JSON_THROW_ON_ERROR);
    $tag=$s['tag'];$state=get_option($option,[]);
    foreach($records as [$op,$section,$key]){
        $stored=$read($section)[$tag]??[];
        observe($op,($stored['id']??null)===$tag&&($stored['status']??null)==='draft'&&($stored['data']['name']??null)===$tag&&($stored['data']['api_key']??null)==='[REDACTED]','fresh_process_db_readback');
        $r=$run($op,[$key=>$tag,'operation'=>'get'],true);
        observe($op,($r['record']??null)===$stored,'fresh_process_mcp_get');
        $r=$run($op,['operation'=>'list'],true);
        observe($op,in_array($stored,$r['items']??[],true)&&($r['count']??null)===count($read($section)),'independent_list');
        $cap='legacy.direct.'.str_replace('_','-',$op);
        $compile=static fn($mode,$payload)=>PRSTUDIO_UC_Command_Compiler::compile(['domain'=>'operations','operation_kind'=>'capability','operation'=>$cap,'args'=>['execution_mode'=>$mode,'payload'=>$payload],'read_only'=>true]);
        $pure=$compile('run',[$key=>$tag,'operation'=>'get']);$scheduled=$compile('schedule',[$key=>$tag,'operation'=>'get']);$mutation=$compile('run',[$key=>$tag,'operation'=>'delete']);
        observe($op,!empty($pure['read_only'])&&empty($pure['mutation'])&&empty($scheduled['read_only'])&&empty($mutation['read_only']),'read_only_contract_run_not_schedule_or_delete');
        $hook='prstudio_ai_bridge_execute_'.$op;$adapter=static fn()=>null;add_filter($hook,$adapter);
        $adapted=$compile('run',[$key=>$tag,'operation'=>'get']);remove_filter($hook,$adapter);
        observe($op,empty($adapted['read_only']),'unknown_adapter_not_reclassified');
        $run($op,[$key=>$tag,'operation'=>'delete'],true,true);
        observe($op,($read($section)[$tag]??null)===$stored,'read_only_denied_without_mutation');
        $run($op,[$key=>$tag,'operation'=>'transition','status'=>'active','note'=>'fixture transition'],false);
        $run($op,[$key=>$tag,'operation'=>'transition','status'=>'active','note'=>'fixture transition'],false);
        $after=$read($section)[$tag]??[];
        observe($op,($after['status']??null)==='active'&&count($after['history']??[])===1,'same_transition_not_duplicated');
    }
    $ticket=$read('support_tickets')[$tag]??[];
    observe('support_ticket_create_route',($ticket['id']??null)===$tag&&($ticket['subject']??null)===$tag&&($ticket['status']??null)==='open','fresh_process_db_readback');
    $count=count($read('support_tickets'));
    $run('support_ticket_create_route',['ticket_id'=>$tag,'subject'=>$tag,'message'=>'synthetic only','route'=>'support','priority'=>'normal'],false);
    observe('support_ticket_create_route',count($read('support_tickets'))===$count,'explicit_id_replay');
    $handoff=$read('chat_handoffs')[$tag]??[];
    observe('live_chat_handoff',($handoff['target']??null)===$tag&&($handoff['status']??null)==='queued'&&($handoff['notification_sent']??null)===false,'fresh_process_queue_no_email');
    $count=count($read('chat_handoffs'));
    $r=$run('live_chat_handoff',['handoff_id'=>$tag,'target'=>$tag,'context'=>'synthetic only','notify_email'=>''],false);
    observe('live_chat_handoff',($r['idempotent_reuse']??null)===true&&count($read('chat_handoffs'))===$count&&($read('chat_handoffs')[$tag]??null)===$handoff,'explicit_id_replay');
    $run('live_chat_handoff',['handoff_id'=>$tag,'target'=>$tag,'context'=>'different','notify_email'=>''],false,true);
    observe('live_chat_handoff',($read('chat_handoffs')[$tag]??null)===$handoff,'conflicting_replay_denied');
    $p=$s['post_id']?get_post($s['post_id']):null;
    observe('press_release_distribute',$p&&$p->post_title===$tag&&$p->post_status==='draft','fresh_process_draft');
    $before=[];foreach($sections as $section)$before[$section]=$read($section);
    PRSTUDIO_UC_Agency_Action_Executor::compact_persistent_state();
    foreach($sections as $section)observe('storage',$read($section)===$before[$section],'compaction_preserves_'.$section);
}elseif($phase==='verify2'){
    $s=json_decode(file_get_contents($statefile),true,512,JSON_THROW_ON_ERROR);
    $tag=$s['tag'];
    foreach($records as [$op,$section,$key]){
        $stored=$read($section)[$tag]??[];
        observe($op,($stored['status']??null)==='active'&&count($stored['history']??[])===1&&($stored['history'][0]['note']??null)==='fixture transition','fresh_process_transition');
        $run($op,[$key=>$tag,'operation'=>'delete'],false);
        observe($op,!isset($read($section)[$tag]),'independent_delete');
        $run($op,[$key=>$tag,'operation'=>'get'],true,true);
    }
    // Explicit saturation must not silently evict previously confirmed records.
    $full=[];for($i=0;$i<256;$i++)$full['qa-capacity-'.$i]=['id'=>'qa-capacity-'.$i,'status'=>'draft'];
    update_option($opt('vendor_contracts'),$full,false);
    $run('vendor_contract_manage',['contract_id'=>$tag,'operation'=>'upsert','status'=>'draft'],false,true);
    observe('vendor_contract_manage',$read('vendor_contracts')===$full,'capacity_rejection_preserves_records');
    // Advisory lock held by independent DB connection, no external traffic.
    $conn=new mysqli('127.0.0.1',DB_USER,DB_PASSWORD,DB_NAME,39473);
    $lock='rpsuite_records_'.substr(hash('sha256',DB_NAME.'|'.$wpdb->options.'|support_tickets'),0,40);
    $stmt=$conn->prepare('SELECT GET_LOCK(?, 0)');$stmt->bind_param('s',$lock);$stmt->execute();$stmt->bind_result($got);$stmt->fetch();$stmt->close();
    if((int)$got!==1)throw new RuntimeException('independent fixture lock not acquired');
    try{
        $before=$read('support_tickets');
        $run('support_ticket_create_route',['ticket_id'=>$tag.'-busy','subject'=>'fixture lock'],false,true);
        observe('support_ticket_create_route',$read('support_tickets')===$before,'independent_lock_rejection');
    }finally{$conn->close();}
}elseif($phase==='cleanup'){
    $s=json_decode(file_get_contents($statefile),true,512,JSON_THROW_ON_ERROR);
    if($s['post_id'])wp_delete_post((int)$s['post_id'],true);
    if($s['old']===false)delete_option($option);else update_option($option,$s['old'],false);
    foreach($sections as $section){$old=$s['records'][$section];if($old===false)delete_option($opt($section));else update_option($opt($section),$old,false);observe('cleanup',get_option($opt($section),false)===$old,'restore_'.$section);}
    observe('cleanup',get_option($option,false)===$s['old']&&(!$s['post_id']||!get_post($s['post_id'])),'restore');
}else throw new RuntimeException('unknown phase');
exit($fail?1:0);
