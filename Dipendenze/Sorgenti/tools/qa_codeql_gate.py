"""Independent candidate CodeQL scan and exact-source pre-publication gate.

Scope: browser extension JavaScript and TypeScript sources. No Code Scanning alert is dismissed,
no query suppression is installed, and a passing run is not whole-system security.
"""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess as sp
from tempfile import TemporaryDirectory

PATH=".github/workflows/candidate-codeql.yml"
NAME="Candidate Browser Extension CodeQL"
SCOPE="apps/chrome"
ROOT=Path(__file__).resolve().parents[1]

def require(ok,message):
    if not ok:raise ValueError(message)

def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()

def collect(directory,source):
    require(re.fullmatch(r"[a-f0-9]{40}",source),"invalid source")
    require(sp.check_output(["git","rev-parse","HEAD"],cwd=ROOT,text=True).strip()==source,"wrong checkout")
    files=sorted(directory.rglob("*.sarif"))
    require(len(files)==1,"expected one browser extension CodeQL SARIF")
    data=json.loads(files[0].read_text(encoding="utf-8"))
    require(data.get("version")=="2.1.0" and isinstance(data.get("runs"),list) and data["runs"],"invalid SARIF")
    findings=[]
    for run in data["runs"]:
        driver=run.get("tool",{}).get("driver",{})
        require(driver.get("name")=="CodeQL","unexpected scanner")
        require(isinstance(run.get("results"),list),"missing result collection")
        for inv in run.get("invocations",[]):
            require(inv.get("executionSuccessful",True) is True,"scanner invocation failed")
            require(not any(x.get("level")=="error" for x in inv.get("toolExecutionNotifications",[])),"scanner reported error")
        for result in run["results"]:
            rule=result.get("ruleId")
            require(isinstance(rule,str) and rule,"missing finding rule")
            findings.append({"rule":rule,"locations":result.get("locations",[])})
    return {"source":source,"scope":SCOPE,"sarif":files[0].relative_to(directory).as_posix(),
            "sarif_sha256":sha(files[0]),"findings":len(findings),
            "rules":{rule:sum(x["rule"]==rule for x in findings) for rule in sorted({x["rule"] for x in findings})}}

def select_run(pages,source):
    rows=[row for page in pages for row in page["workflow_runs"]
          if row.get("head_sha")==source and row.get("path")==PATH and row.get("name")==NAME
          and row.get("event") in ("push", "workflow_dispatch") and row.get("head_branch") == "RpConnectorSystem"]
    require(bool(rows),"missing exact-source candidate CodeQL scan")
    return max(rows,key=lambda row:row["id"])

def verify_run(run,jobs,source):
    require(select_run([{"workflow_runs":[run]}],source)==run,"wrong CodeQL run")
    require(run["status"]=="completed" and run["conclusion"]=="success","candidate CodeQL not passed")
    require(len(jobs)==1 and jobs[0]["name"]=="scan" and jobs[0]["status"]=="completed" and jobs[0]["conclusion"]=="success","CodeQL job not passed")
    return run["id"]

def verify_candidate(repo,source):
    from qa_factory_gate import api
    base="repos/"+repo+"/actions/runs"
    def latest():return select_run(api(base+"?head_sha="+source+"&per_page=100"),source)
    run=latest()
    pages=api(base+"/"+str(run["id"])+"/jobs?filter=latest&per_page=100")
    jobs=[j for p in pages for j in p["jobs"]]
    require(len(jobs)==pages[0]["total_count"],"incomplete CodeQL jobs")
    run_id=verify_run(run,jobs,source)
    with TemporaryDirectory() as tmp:
        path=Path(tmp)
        sp.run(["gh","run","download",str(run_id),"--repo",repo,"--name","candidate-codeql","--dir",tmp],check=True,timeout=120)
        actual=collect(path,source)
        stored=json.loads((path/"summary.json").read_text(encoding="utf-8"))
        require(actual==stored and actual["findings"]==0,"candidate CodeQL evidence not clean")
    current=latest()
    require(current["id"]==run_id and current["run_attempt"]==run["run_attempt"] and current["conclusion"]=="success","CodeQL run changed")
    print("CANDIDATE_BROWSER_EXTENSION_CODEQL_PASS",source,run_id)

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action",choices=("scan",))
    parser.add_argument("--directory",type=Path,required=True)
    parser.add_argument("--source",required=True)
    args=parser.parse_args()
    result=collect(args.directory,args.source)
    (args.directory/"summary.json").write_text(json.dumps(result,indent=2)+"\n",encoding="utf-8")
    print(json.dumps(result,sort_keys=True),flush=True)
    require(result["findings"]==0,"candidate contains CodeQL findings; release blocked")

if __name__=="__main__":main()
