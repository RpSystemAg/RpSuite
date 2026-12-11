<?php
declare(strict_types=1);

$root = $argv[1];
$mode = $argv[2];
if ($mode === 'install') {
    define('WP_INSTALLING', true);
}
require $root . '/wp-load.php';
if (wp_get_environment_type() !== 'local' || DB_NAME !== 'rpsuite_acceptance'
    || !str_starts_with(DB_HOST, '127.0.0.1:') || !str_starts_with(WP_HOME, 'http://127.0.0.1:')) {
    throw new RuntimeException('An isolated loopback database and site are required');
}
function report(array $row): void {
    echo 'RPSUITE ' . json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
if ($mode === 'install') {
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    wp_install('RpSuite acceptance', 'qa-admin', 'qa@example.invalid', false, '', bin2hex(random_bytes(24)));
    wp_installing(false);
    wp_set_current_user((int) get_user_by('login', 'qa-admin')->ID);
    foreach (['woocommerce/woocommerce.php', 'rpsuite-unified-control/prstudio-unified-control.php'] as $name) {
        $result = activate_plugin($name);
        if (is_wp_error($result)) {
            throw new RuntimeException($result->get_error_message());
        }
    }
    update_option('woocommerce_coming_soon', 'no');
    report(['installed' => true]);
    return;
}
if (!defined('PRSTUDIO_UC_VERSION') || !class_exists('WC_Product_Simple')) {
    throw new RuntimeException('RpSuite and WooCommerce must both be active');
}
wp_set_current_user((int) get_user_by('login', 'qa-admin')->ID);
if ($mode === 'seed') {
    $health = PRSTUDIO_UC_Health::snapshot(['detail' => 'compact']);
    if (empty($health['integrity']['verified'])) {
        throw new RuntimeException('Installed WordPress package integrity check failed');
    }
    $marker = 'RpSuite QA ' . bin2hex(random_bytes(8));
    $product = new WC_Product_Simple();
    $product->set_name($marker);
    $product->set_status('publish');
    $product->set_regular_price('17.45');
    $product->set_virtual(true);
    $product->set_manage_stock(true);
    $product->set_stock_quantity(5);
    update_option('woocommerce_cod_settings', ['enabled'=>'yes','title'=>'QA cash on delivery','enable_for_virtual'=>'yes']);
    update_option('woocommerce_calc_taxes','no');
    $id = $product->save();
    report([
        'product_id' => $id,
        'marker' => $marker,
        'url' => get_permalink($id),
        'pairing_code' => PRSTUDIO_UC_Auth::create_pairing_code(),
        'api_base' => untrailingslashit(rest_url('prstudio-unified/v1')),
        'wordpress' => get_bloginfo('version'),
        'woocommerce' => WC_VERSION,
        'plugin' => PRSTUDIO_UC_VERSION,
    ]);
    return;
}
if ($mode === 'queue') {
    $action = $argv[3];
    $arguments = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $device = $arguments['device'];
    if (!in_array($action, ['local.status', 'local.fs.read', 'local.fs.write', 'local.fs.append', 'local.fs.hash'], true)
        || !preg_match('/^[0-9a-f-]{36}$/D', $device)) {
        throw new RuntimeException('Unexpected acceptance operation or device');
    }
    $input = $arguments['input'];
    $key=$arguments['key']??'';
    $plan=$arguments['plan']??'';
    if (!preg_match('/^[a-f0-9]{64}$/D',$key)||!preg_match('/^[a-f0-9]{64}$/D',$plan)) {
        throw new RuntimeException('Missing synthetic task identity');
    }
    $task=PRSTUDIO_UC_Store::create_task($action,$input,$device,$key,$plan);
    if(!empty($task['error'])) {
        report(['error'=>$task['error']['code']??'unknown','task_id'=>$task['original_task_id']??null]);
        return;
    }
    report(['task_id'=>$task['task_uuid'],'replay'=>!empty($task['idempotent_replay'])]);
    return;
}
if ($mode === 'order') {
    $id=absint($argv[3]); $pid=absint($argv[4]);
    $order=wc_get_order($id); $product=wc_get_product($pid);
    if(!$order||!$product)throw new RuntimeException('Order or product absent');
    $items=array_values($order->get_items());
    $item=count($items)===1?$items[0]:null;
    report(['id'=>$order->get_id(),'status'=>$order->get_status(),'method'=>$order->get_payment_method(),
        'total'=>$order->get_total(),'product_id'=>$item?$item->get_product_id():0,
        'quantity'=>$item?$item->get_quantity():0,'stock'=>$product->get_stock_quantity(),
        'stock_reduced'=>(bool)$order->get_data_store()->get_stock_reduced($id)]);
    return;
}
if ($mode === 'receipt') {
    $task = PRSTUDIO_UC_Store::get_task($argv[3]);
    if (!$task) {
        throw new RuntimeException('Original acceptance task is missing');
    }
    report($task);
    return;
}
throw new RuntimeException('Unknown acceptance step');
