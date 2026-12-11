<?php
// This integration fixture writes work metadata to a disposable WordPress installation.
if (PHP_SAPI !== 'cli' || $argc !== 2) { exit(2); }
require $argv[1];
if (wp_get_environment_type() !== 'local' ||
    !in_array(wp_parse_url(home_url(), PHP_URL_HOST), ['localhost','127.0.0.1','[::1]'], true) ||
    !class_exists('PRSTUDIO_UC_MCP_V5')) {
    throw new RuntimeException('This test requires a disposable loopback WordPress installation.');
}

function demand_recovery(bool $condition, string $description): void {
    if (!$condition) { throw new RuntimeException($description); }
    echo 'PASS ', $description, PHP_EOL;
}

$client = ['client_id'=>'work-fixture-' . wp_generate_uuid4(), 'scope'=>'prstudio.read prstudio.write'];
$other = ['client_id'=>'different-work-fixture', 'scope'=>'prstudio.read'];
$reflect = static fn(string $method): ReflectionMethod => new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, $method);
$resolve = $reflect('public_control_recover');
$checkpoint = $reflect('checkpoint_command');
$owner = $reflect('owner_hash')->invoke(null, $client);
$work = PRSTUDIO_UC_Work_Session::begin(['force'=>true, 'objective'=>$client['client_id']]);
$workId = $work['work_id'];
try {
    $conflict = PRSTUDIO_UC_Work_Session::ensure_for_objective($client['client_id'] . '-other', '', ['wordpress']);
    demand_recovery(is_wp_error($conflict) && $conflict->get_error_code() === 'prstudio_active_work_requires_verification',
        'an overlapping WordPress mutation receives a work conflict');
    $response = $reflect('tool_error')->invoke(null, $conflict)['structuredContent'];
    $next = $response['next_action'];
    demand_recovery($next['tool'] === 'prstudio_recover' && $next['arguments']['work_id'] === $workId
        && $response['effect']['executed'] === false, 'conflict provides a separate read-only work handle');
    $active = $resolve->invoke(null, $next['arguments'], $client);
    demand_recovery($active['status'] === 'active' && $active['work_id'] === $workId,
        'advertised recovery action reads the actual active work');
    $mismatched = $resolve->invoke(null, ['work_id'=>$workId,'job_id'=>'job_other','operation'=>'work_status'], $client);
    demand_recovery(is_wp_error($mismatched) && $mismatched->get_error_code() === 'work_handle_mismatch',
        'work recovery rejects two different handles');
    $checkpoint->invoke(null, ['kind'=>'tool','read_only'=>true,'intent'=>'read_product'],
        ['verified'=>true], ['work_id'=>$workId], $owner);
    $checkpoint->invoke(null, ['kind'=>'tool','read_only'=>true,'intent'=>'read_product'],
        ['verified'=>true], [], $owner);
    demand_recovery(PRSTUDIO_UC_Work_Session::get($workId) === $work,
        'independent successful reads do not finalize unrelated work or overwrite its checkpoint');
    $checkpoint->invoke(null, ['kind'=>'tool','read_only'=>false,'intent'=>'update_fixture'],
        ['verified'=>true], ['work_id'=>$workId], $owner);
    $result = $resolve->invoke(null, $next['arguments'], $client);
    demand_recovery(!PRSTUDIO_UC_Work_Session::get($workId) && is_array($result)
        && $result['terminal'] && $result['work_released'] && $result['work_id'] === $workId,
        'automatic finalization remains addressable by the same work handle');
    $denied = $resolve->invoke(null, $next['arguments'], $other);
    demand_recovery(is_wp_error($denied) && $denied->get_error_code() === 'job_not_found',
        'the terminal receipt is unavailable to another OAuth client');
} finally {
    if (PRSTUDIO_UC_Work_Session::get($workId)) PRSTUDIO_UC_Work_Session::abort(['work_id'=>$workId]);
}

$caps = ['browserFamily'=>'chrome','deviceRole'=>'browser_executor','browserTaskExecutor'=>true];
$device = PRSTUDIO_UC_Store::create_device('Fixture browser', $caps)['device_id'];
add_filter('pre_http_request', static fn() => new WP_Error('fixture_network', 'Fixture network disabled.'));
try {
    $call = $reflect('call_tool');
    $start = $call->invoke(null, 'prstudio_command', ['operation'=>'browser.studio.page_health','read_only'=>true,
        'args'=>['url'=>'http://127.0.0.1/fixture','device_id'=>$device]], $client);
    demand_recovery(is_array($start) && !empty($start['task_id']), 'public diagnostic queues the paired resident browser');
    $taskId = $start['task_id'];
    $pending = $call->invoke(null, 'prstudio_job', ['job_id'=>$taskId], $client);
    demand_recovery(is_array($pending) && !$pending['terminal'] && ($pending['next_action']['arguments']['job_id'] ?? '') === $taskId,
        'public polling resolves the original resident task before completion');
    $claimed = PRSTUDIO_UC_Store::claim_next($device);
    demand_recovery($claimed['task_uuid'] === $taskId && !empty($claimed['arguments']['_prstudio_lane_id']),
        'resident task retains the OAuth lane on claim');
    PRSTUDIO_UC_Store::mark_running($taskId, $claimed['lease_token'], $device);
    PRSTUDIO_UC_Job_Engine::complete_browser_task($taskId, $claimed['lease_token'], [
        'ok'=>true,'verified'=>true,'stepType'=>'local_studio','tabId'=>81,'result'=>['score'=>95],
    ], $device);
    $done = $call->invoke(null, 'prstudio_job', ['job_id'=>$taskId], $client);
    demand_recovery(is_array($done) && $done['terminal'] && $done['effect_verified'] && $done['tab_id'] === 81,
        'same task handle returns terminal evidence and the tab for the next operation');
    $denied = $call->invoke(null, 'prstudio_job', ['job_id'=>$taskId], $other);
    demand_recovery(is_wp_error($denied) && $denied->get_error_code() === 'job_not_found',
        'other OAuth clients cannot read a resident task by guessing its handle');
} finally {
    PRSTUDIO_UC_Store::revoke_device($device);
}


// Exercise the actual WordPress administrator capability and independent
// database connection lock on the disposable WordPress fixture.
$priorUser = get_current_user_id();
$admins = get_users(['role'=>'administrator','number'=>1,'fields'=>'ID']);
demand_recovery(count($admins)===1,'isolated WordPress has an administrative reviewer');
$legacy = PRSTUDIO_UC_Work_Session::begin(['force'=>true,'objective'=>'interrupted verified work fixture','scope'=>['wordpress'],'_owner_hash'=>$owner]);
$legacyId = $legacy['work_id'];
$lockConnection = null;
$held = false;
try {
    $all = get_option('prstudio_uc_active_works', []);
    $details = ['execution_observed'=>true,'mutated'=>true,'terminal'=>true,'read_only'=>false];
    $all[$legacyId]['step_journal'] = ['legacy-fixture'=>['step_id'=>'legacy_write','state'=>'verified','details'=>$details]];
    $all[$legacyId]['checkpoint'] = ['last_step'=>'legacy_write','last_state'=>'verified','last_details'=>$details];
    update_option('prstudio_uc_active_works',$all,false);
    wp_set_current_user(0);
    $denied = PRSTUDIO_UC_Work_Session::admin_reconcile_work($legacyId,'invalid');
    demand_recovery(is_wp_error($denied)&&$denied->get_error_code()==='prstudio_work_admin_required','real WordPress denies unauthenticated recovery');
    wp_set_current_user((int)$admins[0]);
    $rows = array_values(array_filter(PRSTUDIO_UC_Work_Session::admin_recovery_rows(),static fn($r)=>$r['work_id']===$legacyId));
    demand_recovery(count($rows)===1&&$rows[0]['can_reconcile'],'real administrator sees the recorded terminal proof');
    global $wpdb;
    $name='rpsuite-work-'.substr(hash('sha256',DB_NAME.'|'.$wpdb->prefix),0,40);
    $lockConnection = new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
    $held = '1' === (string)$lockConnection->get_var($lockConnection->prepare('SELECT GET_LOCK(%s, 0)',$name));
    demand_recovery($held,'independent database session acquired lifecycle mutex');
    $busy=PRSTUDIO_UC_Work_Session::admin_reconcile_work($legacyId,$rows[0]['revision']);
    demand_recovery(is_wp_error($busy)&&$busy->get_error_code()==='prstudio_work_lifecycle_busy'&&PRSTUDIO_UC_Work_Session::get($legacyId),'actual database mutex prevents competing recovery');
    $lockConnection->get_var($lockConnection->prepare('SELECT RELEASE_LOCK(%s)',$name));
    $held=false;
    $done=PRSTUDIO_UC_Work_Session::admin_reconcile_work($legacyId,$rows[0]['revision']);
    demand_recovery(!is_wp_error($done)&&!empty($done['work_released'])&&!PRSTUDIO_UC_Work_Session::get($legacyId),'actual WordPress recovery releases the verified foreign work');
    demand_recovery(!empty(PRSTUDIO_UC_Work_Session::completion_receipt($legacyId,$owner)['verified']),'actual WordPress retains the original owner receipt');
} finally {
    if($held&&$lockConnection)$lockConnection->get_var($lockConnection->prepare('SELECT RELEASE_LOCK(%s)',$name));
    if($lockConnection)$lockConnection->close();
    wp_set_current_user($priorUser);
    if(PRSTUDIO_UC_Work_Session::get($legacyId))PRSTUDIO_UC_Work_Session::abort(['work_id'=>$legacyId]);
}
