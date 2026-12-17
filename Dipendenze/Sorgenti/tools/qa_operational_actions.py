"""Independent public MCP operations on an unmodified canonical extension."""
from contextlib import contextmanager
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import base64
import hashlib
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

from qa_operational import (REPO, EXTRA_DEFINITIONS, EXTRA_PREFIX, READ_OPERATIONS, ARTIFACT_OPERATIONS,
                            digest, require, file_digest, denial_view, safe_error, safe_job_failure, QualificationError)
from qa_operational_browser import unpack, tree, authorize, request


@contextmanager
def site():
    hits, triggers = [], {}
    class Handler(BaseHTTPRequestHandler):
        def do_GET(self):
            hits.append(self.path)
            nonce = self.path.rsplit("/", 1)[-1]
            if not re.fullmatch(r"[a-f0-9]{32}", nonce):
                self.send_error(404)
                return
            if self.path == "/trigger/" + nonce:
                trigger = triggers.get(nonce)
                self.send_response(204 if trigger and trigger.wait(75) else 408)
                self.send_header("Cache-Control", "no-store")
                self.end_headers()
                return
            if self.path.startswith("/style/"):
                css = b"#style-proof { color:rgb(23,45,67);font-size:19px;width:123px }"
                self.send_response(200)
                self.send_header("Content-Type", "text/css")
                self.send_header("Cache-Control", "no-store")
                self.send_header("Content-Length", str(len(css)))
                self.end_headers()
                self.wfile.write(css)
                return
            if self.path.startswith("/redirect/"):
                self.send_response(302)
                self.send_header("Location", "/target/" + nonce)
                self.end_headers()
                return
            marker = secrets.token_hex(16)
            colors = ["rgb(" + ",".join(str(32+int(nonce[i:i+2],16)%192)
                       for i in range(start,start+6,2)) + ")" for start in (0,6)]
            patches = "".join("<div class='visual-proof' style='position:fixed;pointer-events:none;left:"
                              + str(10+60*i) + "px;top:270px;width:48px;height:48px;background:"
                              + color + "'></div>" for i,color in enumerate(colors))
            body = ("<!doctype html><title>" + nonce + "</title>"
                    + "<link rel='stylesheet' href='/style/" + nonce + "'><h1>" + nonce
                    + "</h1><input id='field' value='initial'>"
                    + "<section id='proof'><h2>QA " + nonce + "</h2>"
                    + "<input id='private-fixture' type='password' value='private-" + nonce + "'>"
                    + "<script>window.proofScript=1;</script></section>"
                    + "<button id='key' aria-label='QA key " + nonce + "'>Key target</button>"
                    + "<div id='style-proof'>Style</div>" + patches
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
        yield f"http://127.0.0.1:{server.server_port}", hits, triggers
    finally:
        server.shutdown()
        server.server_close()
        thread.join(timeout=5)


def job_view(value):
    return {"job_id": value["job_id"], "terminal": value["terminal"],
            "status": value["status"], "result": value.get("result"),
            "delivery": value.get("browser_evidence_delivery", []),
            "image_blocks": value.get("_qa_image_blocks", [])}


def collect_batch(identity, run, mode, checkpoint=None, names=None):
    names = tuple(EXTRA_DEFINITIONS) if names is None else tuple(names)
    require(bool(names) and len(names) == len(set(names)) and set(names) <= set(EXTRA_DEFINITIONS),
            "invalid operational batch")
    from playwright.sync_api import sync_playwright
    with tempfile.TemporaryDirectory(prefix="rpsuite-operations-") as temp, site() as (origin, hits, triggers):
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
                    value = result.get("structuredContent", {})
                    blocks = []
                    for item in result.get("content", []):
                        if item.get("type") == "image":
                            raw = base64.b64decode(item["data"], validate=True)
                            require(len(raw) <= 6291456, "image block exceeds fixture budget")
                            blocks.append({"mime": item.get("mimeType"), "bytes": len(raw),
                                           "sha256": hashlib.sha256(raw).hexdigest()})
                    if blocks:
                        value = {**value, "_qa_image_blocks": blocks}
                    return status, value, result.get("isError", False)

                def resource(uri, token=owner):
                    status, _, wire = request(endpoint, {"jsonrpc": "2.0", "id": 2, "method": "resources/read",
                        "params": {"uri": uri}}, {"Authorization": f"Bearer {token}"})
                    if status != 200:
                        return {"http": status, "error_code": wire.get("error", {}).get("code"),
                                "has_result": "result" in wire}
                    contents = wire["result"]["contents"]
                    require(len(contents) == 1 and contents[0]["uri"] == uri,
                            "artifact resource identity differs")
                    item = contents[0]
                    require(isinstance(item.get("blob"), str) and len(item["blob"]) <= 8388608,
                            "artifact resource bytes unavailable")
                    return {"http": status, "uri": uri, "mime": item["mimeType"], "blob": item["blob"]}

                def deny(tool, args, token=owner):
                    return denial_view(*rpc(tool, args, token))

                def call(tool, args):
                    status, value, error = rpc(tool, args)
                    require(status == 200 and not error and isinstance(value, dict),
                            "MCP " + tool + " failed: " + safe_job_failure(value) + " HTTP=" + str(status))
                    return value

                def wait_job(initial, allow_failure=False):
                    ident = initial["job_id"]
                    until = time.monotonic() + 85
                    current = initial
                    while not current.get("terminal") and time.monotonic() < until:
                        time.sleep(max(.1, min(5, current.get("poll_after_ms", 1000) / 1000)))
                        status, current, error = rpc("prstudio_job", {"job_id": ident})
                        require(status == 200 and (not error or allow_failure),
                                "job read failed: " + safe_job_failure(current) + " HTTP=" + str(status))
                    require(current.get("terminal") is True and current["job_id"] == ident,
                            "original job not terminal: " + ident)
                    require(allow_failure or current["status"] == "completed",
                            "job failed: " + safe_job_failure(current))
                    return current

                configured = call("prstudio_health", {})["wordpress_integration_configured"]
                pairing = call("prstudio_command", {"operation": "browser.pairing.create"})
                require(pairing["endpoint"] == endpoint, "pairing endpoint differs")
                with sync_playwright() as pw:
                    from qa_browser_observer import BrowserObserver
                    observer = BrowserObserver(pw, work / "profile", extension, run.get("engine"))
                    try:
                        context = observer.context
                        worker = observer.worker()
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
                            observer.release()
                            initial = call("prstudio_command", {"operation": "browser_open",
                                "idempotency_key": "setup-" + nonce,
                                "args": {"device_id": device, "url": url, "expected_final_url": url, "wait_until": "complete"}})
                            result = wait_job(initial)["result"]
                            require(result["url"] == url, "setup job returned a different URL")
                            # Reconnect only once the gateway reports a terminal job.
                            pages = [p for p in observer.context.pages if not p.is_closed() and p.url == url]
                            require(len(pages) == 1, "setup page missing or duplicated")
                            page = pages[0]
                            require(page.title() == nonce and page.locator("h1").inner_text(timeout=3000) == nonce,
                                    "setup fixture marker differs")
                            return observer.target(page), result["tabId"]

                        def observe(target, expected_size=None):
                            page = observer.find(target)
                            if page is None:
                                return {"present": False}
                            if expected_size is not None:
                                # Wait out the transient debugger infobar. Never discard a
                                # viewport difference or substitute the pre-action observation.
                                deadline = time.monotonic() + 15
                                while True:
                                    measured = page.evaluate("() => [innerWidth, innerHeight]")
                                    if measured == expected_size:
                                        break
                                    require(time.monotonic() < deadline,
                                            "viewport did not return to baseline: " + str(expected_size) + " vs " + str(measured))
                                    time.sleep(.2)
                            return page.evaluate("""() => ({
                                present:true,url:location.href,title:document.title,value:document.querySelector('#field').value,
                                document_marker:window.docMarker,input_events:window.inputEvents,presses:window.presses,
                                scroll:[document.querySelector('#scrollbox').scrollLeft,document.querySelector('#scrollbox').scrollTop],
                                viewport:[scrollX,scrollY],
                                proof_text:document.querySelector('#proof h2').innerText,
                                key_name:document.querySelector('#key').getAttribute('aria-label'),
                                key_count:document.querySelectorAll('#key').length,
                                styles:Object.fromEntries(['color','font-size','width'].map(k=>[k,getComputedStyle(document.querySelector('#style-proof')).getPropertyValue(k)])),
                                ready_count:document.querySelectorAll('#late-ready').length,
                                stylesheet_loaded:performance.getEntriesByType('resource').some(r=>r.name===location.origin+'/style/'+document.title),
                                viewport_size:[innerWidth,innerHeight],
                                visual_patches:[...document.querySelectorAll('.visual-proof')].map(e=>{
                                    const r=e.getBoundingClientRect();return {rect:[r.x,r.y,r.width,r.height],color:getComputedStyle(e).backgroundColor};
                                })})""")

                        def owned_urls():
                            return sorted(p.url for p in observer.context.pages if p.url.startswith(origin + "/"))

                        try:
                            sentinel, _ = open_page(secrets.token_hex(16))
                            sentinel_before = observe(sentinel)
                        except Exception as error:
                            raise QualificationError("sentinel setup: " + safe_error(error)) from None
                        for name in names:
                            if checkpoint is not None:
                                checkpoint("case-start", mode, name)
                            nonce = secrets.token_hex(16)
                            try:
                                target_id, tab = open_page(nonce)
                                page = observer.find(target_id)
                                require(page is not None, "original tab missing before dispatch")
                                if name in ("browser_fill", "browser_press", "browser_core_web_vitals", "browser_screenshot"):
                                    observer.foreground(page)
                                before = observe(target_id)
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
                                elif name == "browser_dom":
                                    args.update(selector="#proof", max_bytes=32000, max_chars=8000)
                                    conflict = {"selector": "#key"}
                                elif name == "browser_accessibility":
                                    args.update(max_items=100, max_bytes=64000)
                                    conflict = {"tab_id": 2147483647}
                                elif name == "browser_computed_styles":
                                    args.update(selector="#style-proof", properties=["color", "font-size", "width"])
                                    conflict = {"selector": "#key"}
                                elif name == "browser_wait":
                                    args.update(selector="#late-ready", timeout_ms=20000)
                                    conflict = {"selector": "#missing"}
                                elif name == "browser_screenshot":
                                    args.update(format="png", full_page=False)
                                    conflict = {"format": "jpeg"}
                                elif name == "browser_pdf":
                                    args.update(max_pages=1, scale=0.8, print_background=True)
                                    conflict = {"max_pages": 2}
                                elif name == "browser_network":
                                    args.update(view="resources")
                                    conflict = {"view": "connections"}
                                elif name == "browser_core_web_vitals":
                                    args.update(view="runtime", sample_ms=2000)
                                    conflict = {"sample_ms": 1000}
                                command = {"operation": name, "args": args,
                                           "read_only": name in READ_OPERATIONS,
                                           "idempotency_key": "operation-" + nonce}
                                urls_before = owned_urls()
                                wait_running, wait_elapsed_ms = False, 0
                                capture_reads, foreign_resource, reference_png = None, None, None
                                navigation_oracle, long_task_oracle_ms = None, None
                                if name == "browser_screenshot":
                                    reference_png = base64.b64encode(page.screenshot(type="png", scale="device")).decode()
                                if name == "browser_core_web_vitals":
                                    navigation_oracle = page.evaluate("""() => {
                                        const n=performance.getEntriesByType('navigation')[0];
                                        return {type:n.type,responseStartMs:n.responseStart,domInteractiveMs:n.domInteractive,
                                            domContentLoadedMs:n.domContentLoadedEventEnd,loadMs:n.loadEventEnd,transferBytes:n.transferSize};
                                    }""")
                                    page.evaluate("""() => {
                                        window.qaTaskMs=0;
                                        window.qaLongObserver=new PerformanceObserver(list=>{
                                            for(const e of list.getEntries()) window.qaTaskMs=Math.max(window.qaTaskMs,e.duration);
                                        });
                                        window.qaLongObserver.observe({type:'longtask'});
                                    }""")
                                if name in ("browser_wait", "browser_core_web_vitals"):
                                    # Arm the fixture before releasing the observer. The HTTP
                                    # response cannot arrive until the original job is running.
                                    trigger = triggers[nonce] = threading.Event()
                                    page.evaluate("""wait => {
                                        window.qaTriggered = false;
                                        fetch('/trigger/' + document.title).then(response => {
                                            if (response.status !== 204 || document.querySelector('#late-ready')) return;
                                            setTimeout(() => {
                                                window.qaTriggered = true;
                                                if (wait) {
                                                    const el = document.createElement('span');
                                                    el.id = 'late-ready'; el.textContent = 'Ready';
                                                    document.body.appendChild(el);
                                                } else {
                                                    const start = performance.now();
                                                    while (performance.now() - start < 180) {}
                                                }
                                            }, 400);
                                        });
                                    }""", name == "browser_wait")
                                observer.release()
                                initial = call("prstudio_command", command)
                                if name in ("browser_wait", "browser_core_web_vitals"):
                                    started = time.monotonic()
                                    current = initial
                                    while not current.get("terminal") and current.get("status") != "running" and time.monotonic() - started < 65:
                                        time.sleep(.15)
                                        current = call("prstudio_job", {"job_id": initial["job_id"]})
                                    require(current.get("status") == "running"
                                            and current.get("job_id") == initial["job_id"] and before["ready_count"] == 0,
                                            "original job did not enter running before fixture event")
                                    wait_running = True
                                    started = time.monotonic()
                                    trigger.set()
                                    initial = current
                                job = job_view(wait_job(initial))
                                if wait_running:
                                    wait_elapsed_ms = round((time.monotonic() - started) * 1000)
                                    page = observer.find(target_id)
                                    require(page is not None and page.evaluate("() => window.qaTriggered") is True
                                            and hits.count("/trigger/" + nonce) == 1,
                                            "independent fixture event not observed exactly once")
                                if name == "browser_core_web_vitals":
                                    page.wait_for_function("() => window.qaTaskMs >= 100", polling=100, timeout=3000)
                                    long_task_oracle_ms = page.evaluate("() => window.qaTaskMs")
                                    page.evaluate("() => window.qaLongObserver.disconnect()")
                                if name in ARTIFACT_OPERATIONS:
                                    metadata = job["result"]["artifact" if name == "browser_screenshot" else "pdfArtifact"]
                                    require(re.fullmatch(r"[a-f0-9]{32}", metadata["artifact_id"]),
                                            "missing artifact identity")
                                    uri = "rpsuite://resident-evidence/" + metadata["artifact_id"]
                                    capture_reads = {"initial": resource(uri)}
                                    foreign_resource = resource(uri, foreign)
                                if name == "browser_press":
                                    until = time.monotonic() + 5
                                    while hits.count("/pressed/" + nonce) < 1 and time.monotonic() < until:
                                        time.sleep(.1)
                                size = before["viewport_size"] if name in (
                                    "browser_fill", "browser_press", "browser_core_web_vitals") else None
                                after = observe(target_id, size)
                                observer.release()
                                denied = deny("prstudio_command", {**command,
                                    "idempotency_key": "foreign-" + nonce}, foreign)
                                foreign_job = deny("prstudio_job", {"job_id": job["job_id"]}, foreign)
                                conflict_denial = None
                                if name != "browser_tabs":
                                    conflict_denial = deny("prstudio_command", {**command,
                                        "args": {**args, **conflict}})
                                replay = job_view(wait_job(call("prstudio_command", command)))
                                if capture_reads is not None:
                                    capture_reads["replay"] = resource(uri)
                                if name == "browser_tabs":
                                    negative = denied
                                else:
                                    change = {"selector": "#missing"} if name in ("browser_fill", "browser_press",
                                              "browser_dom", "browser_computed_styles", "browser_wait") else {"tab_id": 2147483647}
                                    if name == "browser_wait":
                                        change["timeout_ms"] = 500
                                    invalid = {**command, "idempotency_key": "negative-" + nonce,
                                               "args": {**args, **change}}
                                    bad = wait_job(call("prstudio_command", invalid), allow_failure=True)
                                    negative = {"job_id": bad["job_id"], "terminal": bad["terminal"],
                                                "status": bad["status"], "code": bad.get("error", {}).get("code")}
                                final = observe(target_id, size)
                                cases[name] = {"operation": EXTRA_PREFIX + name, "nonce": nonce, "tab_id": tab,
                                    "original": job, "replay": replay, "foreign_denial": denied,
                                    "foreign_job_denial": foreign_job, "conflict_denial": conflict_denial,
                                    "negative": negative, "wait_running": wait_running, "wait_elapsed_ms": wait_elapsed_ms,
                                    "capture_reads": capture_reads, "foreign_resource": foreign_resource,
                                    "reference_png": reference_png, "navigation_oracle": navigation_oracle,
                                    "long_task_oracle_ms": long_task_oracle_ms, "style_hits": hits.count("/style/" + nonce),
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
                                errors[name] = safe_error(error)
                            if checkpoint is not None:
                                checkpoint("case-error" if name in errors else "case-returned", mode, name)
                    finally:
                        observer.close()
                service.terminate()
                service.wait(timeout=10)
                service = start(log)
                if checkpoint is not None:
                    checkpoint("restart-readback-start", mode)
                for name, case in list(cases.items()):
                    try:
                        case["after_restart"] = job_view(call("prstudio_job",
                                                           {"job_id": case["original"]["job_id"]}))
                        if case["capture_reads"] is not None:
                            case["capture_reads"]["after_restart"] = resource(case["capture_reads"]["initial"]["uri"])
                    except Exception as error:
                        errors[name] = safe_error(error)
                        del cases[name]
                if checkpoint is not None:
                    checkpoint("restart-readback-returned", mode)
                return {"identity": identity, "run": run, "mode": mode, "origin": origin,
                        "cases": cases, "errors": errors, "browser_family": family,
                        "browser_engine": version["product"], "browser_user_agent": version["userAgent"],
                        "installed_before": extension_sha, "installed_after": digest(tree(extension)),
                        "gateway_pid_before": before_pid, "gateway_pid_after": service.pid,
                        "wordpress_configured": configured}
            finally:
                service.terminate()
                service.wait(timeout=10)
