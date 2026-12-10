<?php
declare(strict_types=1);
// Only fresh synthetic loopback fixtures, no payment gateway calls.
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require $argv[1];
if (wp_get_environment_type() !== 'local' || !in_array(wp_parse_url(home_url(), PHP_URL_HOST), ['localhost','127.0.0.1','[::1]'], true) || !class_exists('WC_Product_Simple')) throw new RuntimeException('isolated Woo fixture required');
function demand_trade(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo 'PASS ', $label, PHP_EOL;
}
$control=static fn($route,$action,$args)=>WPAIB_REST::execute_control_action($route,$action,$args,'mcp');
$tag='qa-trade-'.wp_generate_uuid4();
$ids=[];$orders=[];
$fresh=static function($id){clean_post_cache($id);return wc_get_product_object('simple',$id);};
$all_orders=static function(){return array_map('intval',wc_get_orders(['limit'=>-1,'return'=>'ids','status'=>array_keys(wc_get_order_statuses())]));};
try {
    for ($i=0;$i<2;$i++){
        $p=new WC_Product_Simple();
        $p->set_name($tag.'-'.$i);$p->set_status('publish');$p->set_sku($tag.'-'.$i);
        $p->set_regular_price('19.90');$p->set_tax_status('none');
        $p->set_manage_stock(true);$p->set_stock_quantity(8);$p->set_stock_status('instock');
        $ids[]=$p->save();
    }
    [$id,$sentinel]=$ids;
    $result=$control('/inventory-manage','bulk_update',['ids'=>[$id],'changes'=>['regular_price'=>'24.50','stock_quantity'=>12]]);
    demand_trade(is_array($result)&&!empty($result['verified'])&&(float)$fresh($id)->get_regular_price()===24.5&&(int)$fresh($id)->get_stock_quantity()===12,'price and inventory update independently persisted');
    demand_trade((float)$fresh($sentinel)->get_regular_price()===19.9&&(int)$fresh($sentinel)->get_stock_quantity()===8,'excluded product remains unchanged');
    $result=$control('/products-manage','bulk_update',['ids'=>[$id],'changes'=>['sale_price'=>'20.00']]);
    demand_trade(is_array($result)&&!empty($result['verified'])&&(float)$fresh($id)->get_price()===20.0,'sale price changes effective product price');
    $before=$all_orders();
    $result=$control('/orders-manage','create',['items'=>[['product_id'=>$id,'quantity'=>2]],'status'=>'pending']);
    $after=$all_orders();$created=array_values(array_diff($after,$before));$orders=array_merge($orders,$created);
    demand_trade(is_array($result)&&!empty($result['verified'])&&count($created)===1,'order creation yields exactly one persisted order');
    $oid=$created[0];$order=wc_get_order($oid);
    $lines=array_values($order->get_items());
    demand_trade(count($lines)===1&&$lines[0]->get_product_id()===$id&&(int)$lines[0]->get_quantity()===2&&(float)$order->get_total()===40.0,'persisted order line and total match effective product price');
    $control('/orders-manage','set_status',['order_id'=>$oid,'status'=>'processing']);
    demand_trade(wc_get_order($oid)->get_status()==='processing'&&(int)$fresh($id)->get_stock_quantity()===10,'processing order reduces stock exactly once');
    $control('/orders-manage','set_status',['order_id'=>$oid,'status'=>'processing']);
    demand_trade((int)$fresh($id)->get_stock_quantity()===10,'repeated status does not reduce stock twice');
    $control('/orders-manage','set_status',['order_id'=>$oid,'status'=>'cancelled']);
    demand_trade(wc_get_order($oid)->get_status()==='cancelled'&&(int)$fresh($id)->get_stock_quantity()===12,'cancellation restores reserved stock');
    demand_trade((int)$fresh($sentinel)->get_stock_quantity()===8,'order lifecycle leaves excluded stock unchanged');
    $before=$all_orders();
    $result=$control('/orders-manage','create',['items'=>[['product_id'=>$id,'quantity'=>1],['product_id'=>PHP_INT_MAX,'quantity'=>1]],'status'=>'pending']);
    $created=array_values(array_diff($all_orders(),$before));$orders=array_merge($orders,$created);
    demand_trade(is_wp_error($result)&&count($created)===0,'invalid product in order must be rejected before creating partial order');
    foreach ([
        ['items'=>[['product_id'=>-$id,'quantity'=>1]]],
        ['items'=>[['product_id'=>$id,'quantity'=>0]]],
        ['items'=>[['product_id'=>$id,'quantity'=>-2]]],
        ['items'=>[['product_id'=>$id,'quantity'=>1.5]]],
        ['items'=>[['product_id'=>$id,'quantity'=>null]]],
        ['items'=>[['product_id'=>$id,'variation_id'=>$sentinel,'quantity'=>1]]],
        ['items'=>[['product_id'=>$id,'quantity'=>1,'total'=>'not a number']]],
        ['items'=>[['product_id'=>$id]],'line_items'=>[['product_id'=>$sentinel]]],
        ['items'=>[['product_id'=>$id]],'status'=>'invented-status'],
    ] as $invalid) {
        $before=$all_orders();
        $result=$control('/orders-manage','create',$invalid);
        $created=array_values(array_diff($all_orders(),$before));$orders=array_merge($orders,$created);
        demand_trade(is_wp_error($result)&&count($created)===0&&!empty($result->get_error_data()['status']),'invalid line or status rejected before persistence');
    }
    $before=$all_orders();
    $result=$control('/orders-manage','create',['line_items'=>[['product_id'=>$id,'quantity'=>2]],'status'=>'pending']);
    $created=array_values(array_diff($all_orders(),$before));$orders=array_merge($orders,$created);
    demand_trade(is_array($result)&&!empty($result['verified'])&&count($created)===1,'advertised line_items argument creates exactly one verified order');
    $order=wc_get_order($created[0]);$lines=array_values($order->get_items());
    demand_trade(count($lines)===1&&$lines[0]->get_product_id()===$id&&(int)$lines[0]->get_quantity()===2&&(float)$order->get_total()===40.0,'line_items alias persists exact line and price');
    $before=$all_orders();
    $result=$control('/orders-manage','create',['items'=>[['product_id'=>$id,'quantity'=>2,'total'=>'35.00']],'status'=>'pending']);
    $created=array_values(array_diff($all_orders(),$before));$orders=array_merge($orders,$created);
    demand_trade(is_array($result)&&!empty($result['verified'])&&count($created)===1&&(float)wc_get_order($created[0])->get_total()===35.0,'explicit line total is persisted and independently checked');
    $parent=new WC_Product_Variable();
    $parent->set_name($tag.'-variable');$parent->set_status('publish');
    $parentId=$parent->save();$ids[]=$parentId;
    $variation=new WC_Product_Variation();
    $variation->set_parent_id($parentId);$variation->set_regular_price('7.50');$variation->set_tax_status('none');
    $variationId=$variation->save();$ids[]=$variationId;
    $before=$all_orders();
    $result=$control('/orders-manage','create',['line_items'=>[['product_id'=>$parentId,'variation_id'=>$variationId,'quantity'=>2]],'status'=>'pending']);
    $created=array_values(array_diff($all_orders(),$before));$orders=array_merge($orders,$created);
    demand_trade(is_array($result)&&!empty($result['verified'])&&count($created)===1,'variation of selected parent creates verified order');
    $order=wc_get_order($created[0]);$lines=array_values($order->get_items());
    demand_trade(count($lines)===1&&$lines[0]->get_product_id()===$parentId&&$lines[0]->get_variation_id()===$variationId&&(float)$order->get_total()===15.0,'variation identity and price persist exactly');


} finally {
    foreach($orders as $id){$o=wc_get_order($id);if($o)$o->delete(true);}
    foreach($ids as $id){wp_delete_post($id,true);}
}
