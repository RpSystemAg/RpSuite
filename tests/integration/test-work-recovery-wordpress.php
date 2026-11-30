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
