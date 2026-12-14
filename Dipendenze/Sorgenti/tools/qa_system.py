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

from check_delivery_layout import verify_layout
from configure_chatgpt import CHATGPT_ARCHIVE
import qa_factory as factory
import qa_runner as runner
from qa_iteration import group_subset
from release import CHROME_STORE_PREFIX, REPOSITORY_ROOT, RESIDENT_GATEWAY_ARCHIVE

ROOT=runner.ROOT
CANONICAL_PACKAGE_COUNT=5
BASE_GROUPS={
    "catalog": ("capability-inventory","compiler-aliases","compound-routing","retired-compiler","qa-self"),
    "security": ("admission","oauth-refresh"),
    "workflow": ("workflow-index","workflow-catalog","workflow-continuity","workflow-dry-run"),
    "resilience": ("admin-work-recovery","gateway-continuity","gateway-worker","frontend-native-idempotency"),
    "browser-bridge": ("browser-status-page","playwright-route"),
    "release": ("chatgpt-distribution",),
    "acceptance-wire": ("core-maintenance","term-meta"),
}
EXTRAS={
    "catalog": ("inventory","discovery","contract-boundaries"),
    "browser-real": ("chrome-packaged-runtime","chrome-extended","resident-browser-no-wordpress","resident-browser-wordpress-offline"),
    "release": ("canonical-packages",),
}
GROUPS=tuple(BASE_GROUPS)+tuple("chrome-"+str(i) for i in range(4))+("browser-real",)
GAPS={
    "shadow": "Every one of 95 effects must be independently tested; external provider modes remain distinct.",
    "wordpress": "Full capability families, real checkout, and provider-specific fixtures beyond current tests.",
    "browser": "All declared CDP/Playwright operations and actual Chrome extension, including independent resident task receipt verification; not only JS fixtures.",
    "resident-autonomy": "Canonical connector, gateway and extension without WordPress, plus in-flight continuity during a WordPress outage and isolated failure of WordPress operations.",
    "security": "Full OAuth/HTTP admission with real installed plugin and cross-client negative cases.",
    "resilience": "Real process crash, reboot, concurrent leases, timeout and retry coverage for each effect class.",
    "workflow": "Real execution of independent workflow families; dry-run is not effect verification.",
    "release": "Exact source-linked component packages/attestations and distribution preflight; never substitute source package checks.",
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
def canonical_package_hashes():
    verify_layout(REPOSITORY_ROOT)
    dependencies=REPOSITORY_ROOT/"Dipendenze"
    packages=[REPOSITORY_ROOT/"RpSuite-WordPress.zip",REPOSITORY_ROOT/CHATGPT_ARCHIVE,dependencies/RESIDENT_GATEWAY_ARCHIVE]
    packages.extend(sorted(dependencies.glob("RpSuite-Chrome-[0-9]*.zip")))
    packages.extend(sorted(dependencies.glob(f"{CHROME_STORE_PREFIX}*.zip")))
    factory.require(len(packages)==CANONICAL_PACKAGE_COUNT and len({path.name for path in packages})==CANONICAL_PACKAGE_COUNT,
                    "canonical package inventory")
    return {path.name:factory.sha(path) for path in packages}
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
        actual=canonical_package_hashes()
        factory.require(packages==actual and len(actual)==CANONICAL_PACKAGE_COUNT,"package inventory or hash mismatch")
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
        elif group=="browser-real":
            cmd("chrome-packaged-runtime",[py,"-B","tests/integration/test_chrome_packaged_runtime.py"],180)
            cmd("chrome-extended",[py,"-B","tools/qa_chrome_extended.py"],1500)
            from playwright.sync_api import sync_playwright
            with sync_playwright() as pw:
                browser=Path(pw.chromium.executable_path)
            factory.require(browser.is_file(),"Chromium executable unavailable")
            resident=[py,"-B","tests/integration/test-resident-browser-gateway.py","--php",php,"--browser",str(browser)]
            cmd("resident-browser-no-wordpress",resident,300)
            cmd("resident-browser-wordpress-offline",resident+["--wordpress-offline"],300)
        elif group=="release":
            cmd("canonical-packages",[py,"-B","tools/check_delivery_layout.py",str(REPOSITORY_ROOT)],300)
            r["packages"]=canonical_package_hashes()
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
