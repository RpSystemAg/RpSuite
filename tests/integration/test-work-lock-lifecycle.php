<?php
declare(strict_types=1);
// Isolated fixture: actual work-session and MCP checkpoint code, no WordPress
// production access, no provider calls, and no commercial mutations.
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);
final class WP_Error {
    public function __construct(private string $code, private string $message, private array $data = []) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
    public function add_data($data, $code = ''): void { $this->data = $data; }
}
function is_wp_error($v): bool { return $v instanceof WP_Error; }
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
function sanitize_key($v): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$v)); }
function sanitize_file_name($v): string { return preg_replace('/[^a-zA-Z0-9_.-]/', '', (string)$v); }
function sanitize_text_field($v): string { return trim((string)$v); }
function wp_generate_uuid4(): string { return bin2hex(random_bytes(16)); }
function get_option($k, $default = false) { return $GLOBALS['work_options'][$k] ?? $default; }
function update_option($k, $v, $autoload = null): bool { $GLOBALS['work_options'][$k] = $v; return true; }
function delete_option($k): bool { unset($GLOBALS['work_options'][$k]); return true; }
function wp_mkdir_p($p): bool { return is_dir($p) || mkdir($p, 0700, true); }
function wp_cache_delete(...$unused): bool { return true; }
final class PRSTUDIO_UC_Storage {
    public static string $fixture;
    public static bool $failReceipt = false;
    public static function root(): string { return self::$fixture; }
    public static function ephemeral_area(string $area): string {
        if (self::$failReceipt && $area === 'work-completion') throw new RuntimeException('fixture receipt storage unavailable');
        $p = self::$fixture . '/' . $area;
        wp_mkdir_p($p);
        return $p;
    }
}
PRSTUDIO_UC_Storage::$fixture = sys_get_temp_dir() . '/rpsuite-work-lifecycle-' . bin2hex(random_bytes(8));
wp_mkdir_p(PRSTUDIO_UC_Storage::$fixture);
register_shutdown_function(static function (): void {
    $root = PRSTUDIO_UC_Storage::$fixture;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
});
require $argv[1] . '/includes/class-prstudio-uc-work-session.php';
require $argv[1] . '/includes/class-prstudio-uc-mcp-v5.php';

$failures = 0;
function expect_lifecycle(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
    if (!$ok) $failures++;
}
$owner = str_repeat('a', 64);
$other = str_repeat('b', 64);
$checkpoint = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'checkpoint_command');
$read = ['kind'=>'capability','intent'=>'fixture.read','read_only'=>true];
$write = ['kind'=>'capability','intent'=>'fixture.write','read_only'=>false];
$verified = ['ok'=>true,'status'=>'completed','terminal'=>true,'verified'=>true];
$denied = ['ok'=>false,'status'=>'failed','terminal'=>true,'executed'=>false,'mutated'=>false];
$start = static function (array $plan = []) use ($owner): string {
    $GLOBALS['work_options'] = [];
    $w = PRSTUDIO_UC_Work_Session::begin(['objective'=>'fixture objective','scope'=>['wordpress'],'force'=>true,'_owner_hash'=>$owner]);
    if ($plan) PRSTUDIO_UC_Work_Session::set_plan($plan,'fixture objective',$w['work_id']);
    return $w['work_id'];
};
$step = static fn(string $id,string $effect): array => ['id'=>$id,'requested_effect'=>$effect,'query'=>'fixture operation'];
$send = static function(string $id,array $route,$result,string $facet='',string $key='') use ($checkpoint,$owner): void {
    $args = ['work_id'=>$id];
    if ($facet!=='') $args['facet']=$facet;
    if ($key!=='') $args['idempotency_key']=$key;
    $checkpoint->invoke(null,$route,$result,$args,$owner);
};
$foreign = static fn() => PRSTUDIO_UC_Work_Session::ensure_for_objective('independent next SEO update','',['wordpress'],$other);

$id=$start([$step('before','read'),$step('write','write'),$step('after','read')]);
$initial=PRSTUDIO_UC_Work_Session::get($id);
$checkpoint->invoke(null,$read,$verified,['work_id'=>$id],$owner);
$checkpoint->invoke(null,$read,$verified,['work_id'=>$id,'facet'=>'before'],$other);
expect_lifecycle(PRSTUDIO_UC_Work_Session::get($id)===$initial,'unbound or foreign read cannot alter work');
$send($id,$read,$verified,'write');
expect_lifecycle(PRSTUDIO_UC_Work_Session::get($id)===$initial,'read cannot satisfy a write phase');
$send($id,$read,$verified,'before','read-before');
expect_lifecycle((PRSTUDIO_UC_Work_Session::get($id)['plan'][0]['status']??'')==='verified','explicit verified planned read advances its phase');
$send($id,$write,$verified,'write','write');
expect_lifecycle((PRSTUDIO_UC_Work_Session::get($id)['plan'][1]['status']??'')==='verified','verified write retains remaining read phase');
$send($id,$read,$verified,'after','read-after');
expect_lifecycle(!PRSTUDIO_UC_Work_Session::get($id),'last verified planned read releases completed work');
expect_lifecycle(!is_wp_error($foreign()),'next foreign authorization is admitted after entire plan settles');
$receipt=PRSTUDIO_UC_Work_Session::completion_receipt($id,$owner);
expect_lifecycle(!empty($receipt['work_released']) && !empty($receipt['verified']) && !PRSTUDIO_UC_Work_Session::completion_receipt($id,$other),'completion receipt remains owner-bound');

$id=$start();
$send($id,$write,['ok'=>false,'executed'=>false,'mutated'=>false,'terminal'=>true]);
expect_lifecycle(!PRSTUDIO_UC_Work_Session::get($id),'terminal no-effect failure without status releases work');
expect_lifecycle(!is_wp_error($foreign()),'second authorization is admitted after no-effect failure');

$id=$start();
$send($id,$write,new WP_Error('fixture_unknown','Execution outcome unknown',['executed'=>null,'mutated'=>null]));
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id),'null execution flags remain unknown, not no-effect');
expect_lifecycle(is_wp_error($foreign()),'unknown outcome still excludes conflicting foreign write');

$id=$start();
$send($id,$write,['ok'=>false,'status'=>'failed','terminal'=>true,'executed'=>false,'result'=>['executed'=>true,'mutated'=>true]]);
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id),'nested positive effect prevents unsafe auto-release');
expect_lifecycle(is_wp_error($foreign()),'contradictory execution evidence still excludes foreign write');

$id=$start([$step('first','write'),$step('second','write')]);
$send($id,$write,['ok'=>true,'status'=>'completed','terminal'=>true,'executed'=>true,'mutated'=>true,'verified'=>true],'first','first');
$send($id,$write,$denied,'second','second');
$record=PRSTUDIO_UC_Work_Session::get($id);
$receipt=PRSTUDIO_UC_Work_Session::completion_receipt($id,$owner);
expect_lifecycle(!$record && !empty($receipt['work_released']) && empty($receipt['verified']) && !empty($receipt['prior_effects_verified']),'settled partial failure releases work with an honest receipt');
expect_lifecycle(!is_wp_error($foreign()),'next authorization admitted after settled partial failure');
expect_lifecycle(!PRSTUDIO_UC_Work_Session::completion_receipt($id,$other),'partial failure receipt remains owner-bound');

$id=$start();
$send($id,$write,$denied);
expect_lifecycle(!PRSTUDIO_UC_Work_Session::get($id),'explicit definitive pre-execution failure releases empty work');

$id=$start();
$send($id,$write,['ok'=>false,'status'=>'dead_letter','terminal'=>true,'executed'=>false,'mutated'=>false]);
expect_lifecycle(!PRSTUDIO_UC_Work_Session::get($id),'dead-letter before execution releases empty work');

$id=$start();
$send($id,$write,['ok'=>false,'status'=>'queued','terminal'=>false,'executed'=>false,'mutated'=>false,'job_id'=>'pending-fixture']);
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id),'queued work cannot be reaped merely because execution has not started');
expect_lifecycle(is_wp_error($foreign()),'queued work retains its conflict guard');

$id=$start();
$send($id,$write,['ok'=>true,'status'=>'execution_result_unverified','terminal'=>false,'executed'=>true,'readback_required_before_retry'=>true,'continuation_required'=>true]);
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id),'unverified mutation retains recovery state');
expect_lifecycle((PRSTUDIO_UC_Work_Session::get($id)['checkpoint']['last_state']??'')==='completed_unverified','unverified terminal executor effect is not mislabeled as pending dispatch');

$id=$start();
$send($id,$write,['ok'=>true,'status'=>'completed','terminal'=>true,'verified'=>true,'result'=>['verified'=>false]]);
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id),'nested negative verification prevents false finalization');

$id=$start();
$send($id,$write,$denied);
$receipt=PRSTUDIO_UC_Work_Session::completion_receipt($id,$owner);
expect_lifecycle(!empty($receipt['work_released']) && empty($receipt['verified']) && empty($receipt['prior_effects_verified']),'no-effect failure leaves an honest owner-bound terminal receipt');

$id=$start([$step('first','write'),$step('second','write')]);
$send($id,$write,['ok'=>true,'status'=>'queued','terminal'=>false,'executed'=>false,'mutated'=>false],'first','queued');
$send($id,$write,$denied,'second','denied');
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id) && is_wp_error($foreign()),'a queued earlier phase is not proof of no effect');

$id=$start([$step('first','write'),$step('after','read')]);
$send($id,$write,['ok'=>true,'status'=>'completed','terminal'=>true,'executed'=>true,'verified'=>true],'first','first');
$send($id,$write,['ok'=>true,'status'=>'execution_result_unverified','executed'=>true,'terminal'=>false],'','unplanned');
$send($id,$read,$verified,'after','after');
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id) && is_wp_error($foreign()),'a verified last read cannot erase an unplanned uncertain mutation');

$id=$start();
$send($id,$write,['ok'=>false,'status'=>'failed','terminal'=>true,'executed'=>false,'effect'=>['committed'=>true]]);
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id),'committed nested effect prevents auto release');

$id=$start();
$send($id,$write,['ok'=>false,'status'=>'failed','terminal'=>false,'executed'=>false,'mutated'=>false,'job_id'=>'pending-fixture']);
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id),'explicit nonterminal failure retains work');

$id=$start();
$prechange=PRSTUDIO_UC_Storage::$fixture.'/work/'.$id.'/prechange.json';
wp_mkdir_p(dirname($prechange));
file_put_contents($prechange,'fixture original bytes');
$send($id,$write,$denied);
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id) && file_get_contents($prechange)==='fixture original bytes','existing rollback material survives contradictory no-effect checkpoint');

$id=$start();
PRSTUDIO_UC_Storage::$failReceipt=true;
$send($id,$write,['ok'=>true,'status'=>'completed','terminal'=>true,'executed'=>true,'verified'=>true],'','verified-dispatch');
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id),'failed completion receipt write preserves verified recovery checkpoint');
expect_lifecycle(is_wp_error($foreign()),'foreign admission remains closed while durable receipt cannot be written');
PRSTUDIO_UC_Storage::$failReceipt=false;
expect_lifecycle(!is_wp_error($foreign()) && !PRSTUDIO_UC_Work_Session::get($id),'new authorization reconciles persisted verified checkpoint after storage recovery');
expect_lifecycle(!empty(PRSTUDIO_UC_Work_Session::completion_receipt($id,$owner)['verified']),'recovery returns original verified work receipt');

$id=$start();
PRSTUDIO_UC_Storage::$failReceipt=true;
$send($id,$write,$denied);
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id),'failed terminal failure receipt write retains recovery state');
PRSTUDIO_UC_Storage::$failReceipt=false;
expect_lifecycle(!is_wp_error($foreign()) && !PRSTUDIO_UC_Work_Session::get($id),'recovered failure receipt releases work without executing mutation');

$plan=[];
for($i=0;$i<40;$i++)$plan[]=$step('phase'.$i,'write');
$id=$start($plan);
for($i=0;$i<40;$i++)$send($id,$write,['ok'=>true,'status'=>'completed','terminal'=>true,'executed'=>true,'verified'=>true],'phase'.$i,'dispatch'.$i);
expect_lifecycle(!PRSTUDIO_UC_Work_Session::get($id) && !is_wp_error($foreign()),'bounded journal of forty settled phases does not cause a permanent lock');

$id=$start($plan);
$send($id,$write,['ok'=>true,'status'=>'execution_result_unverified','executed'=>true,'terminal'=>false],'phase0','uncertain');
for($i=1;$i<40;$i++)$send($id,$write,$verified,'phase'.$i,'dispatch'.$i);
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id)&&is_wp_error($foreign()),'eviction of uncertain earlier phase never authorizes release');

$GLOBALS['work_options']=[];
$legacy=PRSTUDIO_UC_Work_Session::begin(['objective'=>'legacy unowned fixture','force'=>true,'scope'=>['wordpress']]);
$id=$legacy['work_id'];
$send($id,$write,['ok'=>true,'status'=>'completed','terminal'=>true,'verified'=>true],'','legacy-verified-dispatch');
expect_lifecycle(!PRSTUDIO_UC_Work_Session::get($id) && !empty(PRSTUDIO_UC_Work_Session::completion_receipt($id,$owner)['work_released']),'legacy unowned work closes with receipt bound to original authenticated mutation');
expect_lifecycle(!PRSTUDIO_UC_Work_Session::completion_receipt($id,$other),'legacy closure receipt remains inaccessible to foreign authorization');

exit($failures ? 1 : 0);
