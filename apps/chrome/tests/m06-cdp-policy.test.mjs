import test from 'node:test';
import assert from 'node:assert/strict';
import { validateCdpCommand, RAW_CDP_METHODS } from '../lib/policy.js';
import { actionToSteps } from '../lib/protocol.js';
import { normalizeBrowserFailure } from '../lib/browser-failure-taxonomy.js';

const reads = [
  'Page.getLayoutMetrics',
  'Page.getFrameTree',
  'DOM.getDocument',
  'DOM.querySelector',
  'Accessibility.getFullAXTree',
  'Performance.getMetrics',
];
const unsafe = [
  'Runtime.evaluate',
  'Runtime.callFunctionOn',
  'Page.navigate',
  'Page.captureScreenshot',
  'Page.addScriptToEvaluateOnNewDocument',
  'Browser.close',
  'Target.attachToTarget',
  'Target.createTarget',
  'Network.getResponseBody',
  'Network.setCookies',
  'Storage.getCookies',
  'Input.dispatchMouseEvent',
  'Input.dispatchKeyEvent',
  'Fetch.enable',
  'Page.handleJavaScriptDialog',
  'DOM.setAttributeValue'
];
test('M06 raw CDP limited to explicitly enumerated read methods', () => {
  assert.ok(RAW_CDP_METHODS.length > 0);
  for (const method of reads) {
    assert.equal(validateCdpCommand(method, {}, 'raw').ok, true, 'must allow '+method);
  }
  for (const method of unsafe) {
    const actual = validateCdpCommand(method, {}, 'raw');
    assert.equal(actual.ok, false, 'unsafe raw CDP accepted '+method);
    assert.equal(actual.code, 'cdp_method_forbidden');
  }
});
test('M06 raw CDP fail closed on malformed input, payloads, scope', () => {
  for (const method of ['','Runtime','foo.bar.baz','DOM.querySelector;Input.dispatchKeyEvent']) {
    assert.equal(validateCdpCommand(method, {}, 'raw').ok, false);
  }
  assert.equal(validateCdpCommand('Page.getLayoutMetrics', [], 'raw').ok, false);
  assert.equal(validateCdpCommand('Page.getLayoutMetrics', {x:'x'.repeat(2_000_001)}, 'raw').ok, false);
  assert.equal(validateCdpCommand('Page.getLayoutMetrics', {}, 'some_other_scope').ok, false);
});
test('M06 specialized internal lane remains functional', () => {
  for (const method of ['Input.dispatchMouseEvent','Runtime.evaluate','Page.captureScreenshot','Fetch.enable','Emulation.setDeviceMetricsOverride']) {
    assert.equal(validateCdpCommand(method, {}, 'internal').ok, true, 'internal regression '+method);
  }
});

test('raw text insertion is rejected with an exact typed route and cannot be retried as raw CDP', () => {
  const text = 'Milazzo Ω';
  const denied = validateCdpCommand('Input.insertText', { text }, 'raw');
  assert.equal(denied.ok, false);
  assert.equal(denied.recovery.operation, 'browser_type');
  assert.equal(denied.recovery.operation_kind, 'tool');
  const [typed] = actionToSteps('playwright_type', { tab_id: 13, selector: '#term', text });
  assert.equal(typed.type, 'type_text');
  assert.equal(typed.selector, '#term');
  assert.equal(typed.value, text);
  assert.equal(validateCdpCommand('Input.insertText', { text }, 'internal').ok, true);
  const outcome = normalizeBrowserFailure({ code: denied.code, message: 'Input.insertText', retryable: true, details: denied });
  assert.equal(outcome.retryable, false);
});
