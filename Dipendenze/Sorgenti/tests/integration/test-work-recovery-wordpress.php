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

$work = PRSTUDIO_UC_Work_Session::begin(['force'=>true,'objective'=>'Recover verified closure','_owner_hash'=>$owner]);
$workId = $work['work_id'];
$receiptPath = (new ReflectionMethod(PRSTUDIO_UC_Work_Session::class, 'receipt_path'))->invoke(null, $workId);
$following = [];
try {
    demand_recovery(mkdir($receiptPath), 'fixture can interrupt receipt persistence');
    PRSTUDIO_UC_Work_Session::checkpoint_for($workId, 'native_write', 'verified', ['mutated'=>true], '', $owner);
    demand_recovery(PRSTUDIO_UC_Work_Session::get($workId)['checkpoint']['last_state'] === 'verified',
        'failed closure preserves the original verified checkpoint');
    rmdir($receiptPath);
    $foreign = PRSTUDIO_UC_Work_Session::ensure_for_objective('Other principal', '', ['wordpress'], str_repeat('c', 64));
    demand_recovery(is_wp_error($foreign) && $foreign->get_error_code() === 'prstudio_foreign_work_conflict',
        'another principal cannot close the verified work');
    $following = PRSTUDIO_UC_Work_Session::ensure_for_objective('Following independent objective', '', ['wordpress'], $owner);
    $receipt = PRSTUDIO_UC_Work_Session::completion_receipt($workId, $owner);
    demand_recovery(is_array($following) && $following['work_id'] !== $workId && !PRSTUDIO_UC_Work_Session::get($workId)
        && !empty($receipt['postcondition_verified']) && !empty($receipt['work_released']),
        'next independent operation automatically retries only closure and preserves its original receipt');
} finally {
    if (is_dir($receiptPath)) rmdir($receiptPath);
    if (PRSTUDIO_UC_Work_Session::get($workId)) PRSTUDIO_UC_Work_Session::abort(['work_id'=>$workId]);
    if (!empty($following['work_id'])) PRSTUDIO_UC_Work_Session::abort(['work_id'=>$following['work_id']]);
}

$work = PRSTUDIO_UC_Work_Session::begin(['force'=>true,'objective'=>'Earlier effect remains unverified','_owner_hash'=>$owner]);
$workId = $work['work_id'];
try {
    PRSTUDIO_UC_Work_Session::checkpoint_for($workId, 'same_step', 'completed_unverified',
        ['execution_observed'=>true,'mutated'=>true], '', $owner);
    PRSTUDIO_UC_Work_Session::checkpoint_for($workId, 'same_step', 'failed',
        ['execution_observed'=>false,'mutated'=>false], '', $owner);
    $blocked = PRSTUDIO_UC_Work_Session::ensure_for_objective('Following uncertain effect', '', ['wordpress'], $owner);
    demand_recovery(is_wp_error($blocked) && $blocked->get_error_code() === 'prstudio_active_work_requires_verification',
        'a later definitive refusal does not discard an earlier unresolved effect');
} finally {
    if (PRSTUDIO_UC_Work_Session::get($workId)) PRSTUDIO_UC_Work_Session::abort(['work_id'=>$workId]);
}

foreach (['explicit-finalize','wrapped-readback'] as $mode) {
    $work = PRSTUDIO_UC_Work_Session::begin(['force'=>true,'objective'=>'File closure fixture '.$mode,'_owner_hash'=>$owner]);
    $workId = $work['work_id'];
    $path = 'wp-content/'.$workId.'.js';
    $content = str_repeat("/* independent resident file proof */\n", 2400);
    try {
        file_put_contents(ABSPATH.$path, "/* previous */\n");
        $change = WPAIB_Files::write_raw($path,$content,hash_file('sha256',ABSPATH.$path));
        demand_recovery(!is_wp_error($change) && ($change['after_sha256']??'')===hash('sha256',$content),
            'native code write records the completed asset');
        $finalize = ['operation'=>'work_finalize','work_id'=>$workId,
            'args'=>['postcondition_verified'=>true,'connectivity_verified'=>true]];
        if ($mode==='explicit-finalize') {
            $denied = $resolve->invoke(null,$finalize,$other);
            demand_recovery(is_wp_error($denied) && PRSTUDIO_UC_Work_Session::get($workId),
                'different OAuth client cannot finalize the recorded file');
            file_put_contents(ABSPATH.$path,$content.'/* unrelated later change */');
            $mismatch = $resolve->invoke(null,$finalize,$client);
            demand_recovery(is_wp_error($mismatch) && $mismatch->get_error_code()==='prstudio_file_readback_required'
                && is_file(PRSTUDIO_UC_Work_Session::work_dir($workId).'/prechange.json'),
                'changed disk bytes block finalization and preserve the original rollback material');
            file_put_contents(ABSPATH.$path,$content);
            $done = $resolve->invoke(null,$finalize,$client);
            demand_recovery(!is_wp_error($done),'explicit finalization independently reads the original asset');
        } else {
            $page = WPAIB_Files::read_file($path,0,1);
            demand_recovery(is_array($page) && $page['complete']===false && $page['consistent']===true,
                'native page carries a complete consistent file digest without delivering all bytes');
            $seen = $reflect('bind_file_readback_lifecycle')->invoke(null,['result'=>['data'=>[$page]]],$workId,$owner);
            demand_recovery(!empty($seen['auto_finalized']),'wrapped native readback automatically closes the correct work');
        }
        $receipt = PRSTUDIO_UC_Work_Session::completion_receipt($workId,$owner);
        demand_recovery(!PRSTUDIO_UC_Work_Session::get($workId) && !empty($receipt['work_released'])
            && ($receipt['file_readbacks'][0]['sha256']??'')===hash('sha256',$content)
            && file_get_contents(ABSPATH.$path)===$content, 'verified file closure retains its evidence and does not rewrite it');
    } finally {
        if (PRSTUDIO_UC_Work_Session::get($workId)) PRSTUDIO_UC_Work_Session::abort(['work_id'=>$workId]);
        if (is_file(ABSPATH.$path)) unlink(ABSPATH.$path);
    }
}

$owned=PRSTUDIO_UC_Work_Session::begin(['force'=>true,'objective'=>'Owned recovery fixture','scope'=>['browser'],'_owner_hash'=>$owner]);
$ownedId=$owned['work_id'];
try {
    $discover=$resolve->invoke(null,['operation'=>'work_status','read_only'=>true],$client);
    demand_recovery(($discover['work_id']??'')===$ownedId||in_array($ownedId,$discover['work_ids']??[],true),
        'handle-free recovery finds the original owner work without generic routing');
    $foreign=$resolve->invoke(null,['operation'=>'work_status','read_only'=>true],$other);
    demand_recovery(($foreign['work_id']??'')!==$ownedId&&!in_array($ownedId,$foreign['work_ids']??[],true),
        'handle-free recovery does not expose foreign work');
    $checkpoint->invoke(null,['kind'=>'tool','tool'=>'browser_batch','read_only'=>false],
        ['status'=>'queued','terminal'=>false,'task_id'=>'fixture-task-123','job_id'=>'fixture-job-456','executed'=>false,'mutated'=>false],
        ['work_id'=>$ownedId],$owner);
    $details=PRSTUDIO_UC_Work_Session::get($ownedId)['checkpoint']['last_details'];
    demand_recovery($details['task_id']==='fixture-task-123'&&$details['job_id']==='fixture-job-456',
        'asynchronous work checkpoint retains original task and job identities');
} finally { PRSTUDIO_UC_Work_Session::abort(['work_id'=>$ownedId]); }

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
