"""Run the real source PHP resolver against the hashed catalog; no execution."""
import argparse
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import subprocess
import sys
import qa_inventory
import qa_runner

ROOT=qa_runner.ROOT
WP=ROOT/qa_runner.WP
PHP_FIXTURE=ROOT/"tests/integration/test-qa-discovery.php"

def expected_records(workers):
    base=WP/"contract/unified-operation-index-v1"
    m=qa_inventory.read_json(base/"manifest.json")
    objects=qa_inventory.merge_shards(base,m["object_store"]["shards"])
    exact=qa_inventory.merge_shards(base,m["exact_index"]["shards"])
    expect={}
    def add(key,value):
        if key in expect:
            raise ValueError(f"duplicate expected record {key}")
        expect[key]=value
    for key in objects:
        add(("object",key),key)
    for alias,refs in exact.items():
        add(("alias_default",alias),refs[0])
        kinds={}
        for ref in refs:
            kind=ref.split("|",1)[0]
            if kind in kinds:
                add(("alias_alternate_same_kind",alias,ref),kinds[kind])
            else:
                kinds[kind]=ref
                add(("alias_kind",alias,kind),ref)
    indexed={row["id"] for row in objects.values() if row["kind"]=="capabilities"}
    for f in ("capability-registry.json","agency-capabilities.json"):
        for cap in qa_inventory.read_json(WP/"capabilities"/f)["capabilities"]:
            if cap["id"] not in indexed:
                add(("overlay",cap["id"]),cap["id"])
    for worker in range(workers):
        for alias in ("",f"unknown.qa.{worker}.fixture"):
            add(("negative",worker,alias),None)
    return expect

def validate(row,worker,expect):
    level=row["level"]
    if level=="object":
        key=(level,row["key"])
        actual=row["actual_key"]
    elif level=="alias_default":
        key=(level,row["alias"])
        actual=row["actual"]
    elif level=="alias_kind":
        key=(level,row["alias"],row["kind"])
        actual=row["actual"]
    elif level=="alias_alternate_same_kind":
        key=(level,row["alias"],row["expected"])
        actual=row["selected"]
    elif level=="overlay":
        key=(level,row["id"])
        actual=row["actual"]
    elif level=="negative":
        key=(level,worker,row["alias"])
        actual=None
    else:
        raise ValueError("unexpected evidence level")
    if key not in expect:
        raise ValueError(f"unexpected or duplicate receipt {key}")
    wanted=expect.pop(key)
    if level=="alias_alternate_same_kind":
        return level if actual==wanted and row["status"]=="NOT_SELECTED_BY_KIND_POLICY" else level+"_fail"
    if level in ("alias_default","alias_kind") and row["expected"]!=wanted:
        return level+"_fail"
    return level+("_pass" if row["ok"] is True and actual==wanted else "_fail")

def run(output,workers):
    output=output.resolve()
    if output.is_relative_to(ROOT.resolve()):
        raise ValueError("output must be outside source")
    output.mkdir(parents=True,exist_ok=False)
    head=subprocess.check_output(["git","-C",str(ROOT),"rev-parse","HEAD"],text=True).strip()
    if subprocess.check_output(["git","-C",str(ROOT),"status","--porcelain","--","."]).strip():
        raise ValueError("discovery requires a clean source revision")
    expected=expected_records(workers)
    count_expected=len(expected)
    php=os.environ.get("RPSUITE_PHP","php")
    def worker(i):
        evidence=output/f"worker-{i}.jsonl"
        log=output/f"worker-{i}.log"
        with log.open("xb") as stream:
            result=subprocess.run([php,"-n","-d","memory_limit=128M",str(PHP_FIXTURE),
                 str(WP),str(i),str(workers),str(evidence)],stdout=stream,stderr=subprocess.STDOUT,
                 env=qa_runner.fixture_env(),timeout=300)
        return {"worker":i,"exit":result.returncode,"log":log.name,"log_sha256":qa_runner.digest(log),
                "evidence":evidence.name,"sha256":qa_runner.digest(evidence) if evidence.is_file() else None}
    with ThreadPoolExecutor(max_workers=workers) as pool:
        results=list(pool.map(worker,range(workers)))
    counts=Counter()
    for result in results:
        path=output/result["evidence"]
        if path.is_file():
            with path.open(encoding="utf-8") as stream:
                for line in stream:
                    counts[validate(json.loads(line),result["worker"],expected)]+=1
    unchanged=(head==subprocess.check_output(["git","-C",str(ROOT),"rev-parse","HEAD"],text=True).strip()
               and not subprocess.check_output(["git","-C",str(ROOT),"status","--porcelain","--","."]).strip())
    ok=not expected and unchanged and not any(x["exit"] for x in results) and not any(k.endswith("_fail") for k in counts)
    report={"scope":"actual PHP source resolver; no executor invocation","head":head,
            "expected_receipts":count_expected,"missing_receipts":len(expected),"counts":dict(counts),
            "workers":results,"source_unchanged":unchanged,"status":"PASS" if ok else "FAIL"}
    with (output/"report.json").open("x",encoding="utf-8") as f:json.dump(report,f,indent=2,sort_keys=True)
    print(json.dumps(report,sort_keys=True))
    return 0 if ok else 1

if __name__=="__main__":
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument("--output",required=True,type=Path)
    p.add_argument("--workers",type=int,choices=range(1,5),default=4)
    args=p.parse_args()
    raise SystemExit(run(args.output,args.workers))
