"""Run independent RpSuite regression fixtures with durable, verifiable receipts."""
from __future__ import annotations

import argparse
from concurrent.futures import ProcessPoolExecutor, as_completed
from contextlib import closing, contextmanager
from dataclasses import dataclass
from hashlib import file_digest, sha256
from importlib.metadata import distributions
import json
import os
import platform
import re
import signal
from pathlib import Path
import shutil
import sqlite3
import subprocess
import sys
import time


ROOT = Path(__file__).resolve().parents[1]
WP = "apps/wordpress/rpsuite-unified-control"
TERMINAL_ERRORS = {"FAIL", "TIMEOUT", "BLOCKED", "ERROR"}
SUCCESS_STATES = {"PASS", "PASS_WITH_SKIPS"}
SCOPE_PATHS = {
    "wordpress": ("apps/wordpress", "tests/integration", "tools"),
    "windows": ("apps/windows", "tests/windows", "tools"),
    "chrome": ("apps/chrome", "tools"),
    "distribution": ("apps", "integrations", "tests/integration", "tools", "README.md"),
}
# Do not expose unrelated credentials to isolated fixtures.
ENV_INPUTS = (
    "PATH", "PATHEXT", "SYSTEMROOT", "WINDIR", "COMSPEC", "SYSTEMDRIVE",
    "TEMP", "TMP", "TMPDIR", "USERPROFILE", "HOME", "LOCALAPPDATA", "APPDATA",
    "PROGRAMFILES", "PROGRAMFILES(X86)", "PROGRAMW6432", "PROGRAMDATA",
    "PROCESSOR_ARCHITECTURE", "NUMBER_OF_PROCESSORS", "LANG", "LC_ALL",
    "VIRTUAL_ENV", "PYTHONHOME", "RPSUITE_PHP", "RPSUITE_7ZIP",
    "PLAYWRIGHT_BROWSERS_PATH", "NODE_PATH",
)
COMMON_INPUTS = (
    "apps/windows/agent/rp_local_agent/windows_exec_job.py",
    "tests/qa", ".github/workflows/check.yml",
)

# These entry points require their own isolated environment or arguments.
# They are not silently counted as successful source fixtures.
DEFERRED = {
    "test-crawl-lease-wordpress.php": "isolated WordPress wp-load.php",
    "test-image-mcp-wordpress.php": "isolated WordPress and image fixture",
    "test-postgres-budget.php": "isolated PostgreSQL service and PDO driver",
    "test-redirect-work-wordpress.php": "isolated WordPress wp-load.php",
    "test-rest-response-wordpress.php": "isolated WordPress wp-load.php",
    "test-woocommerce-product-batch.php": "isolated WordPress/WooCommerce wp-load.php",
    "test-woocommerce-trade-lifecycle.php": "isolated WordPress/WooCommerce wp-load.php",
    "test-shadow-commerce-native.php": "isolated WooCommerce native MCP owner effects; synthetic auth",
    "test-shadow-commerce-wave2.php": "isolated WooCommerce pricing, analytics, loyalty and gateway config",
    "test-shadow-persistence-wave3.php": "isolated WP/Woo database, setup/verify/cleanup in separate PHP processes",
    "test-shadow-data-wave4.php": "isolated WP/Woo database and synthetic native dispatcher",
    "test-shadow-http-wave5.php": "isolated WP/Woo database and loopback HTTP; setup/verify/remove/cleanup phases",
    "test-shadow-durable-records-wave6.php": "isolated WP/Woo database, durable record lifecycle, independent DB lock, setup/verify/verify2/cleanup phases",
    "test-shadow-report-http-wave7.php": "isolated WP/Woo database plus exact loopback HTTP fixture on 39475",
    "test-shadow-routing-wave9.php": "isolated WP/Woo database, durable cross-process routing, replay and owner checks",
    "test-shadow-contact-wave8.php": "isolated WP/Woo cron and blocked mail transport; setup/verify/cleanup phases",
    "test-work-recovery-wordpress.php": "isolated WordPress wp-load.php",
    "test-admin-work-recovery-wordpress.php": "disposable WordPress/WooCommerce/MariaDB and concurrent PHP processes; tools/system_acceptance/admin_recovery.py",
    "test-admin-nonfile-recovery-wordpress.php": "disposable WordPress/WooCommerce, actual native dispatch interruption and independent readback; tools/system_acceptance/admin_recovery.py",
    "test_embedded_powershell.py": "isolated installed package",
    "test_job_engine.php": "isolated WordPress job fixture inputs",
    "test_program_files_upgrade.py": "disposable Windows VM and exact installer",
    "test_rebuilt_native_host.py": "isolated installed package and browser profile",
    "test_source_native_bridge.py": "real Chromium source bridge with native port fixture, run by QA Factory",
    "test_runtime.py": "isolated Playwright runtime and browser dependencies",
    "test_windows_setup.py": "disposable Windows VM and exact installer",
    "test_playwright_ini.cjs": "separate Playwright integration fixture",
    "verify-local-effect-wire.php": "called by test_local_effect_wire.py",
}

def fixture_env():
    allowed = set(ENV_INPUTS)
    env = {key: value for key, value in os.environ.items() if key.upper() in allowed}
    env.update(PYTHONPATH=str(ROOT / "apps/windows/agent"), PYTHONDONTWRITEBYTECODE="1")
    if os.environ.get("GITHUB_ACTIONS")=="true":
        for key in ("GITHUB_ACTIONS","COVERAGE_PROCESS_START","COVERAGE_FILE","RPSUITE_LCOV_DIR"):
            if key in os.environ:env[key]=os.environ[key]
    return env



@dataclass(frozen=True)
class Case:
    name: str
    scope: str
    argv: tuple[str, ...]
    timeout: float = 120


class Busy(RuntimeError):
    pass


@contextmanager
def lease(path):
    """Keep the lock file and let the OS release its lock on process exit."""
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("a+b") as handle:
        if os.name == "nt":
            import msvcrt

            handle.seek(0)
            try:
                msvcrt.locking(handle.fileno(), msvcrt.LK_NBLCK, 1)
            except OSError as exc:
                if exc.errno not in (13, 36):
                    raise
                raise Busy(path.name) from exc
            try:
                yield
            finally:
                handle.seek(0)
                msvcrt.locking(handle.fileno(), msvcrt.LK_UNLCK, 1)
        else:
            import fcntl

            try:
                fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except BlockingIOError as exc:
                raise Busy(path.name) from exc
            try:
                yield
            finally:
                fcntl.flock(handle, fcntl.LOCK_UN)


def connection(state):
    db = sqlite3.connect(state / "receipts.sqlite3", timeout=15)
    db.row_factory = sqlite3.Row
    return db


def initialize(state):
    with closing(connection(state)) as db, db:
        db.execute("""CREATE TABLE IF NOT EXISTS attempts (
            id INTEGER PRIMARY KEY,
            fingerprint TEXT NOT NULL,
            name TEXT NOT NULL,
            status TEXT NOT NULL,
            started REAL NOT NULL,
            finished REAL,
            exit_code INTEGER,
            log TEXT,
            sha256 TEXT
        )""")
        db.execute("""CREATE INDEX IF NOT EXISTS attempts_by_case
            ON attempts (fingerprint, name, id DESC)""")
        columns = {row["name"] for row in db.execute("PRAGMA table_info(attempts)")}
        for name, declaration in (("skips", "INTEGER NOT NULL DEFAULT 0"),
                                  ("todos", "INTEGER NOT NULL DEFAULT 0"),
                                  ("worker_pid", "INTEGER")):
            if name not in columns:
                db.execute(f"ALTER TABLE attempts ADD COLUMN {name} {declaration}")


def latest(state, fingerprint, name):
    with closing(connection(state)) as db:
        row = db.execute("""SELECT id, status, started, finished, exit_code, log, sha256, skips, todos, worker_pid
            FROM attempts WHERE fingerprint = ? AND name = ? ORDER BY id DESC LIMIT 1""",
            (fingerprint, name)).fetchone()
        return dict(row) if row is not None else None


def record_start(state, fingerprint, name):
    with closing(connection(state)) as db, db:
        attempt = db.execute("""INSERT INTO attempts (fingerprint, name, status, started, worker_pid)
            VALUES (?, ?, 'RUNNING', ?, ?)""",
            (fingerprint, name, time.time(), os.getpid())).lastrowid
        db.execute("UPDATE attempts SET log=? WHERE id=?",
                   (f"logs/{attempt:08d}-{name}.log", attempt))
        return attempt


def digest(path):
    with path.open("rb") as stream:
        return file_digest(stream, "sha256").hexdigest()


def receipt_log(state, name):
    if not isinstance(name, str) or not name:
        return None
    relative = Path(name)
    if relative.is_absolute() or len(relative.parts) != 2 or relative.parts[0] != "logs":
        return None
    path = state / relative
    if path.is_symlink() or not path.resolve().is_relative_to((state / "logs").resolve()):
        return None
    return path


def reusable(state, receipt):
    if (not receipt or receipt["status"] not in SUCCESS_STATES
            or receipt["exit_code"] != 0 or receipt["finished"] is None
            or receipt["finished"] < receipt["started"]):
        return False
    try:
        log = receipt_log(state, receipt["log"])
        return log is not None and log.is_file() and digest(log) == receipt["sha256"]
    except OSError:
        return False


def cached_status(receipt):
    return "CACHED_WITH_SKIPS" if receipt["status"] == "PASS_WITH_SKIPS" else "CACHED"


def recover_interrupted(state, fingerprint, name):
    # A worker's OS lease has been acquired; previous running attempts no
    # longer own it. Preserve partial evidence and mark the interruption.
    with closing(connection(state)) as db, db:
        for row in db.execute("""SELECT id, log FROM attempts
            WHERE fingerprint=? AND name=? AND status='RUNNING'""",
            (fingerprint, name)).fetchall():
            relative = row["log"] or f"logs/{row['id']:08d}-{name}.log"
            log = receipt_log(state, relative)
            sha = digest(log) if log is not None and log.is_file() else None
            db.execute("""UPDATE attempts SET status='INTERRUPTED',finished=?,log=?,sha256=?
                WHERE id=? AND status='RUNNING'""", (time.time(), relative, sha, row["id"]))


def skip_counts(path):
    # unittest's summary and node's TAP footer are distinct formats.
    skips = todos = 0
    with path.open("rt", encoding="utf-8", errors="replace") as stream:
        for line in stream:
            for field in re.finditer(r"\bskipped=(\d+)\b", line) if line.startswith("OK (") else ():
                skips += int(field.group(1))
            match = re.fullmatch(r"\s*#\s+(skipped|todo)\s+(\d+)\s*", line)
            if match:
                if match[1] == "skipped":
                    skips += int(match[2])
                else:
                    todos += int(match[2])
    return skips, todos


def run_fixture(case, child_env, stream):
    kwargs = dict(cwd=ROOT, env=child_env, stdin=subprocess.DEVNULL,
                  stdout=stream, stderr=subprocess.STDOUT)
    argv=case.argv
    if case.scope=="chrome" and child_env.get("RPSUITE_LCOV_DIR"):
        report=Path(child_env["RPSUITE_LCOV_DIR"])/(case.name+".info")
        argv=(argv[0],"--experimental-test-coverage","--test-reporter=tap","--test-reporter-destination=stdout",
              "--test-reporter=lcov","--test-reporter-destination="+str(report),*argv[1:])
    if os.name == "nt":
        sys.path.insert(0, str(ROOT / "apps/windows/agent"))
        try:
            from rp_local_agent.windows_exec_job import execute
            _, code, timed_out = execute(argv, timeout=case.timeout, **kwargs)
            return code, timed_out
        finally:
            sys.path.pop(0)
    process = subprocess.Popen(argv, start_new_session=True, **kwargs)
    try:
        return process.wait(timeout=case.timeout), False
    except subprocess.TimeoutExpired:
        try:
            os.killpg(process.pid, signal.SIGKILL)
        except ProcessLookupError:
            pass
        return process.wait(timeout=10), True
    except BaseException:
        try:
            os.killpg(process.pid, signal.SIGKILL)
        except ProcessLookupError:
            pass
        process.wait(timeout=10)
        raise


def case_lock(state, fingerprint, name):
    identity = sha256(f"{fingerprint}:{name}".encode()).hexdigest()
    return state / "locks" / f"{identity}.lock"


def execute_case(state, fingerprint, case, retry_failed):
    try:
        with lease(case_lock(state, fingerprint, case.name)):
            recover_interrupted(state, fingerprint, case.name)
            previous = latest(state, fingerprint, case.name)
            if reusable(state, previous):
                return cached_status(previous)
            if previous and previous["status"] in TERMINAL_ERRORS and not retry_failed:
                return previous["status"]

            attempt = record_start(state, fingerprint, case.name)
            relative_log = Path("logs") / f"{attempt:08d}-{case.name}.log"
            log = state / relative_log
            log.parent.mkdir(exist_ok=True)
            child_env = fixture_env()
            code = None
            with log.open("xb") as stream:
                try:
                    code, timed_out = run_fixture(case, child_env, stream)
                    status = "TIMEOUT" if timed_out else ("PASS" if code == 0 else "FAIL")
                    if timed_out:
                        stream.write(f"\nTimed out after {case.timeout:g} seconds.\n".encode())
                except OSError as exc:
                    stream.write(f"\nCould not execute fixture: {type(exc).__name__} errno={exc.errno} winerror={getattr(exc, 'winerror', None)}\n".encode())
                    status = "BLOCKED"
                except Exception as exc:
                    stream.write(f"\nFixture supervision error: {type(exc).__name__}\n".encode())
                    status = "ERROR"
            if os.name == "nt":
                sys.path.insert(0, str(ROOT / "apps/windows/agent"))
                try:
                    from rp_local_agent.windows_exec_job import wait_logs_released
                    wait_logs_released((log,))
                except Exception:
                    status = "ERROR"
                finally:
                    sys.path.pop(0)
            skips, todos = skip_counts(log)
            if status == "PASS" and (skips or todos):
                status = "PASS_WITH_SKIPS"
            with closing(connection(state)) as db, db:
                db.execute("""UPDATE attempts SET status = ?, finished = ?, exit_code = ?,
                    log = ?, sha256 = ?, skips = ?, todos = ? WHERE id = ?""",
                    (status, time.time(), code, relative_log.as_posix(), digest(log), skips, todos, attempt))
            return status
    except Busy:
        return "BUSY"


def catalog():
    python = sys.executable
    php = os.environ.get("RPSUITE_PHP", "php")
    cases = [
        Case("workflow-index", "wordpress", (python, "-B", "tools/workflow_index.py")),
        Case("chatgpt-distribution", "distribution",
             (python, "-B", "tests/integration/test_chatgpt_distribution.py")),
        Case("oauth-refresh", "wordpress",
             (python, "-B", "tests/integration/test-oauth-refresh.py"), 180),
        Case("local-effect-wire", "distribution",
             (python, "-B", "tests/integration/test_local_effect_wire.py", php, WP), 180),
        Case("qa-self", "distribution",
             (python, "-B", "-m", "unittest", "discover", "-s", "tests/qa", "-v"), 180),
    ]
    for name in (
        "admin-work-recovery", "admission", "browser-status-page", "capability-inventory", "compiler-aliases",
        "compound-routing",
        "core-maintenance", "frontend-native-idempotency", "gateway-continuity", "gateway-worker",
        "playwright-route", "workflow-catalog", "workflow-continuity", "workflow-dry-run",
    ):
        args = (WP, WP) if name == "playwright-route" else (WP,)
        cases.append(Case(name, "wordpress",
                          (php, "-n", f"tests/integration/test-{name}.php", *args)))
    cases.append(Case("term-meta", "wordpress",
                      (php, "-n", "tests/integration/test_term_meta.php", WP)))
    for path in sorted((ROOT / "tests/windows").glob("test_*.py")):
        name = path.stem.removeprefix("test_")
        cases.append(Case(name, "windows", (python, "-B", "-m", "unittest", "discover",
                          "-s", "tests/windows", "-p", path.name, "-v"), 180))
    for path in sorted((ROOT / "apps/chrome/tests").glob("*.test.mjs")):
        name = path.name.removesuffix(".test.mjs")
        cases.append(Case(name, "chrome", ("node", "--test",
                          path.relative_to(ROOT).as_posix()), 180))
    from qa_campaign import SCENARIOS, PREFIX
    for name in SCENARIOS:
        cases.append(Case(PREFIX + name, "distribution",
                          (python, "-B", "tests/integration/test_reliability_scenarios.py", name), 60))
    names = [case.name for case in cases]
    if len(set(names)) != len(names):
        raise ValueError("duplicate QA case name")
    return cases


def package_inputs():
    packages = []
    for package in distributions():
        name = package.metadata["Name"]
        if not name:
            continue
        files = []
        for relative in package.files or ():
            path = Path(package.locate_file(relative))
            if path.suffix in (".pyc", ".pyo"):
                continue
            files.append((str(relative), digest(path) if path.is_file() else None))
        packages.append((name, package.version, sorted(files)))
    return sorted(packages)


def fingerprints(cases):
    """Hash actual checkout bytes, including edited and untracked source inputs."""
    paths = subprocess.check_output(
        ["git", "-C", str(ROOT), "ls-files", "-z", "--cached", "--others", "--exclude-standard"]
    ).decode("utf-8").split("\0")
    contents = {
        rel: digest(ROOT / rel) if (ROOT / rel).is_file() else None
        for rel in sorted(set(paths)) if rel
    }
    scope_inputs = {
        scope: [(rel, signature) for rel, signature in contents.items()
                if any(rel == prefix or rel.startswith(prefix + "/") for prefix in (*prefixes, *COMMON_INPUTS))]
        for scope, prefixes in SCOPE_PATHS.items()
    }
    executables = {}
    child_env = fixture_env()
    # PHP is also an indirect dependency of the HTTP/Python integration cases.
    tools = {case.argv[0] for case in cases}
    tools.add(os.environ.get("RPSUITE_PHP", "php"))
    for name in tools:
        path = shutil.which(name)
        if path:
            result = subprocess.run([path, "--version"], env=child_env, capture_output=True,
                                    timeout=10, check=False)
            executables[name] = (path, digest(Path(path)), result.returncode,
                                 result.stdout.hex(), result.stderr.hex())
        else:
            executables[name] = None
    env = sorted(child_env.items())
    packages = package_inputs()
    base = Path(sys._base_executable)
    runtime = (sys.version, platform.platform(), sys.prefix, sys.base_prefix,
               digest(base) if base.is_file() else None)
    seven_zip = os.environ.get("RPSUITE_7ZIP")
    archive_tool = digest(Path(seven_zip)) if seven_zip and Path(seven_zip).is_file() else None
    return {
        case.name: sha256(json.dumps([
            scope_inputs[case.scope], executables[case.argv[0]], env, runtime,
            executables.get(os.environ.get("RPSUITE_PHP", "php")) if case.scope in ("wordpress", "distribution") else None,
            packages if case.argv[0] == sys.executable else [],
            archive_tool if case.name == "archive_effect" else None,
            case.argv, case.timeout,
        ], sort_keys=True).encode()).hexdigest()
        for case in cases
    }


def run(state, cases, workers, limit, retry_failed):
    with lease(state / "coordinator.lock"):
        initialize(state)
        identities = fingerprints(cases)
        started = time.time()
        pending = []
        for case in cases:
            receipt = latest(state, identities[case.name], case.name)
            if reusable(state, receipt):
                continue
            if receipt and receipt["status"] in TERMINAL_ERRORS and not retry_failed:
                continue
            pending.append(case)
        batch = pending[:limit]
        executed = {}
        if batch:
            with ProcessPoolExecutor(max_workers=min(workers, len(batch))) as pool:
                futures = {
                    pool.submit(execute_case, state, identities[case.name], case, retry_failed): case
                    for case in batch
                }
                for future in as_completed(futures):
                    name = futures[future].name
                    try:
                        executed[name] = future.result()
                    except Exception as exc:
                        executed[name] = "ERROR"
                        print(f"{name} worker error: {type(exc).__name__}", file=sys.stderr, flush=True)
                    print(f"{name} {executed[name]}", file=sys.stderr, flush=True)

        updated = fingerprints(cases)
        changed = {name for name, fingerprint in identities.items() if updated[name] != fingerprint}
        with closing(connection(state)) as db, db:
            db.executemany("""UPDATE attempts SET status = 'INVALIDATED'
                WHERE fingerprint = ? AND name = ? AND started >= ? AND status IN ('PASS','PASS_WITH_SKIPS')""",
                [(identities[name], name, started) for name in changed])
        report = []
        for case in cases:
            fingerprint = identities[case.name]
            receipt = latest(state, fingerprint, case.name)
            if case.name in changed:
                status = "INPUTS_CHANGED"
            elif reusable(state, receipt):
                status = executed[case.name] if executed.get(case.name) in SUCCESS_STATES else cached_status(receipt)
            elif receipt and receipt["status"] in TERMINAL_ERRORS:
                status = receipt["status"]
            else:
                status = executed.get(case.name, "PENDING")
            report.append({"case": case.name, "scope": case.scope, "fingerprint": fingerprint,
                           "status": status, "receipt": receipt})
        return report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--state", type=Path)
    parser.add_argument("--list", action="store_true", help="List source fixtures and explicitly deferred entry points")
    parser.add_argument("--case", action="append", help="Select an exact case name (repeatable)")
    parser.add_argument("--report", type=Path, help="Write a new JSON report without replacing an earlier wave")
    parser.add_argument("--workers", type=int, default=4, choices=range(1, 9))
    parser.add_argument("--limit", type=int)
    parser.add_argument("--scope", action="append", choices=SCOPE_PATHS)
    parser.add_argument("--retry-failed", action="store_true")
    args = parser.parse_args()
    if args.limit is not None and args.limit < 1:
        parser.error("--limit must be positive")
    all_cases = catalog()
    if args.case and not set(args.case).issubset({case.name for case in all_cases}):
        parser.error("unknown --case")
    cases = [case for case in all_cases if (not args.scope or case.scope in args.scope)
             and (not args.case or case.name in args.case)]
    if not cases:
        parser.error("no fixtures match")
    if args.list:
        from dataclasses import asdict
        print(json.dumps({"cases": [asdict(case) for case in cases], "deferred": DEFERRED}, indent=2))
        return 0
    if args.state is None:
        parser.error("--state is required unless --list is used")
    state = args.state.resolve()
    if state.is_relative_to(ROOT):
        parser.error("--state must be outside the source checkout")
    if args.report and (args.report.exists() or args.report.resolve().is_relative_to(ROOT)):
        parser.error("--report must be a new path outside the source checkout")
    try:
        report = run(state, cases, args.workers, args.limit, args.retry_failed)
    except Busy:
        print("Another QA coordinator is active for this state directory.", file=sys.stderr)
        return 75
    from collections import Counter
    counts = dict(Counter(row["status"] for row in report))
    rendered = json.dumps({"evidence_level": "source_fixture", "counts": counts,
                           "case_count": len(report), "deferred": DEFERRED, "cases": report}, indent=2)
    if args.report:
        with args.report.open("x", encoding="utf-8", newline="\n") as stream:
            stream.write(rendered + "\n")
        print(json.dumps({"report": str(args.report), "counts": counts}), file=sys.stderr)
    else:
        print(rendered)
    statuses = set(counts)
    if statuses & (TERMINAL_ERRORS | {"INPUTS_CHANGED"}):
        return 1
    return 3 if statuses & {"PENDING", "BUSY", "RUNNING"} else 0


if __name__ == "__main__":
    raise SystemExit(main())
