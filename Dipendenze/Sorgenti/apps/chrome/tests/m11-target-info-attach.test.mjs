import test from 'node:test';
import assert from 'node:assert/strict';
import { createResidentCdpFixture } from './resident-cdp-fixture.mjs';

test('resident CDP cannot address browser-wide or foreign targets', async () => {
  const fixture = createResidentCdpFixture();
  for (const method of [
    'Target.getTargetInfo',
    'Target.getTargets',
    'Target.attachToTarget',
    'Browser.getVersion',
    'Page.navigate',
  ]) await assert.rejects(fixture.cdp(7, method, {}, 'raw'));
  assert.deepEqual(fixture.attachments, []);
  assert.deepEqual(fixture.commands, []);
});

test('resident debugger commands are attached to the explicitly owned tab only', async () => {
  const fixture = createResidentCdpFixture([7]);
  await assert.rejects(fixture.cdp(8, 'Page.getFrameTree', {}, 'raw'), /browser_tab_not_owned/);
  assert.deepEqual(fixture.attachments, []);
  assert.deepEqual(fixture.commands, []);
  await fixture.cdp(7, 'Page.getFrameTree', {}, 'raw');
  assert.deepEqual(fixture.attachments, [7]);
  assert.deepEqual(fixture.commands.map(({ tabId, method }) => ({ tabId, method })), [
    { tabId: 7, method: 'Page.getFrameTree' },
  ]);
});
