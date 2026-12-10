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

$host='http://127.0.0.1:39475';
$allowed=static fn($url)=>in_array($url,[$host.'/a',$host.'/b',$host.'/missing'],true);
add_filter('http_request_host_is_external',static fn($v,$h,$u)=>$allowed($u)?true:$v,PHP_INT_MAX,3);
add_filter('http_allowed_safe_ports',static fn($v,$h,$u)=>$allowed($u)?array_merge($v,[39475]):$v,PHP_INT_MAX,3);
add_filter('pre_http_request',static fn($pre,$args,$url)=>$allowed($url)?$pre:new WP_Error('qa_external_http_forbidden','Synthetic fixture forbids external HTTP.'),PHP_INT_MAX,3);
add_filter('pre_wp_mail',static fn()=>false,PHP_INT_MAX);
try{
    $tag='qa-wave7-'.wp_generate_uuid4();
    $day='2020-05-15';
    $filter=['after'=>$day,'before'=>$day,'statuses'=>['processing']];
    $existing=wc_get_orders(['limit'=>-1,'date_created'=>$day.'...'.$day]);
    if($existing)throw new RuntimeException('fixture date already occupied');
    foreach([[20,2,'processing'],[30,1,'processing'],[100,1,'cancelled']] as [$price,$qty,$status]){
        $p=new WC_Product_Simple();$p->set_name($tag.'-'.$price);$p->set_regular_price((string)$price);$p->set_tax_status('none');$pid=$p->save();$products[]=$pid;
        $o=wc_create_order();$orders[]=$o->get_id();$o->set_date_created(strtotime($day.' 12:00:00 UTC'));$o->set_currency('EUR');$o->add_product(wc_get_product($pid),$qty);$o->set_status($status);$o->calculate_totals();$o->save();
    }
    $summary=static fn($d)=>(int)($d['orders']??-1)===2&&(int)($d['items']??-1)===3&&(float)($d['revenue']??-1)===70.0&&(float)($d['aov']??-1)===35.0&&($d['currency']??null)==='EUR'&&($d['truncated']??null)===false;
    $run('financial_report_generate',$filter,true,$summary);
    $run('department_kpi_dashboard',$filter,true,fn($d)=>$summary($d['commerce']??[])&&is_array($d['agency']??null)&&is_array($d['audit']??null));
    $urls=[$host.'/a',$host.'/b'];
    $price_oracle=static fn($d)=>($d['prices_found']??null)===2&&(float)($d['min']??-1)===12.5&&(float)($d['max']??-1)===27.5&&(float)($d['average']??-1)===20.0&&count($d['items']??[])===2;
    $run('price_competitor_scan',['source_urls'=>$urls],true,$price_oracle);
    $run('competitor_price_monitor',['source_urls'=>$urls],true,$price_oracle);
    $run('ip_trademark_monitor',['source_urls'=>$urls,'keywords'=>['Fixturemark','Absentmark']],true,fn($d)=>($d['kind']??null)==='ip_trademark'&&($d['sources'][0]['keywords']??null)===['Fixturemark']&&($d['sources'][1]['keywords']??null)===[]);
    $run('review_platform_monitor',['source_urls'=>$urls],true,fn($d)=>($d['ratings_found']??null)===2&&(float)($d['average']??-1)===4.0);
    $run('market_trend_analysis',['source_urls'=>$urls,'limit'=>20],true,function($d){echo 'DIAG_TERMS ',json_encode($d['top_terms']??[]),PHP_EOL;return ($d['top_terms']['orchard']??0)===3&&count($d['sources']??[])===2;});
    $run('performance_monitor',['urls'=>$urls],true,fn($d)=>($d['checked']??null)===2&&array_column($d['items']??[],'status')===[200,200]&&min(array_column($d['items']??[],'bytes'))>0);
    $run('load_test_run',['url'=>$host.'/a','requests'=>2],false,fn($d)=>($d['codes']??null)===[200,200]&&($d['concurrency']??null)===1&&($d['requests']??null)===2);
    $run('price_competitor_scan',['source_urls'=>[]],true,fn($d,$e)=>($e['error']['code']??null)==='prstudio_sources_required',true);
    $run('performance_monitor',['urls'=>[$host.'/missing']],true,function($d){echo 'DIAG_404 ',json_encode($d),PHP_EOL;return ($d['ok']??null)===false&&($d['items'][0]['ok']??null)===false&&($d['items'][0]['status']??null)===404&&($d['checked']??null)===1;});
}finally{
    foreach($orders as $id){$o=wc_get_order($id);if($o)$o->delete(true);}
    foreach($products as $id)wp_delete_post($id,true);
}
echo 'SHADOW_SUMMARY ',json_encode(['passed'=>count($records)-$failed,'failed'=>$failed,'total'=>count($records),'scope'=>'real isolated WP/Woo data and real loopback HTTP; synthetic auth; no external traffic'],JSON_THROW_ON_ERROR),PHP_EOL;
exit($failed?1:0);
