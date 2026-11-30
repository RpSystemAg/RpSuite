<?php
// Uses the real WordPress store against a disposable local WordPress database.
if (PHP_SAPI !== 'cli' || $argc !== 2) { exit(2); }
require $argv[1];
if (wp_get_environment_type() !== 'local' || !defined('PRSTUDIO_UC_VERSION')) {
    throw new RuntimeException('This test requires a disposable WordPress fixture.');
}

function demand_crawl_lease(bool $condition, string $description): void {
    if (!$condition) { throw new RuntimeException($description); }
    echo 'PASS ', $description, PHP_EOL;
}

global $wpdb;
$table = PRSTUDIO_UC_Store::tasks_table();
$owner = wp_generate_uuid4();
$old = gmdate('Y-m-d H:i:s', time() - 25);
$live = gmdate('Y-m-d H:i:s', time() + 30);
$ids = [];
try {
    foreach (['expired'=>$old, 'live'=>$live, 'compat'=>$old] as $case=>$deadline) {
        $task = PRSTUDIO_UC_Store::create_task('playwright_link_crawl', ['url'=>'http://localhost/fixture']);
        $id = $task['task_uuid'];
        $ids[$case] = $id;
        $updated = $wpdb->update($table, ['device_uuid'=>$owner, 'lease_token'=>'fixture-crawl-lease',
            'status'=>PRSTUDIO_UC_State_Machine::RUNNING, 'lease_expires_gmt'=>$deadline], ['task_uuid'=>$id]);
        if ($updated !== 1) { throw new RuntimeException('Cannot seed the fixture lease.'); }
    }
    $heartbeat = static function ($task, $device, $strict, $token = 'fixture-crawl-lease') {
        $request = new WP_REST_Request('POST');
        $request->set_param('task', $task);
        $request->set_param('_prstudio_device', ['device_uuid'=>$device]);
        $request->set_param('lease_token', $token);
        if ($strict) { $request->set_param('require_unexpired', true); }
        return PRSTUDIO_UC_REST::task_heartbeat($request);
    };
    demand_crawl_lease($heartbeat($ids['expired'], $owner, true) === ['ok'=>false, 'checked_unexpired'=>true],
        'Expired crawl lease cannot be renewed using the recovery route');
    $stored = $wpdb->get_var($wpdb->prepare("SELECT lease_expires_gmt FROM $table WHERE task_uuid = %s", $ids['expired']));
    demand_crawl_lease($stored === $old, 'Strict recovery leaves expired lease byte-for-byte unchanged');
    demand_crawl_lease($heartbeat($ids['live'], wp_generate_uuid4(), true)['ok'] === false,
        'Another device cannot renew the crawl lease');
    demand_crawl_lease($heartbeat($ids['live'], $owner, true, 'different-token')['ok'] === false,
        'A replaced lease cannot authorize the checkpoint');
    demand_crawl_lease($heartbeat($ids['live'], $owner, true) === ['ok'=>true, 'checked_unexpired'=>true]
        && $heartbeat($ids['live'], $owner, true)['ok'] === true, 'Current lease and same-second heartbeat both succeed');
    demand_crawl_lease($heartbeat($ids['compat'], $owner, false) === ['ok'=>true, 'checked_unexpired'=>false],
        'Existing heartbeat clients retain their original behavior');
} finally {
    foreach ($ids as $id) { $wpdb->delete($table, ['task_uuid'=>$id]); }
}
