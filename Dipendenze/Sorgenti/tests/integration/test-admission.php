<?php
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);
function wp_json_encode($value) { return json_encode($value); }

$plugin = rtrim($argv[1], '/\\');
require $plugin.'/includes/class-prstudio-uc-control-plane-v2.php';
require $plugin.'/includes/class-prstudio-uc-command-compiler.php';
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
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower($value)); }
function is_wp_error($value) { return false; }

final class PRSTUDIO_UC_Work_Session {
    public static array $journal = [];

    public static function resolve(string $workId): array {
        return ['work_id' => $workId !== '' ? $workId : 'unrelated-active-work'];
    }

    public static function checkpoint_for(string $workId, string $step, string $state, array $details, string $key, string $owner): void {
        self::$journal[] = [$workId, $step, $state, $owner];
    }
}

$scope = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'work_scope_for_args');
$fillRequest = ['operation'=>'browser_fill', 'operation_kind'=>'tool', 'objective'=>'Type a WooCommerce product name'];
$fill = PRSTUDIO_UC_Command_Compiler::compile($fillRequest);
check($scope->invoke(null, $fillRequest, $fill) === ['browser'], 'exact browser input uses the browser work scope');
check($scope->invoke(null, ['operation'=>'product_update'], ['compiled'=>true, 'kind'=>'tool', 'executor_lane'=>'wordpress_native']) === ['wordpress'], 'native persistent tool retains the WordPress work scope');

$checkpoint = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'checkpoint_command');
$status = ['compiled'=>true, 'kind'=>'tool', 'tool'=>'browser_status', 'executor_lane'=>'browser'];
$checkpoint->invoke(null, $status, ['status'=>'completed', 'verified'=>true], [], 'fixture-owner');
check(PRSTUDIO_UC_Work_Session::$journal === [], 'browser status without work ID cannot write another work checkpoint');

$owned = ['work_id'=>'work-fixture'];
$checkpoint->invoke(null, $fill, ['ok'=>true, 'status'=>'waiting', 'terminal'=>false], $owned, 'fixture-owner');
$checkpoint->invoke(null, $fill, ['ok'=>true, 'status'=>'completed', 'terminal'=>true, 'verified'=>true], $owned, 'fixture-owner');
check(PRSTUDIO_UC_Work_Session::$journal === [
    ['work-fixture', 'browser_fill', 'pending', 'fixture-owner'],
    ['work-fixture', 'browser_fill', 'verified', 'fixture-owner'],
], 'an explicit work records pending dispatch and preserves owner at verification');
require_once $plugin.'/includes/class-prstudio-uc-execution-guard.php';
check(PRSTUDIO_UC_Execution_Guard::read_only_requested(['mode'=>'read_only']), 'mode-only read lock recognized by executor guard');
PRSTUDIO_UC_Execution_Guard::enter(['mode'=>'read_only']);
PRSTUDIO_UC_Execution_Guard::enter(['mode'=>'execute']);
check(PRSTUDIO_UC_Execution_Guard::restricted(), 'nested execute cannot remove inherited read lock');
PRSTUDIO_UC_Execution_Guard::leave();
check(PRSTUDIO_UC_Execution_Guard::restricted(), 'parent read lock retained');
PRSTUDIO_UC_Execution_Guard::leave();
check(!PRSTUDIO_UC_Execution_Guard::restricted(), 'read lock released at scope exit');
exit($failed ? 1 : 0);
