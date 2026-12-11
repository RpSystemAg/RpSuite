<?php
declare(strict_types=1);
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);
final class WP_Error {
    public function __construct(private string $code, private string $message, private array $data = []) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function demand_flow(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS $message\n";
}
$root = $argv[1];
require $root . '/includes/class-prstudio-uc-mcp-v5.php';
require $root . '/includes/class-prstudio-uc-turn.php';

$phase = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'flow_phase_outcome');
$out = $phase->invoke(null, [], ['ok'=>true,'status'=>'pending','terminal'=>false,'task_id'=>'original-task-01'], 0.1);
demand_flow(($out['pending'] ?? false) && $out['handle_id'] === 'original-task-01',
    'asynchronous phase keeps the original task');
$failed = PRSTUDIO_UC_Turn::normalize(['ok'=>false,'status'=>'failed','terminal'=>true,'reason'=>'missing_phase_input'], 'corr_flow');
demand_flow($failed['status'] !== 'completed' && $failed['terminal'], 'a failed workflow is not reported as completed');
$next = [
    'tool'=>'prstudio_command',
    'arguments'=>['operation'=>'example_workflow','operation_kind'=>'workflow','mode'=>'execute',
        'args'=>['resume'=>true,'request_id'=>'original-flow-request']],
];
$wait = PRSTUDIO_UC_Turn::normalize([
    'status'=>'waiting_external','terminal'=>false,'next_action'=>$next,
], 'corr_flow');
demand_flow($wait['status'] === 'pending' && !$wait['terminal'] && $wait['next_action'] === $next,
    'workflow wait keeps a typed resume instruction');
$missing = PRSTUDIO_UC_Turn::normalize([
    'status'=>'waiting_external','terminal'=>false,'original_task_id'=>'original-task-01',
], 'corr_flow');
demand_flow($missing['terminal'] && $missing['status'] !== 'completed',
    'workflow without a resumable checkpoint cannot be reported as complete');
require_once $root . '/includes/class-prstudio-uc-flow-continuation.php';
function wp_salt($scheme): string { return 'fixture-salt'; }
function get_option($value, $default = null) { return $GLOBALS['flow_fixture'][$value] ?? $default; }
$normalize = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'workflow_continuation_result');
$initial = ['status'=>'waiting_external','terminal'=>false,'original_task_id'=>'original-task-01'];
PRSTUDIO_UC_Execution_Guard::enter(['read_only'=>true]);
try {
    $result = $normalize->invoke(null, 'example_workflow', $initial, 'original-flow-request', ['work_id'=>'work-fixture']);
} finally {
    PRSTUDIO_UC_Execution_Guard::leave();
}
$expected = $next;
$expected['arguments']['work_id'] = 'work-fixture';
$expected['arguments']['read_only'] = true;
demand_flow($result['next_action'] === $expected, 'resume keeps the original workflow and work ID with the read lock intact');

$public = PRSTUDIO_UC_Outcome::normalize([
    'ok'=>true,'status'=>'pending','terminal'=>false,'next_action'=>$expected,
    'result'=>['read_only'=>false,'_r10_command'=>['read_only'=>false], 'original_task_id'=>'original-task-01','verified'=>false],
]);
demand_flow($public['status'] === 'pending' && $public['terminal'] === false
           && $public['next_action'] === $expected, 'public outcome does not finalize a waiting workflow without a top-level job ID');

$actor = ['client_id'=>'original-user'];
$key = PRSTUDIO_UC_Flow_Continuation::key('original-flow-request',$actor);
$owner = hash_hmac('sha256','original-user','fixture-salt|rpsuite-r89-flow-owner');
$GLOBALS['flow_fixture'][$key] = ['schema'=>'r89','owner'=>$owner,'state'=>'blocked','result'=>['status'=>'failed','terminal'=>true]];
$claim = PRSTUDIO_UC_Flow_Continuation::claim_resume('original-flow-request',$actor);
demand_flow(($claim['terminal'] ?? false) && $claim['record']['result']['status'] === 'failed'
    && !PRSTUDIO_UC_Flow_Continuation::claim_resume('original-flow-request',['client_id'=>'other-user'])['ok'],
    'terminal checkpoint is visible only to its original owner');
function sanitize_key($value): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$value)); }
function wp_generate_uuid4(): string { return 'workflow-fixture-execution'; }
final class PRSTUDIO_UC_Capability_Registry {
    public static function get(string $id): array { return ['input_schema'=>[], 'read_only'=>true]; }
}
final class PRSTUDIO_UC_Schema_Validator {
    public static function validate(array $arguments, array $schema): array { return []; }
}
final class PRSTUDIO_UC_Execution_Gateway {
    public static array $calls = [];
    public static array $responses = [];
    public static function execute(array $request): array {
        self::$calls[] = $request + ['guard_read_only'=>PRSTUDIO_UC_Execution_Guard::restricted()];
        return self::$responses ? array_shift(self::$responses) : ['ok'=>true,'status'=>'completed','verified'=>true];
    }
}
$execute = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'execute_flow');
$steps = [
    ['capability'=>'fixture.read','arguments'=>['name'=>'first'],'phase_id'=>'a'],
    ['capability'=>'fixture.read','arguments'=>['name'=>'second'],'phase_id'=>'b'],
];
$common = ['idempotency_key'=>'original-flow-idempotency','request_id'=>'original-flow-request'];
$execute->invoke(null, $common + ['steps'=>$steps], $actor);
$ids = array_column(PRSTUDIO_UC_Execution_Gateway::$calls, 'idempotency_key');
demand_flow(count($ids) === 2 && $ids[0] !== $ids[1], 'different phases of one workflow have distinct identities');
PRSTUDIO_UC_Execution_Gateway::$calls = [];
$execute->invoke(null, $common + ['steps'=>[$steps[1]],'_r89_phase_offset'=>1], $actor);
demand_flow(PRSTUDIO_UC_Execution_Gateway::$calls[0]['idempotency_key'] === $ids[1],
    'resumed phase retains its original identity');
function r89_test_cas(string $key, array $old, array $new): bool {
    if (($GLOBALS['flow_fixture'][$key] ?? null) !== $old) return false;
    $GLOBALS['flow_fixture'][$key] = $new;
    return true;
}
final class PRSTUDIO_UC_Store {
    public static array $reads = [];
    public static function get_task(string $id): ?array {
        self::$reads[] = $id;
        if ($id !== 'original-task-01') return null;
        return ['status'=>'completed','result'=>['snapshot'=>['text'=>'Read from the same page']],
            'verification'=>['ok'=>true]];
    }
}
$GLOBALS['flow_fixture'][$key] = [
    'schema'=>'r89','owner'=>$owner,'state'=>'waiting','revision'=>1,'steps'=>$steps,
    'args'=>$common + ['read_only'=>true,'work_id'=>'work-fixture'],
    'rows'=>[['index'=>0,'pending'=>true,'ok'=>false]],'cursor'=>1,'vars'=>[],
    'handle'=>['kind'=>'browser_task','id'=>'original-task-01'],
];
PRSTUDIO_UC_Execution_Gateway::$calls = [];
$resume = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'durable_flow_resume');
$done = $resume->invoke(null, 'original-flow-request', $actor);
$request = PRSTUDIO_UC_Execution_Gateway::$calls[0] ?? [];
demand_flow($done['terminal'] && $done['status'] === 'completed_verified'
    && PRSTUDIO_UC_Store::$reads === ['original-task-01']
    && count(PRSTUDIO_UC_Execution_Gateway::$calls) === 1
    && $request['arguments'] === ['name'=>'second']
    && $request['work_id'] === 'work-fixture'
    && $request['idempotency_key'] === $ids[1] && $request['guard_read_only'],
    'durable resume reads the original task and dispatches only the next phase under the stored read lock');
$again = $resume->invoke(null, 'original-flow-request', $actor);
demand_flow($again['terminal'] && $again['deduplicated']
    && count(PRSTUDIO_UC_Execution_Gateway::$calls) === 1,
    'a completed workflow returns its stored receipt without replay');
$completed = $normalize->invoke(null, 'example_workflow', $done, 'original-flow-request', []);
$completed['_r10_command'] = ['read_only'=>false];
$public = PRSTUDIO_UC_Outcome::normalize(PRSTUDIO_UC_Turn::normalize($completed, 'corr_flow'));
demand_flow($public['status'] === 'completed' && $public['verified'] === true
    && $public['result']['business_outcome_verified'] === false,
    'verified resumed phases settle the public job without claiming the business outcome');

$retryStep = $steps[0] + ['retry'=>['policy'=>'transient_only','max_attempts'=>3,'backoff_seconds'=>[0,0]]];
$denied = ['ok'=>false,'status'=>'technical_error','error'=>['code'=>'navigation_failed','retryable'=>false]];
PRSTUDIO_UC_Execution_Gateway::$calls = [];
PRSTUDIO_UC_Execution_Gateway::$responses = [$denied];
$rejected = $execute->invoke(null, $common + ['steps'=>[$retryStep]], $actor);
demand_flow(count(PRSTUDIO_UC_Execution_Gateway::$calls) === 1 && empty($rejected['ok']),
    'explicit retry denial is terminal despite technical_error status');

$retryable = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'flow_retryable');
foreach ([
    [$denied, false],
    [['status'=>'timeout','retryable'=>false], false],
    [['status'=>'technical_error','retryable'=>true,'error'=>['retryable'=>false]], false],
    [['status'=>'technical_error','retryable'=>false,'error'=>['retryable'=>true]], false],
    [['status'=>'timeout','retryable'=>'false'], false],
    [new WP_Error('network_timeout','Network timeout',['retryable'=>false]), false],
    [new WP_Error('network_timeout','Network timeout',['retryable'=>true]), true],
    [new WP_Error('network_timeout','Network timeout'), true],
    [['status'=>'timeout'], true],
    [['status'=>'technical_error','error'=>['retryable'=>true]], true],
    [['status'=>'validation_failed'], false],
] as $i => [$value,$expectedRetry]) {
    demand_flow($retryable->invoke(null, $value) === $expectedRetry, 'retry policy case ' . $i);
}
PRSTUDIO_UC_Execution_Gateway::$calls = [];
PRSTUDIO_UC_Execution_Gateway::$responses = [['ok'=>false,'status'=>'technical_error','error'=>['retryable'=>true]]];
$retried = $execute->invoke(null, $common + ['steps'=>[$retryStep]], $actor);
demand_flow(count(PRSTUDIO_UC_Execution_Gateway::$calls) === 2 && !empty($retried['ok'])
    && PRSTUDIO_UC_Execution_Gateway::$calls[0]['idempotency_key'] === PRSTUDIO_UC_Execution_Gateway::$calls[1]['idempotency_key'],
    'authorized transient retry retains identity and can recover');
