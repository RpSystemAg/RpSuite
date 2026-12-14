"""Independent bounded audit-status pilot. No ledger promotion."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import sqlite3
import subprocess
import sys
ROOT=Path(__file__).resolve().parents[2]/"Sorgenti"
sys.path.insert(0,str(ROOT/"tools"))
CAP="legacy.data-storage.files-manage.audit-status"
SIG="d5c8e24eb271581d39491e4c4cd27978f16c31a64f376abb44182f179953a339"
MARK="QA_STATUS_PILOT "
def need(ok,message):
    if not ok: raise ValueError(message)
def sha(b):return hashlib.sha256(b).hexdigest()
def verify_event(e,p,source,used,ids):
    need(e["op"]==p["key"] and e["source"]==source and e["phase_id"]==p["phase_id"] and e["definition_sha256"]==p["definition_sha256"] and e["scenario_signature"]==SIG,"phase identity")
    need(type(e["parent_pid"]) is int and type(e["child_pid"]) is int and e["parent_pid"]>0 and e["child_pid"]>0 and e["parent_pid"]!=e["child_pid"],"same process")
    token=sha(p["key"].encode())[:24];root=e["root"];aid=e["audit_id"]
    need(re.fullmatch(r"wp-content/qa-status-[0-9a-f-]{36}/"+token,root) and re.fullmatch(r"fs-[0-9a-f]{12}",aid) and aid not in ids and re.fullmatch(r"fs-[0-9a-f]{12}",e["unknown_id"]) and aid!=e["unknown_id"],"fixture identity")
    ids.add(aid)
    def value(name):
        b=(name+"-"+token).encode()
        return {"bytes":len(b),"sha256":sha(b)}
    expected={root+"/"+n+".txt":value(n) for n in ("first","second")}
    dirty={root+"/first.txt":value("first")}
    for k in ("parent_before","before","after"):need(e[k]==expected,k+" differs")
    for k in ("dirty","final"):need(e[k]==dirty,k+" differs")
    need(re.fullmatch(r"[a-f0-9]{64}",e["state_before"]) and e["state_before"]==e["state_after"]==e["state_final"],"status mutated state")
    stored=e["record"]
    need(stored["root"]==root and stored["baseline"]==stored["last"]==expected and re.fullmatch(r"\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d",stored["created_at"]),"persisted snapshot")
    def flow(f,wanted):
        need(f["ok"] is wanted and f["terminal"] is True and f["steps_executed"]==1 and f["status"]==("completed_verified" if wanted else "failed") and len(f["results"])==1,"flow state")
        r=f["results"][0];ident=r["execution_id"]
        need(r["ok"] is wanted and r["name"]==CAP and r["phase_id"]==p["phase_id"] and r["execution_contract_id"]==p["workflow"]+":"+p["phase_id"],"flow identity")
        need(re.fullmatch(r"flow_[0-9a-f-]{36}:"+re.escape(p["phase_id"]),ident) and ident not in used,"execution ID reuse")
        used.add(ident);return r
    row=flow(e["positive"],True);neg=flow(e["negative"],False)
    need(row["outcome"]["evidence_required"] is True and row["outcome"]["evidence_present"] is True,"evidence missing")
    gw=row["result"];native=gw["result"];data=native["result"]
    need(gw["ok"] is True and gw["terminal"] is True and gw["status"]=="completed" and gw["fast_path"] is True and gw["verification"]["ok"] is True,"gateway receipt")
    need(native["route"]=="/files-manage" and native["action"]=="audit_status" and native["provider"]=="prstudio_complete_native" and native["executed"] is True and native["mutated"] is False and native["verified"] is True and native["verification_receipt"]["ok"] is True,"native receipt")
    need(not any(n.get(k) for n in (gw,native,data) for k in ("simulation","dry_run","degraded","error","continuation_required","client_continuation")),"incomplete receipt")
    for result in (data,e["stale"]):
        need(result["audit_id"]==aid and result["root"]==root and result["created_at"]==stored["created_at"] and type(result["files"]) is int and result["files"]==2,"status not bound to last snapshot")
        c=result["_control_outcome"]
        need(c["executed"] is True and c["mutated"] is False and c["verified"] is True and c["reason"]=="file_audit_status","control outcome")
    error=neg.get("error",{}).get("code") or neg.get("result",{}).get("error",{}).get("code")
    need(error=="prstudio_file_audit_not_found" and neg["outcome"]["ok"] is False,"unknown ID not rejected")
    need(e["foreign_error"]=="prstudio_file_audit_not_found" and e["missing_error"]=="prstudio_file_audit_id_required","negative owner or missing ID")
    return {"key":p["key"],"audit_id":aid,"positive_execution_id":row["execution_id"],"negative_execution_id":neg["execution_id"]}
def main():
    import qa_factory as factory
    import qa_functional_plan as planner
    a=argparse.ArgumentParser(description=__doc__);a.add_argument("--work",type=Path,required=True);a.add_argument("--out",type=Path,required=True);args=a.parse_args()
    db=sqlite3.connect(args.work/"catalog.sqlite3")
    try:_,_,phases,_,_=planner.graph(db)
    finally:db.close()
    cohort=sorted((p for p in phases if p["kind"]=="capability" and p["name"]==CAP and p["scenario_signature"]==SIG),key=lambda p:p["key"])
    need(len(cohort)==3026 and len({p["key"] for p in cohort})==3026,"cohort drift")
    selected=[cohort[i*len(cohort)//16] for i in range(16)];source=factory.head()
    plan=args.out/"audit-status-plan.json";plan.write_text(json.dumps({"source":source,"phases":selected},sort_keys=True)+"\n")
    log=args.out/"audit-status.log"
    with log.open("xb") as f:
        cp=subprocess.run(["/usr/bin/php8.3","-d","memory_limit=768M",str(Path(__file__).with_suffix(".php")),str(args.work/"fixture/wordpress/wp-load.php"),str(plan)],stdout=f,stderr=subprocess.STDOUT,timeout=180)
    need(cp.returncode==0,"PHP status pilot failed; see audit-status.log")
    wanted={p["key"]:p for p in selected};used=set();ids=set();rows=[]
    for line in log.read_text().splitlines():
        if line.startswith(MARK):
            e=json.loads(line[len(MARK):]);p=wanted.pop(e["op"],None);need(p is not None,"duplicate or extra receipt");rows.append(verify_event(e,p,source,used,ids))
    need(not wanted and len(rows)==len(ids)==16 and len(used)==32,"incomplete pilot")
    report={"source":source,"observations":len(rows),"status":"PILOT_PASS","official_credit":0,"plan_sha256":sha(plan.read_bytes()),"log_sha256":sha(log.read_bytes()),"rows":rows}
    (args.out/"audit-status-report.json").write_text(json.dumps(report,indent=2,sort_keys=True)+"\n")
    print(json.dumps({k:v for k,v in report.items() if k!="rows"}))
if __name__=="__main__":main()
