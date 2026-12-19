"""Exercise standalone RpConnector OAuth and Chrome execution without WordPress."""

import argparse
import base64
import hashlib
import json
import os
from pathlib import Path
import secrets
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import zipfile


ROOT = Path(__file__).resolve().parents[2]
GATEWAY = ROOT / "apps/wordpress/rpsuite-unified-control/standalone-gateway"
NO_WINDOW = getattr(subprocess, "CREATE_NO_WINDOW", 0)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


OPENER = urllib.request.build_opener(NoRedirect())


def verify(condition, message):
    if not condition:
        raise AssertionError(message)
    print(f"PASS {message}", flush=True)


def request(url, data=None, headers=None, form=False, method=None):
    headers = dict(headers or {})
    if data is not None:
        headers["Content-Type"] = "application/x-www-form-urlencoded" if form else "application/json"
        data = (urllib.parse.urlencode(data) if form else json.dumps(data)).encode()
    wire = urllib.request.Request(url, data=data, headers=headers, method=method)
    try:
        response = OPENER.open(wire, timeout=6)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        data = response.read()
        try:
            data = json.loads(data)
        except ValueError:
            data = data.decode(errors="replace")
        return response.status, response.headers, data


def run_test(php, browser, directory, wordpress_offline, gateway=GATEWAY, extension=None):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    origin = f"http://127.0.0.1:{port}"
    endpoint = origin + "/index.php"
    redirect = "http://127.0.0.1:49100/callback"
    env = dict(os.environ, RPSUITE_GATEWAY_STATE_DIR=str(directory / "private"), RPSUITE_GATEWAY_TEST_LOOPBACK="1")
    for key in ("RPSUITE_WORDPRESS_MCP_URL", "RPSUITE_WORDPRESS_BRIDGE_SECRET"):
        env.pop(key, None)
    if wordpress_offline:
        # A local fixture port deliberately has no server. Browser operations
        # must stay on the resident lane when this integration is configured.
        env["RPSUITE_WORDPRESS_MCP_URL"] = "https://127.0.0.1:9/wp-json/prstudio-unified/v1/mcp"
        env["RPSUITE_WORDPRESS_BRIDGE_SECRET"] = secrets.token_hex(32)

    def provision(command, *args):
        return json.loads(subprocess.check_output(
            [php, str(gateway / "provision-resident-gateway.php"), command, f"--document-root={gateway}", *args],
            env=env, creationflags=NO_WINDOW,
        ))

    provision("init", f"--public-url={endpoint}")
    with (directory / "gateway.log").open("w") as log:
        service = subprocess.Popen(
            [php, "-S", f"127.0.0.1:{port}", "-t", str(gateway), str(gateway / "index.php")],
            env=env, stdout=log, stderr=log, creationflags=NO_WINDOW,
        )
        try:
            for attempt in range(50):
                try:
                    status, headers, _ = request(endpoint)
                    break
                except urllib.error.URLError:
                    if attempt == 49:
                        raise
                    time.sleep(0.1)
            verify(status == 401 and f'{endpoint}?meta=protected' in headers.get("WWW-Authenticate", ""),
                   "standalone gateway advertises OAuth without a WordPress installation")
            verify(request(origin + "/.well-known/oauth-authorization-server")[2]["issuer"] == origin,
                   "well-known authorization metadata identifies the standalone issuer")

            manifest = json.loads(((extension or ROOT / "apps/chrome") / "manifest.json").read_bytes())
            fingerprint = hashlib.sha256(base64.b64decode(manifest["key"], validate=True)).hexdigest()[:32]
            panel_id = "".join(chr(ord("a") + int(n, 16)) for n in fingerprint)
            panel_origin = "chrome-extension://" + panel_id
            panel_redirect = f"https://{panel_id}.chromiumapp.org/rpconnector"
            panel_headers = {"Origin": panel_origin}
            status, headers, _ = request(endpoint, headers=panel_headers, method="OPTIONS")
            verify(status == 204 and headers.get("Access-Control-Allow-Origin") == panel_origin
                   and "Authorization" in headers["Access-Control-Allow-Headers"],
                   "the extension manifest key pins the exact OAuth/MCP origin")
            verify(request(endpoint, headers=panel_headers)[0] == 401, "the panel origin alone is not a bearer")
            for bad in (panel_origin + "/", panel_origin + ".invalid", "chrome-extension://" + "a" * 32):
                status, headers, _ = request(endpoint, headers={"Origin": bad}, method="OPTIONS")
                verify(status == 403 and not headers.get("Access-Control-Allow-Origin"),
                       "an unregistered extension origin fails preflight")
            for redirects in ([panel_redirect + "/"], [panel_redirect + "?other=1"], [panel_redirect + " "],
                              [panel_redirect.replace(panel_id, "a" * 32)], [panel_redirect, redirect]):
                verify(request(endpoint + "?oauth=register", {"redirect_uris": redirects})[0] == 400,
                       "panel callback must be exact and isolated")

            def authorize(scope, redirect=redirect, client_headers=None):
                status, registration_headers, client = request(endpoint + "?oauth=register",
                    {"redirect_uris": [redirect], "scope": scope}, client_headers)
                verify(status == 201, "standalone dynamic client registration")
                if client_headers:
                    verify(registration_headers.get("Access-Control-Allow-Origin") == panel_origin
                           and client["redirect_uris"] == [panel_redirect], "panel registration binds the callback")
                approval = provision("approval")["approval_code"]
                verifier = secrets.token_urlsafe(48)
                challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")
                auth_request = {"client_id": client["client_id"], "response_type": "code", "redirect_uri": redirect,
                                "code_challenge": challenge, "code_challenge_method": "S256", "scope": scope,
                                "resource": endpoint, "state": "independent-fixture"}
                status, _, html = request(endpoint + "?oauth=authorize&" + urllib.parse.urlencode(auth_request))
                verify(status == 200 and "One-time approval code" in html, "standalone OAuth approval form")
                auth_request["approval"] = approval
                if client_headers:
                    verify(request(endpoint + "?oauth=authorize", auth_request, client_headers, form=True)[0] == 403,
                           "the panel cannot approve a grant from its own origin")
                status, headers, approval_response = request(endpoint + "?oauth=authorize", auth_request, form=True)
                if status != 303:
                    error_code = approval_response.get("error", "") if isinstance(approval_response, dict) else ""
                    raise AssertionError(f"standalone approval returned HTTP {status} {error_code}")
                verify(status == 303, "standalone approval issues an authorization code")
                redirect_values = urllib.parse.parse_qs(urllib.parse.urlsplit(headers["Location"]).query)
                verify(headers["Location"].partition("?")[0] == redirect and redirect_values.get("state") == ["independent-fixture"]
                       and redirect_values.get("iss") == [origin], "OAuth redirect binds state and issuer")
                verify(request(endpoint + "?oauth=authorize", auth_request, form=True)[0] == 403,
                       "one-time approval cannot be reused")
                status, token_headers, token = request(endpoint + "?oauth=token",
                    {"grant_type": "authorization_code", "client_id": client["client_id"], "redirect_uri": redirect,
                     "resource": endpoint, "code": redirect_values["code"][0], "code_verifier": verifier}, client_headers, form=True)
                verify(status == 200 and token.get("access_token"), "PKCE exchanges the code on the standalone gateway")
                if client_headers:
                    verify(token_headers.get("Access-Control-Allow-Origin") == panel_origin and token["scope"] == scope
                           and "refresh_token" not in token, "panel token preserves requested scope without offline access")
                return token["access_token"]

            def rpc(token, method, params):
                return request(endpoint, {"jsonrpc": "2.0", "id": 1, "method": method, "params": params},
                               {"Authorization": f"Bearer {token}"})

            def call(token, name, arguments):
                status, _, body = rpc(token, "tools/call", {"name": name, "arguments": arguments})
                return status, body.get("result", {})

            owner = authorize("prstudio.read prstudio.write")
            foreign = authorize("prstudio.read")
            panel = authorize("prstudio.read prstudio.write", panel_redirect, panel_headers)
            status, headers, result = request(endpoint, {"jsonrpc":"2.0", "id":1, "method":"tools/call",
                "params":{"name":"prstudio_health", "arguments":{}}}, panel_headers | {"Authorization":f"Bearer {panel}"})
            verify(status == 200 and headers.get("Access-Control-Allow-Origin") == panel_origin
                   and result["result"]["structuredContent"]["gateway"] == "rpconnector_resident",
                   "the authorized panel can reach the resident gateway")
            health = call(owner, "prstudio_health", {})[1]["structuredContent"]
            verify(health["gateway"] == "rpconnector_resident"
                   and health["wordpress_integration_configured"] is wordpress_offline,
                   "gateway health reports the optional site independently")
            if not wordpress_offline:
                work = call(owner, "prstudio_command", {"operation": "media.image.read", "read_only": True})[1]
                verify(work["structuredContent"]["error"]["code"] == "wordpress_integration_not_configured",
                       "WordPress operation reports missing integration without affecting the browser")
            pairing = {"operation": "browser.pairing.create"}
            verify(call(foreign, "prstudio_command", pairing)[0] == 403, "read-only OAuth cannot issue pairing")
            pair = call(owner, "prstudio_command", pairing)[1]["structuredContent"]
            verify(pair.get("code") and pair["endpoint"] == endpoint, "RpConnector issues an owner-scoped browser pairing")
            verify(call(foreign, "prstudio_command", {"operation": "browser.devices", "read_only": True})[1]
                   ["structuredContent"]["devices"] == [], "another OAuth owner has no access to the browser")
            if browser:
                chrome_env = dict(env, RPSUITE_TEST_BROWSER_EXE=browser, RPSUITE_TEST_LOAD_EXTENSION_API="1",
                                  RPSUITE_TEST_RENDER_ENVIRONMENT="only",
                                  RPSUITE_TEST_WORK=str(directory / "browser"),
                                  RPSUITE_TEST_RESIDENT_ENDPOINT=endpoint,
                                  RPSUITE_TEST_RESIDENT_TOKEN=owner,
                                  RPSUITE_TEST_RESIDENT_FOREIGN_TOKEN=foreign,
                                  RPSUITE_TEST_RESIDENT_WORDPRESS_OFFLINE=str(int(wordpress_offline)),
                                  RPSUITE_TEST_RESIDENT_PAIRING=pair["code"])
                if os.environ.get("RPSUITE_TEST_GUEST") == "1":
                    chrome_env["RPSUITE_TEST_GUEST"] = "1"
                command = ["node", str(ROOT / "apps/chrome/tests/cdp-only-e2e.cjs")]
                if extension is not None:
                    command.append(str(extension))
                browser_test = subprocess.run(command,
                                              env=chrome_env, timeout=240, creationflags=NO_WINDOW,
                                              stdout=subprocess.PIPE, stderr=subprocess.STDOUT, encoding="utf-8", errors="replace")
                print(browser_test.stdout, end="", flush=True)
                verify(browser_test.returncode == 0, "real extension completes standalone browser jobs")
            else:
                status, _, device = request(endpoint + "?browser=pair", {"code": pair["code"], "name": "Fixture",
                    "capabilities": {"browserFamily": "chrome", "browserTaskExecutor": True}})
                verify(status == 200 and device.get("device_key"), "standalone REST device pairing")
                verify(call(panel, "prstudio_command", {"operation":"browser.devices", "read_only":True})[1]
                       ["structuredContent"]["devices"] == [], "panel consent never inherits another client's devices")
                verify(request(endpoint, headers=panel_headers | {"Authorization":"Bearer " + device["device_key"]})[0] == 401,
                       "a device key cannot act as the panel OAuth token")
                panel_fixture = Path(__file__).with_name("panel-mcp-resident.mjs")
                node_input = json.dumps({
                    "endpoint": endpoint, "token": owner, "deviceId": device["device_id"],
                    "wordpressOffline": wordpress_offline,
                    "moduleDir": str((extension or ROOT / "apps/chrome") / "lib"),
                })
                subprocess.run(["node", str(panel_fixture)], input=node_input, text=True,
                               check=True, timeout=35, creationflags=NO_WINDOW)
                before = {"operation": "browser_tabs", "read_only": True, "args": {"device_id": device["device_id"]}}
                job = call(owner, "prstudio_command", before)[1]["structuredContent"]
                device_auth = {"X-PRStudio-Device-Key": device["device_key"]}
                leased = request(endpoint + "?browser=/tasks/next", headers=device_auth)[2]
                claimed = leased["task"]
                verify(leased.get("queue_follow_up_ms") == [4500, 11000], "only a new lease schedules bounded follow-up")
                busy = request(endpoint + "?browser=/tasks/next", headers=device_auth)[2]
                verify(busy["task"] is None and "queue_follow_up_ms" not in busy, "busy lane never schedules more polling")
                verify(claimed["task_uuid"] == job["task_id"] and claimed["action"] == "playwright_list_pages",
                       "browser receives the exact MCP job from the resident queue")
                original = endpoint + "?browser=/tasks/" + claimed["task_uuid"]
                lease = {"lease_token": claimed["lease_token"]}
                verify(request(original + "/running", {"lease_token": secrets.token_hex(32)}, device_auth)[0] == 409,
                       "wrong lease cannot start the browser job")
                verify(request(original + "/running", lease, device_auth)[0] == 200, "lease transitions to running")

                # Advance only device presence in the disposable fixture, not
                # lease expiry or task state. This avoids a 90-second sleep.
                # This branch has no browser or concurrent device requests.
                ledger_path = directory / "private" / "resident-browser-ledger.php"
                prefix = b"<?php exit; ?>\n"

                def age_presence():
                    raw = ledger_path.read_bytes()
                    assert raw.startswith(prefix)
                    ledger = json.loads(raw[len(prefix):])
                    ledger["devices"][device["device_id"]]["last_seen"] = int(time.time()) - 100
                    staged = ledger_path.with_suffix(".fixture")
                    staged.write_bytes(prefix + json.dumps(ledger, separators=(",", ":")).encode())
                    staged.chmod(0o600)
                    os.replace(staged, ledger_path)

                def device_online():
                    rows = call(owner, "prstudio_command", {"operation": "browser.devices", "read_only": True})[1]["structuredContent"]["devices"]
                    return next(row["online"] for row in rows if row["device_id"] == device["device_id"])

                age_presence()
                verify(not device_online(), "stale presence is offline before authenticated task traffic")
                verify(request(original + "/heartbeat", {"lease_token": secrets.token_hex(32)}, device_auth)[0] == 409
                       and not device_online(), "rejected task heartbeat cannot refresh device presence")
                verify(request(original + "/heartbeat", lease, device_auth)[0] == 200 and device_online(),
                       "accepted task heartbeat refreshes presence without a separate device heartbeat")
                age_presence()
                verify(not device_online() and request(original, headers=device_auth)[0] == 200 and device_online(),
                       "authenticated original task read refreshes presence")
                age_presence()
                # The wire limit must admit the broker's bounded receipts.
                # Use inert synthetic content; no browser action is simulated
                # as an independently verified page effect.
                receipt = {"ok": True, "tabs": [], "fixture": "x" * (300 * 1024)}
                oversized = {"ok": True, "fixture": "x" * (513 * 1024)}
                verify(request(original + "/complete", lease | {"result": oversized}, device_auth)[0] == 413,
                       "semantic receipt limit rejects oversized payload")
                verify(request(original, headers=device_auth)[2]["status"] == "running",
                       "oversized receipt does not terminalize the original job")
                verify(request(original + "/checkpoint", lease | {"step_index": 0, "result": receipt}, device_auth)[0] == 200,
                       "checkpoint accepts a bounded receipt above 256 KiB")
                verify(request(original + "/complete", lease | {"result": receipt}, device_auth)[0] == 200 and device_online(),
                       "browser submits its terminal result to the resident gateway")
                replay = request(original + "/complete", lease | {"result": receipt}, device_auth)
                verify(replay[0] == 200 and replay[2].get("idempotent_replay") is True,
                       "duplicate large terminal receipt is acknowledged without a second execution")
                result = call(owner, "prstudio_job", {"job_id": job["job_id"]})[1]["structuredContent"]
                verify(result["terminal"] and result["status"] == "completed", "RpConnector reads the original job result")
                verify(result["result"] == receipt, "MCP reads the exact bounded terminal payload")

                # Exercise expiration without a long real-time delay: only
                # age the lease in this disposable, single-client fixture.
                for started in (False, True):
                    pending = call(owner, "prstudio_command", before)[1]["structuredContent"]
                    assignment = request(endpoint + "?browser=/tasks/next", headers=device_auth)[2]["task"]
                    verify(assignment["task_uuid"] == pending["task_id"], "expiration fixture claims original task")
                    task_url = endpoint + "?browser=/tasks/" + assignment["task_uuid"]
                    token = {"lease_token": assignment["lease_token"]}
                    if started:
                        verify(request(task_url + "/running", token, device_auth)[0] == 200, "expiration fixture starts task")
                    stored = ledger_path.read_bytes()
                    state = json.loads(stored[len(prefix):])
                    state["tasks"][assignment["task_uuid"]]["lease_expiry"] = int(time.time()) - 1
                    staged = ledger_path.with_suffix(".fixture")
                    staged.write_bytes(prefix + json.dumps(state, separators=(",", ":")).encode())
                    staged.chmod(0o600)
                    os.replace(staged, ledger_path)
                    expired = call(owner, "prstudio_job", {"job_id": pending["job_id"]})[1]["structuredContent"]
                    expected = "browser_lease_lost" if started else "browser_lease_expired_before_dispatch"
                    verify(expired["status"] == "expired" and expired["error"]["code"] == expected
                           and expired["error"]["executed"] is (None if started else False)
                           and expired["error"]["mutated"] is (None if started else False),
                           "expired running lease preserves uncertainty" if started else "expired assignment proves no dispatch")
                    verify(request(task_url + "/running", token, device_auth)[0] == 409,
                           "expired lease cannot authorize a new dispatch")
                    late_payload = {"executed": True, "fixture": "original browser report"}
                    wire_receipt = token | {"result": late_payload}
                    verify(request(task_url + "/complete", wire_receipt | {"lease_token": secrets.token_hex(32)}, device_auth)[0] == 409,
                           "late receipt rejects a replacement lease")
                    late = request(task_url + "/complete", wire_receipt, device_auth)
                    if started:
                        verify(late[0] == 200 and late[2]["status"] == "expired" and late[2]["late_receipt_ack"] == "complete",
                               "original device receives an explicit evidence-only acknowledgement")
                        repeated = request(task_url + "/complete", wire_receipt, device_auth)
                        verify(repeated[0] == 200 and repeated[2]["idempotent_replay"] is True,
                               "identical late receipt is acknowledged idempotently")
                        verify(request(task_url + "/fail", token | {"error": {"code": "different"}}, device_auth)[0] == 409,
                               "conflicting late receipt cannot replace original evidence")
                        recovered = call(owner, "prstudio_job", {"job_id": pending["job_id"]})[1]["structuredContent"]
                        verify(recovered["status"] == "expired" and recovered["result"] == expired["result"] and
                               recovered["error"] == expired["error"] and recovered["executed"] is None and
                               recovered["late_receipt"]["kind"] == "complete" and
                               recovered["late_receipt"]["payload"] == late_payload and
                               len(recovered["late_receipt"]["sha256"]) == 64,
                               "original OAuth job exposes the receipt without promoting expiry to success")
                    else:
                        verify(late[0] == 409, "an undispatched expiry cannot accept completion evidence")
                    verify(request(endpoint + "?browser=/tasks/next", headers=device_auth)[2]["task"] is None,
                           "expired job is never silently replayed")

                for started in (False, True):
                    pending = call(owner, "prstudio_command", before)[1]["structuredContent"]
                    assignment = request(endpoint + "?browser=/tasks/next", headers=device_auth)[2]["task"]
                    verify(assignment["task_uuid"] == pending["task_id"], "cancellation uses original assignment")
                    task_url = endpoint + "?browser=/tasks/" + assignment["task_uuid"]
                    credential = {"lease_token": assignment["lease_token"]}
                    if started:
                        verify(request(task_url + "/running", credential, device_auth)[0] == 200,
                               "cancellation fixture acknowledges execution")
                    cancelled = call(owner, "prstudio_cancel", {"job_id": pending["job_id"]})[1]["structuredContent"]
                    verify(cancelled["status"] == "cancelled" and cancelled["error"]["cancelled_after_start"] is started
                           and cancelled["executed"] is (None if started else False),
                           "cancellation records whether running was acknowledged")
                    verify(request(task_url + "/heartbeat", credential, device_auth)[0] == 409,
                           "cancelled lease cannot authorize further execution")
                    wire = credential | {"result": {"fixture": "original cancelled job receipt"}}
                    delivery = request(task_url + "/complete", wire, device_auth)
                    if started:
                        verify(delivery[0] == 200 and delivery[2].get("late_receipt_ack") == "complete",
                               "running cancellation accepts evidence on the original device")
                        saved = call(owner, "prstudio_job", {"job_id": pending["job_id"]})[1]["structuredContent"]
                        verify(saved["status"] == "cancelled" and saved["late_receipt"]["payload"] == wire["result"],
                               "late receipt preserves cancellation and is readable on the original job")
                    else:
                        verify(delivery[0] == 409, "cancellation before running rejects completion evidence")
                    verify(request(endpoint + "?browser=/tasks/next", headers=device_auth)[2]["task"] is None,
                           "cancelled jobs cannot be dispatched again")
        finally:
            service.terminate()
            service.wait(timeout=10)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", required=True)
    parser.add_argument("--browser")
    parser.add_argument("--wordpress-offline", action="store_true")
    parser.add_argument("--packaged", action="store_true", help="Run the same proof against the two canonical archives")
    options = parser.parse_args()
    with tempfile.TemporaryDirectory(prefix="rpconnector-standalone-") as directory:
        work = Path(directory)
        if options.packaged:
            dependencies = ROOT.parent
            version = json.loads((ROOT.parent.parent / "BrowserExtension/manifest.json").read_bytes())["version"]
            for archive, prefix in (("RpConnector-Gateway.zip", "standalone-gateway"),
                                    (f"RpSuite-Chrome-{version}.zip", "BrowserExtension")):
                with zipfile.ZipFile(dependencies / archive) as package:
                    verify(bool(package.namelist()) and all(name.startswith(prefix + "/") and
                           all(part not in {".", ".."} for part in name.split("/")) and "\\" not in name
                           for name in package.namelist()), f"{archive} has the canonical package layout")
                    package.extractall(work)
            run_test(options.php, options.browser, work, options.wordpress_offline,
                     work / "standalone-gateway", work / "BrowserExtension")
        else:
            run_test(options.php, options.browser, work, options.wordpress_offline)


if __name__ == "__main__":
    main()
