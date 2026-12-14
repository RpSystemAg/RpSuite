<?php
declare(strict_types=1);
// Real packaged WordPress. No stubs or replacement of production classes.
if(PHP_SAPI!=='cli'||!in_array($argc,[3,4],true)||($argc===4&&$argv[3]!=='--bulk'))exit(2);
$bulk=$argc===4;
if($bulk&&getenv('GITHUB_ACTIONS')!=='true')exit(2);
require $argv[1];
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||DB_HOST!=='127.0.0.1:39473'||!in_array(wp_parse_url(home_url(),PHP_URL_HOST),['localhost','127.0.0.1'],true))throw new RuntimeException('fixture fence');
wp_set_current_user((int)get_user_by('login','qaadmin')->ID);
$plan=json_decode(file_get_contents($argv[2]),true,512,JSON_THROW_ON_ERROR);
$flow=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'execute_flow');
$auth=['client_id'=>'phase-pilot-'.wp_generate_uuid4(),'scope'=>'prstudio.read prstudio.write','scopes'=>['wp_ai_bridge.read','wp_ai_bridge.write']];
$root='wp-content/qa-phase-pilot-'.wp_generate_uuid4();
$abs=ABSPATH.$root;
if(!mkdir($abs,0700))throw new RuntimeException('fixture directory');
$failed=0;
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
function payloads($node,$fields,&$out):void{
    if(!is_array($node))return;
    if(!array_diff($fields,array_keys($node)))$out[]=$node;
    foreach($node as $child)if(is_array($child))payloads($child,$fields,$out);
}
function payload($node,$fields):?array{
    $hits=[];payloads($node,$fields,$hits);
    return count($hits)===1?$hits[0]:null;
}
function error_code($x):?string{
    if(is_wp_error($x))return $x->get_error_code();
    if(!is_array($x))return null;
    return $x['results'][0]['error']['code']??$x['results'][0]['outcome']['reason']??$x['error']['code']??null;
}
try{
    foreach($plan['phases'] as $entry){
        $cap=$entry['name'];$key=$entry['key'];$id=$entry['workflow'];$ord=$entry['ordinal'];$pid=$entry['phase_id'];
        $token=substr(hash('sha256',$key),0,24);
        $rel=$root.'/'.$token.'.txt';$file=ABSPATH.$rel;
        $content="line-one\nneedle-".$token."\nline-three\n";
        if(file_put_contents($file,$content)!==strlen($content))throw new RuntimeException('fixture write');
        $before=hash_file('sha256',$file);
        $execution=false;$oracle=false;$err=null;$definition=null;$args=[];$audit_id=null;$audit_binding_ok=false;
        $result=null;$negative=null;$negativeArgs=[];$negativeOk=false;
        $start=microtime(true);
        try{
            $workflow=PRSTUDIO_UC_Enterprise_Workflows::get($id);
            $raw=$workflow['phases'][$ord]??null;
            if(!is_array($raw)||$raw['id']!==$pid||$raw['capability']!==$cap||$raw['read_only']!==true||!empty($raw['mutation'])||!empty($raw['destructive']))throw new RuntimeException('phase identity or unsafe classification');
            if($bulk&&(!in_array($cap,['legacy.content-seo.global-search.search-files','legacy.data-storage.files-manage.read'],true)||($raw['arguments']??null)!==[]))throw new RuntimeException('unreviewed bulk phase');
            $definition=phase_hash($raw);
            if($definition!==$entry['definition_sha256'])throw new RuntimeException('phase definition differs');
            if($cap==='legacy.content-seo.global-search.search-files'){
                $args=['path'=>$rel,'search'=>'needle-'.$token,'extensions'=>['txt'],'limit'=>5];
            }elseif($cap==='legacy.data-storage.files-manage.read'){
                $args=['path'=>$rel,'offset'=>0,'length'=>strlen($content)];
            }elseif($cap==='legacy.data-storage.files-manage.audit-verify'){
                $args=['audit_id'=>'${audit_start.result.result.audit_id}'];
            }else throw new RuntimeException('unreviewed capability');
            $compiled=PRSTUDIO_UC_Enterprise_Workflows::compile($id,[],[$pid=>$args]);
            $step=$compiled['phases'][$ord]??null;
            if(!is_array($step)||$step['execution_contract_id']!==$id.':'.$pid||$step['capability']!==$cap||$step['arguments']!==$args)throw new RuntimeException('selected phase compile mismatch');
            $flow_steps=[];
            if($cap==='legacy.data-storage.files-manage.audit-verify'){
                $flow_steps[]=['capability'=>'legacy.data-storage.files-manage.audit-start',
                    'arguments'=>['path'=>$rel],'save_as'=>'audit_start'];
            }
            $flow_steps[]=$step;
            $isAudit=$cap==='legacy.data-storage.files-manage.audit-verify';
            if($isAudit){
                // audit_start is a write-classified fixture prerequisite. First prove that the read-only flow denies it.
                PRSTUDIO_UC_Execution_Guard::enter(['read_only'=>true]);
                try{$denied=$flow->invoke(null,['steps'=>$flow_steps,'idempotency_key'=>'qa-readonly-denied-'.$token,'_r89_phase_offset'=>0],$auth);}
                finally{PRSTUDIO_UC_Execution_Guard::leave();}
                if(!is_wp_error($denied)||$denied->get_error_code()!=='prstudio_flow_read_only_scope_forbidden')throw new RuntimeException('write setup was not rejected by read-only guard');
            }
            PRSTUDIO_UC_Execution_Guard::enter(['read_only'=>!$isAudit]);
            try{$result=$flow->invoke(null,['steps'=>$flow_steps,'idempotency_key'=>'qa-phase-'.$token,'_r89_phase_offset'=>0],$auth);}
            finally{PRSTUDIO_UC_Execution_Guard::leave();}
            if(is_wp_error($result))throw new RuntimeException('flow: '.$result->get_error_code());
            $phase_index=count($flow_steps)-1;
            $row=is_array($result)?($result['results'][$phase_index]??[]):[];
            $start_row=$cap==='legacy.data-storage.files-manage.audit-verify'&&is_array($result)?($result['results'][0]??[]):[];
            $started=payload($start_row['result']??[],['audit_id','root','files']);
            $audit_id=is_array($started)?($started['audit_id']??null):null;
            $execution=($result['ok']??false)===true&&($result['terminal']??false)===true
                &&($row['ok']??false)===true&&($row['execution_contract_id']??null)===$id.':'.$pid
                &&($row['phase_id']??null)===$pid&&($row['name']??null)===$cap
                &&($cap!=='legacy.data-storage.files-manage.audit-verify'||($start_row['ok']??false)===true);
            $value=$row['result']??[];
            if($cap==='legacy.content-seo.global-search.search-files'){
                $v=payload($value,['query','matches','next_cursor']);
                $oracle=is_array($v)&&$v['query']==='needle-'.$token&&$v['next_cursor']===null&&$v['matches']===[['path'=>$rel,'line'=>2,'excerpt'=>'needle-'.$token]];
            }elseif($cap==='legacy.data-storage.files-manage.read'){
                $v=payload($value,['content','sha256','page_sha256','complete']);
                $oracle=is_array($v)&&$v['content']===$content&&$v['sha256']===$before&&$v['page_sha256']===$before&&$v['complete']===true&&$v['path']===$rel;
            }else{
                $v=payload($value,['audit_id','added','removed','changed','verified']);
                $audit_binding_ok=is_array($v)&&is_string($audit_id)&&$audit_id!==''
                    &&$v['audit_id']===$audit_id&&$v['added']===[]&&$v['removed']===[]&&$v['changed']===[]&&$v['verified']===true;
                $oracle=$audit_binding_ok;
            }
            if($bulk&&$execution&&$oracle){
                $negativeArgs=array_replace($args,['path'=>$rel.'.missing']);
                if(file_exists(ABSPATH.$negativeArgs['path']))throw new RuntimeException('negative fixture exists');
                $nc=PRSTUDIO_UC_Enterprise_Workflows::compile($id,[],[$pid=>$negativeArgs]);$ns=$nc['phases'][$ord]??null;
                if(!is_array($ns)||$ns['execution_contract_id']!==$id.':'.$pid||$ns['capability']!==$cap||$ns['arguments']!==$negativeArgs)throw new RuntimeException('negative phase compile mismatch');
                PRSTUDIO_UC_Execution_Guard::enter(['read_only'=>true]);
                try{$negative=$flow->invoke(null,['steps'=>[$ns],'idempotency_key'=>'qa-negative-'.$token,'_r89_phase_offset'=>$ord],$auth);}
                finally{PRSTUDIO_UC_Execution_Guard::leave();}
                $nr=is_array($negative)?($negative['results'][0]??[]):[];
                $negativeOk=is_array($negative)&&($negative['ok']??null)===false&&($negative['status']??'')==='failed'
                    &&($negative['terminal']??null)===true&&($nr['ok']??null)===false&&($nr['execution_contract_id']??'')===$id.':'.$pid
                    &&($nr['phase_id']??'')===$pid&&($nr['name']??'')===$cap&&error_code($negative)==='wpaib_file_missing'
                    &&!file_exists(ABSPATH.$negativeArgs['path']);
            }
            $err=$execution?null:error_code($result);
        }catch(Throwable $e){$err=get_class($e).': '.$e->getMessage();}
        $after=is_file($file)?hash_file('sha256',$file):null;
        $unchanged=$after===$before;
        $pass=$execution&&$oracle&&$unchanged&&(!$bulk||$negativeOk);
        if(!$pass)$failed++;
        echo 'QA_PHASE_PILOT ',json_encode(['key'=>$key,'phase_id'=>$pid,'capability'=>$cap,'definition_sha256'=>$definition,'execution_ok'=>$execution,'independent_oracle_ok'=>$oracle,'no_file_mutation'=>$unchanged,'audit_id'=>$audit_id,'audit_binding_ok'=>$audit_binding_ok,'error'=>$err,'input_sha256'=>hash('sha256',json_encode($args,JSON_THROW_ON_ERROR)),'fixture_sha256'=>$before,'elapsed_ms'=>round(1000*(microtime(true)-$start),3)],JSON_THROW_ON_ERROR),PHP_EOL;
        if($bulk)echo 'QA_PHASE_BATCH ',json_encode([
            'op'=>$key,'source'=>$plan['source'],'phase_id'=>$pid,'capability'=>$cap,
            'definition_sha256'=>$definition,'scenario_signature'=>$entry['scenario_signature'],
            'path'=>$rel,'fixture_sha256'=>$before,'after_sha256'=>$after,
            'arguments'=>$args,'negative_arguments'=>$negativeArgs,'positive'=>$result,'negative'=>$negative,
            'pass'=>$pass,'error'=>$err
        ],JSON_THROW_ON_ERROR),PHP_EOL;
        if(is_file($file))unlink($file);
    }
}finally{
    foreach(glob($abs.'/*.txt')?:[] as $file)unlink($file);
    rmdir($abs);
}
exit($failed?1:0);
