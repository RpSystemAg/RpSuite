import test from 'node:test';
import assert from 'node:assert/strict';
import { createResidentCdpFixture } from './resident-cdp-fixture.mjs';

test('resident raw CDP rejects scalar type and range violations before debugger dispatch', async () => {
  const fixture = createResidentCdpFixture();
  for (const [method, params] of [
    ['DOM.querySelector', { nodeId: '1', selector: '#target' }],
    ['DOM.querySelector', { nodeId: 1, selector: { value: '#target' } }],
    ['DOM.getDocument', { depth: -2 }],
    ['DOM.getDocument', { depth: 1.5 }],
    ['DOM.describeNode', { nodeId: 0 }],
    ['Page.getFrameTree', { frameId: false }],
  ]) await assert.rejects(fixture.cdp(7, method, params, 'raw'));
  assert.deepEqual(fixture.commands, []);
});

test('resident raw CDP dispatch retains valid typed reads', async () => {
  const fixture = createResidentCdpFixture();
  await fixture.cdp(7, 'DOM.getDocument', { depth: -1, pierce: true }, 'raw');
  assert.equal(fixture.commands.length, 1);
  assert.deepEqual(fixture.commands[0].params, { depth: -1, pierce: true });
});
