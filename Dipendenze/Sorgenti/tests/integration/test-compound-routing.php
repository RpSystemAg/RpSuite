<?php
declare(strict_types=1);
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);

function sanitize_key($v): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$v)); }
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
function trailingslashit($value): string { return rtrim((string) $value, '/\\') . '/'; }
function is_wp_error($v): bool { return $v instanceof WP_Error; }
final class WP_Error {
    public function __construct(private string $code, private string $message, private array $details) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->details; }
}
final class PRSTUDIO_UC_Execution_Gateway {
    public static array $calls = [];
    public static array $responses = [];
    public static function execute(array $request): array {
        self::$calls[] = $request;
        return array_shift(self::$responses);
    }
}
function check_compound(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
$root = $argv[1];
require $root . '/includes/class-prstudio-uc-command-compiler.php';
require $root . '/includes/class-prstudio-uc-mcp-v5.php';

$local_path = 'C:/fixture/benvenuto-è.csv';
$local_args = ['path'=>$local_path, 'offset'=>17, 'max_bytes'=>128, 'encoding'=>'base64'];
foreach (['', 'tool'] as $operation_kind) {
    $read = PRSTUDIO_UC_Command_Compiler::compile([
        'operation'=>'local.fs.read', 'operation_kind'=>$operation_kind, 'args'=>$local_args,
    ]);
    check_compound(($read['kind'] ?? '') === 'local_core' && ($read['action'] ?? '') === 'local.fs.read'
        && ($read['read_only'] ?? false) && ($read['arguments'] ?? null) === $local_args,
        'public Local read preserves owner, path, byte cursor and encoding (' . ($operation_kind ?: 'inferred') . ')');
}
foreach (['local.status','local.fs.stat','local.fs.hash','local.fs.list','local.fs.find',
    'local.fs.watch.list','local.fs.watch.poll','local.archive.inspect','local.analysis.file'] as $operation) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$operation]);
    check_compound(($route['action'] ?? '') === $operation && ($route['read_only'] ?? false),
        $operation . ' resolves to the native read even during bridge classification');
}
$wrong_domain = PRSTUDIO_UC_Command_Compiler::compile(['domain'=>'wordpress', 'operation'=>'local.fs.read', 'args'=>$local_args]);
check_compound(empty($wrong_domain['compiled']), 'an explicit WordPress owner cannot dispatch a Local read');
$unknown = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>'local.fs.unknown', 'operation_kind'=>'tool']);
check_compound(empty($unknown['compiled']), 'the exact Local tool route does not accept arbitrary opcodes');
$write = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>'local.fs.write', 'operation_kind'=>'tool', 'read_only'=>true]);
check_compound(empty($write['compiled']), 'the exact Local read route cannot classify a write as a read');

$batch = PRSTUDIO_UC_Command_Compiler::compile([
    'domain'=>'local', 'entity'=>'filesystem', 'operation'=>'local.fs.read_many',
    'args'=>['paths'=>['C:/fixture/a.txt','C:/fixture/b.txt'], 'start_index'=>1],
]);
check_compound(($batch['action'] ?? '') === 'local.fs.read_many' && ($batch['read_only'] ?? false)
    && ($batch['arguments']['start_index'] ?? null) === 1 && count($batch['arguments']['paths']) === 2,
    'Local batch file read keeps the exact owner, page and ordered paths');
foreach (['start','results','list','cancel'] as $step) {
    $operation = "local.fs.search.{$step}";
    $local = PRSTUDIO_UC_Command_Compiler::compile(['domain'=>'local', 'entity'=>'filesystem', 'operation'=>$operation]);
    check_compound(($local['action'] ?? '') === $operation && ($local['read_only'] ?? false), 'Local search route ' . $step . ' keeps the exact action');
}

$run = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'execute_compiled_command');
$leaf = ['kind'=>'capability','executor_lane'=>'wordpress_native','read_only'=>true,'capability'=>'fixture.read'];
$next = ['capability'=>'fixture.followup','arguments'=>['id'=>901]] + $leaf;
$plan = ['kind'=>'compound','steps'=>[$leaf,$next]];
$reader = ['tool'=>'prstudio_job','arguments'=>['job_id'=>'original-fixture']];
PRSTUDIO_UC_Execution_Gateway::$responses = [['ok'=>true,'terminal'=>false,'status'=>'pending','next_action'=>$reader], ['ok'=>true]];
$res = $run->invoke(null, $plan, []);
check_compound(is_wp_error($res) && count(PRSTUDIO_UC_Execution_Gateway::$calls) === 1
    && ($res->get_error_data()['partial_results'][0]['next_action'] ?? null) === $reader,
    'pending reader retains original handle and stops the compound');

$plan['steps'][1]['bindings'] = ['id'=>'$steps.0.result.id'];
PRSTUDIO_UC_Execution_Gateway::$calls = [];
PRSTUDIO_UC_Execution_Gateway::$responses = [['ok'=>true,'result'=>[]], ['ok'=>true]];
$res = $run->invoke(null, $plan, []);
check_compound(is_wp_error($res) && $res->get_error_code() === 'compound_binding_result_missing'
    && count(PRSTUDIO_UC_Execution_Gateway::$calls) === 1,
    'missing binding cannot execute a fallback target');

$plan['steps'][1]['bindings'] = ['id'=>'$steps.0.id'];
PRSTUDIO_UC_Execution_Gateway::$calls = [];
PRSTUDIO_UC_Execution_Gateway::$responses = [['ok'=>true,'history'=>['id'=>701]], ['ok'=>true]];
$res = $run->invoke(null, $plan, []);
check_compound(is_wp_error($res) && count(PRSTUDIO_UC_Execution_Gateway::$calls) === 1,
    'exact binding never searches unrelated nested data');

$plan['steps'][1]['bindings'] = ['id'=>'$steps.0.result.id','enabled'=>'$steps.0.result.enabled'];
PRSTUDIO_UC_Execution_Gateway::$calls = [];
PRSTUDIO_UC_Execution_Gateway::$responses = [['ok'=>true,'result'=>['id'=>0,'enabled'=>false]], ['ok'=>true]];
$res = $run->invoke(null, $plan, []);
$args = PRSTUDIO_UC_Execution_Gateway::$calls[1]['arguments'] ?? [];
check_compound(($res['ok'] ?? null) === true && $args['id'] === 0 && $args['enabled'] === false,
    'exact binding preserves zero and false values');

$nested = PRSTUDIO_UC_Command_Compiler::compile(['commands'=>[
    ['operation'=>'prstudio_health','operation_kind'=>'tool'],
    ['commands'=>[['operation'=>'prstudio_health','operation_kind'=>'tool']]],
]]);
check_compound(empty($nested['compiled']) && ($nested['error'] ?? '') === 'compound_nested_unsupported',
    'unsupported nested plan is rejected before any dispatch');
require $root . '/includes/class-prstudio-uc-engineering-workbench.php';
$resident = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>'engineering_status','operation_kind'=>'tool']);
PRSTUDIO_UC_Execution_Gateway::$calls = [];
PRSTUDIO_UC_Execution_Gateway::$responses = [['ok'=>true]];
$res = $run->invoke(null, ['kind'=>'compound','steps'=>[$resident,$leaf]], []);
check_compound(!is_wp_error($res) && ($res['steps'][0]['process_runner'] ?? '') === 'argv_no_shell'
    && count(PRSTUDIO_UC_Execution_Gateway::$calls) === 1, 'synchronous engineering status can run inside a compound');
$browser = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>'browser_open','operation_kind'=>'tool','args'=>['url'=>'https://fixture.invalid/']]);
PRSTUDIO_UC_Execution_Gateway::$calls = [];
$res = $run->invoke(null, ['kind'=>'compound','steps'=>[$leaf,$browser]], []);
check_compound(is_wp_error($res) && $res->get_error_code() === 'compound_async_requires_orchestrator_sequence'
    && PRSTUDIO_UC_Execution_Gateway::$calls === [], 'asynchronous browser action is still rejected before any dispatch');

require $root . '/includes/class-prstudio-uc-complete-runtime-registry.php';
require $root . '/includes/class-prstudio-uc-backend-executability.php';
require $root . '/includes/class-prstudio-uc-complete-action-executor.php';
require $root . '/includes/class-wpaib-rest.php';

$compile = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'compile_control_command');
$admit_read = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'compiled_route_read_only');
$native_actions = [
    'append-custom-css' => 'wordpress_native',
    'inject-script' => 'prstudio_complete_native',
    'patch-asset' => 'prstudio_complete_native',
    'patch-template' => 'prstudio_complete_native',
    'purge-cache' => 'wordpress_native',
    'remove-injected-script' => 'prstudio_complete_native',
    'set-custom-css' => 'wordpress_native',
];
foreach (['playwright-goto', 'headers', 'fetch'] as $action) {
    $operation = "legacy.browser.frontend-manage.$action";
    $route = $compile->invoke(null, ['domain'=>'browser', 'operation_kind'=>'capability', 'operation'=>$operation]);
    check_compound(!empty($route['compiled']) && $route['executor_lane'] === 'browser'
        && $route['capability'] === $operation, "$operation keeps the declared Browser execution lane");
}
$old_request = ['operation_kind'=>'capability', 'operation'=>'legacy.browser.frontend-manage.patch-asset'];
foreach (['local', 'wordpress'] as $domain) {
    $rejected = $compile->invoke(null, ['domain'=>$domain] + $old_request);
    check_compound(empty($rejected['compiled']) && ($rejected['error'] ?? '') === 'command_domain_route_conflict',
        "$domain cannot select a frontend operation outside its declared domain");
}
$unknown_frontend = $compile->invoke(null, ['operation'=>'legacy.browser.frontend-manage.unknown', 'operation_kind'=>'capability']);
check_compound(empty($unknown_frontend['compiled']), 'an unknown frontend action cannot acquire a native owner');

foreach ($native_actions as $slug => $provider) {
    $operation = "legacy.browser.frontend-manage.$slug";
    $action = str_replace('-', '_', $slug);
    $binding = PRSTUDIO_UC_Backend_Executability::binding_for('/frontend-manage', $action);
    check_compound($binding['implemented'] && $binding['provider'] === $provider, "$operation has its expected WordPress backend");
    $route = $compile->invoke(null, ['domain'=>'browser', 'operation_kind'=>'capability', 'operation'=>$operation]);
    check_compound(!empty($route['compiled']) && $route['executor_lane'] === 'wordpress_native'
        && $route['capability'] === $operation, "$operation keeps its Browser-domain contract and reports the WordPress lane");
    check_compound(!$admit_read->invoke(null, $route) && $route['mutation'] && $route['destructive'] === ($slug === 'remove-injected-script'),
        "$operation preserves write and destructive admission");
}
$settings = ['operation'=>'rpconnector_frontend_manage', 'domain'=>'browser', 'args'=>['action'=>'append_custom_css', 'css'=>'body {}']];
$frontend = $compile->invoke(null, $settings);
check_compound(!empty($frontend['compiled']) && $frontend['executor_lane'] === 'wordpress_native'
    && $frontend['capability'] === 'legacy.browser.frontend-manage.append-custom-css', 'the frontend family uses the selected action owner');
PRSTUDIO_UC_Execution_Gateway::$calls = [];
PRSTUDIO_UC_Execution_Gateway::$responses = [['ok'=>true]];
$res = $run->invoke(null, $frontend, []);
$request = PRSTUDIO_UC_Execution_Gateway::$calls[0] ?? [];
check_compound(($res['ok'] ?? false) && ($request['capability'] ?? '') === $frontend['capability']
    && ($request['public_context']['executor_lane'] ?? '') === 'wordpress_native'
    && ($request['arguments']['css'] ?? '') === 'body {}', 'MCP sends the exact action and payload to the PHP capability gateway');
