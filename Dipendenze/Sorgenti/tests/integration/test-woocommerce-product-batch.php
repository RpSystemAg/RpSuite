<?php
// Uses disposable products on an isolated local WordPress and WooCommerce.
if (PHP_SAPI !== 'cli' || $argc !== 2) { exit(2); }
require $argv[1];
if (wp_get_environment_type() !== 'local' ||
    !in_array(wp_parse_url(home_url(), PHP_URL_HOST), ['localhost','127.0.0.1','[::1]'], true) ||
    !class_exists('WC_Product_Simple')) {
    throw new RuntimeException('This test requires a disposable loopback WooCommerce installation.');
}
function demand_product_batch(bool $condition, string $description): void {
    if (!$condition) { throw new RuntimeException($description); }
    echo 'PASS ', $description, PHP_EOL;
}

$label = 'Audit class ' . substr(wp_generate_uuid4(), 0, 8);
$taxClass = WC_Tax::create_tax_class($label);
if (is_wp_error($taxClass)) { throw new RuntimeException($taxClass->get_error_message()); }
$slug = $taxClass['slug'];
$ids = [];
$fingerprint = static function (int $id): array {
    $item = wc_get_product_object('simple', $id);
    return [$item->get_sku('edit'), $item->get_regular_price('edit'), $item->get_sale_price('edit'),
        $item->get_manage_stock('edit'), $item->get_stock_quantity('edit'), $item->get_stock_status('edit')];
};
$update = static fn(array $args, string $route = '/products-manage') =>
    WPAIB_REST::execute_control_action($route, 'bulk_update', $args, 'mcp');
$check_meta = static fn(int $id) => (string)get_post_meta($id, '_tax_class', true);
try {
    for ($index = 0; $index < 51; $index++) {
        $product = new WC_Product_Simple();
        $product->set_name($label . ' product ' . $index);
        $product->set_status('publish');
        $product->set_sku($slug . '-' . $index);
        $product->set_regular_price('19.90');
        $product->set_manage_stock(true);
        $product->set_stock_quantity(8);
        $ids[] = $product->save();
    }
    $original = array_map($fingerprint, $ids);
    $pilot = array_slice($ids, 0, 2);
    $batch = array_slice($ids, 0, 50);
    $sentinel = $ids[50];
    foreach ([
        ['changes'=>['tax_class'=>$slug]],
        ['product_ids'=>$pilot, 'changes'=>[]],
        ['product_ids'=>$pilot, 'changes'=>['tax_clas'=>$slug]],
        ['product_ids'=>$pilot, 'changes'=>['tax_class'=>'unknown-fixture-class']],
        ['items'=>[['id'=>$pilot[0],'tax_class'=>$slug],['id'=>PHP_INT_MAX,'tax_class'=>$slug]]],
    ] as $invalid) {
        $rejected = $update($invalid);
        demand_product_batch(is_wp_error($rejected) && $rejected->get_error_data()['executed'] === false
            && array_map($check_meta, $ids) === array_fill(0, count($ids), ''),
            'invalid or incomplete batch fails before any product is saved');
    }
    $first = $update(['ids'=>$pilot, 'tax_class'=>$slug]);
    demand_product_batch(is_array($first) && $first['verified'] && $first['mutated'] && $first['result']['updated'] === 2
        && $first['result']['items'][0]['verified_fields'] === ['tax_class']
        && array_map($check_meta,$pilot) === [$slug,$slug]
        && $check_meta($ids[2]) === '', 'exact two-product update verifies the stored class and leaves the third alone');
    $same = $update(['product_ids'=>$pilot, 'changes'=>['tax_class'=>$slug]]);
    demand_product_batch($same['verified'] && !$same['mutated'] && $same['result']['already_matching'] === 2
        && $same['result']['updated'] === 0, 'a legitimate no-op is separated from a changed product');
    $denyId = $batch[2];
    $drop = static fn($check,$objectId,$key) => $objectId === $denyId && $key === '_tax_class' ? true : $check;
    add_filter('update_post_metadata',$drop,10,3);
    try {
        $bulk = $update(['product_ids'=>$batch, 'changes'=>['tax_class'=>$slug]]);
    } finally {
        remove_filter('update_post_metadata',$drop,10);
    }
    demand_product_batch(is_array($bulk) && !$bulk['verified'] && $bulk['result']['processed'] === 50
        && $bulk['result']['succeeded'] === 49 && $bulk['result']['updated'] === 47
        && $bulk['result']['items'][2]['mismatched_fields'] === ['tax_class']
        && $check_meta($denyId) === '' && $check_meta($sentinel) === '',
        '50 processed with one dropped write cannot return verified success');
    $final = $update(['items'=>[['id'=>$denyId,'tax_class'=>$slug]]], '/inventory-manage');
    demand_product_batch($final['verified'] && $final['result']['updated'] === 1
        && array_map($check_meta,$batch) === array_fill(0,50,$slug),
        'a separately targeted inventory update repairs only the verified missing product');
    demand_product_batch($original === array_map($fingerprint,$ids) && $check_meta($sentinel) === '',
        'SKU, prices and stock are identical and the excluded product keeps its tax class');
    $requestedTitle = $label . ' Renamed';
    $requestedDescription = 'Verified short description';
    $result = PRSTUDIO_UC_Commerce_Engine::product_update(array('id'=>$sentinel,
        'changes'=>array('name'=>$requestedTitle,'short_description'=>$requestedDescription)));
    global $wpdb;
    $stored = $wpdb->get_row($wpdb->prepare(
        "SELECT post_title,post_excerpt FROM {$wpdb->posts} WHERE ID=%d", $sentinel
    ), ARRAY_A);
    demand_product_batch($stored === array('post_title'=>$requestedTitle,'post_excerpt'=>$requestedDescription)
        && $result['_control_outcome']['verified'] === true && $result['readback']['mismatches'] === [],
        'native WooCommerce update verifies each requested post field in the database');
    $changeTitle = static function (array $data, array $postarr) use ($sentinel): array {
        if ((int)($postarr['ID'] ?? 0) === $sentinel) { $data['post_title'] = 'Different title in storage'; }
        return $data;
    };
    add_filter('wp_insert_post_data', $changeTitle, 10, 3);
    try {
        $mismatch = PRSTUDIO_UC_Commerce_Engine::product_update(array('id'=>$sentinel,
            'changes'=>array('name'=>$requestedTitle . ' changed again')));
    } finally {
        remove_filter('wp_insert_post_data', $changeTitle, 10);
    }
    demand_product_batch($mismatch['_control_outcome']['verified'] === false && $mismatch['readback']['mismatches'] === ['name'],
        'a divergent persisted title cannot produce a positive verification');
} finally {
    foreach ($ids as $id) { wp_delete_post($id,true); }
    WC_Tax::delete_tax_class_by('slug',$slug);
}
