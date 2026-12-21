"""Verify the disposable WordPress staging and its independent Store API oracle."""

import argparse
from contextlib import contextmanager
import json
from pathlib import Path
import subprocess
from tempfile import TemporaryDirectory
import time
from urllib.request import build_opener, ProxyHandler

from qa_factory import listening, require, verified_inputs, wp_setup


BASE = "http://127.0.0.1:39474"
TITLE = "RpSuite staging product"
PRICE = "1945"


@contextmanager
def serve(php, wp, work):
    router = work / "router.php"
    router.write_text("<?php require __DIR__.'/wordpress/index.php';", encoding="utf-8")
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


def verify(php, inputs, work):
    require(not listening(39474), "The staging HTTP port is already in use")
    require(listening(39473), "The isolated MariaDB service is unavailable")
    receipt = verified_inputs(inputs)
    wp = wp_setup(inputs, work)

    def cli(script):
        return subprocess.check_output([php, "-d", "display_errors=stderr", str(script)],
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
update_option('woocommerce_coming_soon', 'no');
$product = new WC_Product_Simple();
$product->set_name('RpSuite staging product');
$product->set_regular_price('19.45');
$product->set_status('publish');
$id = $product->save();
global $wpdb;
$title = $wpdb->get_var($wpdb->prepare("SELECT post_title FROM {$wpdb->posts} WHERE ID=%d", $id));
echo 'QA_PRODUCT '.json_encode(['id'=>$id,'title'=>$title], JSON_THROW_ON_ERROR).PHP_EOL;
""", encoding="utf-8")
    product = record(cli(fixture), "QA_PRODUCT ")
    require(product["id"] > 0 and product["title"] == TITLE, "The fixture was not persisted in MariaDB")

    with serve(php, wp, work):
        client = build_opener(ProxyHandler({}))
        with client.open(f"{BASE}/?rest_route=/wc/store/v1/products/{product['id']}", timeout=20) as response:
            public = json.load(response)
        require(public["id"] == product["id"] and public["name"] == TITLE
                and public["prices"]["price"] == PRICE, "Store API did not expose the persisted product")

    print(json.dumps({"scope": "staging-bootstrap-and-independent-store-read",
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
