"""Verify the disposable WordPress staging and its independent Store API oracle."""

import argparse
import base64
import hashlib
from contextlib import contextmanager
import json
from pathlib import Path
import secrets
import subprocess
from tempfile import TemporaryDirectory
import time
from urllib.parse import parse_qs, urlencode, urlsplit
from urllib.request import build_opener, ProxyHandler

from qa_factory import listening, require, verified_inputs, wp_setup


BASE = "http://127.0.0.1:39474"
TITLE = "RpSuite staging product"
PRICE = "1945"
UPDATED_TITLE = "RpSuite staging product updated"


@contextmanager
def serve(php, wp, work):
    router = work / "router.php"
    router.write_text("""<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (in_array($path, ['/wp-login.php', '/wp-admin/admin-post.php'], true)) return false;
require __DIR__.'/wordpress/index.php';
""", encoding="utf-8")
    with (work / "php-http.log").open("wb") as log:
        process = subprocess.Popen(
            [php, "-S", "127.0.0.1:39474", "-t", str(wp), str(router)],
            cwd=wp, stdout=log, stderr=subprocess.STDOUT,
        )
        try:
            until = time.monotonic() + 15
            while not listening(39474):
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


def test_wordpress_mcp(product_id, read_database):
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
            require(url.scheme == "http" and url.netloc == "127.0.0.1:39474", "MCP resource escaped staging")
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
            page.locator("#user_login").fill("qaadmin")
            page.locator("#user_pass").fill("qa-fixture-only-password")
            page.locator("#wp-submit").click()
            page.locator('button[name="decision"][value="approve"]').wait_for()
            params["_wpnonce"] = page.locator('input[name="_wpnonce"]').input_value()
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

            def rpc(method, args, token=bearer):
                nonlocal rpc_id
                rpc_id += 1
                headers = {"Accept": "application/json", "MCP-Protocol-Version": "2025-06-18"}
                if token:
                    headers["Authorization"] = "Bearer " + token
                response = http.post(endpoint, data={"jsonrpc": "2.0", "id": rpc_id, "method": method, "params": args},
                                     headers=headers, max_redirects=0)
                if token is None:
                    return response.status
                require(response.ok, f"WordPress MCP {method} HTTP {response.status}")
                wire = response.json()
                require(wire.get("id") == rpc_id and isinstance(wire.get("result"), dict), f"Invalid MCP {method} envelope")
                result = wire["result"]
                if result.get("isError"):
                    error = result.get("structuredContent", {}).get("error") or {}
                    raise ValueError(f"WordPress MCP {method} returned {error.get('code', 'isError')}")
                return result

            init = {"protocolVersion": "2025-06-18", "capabilities": {}, "clientInfo": {"name": "staging", "version": "1"}}
            require(rpc("initialize", init, None) == 401, "WordPress MCP accepted an unauthenticated request")
            require(bool(rpc("initialize", init).get("instructions")), "WordPress MCP did not advertise operating instructions")
            def call(name, args):
                return rpc("tools/call", {"name": name, "arguments": args}).get("structuredContent", {})

            uuid = secrets.token_hex(12)
            base = {"domain": "commerce", "entity": "product", "operation_kind": "capability",
                    "objective": "RpSuite staging " + uuid}
            call("prstudio_capability_search", {"query": "commerce.product.update", "domain": "commerce"})
            call("prstudio_capability_describe", {"capability": "commerce.product.update"})
            command = {**base, "operation": "commerce.product.update", "read_only": False,
                       "idempotency_key": "staging-update-" + uuid,
                       "args": {"id": product_id, "changes": {"name": UPDATED_TITLE}}}
            require(read_database(product_id)["title"] == TITLE, "The starting title already differs")
            original = call("prstudio_command", command)
            committed = read_database(product_id)
            require(committed["title"] == UPDATED_TITLE and committed["title_changes"] == 1,
                    "MCP update did not persist exactly one title change")
            replay = call("prstudio_command", command)
            require(read_database(product_id) == committed, "Replay changed the persisted fixture")
            return {"oauth": "real-wordpress-pkce", "unauthenticated_status": 401, "mutation": "database-read-back",
                    "idempotency_key": command["idempotency_key"], "original_status": original.get("status"),
                    "replay_status": replay.get("status")}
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
    fixture = work / "product.php"
    fixture.write_text("""<?php
require __DIR__.'/wordpress/wp-load.php';
if (PHP_SAPI !== 'cli' || wp_get_environment_type() !== 'local'
    || DB_NAME !== 'rpsuite_fixture' || DB_HOST !== '127.0.0.1:39473') {
    throw new RuntimeException('fixture fence');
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
$product = new WC_Product_Simple();
$product->set_name('RpSuite staging product');
$product->set_regular_price('19.45');
$product->set_status('publish');
$id = $product->save();
update_option('rpsuite_staging_product_id', $id, false);
global $wpdb;
$title = $wpdb->get_var($wpdb->prepare("SELECT post_title FROM {$wpdb->posts} WHERE ID=%d", $id));
echo 'QA_PRODUCT '.json_encode(['id'=>$id,'title'=>$title], JSON_THROW_ON_ERROR).PHP_EOL;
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

    with serve(php, wp, work):
        client = build_opener(ProxyHandler({}))
        with client.open(f"{BASE}/?rest_route=/wc/store/v1/products/{product['id']}", timeout=20) as response:
            public = json.load(response)
        require(public["id"] == product["id"] and public["name"] == TITLE
                and public["prices"]["price"] == PRICE, "Store API did not expose the persisted product")
        mcp = test_wordpress_mcp(product["id"], read_database)
        with client.open(f"{BASE}/?rest_route=/wc/store/v1/products/{product['id']}", timeout=20) as response:
            updated = json.load(response)
        require(updated["name"] == UPDATED_TITLE and updated["prices"]["price"] == PRICE,
                "Public Store API failed to observe just the title update")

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
