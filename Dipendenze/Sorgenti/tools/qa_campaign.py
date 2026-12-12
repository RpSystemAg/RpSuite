"""Resumable scenario campaigns with scoped evidence, not product certification."""
from collections import Counter
import argparse
from datetime import datetime, timezone
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import qa_inventory
import qa_runner

ROOT=qa_runner.ROOT
SCENARIOS={
    "write-read":{"subjects":["local_core_commands|local.fs.write","local_core_commands|local.fs.hash"],
                  "level":"effect_and_database_reopen","oracle":"independent file bytes and SHA256",
                  "required":["write_sha256","reopened","hash_matches"]},
    "stale-write":{"subjects":["local_core_commands|local.fs.write"],"level":"negative_precondition",
                   "oracle":"denial and unchanged file bytes","required":["denied","unchanged_sha256"]},
    "outside-root":{"subjects":["local_core_commands|local.fs.write"],"level":"negative_path_policy",
                    "oracle":"denial and unchanged outside fixture","required":["denied","unchanged_sha256"]},
    "append-recovery":{"subjects":[],"operation":"local.fs.append","level":"ack_loss_and_database_reopen",
                       "oracle":"same task ID, one append, completion after reopen",
                       "required":["ack_loss","reopened_database","one_effect","sha256"]},
}
# Expected synthetic effects are independent of worker return values.
EXPECTED_DIGESTS={
    "write-read":{"write_sha256":hashlib.sha256(b"new content").hexdigest()},
    "stale-write":{"unchanged_sha256":hashlib.sha256(b"before").hexdigest()},
    "outside-root":{"unchanged_sha256":hashlib.sha256(b"protected").hexdigest()},
    "append-recovery":{"sha256":hashlib.sha256(b"before!").hexdigest()},
}
PREFIX="reliability-"
MARKER="RPSUITE_QA_PROOF "

def cases():
    return [qa_runner.Case(PREFIX+name,"distribution",
            (sys.executable,"-B","tests/integration/test_reliability_scenarios.py",name),60)
            for name in SCENARIOS]

def evidence(state,row):
    name=row["case"].removeprefix(PREFIX)
    spec=SCENARIOS[name]
    result={"scenario":name,**spec,"status":row["status"],"evidence_scope":"isolated_windows_agent_worker",
            "receipt":row.get("receipt"),"fingerprint":row["fingerprint"],"runner_status":row["status"]}
    if row["status"] not in ("PASS","CACHED"):
        return result
    receipt=row.get("receipt")
    if not qa_runner.reusable(state,receipt):
        result["status"]="INVALID_RECEIPT"
        return result
    try:
        log=qa_runner.receipt_log(state,receipt["log"])
        markers=[line[len(MARKER):] for line in log.read_text(encoding="utf-8").splitlines() if line.startswith(MARKER)]
        if len(markers)!=1:
            raise ValueError("one proof required")
        proof=json.loads(markers[0])
        if proof["scenario"]!=name or proof["scope"]!=result["evidence_scope"]:
            raise ValueError("proof identity")
        if set(proof["observations"])!=set(spec["required"]):
            raise ValueError("proof fields")
        for key,value in proof["observations"].items():
            if key.endswith("sha256"):
                if not isinstance(value,str) or len(value)!=64 or any(c not in "0123456789abcdef" for c in value):
                    raise ValueError("digest")
                if value!=EXPECTED_DIGESTS[name].get(key):
                    raise ValueError("digest differs from independent expected fixture")
            elif value is not True:
                raise ValueError("oracle did not pass")
        result["observations"]=proof["observations"]
        result["status"]="SCOPED_PASS"
    except (ValueError,TypeError,KeyError,OSError,AttributeError):
        result["status"]="INVALID_PROOF"
    return result

def run(state,report,workers,retry=False):
    state=state.resolve()
    report=report.resolve()
    if state.is_relative_to(ROOT) or report.is_relative_to(ROOT) or report.exists():
        raise ValueError("use new report and state outside source")
    report.parent.mkdir(parents=True,exist_ok=True)
    with tempfile.TemporaryDirectory(dir=report.parent) as tmp:
        raw=Path(tmp)/"runner.json"
        cmd=[sys.executable,"-B",str(ROOT/"tools/qa_runner.py"),"--state",str(state),
             "--workers",str(workers),"--report",str(raw)]
        for case in cases():
            cmd.extend(["--case",case.name])
        if retry:
            cmd.append("--retry-failed")
        completed=subprocess.run(cmd,cwd=ROOT)
        if not raw.exists():
            return completed.returncode or 1
        data=json.loads(raw.read_text(encoding="utf-8"))
        if len(data["cases"])!=len(SCENARIOS) or {row["case"] for row in data["cases"]}!={c.name for c in cases()}:
            raise ValueError("scenario report case set")
        results=[evidence(state,row) for row in data["cases"]]
        counts=dict(Counter(row["status"] for row in results))
        output={"schema":1,"campaign_utc":datetime.now(timezone.utc).isoformat(),"scope":"isolated worker; not live MCP/ChatGPT acceptance",
                "gate":"BLOCKED","counts":counts,"scenarios":results,
                "source_dirty":bool(subprocess.check_output(["git","-C",str(ROOT),"status","--porcelain","--","."]).strip()),
                "source_head":subprocess.check_output(["git","-C",str(ROOT),"rev-parse","HEAD"],text=True).strip()}
        with report.open("x",encoding="utf-8") as f:
            json.dump(output,f,indent=2,sort_keys=True)
        print(json.dumps({"counts":counts,"gate":"BLOCKED","report":str(report)}))
        return 0 if completed.returncode==0 and counts=={"SCOPED_PASS":len(SCENARIOS)} else 1

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    sub=parser.add_subparsers(dest="action",required=True)
    inv=sub.add_parser("inventory")
    inv.add_argument("--database",required=True,type=Path)
    sub.add_parser("list")
    exe=sub.add_parser("run")
    exe.add_argument("--state",required=True,type=Path)
    exe.add_argument("--report",required=True,type=Path)
    exe.add_argument("--workers",type=int,default=2,choices=range(1,5))
    exe.add_argument("--retry-failed",action="store_true")
    args=parser.parse_args()
    if args.action=="inventory":
        print(json.dumps(qa_inventory.create(ROOT,args.database),sort_keys=True))
        return 0
    if args.action=="list":
        print(json.dumps(SCENARIOS,indent=2,sort_keys=True))
        return 0
    return run(args.state,args.report,args.workers,args.retry_failed)
if __name__=="__main__":
    raise SystemExit(main())
