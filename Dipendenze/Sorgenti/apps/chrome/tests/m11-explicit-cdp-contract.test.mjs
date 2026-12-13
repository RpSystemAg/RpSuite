import test from 'node:test';
import assert from 'node:assert/strict';
import { RAW_CDP_METHODS, validateCdpCommand } from '../lib/policy.js';
import { createResidentCdpFixture } from './resident-cdp-fixture.mjs';

test('only explicitly declared read-only CDP methods are caller-selectable', async () => {
  const fixture = createResidentCdpFixture();
  for (const method of ['Page.someFutureMethod', 'Runtime.terminateExecution', 'Network.clearBrowserCookies', 'Target.getTargets']) {
    assert.equal(validateCdpCommand(method, {}, 'raw').ok, false, method);
    await assert.rejects(fixture.cdp(7, method, {}, 'raw'));
  }
  assert.deepEqual(fixture.commands, []);
});

test('declared raw CDP shapes dispatch through the resident owned-tab boundary', async () => {
  const fixture = createResidentCdpFixture();
  for (const method of RAW_CDP_METHODS) {
    await fixture.cdp(7, method, {}, 'raw');
  }
  assert.equal(fixture.commands.length, RAW_CDP_METHODS.length);
  assert.ok(fixture.commands.every(command => command.tabId === 7));
});
