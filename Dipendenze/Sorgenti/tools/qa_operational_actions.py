"""Independent public MCP operations on an unmodified canonical extension."""
from contextlib import contextmanager
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import re
import secrets
import socket
import subprocess as sp
import tempfile
import threading
import time
import urllib.error
import urllib.parse

from qa_operational import REPO, EXTRA_DEFINITIONS, EXTRA_PREFIX, digest, require, file_digest
from qa_operational_browser import unpack, tree, authorize, request


@contextmanager
def site():
    hits = []
    class Handler(BaseHTTPRequestHandler):
        def do_GET(self):
            hits.append(self.path)
            nonce = self.path.rsplit("/", 1)[-1]
            if not re.fullmatch(r"[a-f0-9]{32}", nonce):
                self.send_error(404)
                return
            if self.path.startswith("/redirect/"):
                self.send_response(302)
                self.send_header("Location", "/target/" + nonce)
                self.end_headers()
                return
            marker = secrets.token_hex(16)
            body = ("<!doctype html><title>" + nonce + "</title><h1>" + nonce
                    + "</h1><input id='field' value='initial'>"
                    + "<button id='key'>Key target</button>"
                    + "<div id='scrollbox' style='height:80px;width:100px;overflow:auto'>"
                    + "<div style='height:700px;width:700px'></div></div>"
                    + "<script>window.docMarker='" + marker + "';window.inputEvents=0;window.presses=0;"
                    + "document.querySelector('#field').addEventListener('input',()=>window.inputEvents++);"
                    + "document.querySelector('#key').addEventListener('keydown',e=>{"
                    + "if(e.key==='Enter'){window.presses++;fetch('/pressed/" + nonce
                    + "',{method:'POST'});}});</script>").encode()
            self.send_response(200)
            self.send_header("Content-Type", "text/html; charset=utf-8")
            self.send_header("Cache-Control", "no-store")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
        def do_POST(self):
            hits.append(self.path)
            self.send_response(204)
            self.end_headers()
        def log_message(self, *args):
            pass
    server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    try:
        yield f"http://127.0.0.1:{server.server_port}", hits
    finally:
        server.shutdown()
        server.server_close()
        thread.join(timeout=5)


def job_view(value):
    return {"job_id": value["job_id"], "terminal": value["terminal"],
            "status": value["status"], "result": value.get("result")}


def collect_batch(identity, run, mode):
    from playwright.sync_api import sync_playwright
    with tempfile.TemporaryDirectory(prefix="rpsuite-operations-") as temp, site() as (origin, hits):
        work = Path(temp)
        gateway_zip = REPO / "Dipendenze/RpConnector-Gateway.zip"
        chrome_zip = REPO / f"Dipendenze/RpSuite-Chrome-{identity['browser_version']}.zip"
        for archive in (gateway_zip, chrome_zip):
            require(file_digest(archive) == identity["packages"][archive.relative_to(REPO).as_posix()],
                    "canonical archive changed")
        unpack(gateway_zip, work, "standalone-gateway")
        extension_sha = unpack(chrome_zip, work, "BrowserExtension")
        gateway, extension = work / "standalone-gateway", work / "BrowserExtension"
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        gw_origin = f"http://127.0.0.1:{port}"
        endpoint = gw_origin + "/index.php"
        env = {k: v for k, v in os.environ.items() if not k.startswith(("RPSUITE_", "GITHUB_TOKEN", "GH_TOKEN"))}
        env.update(RPSUITE_GATEWAY_STATE_DIR=str(work / "private"), RPSUITE_GATEWAY_TEST_LOOPBACK="1")
        if mode == "wordpress-offline":
            env.update(RPSUITE_WORDPRESS_MCP_URL="https://127.0.0.1:9/wp-json/prstudio-unified/v1/mcp",
                       RPSUITE_WORDPRESS_BRIDGE_SECRET=secrets.token_hex(32))

        def provision(command, *args):
            return json.loads(sp.check_output(["php", str(gateway / "provision-resident-gateway.php"),
                command, f"--document-root={gateway}", *args], env=env, timeout=30))

        def start(log):
            proc = sp.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(gateway),
                             str(gateway / "index.php")], env=env, stdout=log, stderr=log)
            try:
                for _ in range(60):
                    try:
                        if request(endpoint)[0] == 401:
                            return proc
                    except (OSError, urllib.error.URLError):
                        pass
                    time.sleep(.1)
                raise RuntimeError("gateway did not start")
            except BaseException:
                proc.terminate()
                proc.wait(timeout=10)
                raise

        provision("init", f"--public-url={endpoint}")
        cases, errors = {}, {}
        with (work / "gateway.log").open("w") as log:
            service = start(log)
            before_pid = service.pid
            try:
                owner = authorize(endpoint, gw_origin, provision)
                foreign = authorize(endpoint, gw_origin, provision)

                def rpc(tool, args, token=owner):
                    status, _, wire = request(endpoint, {"jsonrpc": "2.0", "id": 1, "method": "tools/call",
                        "params": {"name": tool, "arguments": args}}, {"Authorization": f"Bearer {token}"})
                    result = wire.get("result", {}) if isinstance(wire, dict) else {}
                    return status, result.get("structuredContent", {}), result.get("isError", False)

                def call(tool, args):
                    status, value, error = rpc(tool, args)
                    require(status == 200 and not error and isinstance(value, dict), "MCP admission failed")
                    return value

                def wait_job(initial, allow_failure=False):
                    ident = initial["job_id"]
                    until = time.monotonic() + 85
                    current = initial
                    while not current.get("terminal") and time.monotonic() < until:
                        time.sleep(max(.1, min(5, current.get("poll_after_ms", 1000) / 1000)))
                        status, current, error = rpc("prstudio_job", {"job_id": ident})
                        require(status == 200 and (not error or allow_failure), "job read failed")
                    require(current.get("terminal") is True and current["job_id"] == ident, "original job not terminal")
                    require(allow_failure or current["status"] == "completed", "operation did not complete")
                    return current

                configured = call("prstudio_health", {})["wordpress_integration_configured"]
                pairing = call("prstudio_command", {"operation": "browser.pairing.create"})
                require(pairing["endpoint"] == endpoint, "pairing endpoint differs")
                with sync_playwright() as pw:
                    context = pw.chromium.launch_persistent_context(str(work / "profile"),
                        channel="msedge" if run.get("engine") == "edge" else "chromium",
                        headless=False, args=[f"--disable-extensions-except={extension}",
                                              f"--load-extension={extension}",
                                              "--no-first-run", "--no-default-browser-check"])
                    try:
                        worker = context.service_workers[0] if context.service_workers else context.wait_for_event("serviceworker", timeout=30000)
                        panel = context.new_page()
                        panel.goto(f"chrome-extension://{urllib.parse.urlsplit(worker.url).netloc}/sidepanel.html")
                        panel.locator("#siteUrl").fill(endpoint)
                        panel.locator("#pairCode").fill(pairing["code"])
                        panel.locator("#deviceName").fill("Operational QA")
                        panel.locator("#pairButton").click()
                        panel.locator("#connected").wait_for(state="visible", timeout=30000)
                        device = panel.locator("#deviceId").inner_text().strip()
                        devices = call("prstudio_command", {"operation": "browser.devices", "read_only": True})["devices"]
                        family = next(d["browser_family"] for d in devices if d["device_id"] == device)
                        version = context.new_cdp_session(panel).send("Browser.getVersion")

                        def open_page(nonce):
                            url = origin + "/case/" + nonce
                            initial = call("prstudio_command", {"operation": "browser_open",
                                "idempotency_key": "setup-" + nonce,
                                "args": {"device_id": device, "url": url, "wait_until": "complete"}})
                            result = wait_job(initial)["result"]
                            pages = [p for p in context.pages if p.url == url]
                            require(len(pages) == 1 and result["url"] == url, "setup page not independently observed")
                            return pages[0], result["tabId"]

                        def observe(page):
                            if page.is_closed():
                                return {"present": False}
                            return page.evaluate("""() => ({
                                present:true,url:location.href,title:document.title,value:document.querySelector('#field').value,
                                document_marker:window.docMarker,input_events:window.inputEvents,presses:window.presses,
                                scroll:[document.querySelector('#scrollbox').scrollLeft,document.querySelector('#scrollbox').scrollTop],
                                viewport:[scrollX,scrollY]})""")

                        def owned_urls():
                            return sorted(p.url for p in context.pages if p.url.startswith(origin + "/"))

                        sentinel, _ = open_page(secrets.token_hex(16))
                        sentinel_before = observe(sentinel)
                        for name in EXTRA_DEFINITIONS:
                            nonce = secrets.token_hex(16)
                            try:
                                page, tab = open_page(nonce)
                                before = observe(page)
                                args = {"device_id": device, "tab_id": tab}
                                conflict = {}
                                if name == "browser_navigate":
                                    args.update(url=origin + "/redirect/" + nonce, expected_final_url=origin + "/target/" + nonce,
                                                wait_until="complete")
                                    conflict = {"url": origin + "/conflict/" + nonce}
                                elif name == "browser_fill":
                                    args.update(selector="#field", value="value-" + nonce)
                                    conflict = {"value": "conflict-" + nonce}
                                elif name == "browser_press":
                                    args.update(selector="#key", key="Enter")
                                    conflict = {"key": "Escape"}
                                elif name == "browser_reload":
                                    args.update(ignore_cache=True)
                                    conflict = {"ignore_cache": False}
                                elif name == "browser_scroll":
                                    args.update(mode="container", selector="#scrollbox", scroll_left=35, scroll_top=120)
                                    conflict = {"scroll_top": 240}
                                elif name == "browser_close":
                                    conflict = {"tab_id": 2147483647}
                                elif name == "browser_tabs":
                                    args.pop("tab_id")
                                command = {"operation": name, "args": args,
                                           "read_only": name == "browser_tabs",
                                           "idempotency_key": "operation-" + nonce}
                                urls_before = owned_urls()
                                job = job_view(wait_job(call("prstudio_command", command)))
                                if name == "browser_press":
                                    until = time.monotonic() + 5
                                    while hits.count("/pressed/" + nonce) < 1 and time.monotonic() < until:
                                        time.sleep(.1)
                                after = observe(page)
                                denied, _, _ = rpc("prstudio_command", {**command,
                                    "idempotency_key": "foreign-" + nonce}, foreign)
                                conflict_status = None
                                if name != "browser_tabs":
                                    conflict_status, _, _ = rpc("prstudio_command", {**command,
                                        "args": {**args, **conflict}})
                                replay = job_view(wait_job(call("prstudio_command", command)))
                                if name == "browser_tabs":
                                    negative = {"foreign_status": denied}
                                else:
                                    change = {"selector": "#missing"} if name in ("browser_fill", "browser_press") else {"tab_id": 2147483647}
                                    invalid = {**command, "idempotency_key": "negative-" + nonce,
                                               "args": {**args, **change}}
                                    bad = wait_job(call("prstudio_command", invalid), allow_failure=True)
                                    negative = {"job_id": bad["job_id"], "terminal": bad["terminal"],
                                                "status": bad["status"], "code": bad.get("error", {}).get("code")}
                                final = observe(page)
                                cases[name] = {"operation": EXTRA_PREFIX + name, "nonce": nonce, "tab_id": tab,
                                    "original": job, "replay": replay, "foreign_status": denied,
                                    "conflict_status": conflict_status, "negative": negative,
                                    "before": before, "after": after, "final": final,
                                    "sentinel_unchanged": observe(sentinel) == sentinel_before,
                                    "owned_urls_before": urls_before, "owned_urls_after": owned_urls(),
                                    "redirect_hits": hits.count("/redirect/" + nonce),
                                    "target_hits": hits.count("/target/" + nonce),
                                    "case_hits": hits.count("/case/" + nonce),
                                    "press_hits": hits.count("/pressed/" + nonce)}
                            except Exception as error:
                                # Never rerun a possibly dispatched operation; continue only on
                                # a new fixture with a fresh nonce and independent operation.
                                errors[name] = type(error).__name__
                    finally:
                        context.close()
                service.terminate()
                service.wait(timeout=10)
                service = start(log)
                for name, case in list(cases.items()):
                    try:
                        case["after_restart"] = job_view(call("prstudio_job",
                                                           {"job_id": case["original"]["job_id"]}))
                    except Exception as error:
                        errors[name] = type(error).__name__
                        del cases[name]
                return {"identity": identity, "run": run, "mode": mode, "origin": origin,
                        "cases": cases, "errors": errors, "browser_family": family,
                        "browser_engine": version["product"], "browser_user_agent": version["userAgent"],
                        "installed_before": extension_sha, "installed_after": digest(tree(extension)),
                        "gateway_pid_before": before_pid, "gateway_pid_after": service.pid,
                        "wordpress_configured": configured}
            finally:
                service.terminate()
                service.wait(timeout=10)
