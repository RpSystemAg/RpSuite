import test from "node:test";
import assert from "node:assert/strict";
import { composeWordPressRestUrl } from "../lib/wp-rest-url.js";
test("query-style WordPress REST route and pagination", () => {
 const url = composeWordPressRestUrl("http://127.0.0.1:18888/index.php?rest_route=%2Fprstudio-unified%2Fv1", "/tasks/next?wait=10");
 assert.equal(url.origin, "http://127.0.0.1:18888");
 assert.equal(url.searchParams.get("rest_route"), "/prstudio-unified/v1/tasks/next");
 assert.equal(url.searchParams.get("wait"), "10");
});
test("pretty WordPress REST route unchanged", () => {
 const url = composeWordPressRestUrl("https://example.invalid/wp-json/prstudio-unified/v1", "/device/heartbeat");
 assert.equal(url.href, "https://example.invalid/wp-json/prstudio-unified/v1/device/heartbeat");
});
test("reject cross-origin path", () => {
 assert.throws(() => composeWordPressRestUrl("https://example.invalid/?rest_route=/v1", "//evil.invalid/x"), /origin_mismatch/);
});
