<?php
declare(strict_types=1);
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);

function sanitize_key($v): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$v)); }
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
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
