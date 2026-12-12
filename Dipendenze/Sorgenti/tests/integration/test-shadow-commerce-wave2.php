<?php
declare(strict_types=1);
// Actual public MCP dispatcher, synthetic authenticated context, isolated Woo DB.
if(PHP_SAPI!=='cli'||$argc!==2)exit(2);
require $argv[1];
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||DB_HOST!=='127.0.0.1:39473'||!in_array(wp_parse_url(home_url(),PHP_URL_HOST),['localhost','127.0.0.1'],true)||!class_exists('WC_Product_Simple'))throw new RuntimeException('isolated fixture required');
$rpc=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'dispatch_rpc');
$auth=['client_id'=>'shadow-fixture-'.wp_generate_uuid4(),'scope'=>'prstudio.read prstudio.write','scopes'=>['wp_ai_bridge.read','wp_ai_bridge.write']];
$records=[];$failed=0;$products=[];$orders=[];$files=[];$uid=null;$taxrate=null;$gatewayBefore=get_option('woocommerce_cod_settings',false);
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
    $tag='qa-owner-'.wp_generate_uuid4();
    for($i=0;$i<2;$i++){
        $p=new WC_Product_Simple();
        $p->set_name($tag.'-'.$i);$p->set_status('publish');$p->set_sku($tag.'-'.$i);
        $p->set_regular_price('20');$p->set_tax_status('none');
        $p->set_manage_stock(true);$p->set_stock_quantity(8);$p->set_stock_status('instock');$products[]=$p->save();
    }
    [$id,$other]=$products;
    $uid=wp_insert_user(['user_login'=>$tag,'user_pass'=>wp_generate_password(24),'user_email'=>$tag.'@example.invalid','role'=>'customer']);
    if(is_wp_error($uid))throw new RuntimeException('fixture user');
    $order=wc_create_order(['customer_id'=>$uid]);$order->add_product(wc_get_product($id),2);$order->set_transaction_id('fixture-txn');$order->set_billing_address_1('Synthetic address');$order->set_billing_country('IT');$order->set_status('processing');$order->calculate_totals();$oid=$order->save();$orders[]=$oid;
    $order=wc_get_order($oid);
    $order->set_date_created('2001-02-10 12:00:00');
    $order->update_meta_data('_utm_source',$tag);
    $order->save();
    $run('bundle_builder',['product_id'=>$id,'bundle_product_ids'=>[$other],'discount_percent'=>10],false,fn($d)=>(array)get_post_meta($id,'_prstudio_bundle_items',true)===[$other]&&(float)get_post_meta($id,'_prstudio_bundle_discount',true)===10.0&&get_post_meta($other,'_prstudio_bundle_items',true)==='');
    $run('dynamic_pricing_engine',['product_ids'=>[$id],'discount_percent'=>25],false,fn($d)=>(float)wc_get_product($id)->get_sale_price()===15.0&&(float)wc_get_product($id)->get_regular_price()===20.0&&wc_get_product($other)->get_sale_price()==='');
    $current=get_woocommerce_currency();$alt=$current==='USD'?'EUR':'USD';
    $run('multi_currency_price_set',['product_id'=>$id,'prices'=>[$current=>13,$alt=>19]],false,function($d)use($id,$other,$current,$alt){$p=(array)get_post_meta($id,'_prstudio_currency_prices',true);return (float)($p[$current]??-1)===13.0&&(float)($p[$alt]??-1)===19.0&&(float)wc_get_product($id)->get_price()===13.0&&(float)wc_get_product($other)->get_price()===20.0;});
    $run('loyalty_program_manage',['user_id'=>$uid,'mode'=>'set','points'=>100,'tier'=>'gold'],false,fn($d)=>(int)get_user_meta($uid,'_prstudio_loyalty_points',true)===100&&get_user_meta($uid,'_prstudio_loyalty_tier',true)==='gold');
    $run('loyalty_program_manage',['user_id'=>$uid,'mode'=>'add','delta'=>25],false,fn($d)=>(int)get_user_meta($uid,'_prstudio_loyalty_points',true)===125&&get_user_meta($uid,'_prstudio_loyalty_tier',true)==='gold');
    $run('churn_prediction',['user_id'=>$uid,'threshold_days'=>90],true,fn($d)=>(int)($d['days_since_order']??0)>8000&&(float)($d['churn_score']??-1)===1.0&&($d['heuristic']??false)===true);
    $run('cohort_analysis',['limit'=>50],true,fn($d)=>($d['cohorts']['2001-02']['customers']??null)===1&&($d['cohorts']['2001-02']['orders']??null)===1&&(float)($d['cohorts']['2001-02']['revenue']??-1)===40.0);
    $run('attribution_model_report',['limit'=>50],true,fn($d)=>($d['channels'][$tag]['orders']??null)===1&&(float)($d['channels'][$tag]['revenue']??-1)===40.0);
    $run('local_payment_method_enable',['gateway_id'=>'cod','enabled'=>true],false,fn($d)=>(get_option('woocommerce_cod_settings',[])['enabled']??null)==='yes');
    $run('local_payment_method_enable',['gateway_id'=>'cod','enabled'=>false],false,fn($d)=>(get_option('woocommerce_cod_settings',[])['enabled']??null)==='no');
}finally{
    if($gatewayBefore===false)delete_option('woocommerce_cod_settings');else update_option('woocommerce_cod_settings',$gatewayBefore,false);
    foreach($files as $path){if(is_file($path))unlink($path);}
    foreach($orders as $id){$o=wc_get_order($id);if($o){foreach($o->get_refunds() as $r)$r->delete(true);$o->delete(true);}}
    foreach($products as $id)wp_delete_post($id,true);
    if(is_int($uid)){require_once ABSPATH.'wp-admin/includes/user.php';wp_delete_user($uid);}
}
echo 'SHADOW_SUMMARY ',json_encode(['passed'=>count($records)-$failed,'failed'=>$failed,'total'=>count($records),'scope'=>'native owner, isolated synthetic auth; metadata, actual prices, analytics and gateway configuration; no external payment'],JSON_THROW_ON_ERROR),PHP_EOL;
exit($failed?1:0);
