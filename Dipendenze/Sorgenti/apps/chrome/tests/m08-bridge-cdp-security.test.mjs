import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { validateCdpCommand } from '../lib/policy.js';
import { createResidentCdpFixture } from './resident-cdp-fixture.mjs';

test('resident raw CDP denies privileged browser and profile operations', async () => {
  const fixture = createResidentCdpFixture();
  for (const method of [
    'Browser.close', 'Browser.grantPermissions', 'Target.createTarget',
    'Target.attachToTarget', 'Storage.clearDataForOrigin', 'Network.setCookies',
    'Page.navigate', 'Page.printToPDF', 'Input.dispatchMouseEvent',
  ]) {
    assert.equal(validateCdpCommand(method, {}, 'raw').ok, false, method);
    await assert.rejects(fixture.cdp(7, method, {}, 'raw'));
  }
  assert.deepEqual(fixture.commands, []);
});

test('resident CDP keeps safe diagnostics and fails closed for unowned tabs', async () => {
  const fixture = createResidentCdpFixture([7]);
  assert.equal(validateCdpCommand('DOM.getDocument', { depth: 2 }, 'raw').ok, true);
  await assert.rejects(fixture.cdp(8, 'DOM.getDocument', { depth: 2 }, 'raw'), /browser_tab_not_owned/);
  await fixture.cdp(7, 'DOM.getDocument', { depth: 2 }, 'raw');
  assert.equal(fixture.commands.length, 1);
});

test('Chrome extension no longer requests native messaging', () => {
  const root = new URL('..', import.meta.url);
  const manifest = JSON.parse(fs.readFileSync(new URL('../manifest.json', import.meta.url), 'utf8'));
  const worker = fs.readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');
  assert.ok(!manifest.permissions.includes('nativeMessaging'));
  assert.doesNotMatch(worker, /connectNative\s*\(|sendNativeMessage\s*\(/);
  assert.ok(root.pathname.endsWith('/apps/chrome/'));
});
