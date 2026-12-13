<?php
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$value)); }

$root = $argv[1] ?? __DIR__ . '/wordpress';
require $root . '/includes/class-prstudio-uc-command-compiler.php';
require $root . '/includes/class-prstudio-uc-mcp-v5.php';
require $argv[2] . '/includes/class-prstudio-uc-control-plane-v2.php';

function check_playwright($condition, $label) {
    if (!$condition) { throw new RuntimeException($label); }
    echo 'PASS ', $label, PHP_EOL;
}

$work = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'needs_wordpress_work');
$request = array('domain'=>'local','entity'=>'playwright');
foreach (array('launch','navigate','observe','click','fill','press','close') as $operation) {
    $route = PRSTUDIO_UC_Command_Compiler::compile($request + array('operation'=>$operation));
    $read = 'observe' === $operation;
    check_playwright(($route['action'] ?? null) === 'local.playwright.' . $operation && $route['executor_lane'] === 'local_core', "exact route for $operation");
    check_playwright($route['read_only'] === $read && $route['mutation'] !== $read, "effect for $operation");
    check_playwright(PRSTUDIO_UC_Control_Plane_V2::admit('read', $route)['allowed'] === $read, "read admission for $operation");
    check_playwright(PRSTUDIO_UC_Control_Plane_V2::admit('write', $route)['allowed'], "execute admission for $operation");
    check_playwright(!$work->invoke(null, $route, array()), "Independent Local Playwright work isolation for $operation");
    if (!$read) check_playwright($work->invoke(null,$route,['work_id'=>'work_fixture']), "Explicit work binding retained for $operation");
}
foreach (['launch','navigate','observe','click','fill','press','close'] as $verb) {
    $id='local.playwright.'.$verb;
    foreach (['operation','intent'] as $field) {
        $route=PRSTUDIO_UC_Command_Compiler::compile([$field=>$id]);
        check_playwright(($route['action']??'')===$id && $route['executor_lane']==='local_core'
            && $route['read_only']===($verb==='observe') && $route['mutation']!==($verb==='observe'),
            "canonical $field preserves exact Local Playwright route $verb");
    }
    $route=PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'tool']);
    check_playwright(($route['action']??'')===$id, "explicit tool kind accepts $id");
    check_playwright(empty(PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'domain'=>'wordpress'])['compiled']),
        "foreign domain cannot redirect $id");
    check_playwright(empty(PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'entity'=>'filesystem'])['compiled']),
        "foreign entity cannot redirect $id");
    if ($verb!=='observe') check_playwright(empty(PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'read_only'=>true])['compiled']),
        "read-only cannot escalate $id");
}
check_playwright(empty(PRSTUDIO_UC_Command_Compiler::compile(['operation'=>'local.playwright.launch','operation_kind'=>'workflow'])['compiled']),
    'canonical browser operation cannot be recast as workflow');
check_playwright(empty(PRSTUDIO_UC_Command_Compiler::compile(['operation'=>'local.playwright.evaluate'])['compiled']),
    'unlisted canonical browser opcode does not fall through');
check_playwright(empty(PRSTUDIO_UC_Command_Compiler::compile(['operation'=>'local.playwright.launch','intent'=>'local.playwright.close'])['compiled']),
    'conflicting canonical intent is rejected');
$bad = PRSTUDIO_UC_Command_Compiler::compile($request + array('operation'=>'evaluate'));
check_playwright(empty($bad['compiled']) && ($bad['error'] ?? null) === 'local_playwright_operation_unknown', 'unknown operation does not fall through to browser or shell');
$writeRoute = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>'local.fs.write','operation_kind'=>'tool',
    'args'=>['path'=>'fixture.txt','data'=>'test']]);
check_playwright(($writeRoute['action'] ?? '') === 'local.fs.write' && $writeRoute['executor_lane'] === 'local_core'
    && $writeRoute['mutation'] === true && $writeRoute['read_only'] === false, 'exact Local file write resolves with its mutation guard');
check_playwright(!PRSTUDIO_UC_Control_Plane_V2::admit('read', $writeRoute)['allowed'], 'read scope cannot dispatch a Local write');
check_playwright(!$work->invoke(null, $writeRoute, []) && $work->invoke(null, $writeRoute, ['work_id'=>'work_fixture']),
    'standalone PC write keeps its own durable task unless explicitly attached to a site work');
$launchRequest = ['operation'=>'local.process.start','operation_kind'=>'tool','args'=>['argv'=>['fixture.exe','--arg']]];
$launchRoute = PRSTUDIO_UC_Command_Compiler::compile($launchRequest);
check_playwright(($launchRoute['action'] ?? '') === 'local.process.start' && $launchRoute['read_only'] === false
    && $launchRoute['arguments']['command'] === ['fixture.exe','--arg'] && !$work->invoke(null, $launchRoute, []),
    'exact managed process launch has its own durable Local action');
check_playwright(!PRSTUDIO_UC_Control_Plane_V2::admit('read', $launchRoute)['allowed']
    && empty(PRSTUDIO_UC_Command_Compiler::compile($launchRequest + ['read_only'=>true])['compiled'])
    && $work->invoke(null, $launchRoute, ['work_id'=>'work_fixture']),
    'managed process launch requires write access and honors explicit site work binding');

$script = '$PSVersionTable.PSVersion.ToString()';
$shell = ['domain'=>'local','entity'=>'shell','operation'=>'run'];
$compiled = PRSTUDIO_UC_Command_Compiler::compile($shell + ['args'=>['shell_name'=>'powershell','command'=>$script]]);
check_playwright(($compiled['action'] ?? '') === 'local.shell.exec' && $compiled['arguments']['command'] === $script, 'Local shell keeps PowerShell script text intact');
$bad = PRSTUDIO_UC_Command_Compiler::compile($shell + ['args'=>['shell_name'=>'powershell','argv'=>['dir']]]);
check_playwright(empty($bad['compiled']) && $bad['error'] === 'local_powershell_requires_script_text', 'Local shell rejects an ambiguous PowerShell command shape');


$process = ['domain'=>'local','entity'=>'process'];
foreach (['local.process.read','local.process.status','local.process.list'] as $name) {
    $exact = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$name,'operation_kind'=>'tool','domain'=>'local','read_only'=>true,'args'=>['process_id'=>'fixture']]);
    check_playwright(($exact['action']??'')===$name && ($exact['executor_lane']??'')==='local_core' && $exact['read_only']===true, "exact local process route $name");
}
foreach (['read'=>'local.process.read','status'=>'local.process.status','list'=>'local.process.list'] as $operation=>$name) {
    $route = PRSTUDIO_UC_Command_Compiler::compile($process+['operation'=>$operation,'args'=>['process_id'=>'fixture']]);
    check_playwright(($route['action']??'')===$name && $route['read_only']===true, "structured process route $operation");
}
$parse = new ReflectionMethod(PRSTUDIO_UC_Command_Compiler::class, 'local_command_argv');
$windows = '"C:\Program Files\Example\tool.exe" "C:\Users\PC-TEC\new folder\test.txt" ""';
check_playwright($parse->invoke(null,$windows)===['C:\Program Files\Example\tool.exe','C:\Users\PC-TEC\new folder\test.txt',''], 'quoted Windows paths and empty args stay exact');
check_playwright($parse->invoke(null,'tool --option="two words"')===['tool','--option=two words'], 'adjacent quoted and unquoted text stays one argument');
check_playwright($parse->invoke(null,'tool "unterminated')===[], 'malformed quotation rejected');
check_playwright($parse->invoke(null,'tool a | tool b')===[], 'shell operators never lowered to argv');

require $root . '/includes/class-prstudio-uc-verifier.php';
require $root . '/includes/class-prstudio-uc-bridge.php';
require $root . '/includes/class-prstudio-uc-memory.php';
require_once $root . '/includes/class-prstudio-uc-idempotency.php';
$studio_tests = array(
    'page_health'=>array('result'=>array('score'=>0)),
    'debug_capture'=>array('result'=>array('network'=>array(),'console'=>array(),'reloaded'=>true)),
    'inspect_element'=>array('elements'=>array()),
    'responsive_matrix'=>array('results'=>array_fill(0, 3, array('snapshot'=>array()))),
    'site_scan'=>array('origin'=>'https://example.test','results'=>array(array('health'=>array('score'=>90)))),
);
foreach ($studio_tests as $operation => $evidence) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(array('operation'=>'browser.studio.'.$operation, 'args'=>array('tab_id'=>81,'query'=>'Increment','reload'=>true)));
    check_playwright(($route['tool'] ?? '') === 'local_studio' && $route['executor_lane'] === 'browser' && $route['read_only'] === true, "exact public Studio route for $operation");
    check_playwright(!$work->invoke(null, $route, array()), "Studio $operation does not acquire WordPress active work");
    $observation = array('action'=>'local_studio_run', 'arguments'=>$route['arguments']);
    $result = $evidence + array('ok'=>true, 'verified'=>true, 'stepType'=>'local_studio', 'tabId'=>81);
    check_playwright(PRSTUDIO_UC_Verifier::browser_result($observation, $result)['ok'], "Studio $operation verifies its actual response");
    $result['tabId'] = 82;
    check_playwright(!PRSTUDIO_UC_Verifier::browser_result($observation, $result)['ok'], "Studio $operation cannot verify a different tab");
}
$route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>'browser.studio.page_health','args'=>['tab_id'=>81,'device_id'=>'executor-fixture','browser_family'=>'chrome']]);
check_playwright(($route['arguments']['browser_family']??null)==='chrome' && ($route['arguments']['device_id']??null)==='executor-fixture', 'Studio preserves explicit browser family and executor identity');
$bad = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>'browser.studio.page_health','args'=>['tab_id'=>81,'browser_family'=>'unknown']]);
check_playwright(($bad['error']??'')==='browser_studio_family_invalid', 'Studio rejects invalid browser family without selecting a fallback');
foreach (['browser_scroll','browser_fill','browser_click','browser_close'] as $name) {
    $route=PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$name,'operation_kind'=>'tool','args'=>['tab_id'=>81,'selector'=>'#fixture','text'=>'fixture','to'=>'bottom']]);
    check_playwright(($route['executor_lane']??'')==='browser' && !$work->invoke(null,$route,[]), "Independent browser task $name never acquires the site work lock");
    check_playwright(!PRSTUDIO_UC_Control_Plane_V2::admit('read',$route)['allowed'], "$name retains effect admission");
}
$bad = PRSTUDIO_UC_Command_Compiler::compile(array('operation'=>'browser.studio.page_health'));
check_playwright(($bad['error'] ?? '') === 'browser_studio_target_required', 'Studio requires a bound tab or explicit URL');
$bad = PRSTUDIO_UC_Command_Compiler::compile(array('operation'=>'browser.studio.inspect_element','args'=>array('tab_id'=>12)));
check_playwright(($bad['error'] ?? '') === 'browser_studio_query_required', 'Studio element inspection requires a query');

$flowPlan = ['action'=>'playwright_flow','arguments'=>['steps'=>[
    ['action'=>'playwright_new_page'], ['type'=>'click'], ['type'=>'dom_snapshot'],
]]];
$results = [];
foreach (['open_tab', 'click', 'dom_snapshot'] as $index => $type) {
    $results[] = ['index'=>$index,'step_digest'=>hash('sha256','step-'.$index),
        'result'=>['stepType'=>$type,'verified'=>true,'effectVerified'=>$type==='dom_snapshot'?null:true]];
}
$batch = ['ok'=>true,'flow'=>true,'stepCount'=>3,'results'=>$results];
check_playwright(PRSTUDIO_UC_Verifier::browser_result($flowPlan, $batch)['ok'], 'ordered browser batch verifies from the actual receipts');
$badBatch = $batch;
$badBatch['results'][1]['result']['effectVerified'] = null;
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($flowPlan, $badBatch)['ok'], 'a later read cannot verify a batch click with unknown effect');
$badBatch = $batch;
$badBatch['results'][1]['result'] = $results[2]['result'];
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($flowPlan, $badBatch)['ok'], 'a substituted read cannot replace the expected click receipt');
$badBatch = $batch;
array_splice($badBatch['results'], 0, 1);
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($flowPlan, $badBatch)['ok'], 'a batch missing its first acknowledged receipt stays unverified');

$agentTask = ['action'=>'local.status','task_uuid'=>'fixture-local-task','device_uuid'=>'fixture-local-agent'];
$agentState = ['ok'=>true,'platform'=>'nt','tools'=>[],'browser'=>[]];
$agentReceipt = PRSTUDIO_UC_Verifier::browser_result($agentTask, $agentState);
check_playwright($agentReceipt['ok'] && $agentReceipt['effect_verified'] === null, 'authenticated Local status verifies without asserting a write');
unset($agentState['browser']);
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($agentTask, $agentState)['ok'], 'an incomplete Local status does not establish availability');

$fileTask = ['action'=>'local.fs.read','task_uuid'=>'file-task','device_uuid'=>'current-local',
    'arguments'=>['path'=>'fixture.bin','encoding'=>'base64','offset'=>0,'max_bytes'=>8]];
$body = "\x00\xFF\xA0\r\n";
$filePage = ['path'=>'C:\\work\\fixture.bin','size'=>strlen($body),'offset'=>0,'bytes'=>strlen($body),
    'binary'=>true,'text'=>null,'hex'=>null,'encoding'=>'base64','content'=>base64_encode($body),
    'sha256'=>hash('sha256',$body),'page_sha256'=>hash('sha256',$body),'truncated'=>false,'next_offset'=>null];
$receipt = PRSTUDIO_UC_Verifier::browser_result($fileTask, $filePage);
check_playwright($receipt['ok'] && $receipt['effect_verified'] === null, 'binary Local file bytes verify from their SHA-256');
$brokenPage = array_replace($filePage, ['content'=>base64_encode(str_repeat('x', strlen($body)))]);
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($fileTask, $brokenPage)['ok'], 'changed Base64 is rejected even at the expected length');
$binaryPrefix = substr($body, 0, 3);
$prefix = array_replace($filePage, ['bytes'=>3,'content'=>base64_encode($binaryPrefix),
    'page_sha256'=>hash('sha256',$binaryPrefix),'truncated'=>true,'next_offset'=>3]);
check_playwright(PRSTUDIO_UC_Verifier::browser_result($fileTask, $prefix)['ok'], 'a valid Local file page retains its next byte offset');
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($fileTask, array_replace($prefix, ['next_offset'=>4]))['ok'], 'a cursor cannot skip a byte');
$fileTask['arguments'] = ['path'=>'fixture.txt'];
$sample = "Local Ω\r\n";
$textPage = ['path'=>'C:\\work\\fixture.txt','size'=>strlen($sample),'offset'=>0,'bytes'=>strlen($sample),
    'binary'=>false,'text'=>$sample,'hex'=>null,'sha256'=>hash('sha256',$sample),'truncated'=>false,'next_offset'=>null];
check_playwright(PRSTUDIO_UC_Verifier::browser_result($fileTask, $textPage)['ok'], 'Local UTF-8 and CRLF survive a typed read');
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($fileTask, array_replace($textPage, ['text'=>str_replace("\r", '', $sample)]))['ok'], 'truncated Local text is unverified');
$smallPageTask = array_replace($fileTask, ['arguments'=>['path'=>'fixture.txt','encoding'=>'utf-8','max_bytes'=>1]]);
$character = "🙂";
$smallPage = array_replace($textPage, ['size'=>5,'bytes'=>4,'text'=>$character,'truncated'=>true,'next_offset'=>4,
    'page_sha256'=>hash('sha256',$character),'sha256'=>hash('sha256',$character.'x')]);
check_playwright(PRSTUDIO_UC_Verifier::browser_result($smallPageTask, $smallPage)['ok'], 'Local can deliver one whole UTF-8 character when a page limit lands inside it');
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($smallPageTask, array_replace($smallPage, ['text'=>'abcd','page_sha256'=>hash('sha256','abcd')]))['ok'], 'oversized arbitrary text does not qualify as a split character');
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($smallPageTask, array_replace($smallPage, ['page_sha256'=>str_repeat('a',64)]))['ok'], 'tampered checksums on Local resize pages are rejected');
$utf16 = "\x3D\xD8\x42\xDE";
$wideTask = array_replace($smallPageTask, ['arguments'=>['path'=>'fixture.txt','encoding'=>'utf-16-le','max_bytes'=>1]]);
$widePage = array_replace($smallPage, ['size'=>6,'boundary_base64'=>base64_encode($utf16),
    'page_sha256'=>hash('sha256',$utf16),'sha256'=>hash('sha256',$utf16."x\x00")]);
check_playwright(PRSTUDIO_UC_Verifier::browser_result($wideTask, $widePage)['ok'], 'an extended UTF-16 page verifies against its original encoded bytes');
unset($widePage['boundary_base64']);
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($wideTask, $widePage)['ok'], 'an extended non-UTF-8 page must carry original encoded bytes');
$batchTask = array_replace($fileTask, ['action'=>'local.fs.read_many','arguments'=>['paths'=>['fixture.txt','missing.txt']]]);
$batchResult = ['items'=>[['index'=>0,'ok'=>true,'file'=>$textPage],['index'=>1,'ok'=>false,'error'=>'file_not_found']],
    'total'=>2,'complete'=>true,'next_index'=>null];
check_playwright(PRSTUDIO_UC_Verifier::browser_result($batchTask, $batchResult)['ok'], 'ordered Local reads include an explicit per-file failure');
$brokenBatch = array_replace($batchResult, ['items'=>array_reverse($batchResult['items'])]);
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($batchTask, $brokenBatch)['ok'], 'Local batch cannot swap results for different files');
$documentTask = array_replace($fileTask, ['action'=>'local.analysis.file',
    'arguments'=>['path'=>'c:\\test\\sample.docx','limit'=>4,'expected_sha256'=>str_repeat('a',64)]]);
$documentPage = ['kind'=>'docx','size'=>1000,'sha256'=>str_repeat('a',64),
    'offset'=>0,'text_offset'=>0,'text_chars'=>8,'text'=>'caff','next_offset'=>4,
    'complete'=>false,'paragraph_count'=>1,'table_count'=>0];
check_playwright(PRSTUDIO_UC_Verifier::browser_result($documentTask, $documentPage)['ok'], 'Local document keeps its original snapshot and cursor');
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($documentTask, array_replace($documentPage, ['next_offset'=>5]))['ok'], 'Local document cannot skip characters');
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($documentTask, array_replace($documentPage, ['sha256'=>str_repeat('b',64)]))['ok'], 'a document snapshot cannot change during continuation');
$finalDoc = array_replace($documentPage, ['offset'=>4,'text_offset'=>4,'text'=>'è Ω!','next_offset'=>null,'complete'=>true]);
$documentTask['arguments']['offset'] = 4;
check_playwright(PRSTUDIO_UC_Verifier::browser_result($documentTask, $finalDoc)['ok'], 'document cursors count Unicode characters rather than bytes');
$hashTask = array_replace($fileTask, ['action'=>'local.fs.hash','arguments'=>['path'=>'fixture.txt']]);
$hashReceipt = ['path'=>'fixture.txt','algorithm'=>'sha256','digest'=>hash('sha256',$sample),'size'=>strlen($sample)];
check_playwright(PRSTUDIO_UC_Verifier::browser_result($hashTask, $hashReceipt)['ok'], 'Local fingerprint uses its own authenticated receipt');
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($hashTask, array_replace($hashReceipt, ['digest'=>'1234']))['ok'], 'a partial fingerprint is unverified');
$owner = str_repeat('a',64);
$startTask = ['action'=>'local.fs.search.start','task_uuid'=>'start-search','device_uuid'=>'current-local',
    'arguments'=>['_prstudio_owner_hash'=>$owner,'path'=>'fixture']];
$searchId = substr(hash('sha256', $owner.':'.$startTask['task_uuid']),0,40);
$search = ['id'=>$searchId,'state'=>'running','partial'=>false,'files_scanned'=>0,'matches'=>0,'poll_after_ms'=>250];
check_playwright(PRSTUDIO_UC_Verifier::browser_result($startTask, ['search'=>$search])['ok'], 'Local search starts with a verified handle tied to its owner and task');
$searchPageTask = array_replace($startTask, ['action'=>'local.fs.search.results','arguments'=>['search_id'=>$searchId,'limit'=>1]]);
$pageResult = ['search'=>$search,'results'=>[],'next_offset'=>0];
check_playwright(PRSTUDIO_UC_Verifier::browser_result($searchPageTask, $pageResult)['ok'], 'an active empty search page preserves its polling cursor');
$pageResult = ['search'=>array_replace($search,['state'=>'completed','files_scanned'=>2,'matches'=>2]),
    'results'=>[['relative'=>'first.txt']],'next_offset'=>1];
check_playwright(PRSTUDIO_UC_Verifier::browser_result($searchPageTask, $pageResult)['ok'], 'completed search results can be paged by the same handle');
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($searchPageTask, array_replace($pageResult,['next_offset'=>2]))['ok'], 'a Local search cursor cannot skip a recorded result');
$process = ['process_id'=>'local-test-process','status'=>'running','interactive_attached'=>true];
$statusTask = array_replace($startTask, ['action'=>'local.process.status','arguments'=>['process_id'=>$process['process_id']]]);
check_playwright(PRSTUDIO_UC_Verifier::browser_result($statusTask, $process)['ok'], 'a running Local process has a typed receipt without asserting process completion');
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($statusTask, array_replace($process,['process_id'=>'other']))['ok'], 'process status must identify the exact requested process');
$outputTask = array_replace($statusTask,['action'=>'local.process.read','arguments'=>['process_id'=>$process['process_id'],'offset'=>2,'limit'=>1]]);
$output = ['stream'=>'stdout','offset'=>2,'bytes'=>4,'text'=>$character,'next_offset'=>6,'total_bytes'=>7,'truncated'=>true];
check_playwright(PRSTUDIO_UC_Verifier::browser_result($outputTask, $output)['ok'], 'Local stream pages retain their actual byte progress');
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($outputTask, array_replace($output,['next_offset'=>7]))['ok'], 'a Local process cursor cannot skip output bytes');
$launchTask = array_replace($statusTask,['action'=>'local.process.start','arguments'=>[]]);
$newProcess = ['process_id'=>'777e4567-e89b-12d3-a456-426614174000','pid'=>401,'started_at'=>time(),
    'status'=>'running','interactive_attached'=>false];
$launchResult = ['ok'=>true,'terminal'=>true] + $newProcess;
$launchReceipt = ['schema'=>'rpsuite.task-effect.v1','task_id'=>$launchTask['task_uuid'],'operation_id'=>'process-launch',
    'attempt'=>1,'mutation_class'=>'mutation','effect'=>'confirmed','verified'=>true,'do_not_replay'=>true,
    'readback_required'=>false,'readback'=>['method'=>'local_process_registry']+$newProcess];
check_playwright(PRSTUDIO_UC_Verifier::local_process_start_receipt($launchTask,$launchResult,$launchReceipt)['ok'],
    'a terminal process-launch receipt can refer to a still-running child');
check_playwright(!PRSTUDIO_UC_Verifier::local_process_start_receipt($launchTask,$launchResult,
    array_replace($launchReceipt,['task_id'=>'different-task']))['ok'], 'managed process readback belongs to the exact queued task');
check_playwright(!PRSTUDIO_UC_Verifier::local_process_start_receipt($launchTask,array_replace($launchResult,['pid'=>402]),$launchReceipt)['ok'],
    'managed process readback rejects a different child PID');
$archiveTask = array_replace($statusTask,['action'=>'local.archive.inspect','arguments'=>['archive'=>'fixture.zip','max_entries'=>2]]);
$archiveResult = ['format'=>'zip','offset'=>0,'entries'=>[['path'=>'caffè.txt','size'=>3,'dir'=>false]],'truncated'=>true,
    'next_offset'=>1,'next_arguments'=>['archive'=>'fixture.zip','max_entries'=>2,'offset'=>1]];
check_playwright(PRSTUDIO_UC_Verifier::browser_result($archiveTask,$archiveResult)['ok'], 'archive metadata retains its typed continuation');
check_playwright(!PRSTUDIO_UC_Verifier::browser_result($archiveTask,array_replace($archiveResult,
    ['next_arguments'=>['archive'=>'different.zip','max_entries'=>2,'offset'=>1]]))['ok'], 'an archive continuation cannot substitute another path');
$workflowResult = ['ok'=>true,'workflow_id'=>'workspace-hash','objective_id'=>'execution-1',
    'results'=>[['steps'=>[$hashReceipt]]]];
foreach (['workflow.execute','workflow.resume'] as $workflowAction) {
    $workflowArgs = ['workflow_id'=>'workspace-hash','verified_procedure'=>true];
    if ('workflow.resume' === $workflowAction) $workflowArgs['objective_id'] = 'execution-1';
    $workflowTask = ['action'=>$workflowAction,'arguments'=>$workflowArgs,'task_uuid'=>'registry-task'];
    $workflowReceipt = ['schema'=>'rpsuite.task-effect.v1','task_id'=>'registry-task','operation_id'=>'local-registry-op',
        'attempt'=>1,'mutation_class'=>'idempotent','effect'=>'confirmed','verified'=>true,'do_not_replay'=>true,
        'readback_required'=>false,'readback'=>['method'=>'local_registry_readback','action'=>$workflowAction,
            'id'=>'workspace-hash','objective_id'=>'execution-1','completed_steps'=>1]];
    check_playwright(PRSTUDIO_UC_Verifier::local_registry_effect_receipt($workflowTask,$workflowResult,$workflowReceipt)['ok'],
        $workflowAction . ' accepts the Local idempotent class with persisted readback');
    check_playwright(!PRSTUDIO_UC_Verifier::local_registry_effect_receipt($workflowTask,$workflowResult,
        array_replace($workflowReceipt,['mutation_class'=>'read_only']))['ok'], $workflowAction . ' rejects a read-only receipt');
    $workflowReceipt['readback']['objective_id'] = 'other-execution';
    check_playwright(!PRSTUDIO_UC_Verifier::local_registry_effect_receipt($workflowTask,$workflowResult,$workflowReceipt)['ok'],
        $workflowAction . ' remains fenced to the original objective');
}
$pending = PRSTUDIO_UC_Bridge::local_task_response(['task_uuid'=>'resume-original','action'=>'local.fs.write','status'=>'queued']);
check_playwright($pending['next_action']['arguments']['read_only'] === true
    && $pending['next_action']['arguments']['args']['task_id'] === 'resume-original', 'poll the original Local task as a read after any operation');

if (!class_exists('WP_Error')) {
    class WP_Error {
        public function __construct(public string $code, public string $message, public array $data = []) {}
    }
}
$dispatchBrowser = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'browser_dispatch');
foreach (['lab','local','playwright','isolated'] as $retiredTarget) {
    $blocked = $dispatchBrowser->invoke(null, 'playwright_screenshot_page', ['browser_target'=>$retiredTarget]);
    check_playwright($blocked instanceof WP_Error && $blocked->code === 'prstudio_browser_local_retired'
        && $blocked->data['allowed_target'] === 'live', 'public browser dispatch rejects retired provider ' . $retiredTarget);
}
$blocked = $dispatchBrowser->invoke(null, 'local_studio_run', ['operation'=>'filesystem']);
check_playwright($blocked instanceof WP_Error && $blocked->code === 'prstudio_browser_local_retired',
    'Studio browser dispatch rejects operations that require the retired native executor');
foreach ([
    'browser_render_environment'=>'browser_render_environment',
    'browser.render.environment'=>'browser_render_environment',
    'browser_inspect_pseudo_state'=>'browser_inspect_pseudo_state',
    'browser.inspect.pseudo_state'=>'browser_inspect_pseudo_state',
] as $operation=>$tool) {
    $payload = ['tab_id'=>81,'device_id'=>'executor-fixture','pseudo_states'=>['hover'],'capture'=>true];
    $request = ['operation'=>$operation,'operation_kind'=>'tool','domain'=>'browser','args'=>$payload];
    $route = PRSTUDIO_UC_Command_Compiler::compile($request);
    check_playwright(($route['tool']??null)===$tool && ($route['executor_lane']??null)==='browser'
        && ($route['arguments']??null)===$payload && !($route['read_only']??true),
        "RpConnector exact operation reaches authorized browser write route $operation");
    check_playwright(empty(PRSTUDIO_UC_Command_Compiler::compile(array_replace($request,['domain'=>'wordpress']))['compiled']),
        "RpConnector does not move browser operation to WordPress executor $operation");
    check_playwright(!PRSTUDIO_UC_Control_Plane_V2::admit('read',$route)['allowed'],
        "RpConnector read scope cannot apply the browser override $operation");
}
$pickLocal = new ReflectionMethod(PRSTUDIO_UC_Bridge::class, 'select_local_agent');
$stale = ['device_uuid'=>'registered-stale','online'=>false];
$online = ['device_uuid'=>'current-local','online'=>true];
$second = ['device_uuid'=>'other-live-local','online'=>true];
check_playwright($pickLocal->invoke(null, [$stale, $online], '') === 'current-local', 'historical identities do not block the sole reachable Local');
check_playwright($pickLocal->invoke(null, [$stale, $online], 'registered-stale') === 'registered-stale', 'an explicit Local binding is never rerouted');
check_playwright($pickLocal->invoke(null, [$stale, $online, $second], '')->code === 'prstudio_local_agent_ambiguous', 'two live computers still require a destination');
check_playwright($pickLocal->invoke(null, [$stale], '') === 'registered-stale', 'a sole paired Local keeps its queued dispatch behavior');
check_playwright($pickLocal->invoke(null, [$stale, ['device_uuid'=>'also-offline']], '')->code === 'prstudio_local_agent_unavailable', 'multiple offline registrations are reported offline');
$handle = 'd8abfccc-2f72-4c8a-9477-bf528a04959f';
$normalize = new ReflectionMethod(PRSTUDIO_UC_Bridge::class,'normalize_local_browser_reference');
$alias=$normalize->invoke(null,'local.playwright.navigate',['local_browser_ref'=>$handle,'url'=>'https://example.test/']);
check_playwright($alias['session_id']===$handle && !isset($alias['local_browser_ref']), 'public Local browser reference becomes the exact worker session ID');
foreach (['navigate','observe','fill','click','press','close'] as $action) {
    check_playwright($normalize->invoke(null,'local.playwright.'.$action,['local_browser_ref'=>$handle])['session_id']===$handle, "public reference accepted by $action");
}
check_playwright($normalize->invoke(null,'local.playwright.observe',['session_id'=>$handle])['session_id']===$handle,'legacy exact session ID remains accepted');
check_playwright($normalize->invoke(null,'local.playwright.navigate',['session_id'=>'[REDACTED]'])->code==='prstudio_local_browser_reference_invalid','redacted reference rejected before enqueue');
check_playwright($normalize->invoke(null,'local.playwright.navigate',['local_browser_ref'=>$handle,'session_id'=>'11111111-1111-4111-8111-111111111111'])->code==='prstudio_local_browser_reference_conflict','conflicting reference aliases rejected before enqueue');
check_playwright($normalize->invoke(null,'local.playwright.close',[])->code==='prstudio_local_browser_reference_required','missing reference rejected before enqueue');
$task = [
    'device_uuid'=>'device-fixture',
    'action'=>'local.playwright.launch',
    'status'=>'completed',
    'task_uuid'=>'task-fixture',
    'result'=>['provider'=>'playwright_local','session_id'=>$handle,'url'=>'about:blank','applicationAccepted'=>true],
];
$receipt = [
    'schema'=>'rpsuite.task-effect.v1', 'task_id'=>'task-fixture', 'operation_id'=>'op-fixture',
    'attempt'=>1, 'mutation_class'=>'mutation', 'effect'=>'confirmed',
    'verified'=>true, 'do_not_replay'=>true, 'readback_required'=>false,
    'readback'=>['method'=>'playwright_session_state','action'=>'launch','session_id'=>$handle,'url'=>'about:blank','present'=>true],
];
$task['verification'] = PRSTUDIO_UC_Verifier::standalone_lifecycle_receipt($task, $task['result'], $receipt);
$public = PRSTUDIO_UC_Memory::redact(PRSTUDIO_UC_Bridge::local_task_response($task));
check_playwright($public['status'] === 'completed' && $public['_control_outcome']['verified'] === true, 'verified lifecycle status survives public task response');
check_playwright($public['result']['local_browser_ref'] === $handle && $public['result']['session_id'] === '[REDACTED]', 'owner-bound browser reference survives transport with session redaction intact');
check_playwright($public['result']['local_agent_device_id']==='device-fixture','verified launch exposes the exact Local device binding');

$task['verification']['receipt']['task_id'] = 'other-task';
$task['result']['verified'] = true;
$task['result']['local_browser_ref'] = $handle;
$public = PRSTUDIO_UC_Bridge::local_task_response($task);
check_playwright($public['status'] === 'execution_result_unverified' && !isset($public['result']['local_browser_ref']), 'cross-task or self-reported proof cannot expose a browser reference');

foreach (['fill','click','press'] as $verb) {
    $request=['session_id'=>$handle,'selector'=>'#entry'];
    $result=['ok'=>true,'provider'=>'playwright_local','session_id'=>$handle,'applicationAccepted'=>true,
        'target'=>['selector'=>'#entry']];
    $rb=['method'=>'playwright_input_postcondition','action'=>$verb,'session_id'=>$handle,
        'target'=>['selector'=>'#entry'],'present'=>true];
    if ($verb==='fill') {
        $request['value']='caffè 測試';$digest=hash('sha256',$request['value']);
        $result['observed_sha256']=$digest;
        $rb['expected_sha256']=$digest;$rb['observed_sha256']=$digest;
    } else {
        $request['postcondition']=['selector'=>'#marker','text'=>'Applied'];
        $digest=hash('sha256','Applied');
        $result['before_count']=1;$result['before_sha256']=hash('sha256','Before');
        $result['observed_sha256']=$digest;
        $rb['expected_sha256']=$digest;$rb['observed_sha256']=$digest;
        $rb['postcondition_selector_sha256']=hash('sha256','#marker');
        $rb['before_count']=1;$rb['before_sha256']=$result['before_sha256'];
        if ($verb==='press') {
            $request['key']='Enter';$rb['key_sha256']=hash('sha256','Enter');
        }
    }
    $t=['action'=>'local.playwright.'.$verb,'arguments'=>$request,'task_uuid'=>'input-task','status'=>'completed'];
    $r=array_replace($receipt,['task_id'=>'input-task','readback'=>$rb]);
    check_playwright(PRSTUDIO_UC_Verifier::is_standalone_lifecycle($t['action']),"typed effect required for $verb");
    $t['verification']=PRSTUDIO_UC_Verifier::standalone_lifecycle_receipt($t,$result,$r);
    check_playwright($t['verification']['ok'],"typed exact input receipt for $verb");
    $t['result']=$result;
    check_playwright(PRSTUDIO_UC_Bridge::local_task_response($t)['status']==='completed',"verified $verb survives public result");
    foreach (['session_id'=>'wrong','observed_sha256'=>str_repeat('0',64),'target'=>['selector'=>'#other']] as $field=>$bad) {
        $modified=$r;$modified['readback'][$field]=$bad;
        check_playwright(!PRSTUDIO_UC_Verifier::standalone_lifecycle_receipt($t,$result,$modified)['ok'],"$verb rejects mismatched $field");
    }
    $modified=$r;$modified['task_id']='different-task';
    check_playwright(!PRSTUDIO_UC_Verifier::standalone_lifecycle_receipt($t,$result,$modified)['ok'],"$verb rejects foreign task receipt");
    if ($verb!=='fill') {
        $changed=$result;$changed['before_sha256']=$digest;
        $modified=$r;$modified['readback']['before_sha256']=$digest;
        check_playwright(!PRSTUDIO_UC_Verifier::standalone_lifecycle_receipt($t,$changed,$modified)['ok'],"$verb rejects already true postcondition");
        $changed=$t;unset($changed['arguments']['postcondition']);
        check_playwright(!PRSTUDIO_UC_Verifier::standalone_lifecycle_receipt($changed,$result,$r)['ok'],"$verb dispatch alone is not verified");
    }
}

// Legacy Local receipt validation above is intentionally retained for historical tasks.
foreach (['local.playwright.launch','local.fs.read','local.process.start','desktop.bound','workflow.execute'] as $retiredAction) {
    $blocked = PRSTUDIO_UC_Bridge::dispatch_local($retiredAction, ['dry_run'=>true]);
    check_playwright($blocked instanceof WP_Error && $blocked->code === 'prstudio_native_executor_retired'
        && $blocked->data['status'] === 410 && $blocked->data['executed'] === false && $blocked->data['mutated'] === false,
        'Local dispatch fails closed before queue or simulation for ' . $retiredAction);
}

// Retired native ingress must remain closed even through old CLI and catalog entrypoints.
require_once $root . '/includes/class-prstudio-uc-local-recovery-entrypoint.php';
require_once $root . '/includes/class-prstudio-uc-local-capabilities.php';
foreach ([PRSTUDIO_UC_Local_Recovery_Entrypoint::execute(['capability'=>'files.read']),
    PRSTUDIO_UC_Local_Capabilities::dispatch_exact('local.workflow.execute',[]),
    PRSTUDIO_UC_Local_Capabilities::execute(['_prstudio_owner_hash'=>str_repeat('a',64)],['id'=>'local.skill.list'])] as $blocked) {
    check_playwright($blocked instanceof WP_Error && $blocked->code==='prstudio_native_executor_retired'
        && $blocked->data['status']===410 && !$blocked->data['executed'] && !$blocked->data['mutated'],
        'retired native compatibility ingress cannot execute or mutate');
}
$adminSource=file_get_contents($root.'/includes/class-prstudio-uc-admin.php');
check_playwright(!str_contains($adminSource,'127.0.0.1:19487')&&!str_contains($adminSource,'rpsuite-ping-connect')
    &&str_contains($adminSource,'prstudio_uc_pairing_code')&&str_contains($adminSource,"'prstudio_native_executor_retired'"),
    'admin pairing stays direct and stale native Ping cannot mint a pairing code');
