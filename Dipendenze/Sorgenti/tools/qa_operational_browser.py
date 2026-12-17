"""Canonical MV3 pairing UI and resident MCP browser_open proof.

No worker monkeypatch, test exports, fake executor or manual completion endpoint.
The independent oracle reads the real Chromium page and loopback HTTP server.
"""
import base64
from contextlib import contextmanager
import hashlib
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import importlib.util
import json
import os
from pathlib import Path
import secrets
import socket
import subprocess as sp
import tempfile
import threading
import time
import urllib.error
import urllib.parse
from zipfile import ZipFile

from qa_operational import (ROOT, REPO, OPEN, CLICK, digest, require, file_digest,
                            denial_view, safe_error, safe_job_failure)

_spec = importlib.util.spec_from_file_location(
    "resident_http_fixture", ROOT / "tests/integration/test-resident-browser-gateway.py")
_http = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(_http)
request = _http.request


def tree(root):
    return {p.relative_to(root).as_posix(): file_digest(p)
            for p in sorted(root.rglob("*")) if p.is_file()}


def unpack(archive, directory, prefix):
    with ZipFile(archive) as z:
        names = z.namelist()
        require(len(names) == len(set(names)) and bool(names), "invalid archive inventory")
        require(all(name.startswith(prefix + "/") and not name.endswith("/")
                    and all(part not in ("", ".", "..") for part in name.split("/"))
                    and "\\" not in name for name in names), "unsafe package path")
        expected = {name[len(prefix) + 1:]: hashlib.sha256(z.read(name)).hexdigest()
                    for name in names}
        z.extractall(directory)
    require(tree(directory / prefix) == expected, "extracted package differs")
    return digest(expected)


@contextmanager
def site(nonce):
    hits = []
    class Handler(BaseHTTPRequestHandler):
        def do_GET(self):
            hits.append(self.path)
            if self.path in ("/redirect/" + nonce, "/negative/" + nonce):
                self.send_response(302)
                self.send_header("Location", "/result/" + nonce if self.path.startswith("/redirect/")
                                 else "/unexpected/" + nonce)
                self.end_headers()
                return
            body = ("<!doctype html><title>" + nonce + "</title><h1>" + nonce
                    + "</h1><button id='action'>Increment</button><output id='count'>0</output>"
                    + "<script>document.getElementById('action').onclick=()=>{"
                    + "const c=document.getElementById('count');c.textContent=String(Number(c.textContent)+1);"
                    + "fetch('/clicked/" + nonce + "',{method:'POST'});};</script>").encode()
            self.send_response(200)
            self.send_header("Cache-Control", "no-store")
            self.send_header("Content-Type", "text/html; charset=utf-8")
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


def authorize(endpoint, origin, provision):
    redirect = "http://127.0.0.1:49100/callback"
    scope = "prstudio.read prstudio.write"
    status, _, client = request(endpoint + "?oauth=register",
                               {"redirect_uris": [redirect], "scope": scope})
    require(status == 201, "OAuth registration")
    verifier = secrets.token_urlsafe(48)
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")
    args = {"client_id": client["client_id"], "response_type": "code", "redirect_uri": redirect,
            "code_challenge": challenge, "code_challenge_method": "S256", "scope": scope,
            "resource": endpoint, "state": secrets.token_hex(16)}
    status, _, html = request(endpoint + "?oauth=authorize&" + urllib.parse.urlencode(args))
    require(status == 200 and "One-time approval code" in html, "OAuth approval form")
    args["approval"] = provision("approval")["approval_code"]
    status, headers, _ = request(endpoint + "?oauth=authorize", args, form=True)
    require(status == 303, "OAuth approval")
    values = urllib.parse.parse_qs(urllib.parse.urlsplit(headers["Location"]).query)
    require(values.get("state") == [args["state"]] and values.get("iss") == [origin],
            "OAuth redirect binding")
    status, _, token = request(endpoint + "?oauth=token",
        {"grant_type": "authorization_code", "client_id": client["client_id"],
         "redirect_uri": redirect, "resource": endpoint, "code": values["code"][0],
         "code_verifier": verifier}, form=True)
    require(status == 200 and token.get("access_token"), "OAuth PKCE exchange")
    return token["access_token"]


def job_view(value):
    return {"job_id": value["job_id"], "status": value["status"],
            "terminal": value["terminal"], "tab_id": value["result"]["tabId"],
            "url": value["result"]["url"]}


def click_view(value):
    return {"job_id": value["job_id"], "status": value["status"],
            "terminal": value["terminal"], "tab_id": value["result"]["tabId"],
            "executed": value["result"].get("executed")}


def collect(identity, run, mode):
    from playwright.sync_api import sync_playwright
    nonce = secrets.token_hex(16)
    with tempfile.TemporaryDirectory(prefix="rpsuite-operational-") as temp, site(nonce) as (origin, hits):
        work = Path(temp)
        gateway_archive = REPO / "Dipendenze/RpConnector-Gateway.zip"
        chrome_archive = REPO / f"Dipendenze/RpSuite-Chrome-{identity['browser_version']}.zip"
        for archive in (gateway_archive, chrome_archive):
            require(file_digest(archive) == identity["packages"][archive.relative_to(REPO).as_posix()],
                    "package changed before install")
        unpack(gateway_archive, work, "standalone-gateway")
        extension_digest = unpack(chrome_archive, work, "BrowserExtension")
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
                require(pairing["endpoint"] == endpoint, "wrong pairing endpoint")
                with sync_playwright() as pw:
                    from qa_browser_observer import BrowserObserver
                    observer = BrowserObserver(pw, work / "profile", extension, run.get("engine"))
                    try:
                        context = observer.context
                        worker = observer.worker()
                        extension_origin = urllib.parse.urlsplit(worker.url).netloc
                        require(extension_origin, "extension not installed")
                        panel = context.new_page()
                        panel.goto(f"chrome-extension://{extension_origin}/sidepanel.html")
                        panel.locator("#siteUrl").fill(endpoint)
                        panel.locator("#pairCode").fill(pairing["code"])
                        panel.locator("#deviceName").fill("Operational QA " + nonce)
                        panel.locator("#pairButton").click()
                        panel.locator("#connected").wait_for(state="visible", timeout=30000)
                        device = panel.locator("#deviceId").inner_text().strip()
                        require(device, "pairing did not expose a device")
                        devices = call("prstudio_command", {"operation": "browser.devices", "read_only": True})["devices"]
                        require(any(d.get("device_id") == device or d.get("device_uuid") == device for d in devices),
                                "paired device not visible to owner")
                        target = origin + "/result/" + nonce
                        args = {"operation": "browser_open", "idempotency_key": "operational-" + nonce,
                                "args": {"device_id": device, "url": origin + "/redirect/" + nonce,
                                         "expected_final_url": target, "wait_until": "complete"}}
                        version_info = context.new_cdp_session(panel).send("Browser.getVersion")
                        observer.release()
                        original = job_view(wait_job(call("prstudio_command", args)))
                        browser_engine = version_info["product"]
                        browser_user_agent = version_info["userAgent"]
                        foreign_args = {**args, "idempotency_key": "foreign-" + nonce,
                                        "args": {**args["args"], "url": origin + "/foreign/" + nonce}}
                        foreign_denial = deny("prstudio_command", foreign_args, foreign)
                        foreign_job_denial = deny("prstudio_job", {"job_id": original["job_id"]}, foreign)
                        conflict_denial = deny("prstudio_command", {**args,
                            "args": {**args["args"], "url": origin + "/conflict/" + nonce}})
                        replay = job_view(wait_job(call("prstudio_command", args)))
                        pages = [p for p in observer.context.pages if p.url == target]
                        browser_observation = [{"url": p.url, "title": p.title(),
                                                "text": p.locator("h1").inner_text()} for p in pages]
                        positive_hits = list(hits)
                        click, click_error = None, None
                        try:
                            require(len(pages) == 1, "click prerequisite tab ambiguous")
                            page = pages[0]
                            page.bring_to_front()
                            page.wait_for_function("() => document.visibilityState === 'visible'", timeout=5000)
                            before = page.locator("#count").inner_text()
                            click_id = secrets.token_hex(16)
                            click_args = {"operation": "browser_click",
                                          "idempotency_key": "click-" + click_id,
                                          "args": {"device_id": device, "tab_id": original["tab_id"],
                                                   "selector": "#action"}}
                            click_target = observer.target(page)
                            observer.release()
                            clicked = click_view(wait_job(call("prstudio_command", click_args)))
                            page = observer.find(click_target)
                            require(page is not None, "original click target disappeared")
                            page.locator("#count").wait_for(state="visible")
                            until = time.monotonic() + 5
                            while hits.count("/clicked/" + nonce) < 1 and time.monotonic() < until:
                                time.sleep(.1)
                            after = page.locator("#count").inner_text()
                            observer.release()
                            denied = deny("prstudio_command", {**click_args,
                                "idempotency_key": "foreign-click-" + click_id}, foreign)
                            foreign_click_job = deny("prstudio_job", {"job_id": clicked["job_id"]}, foreign)
                            conflict = deny("prstudio_command", {**click_args,
                                "args": {**click_args["args"], "selector": "#missing"}})
                            clicked_replay = click_view(wait_job(call("prstudio_command", click_args)))
                            missing = wait_job(call("prstudio_command", {**click_args,
                                "idempotency_key": "negative-click-" + click_id,
                                "args": {**click_args["args"], "selector": "#missing"}}), allow_failure=True)
                            page = observer.find(click_target)
                            require(page is not None, "click target disappeared after negative control")
                            after_negative = page.locator("#count").inner_text()
                            click = {"operation": CLICK, "execution_id": click_id,
                                     "original": clicked, "replay": clicked_replay,
                                     "before": before, "after": after, "after_negative": after_negative,
                                     "http_clicks": hits.count("/clicked/" + nonce),
                                     "foreign_denial": denied, "foreign_job_denial": foreign_click_job,
                                     "conflict_denial": conflict,
                                     "negative": {"job_id": missing["job_id"], "status": missing["status"],
                                                  "terminal": missing["terminal"],
                                                  "code": missing.get("error", {}).get("code")}}
                        except Exception as error:
                            # Never replay an uncertain click. Keep independent open evidence.
                            click_error = safe_error(error)
                        observer.release()
                        negative_args = {**args, "idempotency_key": "negative-" + nonce,
                            "args": {**args["args"], "url": origin + "/negative/" + nonce}}
                        negative = wait_job(call("prstudio_command", negative_args), allow_failure=True)
                        negative_view = {"job_id": negative["job_id"], "status": negative["status"],
                            "terminal": negative["terminal"], "code": negative.get("error", {}).get("code")}
                        foreign_page_requests = hits.count("/foreign/" + nonce) + hits.count("/conflict/" + nonce)
                    finally:
                        observer.close()
                service.terminate()
                service.wait(timeout=10)
                service = start(log)
                after_pid = service.pid
                persisted = job_view(call("prstudio_job", {"job_id": original["job_id"]}))
                if click is not None:
                    try:
                        click["after_restart"] = click_view(call("prstudio_job",
                                                                {"job_id": click["original"]["job_id"]}))
                    except Exception as error:
                        click_error = safe_error(error)
                        click = None
                receipt = {"schema": 1, "operation": OPEN, "mode": mode, "identity": identity, "run": run,
                        "nonce": nonce, "origin": origin, "requested_url": args["args"]["url"],
                        "expected_final_url": target, "original": original, "replay": replay,
                        "after_restart": persisted, "browser_observation": browser_observation,
                        "http_requests": positive_hits, "foreign_denial": foreign_denial,
                        "foreign_job_denial": foreign_job_denial, "conflict_denial": conflict_denial,
                        "negative": negative_view,
                        "foreign_page_requests": foreign_page_requests, "browser_engine": browser_engine,
                        "browser_user_agent": browser_user_agent,
                        "installed_before": extension_digest, "installed_after": digest(tree(extension)),
                        "gateway_pid_before": before_pid, "gateway_pid_after": after_pid,
                        "wordpress_configured": configured}
                if click is not None:
                    receipt["click"] = click
                if click_error:
                    receipt["click_error"] = click_error
                return receipt
            finally:
                service.terminate()
                service.wait(timeout=10)
