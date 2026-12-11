"""Run a correlated acceptance journey on a fresh RpSuite staging environment."""
import argparse
from base64 import b64decode
from contextlib import ExitStack
from datetime import datetime, timezone
from hashlib import file_digest
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import subprocess
from tempfile import TemporaryDirectory
import time
from urllib.parse import urlencode, urlsplit
from urllib.request import build_opener, HTTPRedirectHandler, ProxyHandler, Request
from zipfile import ZipFile

FIXTURE = Path(__file__).with_name("wordpress.php")
BROWSER = Path(__file__).with_name("browser.py")
NO_WINDOW = getattr(subprocess, "CREATE_NO_WINDOW", 0)


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def sha(path):
    with path.open("rb") as stream:
        return file_digest(stream, "sha256").hexdigest()


def port():
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def read_url(url, payload=None):
    target = urlsplit(url)
    require(target.scheme == "http" and target.hostname == "127.0.0.1"
            and target.port and not target.username and not target.password,
            "The staging runner can contact only explicit IPv4 loopback ports")
    data = json.dumps(payload).encode() if payload is not None else None
    request = Request(url, data=data, headers={"Content-Type": "application/json"})
    with build_opener(ProxyHandler({}), NoRedirect()).open(request, timeout=10) as response:
        return response.read(8 * 1024 * 1024)


def run(argv, cwd, env, stdin=None, timeout=150):
    proc = subprocess.run(argv, cwd=cwd, env=env, input=stdin, encoding="utf-8", errors="replace",
                          capture_output=True, creationflags=NO_WINDOW, timeout=timeout)
    if proc.returncode:
        # Arguments and stdout may include ephemeral fixture credentials.
        message = [line for line in (proc.stdout + "\n" + proc.stderr).splitlines()
                   if line.strip() and not line.startswith("RPSUITE ")]
        primary = next((line for line in message if "Fatal error" in line or "Uncaught" in line), None)
        raise RuntimeError(f"{Path(argv[0]).name} exit {proc.returncode}: {primary or ' | '.join(message[-4:])}")
    return proc.stdout


def start(stack, argv, directory, env, name, stop_file=None):
    stream = stack.enter_context((directory / f"{name}.log").open("xb"))
    proc = subprocess.Popen(argv, cwd=directory, env=env, stdout=stream, stderr=subprocess.STDOUT,
                            creationflags=NO_WINDOW)
    stack.callback(stop, proc, stop_file)
    return proc


def stop(proc, stop_file):
    if proc.poll() is not None:
        return
    if stop_file:
        stop_file.touch()
        try:
            proc.wait(timeout=12)
            return
        except subprocess.TimeoutExpired:
            pass
    proc.terminate()
    try:
        proc.wait(timeout=10)
    except subprocess.TimeoutExpired:
        proc.kill()
        proc.wait(timeout=10)


def await_tcp(proc, selected_port):
    until = time.monotonic() + 40
    while time.monotonic() < until:
        require(proc.poll() is None, f"Service exited before listening on {selected_port}")
        try:
            with socket.create_connection(("127.0.0.1", selected_port), timeout=.5):
                return
        except OSError:
            time.sleep(.2)
    raise RuntimeError(f"Service did not listen on {selected_port}")


def install_wordpress(args, scratch, site, database_port, password):
    wp = scratch / "wordpress"
    wp.mkdir()
    for name in ("wp-admin", "wp-includes"):
        shutil.copytree(args.wordpress / name, wp / name)
    for name in ("index.php", "wp-blog-header.php", "wp-load.php", "wp-settings.php", "wp-cron.php"):
        shutil.copyfile(args.wordpress / name, wp / name)
    for name in ("themes",):
        shutil.copytree(args.wordpress / "wp-content" / name, wp / "wp-content" / name)
    plugins = wp / "wp-content/plugins"
    plugins.mkdir()
    shutil.copytree(args.woocommerce, plugins / "woocommerce")
    package = args.distribution / "RpSuite-WordPress.zip"
    with ZipFile(package) as archive:
        for entry in archive.infolist():
            require(entry.filename.startswith("rpsuite-unified-control/")
                    and (plugins / entry.filename).resolve().is_relative_to(plugins),
                    "Unexpected WordPress archive path")
        archive.extractall(plugins)
    values = {"DB_NAME": "rpsuite_acceptance", "DB_USER": "root", "DB_PASSWORD": password,
              "DB_HOST": f"127.0.0.1:{database_port}", "DB_CHARSET": "utf8mb4", "DB_COLLATE": "",
              "WP_ENVIRONMENT_TYPE": "local", "WP_HOME": site, "WP_SITEURL": site}
    config = ["<?php", *(f"define('{key}','{value}');" for key, value in values.items()),
              "define('DISABLE_WP_CRON',true); define('WP_HTTP_BLOCK_EXTERNAL',true);",
              "define('AUTOMATIC_UPDATER_DISABLED',true); define('DISALLOW_FILE_MODS',true);",
              f"$_SERVER['HTTP_HOST'] ??= '{urlsplit(site).netloc}';",
              "$_SERVER['REQUEST_URI'] ??= '/'; $table_prefix='qa_';",
              "if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');",
              "require ABSPATH . 'wp-settings.php';"]
    (wp / "wp-config.php").write_text("\n".join(config), encoding="utf-8")
    mu = wp / "wp-content/mu-plugins"
    mu.mkdir()
    (mu / "qa-isolation.php").write_text("<?php\nadd_filter('pre_wp_mail', static fn()=>true);\n",
                                       encoding="ascii")
    return wp


def accept(args, scratch, report):
    delivery = args.distribution
    deps = delivery / "Dipendenze"
    rows = (deps / "SHA256SUMS.txt").read_text(encoding="utf-8").splitlines()
    report["distribution_source"] = (deps / "RELEASE-SOURCE.txt").read_text(encoding="ascii").strip()
    report["distribution_manifest_sha256"] = sha(deps / "SHA256SUMS.txt")
    if (delivery / ".git").exists():
        report["distribution_sha"] = subprocess.check_output(
            ["git", "-C", delivery, "rev-parse", "HEAD"], encoding="ascii").strip()
    manifest = {}
    for row in rows:
        digest, name = row.split("  ", 1)
        file = (delivery / name).resolve()
        require(file.is_relative_to(delivery) and name not in manifest and sha(file) == digest,
                f"Distribution checksum mismatch: {name}")
        manifest[name] = digest
    for name in ("RpSuite-WordPress.zip", "Setup.exe", "RpSuite-Local.exe"):
        require(name in manifest, f"Required package missing: {name}")
    report["package_sha256"] = manifest["RpSuite-WordPress.zip"]
    runtime, = (deps / "runtime").glob("windows-x64-*")
    python = runtime / "python.exe"
    release_match = re.search(r"^__release__ = ['\"]([^'\"]+)['\"]",
                              (deps / "rp_local_agent/__init__.py").read_text(encoding="utf-8"), re.MULTILINE)
    require(release_match is not None, "Local release identifier missing")
    expected_release = release_match[1]
    require(expected_release == args.expect_local, "Wrong distribution version")
    report["phase"] = "install_staging"
    db_port, web_port, agent_port = port(), port(), port()
    require(len({db_port, web_port, agent_port}) == 3, "Loopback port allocation collided")
    site = f"http://127.0.0.1:{web_port}"
    agent = f"http://127.0.0.1:{agent_port}"
    state = scratch / "local-state"
    workspace = scratch / "local-workspace"
    state.mkdir()
    workspace.mkdir()
    env = dict(os.environ, RPSUITE_STATE_ROOT=str(state), RPSUITE_ALLOWED_ROOT=str(workspace),
               RPSUITE_PORT=str(agent_port), RPSUITE_BROWSER_EXECUTABLE=str(args.chromium),
               PYTHONUTF8="1", NO_PROXY="127.0.0.1,localhost")
    password = secrets.token_hex(24)
    db = scratch / "database"
    maria = args.mariadb
    wp = install_wordpress(args, scratch, site, db_port, password)
    php = [args.php, "-n", "-d", f"extension_dir={args.php.parent / 'ext'}",
           "-d", "memory_limit=512M", "-d", "display_errors=stderr", "-d", "log_errors=1", "-d", "error_reporting=-1"]
    for ext in ("mysqli", "curl", "mbstring", "openssl", "fileinfo", "gd", "zip", "intl"):
        if (args.php.parent / "ext" / f"php_{ext}.dll").is_file():
            php += ["-d", f"extension={ext}"]

    def fixture(mode, *params, body=None):
        output = run([*php, FIXTURE, wp, mode, *params], scratch, env,
                     None if body is None else json.dumps(body))
        line, = [line[8:] for line in output.splitlines() if line.startswith("RPSUITE ")]
        return json.loads(line)

    with ExitStack() as stack:
        run([maria / "mariadb-install-db.exe", f"--datadir={db}", f"--port={db_port}",
             f"--password={password}", "--silent"], scratch, env)
        server = start(stack, [maria / "mariadbd.exe", "--no-defaults", f"--basedir={maria.parent}",
                               f"--datadir={db}", "--bind-address=127.0.0.1", f"--port={db_port}",
                               "--skip-log-bin"], scratch, env, "mariadb")
        await_tcp(server, db_port)
        run([maria / "mariadb.exe", "--no-defaults", "-h", "127.0.0.1", "-P", str(db_port), "-u", "root",
             "--execute=CREATE DATABASE rpsuite_acceptance CHARACTER SET utf8mb4"], scratch,
            dict(env, MYSQL_PWD=password))
        report["phase"] = "activate_wordpress_woocommerce_rpsuite"
        require(fixture("install")["installed"], "WordPress activation failed")
        report["phase"] = "seed_woocommerce"
        seed = fixture("seed")
        report["versions"] = {key: seed[key] for key in ("wordpress", "woocommerce", "plugin")}
        wp_http = start(stack, [*php, "-S", f"127.0.0.1:{web_port}", "-t", wp], scratch, env, "wordpress")
        await_tcp(wp_http, web_port)
        report["phase"] = "woocommerce_readback"
        query = urlencode({"rest_route": f"/wc/store/v1/products/{seed['product_id']}"})
        product_bytes = read_url(site + "/?" + query)
        api = json.loads(product_bytes)
        require(api["id"] == seed["product_id"] and api["name"] == seed["marker"], "WooCommerce did not return the seeded item")
        require(api["prices"]["price"] == "1745", "WooCommerce did not return the seeded price")
        report["product_id"] = api["id"]

        report["phase"] = "pair_local"
        entry = "import sys; sys.path.insert(0,sys.argv.pop(1)); from rp_local_agent.main import run; raise SystemExit(run())"
        worker = start(stack, [python, "-B", "-c", entry, deps], scratch, env, "local",
                       state / "controller-stop.request")
        await_tcp(worker, agent_port)
        health = json.loads(read_url(agent + "/health"))
        require(health["release_version"] == expected_release and not health["wordpress_paired"],
                "Unexpected Local build or pre-existing pairing")
        pairing = json.loads(read_url(agent + "/agent/wordpress/pair", {
            "site_url": site, "api_base": seed["api_base"], "code": seed["pairing_code"],
            "name": "RpSuite acceptance runner",
        }))
        require(pairing["ok"], "Real WordPress pairing failed")
        report["versions"]["local"] = health["release_version"]
        report["versions"]["playwright"] = health["browser"]["playwright_version"]
        report["tasks"] = {}

        def submit(action, arguments):
            report["phase"] = action
            queued = fixture("queue", action, body={"device": pairing["device_id"], "input": arguments})
            task_id = queued["task_id"]
            record = report["tasks"][action] = {"id": task_id}
            deadline = time.monotonic() + 65
            while time.monotonic() < deadline:
                receipt = fixture("receipt", task_id)
                require(receipt["task_uuid"] == task_id and receipt["device_uuid"] == pairing["device_id"],
                        "WordPress changed task or executor identity")
                status = receipt["status"].lower()
                record["status"] = status
                if status == "completed":
                    return receipt["result"]
                require(status not in {"failed", "cancelled", "expired", "blocked", "dead_letter"},
                        f"WordPress task returned {status}: {receipt.get('error')}")
                time.sleep(1)
            raise RuntimeError(f"No terminal receipt for {task_id}; do not resubmit")

        status = submit("local.status", {})
        require(status["release_version"] == expected_release, "WordPress task reached the wrong Local version")
        exported = workspace / "product.json"
        exported.write_bytes(product_bytes)
        readback = submit("local.fs.read", {"path": str(exported), "encoding": "base64",
                                            "expected_sha256": sha(exported), "max_bytes": 32768})
        require(readback["sha256"] == sha(exported) and not readback["truncated"]
                and b64decode(readback["content"], validate=True) == product_bytes,
                "The WordPress job did not read back the exported product bytes")
        report["product_export_sha256"] = sha(exported)
        report["phase"] = "chromium_readback"
        observed = json.loads(run([python, "-B", BROWSER, deps, scratch / "browser-only", seed["url"]],
                                  scratch, env))
        require(observed["status"] == 200 and seed["marker"] in observed["title"], "Chromium did not render the seeded product")
        require(observed["url"] == seed["url"], "Chromium changed the requested product URL")
        require(seed["marker"].encode() in read_url(seed["url"]), "Independent HTTP readback did not match Chromium")
        report["readback"] = {"status": observed["status"], "title": observed["title"],
                              "source": "WooCommerce Store API, packaged Local Chromium, independent HTTP"}
    report["phase"] = "complete"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("distribution", "wordpress", "woocommerce", "php", "mariadb", "chromium", "output"):
        parser.add_argument("--" + name, type=lambda value: Path(value).resolve(), required=True)
    parser.add_argument("--expect-local", required=True)
    args = parser.parse_args()
    require(not args.output.exists() and not args.output.is_relative_to(args.distribution),
            "Use a new report directory outside the distribution")
    args.output.mkdir(parents=True)
    report = {"started_utc": datetime.now(timezone.utc).isoformat(), "phase": "verify_distribution",
              "state": "failed", "environment": "local-only disposable WordPress / WooCommerce / Windows / Chromium",
              "pending": ["ChatGPT OAuth session", "Native Messaging extension", "complete functional acceptance"]}
    try:
        with TemporaryDirectory(prefix="rpsuite-system-", dir=args.output.parent, ignore_cleanup_errors=True) as directory:
            accept(args, Path(directory), report)
        report["state"] = "passed"
    except Exception as error:
        report["error"] = f"{type(error).__name__}: {error}"
    finally:
        (args.output / "result.json").write_text(json.dumps(report, indent=2, ensure_ascii=False) + "\n",
                                                encoding="utf-8")
        print(f"{report['state']}: {report['phase']} ({args.output / 'result.json'})")
    return 0 if report["state"] == "passed" else 1


if __name__ == "__main__":
    raise SystemExit(main())
