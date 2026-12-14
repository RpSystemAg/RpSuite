"""Read-only, fail-closed QA progress and exact phase work queues.
Never creates PASS evidence. The official QA gate is not modified."""
import argparse
from collections import Counter, defaultdict
from datetime import datetime, timedelta, timezone
import hashlib
import json
from pathlib import Path
import subprocess
import tempfile
from zipfile import ZipFile
import mission_cohort

BASE_RUN=49153601494
BASE_ARTIFACT=16692857777
BASE_SHA="2fe8b6bad78762291e677bbf77a52e9be46c60e3"
BASE_DIGEST="330c25ebdc4f6a2c447be30f830acf7c53ac35f8f5c4125aa114023a3adde522"
BASE_TOTAL=84707
BASE_PASS=17575
TARGET=(BASE_TOTAL*5+99)//100
STATES={"PASS","PARTIAL","MISSING"}
FILES={"summary.json","obligations.jsonl","files.jsonl","functional-plan.jsonl","functional-plan-summary.json"}

def need(ok,message):
    if not ok: raise ValueError(message)

def sha(b): return hashlib.sha256(b).hexdigest()

def unique_rows(raw):
    result={}
    for line in raw.splitlines():
        row=json.loads(line)
        key=row["key"]
        need(isinstance(key,str) and key and key not in result,"duplicate/invalid key")
        result[key]=row
    return result

def load(path, source, digest):
    need(sha(path.read_bytes())==digest,"artifact archive digest mismatch")
    with ZipFile(path) as z:
        names=z.namelist()
        need(len(names)==len(FILES) and set(names)==FILES,"unexpected archive inventory")
        need(sum(i.file_size for i in z.infolist())<250_000_000,"artifact expansion limit")
        b={n:z.read(n) for n in FILES}
    s=json.loads(b["summary.json"])
    need(s["source"]==source and s["mode"]=="full-hosted","source or measurement mode mismatch")
    need(not s["measurement_errors"],"measurement errors")
    need(sha(b["obligations.jsonl"])==s["obligation_sha256"],"obligation digest mismatch")
    need(sha(b["files.jsonl"])==s["file_sha256"],"file digest mismatch")
    p=json.loads(b["functional-plan-summary.json"])
    need(p==s["functional_plan"] and sha(b["functional-plan.jsonl"])==p["sha256"],"plan digest mismatch")
    rows=unique_rows(b["obligations.jsonl"])
    plan=unique_rows(b["functional-plan.jsonl"])
    counts=Counter()
    groups=defaultdict(Counter)
    for k,row in rows.items():
        state=row["status"]
        need(state in STATES and isinstance(row["required"],list) and row["required"],"invalid obligation")
        need(state!="PASS" or bool(row["evidence"]),"PASS without evidence")
        if state=="PASS" and row["kind"] in {"phase","operation"}:
            need("reviewed_rule" in row["evidence"],"functional PASS lacks official reviewed evidence")
        counts[state]+=1
        groups[row["component"]][state]+=1
    need(dict(counts)==s["counts"] and {k:dict(v) for k,v in groups.items()}==s["by_component"],"ledger/summary count mismatch")
    need(s["status"]==("PASS" if counts["PASS"]==len(rows) else "BLOCKED"),"inconsistent gate status")
    need(set(plan)=={k for k,v in rows.items() if v["kind"] in {"phase","operation"}},"plan/obligation identity mismatch")
    return {"summary":s,"rows":rows,"plan":plan,"archive_sha256":digest}

def same(a,b,key):
    if key not in a["rows"] or key not in b["rows"]:return False
    x,y=a["rows"][key],b["rows"][key]
    if any(x[n]!=y[n] for n in ("kind","component","required")):return False
    if key in a["plan"] or key in b["plan"]:
        return a["plan"].get(key)==b["plan"].get(key)
    return True

def compare(base,old,new):
    added=set(new["rows"])-set(base["rows"])
    removed=set(base["rows"])-set(new["rows"])
    changed=set()
    gains=[]
    losses=[]
    functional=[]
    for key in base["rows"]:
        a=old["rows"].get(key,{})
        b=new["rows"].get(key,{})
        if not same(base,new,key) or not same(base,old,key):
            changed.add(key)
            if a.get("status")=="PASS" and (b.get("status")!="PASS" or not same(old,new,key)):losses.append(key)
            continue
        if a["status"]!="PASS" and b["status"]=="PASS":
            gains.append(key)
            if b["kind"] in {"phase","operation"}:functional.append(key)
        elif a["status"]=="PASS" and b["status"]!="PASS":losses.append(key)
    return {"new_pass":len(gains),"functional_new_pass":len(functional),"lost_pass":len(losses),
            "net_pass":len(gains)-len(losses),"net_functional":len(functional)-len(losses),
            "new_keys":len(added),"removed_keys":len(removed),"changed_or_uncomparable_keys":len(changed),
            "promoted_ids":gains,"regressed_ids":losses}

def work_queue(bundle):
    groups=defaultdict(list)
    for key,p in bundle["plan"].items():
        if bundle["rows"][key]["status"]!="PASS" and key.startswith("phase:"):
            groups[(p["target"],p["scenario_signature"])].append(p)
    targets=Counter()
    for (target,_),rows in groups.items():targets[target]+=len(rows)
    priority={k:i for i,(k,_) in enumerate(sorted(targets.items(),key=lambda x:(-x[1],x[0])))}
    batches=[]
    for (target,sig),rows in sorted(groups.items(),key=lambda x:(priority[x[0][0]],-len(x[1]),x[0])):
        rows.sort(key=lambda x:x["key"])
        for i in range(0,len(rows),256):
            subset=rows[i:i+256]
            batches.append({"target":target,"scenario_signature":sig,
              "batch_id":sha(json.dumps([p["key"] for p in subset],separators=(",",":")).encode()),
              "candidates":subset,"required":["execution","independent-oracle"],
              "status":"UNEXECUTED","scope":"grouping for scheduling only; each phase must execute"})
    keys=[p["key"] for b in batches for p in b["candidates"]]
    need(len(keys)==len(set(keys))==sum(targets.values()),"invalid work queue")
    return batches,dict(targets.most_common())

def write_report(base,old,new,out,metadata):
    need(len(base["rows"])==BASE_TOTAL and base["summary"]["counts"]["PASS"]==BASE_PASS,"baseline differs")
    cumulative=compare(base,base,new)
    rolling=compare(base,old,new) if old else None
    batches,targets=work_queue(new)
    current=new["summary"]["counts"]
    total=sum(current.values())
    old_time=parse(metadata["previous_at"]) if metadata.get("previous_at") else None
    latest_time=parse(metadata["latest_at"])
    now=parse(metadata["observed_at"])
    age=(now-latest_time).total_seconds()/60
    interval=(latest_time-old_time).total_seconds()/60 if old_time else None
    # A wider observation interval cannot prove a 30-minute rate.
    window_valid=bool(rolling and interval is not None and 0<interval<=30 and 0<=age<=30)
    goal=("MET" if rolling["net_functional"]>=TARGET else "MISSED") if window_valid else "UNMEASURED_30M"
    report={"baseline_total":BASE_TOTAL,"baseline_pass":BASE_PASS,"target_new_pass":TARGET,
      "current_total":total,"current_counts":current,"current_percent":round(100*current["PASS"]/total,6),
      "fixed_cohort_net_pass":cumulative["net_pass"],
      "fixed_cohort_percent":round(100*(BASE_PASS+cumulative["net_pass"])/BASE_TOTAL,6),
      "cumulative":cumulative,"rolling":rolling,"window_minutes":interval,"latest_evidence_age_minutes":age,
      "goal":goal,"metadata":metadata,"source":new["summary"]["source"],"gate":new["summary"]["status"],
      "pending_phases":sum(targets.values()),"target_counts":targets,"batches":len(batches),
      "scope":"verified ledger integrity; no new effect proof generated or accepted by this controller"}
    out.mkdir(parents=True,exist_ok=False)
    (out/"progress.json").write_text(json.dumps(report,indent=2,sort_keys=True)+"\n")
    with (out/"batches.jsonl").open("w") as f:
        for batch in batches:f.write(json.dumps(batch,separators=(",",":"),sort_keys=True)+"\n")
    lines=["# RpSuite QA progress control",
      "Source: "+report["source"],"Gate: "+report["gate"],
      f"PASS {current['PASS']}/{total} ({report['current_percent']:.4f}%)",
      f"Fixed baseline: {BASE_PASS}/{BASE_TOTAL}; net comparable PASS {cumulative['net_pass']:+d}",
      f"30-minute target: +{TARGET} net functional PASS; result: {goal}",
      f"Evidence age: {age:.1f} minutes; observation interval: {interval}",
      "Latest branch head: "+metadata.get("head","unknown"),
      "Rolling net functional PASS: "+(str(rolling["net_functional"]) if rolling else "not measured"),
      "## Pending phase targets (work, not acceptance)"]
    lines.extend(f"- {k}: {v}" for k,v in list(targets.items())[:12])
    (out/"summary.md").write_text("\n\n".join(lines)+"\n")
    print("\n".join(lines))

def parse(s):return datetime.fromisoformat(s.replace("Z","+00:00"))

def api(path):
    return json.loads(subprocess.check_output(["gh","api",path],timeout=45))

def bundle(repo, artifact, run, path):
    need(not artifact["expired"] and artifact["name"]=="full-system-coverage","missing/expired full ledger")
    need(artifact["workflow_run"]["head_sha"]==run["head_sha"] and artifact["workflow_run"]["id"]==run["id"],"artifact/run binding mismatch")
    d=artifact["digest"]
    need(d.startswith("sha256:") and len(d)==71,"artifact digest missing")
    with path.open("xb") as f:
        subprocess.run(["gh","api",f"repos/{repo}/actions/artifacts/{artifact['id']}/zip"],stdout=f,check=True,timeout=120)
    return load(path,run["head_sha"],d[7:])

def github(repo,out):
    need(repo=="RpSystemAg/RpSuite","unexpected repository")
    now=datetime.now(timezone.utc)
    head=api(f"repos/{repo}/branches/RpConnectorSystem")["commit"]["sha"]
    runs=api(f"repos/{repo}/actions/workflows/qa-factory.yml/runs?branch=RpConnectorSystem&status=success&per_page=100")["workflow_runs"]
    candidates=[]
    # Only complete successful factory runs with a full hosted audit artifact.
    for run in runs:
        arts=api(f"repos/{repo}/actions/runs/{run['id']}/artifacts?per_page=100")["artifacts"]
        matches=[a for a in arts if a["name"]=="full-system-coverage" and not a["expired"]]
        need(len(matches)<=1,"duplicate full ledger artifact")
        if matches:candidates.append((parse(matches[0]["created_at"]),run,matches[0]))
        if len(candidates)>=2 and any(t<=now-timedelta(minutes=30) for t,_,_ in candidates):break
    need(candidates,"no completed full ledger")
    candidates.sort(key=lambda x:x[0],reverse=True)
    latest=candidates[0]
    prior=next((x for x in candidates if x[0]<=now-timedelta(minutes=30) and x[0]<latest[0]),None)
    base_run=api(f"repos/{repo}/actions/runs/{BASE_RUN}")
    base_art=api(f"repos/{repo}/actions/artifacts/{BASE_ARTIFACT}")
    need(base_run["head_sha"]==BASE_SHA and base_run["conclusion"]=="success" and base_art["digest"]=="sha256:"+BASE_DIGEST,"baseline metadata changed")
    mission_run=api(f"repos/{repo}/actions/runs/{mission_cohort.MISSION_RUN}")
    mission_art=api(f"repos/{repo}/actions/artifacts/{mission_cohort.MISSION_ARTIFACT}")
    need(mission_run["head_sha"]==mission_cohort.MISSION_SOURCE and mission_run["conclusion"]=="success" and mission_art["digest"]=="sha256:"+mission_cohort.MISSION_DIGEST,"frozen mission metadata changed")
    with tempfile.TemporaryDirectory() as td:
        tmp=Path(td)
        b=bundle(repo,base_art,base_run,tmp/"baseline.zip")
        n=bundle(repo,latest[2],latest[1],tmp/"latest.zip")
        o=bundle(repo,prior[2],prior[1],tmp/"previous.zip") if prior else None
        m=bundle(repo,mission_art,mission_run,tmp/"mission-baseline.zip")
        mission=mission_cohort.report(m,n,compare)
        write_report(b,o,n,out,{"observed_at":now.isoformat(),"latest_at":latest[0].isoformat(),"latest_run":latest[1]["id"],
            "latest_artifact":latest[2]["id"],"latest_sha256":n["archive_sha256"],"head":head,
            "previous_at":prior[0].isoformat() if prior else None,"previous_run":prior[1]["id"] if prior else None})
        (out/"mission.json").write_text(json.dumps(mission,indent=2,sort_keys=True)+"\n")
        with (out/"summary.md").open("a") as summary:
            summary.write("\n## Frozen mission (22,907 / 84,714 baseline)\n\n")
            summary.write(f"Net functional: {mission['cohort_functional_net']:+d}; remaining: {mission['remaining']}; {mission['mission']}\n")

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo",required=True)
    parser.add_argument("--out",type=Path,required=True)
    a=parser.parse_args()
    github(a.repo,a.out)

if __name__=="__main__":main()
