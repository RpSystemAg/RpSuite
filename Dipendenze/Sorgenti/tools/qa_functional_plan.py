"""Exact catalogue-to-model work graph and individually verified compiler evidence.

A shared target is a scheduling key, NEVER an equivalence or effect proof.
Every operation/phase remains an independent acceptance obligation. The
planner never executes arbitrary catalogue examples (external effects).
"""
import collections
import hashlib
import json
from pathlib import Path

def encode(row):
    return json.dumps(row,ensure_ascii=True,sort_keys=True,separators=(',',':'))

def sha(row):
    return hashlib.sha256(encode(row).encode()).hexdigest()

def require(ok,message):
    if not ok:raise ValueError(message)

def graph(db):
    operations={}
    for key,kind,role,ref,definition in db.execute(
            'SELECT key,kind,role,contract_ref,definition FROM inventory ORDER BY key'):
        item=json.loads(definition)
        contract=None
        if ref:
            row=db.execute('SELECT definition FROM contract WHERE key=?',(ref,)).fetchone()
            require(row is not None,'missing contract '+key)
            contract=sha(json.loads(row[0]))
        operations[key]={'key':'operation:'+key,'kind':kind,'role':role,
                         'definition_sha256':sha(item),'contract_sha256':contract,
                         'runtime_chain':item.get('execution_chain',[]),
                         'executor':item.get('executor',item.get('owner_runtime')),
                         'id':item['id'],'target':None}
    workflows={}
    for ident,raw in db.execute('SELECT id,definition FROM workflow ORDER BY id'):
        row=json.loads(raw)
        workflows[ident]={'input_sha256':sha(row.get('input_schema',{})),
                          'definition_sha256':sha(row),'mode':row.get('execution_mode'),
                          'phases':len(row['phases'])}
        require('workflows|'+ident in operations,'missing workflow '+ident)
        for key in ('workflows|'+ident,'commands|'+ident):
            if key in operations:operations[key]['target']='workflow:'+ident
    for key,row in operations.items():
        if row['target'] is None:
            # Do not infer aliases from spelling. This is an exact scheduling
            # target and the model must still exercise the declared entry point.
            row['target']=key
    targets=collections.Counter()
    signatures=collections.Counter()
    phases=[]
    for ident,ordinal,raw in db.execute('SELECT workflow_id,ordinal,definition FROM phase ORDER BY workflow_id,ordinal'):
        p=json.loads(raw)
        kind=p['executor_kind'];name=p[kind]
        require(kind in ('capability','tool') and isinstance(name,str) and name,
                'unknown phase destination '+ident)
        dest=('capabilities|' if kind=='capability' else 'mcp_tools_wordpress|')+name
        require(dest in operations,'unbound phase target '+dest)
        require(ident in workflows and 0<=ordinal<workflows[ident]['phases'],'invalid phase ordinal')
        # Preserve *all* execution metadata. Only identifiers and prose are
        # omitted from the grouping hash; the full definition is also hashed.
        semantic={k:v for k,v in p.items() if k not in ('id','phase_id','purpose')}
        signature=sha({'phase':semantic,'input':workflows[ident]['input_sha256'],
                       'contract':operations[dest]['contract_sha256']})
        target=kind+':'+name
        targets[target]+=1;signatures[signature]+=1
        phases.append({'key':'phase:'+ident+':'+str(ordinal),'workflow':ident,
                       'ordinal':ordinal,'phase_id':p['id'],'kind':kind,'name':name,
                       'target':target,'operation':'operation:'+dest,
                       'definition_sha256':sha(p),'scenario_signature':signature})
    require(sum(x['phases'] for x in workflows.values())==len(phases),'phase inventory mismatch')
    return operations,workflows,phases,targets,signatures

def plan(db):
    ops,wfs,phases,targets,signatures=graph(db)
    rows=[ops[k] for k in sorted(ops)]+phases
    keys=[x['key'] for x in rows]
    require(len(keys)==len(set(keys)),'duplicate functional plan key')
    summary={'operations':len(ops),'workflows':len(wfs),'phases':len(phases),
             'phase_targets':len(targets),'distinct_phase_signatures':len(signatures),
             'target_counts':dict(sorted(targets.items())),
             'workflow_modes':dict(collections.Counter(x['mode'] for x in wfs.values())),
             'operation_kinds':dict(collections.Counter(x['kind'] for x in ops.values())),
             'scope':'exact work graph; no effect or acceptance inferred'}
    return rows,summary

def write(db,out):
    rows,summary=plan(db)
    path=out/'functional-plan.jsonl'
    with path.open('x',encoding='utf-8',newline='\n') as f:
        for row in rows:f.write(encode(row)+'\n')
    summary['sha256']=hashlib.sha256(path.read_bytes()).hexdigest()
    with (out/'functional-plan-summary.json').open('x',encoding='utf-8',newline='\n') as f:
        f.write(encode(summary)+'\n')
    return summary

def verify(db,out):
    expected,summary=plan(db)
    path=out/'functional-plan.jsonl'
    with path.open(encoding='utf-8') as f:
        for row in expected:
            line=f.readline()
            require(bool(line) and json.loads(line)==row,'changed or missing plan entry '+row['key'])
        require(not f.readline(),'unexpected extra plan entry')
    summary['sha256']=hashlib.sha256(path.read_bytes()).hexdigest()
    require(json.loads((out/'functional-plan-summary.json').read_text(encoding='utf-8'))==summary,
            'functional plan summary mismatch')
    return summary

def verify_compiler_log(db,path):
    # The independent expected identities come from the hashed inventory,
    # not from the compiler under test. Each dry-run result is individually bound.
    expected={}
    for ident,ordinal,raw in db.execute('SELECT workflow_id,ordinal,definition FROM phase'):
        p=json.loads(raw)
        expected[(ident,ordinal)]={'workflow':ident,'ordinal':ordinal,
                                  'phase_id':p['id'],'kind':p['executor_kind'],
                                  'name':p[p['executor_kind']]}
    seen={}
    with path.open(encoding='utf-8') as f:
        for line in f:
            if not line.startswith('QA_PHASE_COMPILED '):continue
            row=json.loads(line[len('QA_PHASE_COMPILED '):])
            key=(row['workflow'],row['ordinal'])
            require(key in expected and key not in seen,'unexpected/duplicate compiler phase')
            require(row==expected[key],'phase compiler identity mismatch '+str(key))
            seen[key]=row
    require(seen==expected,'incomplete compiler phase proof inventory')
    return seen
