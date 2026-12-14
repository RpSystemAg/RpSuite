"""Run a bounded real WordPress phase pilot, never promote official PASS."""
import argparse
import hashlib
import json
from pathlib import Path
import sqlite3
import subprocess
import sys
import time

ROOT=Path(__file__).resolve().parents[2]/"Sorgenti"
sys.path.insert(0,str(ROOT/"tools"))
import qa_factory as factory
import qa_inventory
import qa_functional_plan as planner

CAPS={
    "legacy.content-seo.global-search.search-files",
    "legacy.data-storage.files-manage.read",
    "legacy.data-storage.files-manage.audit-verify",
}

def main():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument("--out",type=Path,required=True)
    p.add_argument("--work",type=Path,required=True)
    p.add_argument("--php",default="/usr/bin/php8.3")
    p.add_argument("--per-family",type=int,default=16)
    a=p.parse_args()
    if not 1<=a.per_family<=256:raise ValueError("bounded pilot size required")
    a.out.mkdir(parents=True,exist_ok=False)
    a.work.mkdir(parents=True,exist_ok=False)
    inputs=a.work/"inputs"
    factory.prepare(inputs)
    receipt=factory.verified_inputs(inputs)
    dbpath=a.work/"catalog.sqlite3"
    qa_inventory.create(ROOT,dbpath)
    db=sqlite3.connect(dbpath)
    try:_,_,phases,_,_=planner.graph(db)
    finally:db.close()
    selected=[]
    for cap in sorted(CAPS):
        matches=sorted((p for p in phases if p["kind"]=="capability" and p["name"]==cap),key=lambda p:p["key"])
        if len(matches)<a.per_family:raise ValueError("insufficient phase inventory")
        # Spread the sample through the family, not just its first IDs.
        selected.extend(matches[i*len(matches)//a.per_family] for i in range(a.per_family))
    plan=a.out/"pilot-plan.json"
    plan.write_text(json.dumps({"source":factory.head(),"phases":selected},sort_keys=True)+"\n")
    fixture=a.work/"fixture"
    fixture.mkdir()
    wp=factory.wp_setup(inputs,fixture)
    for script in ("bootstrap.php","guard.php"):
        subprocess.run([a.php,str(fixture/script)],check=True,timeout=120)
    log=a.out/"pilot.log"
    started=time.monotonic()
    with log.open("xb") as f:
        cp=subprocess.run([a.php,"-d","memory_limit=768M",str(Path(__file__).with_name("phase_pilot.php")),
            str(wp/"wp-load.php"),str(plan)],stdout=f,stderr=subprocess.STDOUT,timeout=600)
    expected={p["key"]:p for p in selected}
    found={}
    for line in log.read_text(encoding="utf-8").splitlines():
        if not line.startswith("QA_PHASE_PILOT "):continue
        row=json.loads(line[len("QA_PHASE_PILOT "):])
        key=row["key"]
        if key not in expected or key in found:raise ValueError("unexpected/duplicate receipt")
        if row["definition_sha256"]!=expected[key]["definition_sha256"]:
            raise ValueError("phase definition mismatch")
        if row["phase_id"]!=expected[key]["phase_id"] or row["capability"]!=expected[key]["name"]:
            raise ValueError("phase identity mismatch")
        if row["capability"]=="legacy.data-storage.files-manage.audit-verify" and (
            row.get("audit_binding_ok") is not True or not row.get("audit_id")
        ):
            raise ValueError("audit ID was not propagated from audit-start")
        found[key]=row
    if set(found)!=set(expected):raise ValueError("incomplete pilot receipts")
    ok=[v for v in found.values() if v["execution_ok"] and v["independent_oracle_ok"] and v["no_file_mutation"]]
    package=receipt["inputs"]["rpsuite"]
    receipt_bytes=(inputs/"inputs.json").read_bytes()
    (a.out/"input-receipt.json").write_bytes(receipt_bytes)
    report={"source":factory.head(),"package_source_sha":package["source"],
       "package_sha256":package["sha256"],"package_path":package["path"],
       "input_receipt_sha256":hashlib.sha256(receipt_bytes).hexdigest(),
       "plan_sha256":hashlib.sha256(plan.read_bytes()).hexdigest(),"log_sha256":hashlib.sha256(log.read_bytes()).hexdigest(),
       "selected":len(selected),"successful_phase_observations":len(ok),"failed":len(selected)-len(ok),
       "seconds":round(time.monotonic()-started,3),"status":"PILOT_PASS" if len(ok)==len(selected) and cp.returncode==0 else "PILOT_BLOCKED",
       "scope":"installed exact tracked canonical package in real isolated WordPress; actual compiled phase and flow executor; audit ID bound from a prior same-flow result, no full workflow, no official acceptance",
       "observations":list(found.values())}
    (a.out/"pilot-report.json").write_text(json.dumps(report,indent=2,sort_keys=True)+"\n")
    print(json.dumps({k:v for k,v in report.items() if k!="observations"}))
    return int(report["status"]!="PILOT_PASS")
if __name__=="__main__":raise SystemExit(main())
