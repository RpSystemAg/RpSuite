import test from 'node:test';
import assert from 'node:assert/strict';
import { INTERNAL_CDP_METHODS, RAW_CDP_METHODS } from '../lib/policy.js';
import { createResidentCdpFixture } from './resident-cdp-fixture.mjs';

const validRawParams = {
  'Accessibility.getPartialAXTree': { nodeId: 1 },
  'Accessibility.queryAXTree': { nodeId: 1 },
  'CSS.getComputedStyleForNode': { nodeId: 1 },
  'CSS.getMatchedStylesForNode': { nodeId: 1 },
  'DOM.describeNode': { nodeId: 1, depth: 1, pierce: true },
  'DOM.getAttributes': { nodeId: 1 },
  'DOM.getBoxModel': { nodeId: 1 },
  'DOM.getDocument': { depth: -1, pierce: true },
  'DOM.getOuterHTML': { nodeId: 1, includeShadowDOM: true },
  'DOM.querySelector': { nodeId: 1, selector: '#target' },
  'DOM.querySelectorAll': { nodeId: 1, selector: 'button' },
  'Page.getFrameTree': { frameId: 'root-frame' },
};

test('all resident raw CDP methods dispatch only on the owned tab', async () => {
  const fixture = createResidentCdpFixture();
  assert.equal(RAW_CDP_METHODS.length, 15);
  for (const method of RAW_CDP_METHODS) {
    await fixture.cdp(7, method, validRawParams[method] || {}, 'raw');
  }
  assert.equal(fixture.commands.length, RAW_CDP_METHODS.length);
  assert.ok(fixture.commands.every(command => command.tabId === 7));
});

test('internal mutation and browser-target methods are not exposed through raw CDP', async () => {
  const fixture = createResidentCdpFixture();
  const raw = new Set(RAW_CDP_METHODS);
  const internalOnly = INTERNAL_CDP_METHODS.filter(method => !raw.has(method));
  assert.ok(internalOnly.length > 50);
  for (const method of internalOnly) await assert.rejects(fixture.cdp(7, method, {}, 'raw'));
  assert.deepEqual(fixture.commands, []);
  assert.deepEqual(fixture.attachments, []);
});

test('unknown fields fail closed for every raw method', async () => {
  const fixture = createResidentCdpFixture();
  for (const method of RAW_CDP_METHODS) {
    await assert.rejects(fixture.cdp(7, method, { unclassified: true }, 'raw'));
  }
  assert.deepEqual(fixture.commands, []);
});
