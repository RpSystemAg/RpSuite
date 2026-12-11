"""Fail closed unless the latest exact-source QA Factory run passed all required gates."""
import argparse
import json
import re
import subprocess as sp

from qa_iteration import SYSTEM_GROUPS, WP_GROUPS, os_for

PATH = ".github/workflows/qa-factory.yml"
REQUIRED = ({"plan", "inputs", "evidence", "system-evidence", "campaign-gate", "postgres-native", "full-system-audit"}
            | {f"wordpress ({group})" for group in WP_GROUPS}
            | {f"system ({group}, {os_for(group)})" for group in SYSTEM_GROUPS})


def full_source_run(row):
    return (row.get("event") == "push" and isinstance(row.get("head_branch"), str)
            and row["head_branch"].startswith(("rpsuite-qa-factory-", "rpsuite-build-")))

def require(ok, message):
    if not ok:
        raise ValueError(message)

def select_run(pages, sha):
    runs = [row for page in pages for row in page["workflow_runs"]
            if row["head_sha"] == sha and row["path"] == PATH and row["name"] == "QA Factory" and full_source_run(row)]
    require(bool(runs), "No exact-source QA Factory run")
    return max(runs, key=lambda row: row["id"])

def verify(run, jobs, sha):
    require(run["head_sha"] == sha and run["path"] == PATH and run["name"] == "QA Factory" and full_source_run(run),
            "Wrong source or workflow")
    require(run["status"] == "completed" and run["conclusion"] == "success", "Latest factory run not successful")
    names = [j["name"] for j in jobs]
    require(len(names) == len(set(names)) and REQUIRED == set(names), "Missing or duplicate required jobs")
    require(all(j["status"] == "completed" and j["conclusion"] == "success" for j in jobs), "Job failed or skipped")
    return run["id"]

def api(endpoint):
    return json.loads(sp.check_output(["gh", "api", "--paginate", "--slurp", endpoint], text=True, timeout=90))

# One-time owner-approved experimental delivery. This is intentionally not a
# general "skip coverage" switch. Only the immediate metadata-only child of
# the already tested .56 can use it; future versions fail closed.
EXPERIMENTAL_PARENT = "9e7ef88b1efcce9f7ac6e6bda0e424d469ab47f1"
EXPERIMENTAL_FILES = {
    "tools/qa_factory_gate.py", "tests/qa/test_qa_factory_gate.py",
    ".github/workflows/distribution.yml", "apps/windows/install/RpSuite-Rebuilt.iss",
    "tools/build_windows_rebuilt.py", "docs/prima-di-installare.md",
    "docs/windows-ricostruito.md",
}

def experimental_scope(repo, source):
    from pathlib import Path
    root=Path(__file__).resolve().parents[1]
    require(repo=="RpSystemAg/RpSuite","experimental authorization repository mismatch")
    def git(*args):
        return sp.check_output(["git",*args],cwd=root,text=True,timeout=45).strip()
    require(git("rev-parse","HEAD")==source,"experimental source mismatch")
    parents=[line.split()[1] for line in git("cat-file","-p",source).splitlines()
             if line.startswith("parent ")]
    require(parents==[EXPERIMENTAL_PARENT],"experimental authorization expired or wrong parent")
    require(set(git("diff","--name-only",EXPERIMENTAL_PARENT,source).splitlines())==EXPERIMENTAL_FILES,
            "experimental source contains changes outside authorized metadata")
    require('VERSION = "3.1.0.83-rebuilt.57"' in (root/"tools/build_windows_rebuilt.py").read_text(encoding="utf-8"),
            "experimental version mismatch")

def check_coverage(directory, source, experimental=False):
    from qa_full_system import verify as verify_full_system
    if not experimental:
        verify_full_system(directory,source)
        return "PASS"
    summary=json.loads((directory/"summary.json").read_text(encoding="utf-8"))
    require(summary["source"]==source and summary["mode"]=="full-hosted","experimental audit identity mismatch")
    require(not summary["measurement_errors"],"experimental measurement error")
    try:
        verify_full_system(directory,source)
    except ValueError as exc:
        # verify_full_system has already checked file identity, digests and
        # exact obligation inventory before its final coverage decision.
        counts=summary["counts"]
        require(summary["status"]=="BLOCKED" and (counts.get("MISSING",0)>0 or counts.get("PARTIAL",0)>0)
                and str(exc).startswith("full operational coverage BLOCKED: "),
                "non-coverage gate failed: "+str(exc))
        print("::warning::EXPERIMENTAL LIVE TRIAL ONLY - full functional coverage BLOCKED",json.dumps(counts,sort_keys=True))
        return "BLOCKED_EXPERIMENTAL_EXCEPTION"
    return "PASS"

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", required=True)
    parser.add_argument("--source", required=True)
    parser.add_argument("--experimental-live-57", action="store_true")
    args = parser.parse_args()
    require(re.fullmatch(r"[a-zA-Z0-9_.-]+/[a-zA-Z0-9_.-]+", args.repo), "Invalid repository")
    require(re.fullmatch(r"[0-9a-f]{40}", args.source), "Invalid source SHA")
    if args.experimental_live_57:
        experimental_scope(args.repo,args.source)
    from pathlib import Path
    if (Path(__file__).resolve().parents[1]/".github/workflows/candidate-codeql.yml").is_file():
        from qa_codeql_gate import verify_candidate
        verify_candidate(args.repo,args.source)
    base = "repos/" + args.repo + "/actions/runs"
    def latest():
        return select_run(api(base + "?head_sha=" + args.source + "&per_page=100"), args.source)
    run = latest()
    pages = api(base + "/" + str(run["id"]) + "/jobs?filter=latest&per_page=100")
    jobs = [job for page in pages for job in page["jobs"]]
    require(len(jobs) == pages[0]["total_count"], "Incomplete job inventory")
    run_id = verify(run, jobs, args.source)
    current = latest()
    require(current["id"] == run_id and current["run_attempt"] == run["run_attempt"]
            and current["status"] == "completed" and current["conclusion"] == "success",
            "Factory run changed during verification")
    from pathlib import Path
    from tempfile import TemporaryDirectory
    with TemporaryDirectory() as temp:
        sp.run(["gh","run","download",str(run_id),"--repo",args.repo,"--name","full-system-coverage","--dir",temp],check=True,timeout=120)
        coverage=check_coverage(Path(temp),args.source,args.experimental_live_57)
    print(json.dumps({"source": args.source, "qa_factory_run": run_id, "jobs": len(jobs),
                      "status": "HOSTED_SCOPES_PASS", "operational_acceptance": coverage,
                      "release_class":"experimental-live-57" if args.experimental_live_57 else "standard"}, sort_keys=True))

if __name__ == "__main__":
    main()
