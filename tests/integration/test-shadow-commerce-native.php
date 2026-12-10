<?php
declare(strict_types=1);
// Actual public MCP dispatcher, synthetic authenticated context, isolated Woo DB.
if(PHP_SAPI!=='cli'||$argc!==2)exit(2);
require $argv[1];
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||!in_array(wp_parse_url(home_url(),PHP_URL_HOST),['localhost','127.0.0.1'],true)||!class_exists('WC_Product_Simple'))throw new RuntimeException('isolated fixture required');
$rpc=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'dispatch_rpc');
$auth=['client_id'=>'shadow-fixture-'.wp_generate_uuid4(),'scope'=>'prstudio.read prstudio.write','scopes'=>['wp_ai_bridge.read','wp_ai_bridge.write']];
$records=[];$failed=0;$products=[];$orders=[];$files=[];$uid=null;$taxrate=null;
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
    $qty=static function($pid){clean_post_cache($pid);return (int)wc_get_product_object('simple',$pid)->get_stock_quantity();};
    $before=$qty($id);
    $run('warehouse_stock_sync',['items'=>[['product_id'=>$id,'quantity'=>17]]],false,fn($d)=>$qty($id)===17&&$qty($other)===8&&($d['items'][0]['product_id']??null)===$id);
    $run('rma_process',['order_id'=>$oid,'status'=>'requested','reason'=>'synthetic return','items'=>[['product_id'=>$id,'quantity'=>1]]],false,function($d)use($oid){$r=wc_get_order($oid)->get_meta('_prstudio_rma',true);return ($r['status']??null)==='requested'&&($r['reason']??null)==='synthetic return';});
    $run('reconcile_payment_gateway',['transactions'=>[['order_id'=>$oid,'transaction_id'=>'fixture-txn','amount'=>40],['order_id'=>$oid,'transaction_id'=>'wrong','amount'=>39]]],false,fn($d)=>($d['matched']??null)===1&&($d['mismatches']??null)===1&&($d['items'][0]['match']??null)===true&&($d['items'][1]['match']??null)===false);
    $run('carrier_rate_shopping',['rates'=>[['carrier'=>'Fixture A','amount'=>12,'currency'=>'EUR'],['carrier'=>'Fixture B','amount'=>8,'currency'=>'EUR']]],true,fn($d)=>($d['best']['carrier']??null)==='Fixture B'&&(float)($d['best']['amount']??-1)===8.0);
    $run('roas_report',['spend'=>25,'revenue'=>100,'currency'=>'EUR'],true,fn($d)=>(float)($d['roas']??-1)===4.0);
    $run('ltv_calculate',['user_id'=>$uid],true,fn($d)=>(float)($d['ltv']??-1)===40.0&&($d['orders']??null)===1);
    $taxrate=WC_Tax::_insert_tax_rate(['tax_rate_country'=>'','tax_rate_state'=>'','tax_rate'=>'22.0000','tax_rate_name'=>'QA 22','tax_rate_priority'=>1,'tax_rate_compound'=>0,'tax_rate_shipping'=>0,'tax_rate_order'=>0,'tax_rate_class'=>'']);
    $run('tax_calculate',['amount'=>100,'tax_class'=>'','price_includes_tax'=>false],true,fn($d)=>abs((float)($d['tax_total']??-1)-22.0)<0.00001);
    $run('generate_shipping_label',['order_id'=>$oid,'tracking_number'=>'QA-TRACK-123'],false,function($d)use(&$files,$oid){$path=$d['path']??'';if(!is_string($path)||!is_file($path))return false;$files[]=$path;return hash_file('sha256',$path)===($d['sha256']??'')&&str_contains(file_get_contents($path),'QA-TRACK-123')&&($d['carrier_postage_purchased']??null)===false;});
    $run('invoice_generate',['order_id'=>$oid],false,function($d)use(&$files,$tag){$path=$d['path']??'';if(!is_string($path)||!is_file($path))return false;$files[]=$path;return hash_file('sha256',$path)===($d['sha256']??'')&&str_contains(file_get_contents($path),$tag.'-0')&&($d['format']??null)==='html_printable';});
    $run('refund_process',['order_id'=>$oid,'amount'=>5,'reason'=>'synthetic refund','refund_payment'=>false,'restock_items'=>false],false,function($d)use($oid,$qty,$id){$r=wc_get_order((int)($d['refund_id']??0));return $r instanceof WC_Order_Refund&&(int)$r->get_parent_id()===$oid&&(float)$r->get_amount()===5.0&&(float)wc_get_order($oid)->get_total_refunded()===5.0&&$qty($id)===17;});
    $run('refund_process',['order_id'=>$oid,'amount'=>500,'refund_payment'=>false],false,fn($d)=>(float)wc_get_order($oid)->get_total_refunded()===5.0,true);
}finally{
    if($taxrate)WC_Tax::_delete_tax_rate($taxrate);
    foreach($files as $path){if(is_file($path))unlink($path);}
    foreach($orders as $id){$o=wc_get_order($id);if($o){foreach($o->get_refunds() as $r)$r->delete(true);$o->delete(true);}}
    foreach($products as $id)wp_delete_post($id,true);
    if(is_int($uid)){require_once ABSPATH.'wp-admin/includes/user.php';wp_delete_user($uid);}
}
echo 'SHADOW_SUMMARY ',json_encode(['passed'=>count($records)-$failed,'failed'=>$failed,'total'=>count($records),'scope'=>'native owner, isolated synthetic auth, not external payment/carrier'],JSON_THROW_ON_ERROR),PHP_EOL;
exit($failed?1:0);
