<?php
declare(strict_types=1);
// Isolated fixture: actual work-session and MCP checkpoint code, no WordPress
// production access, no provider calls, and no commercial mutations.
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', sys_get_temp_dir().'/rpsuite-work-lifecycle-'.bin2hex(random_bytes(8)));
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
function update_option($k, $v, $autoload = null): bool { if($k==='prstudio_uc_active_works'&&!empty($GLOBALS['fixture_storage_failure']))return false; $GLOBALS['work_options'][$k] = $v; return true; }
function delete_option($k): bool { unset($GLOBALS['work_options'][$k]); return true; }
function wp_mkdir_p($p): bool { return is_dir($p) || mkdir($p, 0700, true); }
function wp_cache_delete(...$unused): bool { return true; }
function wp_normalize_path($p): string { return str_replace(chr(92),'/',(string)$p); }
function trailingslashit($p): string { return rtrim(wp_normalize_path($p),'/').'/'; }
function current_user_can($cap): bool { return $cap==='manage_options' && !empty($GLOBALS['fixture_admin']); }
define('DB_NAME','work_lock_fixture');
final class FixtureWorkDb {
    public string $prefix='fixture_';
    public bool $busy=false;
    public int $acquired=0;
    public int $released=0;
    public function prepare($sql,...$args): string { return $sql; }
    public function get_var($sql): int {
        if(str_contains($sql,'GET_LOCK')){
            if($this->busy)return 0;
            $this->busy=true;$this->acquired++;return 1;
        }
        if(str_contains($sql,'RELEASE_LOCK')){$this->busy=false;$this->released++;return 1;}
        throw new RuntimeException('Unexpected fixture SQL');
    }
}
$GLOBALS['wpdb']=new FixtureWorkDb();

final class PRSTUDIO_UC_Storage {
    public static string $fixture;
    public static function root(): string { return self::$fixture; }
    public static function ephemeral_area(string $area): string {
        $p = self::$fixture . '/' . $area;
        wp_mkdir_p($p);
        return $p;
    }
}
PRSTUDIO_UC_Storage::$fixture = ABSPATH;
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


// Recreate a terminal record left by an interrupted old finalization.
$legacy = static function(string $state='verified')use($start):string{
    $id=$start();
    $w=$GLOBALS['work_options']['prstudio_uc_active_works'][$id];
    $details=['execution_observed'=>true,'mutated'=>true,'terminal'=>true,'read_only'=>false];
    $w['step_journal']=['fixture'=>['step_id'=>'legacy_write','state'=>$state,'details'=>$details]];
    $w['checkpoint']=['last_step'=>'legacy_write','last_state'=>$state,'last_details'=>$details];
    $GLOBALS['work_options']['prstudio_uc_active_works'][$id]=$w;
    return $id;
};
$id=$legacy();
$GLOBALS['fixture_admin']=false;
expect_lifecycle(PRSTUDIO_UC_Work_Session::admin_recovery_rows()===[],'non-administrator cannot list foreign work');
$err=PRSTUDIO_UC_Work_Session::admin_reconcile_work($id,'invalid');
expect_lifecycle(is_wp_error($err)&&$err->get_error_code()==='prstudio_work_admin_required','non-administrator cannot reconcile foreign work');
$GLOBALS['fixture_admin']=true;
$rows=PRSTUDIO_UC_Work_Session::admin_recovery_rows();
expect_lifecycle(count($rows)===1 && $rows[0]['can_reconcile'] && !array_key_exists('_owner_hash',$rows[0]),'administrator sees recoverability without owner identity disclosure');
$revision=$rows[0]['revision'];
$err=PRSTUDIO_UC_Work_Session::admin_reconcile_work($id,str_repeat('0',64));
expect_lifecycle(is_wp_error($err)&&$err->get_error_code()==='prstudio_work_revision_conflict'&&PRSTUDIO_UC_Work_Session::get($id),'stale admin review cannot release changed work');
$GLOBALS['wpdb']->busy=true;
$err=PRSTUDIO_UC_Work_Session::admin_reconcile_work($id,$revision);
expect_lifecycle(is_wp_error($err)&&$err->get_error_code()==='prstudio_work_lifecycle_busy'&&PRSTUDIO_UC_Work_Session::get($id),'in-flight work mutex prevents admin release');
$GLOBALS['wpdb']->busy=false;
$result=PRSTUDIO_UC_Work_Session::admin_reconcile_work($id,$revision);
expect_lifecycle(!is_wp_error($result)&&!empty($result['work_released'])&&!PRSTUDIO_UC_Work_Session::get($id),'administrator reconciles verified foreign terminal record');
expect_lifecycle(!empty(PRSTUDIO_UC_Work_Session::completion_receipt($id,$owner)['verified'])&&!PRSTUDIO_UC_Work_Session::completion_receipt($id,$other),'administrator preserves original receipt ownership');

$id=$legacy('completed_unverified');
$rows=PRSTUDIO_UC_Work_Session::admin_recovery_rows();
$err=PRSTUDIO_UC_Work_Session::admin_reconcile_work($id,$rows[0]['revision']);
expect_lifecycle(!$rows[0]['can_reconcile']&&is_wp_error($err)&&$err->get_error_code()==='prstudio_work_evidence_required'&&PRSTUDIO_UC_Work_Session::get($id),'administrator cannot release uncertain persistent effect');

$id=$legacy();
$admitted=PRSTUDIO_UC_Work_Session::with_lifecycle_mutex($foreign);
expect_lifecycle(!is_wp_error($admitted)&&!PRSTUDIO_UC_Work_Session::get($id),'next authorization automatically reconciles earlier verified terminal record');
expect_lifecycle(!$GLOBALS['wpdb']->busy&&$GLOBALS['wpdb']->acquired===$GLOBALS['wpdb']->released,'lifecycle mutex released on every successful or rejected review');
try{
    PRSTUDIO_UC_Work_Session::with_lifecycle_mutex(static function(){throw new RuntimeException('fixture exception');});
}catch(RuntimeException $e){}
expect_lifecycle(!$GLOBALS['wpdb']->busy&&$GLOBALS['wpdb']->acquired===$GLOBALS['wpdb']->released,'lifecycle mutex released on exception');

$id=$legacy();
$err=PRSTUDIO_UC_Work_Session::finalize(['work_id'=>$id,'verified'=>true,'connectivity_verified'=>true,'_owner_hash'=>$other]);
expect_lifecycle(is_wp_error($err)&&$err->get_error_code()==='prstudio_work_missing'&&PRSTUDIO_UC_Work_Session::get($id),'foreign OAuth client cannot finalize through lower-level helper');

$id=$legacy();
$receipt_path=PRSTUDIO_UC_Storage::ephemeral_area('work-completion').'/'.hash('sha256',$id).'.json';
mkdir($receipt_path);
$err=PRSTUDIO_UC_Work_Session::finalize(['work_id'=>$id,'verified'=>true,'connectivity_verified'=>true,'_owner_hash'=>$owner]);
expect_lifecycle(is_wp_error($err)&&$err->get_error_code()==='prstudio_work_receipt_write_failed'&&PRSTUDIO_UC_Work_Session::get($id),'failed receipt persistence does not discard original work');
rmdir($receipt_path);

$GLOBALS['work_options']=[];
$ids=[];
for($i=0;$i<16;$i++){
    $w=PRSTUDIO_UC_Work_Session::ensure_for_objective('capacity '.$i,'',['scope_'.$i],$owner);
    if(is_wp_error($w))throw new RuntimeException('Unexpected capacity fixture rejection');
    $ids[]=$w['work_id'];
}
$err=PRSTUDIO_UC_Work_Session::ensure_for_objective('capacity overflow','',['scope_overflow'],$other);
expect_lifecycle(is_wp_error($err)&&$err->get_error_code()==='prstudio_active_work_capacity'&&count(array_filter($ids,static fn($id)=>!empty(PRSTUDIO_UC_Work_Session::get($id))))===16,'capacity rejects new work without losing any existing handle');


// The actual newsletter-style file and rendered-verification lifecycle.
$visual_gate=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'apply_visual_completion_gate');
$visual_fixture=static function()use($start,$send,$write,$owner):array{
    $id=$start();$relative='newsletter-'.$id.'.php';$file=ABSPATH.'/'.$relative;
    file_put_contents($file,'old fixture');
    PRSTUDIO_UC_Work_Session::capture_original($relative,$file);
    file_put_contents($file,'new newsletter fixture');
    $hash=hash_file('sha256',$file);
    PRSTUDIO_UC_Work_Session::record_change('file_write',$relative,['after_sha256'=>$hash]);
    PRSTUDIO_UC_Work_Session::set_completion_contract($id,['type'=>'visual_change','visual_evidence_required'=>true,'baseline_target_text'=>'old fixture']);
    $send($id,$write,['ok'=>true,'status'=>'awaiting_visual_verification','terminal'=>false,'result'=>['path'=>$relative,'after_sha256'=>$hash,'bytes'=>strlen('new newsletter fixture')],'do_not_report_complete'=>true],'','file-write');
    return [$id,$relative,$file,$hash];
};
$visual_result=['ok'=>true,'status'=>'completed','terminal'=>true,'visualComparison'=>['postconditionPassed'=>true],'screenshot'=>['artifact_id'=>'fixture-artifact']];
$visual_read=['kind'=>'tool','read_only'=>true,'arguments'=>['visual_evidence_phase'=>'after']];
[$id,$relative,$file,$hash]=$visual_fixture();
$observed=$visual_gate->invoke(null,$visual_read,$visual_result,['work_id'=>$id],$owner);
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id),'rendered proof alone cannot discard pending file readback');
expect_lifecycle(!empty(PRSTUDIO_UC_Work_Session::get($id)['visual_completion_proof']),'successful rendered proof is persisted before file finalization');
$readback=PRSTUDIO_UC_Work_Session::register_file_readback($id,$relative,$hash,true,true,$owner);
expect_lifecycle(!empty($readback['auto_finalized'])&&!PRSTUDIO_UC_Work_Session::get($id),'later exact file readback reconciles previously verified rendered effect');
expect_lifecycle(file_get_contents($file)==='new newsletter fixture','reconciliation preserves applied newsletter bytes');

[$id,$relative,$file,$hash]=$visual_fixture();
$visual_gate->invoke(null,$visual_read,$visual_result,['work_id'=>$id],$owner);
file_put_contents($file,'different fixture after visual proof');
$changed_hash=hash_file('sha256',$file);
PRSTUDIO_UC_Work_Session::record_change('file_write',$relative,['after_sha256'=>$changed_hash]);
$readback=PRSTUDIO_UC_Work_Session::register_file_readback($id,$relative,$changed_hash,true,true,$owner);
expect_lifecycle(empty($readback['auto_finalized'])&&PRSTUDIO_UC_Work_Session::get($id),'later file mutation invalidates prior rendered proof');

[$id,$relative,$file,$hash]=$visual_fixture();
$denied_visual=$visual_gate->invoke(null,$visual_read,$visual_result,['work_id'=>$id],$other);
expect_lifecycle(is_wp_error($denied_visual)&&empty(PRSTUDIO_UC_Work_Session::get($id)['visual_completion_proof']),'foreign visual observation cannot bind completion proof');


$id=$start();
$GLOBALS['fixture_storage_failure']=true;
$metadata=$checkpoint->invoke(null,$write,$verified,['work_id'=>$id],$owner);
$attach=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'attach_checkpoint_outcome');
$reported=$attach->invoke(null,$verified,$metadata);
expect_lifecycle(empty($metadata['checkpoint_saved'])&&$metadata['work_id']===$id,'checkpoint storage failure is exposed');
expect_lifecycle($reported['status']==='work_checkpoint_failed'&&!$reported['terminal']&&!empty($reported['do_not_repeat_mutation'])&&$reported['next_action']['arguments']['work_id']===$id,'failed checkpoint returns exact recovery handle without mutation replay');
$GLOBALS['fixture_storage_failure']=false;


// Cross-candidate review: storage recovers after a verified or rejected
// dispatch. Admission must run through the same lifecycle mutex as MCP.
$admit_next=static fn()=>PRSTUDIO_UC_Work_Session::with_lifecycle_mutex($foreign);
$block_receipt=static function(string $id):string{
    $p=PRSTUDIO_UC_Storage::ephemeral_area('work-completion').'/'.hash('sha256',$id).'.json';
    if(!mkdir($p))throw new RuntimeException('fixture receipt fault setup failed');
    return $p;
};

$id=$start();
$p=$block_receipt($id);
$send($id,$write,['ok'=>true,'status'=>'completed','terminal'=>true,'executed'=>true,'verified'=>true],'','verified-dispatch');
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id),'failed completion receipt write preserves verified recovery checkpoint');
expect_lifecycle(is_wp_error($admit_next()),'protected foreign admission remains closed while receipt persistence fails');
rmdir($p);
expect_lifecycle(!is_wp_error($admit_next())&&!PRSTUDIO_UC_Work_Session::get($id),'protected foreign admission reconciles checkpoint after storage recovers');
expect_lifecycle(!empty(PRSTUDIO_UC_Work_Session::completion_receipt($id,$owner)['verified']),'storage recovery returns original verified work receipt');

$id=$start();
$p=$block_receipt($id);
$send($id,$write,$denied);
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id)&&is_wp_error($admit_next()),'failed terminal failure receipt retains work under protected admission');
rmdir($p);
expect_lifecycle(!is_wp_error($admit_next())&&!PRSTUDIO_UC_Work_Session::get($id),'recovered failure receipt releases work without executing mutation');
$receipt=PRSTUDIO_UC_Work_Session::completion_receipt($id,$owner);
expect_lifecycle(!empty($receipt['work_released'])&&empty($receipt['verified']),'recovered failure receipt does not report success');

$plan=[];
for($i=0;$i<40;$i++)$plan[]=$step('phase'.$i,'write');
$id=$start($plan);
for($i=0;$i<40;$i++)$send($id,$write,['ok'=>true,'status'=>'completed','terminal'=>true,'executed'=>true,'verified'=>true],'phase'.$i,'dispatch'.$i);
expect_lifecycle(!PRSTUDIO_UC_Work_Session::get($id)&&!is_wp_error($admit_next()),'forty settled phases survive bounded journal without permanent lock');

$id=$start($plan);
$send($id,$write,['ok'=>true,'status'=>'execution_result_unverified','executed'=>true,'terminal'=>false],'phase0','uncertain');
for($i=1;$i<40;$i++)$send($id,$write,$verified,'phase'.$i,'dispatch'.$i);
expect_lifecycle((bool)PRSTUDIO_UC_Work_Session::get($id)&&is_wp_error($admit_next()),'eviction of uncertain earlier phase never authorizes release');

$GLOBALS['work_options']=[];
$legacy=PRSTUDIO_UC_Work_Session::begin(['objective'=>'legacy unowned fixture','force'=>true,'scope'=>['wordpress']]);
$id=$legacy['work_id'];
$send($id,$write,['ok'=>true,'status'=>'completed','terminal'=>true,'verified'=>true],'','legacy-verified-dispatch');
expect_lifecycle(!PRSTUDIO_UC_Work_Session::get($id)&&!empty(PRSTUDIO_UC_Work_Session::completion_receipt($id,$owner)['work_released']),'legacy verified mutation receipt stays bound to authenticated owner');
expect_lifecycle(!PRSTUDIO_UC_Work_Session::completion_receipt($id,$other),'legacy closure receipt remains unavailable to foreign authorization');

exit($failures ? 1 : 0);
