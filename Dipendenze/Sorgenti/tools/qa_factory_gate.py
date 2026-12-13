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
    return row.get("event") in ("push", "workflow_dispatch") and row.get("head_branch") == "RpConnectorSystem"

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

def verify_package_identity(summary, source, run_source):
    require(summary.get("source") == run_source, "Factory summary source mismatch")
    require(summary.get("package_source_sha") == source, "Factory tested a different release source")
    require(re.fullmatch(r"[a-f0-9]{64}", summary.get("package_sha256", "")), "Invalid canonical package digest")
    require(summary.get("status") == "SCOPED_PASS"
            and summary.get("groups_passed") == summary.get("groups_required")
            and not summary.get("errors"), "Factory summary is incomplete")

def api(endpoint):
    return json.loads(sp.check_output(["gh", "api", "--paginate", "--slurp", endpoint], text=True, timeout=90))

def check_coverage(directory, source):
    from qa_full_system import verify as verify_full_system
    verify_full_system(directory, source)
    return "PASS"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", required=True)
    parser.add_argument("--source", required=True)
    parser.add_argument("--run-source", help="Exact branch commit that ran QA against the canonical package")
    args = parser.parse_args()
    require(re.fullmatch(r"[a-zA-Z0-9_.-]+/[a-zA-Z0-9_.-]+", args.repo), "Invalid repository")
    require(re.fullmatch(r"[0-9a-f]{40}", args.source), "Invalid source SHA")
    run_source = args.run_source or args.source
    require(re.fullmatch(r"[0-9a-f]{40}", run_source), "Invalid QA run SHA")
    from qa_codeql_gate import verify_candidate
    verify_candidate(args.repo,args.source)
    base = "repos/" + args.repo + "/actions/runs"
    def latest():
        return select_run(api(base + "?head_sha=" + run_source + "&per_page=100"), run_source)
    run = latest()
    pages = api(base + "/" + str(run["id"]) + "/jobs?filter=latest&per_page=100")
    jobs = [job for page in pages for job in page["jobs"]]
    require(len(jobs) == pages[0]["total_count"], "Incomplete job inventory")
    run_id = verify(run, jobs, run_source)
    current = latest()
    require(current["id"] == run_id and current["run_attempt"] == run["run_attempt"]
            and current["status"] == "completed" and current["conclusion"] == "success",
            "Factory run changed during verification")
    from pathlib import Path
    from tempfile import TemporaryDirectory
    with TemporaryDirectory() as temp:
        sp.run(["gh","run","download",str(run_id),"--repo",args.repo,"--name","full-system-coverage","--dir",temp],check=True,timeout=120)
        coverage=check_coverage(Path(temp),run_source)
    with TemporaryDirectory() as temp:
        sp.run(["gh","run","download",str(run_id),"--repo",args.repo,"--name","factory-summary","--dir",temp],check=True,timeout=120)
        summary=json.loads((Path(temp)/"summary.json").read_text(encoding="utf-8"))
        verify_package_identity(summary,args.source,run_source)
    print(json.dumps({"source": args.source, "run_source": run_source, "qa_factory_run": run_id, "jobs": len(jobs),
                      "status": "HOSTED_SCOPES_PASS", "operational_acceptance": coverage,
                      "release_class":"standard"}, sort_keys=True))

if __name__ == "__main__":
    main()
