"""One-shot reviewed migration. Prepare Git objects only; never update a ref."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess as sp

REPO = Path(__file__).resolve().parents[3]
BASE = Path('Dipendenze/Sorgenti')
EXT = BASE / 'apps/chrome'
WORKER = EXT / 'service-worker.js'
SCRIPT = BASE / 'tools/retire_native_compiler_candidate.py'
WORKFLOW = Path('.github/workflows/retire-native-compiler-candidate.yml')
LOG = Path('Dipendenze/REGISTRO-LAVORO.md')
SUM = Path('Dipendenze/SHA256SUMS.txt')
CHANGED = set()
DELETED = set()


def sha(data):
    return hashlib.sha256(data).hexdigest()


def read(path):
    return (REPO / path).read_bytes()


def write(path, data):
    if isinstance(data, str):
        data = data.encode('utf-8')
    (REPO / path).write_bytes(data)
    CHANGED.add(path)


def remove(path):
    (REPO / path).unlink()
    DELETED.add(path)


def rep(s, old, new):
    if s.count(old) != 1:
        raise ValueError(f'Anchor count {s.count(old)}: {old[:120]}')
    return s.replace(old, new)


def cut(s, start, end, replacement=''):
    a = s.index(start)
    b = s.index(end, a + len(start))
    return s[:a] + replacement + s[b:]


def edit(path, transform):
    data = read(path)
    text = data.decode('utf-8')
    crlf = '\r\n' in text
    new = transform(text.replace('\r\n', '\n'))
    write(path, new.replace('\n', '\r\n') if crlf else new)



WP = BASE / 'apps/wordpress/rpsuite-unified-control'
COMPILER = WP / 'includes/class-prstudio-uc-command-compiler.php'

def compiler(s):
    s = rep(s, "require_once __DIR__ . '/class-prstudio-uc-local-capabilities.php';\n", '')
    s = cut(s, '    /**\n     * Convert a bounded simple command to argv', '    /**\n     * Canonicalize stable public operation aliases')
    s = cut(s, '        $local_tool =', '        $resolved=self::compile_resolved($envelope);', '''        if($declared&&!isset($kinds[$declared])&&!isset($registry['routes'][$raw])&&!in_array($raw,array('wordpress.agency.run','wordpress.agency.status'),true))return self::invalid_ir('command_operation_kind_conflict',$envelope);
''')
    s = rep(s, "        $args=(array)($envelope['args']??$envelope['params']??array());\n", '''        $args=(array)($envelope['args']??$envelope['params']??array());
        if (self::unsupported_execution_request($envelope)) return self::invalid_ir('unsupported_execution_domain',$envelope);
''')
    s = rep(s, '    public static function compile(array $envelope): array {', '''    private static function unsupported_execution_request(array $envelope): bool {
        $domain=self::segment((string)($envelope['domain']??''));
        $entity=self::segment((string)($envelope['entity']??''));
        if(in_array($domain,array('local','local_core','local_process_state','desktop'),true)
            ||in_array($entity,array('local','local_core','desktop','shell','terminal'),true)) return true;
        foreach(array('operation','intent') as $key){
            $id=strtolower(trim((string)($envelope[$key]??'')));
            if(str_starts_with($id,'local.')||str_starts_with($id,'desktop.')||str_starts_with($id,'prstudio_local_'))return true;
        }
        return false;
    }

    public static function compile(array $envelope): array {''')
    s = rep(s, "        $intent=(string)($resolved['intent']??'');$lane=(string)($resolved['executor_lane']??$resolved['owner_runtime']??'');", """        $intent=(string)($resolved['intent']??'');$lane=(string)($resolved['executor_lane']??$resolved['owner_runtime']??'');
        if(in_array($lane,array('local_core','local','desktop'),true)||in_array(($resolved['kind']??''),array('local_core','local_task_status'),true))return self::invalid_ir('unsupported_execution_domain',$envelope);""")
    s = cut(s, "        elseif(str_starts_with($intent,'local.')", "        elseif($contract_domain)", """        elseif(in_array($intent,array('wordpress.agency.run','wordpress.agency.status'),true)&&$lane==='wordpress_native')$allowed=array('wordpress');
""")
    s = cut(s, '        // Structured local filesystem requests must retain Local Core ownership.', '        // Public continuation path for Browser Agent tasks.', '''        // WordPress Agency maintenance is a resident API, never a shell handoff.
        $agency_id=trim((string)($envelope['operation']??$envelope['intent']??''));
        if(in_array($agency_id,array('wordpress.agency.run','wordpress.agency.status'),true)){
            $domain=self::segment((string)($envelope['domain']??''));
            $entity=self::segment((string)($envelope['entity']??''));
            $kind=(string)($envelope['operation_kind']??'');
            $run=$agency_id==='wordpress.agency.run';
            if(!in_array($domain,array('','wordpress'),true)||!in_array($entity,array('','agency'),true)||!in_array($kind,array('','builtin'),true)||$targets
                ||($run&&!empty($envelope['read_only']))||array_diff(array_keys($args),$run?array('limit','job'):array()))
                return self::invalid_ir('command_agency_contract_invalid',$envelope);
            if(isset($args['limit'])&&(!is_scalar($args['limit'])||!preg_match('/^[1-9][0-9]*$/',(string)$args['limit'])||(int)$args['limit']>100))
                return self::invalid_ir('command_agency_contract_invalid',$envelope);
            if(isset($args['job'])&&(!is_string($args['job'])||!preg_match('/^[a-zA-Z0-9_.:-]{1,256}$/',$args['job'])))
                return self::invalid_ir('command_agency_contract_invalid',$envelope);
            return array('compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'builtin',
                'handler'=>$run?'agency_runner_execute':'agency_runner_status','intent'=>$agency_id,
                'arguments'=>$run?array('limit'=>(int)($args['limit']??20),'job'=>(string)($args['job']??'')):array(),
                'executor_lane'=>'wordpress_native','verification'=>'inline_runtime_result','read_only'=>!$run,'destructive'=>false,
                'route_match'=>'structured_wordpress_agency','normal_discovery_round_trips'=>0,'discovery_count'=>0,'fallback_count'=>0,'single_execution_plane'=>true);
        }
''')
    s = s.replace("'browser_action_shadow','local_core_commands','local_core_services','mcp_tools_wordpress','mcp_tools_local_core',", "'browser_action_shadow','mcp_tools_wordpress',")
    s = cut(s, "                if('local_core_commands'===$ek", "                    return array('compiled'=>false,'compiler_version'=>self::VERSION,'kind'=>'known_inventory_item','intent'=>$eid,'error'=>'exact_identifier_owner_runtime_required'", """                if('mcp_tools_wordpress'===$ek){
                    $owner='wordpress';
""")
    assert not re.search(r'EXACT_LOCAL_|structured_local_core_route|PRSTUDIO_UC_Local_Capabilities|local_command_argv|mcp_tools_local_core',s)
    return s

def apply():
    assert sp.check_output(['git','hash-object',str(COMPILER)],cwd=REPO,text=True).strip()=='d7924d508017c89ee85326a477ba603d564cb173'
    edit(COMPILER,compiler)
    test=BASE/'tests/integration/test-retired-compiler.php'
    write(test,'''<?php
define('PRSTUDIO_UC_TESTING',true);
define('ABSPATH',__DIR__);
function wp_json_encode($v,$flags=0){return json_encode($v,$flags);}
function sanitize_key($v){return preg_replace('/[^a-z0-9_-]/','',strtolower((string)$v));}
require $argv[1].'/includes/class-prstudio-uc-command-compiler.php';
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
foreach(array(
 array('domain'=>'local','operation'=>'read'),
 array('operation'=>'local.fs.read','args'=>array('path'=>'example')),
 array('intent'=>'local.playwright.launch'),
 array('entity'=>'desktop','operation'=>'screenshot'),
 array('operation'=>'browser.navigate','intent'=>'local.fs.read'),
) as $request){
 $r=PRSTUDIO_UC_Command_Compiler::compile($request);
 check(empty($r['compiled']),'Retired request compiled');
}
foreach(array('run','status') as $op){
 $r=PRSTUDIO_UC_Command_Compiler::compile(array('domain'=>'wordpress','entity'=>'agency','operation'=>'wordpress.agency.'.$op));
 check(!empty($r['compiled'])&&($r['executor_lane']??'')==='wordpress_native','Agency resident operation failed '.json_encode($r));
}
foreach(array(array('read_only'=>true),array('args'=>array('limit'=>101)),array('args'=>array('command'=>'anything')),array('domain'=>'browser')) as $bad){
 $r=PRSTUDIO_UC_Command_Compiler::compile($bad+array('operation'=>'wordpress.agency.run'));
 check(empty($r['compiled']),'Invalid agency run admitted');
}
echo "PASS retired routing rejection and resident Agency contracts\\n";
''')
    sp.run(['php','-l',str(COMPILER)],cwd=REPO,check=True)
    sp.run(['php',str(test),str(WP)],cwd=REPO,check=True)
    mf=WP/'MANIFEST.json'
    m=json.loads(read(mf))
    rows=m['files']
    row=next(x for x in rows if x['path']=='includes/class-prstudio-uc-command-compiler.php')
    data=read(COMPILER);row.update(bytes=len(data),sha256=sha(data))
    m['tree_digest']=sha(''.join(f"{r['path']}\0{r['bytes']}\0{r['sha256']}\n" for r in sorted(rows,key=lambda x:x['path'])).encode())
    data=json.dumps(m,ensure_ascii=False,indent=2)+'\n'
    write(mf,data);write(WP/'FILE-INTEGRITY.json',data)
    write(LOG,read(LOG)+b'\n2026-12-13: eliminata la compilazione dei comandi dell esecutore ritirato; richieste incompatibili respinte prima della risoluzione. Agency rimane API residente WordPress. Lint PHP e regressione mirata eseguiti sul candidato. Cataloghi e QA integrale non ancora conclusi.\n')
    remove(WORKFLOW);remove(SCRIPT)
    sums={line[66:]:line[:64] for line in read(SUM).decode().splitlines() if line}
    for path in DELETED:sums.pop(path.as_posix(),None)
    for path in CHANGED:sums[path.as_posix()]=sha(read(path))
    write(SUM,''.join(f'{digest}  {name}\n' for name,digest in sorted(sums.items())))
    expected={p.as_posix() for p in CHANGED|DELETED}
    diff=set(sp.check_output(['git','diff','--name-only','-z'],cwd=REPO).decode().strip('\0').split('\0'))
    untracked=set(sp.check_output(['git','ls-files','--others','--exclude-standard','-z'],cwd=REPO).decode().strip('\0').split('\0'))-{''}
    assert diff|untracked==expected,(diff|untracked)^expected
    print('MIGRATION_SCOPE',json.dumps(sorted(expected)),flush=True)

def api(path, body=None):
    cmd=['gh','api','--method','GET' if body is None else 'POST',path]
    raw=None
    if body is not None:
        cmd+=['--input','-']
        raw=json.dumps(body).encode()
    return json.loads(sp.check_output(cmd,input=raw,cwd=REPO))


def candidate():
    repo=os.environ['GITHUB_REPOSITORY']
    parent=os.environ['GITHUB_SHA']
    assert os.environ['GITHUB_REF']=='refs/heads/RpConnectorSystem'
    assert sp.check_output(['git','rev-parse','HEAD'],cwd=REPO,text=True).strip()==parent
    remote=api(f'repos/{repo}/git/ref/heads/RpConnectorSystem')['object']['sha']
    assert remote==parent,'Concurrent official branch change; no candidate published'
    base_tree=api(f'repos/{repo}/git/commits/{parent}')['tree']['sha']
    entries=[{'path':p.as_posix(),'mode':'100644','type':'blob','sha':None} for p in sorted(DELETED)]
    for p in sorted(CHANGED):
        entries.append({'path':p.as_posix(),'mode':'100644','type':'blob','content':read(p).decode('utf-8')})
    tree=api(f'repos/{repo}/git/trees',{'base_tree':base_tree,'tree':entries})['sha']
    commit=api(f'repos/{repo}/git/commits',{'message':'Remove retired compiler routing and preserve resident Agency API','tree':tree,'parents':[parent]})['sha']
    print('REVIEWABLE_CANDIDATE_COMMIT='+commit,flush=True)
    print('EXPECTED_PARENT='+parent,flush=True)
    # No update to any Git reference. The caller must review and publish explicitly.


if __name__=='__main__':
    apply()
    candidate()
