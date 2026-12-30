<?php
declare(strict_types=1);
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);
function is_wp_error($value): bool { return false; }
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
    public static array $results = [];
    public static function execute(array $request): array {
        $index=count(self::$calls);
        self::$calls[] = $request + ['guard_read_only'=>PRSTUDIO_UC_Execution_Guard::restricted()];
        return self::$results[$index]??['ok'=>true,'status'=>'completed','verified'=>true];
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
PRSTUDIO_UC_Execution_Gateway::$calls = [];
PRSTUDIO_UC_Execution_Gateway::$results = [
    ['ok'=>true,'status'=>'completed','result'=>['audit_id'=>'generated-audit-id']],
    ['ok'=>true,'status'=>'completed','verified'=>true],
];
$execute->invoke(null,$common+['steps'=>[
    ['capability'=>'fixture.read','arguments'=>['path'=>'fixture.txt'],'save_as'=>'audit_start'],
    ['capability'=>'fixture.read','arguments'=>['audit_id'=>'${audit_start.result.audit_id}']],
]],$actor);
demand_flow(PRSTUDIO_UC_Execution_Gateway::$calls[1]['arguments']['audit_id']==='generated-audit-id',
    'a same-flow audit ID is resolved from the actual prior capability result');
PRSTUDIO_UC_Execution_Gateway::$results = [];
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
$recover = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'recover_workflow');
$GLOBALS['flow_fixture'][$key]['args']['workflow_id'] = 'example_workflow';
$status = $recover->invoke(null, ['args'=>['request_id'=>'original-flow-request']], $actor, false);
demand_flow($status['workflow_state'] === 'waiting' && !$status['workflow_terminal']
    && $status['workflow_resume']['read_only'] === true && $status['phases_total'] === 2
    && PRSTUDIO_UC_Execution_Gateway::$calls === [], 'workflow status is compact and does not dispatch');
$done = $recover->invoke(null, ['args'=>['request_id'=>'original-flow-request']], $actor, true);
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

/* Native evidence contract: a successful read must bind exact arguments and bytes.
 * Stub only this unit boundary; hosted pilot runs real WordPress and actual files. */
final class WPAIB_Files {
    public static array $fixture=[];
    public static function read_file($p,$o,$l){return self::$fixture;}
    public static function hash_path($p){return ['path'=>$p,'sha256'=>self::$fixture['sha256'],'is_link'=>false];}
}
$payload=['path'=>'wp-content/fixture.txt','content'=>"line\nneedle\n",'offset'=>0,'complete'=>true,'consistent'=>true,'redacted'=>false,'encoding'=>'utf-8','size'=>12,'bytes'=>12];
$payload['size']=$payload['bytes']=strlen($payload['content']);
$payload['sha256']=$payload['page_sha256']=$payload['delivered_sha256']=hash('sha256',$payload['content']);
WPAIB_Files::$fixture=$payload;
$nativeValue=static function($route,$action,$data,$provider='wordpress_native'){
    return ['ok'=>true,'terminal'=>true,'status'=>'completed','fast_path'=>true,'verification'=>['ok'=>true],
        'result'=>['route'=>$route,'action'=>$action,'provider'=>$provider,'executed'=>true,'mutated'=>false,'verified'=>true,'verification_receipt'=>['ok'=>true],'result'=>$data]];
};
$nativeStep=['kind'=>'capability','write'=>false,'read_only'=>true,'name'=>'legacy.data-storage.files-manage.read','arguments'=>['path'=>$payload['path'],'length'=>12],'evidence_required'=>true];
$nativeRead=$nativeValue('/files-manage','read',$payload);
demand_flow($phase->invoke(null,$nativeStep,$nativeRead,0.1)['ok'],'typed native full read provides bound digest evidence');
$bad=$nativeRead;$bad['result']['result']['content']='different';
demand_flow(!$phase->invoke(null,$nativeStep,$bad,0.1)['ok'],'tampered native read bytes rejected');
$bad=$nativeRead;$bad['result']['mutated']=true;
demand_flow(!$phase->invoke(null,$nativeStep,$bad,0.1)['ok'],'mutation cannot claim native read evidence');
$bad=$nativeRead;$bad['result']['provider']='wordpress_extension_hook';
demand_flow(!$phase->invoke(null,$nativeStep,$bad,0.1)['ok'],'extension provider cannot claim native read evidence');
$bad=$nativeRead;$bad['simulation']=true;
demand_flow(!$phase->invoke(null,$nativeStep,$bad,0.1)['ok'],'simulated result cannot claim native read evidence');
$wrong=$nativeStep;$wrong['arguments']['path']='wp-content/other.txt';
demand_flow(!$phase->invoke(null,$wrong,$nativeRead,0.1)['ok'],'wrong read resource rejected');
$searchStep=array_replace($nativeStep,['name'=>'legacy.content-seo.global-search.search-files','arguments'=>['path'=>$payload['path'],'search'=>'needle','extensions'=>['txt'],'limit'=>5]]);
$search=$nativeValue('/global-search','search_files',['query'=>'needle','matches'=>[['path'=>$payload['path'],'line'=>2,'excerpt'=>'needle']],'next_cursor'=>null]);
demand_flow($phase->invoke(null,$searchStep,$search,0.1)['ok'],'complete search checked against actual file content');
$bad=$search;$bad['result']['result']['matches']=[];
demand_flow(!$phase->invoke(null,$searchStep,$bad,0.1)['ok'],'omitted search hit rejected');
$bad=$search;$bad['result']['result']['matches'][0]['line']=1;
demand_flow(!$phase->invoke(null,$searchStep,$bad,0.1)['ok'],'incorrect search hit rejected');
$auditStep=array_replace($nativeStep,['name'=>'legacy.data-storage.files-manage.audit-verify','arguments'=>['audit_id'=>'fs-fixture']]);
$audit=$nativeValue('/files-manage','audit_verify',['audit_id'=>'fs-fixture','verified'=>true,'added'=>[],'removed'=>[],'changed'=>[],'_control_outcome'=>['executed'=>true,'mutated'=>false,'verified'=>true,'reason'=>'file_audit_verify']],'prstudio_complete_native');
demand_flow($phase->invoke(null,$auditStep,$audit,0.1)['ok'],'typed audit comparison evidence');
$bad=$audit;$bad['result']['result']['changed']=['fixture'=>['before'=>'a','after'=>'b']];
demand_flow(!$phase->invoke(null,$auditStep,$bad,0.1)['ok'],'changed audit cannot claim unchanged verification');
$bad=$audit;$bad['result']['result']['audit_id']='fs-other';
demand_flow(!$phase->invoke(null,$auditStep,$bad,0.1)['ok'],'unrelated audit rejected');
