"""Run a correlated acceptance journey on a fresh RpSuite staging environment."""
import argparse
from base64 import b64decode
from contextlib import ExitStack
from datetime import datetime, timezone
from hashlib import file_digest, sha256
import json
import http.cookiejar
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
from urllib.error import HTTPError
from urllib.request import build_opener, HTTPRedirectHandler, HTTPCookieProcessor, ProxyHandler, Request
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


class StoreSession:
    """Actual anonymous WooCommerce Store API session; only disposable loopback."""
    def __init__(self,site):
        target=urlsplit(site)
        require(target.scheme=="http" and target.hostname=="127.0.0.1" and target.port,"invalid store origin")
        self.site=site
        self.opener=build_opener(ProxyHandler({}),NoRedirect(),HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.token=None
    def request(self,route,body=None):
        require(route.startswith("/wc/store/v1/"),"invalid fixture Store API path")
        url=self.site+"/?"+urlencode({"rest_route":route})
        headers={"Accept":"application/json","Content-Type":"application/json"}
        if self.token:headers["Cart-Token"]=self.token
        request=Request(url,data=None if body is None else json.dumps(body).encode(),headers=headers)
        try:response=self.opener.open(request,timeout=30)
        except HTTPError as exc:response=exc
        with response:
            token=response.headers.get("Cart-Token")
            if token:self.token=token
            return response.status,json.loads(response.read(4*1024*1024))

def check(report,name,oracle,details=None):
    report.setdefault("functional_checks",{})[name]={"pass":True,"oracle":oracle,"details":details or {}}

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
    if args.expect_source:
        require(report["distribution_source"]==args.expect_source,"Distribution source is not exact candidate")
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
        check(report,"woocommerce-product","independent real HTTP Store API product and price")
        report["phase"]="checkout"
        cart=StoreSession(site)
        code,initial=cart.request("/wc/store/v1/cart")
        require(code==200 and cart.token and initial["items"]==[],"anonymous cart not initialized")
        code,denied=cart.request("/wc/store/v1/cart/add-item",{"id":seed["product_id"],"quantity":999})
        require(code>=400,"stock limit accepted")
        code,empty=cart.request("/wc/store/v1/cart")
        require(code==200 and empty["items"]==[],"failed cart mutation persisted")
        code,added=cart.request("/wc/store/v1/cart/add-item",{"id":seed["product_id"],"quantity":2})
        require(code in (200,201) and len(added["items"])==1 and added["items"][0]["id"]==seed["product_id"] and added["items"][0]["quantity"]==2,"cart add failed")
        address={"first_name":"Synthetic","last_name":"QA","company":"","address_1":"1 Fixture Street","address_2":"","city":"Boston","state":"MA","postcode":"02108","country":"US","email":"qa@example.invalid","phone":"6175550100"}
        code,order=cart.request("/wc/store/v1/checkout",{"billing_address":address,"shipping_address":{k:v for k,v in address.items() if k not in ("email","phone")},"payment_method":"cod","payment_data":[]})
        require(code in (200,201) and isinstance(order.get("order_id"),int) and order["order_id"]>0,"checkout did not create an order: "+str(code)+" "+str(order.get("code","")))
        stored=fixture("order",str(order["order_id"]),str(seed["product_id"]))
        require(stored["id"]==order["order_id"] and stored["product_id"]==seed["product_id"] and stored["quantity"]==2 and stored["method"]=="cod","independent order readback")
        require(float(stored["total"])==34.90 and stored["stock"]==3 and stored["stock_reduced"] and stored["status"] in ("processing","completed","on-hold"),"persisted total/stock/state mismatch: "+str(stored))
        check(report,"woocommerce-checkout","real HTTP cart, stock denial and COD checkout plus separate PHP database readback",stored)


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

        def payload(action,arguments,key=None):
            data={"device":pairing["device_id"],"input":arguments}
            data["plan"]=sha256(json.dumps([action,data],sort_keys=True,separators=(",",":")).encode()).hexdigest()
            data["key"]=key or secrets.token_hex(32)
            return data
        def submit(action, arguments, identity=None):
            report["phase"] = action
            request=identity or payload(action,arguments)
            queued = fixture("queue", action, body=request)
            require(not queued.get("error") and not queued["replay"],"new task did not queue: "+str(queued.get("error","unexpected replay")))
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
        check(report,"wp-local-read","paired real Local process, WordPress durable task, exact file bytes")
        target=workspace/"mutation.txt"
        submit("local.fs.write",{"path":str(target),"data":"before"})
        require(target.read_bytes()==b"before","queued write did not persist bytes")
        args_append={"path":str(target),"data":"!"}
        identity=payload("local.fs.append",args_append)
        submit("local.fs.append",args_append,identity)
        original=report["tasks"]["local.fs.append"]["id"]
        require(target.read_bytes()==b"before!","queued append not observed")
        repeat=fixture("queue","local.fs.append",body=identity)
        require(repeat=={"task_id":original,"replay":True},"idempotent identity not retained")
        conflict=fixture("queue","local.fs.append",body=payload("local.fs.append",{"path":str(target),"data":"wrong"},identity["key"]))
        require(conflict=={"error":"task_idempotency_payload_conflict","task_id":original},"conflicting identity was not denied")
        require(target.read_bytes()==b"before!","duplicate or conflicting task mutated bytes")
        stop(worker,state/"controller-stop.request")
        require(worker.poll() is not None,"old Local process still alive")
        (state/"controller-stop.request").unlink(missing_ok=True)
        worker=start(stack,[python,"-B","-c",entry,deps],scratch,env,"local-restart",state/"controller-stop.request")
        await_tcp(worker,agent_port)
        health=json.loads(read_url(agent+"/health"))
        require(health["wordpress_paired"] and health["release_version"]==expected_release,"pairing not persisted on restart")
        repeat=fixture("queue","local.fs.append",body=identity)
        require(repeat=={"task_id":original,"replay":True},"replay not persisted on restart")
        hashed=submit("local.fs.hash",{"path":str(target)})
        require(hashed["digest"]==sha(target) and target.read_bytes()==b"before!","restart/replay changed bytes")
        check(report,"wp-local-mutation-restart","real WordPress queue, filesystem readback, identity conflict, Local restart and no duplicate")
        report["phase"] = "chromium_readback"
        observed = json.loads(run([python, "-B", BROWSER, deps, scratch / "browser-only", seed["url"]],
                                  scratch, env))
        require(observed["status"] == 200 and seed["marker"] in observed["title"], "Chromium did not render the seeded product")
        require(observed["url"] == seed["url"], "Chromium changed the requested product URL")
        require(seed["marker"].encode() in read_url(seed["url"]), "Independent HTTP readback did not match Chromium")
        check(report,"woocommerce-browser","actual packaged Local Chromium rendering and independent HTTP readback")
        report["readback"] = {"status": observed["status"], "title": observed["title"],
                              "source": "WooCommerce Store API, packaged Local Chromium, independent HTTP"}
    report["phase"] = "complete"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("distribution", "wordpress", "woocommerce", "php", "mariadb", "chromium", "output"):
        parser.add_argument("--" + name, type=lambda value: Path(value).resolve(), required=True)
    parser.add_argument("--expect-local", required=True)
    parser.add_argument("--expect-source")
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
