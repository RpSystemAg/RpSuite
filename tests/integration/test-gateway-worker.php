<?php
declare(strict_types=1);

define('RPSG_TEST_LIBRARY', true);
$root = sys_get_temp_dir() . '/rpsuite-gateway-' . bin2hex(random_bytes(8));
$ingress = $root . '/plugins/rpsuite/standalone-gateway';
$private = $root . '/prstudio-unified-private';
mkdir($ingress, 0700, true);
mkdir($private, 0700);
register_shutdown_function(static function () use ($root): void {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
});
foreach (['index.php', 'gateway-job-receipts.php'] as $file) {
    if (!copy($argv[1] . '/standalone-gateway/' . $file, $ingress . '/' . $file)) {
        throw new RuntimeException('Cannot create isolated gateway fixture');
    }
}
require $ingress . '/index.php';
require $ingress . '/gateway-job-receipts.php';

function expect_gateway($condition, string $label): void {
    if (!$condition) { throw new RuntimeException($label); }
    echo "PASS $label\n";
}

$jobId = 'job_' . str_repeat('a', 24);
$seed = [
    'job_id'=>$jobId, 'effect'=>'write', 'status'=>'queued', 'not_before'=>time(),
    'created_at'=>time(), 'updated_at'=>time(), 'site_calls'=>0, 'dispatch_count'=>0,
    'fingerprint'=>str_repeat('b', 64), 'principal_hash'=>str_repeat('c', 64),
    'plan_hash'=>str_repeat('d', 64),
    'args'=>['operation'=>'browser_open', 'args'=>['url'=>'https://fixture.invalid/']],
];
$cancelledId = 'job_' . str_repeat('f', 24);
$competitorId = 'job_' . str_repeat('9', 24);
$cancelled = array_replace($seed, ['job_id'=>$cancelledId,'fingerprint'=>str_repeat('f',64)]);
$competitor = array_replace($seed, ['job_id'=>$competitorId,'fingerprint'=>str_repeat('9',64)]);
$interruptedId = 'job_' . str_repeat('8', 24);
$interrupted = array_replace($seed, [
    'job_id'=>$interruptedId, 'fingerprint'=>str_repeat('8',64), 'status'=>'running', 'site_calls'=>2,
    'next_action'=>['tool'=>'prstudio_command','arguments'=>['operation'=>'browser_open']],
]);
$state = ['secret'=>str_repeat('e', 64), 'jobs'=>[
    $jobId=>$seed, $cancelledId=>$cancelled, $competitorId=>$competitor, $interruptedId=>$interrupted,
]];
file_put_contents($private . '/gateway-state.php', RPSG_RECEIPT_PREFIX . json_encode($state, JSON_THROW_ON_ERROR));

$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aF1sAAAAASUVORK5CYII=';
$image = ['type'=>'image', 'mimeType'=>'image/png', 'data'=>$png];
rpsg_store_job_image($jobId, ['result'=>['content'=>[$image]]]);
$successful = array_replace($seed, ['status'=>'completed', 'result'=>['ok'=>true]]);
expect_gateway((rpsg_job_tool_result($successful, ['ok'=>true])['content'][1] ?? []) === $image, 'async gateway job preserves the verified image block');
expect_gateway((rpsg_task_result_from_job($successful, true)['result']['content'][1] ?? []) === $image, 'MCP tasks/get retains the image block');
expect_gateway(count(rpsg_job_tool_result(array_replace($successful, ['job_id'=>$competitorId]), ['ok'=>true])['content']) === 1, 'another job cannot return these image bytes');
expect_gateway(!str_contains((string)file_get_contents($private . '/gateway-state.php'), $png), 'image never expands the durable gateway state');

expect_gateway((bool)rpsg_acquire_job_lease($jobId), 'first competing worker obtains the lease');
expect_gateway(!rpsg_acquire_job_lease($jobId), 'duplicate worker cannot reacquire the same job lease');
$parallel = rpsg_run_worker($state, $jobId);
expect_gateway($parallel['site_calls'] === 0 && rpsg_get_job($jobId)['status'] === 'queued', 'competing worker cannot change owner state');
rpsg_release_job_lease($jobId);

$job = rpsg_update_job($jobId, ['not_before'=>time()+20]);
expect_gateway(!rpsg_acquire_job_lease($jobId), 'a stale snapshot cannot bypass the persisted poll time');
$job = rpsg_update_job($jobId, ['status'=>'waiting','not_before'=>0,'site_calls'=>1]);
expect_gateway(rpsg_job_backend_step($job) === null, 'a dispatched mutation without continuation cannot select its original command');
$continuation = ['tool'=>'prstudio_command','arguments'=>['entity'=>'local','operation'=>'task_status','read_only'=>true,'args'=>['task_id'=>'original-task']]];
expect_gateway(rpsg_job_backend_step(array_replace($job, ['next_action'=>$continuation])) === $continuation, 'valid continuation keeps the exact original task reader');
$self = ['tool'=>'prstudio_job','arguments'=>['job_id'=>$jobId]];
expect_gateway(rpsg_job_backend_step($seed + ['next_action'=>$self])['arguments'] === $seed['args'], 'legacy self-poll permits only the first dispatch');
expect_gateway(rpsg_job_backend_step($job + ['next_action'=>$self]) === null, 'previously dispatched self-poll cannot reselect the write');
$result = rpsg_run_worker($state, $jobId);
expect_gateway($result['terminal'] && $result['status'] === 'execution_result_unverified'
    && $result['site_calls'] === 1 && $result['readback_required_before_retry'], 'missing continuation settles without re-dispatch');
expect_gateway(!rpsg_acquire_job_lease($jobId), 'a stale queued snapshot cannot acquire a terminal job');

expect_gateway((bool)rpsg_acquire_job_lease($cancelledId), 'running cancellation fixture holds the exclusive write lease');
rpsg_update_job($cancelledId, ['status'=>'running','site_calls'=>1]);
rpsg_cancel_job($cancelledId);
rpsg_consume_terminal_job($cancelledId);
expect_gateway(!rpsg_acquire_job_lease($competitorId), 'consuming cancellation cannot unlock an in-flight worker');
rpsg_release_job_lease($cancelledId);
expect_gateway((bool)rpsg_acquire_job_lease($competitorId), 'another write can proceed after the worker releases the lease');
rpsg_release_job_lease($competitorId);

$interruptedResult = rpsg_run_worker($state, $interruptedId);
expect_gateway($interruptedResult['status'] === 'execution_result_unverified'
    && $interruptedResult['site_calls'] === 2
    && $interruptedResult['error']['class'] === 'dispatch_effect_unknown', 'an interrupted write stops even with a persisted continuation');

foreach ([false, true] as $write) {
    expect_gateway(rpsg_worker_outcome(['ok'=>true,'status'=>'cancelled'], $write) === 'cancelled', 'upstream cancellation remains cancelled');
    expect_gateway(rpsg_worker_outcome(['ok'=>true,'status'=>'dead_letter'], $write) === 'dead_letter', 'upstream dead letter is not reported completed');
}
foreach (['failed', 'dead_letter', 'execution_result_unverified'] as $status) {
    $task = rpsg_task_result_from_job(['status'=>$status, 'error'=>['code'=>'operation_error']], true);
    expect_gateway($task['status'] === 'completed' && $task['result']['isError'] === true
        && $task['result']['structuredContent']['status'] === $status, 'MCP task preserves the operational error for '.$status);
}
$rpcError = ['code'=>-32603, 'message'=>'Internal error'];
$task = rpsg_task_result_from_job(['status'=>'failed', 'error'=>$rpcError], true);
expect_gateway($task['status'] === 'failed' && $task['error'] === $rpcError, 'MCP task preserves a JSON-RPC failure');
