"""Generate every declared contract's root admission boundary probes.
Only exact schema equality permits reusing a validator execution. Never calls
an operation executor or promotes an admission proof to an effect proof.
"""
import argparse
import hashlib
import json
from pathlib import Path
import sqlite3
import subprocess as sp
import sys

ROOT=Path(__file__).resolve().parents[1]

def encode(x):return json.dumps(x,ensure_ascii=True,sort_keys=True,separators=(",",":"))
def sha(x):return hashlib.sha256(encode(x).encode()).hexdigest()
def need(ok,msg):
    if not ok:raise ValueError(msg)

def plan(schema):
    need(isinstance(schema,dict) and schema.get('type')=='object' and '$ref' not in schema,'unsupported root contract')
    required=schema.get('required',[])
    need(isinstance(required,list) and all(isinstance(k,str) for k in required),'invalid required fields')
    tests=[('wrong-root','not-an-object',['$ must match allowed type'],False)]
    if required:tests.append(('required',{},['$.'+key+' is required' for key in required],False))
    elif not (set(schema)-{'type','properties','required','additionalProperties','$schema','description','title'}):
        tests.append(('empty-object',{},[],True))
    if schema.get('additionalProperties') is False:
        name='__rpsuite_qa_unknown__'
        while name in schema.get('properties',{}):name+='x'
        tests.append(('unknown-field',{name:1},['$.'+name+' is not allowed'],False))
    return tests

def contracts(db):
    for key,definition in db.execute('SELECT key,definition FROM contract ORDER BY key'):
        yield key,json.loads(definition)['input_schema']

def run(db,php):
    schemas={};members={}
    for key,schema in contracts(db):
        h=sha(schema);schemas.setdefault(h,schema);members[key]=h
    cases={};lines=[]
    for h,schema in schemas.items():
        for name,value,expected,exact in plan(schema):
            ident=h+':'+name;cases[ident]=(expected,exact)
            lines.append(encode({'id':ident,'schema':schema,'input':value}))
    result=sp.run([php,'-n',str(ROOT/'tests/integration/test-catalog-schema-boundary.php'),str(ROOT/'apps/wordpress/rpsuite-unified-control')],input='\n'.join(lines)+'\n',encoding='utf-8',capture_output=True,timeout=120)
    need(result.returncode==0 and not result.stderr,'PHP validator failed: '+result.stderr[:1000])
    observed={}
    for line in result.stdout.splitlines():
        row=json.loads(line);ident=row['id'];need(ident in cases and ident not in observed,'unknown or duplicate validator result')
        errors=row['errors'];expected,exact=cases[ident]
        need(isinstance(errors,list) and all(isinstance(x,str) for x in errors),'bad validator result')
        ok=errors==expected if exact else set(expected)<=set(errors)
        observed[ident]={'expected':expected,'actual':errors,'exact':exact,'pass':ok}
    need(set(observed)==set(cases),'missing validator cases')
    for h in sorted(schemas):
        checks={name:observed[h+':'+name] for name,*_ in plan(schemas[h])}
        print('SCHEMA_BOUNDARY '+encode({'schema':h,'checks':checks,'pass':all(x['pass'] for x in checks.values())}))
    for key,h in members.items():
        print('CONTRACT_BOUNDARY '+encode({'contract':key,'schema':h}))
    failures=sum(not x['pass'] for x in observed.values())
    print(encode({'contracts':len(members),'schemas':len(schemas),'probes':len(cases),'failed':failures,'scope':'validator root boundaries, no executor effects'}))
    return int(bool(failures))

def verify_log(db,path):
    expected={key:sha(schema) for key,schema in contracts(db)}
    plans={}
    for key,schema in contracts(db):
        plans.setdefault(expected[key],{name:(messages,exact) for name,_,messages,exact in plan(schema)})
    found={};passed=set();seen=set()
    with path.open(encoding='utf-8') as f:
        for line in f:
            if line.startswith('SCHEMA_BOUNDARY '):
                row=json.loads(line[len('SCHEMA_BOUNDARY '):]);h=row['schema']
                need(h in plans and h not in seen,'unexpected or duplicate schema evidence');seen.add(h)
                checks=row['checks'];need(set(checks)==set(plans[h]),'incomplete schema probes')
                for name,check in checks.items():
                    messages,exact=plans[h][name];actual=check['actual']
                    need(isinstance(actual,list) and all(isinstance(x,str) for x in actual),'invalid actual errors')
                    need(check['expected']==messages and check['exact'] is exact,'changed independent expectation')
                    ok=actual==messages if exact else set(messages)<=set(actual)
                    need(ok and check['pass'] is True,'schema boundary failed')
                need(row['pass'] is True,'schema not passed');passed.add(h)
            elif line.startswith('CONTRACT_BOUNDARY '):
                row=json.loads(line[len('CONTRACT_BOUNDARY '):]);key=row['contract']
                need(key in expected and key not in found and row['schema']==expected[key],'unknown, duplicate or wrong contract evidence')
                found[key]=row['schema']
    need(found==expected and passed==set(plans),'incomplete contract proof inventory')
    return found

def main():
    p=argparse.ArgumentParser(description=__doc__);p.add_argument('--database',type=Path,required=True);p.add_argument('--php',default='php');a=p.parse_args()
    db=sqlite3.connect(a.database.resolve().as_uri()+'?mode=ro',uri=True)
    try:return run(db,a.php)
    finally:db.close()
if __name__=='__main__':raise SystemExit(main())
