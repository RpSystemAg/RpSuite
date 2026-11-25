import fs from 'node:fs';
import assert from 'node:assert/strict';
const source = fs.readFileSync(new URL('../lib/rp-playwright-extension-bridge.js', import.meta.url), 'utf8');
for (const method of ['chrome.tabs.query','chrome.tabs.get','chrome.tabs.update','chrome.windows.get','chrome.windows.getCurrent','chrome.windows.getAll']) {
  assert.ok(source.includes(`"${method}"`), `missing protocol-v2 bridge method ${method}`);
}
assert.ok(source.includes('chrome.tabs.onUpdated'));
assert.ok(source.includes('browser_tab_not_owned'));
assert.ok(source.includes('method === "rpsuite.executeAction"'), 'missing Local Agent resident executeAction bridge method');
assert.ok(source.includes('__RPSUITE_EXECUTE_ACTION__'), 'executeAction must delegate to the resident runtime hook');

console.log('browser-bridge-compat: ok');
