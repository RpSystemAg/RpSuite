"""Wait for evidence producers on the exact delivery. Existing gates still verify results."""
import json
import os
import re
import subprocess
import time

WORKFLOWS = (".github/workflows/qa-factory.yml", ".github/workflows/qa-operational.yml")


def pending(rows, sha):
    waiting = []
    for path in WORKFLOWS:
        candidates = [r for r in rows if r["head_sha"] == sha and r["head_branch"] == "RpConnectorSystem"
                      and r["path"] == path and r["event"] in ("push", "workflow_dispatch")]
        latest = max(candidates, key=lambda row: row["id"], default=None)
        if latest is None or latest["status"] != "completed":
            waiting.append(path)
    return waiting


def wait_for_runs(fetch, sha, timeout=4800):
    deadline = time.monotonic() + timeout
    while True:
        waiting = pending(fetch(), sha)
        if not waiting:
            # A completed failure must go through the existing independent gates.
            return
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            raise TimeoutError("Missing or incomplete exact delivery workflows: " + ", ".join(waiting))
        print("Awaiting", sha, *waiting, flush=True)
        time.sleep(min(45, remaining))


if __name__ == "__main__":
    sha = os.environ["GITHUB_SHA"]
    repo = os.environ["GITHUB_REPOSITORY"]
    if not re.fullmatch(r"[a-f0-9]{40}", sha) or repo != "RpSystemAg/RpSuite":
        raise ValueError("Unexpected delivery identity")

    def runs():
        data = subprocess.check_output(["gh", "api", "--paginate", "--slurp",
            f"repos/{repo}/actions/runs?head_sha={sha}&per_page=100"], timeout=60, text=True)
        return [run for page in json.loads(data) for run in page["workflow_runs"]]

    wait_for_runs(runs, sha)
