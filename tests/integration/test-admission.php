<?php
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);
function wp_json_encode($value) { return json_encode($value); }

$plugin = rtrim($argv[1], '/\\');
require $plugin.'/includes/class-prstudio-uc-control-plane-v2.php';
require $plugin.'/includes/class-prstudio-uc-mcp-v5.php';
$gateway = file_get_contents($plugin.'/standalone-gateway/index.php');
function extract_function_block($source, $first, $next) {
    $start = strpos($source, "function $first(");
    $end = strpos($source, "function $next(", $start + 1);
    if ($start === false || $end === false) throw new RuntimeException('Missing source block');
    return substr($source, $start, $end - $start);
}
eval(extract_function_block($gateway, 'rpsg_read_only_requested', 'rpsg_recovery'));
eval(str_replace('dirname(__DIR__)', var_export($plugin, true),
    extract_function_block($gateway, 'rpsg_simulation_requested', 'rpsg_job_resources')));

$failed = 0;
function check($pass, $label) {
    global $failed;
    echo ($pass ? 'PASS ' : 'FAIL ').$label.PHP_EOL;
    if (!$pass) $failed++;
}
function wp_admission_for_forwarded(array $request, array $compiled): array {
    // Exact durable gateway contract at dispatch. Never remove a read lock.
    if ('read' === rpsg_job_effect($request)) $request['read_only'] = true;
    $requested = PRSTUDIO_UC_Control_Plane_V2::requested_effect('', $request);
    return PRSTUDIO_UC_Control_Plane_V2::admit($requested, $compiled);
}
$plan = array('compiled'=>true, 'kind'=>'tool', 'intent'=>'browser.navigate', 'tool'=>'browser_navigate',
    'executor_lane'=>'browser','read_only'=>false,'mutation'=>true,'destructive'=>false,
    'runtime_effect'=>'session','site_effect'=>'read');
$navigation = array('operation'=>'browser.navigate','operation_kind'=>'capability','domain'=>'browser',
    'mode'=>'execute', 'read_only'=>false, 'args'=>array('target'=>'https://example.com/'));
check('write' === rpsg_job_effect($navigation), 'gateway classifies browser session action conservatively');
check(wp_admission_for_forwarded($navigation, $plan)['allowed'], 'explicit execute survives durable gateway forwarding');
$readRequest = array_replace($navigation, array('read_only'=>true));
check(!wp_admission_for_forwarded($readRequest, $plan)['allowed'], 'conflicting read-only flag retains the hard deny');
$inspect = array_replace($navigation, array('mode'=>'inspect'));
check(!wp_admission_for_forwarded($inspect, $plan)['allowed'], 'inspect cannot escalate to navigation');
$analytics = array('operation'=>'gsc_search_analytics','operation_kind'=>'tool','mode'=>'read_only','read_only'=>true);
check('read' === rpsg_job_effect($analytics), 'analytics remains classified as read');
$commerceWrite = array('operation'=>'product_update','operation_kind'=>'tool','mode'=>'read_only','read_only'=>true);
$writePlan = array('intent'=>'product_update','mutation'=>true,'destructive'=>false,'site_effect'=>'write');
check(!wp_admission_for_forwarded($commerceWrite, $writePlan)['allowed'], 'unrelated WordPress write still denied');
$preflight = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'preflight_plan');
$executionPreview = $preflight->invoke(null, $plan, $navigation + array('dry_run'=>true));
check($executionPreview['admission']['allowed'] && $executionPreview['would_mutate'], 'execute preview reports session admission');
check($executionPreview['simulation'] && !$executionPreview['executed'] && !$executionPreview['mutated'], 'preview still cannot dispatch');
$readPreview = $preflight->invoke(null, $plan, $readRequest + array('dry_run'=>true));
check(!$readPreview['admission']['allowed'] && $readPreview['would_mutate'], 'read preview blocks browser session action');
exit($failed ? 1 : 0);
