<?php
declare(strict_types=1);
// Unit contract test only: WordPress and database APIs are doubles, guard is actual source.
define('PRSTUDIO_UC_TESTING', true);
define('DB_NAME','qa_fixture_only');
class WP_Error { public function __construct(public string $code, public string $message, public array $data) {} }
function is_wp_error($v){return $v instanceof WP_Error;}
$GLOBALS['transient']=false; $GLOBALS['expires']=0; $GLOBALS['user']=1;
function wp_json_encode($v){return json_encode($v);}
function get_transient($k){return $GLOBALS['expires']>time()?$GLOBALS['transient']:false;}
function set_transient($k,$v,$t){$GLOBALS['transient']=$v;$GLOBALS['expires']=time()+$t;return true;}
function get_current_user_id(){return $GLOBALS['user'];}
function get_current_blog_id(){return 1;}
function wp_salt($x){return 'synthetic-only-salt';}
function is_ssl(){return false;}
function wp_get_environment_type(){return 'local';}
class WPAIB_Auth {
 static function can_administer(){return get_current_user_id()>0;}
 static function api_key_from_request(){return '';}
 static function pairing_key_info(){return [];}
 static function current_token_id(){return '';}
 static function verify_pairing_key($key){return false;}
}
$include=dirname(__DIR__,2).'/apps/wordpress/rpsuite-unified-control/includes/';
require $include.'class-prstudio-uc-execution-guard.php';
class DB {
 public $prefix='qa_'; public $busy=false; public $held=false;
 function prepare($sql,...$args){return $sql;}
 function get_var($sql){if(str_contains($sql,'GET_LOCK')){if($this->busy)return 0;$this->held=true;return 1;}if(str_contains($sql,'IS_USED_LOCK'))return (int)$this->held;if(str_contains($sql,'RELEASE_LOCK')){$this->held=false;return 1;}throw new Exception('unexpected SQL');}
}
$GLOBALS['wpdb']=new DB();
require $include.'class-prstudio-uc-file-audit-state.php';
function need($v,$msg){if(!$v)throw new RuntimeException($msg);echo "PASS $msg\n";}
function code($v){return is_wp_error($v)?$v->code:null;}
function auth($id,$scope='prstudio.read prstudio.write'){if(PRSTUDIO_UC_Execution_Guard::has_authorization())PRSTUDIO_UC_Execution_Guard::leave_authorization();PRSTUDIO_UC_Execution_Guard::enter_authorization(['client_id'=>$id,'scope'=>$scope]);}
$old=['fixture/a.txt'=>['bytes'=>1,'sha256'=>hash('sha256','a')]];$new=['fixture/a.txt'=>['bytes'=>1,'sha256'=>hash('sha256','b')]];
auth('owner-a');$s=PRSTUDIO_UC_File_Audit_State::start('fixture',$old);$id=$s['audit_id']??'';need(is_string($id)&&preg_match('/^fs-[a-f0-9]{12}$/D',$id)===1,'start receipt');
$r=PRSTUDIO_UC_File_Audit_State::get($id);need($r['baseline']===$old&&$r['last']===$old,'initial baseline');$snapshot=$GLOBALS['transient'];
$status=['audit_id'=>$id,'root'=>$r['root'],'created_at'=>$r['created_at'],'files'=>1,'_control_outcome'=>['executed'=>true,'mutated'=>false,'verified'=>true,'reason'=>'file_audit_status']];
need(PRSTUDIO_UC_File_Audit_State::verify_status_receipt($id,$status),'status exact read-back');
foreach(['audit_id'=>'fs-000000000000','root'=>'other','created_at'=>'invalid','files'=>2] as $k=>$v){need(!PRSTUDIO_UC_File_Audit_State::verify_status_receipt($id,array_replace($status,[$k=>$v])),'status rejects changed '.$k);}
$bad=$status;$bad['_control_outcome']['mutated']=true;need(!PRSTUDIO_UC_File_Audit_State::verify_status_receipt($id,$bad),'status rejects mutation flag');
need($GLOBALS['transient']===$snapshot,'status read-back is non-mutating');
auth('owner-b');need(!PRSTUDIO_UC_File_Audit_State::verify_status_receipt($id,$status),'status foreign owner denied');need(code(PRSTUDIO_UC_File_Audit_State::get($id))==='prstudio_file_audit_not_found','foreign owner denied');need($GLOBALS['transient']===$snapshot,'foreign read non-mutating');
auth('owner-a','prstudio.read');need(code(PRSTUDIO_UC_File_Audit_State::start('fixture',$old))==='prstudio_file_audit_owner_required','read scope cannot start despite WP admin');need(PRSTUDIO_UC_File_Audit_State::get($id)===$r,'same owner read scope');
auth('owner-a','prstudio.write');need(code(PRSTUDIO_UC_File_Audit_State::get($id))==='prstudio_file_audit_owner_required','write-only scope cannot read');
auth('owner-a');PRSTUDIO_UC_Execution_Guard::enter(['read_only'=>true]);need(code(PRSTUDIO_UC_File_Audit_State::update_last($id,$r,$new))==='prstudio_executor_write_forbidden','read-only guard');PRSTUDIO_UC_Execution_Guard::leave();
need(PRSTUDIO_UC_File_Audit_State::update_last($id,$r,$new)===true,'last state update');$updated=PRSTUDIO_UC_File_Audit_State::get($id);need($updated['baseline']===$old&&$updated['last']===$new&&$updated['expires']===$r['expires'],'baseline and fixed expiry unchanged');
need(code(PRSTUDIO_UC_File_Audit_State::update_last($id,$r,$old))==='prstudio_file_audit_state_conflict','stale write CAS denied');need(PRSTUDIO_UC_File_Audit_State::get($id)===$updated,'state unchanged after conflict');
$GLOBALS['wpdb']->busy=true;need(code(PRSTUDIO_UC_File_Audit_State::start('fixture',$old))==='prstudio_file_audit_state_busy','lock busy fails closed');$GLOBALS['wpdb']->busy=false;
$GLOBALS['transient'][$id]['expires']=time()-1;need(!PRSTUDIO_UC_File_Audit_State::verify_status_receipt($id,$status),'status expired receipt denied');need(code(PRSTUDIO_UC_File_Audit_State::get($id))==='prstudio_file_audit_not_found','expired entry not disclosed');
$GLOBALS['transient']=[];for($i=0;$i<128;$i++){ $x=PRSTUDIO_UC_File_Audit_State::start('fixture',$old);if(is_wp_error($x))throw new RuntimeException('unexpected quota'); }need(code(PRSTUDIO_UC_File_Audit_State::start('fixture',$old))==='prstudio_file_audit_state_limit','global active limit');
$GLOBALS['transient']=[];need(code(PRSTUDIO_UC_File_Audit_State::start('fixture',['large'=>str_repeat('x',4194305)]))==='prstudio_file_audit_state_write_failed','oversized state rejected');
$GLOBALS['transient']=['bad'=>'entry'];try{PRSTUDIO_UC_File_Audit_State::get($id);throw new LogicException('corruption accepted');}catch(RuntimeException $e){need($e->getMessage()==='Invalid active audit entry','corruption fails closed');}
need(!$GLOBALS['wpdb']->held,'lock released');
