"""Independent paired-process receipt verifier; pilot only, never promotes ledger."""
import argparse
import hashlib
import json
from pathlib import Path
import re

CAP="legacy.data-storage.files-manage.audit-verify"
SIG="b0ac57c12c5b00c6e3b78dcf024f16b29060480afcbdcb51070a4d1692355d35"
MARK="QA_AUDIT_PAIR "

def need(ok,message):
    if not ok:
        raise ValueError(message)

def sha(b):
    return hashlib.sha256(b).hexdigest()

def verify_event(e,p,source,used,ids):
    need(e["op"]==p["key"] and e["source"]==source and e["phase_id"]==p["phase_id"] and e["capability"]==CAP and e["scenario_signature"]==SIG and e["definition_sha256"]==p["definition_sha256"],"phase identity")
    need(type(e["parent_pid"]) is int and type(e["child_pid"]) is int and e["parent_pid"]>0 and e["child_pid"]>0 and e["parent_pid"]!=e["child_pid"],"same process")
    token=sha(p["key"].encode())[:24]
    root=e["root"]
    need(re.fullmatch(r"wp-content/qa-audit-pair-[0-9a-f-]{36}/"+token,root) is not None,"fixture path")
    def record(text):
        b=text.encode()
        return {"bytes":len(b),"sha256":sha(b)}
    before={root+"/"+n+".txt":record(v+token) for n,v in (("stable","stable-"),("changed","before-"),("removed","removed-"))}
    after={root+"/"+n+".txt":record(v+token) for n,v in (("stable","stable-"),("changed","after-"),("added","added-"))}
    for k in ("parent_before","child_before","clean_after","negative_after"):
        need(e[k]==before,k+" differs")
    for k in ("dirty_before","dirty_after"):
        need(e[k]==after,k+" differs")
    need(re.fullmatch(r"[a-f0-9]{64}",e["state_before"]) and e["state_before"]==e["state_after"],"read changed active state")
    aid=e["audit_id"]
    need(re.fullmatch(r"fs-[a-f0-9]{12}",aid) and aid not in ids and aid!=e["unknown_id"] and re.fullmatch(r"fs-[a-f0-9]{12}",e["unknown_id"]),"audit ID")
    ids.add(aid)
    start=e["start"];ctrl=start["_control_outcome"]
    need(start["audit_id"]==aid and start["root"]==root and start["files"]==3 and ctrl["executed"] is True and ctrl["mutated"] is True and ctrl["verified"] is True,"start receipt")
    def flow(f,wanted):
        need(f["ok"] is wanted and f["terminal"] is True and f["steps_executed"]==1 and f["status"]==("completed_verified" if wanted else "failed") and len(f["results"])==1,"flow state")
        r=f["results"][0]
        need(r["ok"] is wanted and r["name"]==CAP and r["phase_id"]==p["phase_id"] and r["execution_contract_id"]==p["workflow"]+":"+p["phase_id"],"flow identity")
        ident=r["execution_id"]
        need(re.fullmatch(r"flow_[0-9a-f-]{36}:"+re.escape(p["phase_id"]),ident) and ident not in used,"execution ID reuse")
        used.add(ident)
        return r
    row=flow(e["positive"],True);neg=flow(e["negative"],False)
    need(row["outcome"]["evidence_required"] is True and row["outcome"]["evidence_present"] is True,"phase evidence")
    gw=row["result"];native=gw["result"];data=native["result"]
    need(gw["ok"] is True and gw["terminal"] is True and gw["status"]=="completed" and gw["fast_path"] is True and gw["verification"]["ok"] is True,"gateway receipt")
    need(native["route"]=="/files-manage" and native["action"]=="audit_verify" and native["provider"]=="prstudio_complete_native" and native["executed"] is True and native["mutated"] is False and native["verified"] is True and native["verification_receipt"]["ok"] is True,"native receipt")
    need(not any(n.get(k) for n in (gw,native,data) for k in ("simulation","dry_run","degraded","error","continuation_required","client_continuation")),"incomplete receipt")
    need(data["audit_id"]==aid and data["verified"] is True and all(data[k]==[] for k in ("added","removed","changed")),"clean oracle")
    error=neg.get("error",{}).get("code") or neg.get("result",{}).get("error",{}).get("code")
    need(error=="prstudio_file_audit_not_found" and neg["outcome"]["ok"] is False,"unknown ID not rejected")
    need(e["foreign_error"]=="prstudio_file_audit_not_found" and e["missing_error"]=="prstudio_file_audit_id_required","negative owner or missing ID")
    dirty=e["dirty"];path=root+"/changed.txt"
    need(dirty["audit_id"]==aid and dirty["verified"] is False and dirty["added"]=={root+"/added.txt":after[root+"/added.txt"]} and dirty["removed"]=={root+"/removed.txt":before[root+"/removed.txt"]} and dirty["changed"]=={path:{"before":before[path],"after":after[path]}},"dirty diff oracle")
    for d in (data,dirty):
        c=d["_control_outcome"]
        need(c["executed"] is True and c["mutated"] is False and c["verified"] is True and c["reason"]=="file_audit_verify","control outcome")
    return {"key":p["key"],"audit_id":aid,"positive_execution_id":row["execution_id"],"negative_execution_id":neg["execution_id"],"definition_sha256":p["definition_sha256"],"scenario_signature":SIG}

def verify(plan,log):
    phases=[p for p in plan["phases"] if p["name"]==CAP and p["scenario_signature"]==SIG]
    wanted={p["key"]:p for p in phases}
    need(len(wanted)==len(phases) and 1<=len(wanted)<=32,"pilot inventory")
    found=[];used=set();ids=set()
    for line in log.splitlines():
        if line.startswith(MARK):
            e=json.loads(line[len(MARK):])
            p=wanted.pop(e["op"],None)
            need(p is not None,"extra or duplicate phase")
            found.append(verify_event(e,p,plan["source"],used,ids))
    need(not wanted and len(used)==2*len(found) and len(ids)==len(found),"incomplete pilot")
    return found

def main():
    a=argparse.ArgumentParser(description=__doc__)
    a.add_argument("--plan",type=Path,required=True);a.add_argument("--log",type=Path,required=True);a.add_argument("--out",type=Path,required=True)
    args=a.parse_args()
    plan=json.loads(args.plan.read_text())
    rows=verify(plan,args.log.read_text())
    report={"source":plan["source"],"status":"PILOT_PASS","observations":len(rows),"plan_sha256":sha(args.plan.read_bytes()),"log_sha256":sha(args.log.read_bytes()),"official_credit":0,"rows":rows}
    args.out.write_text(json.dumps(report,indent=2,sort_keys=True)+"\n")
    print(json.dumps({k:v for k,v in report.items() if k!="rows"}))

if __name__=="__main__":
    main()
