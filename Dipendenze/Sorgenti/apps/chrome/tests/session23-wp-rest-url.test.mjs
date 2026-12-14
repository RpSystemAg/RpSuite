import test from "node:test";
import assert from "node:assert/strict";
import { composeStandaloneGatewayUrl, composeWordPressRestUrl, isStandaloneGatewayUrl } from "../lib/wp-rest-url.js";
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
test("standalone pairing and polling retain the exact configured gateway script", () => {
 const base = "https://example.invalid/rpconnector/index.php";
 assert.equal(composeStandaloneGatewayUrl(base, "pair").href, base + "?browser=pair");
 const poll = composeStandaloneGatewayUrl(base, "/tasks/next?wait=10");
 assert.equal(poll.href, base + "?browser=%2Ftasks%2Fnext&wait=10");
 assert.equal(isStandaloneGatewayUrl(new URL(base + "?rest_route=/v1")), false);
 assert.equal(composeStandaloneGatewayUrl("http://127.0.0.1:8080/index.php", "pair").searchParams.get("browser"), "pair");
});
test("standalone routing rejects credential hints, other hosts, traversal and route aliases", () => {
 const base = "https://example.invalid/index.php";
 for (const badBase of ["https://user:pass@example.invalid/index.php", base + "?browser=pair", base + "#hidden", "http://example.invalid/index.php"]) {
  assert.throws(() => composeStandaloneGatewayUrl(badBase, "pair"), /endpoint_invalid/);
 }
 for (const route of ["//different.invalid/steal", "/tasks/../private", "/tasks/next#x", "/tasks/next?browser=pair"]) {
  assert.throws(() => composeStandaloneGatewayUrl(base, route), /route_(?:invalid|reserved)/);
 }
});
