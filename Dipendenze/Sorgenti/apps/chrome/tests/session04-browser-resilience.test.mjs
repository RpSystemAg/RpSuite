import fs from 'node:fs';
import assert from 'node:assert/strict';
import { boundedCrawlerOptions, publicCrawlUrl, parseRobotsRules, robotsPathAllowed } from '../lib/resilience.js';
const origin = 'https://fixture.test';
for (const path of ['/wp-admin/plugins.php','/sub/WP-ADMIN/edit.php','/%2577p-admin%252fplugins.php',
  '/wp-login.php?action=logout&_wpnonce=synthetic','/products?add-to-cart=123',
  '/products?%2561ction=delete','/mio-account/','/carrello/','/checkout/',
  '/wp-json/wc/store/v1/cart','/product?token=synthetic','https://user:pass@fixture.test/public',
  'javascript:alert(1)']) assert.equal(publicCrawlUrl(path, origin), null, path);
assert.equal(publicCrawlUrl('/shop/?page=2#section', origin), origin + '/shop/?page=2');
assert.equal(publicCrawlUrl('/categoria-prodotto/vini/', origin), origin + '/categoria-prodotto/vini/');

assert.deepEqual(boundedCrawlerOptions({max_pages: 'invalid', max_depth: 0, concurrency: 999, delay_ms: -3, allow_cross_origin: 'false'}), {
  maxPages: 25, maxDepth: 0, concurrency: 4, delayMs: 100, allowCrossOrigin: false,
});
assert.equal(boundedCrawlerOptions({browser: {allowCrossOrigin: true}, maxPages: 3.8}).allowCrossOrigin, true);
assert.equal(boundedCrawlerOptions({maxPages: 3.8}).maxPages, 3);

const robots = parseRobotsRules(`User-agent: *
Disallow: /
User-agent: RPsuITE
User-agent: companion
Disallow: /private/*
Allow: /private/download$
Disallow: /private/tie$
Allow: /private/tie$
User-agent: rpsuite
Disallow: /café
Disallow: /docs?token=*
Disallow: /literal%2Fslash
`);
assert.equal(robotsPathAllowed(robots, '/public'), true);
assert.equal(robotsPathAllowed(robots, '/private/secret'), false);
assert.equal(robotsPathAllowed(robots, '/private/download'), true);
assert.equal(robotsPathAllowed(robots, '/private/download/extra'), false);
assert.equal(robotsPathAllowed(robots, '/private/tie'), true);
assert.equal(robotsPathAllowed(robots, '/caf%C3%A9'), false);
assert.equal(robotsPathAllowed(robots, '/docs?token=one'), false);
assert.equal(robotsPathAllowed(robots, '/literal/slash'), true);
assert.equal(robotsPathAllowed(robots, '/literal%2fslash'), false);
assert.equal(robotsPathAllowed(parseRobotsRules('User-agent: *\nDisallow: /'), '/anything'), false);

const worker = fs.readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');
const runtime = fs.readFileSync(new URL('../page-runtime.js', import.meta.url), 'utf8');

const sliceFunction = (source, startMarker, endMarker) => {
  const start = source.indexOf(startMarker);
  const end = source.indexOf(endMarker, start + startMarker.length);
  assert.ok(start >= 0 && end > start, `missing function section ${startMarker}`);
  return source.slice(start, end);
};

// browser_find uses the CDP candidate universe. Compatibility runtime support
// remains separately tested, but is not a fallback for normal discovery.
assert.ok(runtime.includes('if (action === "find_candidates") return findCandidates();'), 'page runtime lacks DOM candidate enumeration');
const findSection = sliceFunction(worker, 'async function findElementCandidates', '\nasync function locateViaAccessibilityCdp');
assert.ok(findSection.includes('collectCdpFirstCandidates'), 'find lost persistent CDP candidates');
assert.ok(!findSection.includes('collectDomRuntimeFindCandidates'), 'find still uses page-runtime candidates');
assert.ok(findSection.includes('captured.candidates'), 'find does not use CDP identity');
assert.ok(findSection.includes('source: String(row?.target?.source || "")'), 'find result does not expose candidate source');

// A runtime/watch error during postcondition readback is not evidence that a
// mutation failed. Readback must use the resilient locator chain and return
// unknown rather than false when the surface cannot be observed.
const postSection = sliceFunction(worker, 'async function verifyPostcondition', '\nfunction normalizeVerificationText');
assert.ok(postSection.includes('runDomAction(tabId, "locate"'), 'postcondition still depends directly on the fragile page-runtime waiter');
assert.ok(postSection.includes('accepted: null, reason: "postcondition_observation_unavailable"'), 'unobservable postcondition is still classified as rejection');
assert.ok(postSection.includes('urlMatches(lastUrl, expectedUrl)'), 'URL watcher race is not reconciled with final tab readback');
assert.ok(postSection.includes('code === "element_not_found"'), 'absence postcondition cannot distinguish not-found from runtime failure');

// Once a native click is dispatched with a verified hit, unknown application
// effect must prohibit blind replay.
const clickSection = sliceFunction(worker, 'if (action === "click") {', '\n  if (["fill", "type_text"].includes(action))');
assert.ok(clickSection.includes('do_not_replay: !effectObserved'), 'unknown click effect does not prohibit replay');
assert.ok(clickSection.includes('readback_required_before_retry: !effectObserved'), 'unknown click effect does not require readback before retry');

console.log('session04-browser-resilience: ok');
