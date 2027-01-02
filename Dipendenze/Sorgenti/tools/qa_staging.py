"""Verify the disposable WordPress staging and its independent Store API oracle."""

import argparse
import base64
import hashlib
from http.client import HTTPConnection
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from contextlib import contextmanager, ExitStack
import json
from pathlib import Path
import re
import secrets
import subprocess
from threading import Thread
from tempfile import TemporaryDirectory
import time
from urllib.parse import parse_qs, urlencode, urlsplit
from urllib.request import build_opener, ProxyHandler

from qa_factory import listening, require, verified_inputs, wp_setup


BASE = "http://127.0.0.1:39474"
TITLE = "RpSuite staging Clerì Bianco 75 cl"
TITLE_SEARCH = "RpSuite staging Clerì’ Bianco 75 cl"
PRICE = "1945"
UPDATED_TITLE = "RpSuite staging product updated"
SLOW_RESPONSE_TITLE = "RpSuite staging product after lost response"


@contextmanager
def php_worker(php, wp, router, port, log_path):
    with log_path.open("wb") as log:
        process = subprocess.Popen(
            [php, "-S", f"127.0.0.1:{port}", "-t", str(wp), str(router)],
            cwd=wp, stdout=log, stderr=subprocess.STDOUT,
        )
        try:
            until = time.monotonic() + 15
            while not listening(port):
                require(process.poll() is None and time.monotonic() < until, "WordPress HTTP did not start")
                time.sleep(.15)
            yield
        finally:
            process.terminate()
            try:
                process.wait(timeout=10)
            except subprocess.TimeoutExpired:
                process.kill()
                process.wait(timeout=5)


@contextmanager
def serve(php, wp, work):
    # The canonical ingress calls back into WordPress. Separate workers give
    # loopback requests the concurrency that a real web server provides.
    router = work / "router.php"
    router.write_text("""<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (in_array($path, ['/wp-login.php', '/wp-admin/admin-post.php'], true)) return false;
require __DIR__.'/wordpress/index.php';
""", encoding="utf-8")
    main_port, callback_port = 39476, 39477
    require(not any(listening(port) for port in (main_port, callback_port)), "A PHP worker port is in use")
    hop_headers = {"connection", "transfer-encoding", "keep-alive", "proxy-connection"}

    class Proxy(BaseHTTPRequestHandler):
        def forward(self):
            target = urlsplit(self.path)
            if target.netloc or not target.path.startswith("/") or self.headers.get("Host") not in {"127.0.0.1", "127.0.0.1:39474"}:
                self.send_error(400)
                return
            query = parse_qs(target.query)
            port = callback_port if query.get("rest_route") == ["/prstudio-unified/v1/mcp"] else main_port
            headers = {k: v for k, v in self.headers.items() if k.lower() not in hop_headers | {"host"}}
            headers["Host"] = "127.0.0.1:39474"
            length = int(self.headers.get("Content-Length", "0"))
            if not 0 <= length <= 1_048_576:
                self.send_error(413)
                return
            connection = HTTPConnection("127.0.0.1", port, timeout=40)
            request_body = self.rfile.read(length) if length else b""
            callback = port == callback_port
            started = time.monotonic()
            trace = {}
            delay_response = False
            if callback:
                nonce = self.headers.get("X-RpSuite-Gateway-Nonce", "")
                try:
                    rpc = json.loads(request_body)
                    args = rpc.get("params", {}).get("arguments") or {}
                    name = rpc.get("params", {}).get("name") or rpc.get("method")
                    delay_response = name == "prstudio_command" and args.get("operation") == "commerce.product.update" and (
                        args.get("args", {}).get("changes", {}).get("name") == SLOW_RESPONSE_TITLE)
                except (ValueError, AttributeError):
                    name = "unknown"
                trace = {
                    "tool": name if isinstance(name, str) and re.fullmatch(r"[a-zA-Z0-9_-]{1,120}", name) else "unknown",
                    "signed": bool(self.headers.get("X-RpSuite-Gateway-Signature")),
                    "nonce_fingerprint": hashlib.sha256(nonce.encode()).hexdigest()[:12] if nonce else None,
                }
            try:
                connection.request(self.command, self.path, request_body if length else None, headers)
                upstream = connection.getresponse()
                body = upstream.read()
                if callback:
                    print("STAGING_CALLBACK " + json.dumps({**trace, "http": upstream.status,
                          "elapsed_s": round(time.monotonic() - started, 2)}), flush=True)
                if delay_response and upstream.status == 200:
                    # Lose only the response after the real WordPress callback ran.
                    time.sleep(max(0, 33 - (time.monotonic() - started)))
                self.send_response(upstream.status)
                for key, value in upstream.getheaders():
                    if key.lower() not in hop_headers | {"content-length", "server", "date"}:
                        self.send_header(key, value)
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)
            except (BrokenPipeError, ConnectionAbortedError, ConnectionResetError):
                pass
            finally:
                connection.close()

        do_GET = do_POST = forward

        def log_message(self, *_):
            pass

    with ExitStack() as stack:
        stack.enter_context(php_worker(php, wp, router, main_port, work / "php-main.log"))
        stack.enter_context(php_worker(php, wp, router, callback_port, work / "php-loopback.log"))
        server = ThreadingHTTPServer(("127.0.0.1", 39474), Proxy)
        thread = Thread(target=server.serve_forever, daemon=True)
        thread.start()
        try:
            yield
        finally:
            server.shutdown()
            server.server_close()
            thread.join(timeout=5)


def test_wordpress_mcp(product_id, devices, read_database, verify_store, read_skill_registry):
    from playwright.sync_api import sync_playwright

    root = BASE + "/?rest_route=/prstudio-unified/v1/"
    redirect = "http://127.0.0.1:49100/callback"
    consent_url = BASE + "/wp-admin/admin-post.php?action=prstudio_mcp_v5_authorize"
    scope = "prstudio.read prstudio.write"
    verifier = secrets.token_urlsafe(48)
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")
    state = secrets.token_hex(16)

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True)
        try:
            context = browser.new_context()
            http = context.request
            metadata = http.get(BASE + "/.well-known/oauth-protected-resource", max_redirects=0)
            require(metadata.ok, f"WordPress MCP metadata HTTP {metadata.status}")
            endpoint = metadata.json()["resource"]
            url = urlsplit(endpoint)
            require(url.scheme == "http" and url.netloc == "127.0.0.1:39474"
                    and url.path == "/wp-json/prstudio-unified/v1/mcp", "Unexpected canonical MCP resource")
            registration = http.post(root + "oauth/register", data={
                "client_name": "RpSuite staging",
                "redirect_uris": [redirect],
                "scope": scope,
            }, max_redirects=0)
            require(registration.ok, f"WordPress OAuth registration HTTP {registration.status}")
            params = {"client_id": registration.json()["client_id"], "redirect_uri": redirect,
                      "scope": scope, "response_type": "code", "state": state, "resource": endpoint,
                      "code_challenge": challenge, "code_challenge_method": "S256"}
            page = context.new_page()
            login = page.goto(consent_url + "&" + urlencode(params))
            require(login is not None and login.ok and urlsplit(page.url).path == "/wp-login.php",
                    f"Consent did not reach WordPress login (HTTP {login.status if login else 'unavailable'})")
            # Submit the real login form in Chromium, preserving its session
            # cookies and redirect semantics across the consent navigation.
            form = page.locator("#loginform")
            form.locator("#user_login").fill("qaadmin")
            form.locator("#user_pass").fill("qa-fixture-only-password")
            with page.expect_navigation(wait_until="domcontentloaded", timeout=30_000) as navigation:
                form.locator("#wp-submit").click()
            consent = navigation.value
            destination = urlsplit(page.url)
            require(destination.scheme == "http" and destination.netloc == "127.0.0.1:39474",
                    "WordPress login redirected outside staging")
            if destination.path != "/wp-admin/admin-post.php":
                print(f"STAGING_LOGIN landing={destination.path}; reopening the original OAuth request", flush=True)
                consent = page.goto(consent_url + "&" + urlencode(params))
            require(urlsplit(page.url).path == "/wp-admin/admin-post.php",
                    f"Consent navigation ended at {urlsplit(page.url).path} after WordPress login")
            require(consent is not None and consent.ok,
                    f"Consent form unavailable after login (HTTP {consent.status if consent else 'unavailable'})")
            consent_fields = page.locator('button[name="decision"][value="approve"]').evaluate(
                "button => Object.fromEntries(new FormData(button.form))")
            require(bool(consent_fields and consent_fields.get("_wpnonce")), "OAuth consent form or nonce absent")
            require(all(consent_fields.get(key) == value for key, value in params.items()),
                    "WordPress consent fields differ from the original client binding")
            params["_wpnonce"] = consent_fields["_wpnonce"]
            approved = http.post(consent_url, form={**params, "decision": "approve"}, max_redirects=0)
            require(approved.status == 302, f"WordPress OAuth consent HTTP {approved.status}")
            callback = urlsplit(approved.headers["location"])
            values = parse_qs(callback.query)
            require(callback._replace(query="").geturl() == redirect and values.get("state") == [state]
                    and values.get("iss") == [BASE], "OAuth callback differs from the original client binding")
            exchanged = http.post(root + "oauth/token", form={
                "grant_type": "authorization_code", "client_id": params["client_id"], "redirect_uri": redirect,
                "resource": endpoint, "code": values["code"][0], "code_verifier": verifier,
            }, max_redirects=0)
            require(exchanged.ok, f"WordPress OAuth token HTTP {exchanged.status}")
            bearer = exchanged.json()["access_token"]
            rpc_id = 0

            def rpc(method, args, token=bearer, *, allow_error=False, transport=None):
                nonlocal rpc_id
                rpc_id += 1
                headers = {"Accept": "application/json", "MCP-Protocol-Version": "2025-06-18"}
                if token:
                    headers["Authorization"] = "Bearer " + token
                response = (transport or http).post(endpoint, data={"jsonrpc": "2.0", "id": rpc_id, "method": method, "params": args},
                                     headers=headers, max_redirects=0, timeout=50_000)
                if token is None:
                    return response.status
                if not response.ok:
                    try:
                        reply = response.json()
                    except ValueError:
                        reply = {}
                    error = reply.get("reason") or reply.get("error")
                    code = error if isinstance(error, str) and error.replace("_", "").isalnum() else "unavailable"
                    raise ValueError(f"WordPress MCP {method} HTTP {response.status} ({code})")
                wire = response.json()
                require(wire.get("id") == rpc_id and isinstance(wire.get("result"), dict), f"Invalid MCP {method} envelope")
                result = wire["result"]
                if result.get("isError") and not allow_error:
                    error = result.get("structuredContent", {}).get("error") or {}
                    details = error.get("details") or {}
                    upstream = details.get("rpc") or {}
                    upstream_error = upstream.get("error") or {}
                    codes = [error.get("code"), upstream.get("code"), upstream.get("reason"),
                             upstream_error.get("code") if isinstance(upstream_error, dict) else upstream_error]
                    safe_codes = [str(code) for code in codes
                                  if isinstance(code, (str, int)) and re.fullmatch(r"[a-zA-Z0-9_-]{1,120}", str(code))]
                    status_code = details.get("http_status")
                    status_code = status_code if isinstance(status_code, int) else "unavailable"
                    raise ValueError(f"WordPress MCP {method} returned {', '.join(safe_codes) or 'isError'}; upstream HTTP {status_code}")
                return result

            init = {"protocolVersion": "2025-06-18", "capabilities": {}, "clientInfo": {"name": "staging", "version": "1"}}
            require(rpc("initialize", init, None) == 401, "WordPress MCP accepted an unauthenticated request")
            require(bool(rpc("initialize", init).get("instructions")), "WordPress MCP did not advertise operating instructions")
            def call(name, args):
                return rpc("tools/call", {"name": name, "arguments": args}).get("structuredContent", {})

            def payload(result):
                wrapped=result.get("result") or {}
                return result.get("data") or wrapped.get("data") or wrapped.get("result") or wrapped or result

            tabs = {"domain": "browser", "entity": "browser", "operation": "tabs", "read_only": True, "args": {}}
            wire = rpc("tools/call", {"name": "prstudio_command", "arguments": tabs}, allow_error=True)
            refusal = wire["structuredContent"]
            error = refusal.get("error") or {}
            details = error.get("details") or {}
            require(wire.get("isError") is True and error.get("code") == "prstudio_browser_executor_ambiguous",
                    f"Ambiguous tabs returned {error.get('code')!r}")
            require(refusal.get("terminal") is True and not refusal.get("task_id") and not refusal.get("job_id")
                    and details.get("pre_dispatch") is True and
                    all(refusal["effect"].get(flag) is False for flag in ("executed", "mutated", "committed")),
                    "Browser ambiguity must be returned before creating any job or effect")
            require(details.get("device_count") == 2 and details.get("devices_truncated") is False
                    and {device["device_uuid"] for device in details["devices"]} == {device["device_id"] for device in devices}
                    and all("capabilities" not in device for device in details["devices"])
                    and len(wire["content"][0]["text"].encode()) < 8192,
                    "Compact refusal did not retain both executor identities")
            continuation = refusal["next_action"]
            status = payload(call(continuation["tool"], continuation["arguments"]))
            require(status.get("page", {}).get("matched") == 2,
                    "The suggested read-only MCP device status route did not resolve")

            def device_request(device, method, route, data=None):
                response = http.fetch(root + route, method=method, data=data,
                                      headers={"X-PRStudio-Device-Key": device["device_key"]}, max_redirects=0)
                require(response.ok, f"Browser fixture request {route.split('/')[-1]} returned HTTP {response.status}")
                return response.json()

            def complete_browser_job(command, action, result, check_arguments, *, uncertain=False):
                original = call("prstudio_command", command)
                job_id = original.get("job_id") or original.get("task_id")
                require(bool(job_id) and original.get("terminal") is False,
                        f"{action} did not expose a pending original job")
                require(not device_request(devices[1], "GET", "tasks/next").get("task"),
                        "The other browser received a task assigned to the selected device")
                claim = device_request(devices[0], "GET", "tasks/next").get("task") or {}
                require(claim.get("action") == action and bool(claim.get("task_uuid")),
                        f"The selected browser did not receive {action}")
                check_arguments(claim["arguments"])
                route = "tasks/" + claim["task_uuid"]
                lease = {"lease_token": claim["lease_token"]}
                device_request(devices[0], "POST", route + "/running", lease)
                device_request(devices[0], "POST", route + "/complete", {**lease, "result": result})
                for _ in range(25):
                    terminal = rpc("tools/call", {"name": "prstudio_job", "arguments": {"job_id": job_id}},
                                   allow_error=uncertain)["structuredContent"]
                    if terminal.get("terminal") is True:
                        return terminal
                    time.sleep(.5)
                raise ValueError(f"{action} did not reach a terminal job")

            selected = devices[0]["device_id"]
            target_url = BASE + "/?rpsuite_browser_fixture=1"
            observed_tab = {"tabId": 81, "url": target_url, "verified": True, "ok": True}
            def check_open(arguments):
                require(arguments.get("url") == target_url, "The original URL was replaced")
            opening = complete_browser_job(
                {"domain": "browser", "entity": "browser", "operation": "browser_open",
                 "idempotency_key": "staging-browser-" + secrets.token_hex(12),
                 "args": {"device_id": selected, "url": target_url}},
                "playwright_new_page", {**observed_tab, "stepType": "open", "verified": False}, check_open,
                uncertain=True)
            require(opening.get("status") == "execution_result_unverified",
                    "Opening with incomplete evidence was incorrectly reported as verified")
            binding = opening.get("target", {})
            lane = binding.get("lane_handle", "")
            require(binding.get("device_id") == selected and binding.get("tab_id") == 81 and
                    re.fullmatch(r"lane_[a-f0-9]{32}", lane),
                    "The terminal opening receipt omitted its authenticated device, lane or tab")
            def check_readback(arguments):
                require(arguments.get("_prstudio_lane_id") == lane,
                        "The readback did not enter the original WordPress browser lane")
            continuation = None
            receipt = opening
            while isinstance(receipt, dict):
                candidate = receipt.get("next_action") or {}
                if candidate.get("tool") == "prstudio_command" and candidate.get("arguments", {}).get("operation") == "tabs":
                    continuation = candidate["arguments"]
                    break
                receipt = receipt.get("result")
            require(continuation == {**tabs, "args": {"device_id": selected, "lane_handle": lane}},
                    "The gateway did not expose a read-only continuation for the same device and lane")
            observation = complete_browser_job(
                continuation, "playwright_list_pages", {"tabs": [observed_tab], "verified": True, "ok": True}, check_readback)
            require(observation["target"]["device_id"] == selected and payload(observation)["tabs"][0]["url"] == target_url,
                    "The independent read did not return the same device and URL")

            def check_exact_tab(arguments):
                check_readback(arguments)
                require(arguments.get("tab_id") == 81 and arguments.get("url") == target_url,
                        "The compact verification changed the tab or URL")

            compact = complete_browser_job(
                {**tabs, "operation": "browser_verify_url",
                 "args": {"device_id": selected, "lane_handle": lane, "tab_id": 81, "url": target_url}},
                "verify_url", {**observed_tab, "matched": True}, check_exact_tab)
            require(compact["target"]["device_id"] == selected and payload(compact)["tabId"] == 81
                    and payload(compact)["matched"] is True,
                    "Compact URL verification omitted the original tab or device")

            def manual(arguments):
                return payload(rpc("tools/call", {"name": "prstudio_tool_manual", "arguments": arguments})["structuredContent"])

            skills = manual({"skill_query": "browser fasttest"})
            require("pr-studio-browser-fasttest" in {item["skill_id"] for item in skills.get("items", ())},
                    "Installed browser skill was not found through the public MCP manual")
            installed_skill = manual({"skill_id": "pr-studio-browser-fasttest"})
            require(installed_skill["found"] and "## Operating method" in installed_skill["guidance"]
                    and hashlib.sha256(installed_skill["guidance"].encode()).hexdigest() == installed_skill["sha256"],
                    "The gateway did not deliver the complete installed browser skill")
            require(manual({"skill_id": "not-an-installed-skill"}).get("reason") == "skill_not_found",
                    "An unknown skill unexpectedly returned guidance")

            original_product = read_database(product_id)
            operation = {"operation": "seo.product.skill"}

            def seo(action, *, read_only=True, transport=None, allow_error=False, **inputs):
                command = {**operation, "read_only": read_only, "args": {"action": action, **inputs}}
                result = rpc("tools/call", {"name": "prstudio_command", "arguments": command},
                             allow_error=allow_error, transport=transport)["structuredContent"]
                until = time.monotonic() + 40
                while result.get("job_id") and not result.get("terminal"):
                    require(time.monotonic() < until, "SEO skill job did not settle")
                    time.sleep(max(.3, int(result.get("poll_after_ms", 300)) / 1000))
                    result = rpc("tools/call", {"name": "prstudio_job", "arguments": {"job_id": result["job_id"]}},
                                 allow_error=allow_error, transport=transport)["structuredContent"]
                return result

            audited = payload(seo("audit", product_id=product_id))
            require(audited.get("workflow_state") == "reference_audited"
                    and audited.get("audit", {}).get("rank_math", {}).get("title") == "Staging Rank Math title",
                    f"SEO reference audit did not return observed Rank Math metadata: {audited.get('status')}")
            media = audited["audit"]["media"]
            require(len(media) == 1 and media[0]["original_available"] is True and media[0]["alt"] == "Staging label",
                    "SEO audit did not locate the staged original and its attachment metadata")
            require(audited["audit"]["original_pixels_reviewed"] is False
                    and audited["audit"]["keyword_research_verified"] is False,
                    "SEO audit claimed research or a visual review it did not perform")
            request_id = audited["request_id"]
            compact = payload(seo("audit", product_id=product_id, request_id=request_id, compact=True))
            require("audit" not in compact and compact["handoff"]["arguments"] == {
                **operation, "read_only": True, "args": {"action": "status", "request_id": request_id},
            }, "SEO handoff does not carry the original read-only status call")
            require(request_id in compact["handoff"]["prompt"] and len(compact["handoff"]["prompt"]) < 220,
                    "SEO handoff is not a short reference to the original request")
            independent_client = playwright.request.new_context()
            try:
                handoff = compact["handoff"]
                resumed = payload(rpc("tools/call", {"name": handoff["tool"], "arguments": handoff["arguments"]},
                                      transport=independent_client)["structuredContent"])
                require(resumed["workflow_state"] == "reference_audited" and resumed["reference_product_id"] == product_id
                        and resumed["reference_sha256"] == audited["audit"]["state_sha256"]
                        and resumed["registration_available"] is True and read_skill_registry() == [],
                        "The independent client did not recover the original SEO checkpoint without registering")
                missing = seo("status", request_id="missing-audit-" + secrets.token_hex(8),
                              transport=independent_client, allow_error=True)
                require(missing.get("error", {}).get("code") == "seo_skill_audit_not_found",
                        "An unknown checkpoint must not select or create a different job")
                denied = seo("register", request_id=request_id, transport=independent_client, allow_error=True)
                require(denied.get("error", {}).get("code") == "prstudio_executor_write_forbidden",
                        "Read-only connection accepted skill registration")
                registered = payload(seo("register", read_only=False, request_id=request_id, transport=independent_client))
                require(registered.get("skill", {}).get("id") == "seo-product-reference",
                        f"Skill registration is absent: {registered.get('status')}")
                skill = registered["skill"]
            finally:
                independent_client.dispose()
            after = payload(seo("status", request_id=request_id))
            require(after.get("workflow_state") == "skill_registered" and after.get("skill_id") == skill["id"]
                    and after.get("skill_version") == skill["version"] and after.get("registration_available") is False,
                    "Read-only handoff did not show the persisted registration")
            read_skill = payload(seo("read"))
            applied = payload(seo("run", product_id=product_id))
            require(read_skill.get("skill") == skill and applied.get("skill_id") == skill["id"]
                    and applied.get("audit", {}).get("product_id") == product_id
                    and skill["source_request_id"] == request_id,
                    "A separate real MCP request did not reread and run the registered skill")
            saved_skills = read_skill_registry()
            require(len(saved_skills) == 1, "MariaDB did not store exactly one SEO skill")
            divergent_fields = sorted(key for key in saved_skills[0].keys() | skill.keys()
                                      if saved_skills[0].get(key) != skill.get(key))
            require(not divergent_fields, f"SEO skill differs between MariaDB and MCP fields: {divergent_fields}")
            require(skill["procedure"][-1]["requires_write_scope"] is True,
                    "The skill did not preserve the write-scope requirement")
            require(read_database(product_id) == original_product,
                    "The reference product changed during SEO skill registration")
            verify_store(TITLE)

            media_id = media[0]["id"]
            read_media = {"operation_kind": "capability", "operation": "legacy.media-stories.media-manage.get",
                          "read_only": True, "args": {"id": media_id}}
            def media_result(command, *, allow_error=False):
                def execute(name, arguments):
                    return rpc("tools/call", {"name": name, "arguments": arguments},
                               allow_error=allow_error)["structuredContent"]

                observed = execute("prstudio_command", command)
                deadline = time.monotonic() + 40
                job_id = observed.get("job_id")
                while job_id and observed.get("terminal") is False:
                    require(time.monotonic() < deadline, "The original media job did not settle")
                    time.sleep(max(.3, int(observed.get("poll_after_ms", 300)) / 1000))
                    observed = execute("prstudio_job", {"job_id": job_id})
                return observed

            first_media = payload(media_result(read_media))
            require(first_media.get("id") == media_id and first_media.get("alt") == "Staging label",
                    f"The native media read did not return the exact attachment: {sorted(first_media)}")
            media_fields = {"title": "Checked staging image", "alt": "Checked front label",
                            "caption": "Checked staging caption", "description": "Checked package label"}
            media_write = {"operation_kind": "capability", "operation": "legacy.media-stories.media-manage.update",
                           "args": {"id": media_id, **media_fields}}

            rejected = media_result({**media_write, "read_only": True}, allow_error=True)
            require(rejected.get("effect", {}).get("mutated") is not True
                    and payload(media_result(read_media))["alt"] == first_media["alt"],
                    "Read-only media update changed an attachment")
            written = media_result({**media_write, "idempotency_key": "staging-media-" + secrets.token_hex(12)})
            observed_media = payload(media_result(read_media))
            require(written.get("verified") is True
                    and media_id in written.get("target", {}).get("ids", [])
                    and observed_media.get("id") == media_id
                    and all(observed_media[field] == value for field, value in media_fields.items()),
                    f"Media mutation is unverified or targets the wrong object: {written.get('status')}, {written.get('target')}")
            no_effect = media_result({**media_write, "idempotency_key": "staging-media-" + secrets.token_hex(12)})
            require(no_effect.get("verified") is True and no_effect.get("effect", {}).get("mutated") is False,
                    "An already-correct attachment did not yield a verified no-op")
            stale = media_result({**media_write, "args": {**media_write["args"], "alt": "Stale edit",
                                                          "expected_modified_gmt": "2000-01-01T00:00:00+00:00"}},
                                 allow_error=True)
            stale_error = stale.get("error") or {}
            stale_upstream = (stale_error.get("details") or {}).get("rpc") or {}
            stale_codes = {stale_error.get("code"), stale_upstream.get("code"), stale_upstream.get("reason")}
            require("wpaib_media_conflict" in stale_codes
                    and stale.get("effect", {}).get("mutated") is not True
                    and payload(media_result(read_media))["alt"] == media_fields["alt"],
                    "Stale media mutation did not return the conflict and preserve the attachment")

            stale_price = media_result({
                "objective": "Staging sale price with an obsolete product version",
                "operation_kind": "capability", "operation": "legacy.direct.update-product",
                "args": {"id": product_id, "sale_price": "0.91",
                         "expected_modified_gmt": "2000-01-01T00:00:00+00:00"},
            }, allow_error=True)
            require(stale_price.get("error", {}).get("code") == "wpaib_product_conflict"
                    and stale_price.get("effect", {}).get("mutated") is not True,
                    "Stale pricing request should return a definite pre-execution refusal")
            verify_store(TITLE)

            # The normal product mutation must proceed after both definitive refusals.
            lookup_id = "legacy.catalog-commerce.products-manage.list"
            lookup_contract = payload(call("prstudio_capability_describe", {"capability": lookup_id}))
            require(lookup_contract.get("id") == lookup_id and lookup_contract.get("read_only") is True,
                    "The gateway did not expose a typed, read-only product lookup")
            uuid = secrets.token_hex(12)
            base = {"domain": "commerce", "entity": "product", "operation_kind": "capability",
                    "objective": "RpSuite staging " + uuid}
            lookup_result = call("prstudio_command", {
                **base, "domain": "catalog_commerce", "operation": lookup_id, "read_only": True,
                "args": {"search": TITLE_SEARCH, "per_page": 20},
            })
            lookup_deadline = time.monotonic() + 40
            while lookup_result.get("terminal") is False and lookup_result.get("job_id"):
                require(time.monotonic() < lookup_deadline, "The original product lookup job did not settle")
                time.sleep(max(.3, int(lookup_result.get("poll_after_ms", 300)) / 1000))
                lookup_result = call("prstudio_job", {"job_id": lookup_result["job_id"]})
            lookup = payload(lookup_result)
            items = lookup.get("items") or lookup.get("products") or []
            matches = [item for item in items if item.get("name") == TITLE]
            require(len(matches) == 1 and matches[0].get("id") == product_id,
                    f"MCP lookup did not identify staged product {product_id}: "
                    f"status={lookup_result.get('status')}, terminal={lookup_result.get('terminal')}, "
                    f"fields={sorted(lookup)}, observed IDs={[item.get('id') for item in items]}")
            call("prstudio_capability_describe", {"capability": "commerce.product.update"})
            command = {**base, "operation": "commerce.product.update", "read_only": False,
                       "idempotency_key": "staging-update-" + uuid,
                       "args": {"id": product_id, "changes": {"name": UPDATED_TITLE}}}
            require(read_database(product_id)["title"] == TITLE, "The starting title already differs")
            def wait_for_job(original, expected_title):
                job_id = original.get("job_id")
                require(isinstance(job_id, str) and bool(job_id), "MCP update did not expose a job identity")
                result = original
                deadline = time.monotonic() + 55
                while result.get("terminal") is not True:
                    require(time.monotonic() < deadline, "MCP job did not reach a terminal state")
                    delay = result.get("poll_after_ms", 1000)
                    require(isinstance(delay, (int, float)) and 0 <= delay <= 60_000, "Invalid MCP job polling interval")
                    time.sleep(max(.2, delay / 1000))
                    try:
                        result = call("prstudio_job", {"job_id": job_id})
                    except ValueError as exc:
                        observed = read_database(product_id)
                        raise ValueError(f"{exc}; title_saved={observed['title'] == expected_title}; "
                                         f"title_changes={observed['title_changes']}") from exc
                    require(result.get("job_id") == job_id, "MCP job changed during polling")
                return result

            queued = call("prstudio_command", command)
            recovery = call("prstudio_recover", {"operation": "workflow_status", "read_only": True,
                                                "args": {"request_id": queued["job_id"]}})
            require(recovery.get("job_id") == queued["job_id"] and "workflow_state" not in recovery,
                    "Workflow status confused the original outer job with a workflow checkpoint")
            result = wait_for_job(recovery, UPDATED_TITLE)
            job_id = result["job_id"]
            committed = read_database(product_id)
            failure = result.get("error")
            failure_code = failure.get("code") if isinstance(failure, dict) else failure
            safe_code = failure_code if isinstance(failure_code, str) and re.fullmatch(r"[a-z0-9_]{1,120}", failure_code) else "unavailable"
            require(result.get("status") == "completed" and result.get("ok") is not False,
                    f"MCP job ended with status {result.get('status')} ({safe_code}); title_saved={committed['title'] == UPDATED_TITLE}")
            require(committed["title"] == UPDATED_TITLE and committed["title_changes"] == 1,
                    "MCP update did not persist exactly one title change")
            replay = call("prstudio_command", command)
            require(replay.get("job_id") == job_id and replay.get("terminal") is True,
                    "Idempotent replay did not preserve the original terminal job")
            require(read_database(product_id) == committed, "Replay changed the persisted fixture")
            verify_store(UPDATED_TITLE)

            slow_command = {**command, "idempotency_key": "staging-slow-" + uuid,
                            "args": {"id": product_id, "changes": {"name": SLOW_RESPONSE_TITLE}}}
            lost = wait_for_job(call("prstudio_command", slow_command), SLOW_RESPONSE_TITLE)
            observed = read_database(product_id)
            require(lost.get("status") == "execution_result_unverified" and lost.get("do_not_repeat_mutation") is True
                    and lost.get("site_calls") == 1, "A lost response must keep the original job uncertain after one dispatch")
            require(observed["title"] == SLOW_RESPONSE_TITLE and observed["title_changes"] == 2,
                    "The timed-out response must leave exactly one additional title change")
            same = call("prstudio_command", slow_command)
            require(same.get("job_id") == lost["job_id"] and same.get("status") == "execution_result_unverified"
                    and same.get("site_calls") == 1 and read_database(product_id) == observed,
                    "Idempotent recovery must preserve the timed-out job and its single effect")
            verify_store(SLOW_RESPONSE_TITLE)
            return {"oauth": "real-wordpress-pkce", "unauthenticated_status": 401,
                    "ambiguous_tabs": "compact-pre-dispatch", "browser_readback": "original-device-lane-and-tab", "mutation": "database-read-back", "lookup": "exact-mcp-title-match",
                    "lost_response_job": lost["job_id"], "lost_response_status": lost["status"],
                    "job_id": job_id, "idempotency_key": command["idempotency_key"], "original_status": result.get("status"),
                    "replay_status": replay.get("status"), "seo_skill": skill["id"], "seo_skill_version": skill["version"],
                    "seo_reference_request": request_id, "seo_resumed_with_separate_http_client": True,
                    "installed_skill_readback": installed_skill["skill_id"],
                    "attachment_fields_verified": sorted(media_fields)}
        finally:
            browser.close()


def verify(php, inputs, work):
    require(not listening(39474), "The staging HTTP port is already in use")
    require(listening(39473), "The isolated MariaDB service is unavailable")
    receipt = verified_inputs(inputs)
    wp = wp_setup(inputs, work)

    def cli(script, *args):
        return subprocess.check_output([php, "-d", "display_errors=stderr", str(script), *args],
                                       cwd=wp, encoding="utf-8", timeout=90)

    def record(output, marker):
        return json.loads(next(line[len(marker):] for line in output.splitlines() if line.startswith(marker)))

    cli(work / "bootstrap.php")
    runtime = record(cli(work / "guard.php"), "QA_RUNTIME ")
    lifecycle_test = Path(__file__).resolve().parents[1] / "tests" / "integration" / "test-work-recovery-wordpress.php"
    print(cli(lifecycle_test, str(wp / "wp-load.php")), end="")
    fixture = work / "product.php"
    fixture.write_text("""<?php
require __DIR__.'/wordpress/wp-load.php';
if (PHP_SAPI !== 'cli' || wp_get_environment_type() !== 'local'
    || DB_NAME !== 'rpsuite_fixture' || DB_HOST !== '127.0.0.1:39473') {
    throw new RuntimeException('fixture fence');
}
if (($argv[1] ?? '') === 'skill') {
    global $wpdb;
    $rows = $wpdb->get_col($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like('prstudio_seo_skill_') . '%'));
    echo 'QA_SEO_SKILL '.json_encode(array_map('maybe_unserialize',$rows), JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
if (isset($argv[1])) {
    $id = (int) $argv[1];
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare("SELECT ID as id, post_title as title, post_modified_gmt AS modified FROM {$wpdb->posts} WHERE ID=%d AND post_type='product'", $id), ARRAY_A);
    if (!$row) throw new RuntimeException('fixture product not found');
    $row['title_changes'] = (int) get_option('rpsuite_staging_title_changes', 0);
    echo 'QA_PRODUCT '.json_encode($row, JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
update_option('woocommerce_coming_soon', 'no');
update_option('permalink_structure', '/%postname%/');
if (!PRSTUDIO_UC_Standalone_Gateway::ensure_installation()) {
    throw new RuntimeException('Canonical gateway could not provision its staging routes');
}
$product = new WC_Product_Simple();
$product->set_name('RpSuite staging Clerì Bianco 75 cl');
$product->set_regular_price('19.45');
$product->set_status('publish');
$id = $product->save();
update_post_meta($id, 'rank_math_title', 'Staging Rank Math title');
$image = imagecreatetruecolor(64, 32);
imagefill($image, 0, 0, imagecolorallocate($image, 124, 32, 52));
ob_start();
imagepng($image);
$upload = wp_upload_bits('seo-staging-label.png', null, ob_get_clean());
if (!empty($upload['error'])) throw new RuntimeException('fixture image upload failed');
$attachment = wp_insert_attachment(['post_mime_type'=>'image/png','post_title'=>'Staging image',
    'post_content'=>'Original staging label','post_excerpt'=>'Staging caption'], $upload['file'], $id, true);
if (is_wp_error($attachment)) throw new RuntimeException('fixture attachment failed');
update_post_meta($attachment, '_wp_attachment_image_alt', 'Staging label');
$product->set_image_id($attachment);
$product->save();
update_option('rpsuite_staging_product_id', $id, false);
global $wpdb;
$title = $wpdb->get_var($wpdb->prepare("SELECT post_title FROM {$wpdb->posts} WHERE ID=%d", $id));
$devices = [];
foreach (['chrome', 'edge'] as $family) {
    $device = PRSTUDIO_UC_Store::create_device('QA browser '.$family, [
        'browserFamily'=>$family, 'deviceRole'=>'browser_executor', 'browserTaskExecutor'=>true,
        'tool_contracts'=>array_fill(0, 100, ['description'=>str_repeat('a', 1000)]),
    ]);
    $devices[] = $device;
}
echo 'QA_PRODUCT '.json_encode(['id'=>$id,'title'=>$title,'devices'=>$devices], JSON_THROW_ON_ERROR).PHP_EOL;
""", encoding="utf-8")
    (wp / "wp-content/mu-plugins/staging-observation.php").write_text("""<?php
add_action('post_updated', static function ($id, $after, $before) {
    if ((int) get_option('rpsuite_staging_product_id', 0) !== $id || $after->post_title === $before->post_title) return;
    update_option('rpsuite_staging_title_changes', 1 + (int) get_option('rpsuite_staging_title_changes', 0), false);
}, 10, 3);
""", encoding="utf-8")
    product = record(cli(fixture), "QA_PRODUCT ")
    require(product["id"] > 0 and product["title"] == TITLE, "The fixture was not persisted in MariaDB")

    def read_database(product_id):
        return record(cli(fixture, str(product_id)), "QA_PRODUCT ")

    def read_skill_registry():
        return record(cli(fixture, "skill"), "QA_SEO_SKILL ")

    with serve(php, wp, work):
        client = build_opener(ProxyHandler({}))
        def verify_store(expected_title):
            with client.open(f"{BASE}/?rest_route=/wc/store/v1/products/{product['id']}", timeout=20) as response:
                public = json.load(response)
            require(public["id"] == product["id"] and public["name"] == expected_title
                    and public["prices"]["price"] == PRICE,
                    f"Public Store API failed to observe title {expected_title!r} with the original price")

        verify_store(TITLE)
        mcp = test_wordpress_mcp(product["id"], product["devices"], read_database, verify_store, read_skill_registry)

    print(json.dumps({"scope": "wordpress-staging-http-and-database", "mcp": mcp,
                      "delivery": receipt["source"], "package": receipt["inputs"]["rpsuite"],
                      "runtime": runtime, "product": product["id"],
                      "database_readback": True, "store_api_readback": True}, sort_keys=True))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", required=True)
    parser.add_argument("--inputs", type=Path, required=True)
    args = parser.parse_args()
    with TemporaryDirectory(prefix="rpsuite-staging-") as temp:
        verify(args.php, args.inputs, Path(temp))


if __name__ == "__main__":
    main()
