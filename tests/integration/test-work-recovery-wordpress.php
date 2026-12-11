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


// Exercise the real native SEO route under two distinct synthetic authorizations.
// This checks WordPress persistence, not Rank Math or public search rendering.
$seo_other = ['client_id'=>'work-seo-other-' . wp_generate_uuid4(),'scope'=>'prstudio.read prstudio.write'];
$seo_owner = $reflect('owner_hash')->invoke(null,$client);
$option='prstudio_uc_complete_runtime';
$old_config=get_option($option,false);
$ids=[];$seo_work='';
$invoke=static function(array $request,array $auth) use ($reflect) {
    PRSTUDIO_UC_Execution_Guard::enter_authorization($auth);
    PRSTUDIO_UC_Execution_Guard::enter(['read_only'=>!empty($request['read_only'])]);
    try { return $reflect('call_tool')->invoke(null,'prstudio_command',$request,$auth); }
    finally { PRSTUDIO_UC_Execution_Guard::leave(); PRSTUDIO_UC_Execution_Guard::leave_authorization(); }
};
$stored_title=static function(int $id) use ($option): string {
    global $wpdb;
    $raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$option));
    $cfg=maybe_unserialize($raw);
    return (string)($cfg['seo']['post'][(string)$id]['title']??'');
};
try {
    foreach(['A','B'] as $label){
        $id=wp_insert_post(['post_type'=>'post','post_status'=>'draft','post_title'=>'QA work lifecycle '.$label],true);
        demand_recovery(!is_wp_error($id)&&$id>0,'created disposable SEO post '.$label);
        $ids[]=(int)$id;
    }
    $objective='QA isolated SEO work '.wp_generate_uuid4();
    $work=PRSTUDIO_UC_Work_Session::ensure_for_objective($objective,'',['wordpress'],$seo_owner);
    demand_recovery(!is_wp_error($work)&&!empty($work['work_id']),'created owned SEO work');
    $seo_work=$work['work_id'];
    PRSTUDIO_UC_Work_Session::set_plan([
        ['id'=>'title_write','requested_effect'=>'write','query'=>'Set fixture SEO title'],
        ['id'=>'title_read','requested_effect'=>'read','query'=>'Read fixture SEO audit'],
    ],$objective,$seo_work);
    $first='QA SEO title A '.wp_generate_uuid4();
    $second='QA SEO title B '.wp_generate_uuid4();
    $write=['operation'=>'legacy.content-seo.seo-manage.set-title','operation_kind'=>'capability','mode'=>'execute','objective'=>$objective,
        'work_id'=>$seo_work,'facet'=>'title_write','args'=>['object_id'=>$ids[0],'title'=>$first]];
    $r=$invoke($write,$client);
    demand_recovery(is_array($r)&&$stored_title($ids[0])===$first,'first native SEO title persisted independently of response');
    demand_recovery((bool)PRSTUDIO_UC_Work_Session::get($seo_work),'unfinished read phase retains owned work');
    $r=$invoke(['operation'=>'legacy.content-seo.seo-manage.audit-missing-titles','operation_kind'=>'capability','mode'=>'read_only',
        'read_only'=>true,'work_id'=>$seo_work,'facet'=>'title_read','args'=>['ids'=>[$ids[0]]]],$client);
    demand_recovery(is_array($r)&&!PRSTUDIO_UC_Work_Session::get($seo_work),'actual planned native read completes prior work');
    $receipt=PRSTUDIO_UC_Work_Session::completion_receipt($seo_work,$seo_owner);
    demand_recovery(!empty($receipt['work_released'])&&!empty($receipt['postcondition_verified']),'original completion receipt proves release');
    $r=$invoke(['operation'=>'legacy.content-seo.seo-manage.set-title','operation_kind'=>'capability','mode'=>'execute',
        'objective'=>'QA next isolated SEO '.wp_generate_uuid4(),'args'=>['object_id'=>$ids[1],'title'=>$second]],$seo_other);
    demand_recovery(is_array($r)&&$stored_title($ids[1])===$second&&$stored_title($ids[0])===$first,'second OAuth identity writes separate SEO title without prior lock');
} finally {
    if($seo_work&&PRSTUDIO_UC_Work_Session::get($seo_work))PRSTUDIO_UC_Work_Session::abort(['work_id'=>$seo_work,'restore_changes'=>false]);
    $remaining=PRSTUDIO_UC_Work_Session::active();
    if($remaining&&PRSTUDIO_UC_Work_Session::matches_owner($remaining,$reflect('owner_hash')->invoke(null,$seo_other)))
        PRSTUDIO_UC_Work_Session::abort(['work_id'=>$remaining['work_id'],'restore_changes'=>false]);
    foreach($ids as $id)wp_delete_post($id,true);
    if($old_config===false)delete_option($option);else update_option($option,$old_config,false);
}
