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
