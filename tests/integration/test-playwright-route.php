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
    check_playwright($work->invoke(null, $route, array()) === in_array($operation, array('click','fill','press'), true), "WordPress work isolation for $operation");
}
$bad = PRSTUDIO_UC_Command_Compiler::compile($request + array('operation'=>'evaluate'));
check_playwright(empty($bad['compiled']) && ($bad['error'] ?? null) === 'local_playwright_operation_unknown', 'unknown operation does not fall through to browser or shell');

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
$pending = PRSTUDIO_UC_Bridge::local_task_response(['task_uuid'=>'resume-original','action'=>'local.fs.write','status'=>'queued']);
check_playwright($pending['next_action']['arguments']['read_only'] === true
    && $pending['next_action']['arguments']['args']['task_id'] === 'resume-original', 'poll the original Local task as a read after any operation');

if (!class_exists('WP_Error')) {
    class WP_Error {
        public function __construct(public string $code, public string $message, public array $data = []) {}
    }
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
$task = [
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

$task['verification']['receipt']['task_id'] = 'other-task';
$task['result']['verified'] = true;
$task['result']['local_browser_ref'] = $handle;
$public = PRSTUDIO_UC_Bridge::local_task_response($task);
check_playwright($public['status'] === 'execution_result_unverified' && !isset($public['result']['local_browser_ref']), 'cross-task or self-reported proof cannot expose a browser reference');
