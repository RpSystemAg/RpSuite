"""System-wide campaign: reuse qa_runner receipts, add real-runtime and generative probes.

No source fixture is promoted to operational acceptance. The result enumerates
all deferred integration prerequisites, even if every runnable case succeeds.
"""
import argparse
from collections import Counter
import json
import os
from pathlib import Path
import subprocess as sp
import sys
import time

import qa_factory as factory
import qa_runner as runner
from qa_iteration import group_subset

ROOT=runner.ROOT
BASE_GROUPS={
    "catalog": ("capability-inventory","compiler-aliases","compound-routing","qa-self"),
    "security": ("admission","oauth-refresh"),
    "workflow": ("workflow-index","workflow-catalog","workflow-continuity","workflow-dry-run","workflow_receipts"),
    "resilience": ("admin-work-recovery","gateway-continuity","gateway-worker","frontend-native-idempotency","reliability-write-read","reliability-stale-write","reliability-outside-root","reliability-append-recovery"),
    "windows": ("archive_effect","build_paths","document_reader","fs_read_integrity","fs_path_confinement","fs_watch","path_policy","process_effect_evidence","process_output","wordpress_worker"),
    "browser-bridge": ("browser-status-page","playwright-route","browser_bridge"),
    "release": ("chatgpt-distribution",),
    "acceptance-wire": ("local-effect-wire","core-maintenance","term-meta"),
}
EXTRAS={
    "catalog": ("inventory","discovery","contract-boundaries"),
    "resilience": ("stateful-worker","process-crash"),
    "windows": ("process-crash",),
    "browser-real": ("browser-runtime","php-receipt-verifier","chrome-packaged-runtime","chrome-extended","source-native-bridge"),
    "browser-bridge": ("native-http-auth",),
    "release": ("component-packages",),
}
OS_GROUPS={"windows","browser-bridge"}
GROUPS=tuple(BASE_GROUPS)+tuple("chrome-"+str(i) for i in range(4))+("browser-real",)
GAPS={
    "shadow": "Every one of 95 effects must be independently tested; external provider modes remain distinct.",
    "wordpress": "Full capability families, real checkout, and provider-specific fixtures beyond current tests.",
    "browser": "All declared CDP/Playwright operations, actual Chrome extension and native host, not only JS fixtures.",
    "windows": "Exact distributed installer, full Windows reboot and actual user-machine environment.",
    "security": "Full OAuth/HTTP admission with real installed plugin and cross-client negative cases.",
    "resilience": "Real process crash, reboot, concurrent leases, timeout and retry coverage for each effect class.",
    "workflow": "Real execution of independent workflow families; dry-run is not effect verification.",
    "release": "Exact source-linked installer/attestations and distribution preflight; never substitute source package checks.",
    "acceptance": "Actual ChatGPT through authorized isolated RpConnector and live provider integrations where authorized.",
}
SCOPE="system source and isolated runtime fixtures; not full operational acceptance"

def assignment():
    cases=runner.catalog()
    mapping={name:list(names) for name,names in BASE_GROUPS.items()}
    for i in range(4):
        mapping["chrome-"+str(i)]=[c.name for c in sorted((c for c in cases if c.scope=="chrome"),key=lambda c:c.name)[i::4]]
    mapping["browser-real"]=[]
    all_names=[x for names in mapping.values() for x in names]
    factory.require(len(all_names)==len(set(all_names)) and set(all_names)=={c.name for c in cases},"fixture assignment incomplete or duplicate")
    return mapping
def check_report(out, group):
    r=json.loads((out/"report.json").read_text(encoding="utf-8"))
    factory.require(r["source"]==factory.head() and r["group"]==group and r["scope"]==SCOPE,"system report identity")
    expected=set(assignment()[group])
    expected_extras=set(EXTRAS.get(group,()))
    factory.require(set(r["cases"])==expected and set(r["extras"])==expected_extras,"missing or unexpected system test")
    for name,row in r["cases"].items():
        rec=row.get("receipt")
        factory.require(row["case"]==name and row["status"] in ("PASS","CACHED"),"source fixture not fully passed: "+name)
        factory.require(runner.reusable(out/"state",rec) and rec["status"]=="PASS" and not rec["skips"] and not rec["todos"],"invalid or skipped source receipt: "+name)
    for name,row in r["extras"].items():
        log=out/(name+".log")
        factory.require(row["exit"]==0 and log.is_file() and log.stat().st_size>0 and factory.sha(log)==row["sha256"],"invalid runtime receipt: "+name)
    if group=="catalog":
        d=out/"discovery"
        report=json.loads((d/"report.json").read_text(encoding="utf-8"))
        factory.require(report["head"]==factory.head() and report["status"]=="PASS" and report["missing_receipts"]==0 and report["source_unchanged"],"discovery report invalid")
        for worker in report["workers"]:
            factory.require(worker["exit"]==0 and factory.sha(d/worker["evidence"])==worker["sha256"] and factory.sha(d/worker["log"])==worker["log_sha256"],"discovery receipt hash")
    if group=="release":
        packages=r.get("packages",{})
        actual={x.name:factory.sha(x) for x in (out/"packages").glob("*.zip")}
        factory.require(packages==actual and len(actual)==4,"package inventory or hash mismatch")
    if group=="browser-real":
        proof_row=r["extras"]["browser-runtime"]
        stderr=out/"browser-runtime.stderr.log"
        factory.require(stderr.is_file() and factory.sha(stderr)==proof_row["stderr_sha256"],"browser diagnostics hash mismatch")
        lines=(out/"browser-runtime.log").read_text(encoding="utf-8").splitlines()
        proofs=[json.loads(line) for line in lines if line.strip()]
        factory.require(len(proofs)>=8 and all("task" in x and "receipt" in x for x in proofs),"browser runtime produced no complete proofs")
        actions=Counter(x["task"]["action"] for x in proofs)
        factory.require({"local.playwright."+x for x in ("launch","navigate","observe","fill","click","press","close")}.issubset(actions)
                        and actions["workflow.execute"]>=2 and actions["workflow.resume"]>=2,"browser input or mutating workflow proof absent")
    factory.require(r["status"]=="SCOPED_PASS","system group failed")
    return r
def run(group,out):
    factory.clean()
    out.mkdir(parents=True)
    spec=assignment()[group]
    r={"source":factory.head(),"scope":SCOPE,"group":group,"cases":{},"extras":{},"status":"FAIL"}
    py=sys.executable
    wp=str(ROOT/runner.WP)
    php=os.environ.get("RPSUITE_PHP","php")
    def cmd(name,argv,timeout=420,separate_stderr=False):
        log=out/(name+".log")
        started=time.monotonic()
        from contextlib import ExitStack
        with ExitStack() as stack:
            f=stack.enter_context(log.open("xb"))
            stderr_path=out/(name+".stderr.log") if separate_stderr else None
            err=stack.enter_context(stderr_path.open("xb")) if stderr_path else sp.STDOUT
            try:code=sp.run(argv,cwd=ROOT,env=runner.fixture_env(),stdout=f,stderr=err,timeout=timeout,stdin=sp.DEVNULL).returncode
            except sp.TimeoutExpired:code=124
            except OSError as exc:
                (err if separate_stderr else f).write(str(exc).encode());code=127
        r["extras"][name]={"exit":code,"sha256":factory.sha(log),"seconds":round(time.monotonic()-started,2)}
        if stderr_path:r["extras"][name]["stderr_sha256"]=factory.sha(stderr_path)
        print(group,name,code,flush=True)
        return code
    try:
        if spec:
            raw=out/"runner.json"
            args=[py,"-B",str(ROOT/"tools/qa_runner.py"),"--state",str(out/"state"),"--report",str(raw),"--workers","2"]
            for name in spec:args.extend(["--case",name])
            with (out/"runner.log").open("xb") as f:
                sp.run(args,cwd=ROOT,stdout=f,stderr=sp.STDOUT,timeout=1000)
            if raw.is_file():
                data=json.loads(raw.read_text(encoding="utf-8"))
                r["cases"]={x["case"]:x for x in data["cases"]}
        if group=="catalog":
            cmd("inventory",[py,"-B","tools/qa_campaign.py","inventory","--database",str(out/"inventory.sqlite3")])
            cmd("contract-boundaries",[py,"-B","tools/qa_contract_boundaries.py","--database",str(out/"inventory.sqlite3"),"--php",php],180)
            cmd("discovery",[py,"-B","tools/qa_discovery.py","--output",str(out/"discovery"),"--workers","4"],900)
        elif group=="resilience":
            cmd("stateful-worker",[py,"-B","tests/integration/test_qa_stateful_worker.py"],600)
            cmd("process-crash",[py,"-B","tests/integration/test_qa_process_recovery.py"],100)
        elif group=="windows":
            cmd("process-crash",[py,"-B","tests/integration/test_qa_process_recovery.py"],100)
        elif group=="browser-bridge":
            cmd("native-http-auth",[py,"-B","tests/integration/test_native_bridge_http.py"],120)
        elif group=="browser-real":
            cmd("chrome-packaged-runtime",[py,"-B","tests/integration/test_chrome_packaged_runtime.py"],180)
            cmd("chrome-extended",[py,"-B","tools/qa_chrome_extended.py"],1500)
            cmd("source-native-bridge",[py,"-B","tests/integration/test_source_native_bridge.py"],180)
            cmd("browser-runtime",[py,"-B","tests/integration/test_runtime.py",str(ROOT/"apps/windows/agent")],420,separate_stderr=True)
            cmd("php-receipt-verifier",[php,"-n","tests/integration/test_job_engine.php",wp,wp,str(out/"browser-runtime.log")],180)
        elif group=="release":
            cmd("component-packages",[py,"-B","tools/release.py","--output",str(out/"packages")],300)
            r["packages"]={x.name:factory.sha(x) for x in (out/"packages").glob("*.zip")}
        factory.clean()
        r["status"]="SCOPED_PASS" if set(r["cases"])==set(spec) and all(row["status"] in ("PASS","CACHED") for row in r["cases"].values()) and set(r["extras"])==set(EXTRAS.get(group,())) and all(x["exit"]==0 for x in r["extras"].values()) else "FAIL"
    except Exception as exc:r["error"]=f"{type(exc).__name__}: {exc}"
    finally:
        factory.save(out/"report.json",r)
    if r["status"]=="SCOPED_PASS":
        try:check_report(out,group)
        except Exception as exc:
            print("receipt rejected",str(exc),flush=True);return 1
    print(json.dumps({"group":group,"status":r["status"],"cases":Counter(x["status"] for x in r["cases"].values()),"extras":r["extras"],"error":r.get("error")}),flush=True)
    return int(r["status"]!="SCOPED_PASS")
def merge(artifacts,output,groups=None):
    groups = tuple(GROUPS) if groups is None else groups
    errors=[]
    results={}
    for group in groups:
        try:results[group]=check_report(artifacts/("system-"+group),group)
        except Exception as exc:errors.append({"group":group,"error":str(exc)})
    counts=Counter(row["status"] for r in results.values() for row in r["cases"].values())
    summary={"source":factory.head(),"scope":SCOPE,"status":"FAIL" if errors else "SCOPED_PASS","product_gate":"BLOCKED","groups_passed":len(results),"groups_required":len(groups),"source_cases_passed":sum(counts.values()),"source_cases_required":sum(len(assignment()[g]) for g in groups),"extras_passed":sum(len(r["extras"]) for r in results.values()),"errors":errors,"open_acceptance_gates":GAPS,"results":results}
    output.parent.mkdir(parents=True,exist_ok=True)
    factory.save(output,summary)
    print(json.dumps({k:v for k,v in summary.items() if k!="results"}),flush=True)
    return int(bool(errors))
def main():
    p=argparse.ArgumentParser(description=__doc__)
    sub=p.add_subparsers(dest="action",required=True)
    sub.add_parser("plan")
    r=sub.add_parser("run");r.add_argument("--group",choices=GROUPS,required=True);r.add_argument("--out",type=Path,required=True)
    m=sub.add_parser("merge");m.add_argument("--artifacts",type=Path,required=True);m.add_argument("--out",type=Path,required=True);m.add_argument("--groups-json")
    a=p.parse_args()
    if a.action=="plan":
        print(json.dumps(assignment(),indent=2));return 0
    if a.action=="run":return run(a.group,a.out.resolve())
    return merge(a.artifacts.resolve(),a.out.resolve(),group_subset(a.groups_json,GROUPS))
if __name__=="__main__":
    raise SystemExit(main())
