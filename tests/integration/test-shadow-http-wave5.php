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

if($phase==='setup'){
    if(file_exists($statefile))throw new RuntimeException('fixture state exists');
    $tag='qa-wave5-'.wp_generate_uuid4();
    $s=['old'=>get_option($option,false),'tag'=>$tag,'waf'=>'/'.$tag.'-waf/','target'=>'/'.$tag.'-target/','a'=>'/'.$tag.'-a/','b'=>'/'.$tag.'-b/'];$save($s);
    $run('waf_rule_manage',['mode'=>'upsert','rule_id'=>$tag,'kind'=>'path','value'=>$s['waf'],'enabled'=>true],false);
    $run('ab_test_create',['experiment_id'=>$tag,'target_path'=>$s['target'],'status'=>'active','variants'=>[['key'=>'a','url'=>home_url($s['a'])],['key'=>'b','url'=>home_url($s['b'])]]],false);
}elseif($phase==='verify'){
    $s=json_decode(file_get_contents($statefile),true,512,JSON_THROW_ON_ERROR);
    $persist=get_option($option,[]);
    $rule=$persist['security']['waf_rules'][$s['tag']]??[];
    observe('waf_rule_manage',($rule['value']??null)===$s['waf']&&!empty($rule['enabled']),'fresh_process_rule');
    $r=$run('ab_test_status',['experiment_id'=>$s['tag']],true);
    $stats=$persist['ab_tests'][$s['tag']]['stats']??[];
    $e=$stats['exposures']??[];$c=$stats['conversions']??[];
    observe('ab_test_create',array_sum($e)===1&&array_sum($c)===1,'persisted_single_exposure_conversion');
    $key=($e['a']??0)===1?'a':'b';
    observe('ab_test_status',($r['variant_metrics'][$key]['exposures']??null)===1&&($r['variant_metrics'][$key]['conversions']??null)===1&&($r['variant_metrics'][$key]['conversion_rate']??null)==1.0,'independent_metrics');
}elseif($phase==='remove'){
    $s=json_decode(file_get_contents($statefile),true,512,JSON_THROW_ON_ERROR);
    $run('waf_rule_manage',['mode'=>'remove','rule_id'=>$s['tag']],false);
    observe('waf_rule_manage',!isset(get_option($option,[])['security']['waf_rules'][$s['tag']]),'rule_removed');
}elseif($phase==='cleanup'){
    $s=json_decode(file_get_contents($statefile),true,512,JSON_THROW_ON_ERROR);
    if($s['old']===false)delete_option($option);else update_option($option,$s['old'],false);
    observe('cleanup',get_option($option,false)===$s['old'],'restore');
}else throw new RuntimeException('unknown phase');
exit($fail?1:0);
