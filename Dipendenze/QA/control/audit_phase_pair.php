<?php
declare(strict_types=1);
// Paired-process phase pilot. Synthetic isolated WordPress only. No credit here.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_OS')!=='Linux'||!in_array($argc,[3,4],true))exit(2);
$runner=realpath((string)getenv('RUNNER_TEMP'));
$wpLoad=realpath($argv[1]);$planPath=realpath($argv[2]);
if(!$runner||!$wpLoad||!$planPath||!str_starts_with($wpLoad,$runner.'/')||!str_starts_with($planPath,$runner.'/')||basename($wpLoad)!=='wp-load.php')exit(2);
require $wpLoad;
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||DB_HOST!=='127.0.0.1:39473'||wp_parse_url(home_url(),PHP_URL_HOST)!=='127.0.0.1')throw new RuntimeException('fixture fence');
$admin=get_user_by('login','qaadmin');if(!$admin||!$admin->ID)throw new RuntimeException('fixture user');
wp_set_current_user((int)$admin->ID);
const PAIR_CAP='legacy.data-storage.files-manage.audit-verify';
const PAIR_SIG='b0ac57c12c5b00c6e3b78dcf024f16b29060480afcbdcb51070a4d1692355d35';
const PAIR_STATE='prstudio_uc_active_file_audits_v1';
function need_pair($v,string $reason):void{if(!$v)throw new RuntimeException($reason);}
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

function auth_pair(string $owner,bool $write,callable $fn){
    $auth=['client_id'=>$owner,'scope'=>$write?'prstudio.read prstudio.write':'prstudio.read','scopes'=>$write?['wp_ai_bridge.read','wp_ai_bridge.write']:['wp_ai_bridge.read']];
    PRSTUDIO_UC_Execution_Guard::enter_authorization($auth);
    PRSTUDIO_UC_Execution_Guard::enter(['read_only'=>!$write]);
    try{return $fn($auth);}finally{PRSTUDIO_UC_Execution_Guard::leave();PRSTUDIO_UC_Execution_Guard::leave_authorization();}
}
function native_pair(string $owner,string $action,array $args){
    return auth_pair($owner,$action==='audit_start',static fn()=>PRSTUDIO_UC_Complete_Action_Executor::execute('/files-manage',$action,$args));
}
function checked_step(array $p,string $id):array{
    $wf=PRSTUDIO_UC_Enterprise_Workflows::get($p['workflow']);$raw=$wf['phases'][$p['ordinal']]??null;
    need_pair(is_array($raw)&&$raw['id']===$p['phase_id']&&$raw['capability']===PAIR_CAP&&$raw['arguments']===[]&&$raw['read_only']===true&&$raw['mutation']===false&&$raw['destructive']===false&&$raw['evidence_required']===true,'unreviewed phase');
    need_pair(phase_hash($raw)===$p['definition_sha256'],'definition mismatch');
    $args=['audit_id'=>$id];$compiled=PRSTUDIO_UC_Enterprise_Workflows::compile($p['workflow'],[],[$p['phase_id']=>$args]);$step=$compiled['phases'][$p['ordinal']]??null;
    need_pair(is_array($step)&&$step['execution_contract_id']===$p['workflow'].':'.$p['phase_id']&&$step['capability']===PAIR_CAP&&$step['arguments']===$args,'compile mismatch');
    return $step;
}
function flow_pair(array $p,string $owner,string $audit,string $tag){
    $step=checked_step($p,$audit);
    return auth_pair($owner,false,static function($auth)use($step,$p,$tag){
        $flow=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'execute_flow');
        return $flow->invoke(null,['steps'=>[$step],'idempotency_key'=>'qa-pair-'.$tag.'-'.hash('sha256',$p['key']),'_r89_phase_offset'=>$p['ordinal']],$auth);
    });
}
function snapshot_pair(string $root):array{
    need_pair(preg_match('#^wp-content/qa-audit-pair-[a-f0-9-]{36}/[a-f0-9]{24}$#D',$root)===1,'fixture path');
    $out=[];foreach(new FilesystemIterator(ABSPATH.$root,FilesystemIterator::SKIP_DOTS) as $f){
        need_pair($f->isFile()&&!$f->isLink(),'unexpected fixture entry');
        $b=file_get_contents($f->getPathname());need_pair(is_string($b),'fixture read');
        $out[$root.'/'.$f->getFilename()]=['bytes'=>strlen($b),'sha256'=>hash('sha256',$b)];
    }ksort($out);return $out;
}
function state_pair():string{return hash('sha256',serialize(get_transient(PAIR_STATE)));}
function err_pair($v):?string{return is_wp_error($v)?$v->get_error_code():null;}
function out_pair($v){return is_wp_error($v)?['error'=>['code'=>$v->get_error_code()]]:$v;}
if($argc===4 && $argv[3]==='--verify'){
    $batch=json_decode(file_get_contents($planPath),true,512,JSON_THROW_ON_ERROR);
    need_pair(is_array($batch['rows'])&&count($batch['rows'])>=1&&count($batch['rows'])<=32&&$batch['pid']!==getmypid(),'child batch');
    foreach($batch['rows'] as $x){
        $p=$x['phase'];$root=$x['root'];$owner=$x['owner'];$id=$x['start']['audit_id'];$token=substr(hash('sha256',$p['key']),0,24);
        need_pair($p['name']===PAIR_CAP&&$p['scenario_signature']===PAIR_SIG&&str_ends_with($root,'/'.$token),'child identity');
        $pre=snapshot_pair($root);$state=state_pair();
        $positive=flow_pair($p,$owner,$id,'positive');
        $clean=snapshot_pair($root);
        $unknown='fs-'.bin2hex(random_bytes(6));need_pair($unknown!==$id,'unknown collision');
        $negative=flow_pair($p,$owner,$unknown,'unknown');
        $foreign=native_pair($owner.'-foreign','audit_verify',['audit_id'=>$id]);
        $missing=native_pair($owner,'audit_verify',[]);
        $afterNegative=snapshot_pair($root);
        need_pair(file_put_contents(ABSPATH.$root.'/changed.txt','after-'.$token)===30&&unlink(ABSPATH.$root.'/removed.txt')&&file_put_contents(ABSPATH.$root.'/added.txt','added-'.$token)===30,'controlled fixture changes');
        clearstatcache(true);$dirtyBefore=snapshot_pair($root);
        $dirty=native_pair($owner,'audit_verify',['audit_id'=>$id]);
        $dirtyAfter=snapshot_pair($root);$stateAfter=state_pair();
        echo 'QA_AUDIT_PAIR ',json_encode(['op'=>$p['key'],'source'=>$batch['source'],'phase_id'=>$p['phase_id'],'capability'=>$p['name'],'definition_sha256'=>$p['definition_sha256'],'scenario_signature'=>$p['scenario_signature'],'parent_pid'=>$batch['pid'],'child_pid'=>getmypid(),'root'=>$root,'start'=>$x['start'],'parent_before'=>$x['before'],'child_before'=>$pre,'clean_after'=>$clean,'negative_after'=>$afterNegative,'dirty_before'=>$dirtyBefore,'dirty_after'=>$dirtyAfter,'state_before'=>$state,'state_after'=>$stateAfter,'audit_id'=>$id,'unknown_id'=>$unknown,'positive'=>out_pair($positive),'negative'=>out_pair($negative),'foreign_error'=>err_pair($foreign),'missing_error'=>err_pair($missing),'dirty'=>out_pair($dirty)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),PHP_EOL;
    }exit(0);
}
$plan=json_decode(file_get_contents($planPath),true,512,JSON_THROW_ON_ERROR);
$phases=array_values(array_filter($plan['phases'],static fn($p)=>$p['name']===PAIR_CAP&&$p['scenario_signature']===PAIR_SIG));
$bulk=$argc===4&&$argv[3]==='--bulk';
need_pair($argc===3||$bulk,'parent mode');
need_pair(count($phases)>=1&&count($phases)<=($bulk?627:32),'bounded phase group');
need_pair(!$bulk||count($phases)===count($plan['phases']),'unreviewed phase in audit group');
need_pair(count(array_unique(array_column($phases,'key')))===count($phases),'duplicate phase');
function run_pair_batch(array $phases,string $source,string $runner,string $wpLoad,bool $bulk):void{
if($bulk){$empty=get_transient(PAIR_STATE);need_pair($empty===false||$empty===[],'bulk requires fresh isolated audit state');}
$root='wp-content/qa-audit-pair-'.wp_generate_uuid4();need_pair(mkdir(ABSPATH.$root,0700),'root mkdir');
$rows=[];$temp=null;
try{
    foreach($phases as $p){
        $token=substr(hash('sha256',$p['key']),0,24);$dir=$root.'/'.$token;
        need_pair(mkdir(ABSPATH.$dir,0700),'phase mkdir');
        foreach(['stable'=>'stable-','changed'=>'before-','removed'=>'removed-'] as $name=>$prefix){$bytes=$prefix.$token;need_pair(file_put_contents(ABSPATH.$dir.'/'.$name.'.txt',$bytes)===strlen($bytes),'fixture write');}
        $before=snapshot_pair($dir);$owner='qa-pair-'.wp_generate_uuid4();$start=native_pair($owner,'audit_start',['path'=>$dir]);
        need_pair(is_array($start)&&preg_match('/^fs-[a-f0-9]{12}$/D',$start['audit_id']??'')===1&&$start['root']===$dir&&$start['files']===3&&($start['_control_outcome']['verified']??null)===true,'start receipt');
        need_pair(snapshot_pair($dir)===$before,'start changed files');
        checked_step($p,$start['audit_id']);
        $rows[]=['phase'=>$p,'root'=>$dir,'owner'=>$owner,'start'=>$start,'before'=>$before];
    }
    $temp=tempnam($runner,'qa-audit-pair-');need_pair(is_string($temp),'temp plan');
    $data=json_encode(['source'=>$source,'pid'=>getmypid(),'rows'=>$rows],JSON_THROW_ON_ERROR);
    need_pair(file_put_contents($temp,$data)===strlen($data),'child plan');
    $command=[PHP_BINARY,'-d','memory_limit=768M'];
    $prepend=ini_get('auto_prepend_file');
    if($prepend!==false&&$prepend!==''){
        need_pair(realpath($prepend)===realpath(dirname(__DIR__,2).'/Sorgenti/tools/qa_xdebug.php'),'unexpected coverage prepend');
        $command[]='-d';$command[]='auto_prepend_file='.$prepend;
    }
    $proc=proc_open(array_merge($command,[__FILE__,$wpLoad,$temp,'--verify']),[0=>['pipe','r'],1=>['pipe','w'],2=>['redirect',1]],$pipes);
    need_pair(is_resource($proc),'child launch');fclose($pipes[0]);$output=stream_get_contents($pipes[1]);fclose($pipes[1]);$exit=proc_close($proc);
    echo $output;need_pair($exit===0,'child failed');
    if($bulk){
        // Disposable factory database only: cleanup after both processes finish.
        // Never evict unrelated state; the actual product quota and TTL remain intact.
        $active=get_transient(PAIR_STATE);
        need_pair(is_array($active),'audit state lost before cleanup');
        $expected=array_map(static fn($r)=>$r['start']['audit_id'],$rows);
        $actual=array_keys($active);sort($expected);sort($actual);
        need_pair($expected===$actual,'unexpected audit state; refuse cleanup');
        need_pair(delete_transient(PAIR_STATE)&&get_transient(PAIR_STATE)===false,'isolated fixture cleanup failed');
    }
}finally{
    if(is_string($temp)&&is_file($temp))unlink($temp);
    foreach($phases as $p){
        $dir=ABSPATH.$root.'/'.substr(hash('sha256',$p['key']),0,24);
        if(!is_dir($dir))continue;
        foreach(['stable','changed','removed','added'] as $name){$f=$dir.'/'.$name.'.txt';if(is_file($f))unlink($f);}
        rmdir($dir);
    }
    rmdir(ABSPATH.$root);
}
}
foreach(array_chunk($phases,32) as $chunk){run_pair_batch($chunk,$plan['source'],$runner,$wpLoad,$bulk);}
