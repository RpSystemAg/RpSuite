"""Run functional checks on the exact public RpSuite distribution."""
import argparse
from collections import Counter, defaultdict
from datetime import datetime, timezone
from hashlib import file_digest
import json
import os
from pathlib import Path
import platform
import shutil
import sqlite3
import subprocess
import sys
from tempfile import TemporaryDirectory
import time
from unittest.mock import patch
from zipfile import ZipFile

from qa_inventory import build

SOURCE = Path(__file__).resolve().parents[1]
PLUGIN = "apps/wordpress/rpsuite-unified-control"
INTEGRATION_TESTS = SOURCE / "tests/integration"
WINDOWS_TEST = "tests/integration/test_windows_setup.py"
SCOPE_REVIEW = [
    ("wordpress.active", "WordPress", "Activate the plugin on WordPress, verify REST routes and persistent state",
     "Isolated WordPress and database"),
    ("woocommerce.lifecycle", "WooCommerce", "Verify product and order lifecycle with independent readback",
     "Isolated WooCommerce with synthetic products and no external payment service"),
    ("wordpress.gateway-http", "Gateway / WordPress", "Verify authenticated MCP request over HTTP and plugin response",
     "Isolated WordPress with the gateway and test OAuth client"),
    ("gateway.local-job", "Gateway / Local", "Verify job dispatch, durable continuation and final readback",
     "Isolated paired WordPress and Windows agent"),
    ("local.browser-real", "Local / Native Host / Chrome", "Verify session and a read-only owned-tab action on the target profile",
     "Dedicated Chrome profile and exact installed extension"),
    ("chatgpt.oauth-mcp", "ChatGPT / Gateway", "Verify installation, OAuth, discovery and a read-only MCP tool from ChatGPT",
     "Dedicated ChatGPT workspace, plugin binding and staging gateway"),
    ("suite.e2e", "ChatGPT / WordPress / Local / Chrome", "Verify one correlated read-only flow through all transports",
     "Paired staging environment for the full suite"),
    ("windows.program-files", "Windows Setup", "Verify the Program Files upgrade path",
     "Disposable Windows with a seeded legacy installation"),
    ("edge.native", "Local / Native Host / Edge", "Verify native session and owned-tab readback in Edge",
     "Disposable Edge profile with the extension"),
    ("chrome.surfaces", "Chrome extension", "Verify MV3 service worker, side panel and content script in a loaded extension",
     "Dedicated Chromium profile and local fixture page"),
    ("chatgpt.skills", "ChatGPT / Codex", "Verify each shipped skill in its supported client and execution environment",
     "Dedicated account and isolated connector binding"),
    ("code.python", "Local / QA", "Measure executed Python functions, lines and branches",
     "Instrumented Python coverage run over shipped modules"),
    ("code.php", "WordPress / Gateway", "Measure executed PHP functions, lines and branches",
     "PHP coverage with Xdebug and isolated WordPress"),
    ("code.javascript", "Chrome extension", "Measure JavaScript coverage for extension pages and service worker",
     "Instrumented Chromium and worker coverage"),
    ("registry.scope-review", "RpSuite", "Reconcile the registry with all supported runtime surfaces and requirements",
     "Reviewed component, integration, and environment acceptance inventory"),
]

PHP_PROBES = [
    ("wordpress.workflow-catalog", "WordPress", "Page the default workflow catalog and apply explicit filters",
     "test-workflow-catalog.php"),
    ("wordpress.browser-status", "WordPress", "Page bridge status, enforce size bounds and filter online devices",
     "test-browser-status-page.php"),
    ("gateway.turn-continuity", "Gateway / WordPress", "Preserve task identity and decision under checkpoint compaction",
     "test-gateway-continuity.php"),
]
WINDOWS_PROBES = [
    ("windows.setup-lifecycle", "Windows Setup", "Install, upgrade a running agent, uninstall, purge and reinstall"),
    ("windows.local-health", "Windows Setup / Local", "Observe versioned health and probe the installed launcher"),
    ("windows.local-document-reader", "Local", "Read DOCX, PDF and XLSX fixtures with the shipped parser dependencies"),
    ("windows.native-chromium", "Local / Native Host / Chromium", "Complete the shipped Native Host test with fresh Chromium"),
    ("windows.playwright", "Local / Playwright", "Read back Chromium input, JPEG screenshot and trace on a long path"),
]
SYSTEM_PROBES = [
    ("system.product-store-api", "WordPress / WooCommerce", "Activate the released plugin and read a synthetic product through Store API"),
    ("system.pair-and-read", "WordPress / Local", "Pair the shipped Local runtime and verify the original WordPress task receipts and exported product bytes"),
    ("system.product-render", "WooCommerce / Local Playwright", "Render the same product using the shipped browser provider and verify it independently over HTTP"),
]
FILE_GROUPS = (
    ("apps/chrome/", "Chrome extension"), ("BrowserExtension/", "Chrome extension"),
    ("apps/windows/native-host/", "Native Host"), ("Dipendenze/native-host/", "Native Host"),
    ("apps/windows/agent/", "Local"), ("apps/windows/launcher/", "Local"),
    ("Dipendenze/rp_local_agent/", "Local"), ("apps/windows/install/", "Windows Setup"),
    (f"{PLUGIN}/standalone-gateway/", "Gateway"), (f"{PLUGIN}/", "WordPress"),
    ("integrations/chatgpt/", "ChatGPT / Codex"), ("Dipendenze/runtime/", "Runtime dependencies"),
    ("tests/", "QA"), ("tools/", "Release and QA tools"), ("docs/", "Documentation"),
    (".github/", "GitHub"), ("Dipendenze/", "Distribution"),
)


def require(condition, message):
    if not condition:
        raise ValueError(message)


def git(repo, *args):
    return subprocess.check_output(["git", "-C", repo, *args], text=True, encoding="utf-8").strip()


def verify_inputs(delivery):
    """Reuse the release integrity check without executing the Windows installer."""
    require(not sys.flags.optimize, "Run with Python assertions enabled")
    for repo in (SOURCE, delivery):
        require(Path(git(repo, "rev-parse", "--show-toplevel")).resolve() == repo, "Use a Git checkout")
        require(not git(repo, "status", "--porcelain", "--untracked-files=all"), f"Dirty checkout: {repo}")
    source_sha = git(SOURCE, "rev-parse", "HEAD")
    distribution_sha = git(delivery, "rev-parse", "HEAD")
    if os.environ.get("GITHUB_ACTIONS") != "true" or distribution_sha != os.environ.get("GITHUB_SHA"):
        git(delivery, "merge-base", "--is-ancestor", source_sha, "HEAD")
    sys.path.insert(0, str(INTEGRATION_TESTS))
    try:
        from test_windows_setup import verify_delivery
        verify_delivery(delivery)
    finally:
        sys.path.pop(0)
    tool = delivery / "Dipendenze/configure_chatgpt.py"
    require(tool.read_bytes() == (SOURCE / "tools/configure_chatgpt.py").read_bytes(),
            "Distributed ChatGPT configurator differs from source")
    with (delivery / "Dipendenze/SHA256SUMS.txt").open("rb") as stream:
        return {"source_sha": source_sha, "distribution_sha": distribution_sha,
                "manifest_sha256": file_digest(stream, "sha256").hexdigest()}


def requirement(key, component, kind, description, source, status="uncovered", **extra):
    return {"id": key, "component": component, "kind": kind, "description": description,
            "source": source, "status": status, **extra}


def catalog():
    """Enumerate verified registry records. Each row still needs behavioral evidence."""
    records = []
    with sqlite3.connect(":memory:") as db:
        inventory = build(SOURCE, db)
        for key, kind, ident, origin, role, contract in db.execute(
            "SELECT key,kind,id,origin,role,contract_ref FROM inventory ORDER BY key"
        ):
            records.append(requirement(f"registry:{key}", "Unified registry", kind, ident,
                                       f"{PLUGIN}/contract" if origin == "static_index" else f"{PLUGIN}/capabilities",
                                       role=role, contract=contract))
        by_alias = defaultdict(list)
        for origin, alias, target in db.execute("SELECT source,alias,target FROM alias ORDER BY source,alias,target"):
            by_alias[origin, alias].append(target)
        for (origin, alias), targets in by_alias.items():
            records.append(requirement(f"alias:{origin}:{alias}", "Unified registry", "alias",
                                       f"Resolve {alias}", f"{PLUGIN}/contract", targets=targets))
        for workflow, ordinal in db.execute("SELECT workflow_id,ordinal FROM phase ORDER BY workflow_id,ordinal"):
            records.append(requirement(f"phase:{workflow}:{ordinal}", "Unified registry", "phase",
                                       f"Verify workflow {workflow}, phase {ordinal + 1}", f"{PLUGIN}/runtime/workflows"))
    for key, component, description, environment in SCOPE_REVIEW:
        records.append(requirement(key, component, "acceptance", description,
                                   "tools/functional_coverage.py", "blocked", environment=environment))
    return records, inventory


def files_in_scope(delivery):
    source_files = git(SOURCE, "ls-files", "-z").rstrip("\0").split("\0")
    delivered_files = git(delivery, "ls-files", "-z").rstrip("\0").split("\0")
    packages = {
        "RpConnector-ChatGPT.zip": "ChatGPT / Codex",
        "RpSuite-WordPress.zip": "WordPress",
        "RpSuite-Local.exe": "Local",
        "Setup.exe": "Windows Setup",
    }
    for location, paths in (("source", source_files), ("distribution", delivered_files)):
        for path in paths:
            component = next((name for prefix, name in FILE_GROUPS if path.startswith(prefix)),
                             packages.get(path, "Repository" if "/" not in path else "Unclassified"))
            suffix = Path(path).suffix.lower()
            if suffix in {".php", ".py", ".js", ".cjs", ".mjs", ".ts", ".cs", ".ps1", ".cmd", ".iss", ".sh"}:
                kind = "code"
            elif suffix in {".zip", ".exe", ".dll", ".pyd", ".wasm", ".7z"}:
                kind = "artifact"
            elif suffix == ".md" or Path(path).name == "LICENSE":
                kind = "documentation"
            else:
                kind = "resource"
            yield {"location": location, "path": path, "component": component, "kind": kind}
    for name in ("RpConnector-ChatGPT.zip", "RpSuite-WordPress.zip"):
        with ZipFile(delivery / name) as archive:
            for entry in archive.infolist():
                if not entry.is_dir():
                    yield {"location": name, "path": entry.filename, "component": packages[name],
                           "kind": "package member"}


def chatgpt_probes(delivery, scratch):
    import configure_chatgpt

    original = delivery / "RpConnector-ChatGPT.zip"
    endpoint = "https://shop.example.net/store/wp-json/prstudio-unified/v1/mcp"
    metadata = {name: f"https://shop.example.net/oauth/{name}" for name in (
        "authorization_endpoint", "token_endpoint", "registration_endpoint"
    )}
    target = scratch / "RpConnector-ChatGPT-Collegato.zip"
    before = original.read_bytes()

    def configurable_archive():
        with patch.object(configure_chatgpt, "read_oauth_discovery", return_value=metadata) as discovery:
            configure_chatgpt.configure_archive(original, target, endpoint)
        discovery.assert_called_once_with(endpoint)
        with ZipFile(original) as base, ZipFile(target) as connected:
            require(set(connected.namelist()) == set(base.namelist()) | {"mcp.json"}, "Configured ZIP members")
            require(all(connected.read(name) == base.read(name) for name in base.namelist()), "Base ZIP entries")
            server = json.loads(connected.read("mcp.json"))["mcpServers"]["rpconnector"]
            auth = server["extensions"]["com.openai"]["auth"]
            require(server["url"] == endpoint and server["type"] == "streamable-http", "MCP server binding")
            require(auth["client"] == {"mode": "dcr"} and "headers" not in server, "OAuth client declaration")
            for key, metadata_name in (("authorizationUrl", "authorization_endpoint"), ("tokenUrl", "token_endpoint"),
                                       ("registrationUrl", "registration_endpoint")):
                require(auth[key] == metadata[metadata_name], f"OAuth {key}")
        require(original.read_bytes() == before, "Original archive was changed")
        return "Base entries preserved, selected endpoint and three OAuth URLs read back from generated ZIP"

    def rejects_invalid_endpoint():
        with patch.object(configure_chatgpt, "read_oauth_discovery") as discovery:
            try:
                configure_chatgpt.configure_archive(original, scratch / "invalid.zip", "http://example.net/mcp")
            except ValueError:
                pass
            else:
                raise ValueError("An insecure endpoint was accepted")
        discovery.assert_not_called()
        require(not (scratch / "invalid.zip").exists(), "Partial archive created")
        return "Rejected HTTP before discovery and left no output archive"

    return [
        ("chatgpt.configure", "ChatGPT package", "Configure the distributed ZIP with a test OAuth response", configurable_archive),
        ("chatgpt.reject-invalid-endpoint", "ChatGPT package", "Reject an HTTP endpoint without creating a ZIP", rejects_invalid_endpoint),
    ]


def run_command(argv, workdir, env=None):
    completed = subprocess.run(argv, cwd=workdir, env=env, capture_output=True,
                               encoding="utf-8", errors="replace", timeout=90)
    output = (completed.stdout + completed.stderr).strip()[-6000:]
    if completed.returncode:
        raise ValueError(f"Exit {completed.returncode}\n{output}")
    return output


def run_probes(delivery, ci_results):
    with TemporaryDirectory(prefix="rpsuite-coverage-") as directory:
        scratch = Path(directory)
        php = shutil.which("php")
        results = []
        for key, component, description, execute in chatgpt_probes(delivery, scratch):
            results.append(run_probe(key, component, description, "Fixture OAuth discovery",
                                     "tools/functional_coverage.py", execute))
        for key, component, description, script in PHP_PROBES:
            path = INTEGRATION_TESTS / script
            results.append(run_probe(key, component, description, "Isolated PHP fixture", f"tests/integration/{script}",
                                     (lambda p=path: run_command([php, p, SOURCE / PLUGIN], scratch)) if php else None,
                                     missing="PHP CLI is unavailable"))
        oauth = INTEGRATION_TESTS / "test-oauth-refresh.py"
        results.append(run_probe("gateway.oauth-loopback", "Gateway / OAuth / MCP",
                                 "Exchange fixture grants, renew and verify MCP discovery and job readback",
                                 "Loopback PHP with synthetic OAuth and WordPress token fixtures",
                                 "tests/integration/test-oauth-refresh.py",
                                 (lambda: run_command([sys.executable, "-B", oauth], scratch)) if php else None,
                                 missing="PHP CLI is unavailable"))
        reader = SOURCE / "tests/windows/test_document_reader.py"
        env = dict(os.environ, PYTHONPATH=str(delivery / "Dipendenze"), PYTHONUTF8="1")
        probe_cases = [
            ("local.document-unsupported", "Reject unsupported legacy document formats",
             "test_document_reader.DocumentReaderTests.test_legacy_unsupported_formats_are_not_silently_text"),
            ("local.outbox-resume", "Resume a lost acknowledgement after restart without repeating dispatch",
             "test_wordpress_worker.FederatedWorkerTest.test_outbox_recovers_lost_ack_after_worker_restart_without_redispatch"),
            ("local.receipt-limits", "Resume an incomplete workflow without falsely reporting successful effects",
             "test_workflow_receipts.WorkflowReceiptTests.test_incomplete_nested_effect_prevents_workflow_completion"),
        ]
        for key, description, case in probe_cases:
            test_path, _, _ = case.partition(".")
            results.append(run_probe(key, "Local", description, "Temporary filesystem and worker fixtures",
                                     f"tests/windows/{test_path}.py::{case}",
                                     lambda c=case: run_command(
                                         [sys.executable, "-B", "-m", "unittest", "-v", c], reader.parent, env)))
    for job, catalog, script in (
        ("windows-install", WINDOWS_PROBES, WINDOWS_TEST),
        ("windows-system", SYSTEM_PROBES, "tools/system_acceptance/run.py"),
    ):
        outcome = ci_results.get(job)
        run_url = (f"{os.environ['GITHUB_SERVER_URL']}/{os.environ['GITHUB_REPOSITORY']}"
                   f"/actions/runs/{os.environ['GITHUB_RUN_ID']}") if outcome else None
        status = {"success": "passed", "failure": "failed"}.get(outcome, "blocked")
        for key, component, description in catalog:
            row = requirement(key, component, "functional", description, script, status,
                              tests=[job], environment="GitHub-hosted Windows")
            results.append((row, {"id": job, "status": status, "source": script,
                                  "detail": f"CI job result {outcome}" if outcome else f"Requires the {job} CI job",
                                  "run_url": run_url}))
    return results


def run_probe(key, component, description, environment, source, execute, missing=""):
    start = time.monotonic()
    if execute is None:
        status, detail = "blocked", missing
    else:
        try:
            status, detail = "passed", execute()
        except Exception as error:
            status, detail = "failed", f"{type(error).__name__}: {error}"
    test = {"id": f"test:{key}", "status": status, "detail": detail, "source": source,
            "seconds": round(time.monotonic() - start, 3)}
    return requirement(key, component, "functional", description, source, status,
                       tests=[test["id"]], environment=environment), test


def write_report(destination, metadata, inventory, files, rows, results):
    test_rows = {}
    counts = defaultdict(Counter)
    ids = set()
    for row in rows:
        require(row["id"] not in ids, f"Duplicate requirement {row['id']}")
        ids.add(row["id"])
        counts[row["component"]][row["status"]] += 1
    for row, test in results:
        entry = test_rows.setdefault(test["id"], dict(test, requirements=[]))
        entry["requirements"].append(row["id"])
    total = sum(counts.values(), Counter())
    unclassified = sum(file["component"] == "Unclassified" for file in files)
    complete = total["passed"] == len(rows) and len(rows) > 0 and not unclassified
    summary = {"schema": 1, **metadata, "generated_utc": datetime.now(timezone.utc).isoformat(),
               "python": platform.python_version(), "platform": platform.platform(),
               "complete": complete, "inventory": inventory, "counts": total, "components": counts,
               "files": Counter(file["location"] for file in files), "unclassified_files": unclassified}
    destination.parent.mkdir(parents=True, exist_ok=True)
    with TemporaryDirectory(dir=destination.parent) as temp:
        staged = Path(temp) / destination.name
        staged.mkdir()
        (staged / "summary.json").write_text(json.dumps(summary, indent=2, sort_keys=True) + "\n", encoding="utf-8")
        (staged / "tests.json").write_text(json.dumps(list(test_rows.values()), indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
        for name, entries in (("requirements", rows), ("files", files)):
            with (staged / f"{name}.jsonl").open("w", encoding="utf-8", newline="\n") as stream:
                for row in entries:
                    stream.write(json.dumps(row, ensure_ascii=False) + "\n")
        lines = ["# Copertura funzionale RpSuite", "", f"Distribuzione `{metadata['distribution_sha']}`",
                 "", f"Sorgente attestato `{metadata['source_sha']}`", "",
                 f"**Copertura completa {'dimostrata' if complete else 'da dimostrare'}**", "",
                 "| Componente | Passati | Falliti | Bloccati | Senza prova |",
                 "|---|---:|---:|---:|---:|"]
        for component, tally in sorted(counts.items()):
            lines.append(table_row(component, tally))
        lines.append(table_row("Totale", total))
        if total["blocked"] or total["failed"]:
            lines += ["", "## Prove da completare", ""]
            for row in rows:
                if row["status"] in {"blocked", "failed"}:
                    context = row.get("environment", row["source"])
                    lines.append(f"- `{row['id']}` ({row['status']}) · {row['description']} · {context}")
        (staged / "summary.md").write_text("\n".join(lines) + "\n", encoding="utf-8")
        require(not destination.exists(), f"Output already exists: {destination}")
        staged.rename(destination)
    return total, complete


def table_row(component, tally):
    values = (str(tally[status]) for status in ("passed", "failed", "blocked", "uncovered"))
    return f"| {component} | {' | '.join(values)} |"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--distribution", type=Path, required=True)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--require-complete", action="store_true")
    args = parser.parse_args()
    delivery, output = args.distribution.resolve(), args.output.resolve()
    require(not output.exists() and not output.is_relative_to(delivery) and not output.is_relative_to(SOURCE),
            "Use a new report directory outside both checkouts")
    metadata = verify_inputs(delivery)
    ci_results = {job: value for job, value in (
        ("windows-install", os.environ.get("RPSUITE_WINDOWS_CI_RESULT")),
        ("windows-system", os.environ.get("RPSUITE_SYSTEM_CI_RESULT")),
    ) if value}
    if ci_results:
        require(os.environ.get("GITHUB_ACTIONS") == "true" and metadata["distribution_sha"] == os.environ.get("GITHUB_SHA")
                and set(ci_results.values()) <= {"success", "failure", "skipped", "cancelled"},
                "Windows evidence must come from this distribution run")
    records, inventory = catalog()
    results = run_probes(delivery, ci_results)
    records.extend(row for row, _ in results)
    counts, complete = write_report(output, metadata, inventory, list(files_in_scope(delivery)), records, results)
    print(f"Coverage report: {output} ({dict(counts)})")
    if counts["failed"] or any(row["status"] == "blocked" and test["id"].startswith("test:")
                              for row, test in results):
        return 1
    return 2 if args.require_complete and not complete else 0


if __name__ == "__main__":
    raise SystemExit(main())
