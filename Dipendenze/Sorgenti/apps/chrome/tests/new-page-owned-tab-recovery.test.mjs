import fs from 'node:fs';
import assert from 'node:assert/strict';
const source = fs.readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');
assert.ok(source.includes('action === "playwright_new_page" && actionResult?.created === true'));
assert.ok(source.includes('await listOwnedTabs().catch(() => [])'));
assert.ok(source.includes('officialDispatchStartedAt'));
assert.ok(source.includes('candidateUrl === finalUrl || (finalOrigin && candidateOrigin === finalOrigin)'));
console.log('new-page-owned-tab-recovery: ok');
