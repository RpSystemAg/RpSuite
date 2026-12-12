"""Whole-product denominator, measured coverage and fail-closed acceptance.

Inventory is regenerated from exact Git source and authoritative catalog.
Execution coverage is not semantic correctness. A green hosted run is not
operational acceptance. Missing, stale, unsupported or partial evidence is
recorded explicitly, never implicitly promoted.
"""
from collections import Counter, defaultdict
from pathlib import Path, PurePosixPath
import argparse
import hashlib
import json
import os
import re
import sqlite3
import subprocess as sp
import sys
import tempfile

ROOT=Path(__file__).resolve().parents[1]
WP='apps/wordpress/rpsuite-unified-control/'
INTERFACES={
    'local-native-auth': 'actual Local Core native HTTP identity, denial, rotation and process restart',
    'gateway-registration': 'standalone gateway HTTP registration, denial and durable registry restart',
    'gateway-code-exchange': 'standalone gateway actual token endpoint, synthetic approved code, PKCE and single-use',
    'gateway-refresh': 'standalone gateway actual refresh, retry, owner isolation, restart and revocation',
    'wordpress-registration': 'installed WordPress REST registration and independent SQL readback',
    'connector-portable': 'portable plugin ZIP, manifest, skills and absence of embedded connection',
    'connector-discovery': 'actual HTTPS protected resource, issuer discovery, PKCE metadata and configured ZIP',
    'connector-registration': 'real dynamic registration, redirect, consent, PKCE and token exchange against installed WP',
    'connector-refresh': 'real refresh rotation, revocation, expired token and replay',
    'connector-mcp': 'actual HTTP initialize, tools/list, tools/call, read/write scopes and independent effects',
    'connector-skills': 'all shipped skill instructions exercised through actual ChatGPT/Codex client',
    'connector-continuity': 'actual client interruption, resume, receipt and no duplicate effect',
    'chrome-runtime': 'packaged MV3 extension in Chromium; worker, content runtime, sidepanel and effects',
    'chrome-native': 'installed Native Messaging handshake, rotation, reconnect, invalid origins, ownership',
    'chrome-cdp': 'all declared browser/CDP/Playwright operations, negative scope and independent postconditions',
    'wp-woocommerce': 'catalog, stock, price, order, checkout and local provider boundaries',
    'wp-local': 'installed WP to Local Core transport, pairing, job lease, receipt and independent effect',
    'local-filesystem': 'filesystem, archive, documents, process, desktop and analysis providers',
    'local-recovery': 'actual process death, timeout, retry, concurrency, restart and Windows reboot',
    'workflow-runtime': 'compiled workflows executed with independent postconditions and crash recovery',
    'security': 'cross-client ownership, scopes, denial, token and secret isolation',
    'release-integrity': 'exact built and distributed packages, source identity, hashes and attestations',
    'release-installation': 'exact installed upgrade, rollback, native host and uninstall in disposable Windows',
    'providers': 'real authorized provider integrations and explicit unavailable-provider denials',
    'acceptance-chatgpt': 'actual ChatGPT -> RpConnector -> WP/Local/Chrome -> independent effect -> receipt',
}
# The reviewed rules bind a requirement to exact successful test logs and
# independently named assertions. Adding an assertion requires source review.
# Current existing observations are surfaced but not blanket acceptance.
RULES={
    'interface:connector-discovery': {'system_case':'chatgpt-distribution','assertions':['test_real_https_discovery_and_configured_archive']},
    'interface:connector-portable': {
        'system_case': 'chatgpt-distribution',
        'assertions': ['test_public_zip_has_skills_and_no_connection',
                       'test_generated_package_preserves_the_selected_endpoint',
                       'test_configurator_keeps_the_base_zip_and_writes_the_browser_archive',
                       'test_invalid_or_sensitive_urls_are_rejected',
                         'test_archive_rejects_missing_skill_hidden_connection_and_unexpected_file',
                         'test_concurrent_configuration_never_replaces_existing_archive'],
    },
}
CODE={'.php':'php','.js':'javascript','.mjs':'javascript','.cjs':'javascript',
      '.py':'python','.cs':'csharp','.ps1':'powershell','.iss':'inno',
      '.cmd':'batch','.bat':'batch','.sh':'shell'}
REQUIRED_CHECKS={
    'execute':('effect','negative','persistence','replay'),
    'orchestrate':('execution','phase-effects','resume','negative'),
    'runtime':('runtime','negative','recovery'),
    'runtime_availability':('availability','negative'),
    'advisory':('instruction-contract','client-execution'),
    'contract':('contract','negative'),
}
def need(ok,msg):
    if not ok: raise ValueError(msg)
def git(*args):
    return sp.check_output(['git','-C',str(ROOT),*args],timeout=45)
def source():
    return git('rev-parse','HEAD').decode().strip()
def digest(path):
    with path.open('rb') as f:return hashlib.file_digest(f,'sha256').hexdigest()
def load(path):
    return json.loads(path.read_text(encoding='utf-8-sig'))
def save(path,data):
    with path.open('x',encoding='utf-8',newline='\n') as f:json.dump(data,f,sort_keys=True,ensure_ascii=True,separators=(',',':'));f.write('\n')
def rows(path):
    with path.open(encoding='utf-8') as f:
        for line in f:yield json.loads(line)
def write_rows(path,items):
    with path.open('x',encoding='utf-8',newline='\n') as f:
        for row in items:f.write(json.dumps(row,sort_keys=True,ensure_ascii=True,separators=(',',':'))+'\n')
def classify(path):
    if path.startswith('apps/chrome/'):
        component='chrome'
    elif path.startswith(WP):component='wordpress'
    elif path.startswith('apps/windows/agent/'):component='local-core'
    elif path.startswith('apps/windows/native-host/'):component='native-host'
    elif path.startswith(('apps/windows/install/','apps/windows/launcher/')):component='windows-install'
    elif path.startswith('integrations/chatgpt/') or path in ('tools/configure_chatgpt.py','tools/Configura-RpConnector-ChatGPT.cmd'):component='rpconnector'
    elif path.startswith('tools/playwright-driver/'):component='playwright-driver'
    elif path.startswith(('tests/','tools/','.github/')):component='qa-release'
    else:component='repository-support'
    suffix=PurePosixPath(path).suffix.lower()
    parts=PurePosixPath(path).parts
    if 'tests' in parts:kind='test'
    elif 'vendor' in parts or 'third-party' in parts or 'node_modules' in parts:kind='dependency'
    elif suffix in CODE:kind='code'
    elif path.endswith('/SKILL.md'):kind='skill'
    elif suffix in ('.json','.gz','.xml','.yaml','.yml','.toml','.ini','.txt'):kind='configuration-data'
    elif suffix in ('.html','.css','.svg'):kind='ui-resource'
    elif suffix=='.md':kind='documentation'
    else:kind='asset-or-metadata'
    return component,kind,CODE.get(suffix)
def inventory():
    records=[]
    raw=git('ls-files','-s','-z').decode('utf-8')
    seen=set()
    for entry in raw.split('\0'):
        if not entry:continue
        header,path=entry.split('\t',1)
        mode,blob,stage=header.split()
        need(stage=='0' and path not in seen and mode in ('100644','100755'), 'unmerged, duplicate or unsupported Git entry: '+path)
        seen.add(path)
        p=ROOT/path
        need(p.is_file() and not p.is_symlink() and p.resolve().is_relative_to(ROOT.resolve()), 'missing or unsafe file: '+path)
        component,kind,language=classify(path)
        records.append(dict(path=path,blob=blob,sha256=digest(p),bytes=p.stat().st_size,
                            component=component,kind=kind,language=language))
    need(records,'empty source inventory')
    return records
def canon_path(path):
    # LCOV and coverage.py produce relative paths with platform separators.
    path=str(path).replace('\\','/')
    if path.startswith('./'):path=path[2:]
    p=PurePosixPath(path)
    if p.is_absolute() or '..' in p.parts or ':' in path:return None
    return p.as_posix()
def empty_metrics():
    return {'lines':{},'branches':{},'functions':{}}
def union(dst,src):
    for kind in ('lines','branches','functions'):
        for key,value in src.get(kind,{}).items():
            need(isinstance(value,int) and value in (0,1),'invalid measurement')
            dst[kind][str(key)]=max(dst[kind].get(str(key),0),value)
def lcov(path,metrics):
    current=None;functions={}
    for line in path.read_text(encoding='utf-8').splitlines():
        if line.startswith('SF:'):
            current=canon_path(line[3:]);functions={}
            if current:metrics.setdefault(current,empty_metrics())
        elif line=='end_of_record':current=None
        elif current:
            m=metrics[current]
            if line.startswith('DA:'):
                a,b,*_=line[3:].split(',');m['lines'][a]=max(m['lines'].get(a,0),int(int(b)>0))
            elif line.startswith('FN:'):
                a,b=line[3:].split(',',1);functions[b]=a
            elif line.startswith('FNDA:'):
                a,b=line[5:].split(',',1);k=functions.get(b,'?')+':'+b;m['functions'][k]=max(m['functions'].get(k,0),int(int(a)>0))
            elif line.startswith('BRDA:'):
                a,b,c,d=line[5:].split(',');k=':'.join((a,b,c));m['branches'][k]=max(m['branches'].get(k,0),int(d!='-' and int(d)>0))
def python_json(path,metrics):
    d=load(path)
    need(d['meta']['branch_coverage'] is True,'Python branch coverage disabled')
    for raw,row in d['files'].items():
        name=canon_path(raw)
        if not name:continue
        m=metrics.setdefault(name,empty_metrics())
        data=empty_metrics()
        for field,value in [('missing_lines',0),('executed_lines',1)]:
            data['lines'].update({str(x):value for x in row[field]})
        for field,value in [('missing_branches',0),('executed_branches',1)]:
            data['branches'].update({':'.join(map(str,x)):value for x in row[field]})
        for name2,fn in row.get('functions',{}).items():
            if name2:data['functions'][name2]=int(bool(fn['executed_lines']))
        union(m,data)
def php_json(path,metrics):
    d=load(path)
    need(d['source']==source(),'PHP measurement source mismatch')
    for rel,item in d['files'].items():
        name=WP+rel
        p=ROOT/name
        need(canon_path(name)==name and p.is_file() and digest(p)==item['sha256'],'PHP measured bytes differ: '+name)
        m=metrics.setdefault(name,empty_metrics())
        union(m,item['metrics'])
def collect(group,raw,out,receipts=None):
    need(not out.exists(),'measurement already exists')
    metrics={}
    inputs={}
    for p in sorted(raw.glob('*')):
        if not p.is_file():continue
        if p.suffix=='.info':lcov(p,metrics)
        elif p.name=='python.json':python_json(p,metrics)
        elif p.name.startswith('php-') and p.suffix=='.json':php_json(p,metrics)
        else:continue
        inputs[p.name]=digest(p)
    need(inputs and metrics,'no measured code')
    files={x['path']:x for x in inventory()}
    filtered={p:{'sha256':files[p]['sha256'],'metrics':m} for p,m in metrics.items() if p in files}
    need(filtered,'no measurements mapped to tracked source')
    out.mkdir(parents=True)
    if receipts is not None:
        import shutil
        report=load(receipts/'report.json')
        need(report['source']==source(),'receipt source mismatch')
        logs=out/'proof-logs'
        logs.mkdir()
        if group.startswith('wordpress-'):
            for phase,row in report.get('phases',{}).items():
                name=row['log']
                need(name==phase+'.log' and canon_path(name)==name,'unsafe phase log')
                path=receipts/name
                need(path.is_file() and digest(path)==row['sha256'],'phase proof hash mismatch')
                shutil.copyfile(path,logs/name)
        else:
            for case,row in report.get('cases',{}).items():
                rec=row.get('receipt') or {}
                if not rec.get('log'):continue
                name=canon_path(rec['log'])
                need(name and name.startswith('logs/') and '/' not in name[5:],'unsafe case log')
                path=receipts/'state'/name
                need(path.is_file() and digest(path)==rec['sha256'],'case proof hash mismatch')
                shutil.copyfile(path,logs/(case+'.log'))
            for name,row in report.get('extras',{}).items():
                path=receipts/(name+'.log')
                need(path.is_file() and digest(path)==row['sha256'],'extra proof hash mismatch')
                shutil.copyfile(path,logs/('extra-'+name+'.log'))
    save(out/'measurement.json',{'source':source(),'group':group,'inputs':inputs,'files':filtered})
    print('MEASURED',group,len(filtered),'source files',len(inputs),'raw reports')
def metric_status(m):
    return {k:{'hit':sum(v.values()),'total':len(v)} for k,v in m.items()}
def required_obligations(db,files):
    from qa_chrome_extended import names as chrome_scenario_names, INTERFACES as chrome_fixture_interfaces
    for mode,checks in chrome_scenario_names().items():
        yield 'interface:'+chrome_fixture_interfaces[mode],'interface','integration',tuple(checks)

    for row in files:
        yield 'file:'+row['path'], 'inventory', row['component'], ('identity',)
        if row['kind']=='code':
            yield 'code:'+row['path'],'code',row['component'],('lines','branches','functions')
        elif row['kind']=='skill':
            yield 'skill:'+row['path'],'skill',row['component'],('instruction-contract','client-execution')
        elif row['kind']=='ui-resource':
            yield 'ui:'+row['path'],'ui',row['component'],('runtime-render','interaction-or-resource-validation')
    for key,kind,role in db.execute('SELECT key,kind,role FROM inventory ORDER BY key'):
        need(role in REQUIRED_CHECKS,'unclassified catalog role: '+str(role))
        checks=REQUIRED_CHECKS[role]
        if kind=='browser_action_shadow':checks=('owner-effect','negative','persistence-or-no-mutation','replay')
        yield 'operation:'+key,'operation',kind,checks
    for key, in db.execute('SELECT key FROM contract ORDER BY key'):
        yield 'contract-boundary:'+key,'contract-boundary','catalog-contract',('root-validator-boundaries',)
    for wf,ordinal in db.execute('SELECT workflow_id,ordinal FROM phase ORDER BY workflow_id,ordinal'):
        yield 'phase:'+wf+':'+str(ordinal),'phase','workflow',('execution','independent-oracle')
    for name in sorted(INTERFACES):
        checks={
            'chrome-runtime':('dom-effects','worker-and-sidepanel'),
            'local-native-auth':('denial-no-mutation','profile-identity-rotation','foreign-profile-no-mutation','concurrent-identity','restart'),
            'gateway-registration':('registered-and-denied','restart-persistence'),
            'gateway-code-exchange':('pkce-client-resource-denial','single-use'),
            'gateway-refresh':('rotation-retry-isolation-restart','revocation'),
            'wordpress-registration':tuple('redirect-denial-'+str(i) for i in range(5))+('ipv4-registration','ipv6-registration','approved-origin','registry-readback','cleanup'),
        }.get(name,('independent-integration-proof',))
        yield 'interface:'+name,'interface','integration',checks
def reviewed_rules():
    path=ROOT/'tools/qa-full-system-rules.json'
    data=load(path)
    need(data['schema']==1 and isinstance(data['rules'],dict),'invalid proof registry')
    need(not RULES.keys() & data['rules'].keys(),'duplicate reviewed rules')
    return RULES | data['rules']
def confirmed_rule(key,system,logdir,checks=(),wp=None):
    rule=reviewed_rules().get(key)
    if not rule:return False
    if 'proofs' in rule:
        wanted=set(checks)
        seen=set()
        for proof in rule['proofs']:
            if proof['check'] not in wanted or proof['check'] in seen:return False
            group=proof['group']
            if proof['kind']=='wordpress':
                row=(wp or {}).get('results',{}).get(group,{}).get('phases',{}).get(proof['phase'])
                if not row or row.get('exit')!=0 or row.get('failed_observations'):return False
                path=logdir/('coverage-wordpress-'+group)/'proof-logs'/row['log']
                if not path.is_file() or digest(path)!=row['sha256']:return False
                marker=proof['marker']+' '
                events=[json.loads(line[len(marker):]) for line in path.read_text(encoding='utf-8',errors='replace').splitlines() if line.startswith(marker)]
                matches=[x for x in events if all(x.get(k)==v for k,v in proof['match'].items())]
            elif proof['kind']=='system-extra':
                case=proof['case']
                row=system.get('results',{}).get(group,{}).get('extras',{}).get(case)
                if not row or row.get('exit')!=0:return False
                path=logdir/('coverage-system-'+group)/'proof-logs'/('extra-'+case+'.log')
                if not path.is_file() or digest(path)!=row['sha256']:return False
                events=[json.loads(line[len('QA_ACCEPTANCE '):]) for line in path.read_text(encoding='utf-8',errors='replace').splitlines() if line.startswith('QA_ACCEPTANCE ')]
                matches=[x for x in events if x.get('obligation')==key and x.get('check')==proof['check'] and x.get('oracle')==proof['oracle']]
            elif proof['kind']=='system':
                case=proof['case']
                row=system.get('results',{}).get(group,{}).get('cases',{}).get(case)
                if not row or row.get('status') not in ('PASS','CACHED'):return False
                rec=row.get('receipt') or {}
                if rec.get('status')!='PASS' or rec.get('skips') or rec.get('todos'):return False
                path=logdir/('coverage-system-'+group)/'proof-logs'/(case+'.log')
                if not path.is_file() or digest(path)!=rec['sha256']:return False
                events=[json.loads(line[len('QA_ACCEPTANCE '):]) for line in path.read_text(encoding='utf-8',errors='replace').splitlines() if line.startswith('QA_ACCEPTANCE ')]
                matches=[x for x in events if x.get('obligation')==key and x.get('check')==proof['check'] and x.get('oracle')==proof['oracle']]
            else:return False
            if len(matches)!=1 or matches[0].get('pass') is not True:return False
            seen.add(proof['check'])
        return seen==wanted
    case=rule['system_case']
    for group,r in system.get('results',{}).items():
        row=r.get('cases',{}).get(case)
        if not row:continue
        rec=row.get('receipt') or {}
        if row.get('status') not in ('PASS','CACHED') or rec.get('status')!='PASS' or rec.get('skips') or rec.get('todos'):return False
        path=logdir/('coverage-system-'+group)/'proof-logs'/(case+'.log')
        if not path.is_file() or digest(path)!=rec['sha256']:return False
        log=path.read_text(encoding='utf-8',errors='replace')
        return all(re.search(r'^'+re.escape(s)+r'\s+\([^\n]+\)\s+\.\.\. ok\s*$',log,re.M) for s in rule['assertions'])
    return False
def build_report(artifacts,out,*,local=False):
    import qa_inventory
    import qa_iteration
    need(not git('status','--porcelain','--','.').strip(),'audit requires clean source')
    out.mkdir(parents=True)
    files=inventory()
    filemap={r['path']:r for r in files}
    metrics={}
    errors=[]
    groups=['wordpress-'+g for g in qa_iteration.WP_GROUPS]+['system-'+g for g in qa_iteration.SYSTEM_GROUPS]
    if not local:
        for group in groups:
            p=artifacts/('coverage-'+group)/'measurement.json'
            try:
                d=load(p)
                need(d['source']==source() and d['group']==group,'measurement identity')
                need(bool(d['inputs']) and bool(d['files']),'empty measurement')
                for path,r in d['files'].items():
                    need(path in filemap and r['sha256']==filemap[path]['sha256'],'measurement bytes mismatch: '+path)
                    union(metrics.setdefault(path,empty_metrics()),r['metrics'])
            except (OSError,ValueError,KeyError,TypeError) as e:errors.append(group+': '+str(e))
    system={}
    wp={}
    if not local:
        for n in ('system','factory'):
            try:
                d=load(artifacts/(n+'-summary')/'summary.json')
                need(d['source']==source(),'stale scoped report: '+n)
                if n=='system':system=d
                else:wp=d
                if d['status']!='SCOPED_PASS' or d['groups_passed']!=d['groups_required']:
                    errors.append('incomplete scoped report: '+n)
            except (OSError,ValueError,KeyError,TypeError) as e:errors.append(n+': '+str(e))
    # Preserve each verified observation as a candidate, not an operation PASS.
    observed=defaultdict(set)
    for group,r in wp.get('results',{}).items():
        for label,phase in r['phases'].items():
            for op in phase.get('subjects',[]):observed[op].add(group+'/'+label)
    coverage_summary=defaultdict(Counter)
    for row in files:
        m=metrics.get(row['path'],empty_metrics())
        row['measurement']=metric_status(m)
        if row['kind']=='code':
            c=coverage_summary[row['component']]
            c['code_files']+=1;c['measured_files']+=bool(m['lines'])
            for k,v in row['measurement'].items():
                c[k+'_hit']+=v['hit'];c[k+'_total']+=v['total']
    write_rows(out/'files.jsonl',files)
    with tempfile.TemporaryDirectory(dir=out.parent) as temp:
        dbpath=Path(temp)/'inventory.sqlite3'
        catalog=qa_inventory.create(ROOT,dbpath)
        db=sqlite3.connect(dbpath)
        import qa_functional_plan as functional
        functional_plan=functional.write(db,out)
        compiler_proofs={}
        if not local:
            try:
                case=system['results']['workflow']['cases']['workflow-dry-run']
                rec=case['receipt']
                log=artifacts/'coverage-system-workflow'/'proof-logs'/'workflow-dry-run.log'
                need(case['status'] in ('PASS','CACHED') and rec['status']=='PASS'
                     and not rec['skips'] and not rec['todos'] and digest(log)==rec['sha256'],
                     'workflow compiler receipt mismatch')
                compiler_proofs=functional.verify_compiler_log(db,log)
            except (OSError,ValueError,KeyError,TypeError) as e:
                errors.append('workflow-compiler-identities: '+str(e))
        counts=Counter();by_component=defaultdict(Counter)
        rules=reviewed_rules()
        contract_proofs={}
        if not local:
            try:
                import qa_contract_boundaries as cb
                extra=system['results']['catalog']['extras']['contract-boundaries']
                log=artifacts/'coverage-system-catalog'/'proof-logs'/'extra-contract-boundaries.log'
                need(extra['exit']==0 and digest(log)==extra['sha256'],'contract probe receipt mismatch')
                contract_proofs=cb.verify_log(db,log)
            except (OSError,ValueError,KeyError,TypeError) as e:errors.append('contract-boundaries: '+str(e))

        try:
            def obligation_rows():
                for key,kind,component,checks in required_obligations(db,files):
                    status='MISSING';evidence={}
                    if kind=='inventory':
                        status='PASS';evidence={'sha256':filemap[key[5:]]['sha256']}
                    elif kind=='code':
                        m=metrics.get(key[5:],empty_metrics())
                        evidence=metric_status(m)
                        # Complete measured coverage is a code metric, never an effect PASS.
                        if m['lines'] and all(m[k] and all(m[k].values()) for k in ('lines','branches','functions')):
                            status='PASS'
                        elif m['lines']:status='PARTIAL'
                    elif kind=='contract-boundary' and key[len('contract-boundary:'):] in contract_proofs:
                        status='PASS';evidence={'schema_sha256':contract_proofs[key[len('contract-boundary:'):]],'scope':'root admission boundaries only; no effect proof'}
                    elif kind=='phase':
                        ident,ordinal=key[len('phase:'):].rsplit(':',1)
                        if (ident,int(ordinal)) in compiler_proofs:
                            status='PARTIAL'
                            evidence={'compiled_identity':compiler_proofs[(ident,int(ordinal))],
                                      'scope':'exact compiled phase identity only, not execution or effects'}
                    elif kind=='operation':
                        ident=key.split('|',1)[-1]
                        if ident in observed:
                            status='PARTIAL';evidence={'observed_in':sorted(observed[ident]),'scope':'existing independent observations; required checks not individually mapped'}
                    if kind!='inventory' and key in rules and confirmed_rule(key,system,artifacts,checks,wp):
                        status='PASS';evidence={'reviewed_rule':rules[key]}
                    # Unknown or absent proofs can never turn into PASS. New exact
                    # oracle mappings must identify all required checks.
                    counts[status]+=1;by_component[component][status]+=1
                    yield dict(key=key,kind=kind,component=component,required=checks,status=status,evidence=evidence)
            write_rows(out/'obligations.jsonl',obligation_rows())
        finally:db.close()
    status='PASS' if not errors and counts['MISSING']==counts['PARTIAL']==0 and not local else 'BLOCKED'
    summary={'schema':1,'source':source(),'mode':'local-inventory' if local else 'full-hosted',
             'status':status,'inventory_files':len(files),'catalog':catalog,
             'counts':dict(counts),'by_component':{k:dict(v) for k,v in by_component.items()},
             'code_coverage':{k:dict(v) for k,v in coverage_summary.items()},
             'measurement_groups_required':len(groups),'measurement_errors':errors,
             'functional_plan':functional_plan,'compiled_phase_identities':len(compiler_proofs),
             'file_sha256':digest(out/'files.jsonl'),'obligation_sha256':digest(out/'obligations.jsonl'),
             'instrumentation':{'python':'coverage.py line/branch/function when available','javascript':'Node LCOV line/branch/function',
                                'php':'Xdebug installed-plugin line coverage; branch/function only when an explicit bounded branch profile is collected',
                                'csharp':'UNMEASURED','powershell':'UNMEASURED','inno':'UNMEASURED','batch':'UNMEASURED'},
             'scope':'code measurement and per-requirement evidence, not product certification'}
    save(out/'summary.json',summary)
    print(json.dumps(summary,ensure_ascii=True,sort_keys=True),flush=True)
    if os.environ.get('GITHUB_STEP_SUMMARY'):
        with open(os.environ['GITHUB_STEP_SUMMARY'],'a',encoding='utf-8') as f:
            f.write('## Whole-system operational acceptance: '+status+'\n\n')
            f.write('This is not the scoped regression result. Missing or partial obligations block publication.\n\n')
            f.write('| Obligation state | Count |\n|---|---:|\n')
            for key in ('PASS','PARTIAL','MISSING'):f.write('| '+key+' | '+str(counts[key])+' |\n')
            f.write('\nSee full-system-coverage/files.jsonl and obligations.jsonl for exact paths and identifiers.\n')
    return int(bool(errors))
def verify(out,expected_source):
    summary=load(out/'summary.json')
    need(summary['source']==expected_source==source() and summary['mode']=='full-hosted','stale or partial audit')
    need(summary['file_sha256']==digest(out/'files.jsonl') and summary['obligation_sha256']==digest(out/'obligations.jsonl'),'audit digest mismatch')
    actual={x['path']:x for x in rows(out/'files.jsonl')}
    inventory_now=inventory()
    need(len(actual)==len(inventory_now)==summary['inventory_files'],'file inventory mismatch')
    for row in inventory_now:need(all(actual[row['path']].get(k)==v for k,v in row.items()),'file identity mismatch')
    import qa_inventory
    with tempfile.TemporaryDirectory() as temp:
        dbpath=Path(temp)/'inventory.sqlite3';qa_inventory.create(ROOT,dbpath)
        db=sqlite3.connect(dbpath)
        try:
            expected={k:(kind,component,list(checks)) for k,kind,component,checks in required_obligations(db,inventory_now)}
            import qa_functional_plan as functional
            need(functional.verify(db,out)==summary['functional_plan'],'functional plan does not match exact source')
        finally:db.close()
    counts=Counter()
    for row in rows(out/'obligations.jsonl'):
        wanted=expected.pop(row['key'],None)
        need(wanted==(row['kind'],row['component'],row['required']),'missing/duplicate/changed obligation')
        need(row['status'] in ('PASS','PARTIAL','MISSING'),'invalid obligation status')
        counts[row['status']]+=1
    need(not expected and dict(counts)==summary['counts'],'obligation inventory mismatch')
    need(summary['status']=='PASS' and not summary['measurement_errors'] and not counts['MISSING'] and not counts['PARTIAL'],'full operational coverage BLOCKED: '+str(dict(counts)))
    print('FULL_SYSTEM_ACCEPTANCE_PASS',expected_source)
def main():
    p=argparse.ArgumentParser(description=__doc__);sub=p.add_subparsers(dest='action',required=True)
    c=sub.add_parser('collect');c.add_argument('--group',required=True);c.add_argument('--raw',type=Path,required=True);c.add_argument('--out',type=Path,required=True);c.add_argument('--receipts',type=Path)
    b=sub.add_parser('audit');b.add_argument('--artifacts',type=Path,required=True);b.add_argument('--out',type=Path,required=True);b.add_argument('--local',action='store_true')
    v=sub.add_parser('verify');v.add_argument('--out',type=Path,required=True);v.add_argument('--source',required=True)
    a=p.parse_args()
    if a.action=='collect':collect(a.group,a.raw,a.out,a.receipts);return 0
    if a.action=='audit':return build_report(a.artifacts,a.out,local=a.local)
    verify(a.out,a.source);return 0
if __name__=='__main__':raise SystemExit(main())
