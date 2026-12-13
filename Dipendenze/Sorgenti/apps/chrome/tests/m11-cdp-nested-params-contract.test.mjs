import test from 'node:test';
import assert from 'node:assert/strict';
import { createResidentCdpFixture } from './resident-cdp-fixture.mjs';

test('raw CDP rejects nested or unclassified parameters before resident dispatch', async () => {
  const fixture = createResidentCdpFixture();
  for (const [method, params] of [
    ['DOM.querySelector', { nodeId: 1, selector: '#target', extra: { privileged: true } }],
    ['DOM.getDocument', { depth: { unbounded: true } }],
    ['Page.getFrameTree', { frameId: ['foreign-frame'] }],
    ['Page.captureScreenshot', { format: 'png' }],
    ['Fetch.enable', { patterns: [{ urlPattern: '*' }] }],
  ]) {
    await assert.rejects(fixture.cdp(7, method, params, 'raw'));
  }
  assert.deepEqual(fixture.attachments, []);
  assert.deepEqual(fixture.commands, []);
});

test('documented scalar read parameters remain available through the resident CDP executor', async () => {
  const fixture = createResidentCdpFixture();
  const result = await fixture.cdp(7, 'DOM.querySelector', { nodeId: 1, selector: '#target' }, 'raw');
  assert.equal(result.tabId, 7);
  assert.deepEqual(fixture.attachments, [7]);
  assert.equal(fixture.commands.length, 1);
});
