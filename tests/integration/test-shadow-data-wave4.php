<?php
declare(strict_types=1);
// Actual public MCP dispatcher, synthetic authenticated context, isolated Woo DB.
if(PHP_SAPI!=='cli'||$argc!==2)exit(2);
require $argv[1];
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||DB_HOST!=='127.0.0.1:39473'||!in_array(wp_parse_url(home_url(),PHP_URL_HOST),['localhost','127.0.0.1'],true)||!class_exists('WC_Product_Simple'))throw new RuntimeException('isolated fixture required');
$rpc=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'dispatch_rpc');
$auth=['client_id'=>'shadow-fixture-'.wp_generate_uuid4(),'scope'=>'prstudio.read prstudio.write','scopes'=>['wp_ai_bridge.read','wp_ai_bridge.write']];
$records=[];$failed=0;$products=[];$orders=[];$files=[];$uid=null;$taxrate=null;$prior=get_option('prstudio_agency_semantic_state_v10',false);$privacy=get_option('wp_page_for_privacy_policy',false);$pages=[];$requests=[];
global $wpdb;
$countTasks=static fn()=>(int)$wpdb->get_var('SELECT COUNT(*) FROM '.PRSTUDIO_UC_Store::tasks_table());
$baseline=$countTasks();
$invoke=static function($name,$args)use($rpc,$auth){
    return $rpc->invoke(null,['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>$args]],$auth);
};
$run=static function($op,$payload,$read,$oracle,$negative=false)use($invoke,&$records,&$failed,$countTasks,$baseline){
    $cap='legacy.direct.'.str_replace('_','-',$op);
    $wire=$invoke('prstudio_command',['domain'=>'operations','operation_kind'=>'capability','operation'=>$cap,'args'=>['execution_mode'=>'run','payload'=>$payload],'read_only'=>$read,'idempotency_key'=>wp_generate_uuid4(),'objective'=>'Synthetic shadow owner verification']);
    $e=$wire['result']['structuredContent']??[];
    for($i=0;$i<12&&($e['terminal']??true)===false;$i++){
        $next=$e['next_action']??[];
        if(($next['tool']??'')!=='prstudio_job')break;
        $wire=$invoke('prstudio_job',$next['arguments']);
        $e=$wire['result']['structuredContent']??[];
    }
    $backend=$e['result']??[];
    $inner=$backend['result']??[];
    $data=$backend['data']??($inner['result']??$inner);
    if(!is_array($data))$data=[];
    $output=$data['job']['result']['output']??$data;
    $observed=false;$error=null;
    try{$observed=(bool)$oracle($output,$e);}catch(Throwable $x){$error=get_class($x);}
    $routed=($e['executor']??null)==='wordpress_native'&&($e['resolved_operation']??null)===$cap;
    $terminal=($e['terminal']??null)===true;
    $verified=($e['verified']??null)===true;
    $denied=($e['ok']??null)===false||!empty($wire['error'])||!empty($wire['result']['isError']);
    $passed=$observed&&$countTasks()===$baseline&&($negative?($denied&&!$verified):($verified&&$routed&&$terminal&&($e['ok']??false)===true));
    $row=['op'=>$op,'capability'=>$cap,'negative'=>$negative,'pass'=>$passed,'oracle'=>$observed,'routed'=>$routed,'terminal'=>$terminal,'verified'=>$verified,'status'=>$e['status']??null,'error_code'=>$e['error']['code']??$wire['error']['code']??null,'exception'=>$error,'output_keys'=>array_keys($output),'browser_task_delta'=>$countTasks()-$baseline];
    $records[]=$row;if(!$passed)$failed++;
    echo 'SHADOW ',json_encode($row,JSON_THROW_ON_ERROR),PHP_EOL;
    return $passed;
};
try{
    $tag='qa-wave4-'.wp_generate_uuid4();
    $p=new WC_Product_Simple();$p->set_name($tag);$p->set_status('publish');$p->set_regular_price('20');$p->set_tax_status('none');$id=$p->save();$products[]=$id;
    $order=wc_create_order();$order->add_product(wc_get_product($id),2);$order->set_status('processing');$order->calculate_totals();$oid=$order->save();$orders[]=$oid;
    $run('chargeback_dispute_handle',['order_id'=>$oid,'status'=>'open','reference'=>$tag,'reason'=>'Synthetic local dossier','submit_external'=>false],false,function($d)use($oid,$tag){$o=wc_get_order($oid);$v=$o->get_meta('_prstudio_chargeback',true);return ($v['reference']??null)===$tag&&($v['status']??null)==='open'&&($v['external_submitted']??null)===false&&(float)$o->get_total()===40.0;});
    $run('chargeback_dispute_handle',['order_id'=>$oid,'status'=>'submitted','submit_external'=>true],false,fn($d)=>(wc_get_order($oid)->get_meta('_prstudio_chargeback',true)['status']??null)==='open',true);
    $page=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>$tag,'post_content'=>'Synthetic help reference '.$tag],true);if(is_wp_error($page))throw new RuntimeException('fixture page');$pages[]=$page;
    $run('chatbot_response_generate',['query'=>$tag],false,function($d)use($page,$tag){return ($d['generation']??null)==='deterministic_local_search'&&str_contains($d['answer']??'',$tag)&&in_array($page,array_column($d['sources']??[],'post_id'),true);});
    $email=$tag.'@example.invalid';
    $run('gdpr_ccpa_data_request',['email'=>$email,'type'=>'export_personal_data'],false,function($d)use($email,&$requests){$rid=(int)($d['request_id']??0);if(!$rid)return false;$requests[]=$rid;$request=wp_get_user_request($rid);return $request&&$request->email===$email&&$request->action_name==='export_personal_data'&&$request->status==='request-pending';});
    update_option('wp_page_for_privacy_policy',0,false);
    $run('regulatory_compliance_check',['framework'=>'general'],true,fn($d)=>in_array('privacy_policy_missing',$d['issues']??[],true)&&in_array('https_not_detected',$d['issues']??[],true)&&($d['passed']??null)===false&&($d['scope']??null)==='technical_configuration_check_not_legal_advice');
    $run('reputation_score_report',['ratings'=>[5,4,3]],true,fn($d)=>($d['count']??null)===3&&(float)($d['average']??-1)===4.0&&(float)($d['score_100']??-1)===80.0);
    $run('data_warehouse_sync',['mode'=>'export','limit'=>20],false,function($d)use($oid,&$files){$path=$d['path']??null;if(!is_string($path)||!is_file($path))return false;$base=realpath(wp_upload_dir()['basedir'].'/prstudio');$real=realpath($path);if(!$base||!$real||!str_starts_with($real,$base.DIRECTORY_SEPARATOR))return false;$files[]=$real;$rows=json_decode(file_get_contents($real),true);$match=array_values(array_filter($rows??[],fn($x)=>($x['order_id']??null)===$oid));return hash_file('sha256',$real)===($d['sha256']??null)&&($d['external_sync']??null)===false&&count($match)===1&&(float)$match[0]['total']===40.0;});
    $run('data_warehouse_sync',['mode'=>'sync','limit'=>20],false,fn($d)=>!has_filter('prstudio_enterprise_provider_execute_data_warehouse_sync'),true);
}finally{
    foreach($files as $path){if(is_file($path))unlink($path);}
    foreach($orders as $id){$o=wc_get_order($id);if($o)$o->delete(true);}
    foreach(array_merge($products,$pages,$requests) as $id)wp_delete_post($id,true);
    foreach(['prstudio_agency_semantic_state_v10'=>$prior,'wp_page_for_privacy_policy'=>$privacy] as $k=>$v){if($v===false)delete_option($k);else update_option($k,$v,false);}
}
echo 'SHADOW_SUMMARY ',json_encode(['passed'=>count($records)-$failed,'failed'=>$failed,'total'=>count($records),'scope'=>'native owner, isolated synthetic auth; local chargeback dossier, privacy request, technical check, local search and warehouse export, not external provider effects'],JSON_THROW_ON_ERROR),PHP_EOL;
exit($failed?1:0);
