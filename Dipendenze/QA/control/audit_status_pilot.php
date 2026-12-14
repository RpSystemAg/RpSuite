<?php
declare(strict_types=1);
// Real canonical WordPress pilot, synthetic fixture only; no ledger credit.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_OS')!=='Linux'||!in_array($argc,[3,4],true))exit(2);
$runner=realpath((string)getenv('RUNNER_TEMP'));$wpLoad=realpath($argv[1]);$planPath=realpath($argv[2]);
if(!$runner||!$wpLoad||!$planPath||!str_starts_with($wpLoad,$runner.'/')||!str_starts_with($planPath,$runner.'/')||basename($wpLoad)!=='wp-load.php')exit(2);
require $wpLoad;
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||DB_HOST!=='127.0.0.1:39473'||wp_parse_url(home_url(),PHP_URL_HOST)!=='127.0.0.1')throw new RuntimeException('fixture fence');
$admin=get_user_by('login','qaadmin');if(!$admin||!$admin->ID)throw new RuntimeException('fixture user');
wp_set_current_user((int)$admin->ID);
const STATUS_CAP='legacy.data-storage.files-manage.audit-status';
const STATUS_SIG='d5c8e24eb271581d39491e4c4cd27978f16c31a64f376abb44182f179953a339';
const ACTIVE_STATE='prstudio_uc_active_file_audits_v1';
function need_status($v,string $why):void{if(!$v)throw new RuntimeException($why);}
function canonicalize($x){
    if(is_array($x)){
        if(!array_is_list($x))ksort($x,SORT_STRING);
        foreach($x as &$v)$v=canonicalize($v);
        unset($v);
    }elseif(is_object($x)){
        $v=get_object_vars($x);ksort($v,SORT_STRING);
        foreach($v as &$y)$y=canonicalize($y);unset($y);
        return (object)$v;
    }
    return $x;
}
function phase_hash(array $raw):string{
    // PHP's associative decoder loses empty-object identity. The source
    // workflow schema explicitly defines these fields as objects.
    foreach(['arguments','failure','success','retry','timeout'] as $k){
        if(array_key_exists($k,$raw)&&$raw[$k]===[])$raw[$k]=(object)[];
    }
    return hash('sha256',json_encode(canonicalize($raw),JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
}


function with_status_auth(string $owner,bool $write,callable $fn){
    $auth=['client_id'=>$owner,'scope'=>$write?'prstudio.read prstudio.write':'prstudio.read','scopes'=>$write?['wp_ai_bridge.read','wp_ai_bridge.write']:['wp_ai_bridge.read']];
    PRSTUDIO_UC_Execution_Guard::enter_authorization($auth);PRSTUDIO_UC_Execution_Guard::enter(['read_only'=>!$write]);
    try{return $fn($auth);}finally{PRSTUDIO_UC_Execution_Guard::leave();PRSTUDIO_UC_Execution_Guard::leave_authorization();}
}
function native_status(string $owner,string $action,array $args){
    return with_status_auth($owner,$action==='audit_start',static fn()=>PRSTUDIO_UC_Complete_Action_Executor::execute('/files-manage',$action,$args));
}
function status_flow(array $p,string $owner,string $id,string $tag){
    $wf=PRSTUDIO_UC_Enterprise_Workflows::get($p['workflow']);$raw=$wf['phases'][$p['ordinal']]??null;
    need_status(is_array($raw)&&$raw['id']===$p['phase_id']&&$raw['capability']===STATUS_CAP&&$raw['arguments']===[]&&$raw['read_only']===true&&$raw['mutation']===false&&$raw['destructive']===false&&$raw['evidence_required']===true,'unreviewed phase');
    need_status(phase_hash($raw)===$p['definition_sha256'],'definition mismatch');
    $args=['audit_id'=>$id];$compiled=PRSTUDIO_UC_Enterprise_Workflows::compile($p['workflow'],[],[$p['phase_id']=>$args]);$step=$compiled['phases'][$p['ordinal']]??null;
    need_status(is_array($step)&&$step['execution_contract_id']===$p['workflow'].':'.$p['phase_id']&&$step['capability']===STATUS_CAP&&$step['arguments']===$args,'compile mismatch');
    return with_status_auth($owner,false,static function($auth)use($step,$p,$tag){
        $flow=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'execute_flow');
        return $flow->invoke(null,['steps'=>[$step],'idempotency_key'=>'qa-status-'.$tag.'-'.hash('sha256',$p['key']),'_r89_phase_offset'=>$p['ordinal']],$auth);
    });
}
function snapshot_status(string $root):array{
    need_status(preg_match('#^wp-content/qa-status-[a-f0-9-]{36}/[a-f0-9]{24}$#D',$root)===1,'fixture path');
    $out=[];foreach(new FilesystemIterator(ABSPATH.$root,FilesystemIterator::SKIP_DOTS) as $f){
        need_status($f->isFile()&&!$f->isLink(),'unexpected fixture entry');
        $b=file_get_contents($f->getPathname());need_status(is_string($b),'fixture read');
        $out[$root.'/'.$f->getFilename()]=['bytes'=>strlen($b),'sha256'=>hash('sha256',$b)];
    }ksort($out);return $out;
}
function state_status():string{return hash('sha256',serialize(get_transient(ACTIVE_STATE)));}
function code_status($v):?string{return is_wp_error($v)?$v->get_error_code():null;}
function out_status($v){return is_wp_error($v)?['error'=>['code'=>$v->get_error_code()]]:$v;}
if($argc===4&&$argv[3]==='--child'){
    $batch=json_decode(file_get_contents($planPath),true,512,JSON_THROW_ON_ERROR);
    need_status(count($batch['rows'])>=1&&count($batch['rows'])<=32&&$batch['pid']!==getmypid(),'child identity');
    foreach($batch['rows'] as $x){
        $p=$x['phase'];$root=$x['root'];$owner=$x['owner'];$id=$x['audit_id'];
        need_status($p['name']===STATUS_CAP&&$p['scenario_signature']===STATUS_SIG&&str_ends_with($root,'/'.substr(hash('sha256',$p['key']),0,24)),'phase identity');
        $before=snapshot_status($root);$state=state_status();
        // Direct read of persisted fixture state, independent of status response.
        $stored=get_transient(ACTIVE_STATE)[$id]??null;
        need_status(is_array($stored)&&$stored['baseline']===$before&&$stored['last']===$before,'persisted manifest');
        $positive=status_flow($p,$owner,$id,'positive');
        $unknown='fs-'.bin2hex(random_bytes(6));need_status($unknown!==$id&&!isset(get_transient(ACTIVE_STATE)[$unknown]),'unknown ID');
        $negative=status_flow($p,$owner,$unknown,'unknown');
        $foreign=native_status($owner.'-foreign','audit_status',['audit_id'=>$id]);
        $missing=native_status($owner,'audit_status',[]);
        $after=snapshot_status($root);$afterState=state_status();
        // Status is the last captured audit, not a fresh filesystem inventory.
        need_status(unlink(ABSPATH.$root.'/second.txt'),'controlled removal');
        clearstatcache(true);$dirty=snapshot_status($root);
        $stale=native_status($owner,'audit_status',['audit_id'=>$id]);
        $final=snapshot_status($root);$finalState=state_status();
        echo 'QA_STATUS_PILOT ',json_encode(['op'=>$p['key'],'source'=>$batch['source'],'phase_id'=>$p['phase_id'],'definition_sha256'=>$p['definition_sha256'],'scenario_signature'=>$p['scenario_signature'],'parent_pid'=>$batch['pid'],'child_pid'=>getmypid(),'root'=>$root,'audit_id'=>$id,'unknown_id'=>$unknown,'parent_before'=>$x['before'],'before'=>$before,'after'=>$after,'dirty'=>$dirty,'final'=>$final,'record'=>['root'=>$stored['root'],'created_at'=>$stored['created_at'],'baseline'=>$stored['baseline'],'last'=>$stored['last']],'state_before'=>$state,'state_after'=>$afterState,'state_final'=>$finalState,'positive'=>out_status($positive),'negative'=>out_status($negative),'foreign_error'=>code_status($foreign),'missing_error'=>code_status($missing),'stale'=>out_status($stale)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),PHP_EOL;
    }exit(0);
}
$plan=json_decode(file_get_contents($planPath),true,512,JSON_THROW_ON_ERROR);
$bulk=$argc===4&&$argv[3]==='--bulk';
need_status($argc===3||$bulk,'parent mode');
need_status(count($plan['phases'])>=1&&count($plan['phases'])<=($bulk?379:16)&&($bulk||count($plan['phases'])===16),'bounded phase group');
need_status(count(array_unique(array_column($plan['phases'],'key')))===count($plan['phases']),'duplicate phase');
function run_status_batch(array $phases,string $source,string $runner,string $wpLoad,bool $bulk):void{
if($bulk){$empty=get_transient(ACTIVE_STATE);need_status($empty===false||$empty===[],'bulk requires fresh isolated audit state');}
$root='wp-content/qa-status-'.wp_generate_uuid4();need_status(mkdir(ABSPATH.$root,0700),'fixture mkdir');$temp=null;$rows=[];
try{
    foreach($phases as $p){
        need_status($p['name']===STATUS_CAP&&$p['scenario_signature']===STATUS_SIG,'unreviewed signature');
        $token=substr(hash('sha256',$p['key']),0,24);$dir=$root.'/'.$token;
        need_status(mkdir(ABSPATH.$dir,0700),'phase mkdir');
        foreach(['first','second'] as $name){$b=$name.'-'.$token;need_status(file_put_contents(ABSPATH.$dir.'/'.$name.'.txt',$b)===strlen($b),'fixture write');}
        $before=snapshot_status($dir);$owner='qa-status-'.wp_generate_uuid4();$start=native_status($owner,'audit_start',['path'=>$dir]);
        need_status(is_array($start)&&preg_match('/^fs-[a-f0-9]{12}$/D',$start['audit_id']??'')===1&&$start['root']===$dir&&$start['files']===2&&($start['_control_outcome']['verified']??null)===true,'start receipt');
        need_status(snapshot_status($dir)===$before,'start changed fixture');
        $rows[]=['phase'=>$p,'root'=>$dir,'owner'=>$owner,'audit_id'=>$start['audit_id'],'before'=>$before];
    }
    $temp=tempnam($runner,'qa-status-');need_status(is_string($temp),'temp plan');$json=json_encode(['source'=>$source,'pid'=>getmypid(),'rows'=>$rows],JSON_THROW_ON_ERROR);
    need_status(file_put_contents($temp,$json)===strlen($json),'child plan');
    $command=[PHP_BINARY,'-d','memory_limit=768M'];
    $prepend=ini_get('auto_prepend_file');
    if($prepend!==false&&$prepend!==''){
        need_status(realpath($prepend)===realpath(dirname(__DIR__,2).'/Sorgenti/tools/qa_xdebug.php'),'unexpected coverage prepend');
        $command[]='-d';$command[]='auto_prepend_file='.$prepend;
    }
    $proc=proc_open(array_merge($command,[__FILE__,$wpLoad,$temp,'--child']),[0=>['pipe','r'],1=>['pipe','w'],2=>['redirect',1]],$pipes);
    need_status(is_resource($proc),'child launch');fclose($pipes[0]);$output=stream_get_contents($pipes[1]);fclose($pipes[1]);$exit=proc_close($proc);echo $output;need_status($exit===0,'child failed');
    if($bulk){
        $active=get_transient(ACTIVE_STATE);need_status(is_array($active),'audit state lost before cleanup');
        $expected=array_column($rows,'audit_id');$actual=array_keys($active);sort($expected);sort($actual);
        need_status($expected===$actual,'unexpected audit state; refuse cleanup');
        need_status(delete_transient(ACTIVE_STATE)&&get_transient(ACTIVE_STATE)===false,'isolated fixture cleanup failed');
    }
}finally{
    if(is_string($temp)&&is_file($temp))unlink($temp);
    foreach($phases as $p){
        $dir=ABSPATH.$root.'/'.substr(hash('sha256',$p['key']),0,24);if(!is_dir($dir))continue;
        foreach(['first','second'] as $name){$f=$dir.'/'.$name.'.txt';if(is_file($f))unlink($f);}rmdir($dir);
    }rmdir(ABSPATH.$root);
}
}
foreach(array_chunk($plan['phases'],32) as $chunk){run_status_batch($chunk,$plan['source'],$runner,$wpLoad,$bulk);}
