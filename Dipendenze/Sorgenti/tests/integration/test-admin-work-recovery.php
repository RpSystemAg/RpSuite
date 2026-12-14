<?php
// Isolated fixture: no WordPress server, database, network or production data.
if (PHP_SAPI !== 'cli') exit(2);
$base=sys_get_temp_dir().DIRECTORY_SEPARATOR.'rp-recovery-test-'.bin2hex(random_bytes(6));
mkdir($base,0700,true);
define('ABSPATH',$base.DIRECTORY_SEPARATOR);
define('PRSTUDIO_UC_TESTING',true);
$GLOBALS['opts']=array();
$GLOBALS['admin']=true;
$GLOBALS['tests']=0;
class WP_Error {
    public function __construct(private string $code,private string $message='',private array $data=array()) {}
    public function get_error_code(){return $this->code;}
    public function get_error_message(){return $this->message;}
}
function is_wp_error($v){return $v instanceof WP_Error;}
function is_admin(){return $GLOBALS['admin'];}
function is_user_logged_in(){return $GLOBALS['admin'];}
function current_user_can($cap){return $GLOBALS['admin'];}
function is_multisite(){return false;}
function is_super_admin(){return $GLOBALS['admin'];}
function wp_verify_nonce($nonce,$action){return hash_equals(hash('sha256','fixture-only-'.$action),$nonce);}
function nonce($id,$fp){return hash('sha256','fixture-only-prstudio_admin_recover:'.$id.':'.$fp);}
function get_option($k,$default=false){return $GLOBALS['opts'][$k]??$default;}
function update_option($k,$v,$autoload=null){$GLOBALS['opts'][$k]=$v;return true;}
function delete_option($k){unset($GLOBALS['opts'][$k]);return true;}
function sanitize_key($v){return preg_replace('/[^a-z0-9_\-]/','',strtolower($v));}
function sanitize_text_field($v){return trim(strip_tags((string)$v));}
function sanitize_file_name($v){return preg_replace('/[^a-zA-Z0-9_.-]/','',$v);}
function wp_generate_uuid4(){return bin2hex(random_bytes(16));}
function wp_json_encode($v,$flags=0){return json_encode($v,$flags);}
function wp_mkdir_p($p){return is_dir($p)||(!is_file($p)&&mkdir($p,0700,true));}
function wp_normalize_path($p){return str_replace('\\','/',$p);}
function trailingslashit($p){return rtrim($p,'/\\').'/';}
function home_url($path='/'){return 'http://127.0.0.1'.$path;}
class PRSTUDIO_UC_Storage {
    public static function root(){return ABSPATH.'private-fixture';}
    public static function ephemeral_area($area){return self::root().'/'.$area;}
}
class PRSTUDIO_UC_Standalone_Gateway {
    public static array $state=['jobs'=>[],'leases'=>[]];
    public static function state(){return self::$state;}
}
class PRSTUDIO_UC_Store {
    public static function jobs_table(){return 'fixture_jobs';}
    public static function tasks_table(){return 'fixture_tasks';}
    public static function terminal_job_state($v){return in_array($v,['COMPLETED','TECHNICAL_ERROR','CANCELLED','DEAD_LETTER'],true);}
}
class FixtureDB {
    public string $last_error='';
    public bool $lock=true;
    public array $jobs=['COMPLETED'];
    public array $tasks=['completed'];
    public function get_col($sql){return str_contains($sql,'fixture_jobs')?$this->jobs:$this->tasks;}
    public function prepare($sql,...$args){return $sql;}
    public function get_var($sql){return $this->lock?'1':'0';}
}
$wpdb=new FixtureDB;
require ($argv[1]??dirname(__DIR__,2).'/apps/wordpress/rpsuite-unified-control').'/includes/class-prstudio-uc-work-session.php';
function check($v,$label){if(!$v) throw new RuntimeException('FAIL '.$label); ++$GLOBALS['tests']; echo 'PASS '.$label.PHP_EOL;}
function err($v,$code){return is_wp_error($v)&&$v->get_error_code()===$code;}
function fixture(){
    $owner=str_repeat('a',64);
    $w=PRSTUDIO_UC_Work_Session::begin(['force'=>true,'objective'=>'Fixture file update','scope'=>['wordpress'],'_owner_hash'=>$owner]);
    $id=$w['work_id'];$resource='fixture-'.$id.'.txt';$path=ABSPATH.$resource;
    file_put_contents($path,'old');$before=hash_file('sha256',$path);
    check(PRSTUDIO_UC_Work_Session::capture_original($resource,$path)['ok'],'capture original');
    file_put_contents($path,'new');$after=hash_file('sha256',$path);
    PRSTUDIO_UC_Work_Session::record_change('file_write',$resource,['before_sha256'=>$before,'after_sha256'=>$after]);
    PRSTUDIO_UC_Work_Session::checkpoint_for($id,'file-patch','pending',['execution_observed'=>true,'mutated'=>true,'write_outcome'=>'executed_unverified'],'',$owner);
    $all=$GLOBALS['opts']['prstudio_uc_active_works'];$w=$all[$id];
    $old=gmdate('c',time()-10800);
    $w['recovery_required']=true;$w['checkpoint']['updated_gmt']=$old;
    foreach($w['changes'] as &$row)$row['gmt']=$old;unset($row);
    $all[$id]=$w;$GLOBALS['opts']['prstudio_uc_active_works']=$all;
    return [$id,$path,$owner,$w];
}
function setwork($id,$w){$GLOBALS['opts']['prstudio_uc_active_works'][$id]=$w;}
function clean_tree($p){if(!is_dir($p))return;foreach(scandir($p) as $n){if($n==='.'||$n==='..')continue;$f=$p.DIRECTORY_SEPARATOR.$n;if(is_dir($f))clean_tree($f);else unlink($f);}rmdir($p);}
try {
    [$id,$path,$owner,$w]=fixture();
    $GLOBALS['admin']=false;
    check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_admin_recovery_forbidden'),'non-admin preview rejected');
    check(err(PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,'x','x',true),'prstudio_admin_recovery_forbidden'),'non-admin finalize rejected');
    check(PRSTUDIO_UC_Work_Session::administrator_recovery_candidates()===[],'non-admin cannot enumerate recovery work');
    $GLOBALS['admin']=true;
    $foreground=PRSTUDIO_UC_Work_Session::begin(['force'=>true,'objective'=>'Foreground browser task','scope'=>['browser'],'_owner_hash'=>str_repeat('c',64)]);
    check(PRSTUDIO_UC_Work_Session::active()['work_id']===$foreground['work_id'],'unrelated browser session owns foreground pointer');
    $candidates=PRSTUDIO_UC_Work_Session::administrator_recovery_candidates();
    check(count($candidates)===1&&$candidates[0]['work_id']===$id&&!isset($candidates[0]['_owner_hash']),'admin discovers suspended work regardless of foreground and without owner details');
    PRSTUDIO_UC_Work_Session::abort(['work_id'=>$foreground['work_id']]);
    check(err(PRSTUDIO_UC_Work_Session::ensure_for_objective('Fixture file update',$id,['wordpress'],$owner),'prstudio_active_work_requires_verification'),'recovery-required original owner cannot issue a new write');
    check(err(PRSTUDIO_UC_Work_Session::ensure_for_objective('Other SEO','',['wordpress'],str_repeat('b',64)),'prstudio_foreign_work_conflict'),'foreign owner remains isolated');
    check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview('../'.$id),'prstudio_admin_recovery_id_invalid'),'invalid work identifier');
    $recent=$w;$recent['checkpoint']['updated_gmt']=gmdate('c');setwork($id,$recent);
    check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_admin_recovery_recent'),'recent work cannot be recovered');
    setwork($id,$w);
    $mixed=$w;$mixed['changes'][]=['type'=>'database_write','resource'=>'x','details'=>[]];setwork($id,$mixed);
    check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_admin_recovery_mixed'),'mixed effects are rejected');
    setwork($id,$w);
    $visual=$w;$visual['completion_contract']=['visual_evidence_required'=>true];setwork($id,$visual);
    check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_admin_recovery_visual'),'visual contract preserved');
    setwork($id,$w);
    file_put_contents($path,'unexpected');
    check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_admin_recovery_hash'),'hash mismatch preserves pending work');
    file_put_contents($path,'new');
    PRSTUDIO_UC_Standalone_Gateway::$state['jobs']=[['status'=>'running']];
    check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_admin_recovery_busy'),'running gateway job blocks recovery');
    PRSTUDIO_UC_Standalone_Gateway::$state['jobs']=[];
    $wpdb->jobs=['RUNNING'];
    check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_admin_recovery_busy'),'running WP job blocks recovery');
    $wpdb->jobs=['COMPLETED'];
    $p=PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id);
    check(is_array($p)&&isset($p['fingerprint'])&&count($p['files'])===1,'complete file preview');
    $fp=$p['fingerprint'];$nonce=nonce($id,$fp);
    check(err(PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,$fp,'forged',true),'prstudio_admin_recovery_forbidden'),'invalid nonce rejected');
    check(err(PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,$fp,$nonce,false),'prstudio_admin_recovery_forbidden'),'explicit review required');
    $changed=$w;$changed['objective_fingerprint']=str_repeat('e',64);setwork($id,$changed);
    check(err(PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,$fp,$nonce,true),'prstudio_admin_recovery_changed'),'stale preview rejected');
    setwork($id,$w);
    $wpdb->lock=false;
    check(err(PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,$fp,$nonce,true),'prstudio_admin_recovery_busy'),'recovery lock contention rejected');
    $wpdb->lock=true;
    check(is_file(PRSTUDIO_UC_Work_Session::work_dir($id).'/prechange.json'),'backup retained before finalization');
    $area=PRSTUDIO_UC_Storage::ephemeral_area('work-completion');
    file_put_contents($area,'synthetic storage failure');
    $unwritten=PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,$fp,$nonce,true);
    check(err($unwritten,'prstudio_receipt_write_failed')&&PRSTUDIO_UC_Work_Session::get($id)&&is_file(PRSTUDIO_UC_Work_Session::work_dir($id).'/prechange.json'),'unwritable receipt retains active row and backup');
    unlink($area);
    $done=PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,$fp,$nonce,true);
    check(is_array($done)&&$done['status']==='completed','administrator finalizes verified stale file work');
    check(!PRSTUDIO_UC_Work_Session::get($id)&&file_get_contents($path)==='new','work released and applied file preserved');
    check(!is_file(PRSTUDIO_UC_Work_Session::work_dir($id).'/prechange.json'),'temporary rollback cleaned after verified closure');
    check(PRSTUDIO_UC_Work_Session::completion_receipt($id,$owner)['work_released']===true,'original owner can retrieve terminal receipt');
    check(!PRSTUDIO_UC_Work_Session::completion_receipt($id,str_repeat('b',64)),'foreign owner cannot retrieve terminal receipt');
    $new=PRSTUDIO_UC_Work_Session::ensure_for_objective('Other SEO','',['wordpress'],str_repeat('b',64));
    check(is_array($new)&&$new['status']==='active','new authorized work admitted after closure');
    PRSTUDIO_UC_Work_Session::abort(['work_id'=>$new['work_id']]);
    // Regression: normal readback recovery must still close the original
    // owner's work and must not grant an unrelated client recovery rights.
    [$id2,$path2,$owner2,$w2]=fixture();
    $resource=basename($path2);
    $sha=hash_file('sha256',$path2);
    $foreign=PRSTUDIO_UC_Work_Session::register_file_readback($id2,$resource,$sha,true,true,str_repeat('b',64));
    check(empty($foreign['recognized'])&&PRSTUDIO_UC_Work_Session::get($id2)!==[],'foreign readback cannot close original owner work');
    $incomplete=PRSTUDIO_UC_Work_Session::register_file_readback($id2,$resource,$sha,false,true,$owner2);
    check(empty($incomplete['verified'])&&is_file(PRSTUDIO_UC_Work_Session::work_dir($id2).'/prechange.json'),'incomplete readback retains rollback');
    $verified=PRSTUDIO_UC_Work_Session::register_file_readback($id2,$resource,$sha,true,true,$owner2);
    check(!empty($verified['auto_finalized'])&&!PRSTUDIO_UC_Work_Session::get($id2),'original owner readback automatically finalizes');
    check(file_get_contents($path2)==='new','automatic finalization preserves applied file');
    // Regression: queued browser-only legacy work may be explicitly parked,
    // but no external effect is certified and the original journal survives.
    $owner=str_repeat('a',64);
    $browser=PRSTUDIO_UC_Work_Session::begin(['force'=>true,'objective'=>'Old browser audit','scope'=>['browser'],'_owner_hash'=>$owner]);
    $bid=$browser['work_id'];
    PRSTUDIO_UC_Work_Session::checkpoint_for($bid,'browser_batch','pending',
        ['status'=>'queued','execution_observed'=>false,'mutated'=>false],'queued-1',$owner);
    $original=PRSTUDIO_UC_Work_Session::get($bid);
    check(err(PRSTUDIO_UC_Work_Session::park_browser_work($bid,str_repeat('b',64),true),'job_not_found'),'foreign owner cannot park browser work');
    check(err(PRSTUDIO_UC_Work_Session::park_browser_work($bid,$owner,false),'prstudio_browser_park_ack_required'),'parking requires acknowledgement of unknown effects');
    $wpdb->tasks=['running'];
    check(err(PRSTUDIO_UC_Work_Session::park_browser_work($bid,$owner,true),'prstudio_browser_park_busy'),'live task prevents parking');
    $wpdb->tasks=['completed'];
    check(PRSTUDIO_UC_Work_Session::get($bid)===$original,'rejected parking preserves original record');
    $parked=PRSTUDIO_UC_Work_Session::park_browser_work($bid,$owner,true);
    $saved=PRSTUDIO_UC_Work_Session::get($bid);
    check(!empty($parked['reservation_released'])&&$parked['verified']===false&&!empty($saved['recovery_required'])&&$saved['step_journal']===$original['step_journal'],'parking preserves journal and never certifies effect');
    check(!empty(PRSTUDIO_UC_Work_Session::park_browser_work($bid,$owner,true)['idempotent_replay']),'parking replay is idempotent');
    check(err(PRSTUDIO_UC_Work_Session::ensure_for_objective('Old browser audit',$bid,['browser'],$owner),'prstudio_active_work_requires_verification'),'original handle cannot silently replay');
    check(err(PRSTUDIO_UC_Work_Session::ensure_for_objective('Old browser audit','',['browser'],$owner),'prstudio_active_work_requires_verification'),'same objective cannot silently replay');
    $fresh=PRSTUDIO_UC_Work_Session::ensure_for_objective('Distinct browser audit','',['browser'],$owner);
    check(is_array($fresh)&&$fresh['work_id']!==$bid&&PRSTUDIO_UC_Work_Session::get($bid)===$saved,'distinct browser work admitted without deleting parked work');
    check(in_array($bid,PRSTUDIO_UC_Work_Session::owned_active_work_ids($owner),true)&&!in_array($bid,PRSTUDIO_UC_Work_Session::owned_active_work_ids(str_repeat('b',64)),true),'owner-only discovery');
    PRSTUDIO_UC_Work_Session::abort(['work_id'=>$fresh['work_id']]);
    PRSTUDIO_UC_Work_Session::abort(['work_id'=>$bid]);
    // Admission must never evict a previously unresolved work record.
    $all=[];
    for($i=0;$i<40;$i++)$all[]=PRSTUDIO_UC_Work_Session::begin(['force'=>true,'objective'=>'Capacity fixture '.$i,'scope'=>['browser'],'_owner_hash'=>str_repeat('c',64)])['work_id'];
    $retained=$GLOBALS['opts']['prstudio_uc_active_works'];
    $extra=PRSTUDIO_UC_Work_Session::ensure_for_objective('Fresh independent work','',['wordpress'],str_repeat('d',64));
    check(is_array($extra)&&isset($extra['work_id']),'admit independent work after forty open sessions');
    check(count($GLOBALS['opts']['prstudio_uc_active_works'])===41,'direct and ordinary admission preserve every session');
    check(array_intersect_key($GLOBALS['opts']['prstudio_uc_active_works'],$retained)===$retained,'no changes to unresolved evidence during admission');
    PRSTUDIO_UC_Work_Session::abort(['work_id'=>$extra['work_id']]);
    $rows=[];
    for($i=1;$i<=151;$i++)$rows[]=['id'=>'phase-'.$i,'command'=>['ordinal'=>$i]];
    PRSTUDIO_UC_Work_Session::set_plan($rows,'Long plan',$all[0]);
    check((PRSTUDIO_UC_Work_Session::get($all[0])['plan'][150]['command']['ordinal']??0)===151,'plan retains commands beyond previous slice and nested count caps');
    foreach($all as $id)PRSTUDIO_UC_Work_Session::abort(['work_id'=>$id]);
    echo 'TOTAL '.$GLOBALS['tests'].' PASS'.PHP_EOL;
} finally { clean_tree($base); }
