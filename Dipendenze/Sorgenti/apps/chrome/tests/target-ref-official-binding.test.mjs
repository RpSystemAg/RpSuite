import assert from 'node:assert/strict';
import fs from 'node:fs';
import { hasExtensionTargetRef, buildOfficialRequest } from '../lib/playwright-official-lane.js';

assert.equal(hasExtensionTargetRef({ targetRef: 'prst_doc_e23' }), true);
assert.equal(hasExtensionTargetRef({ target_ref: 'ax_123' }), true);
assert.equal(hasExtensionTargetRef({ selector: '#save' }), false);

const tab = { id: 123, url: 'https://merchants.google.com/mc/products/diagnostics', title: 'Merchant', windowId: 1 };
assert.ok(buildOfficialRequest('playwright_click', { selector: '#save' }, tab), 'native Playwright locator lost official binding');

const worker = fs.readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');
assert.ok(worker.includes('explicit_official_tab_auto_adoption'), 'exact explicit tab is not auto-adopted/rebound safely');
assert.ok(worker.includes('if (hasExtensionTargetRef(officialArgs)) return null;'), 'targetRef actions are still offloaded away from the extension registry');
assert.ok(worker.includes('Un targetRef può essere eseguito solo sulla stessa tab deterministica'), 'targetRef without tab does not fail closed');
assert.ok(worker.includes('executed: false, mutated: false'), 'pre-dispatch binding failures do not expose non-execution evidence');
assert.ok(worker.includes('return runNativeElementAction(tabId, step.type, step);'), 'resident targetRef interaction path is missing');
console.log('target-ref-official-binding: ok');
