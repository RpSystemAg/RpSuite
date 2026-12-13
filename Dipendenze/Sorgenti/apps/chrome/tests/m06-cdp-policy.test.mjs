import test from 'node:test';
import assert from 'node:assert/strict';
import { validateCdpCommand, RAW_CDP_METHODS } from '../lib/policy.js';
import { actionToSteps } from '../lib/protocol.js';
import { normalizeBrowserFailure } from '../lib/browser-failure-taxonomy.js';

test('deadline errors keep their phase and do not authorize an uncertain mutation replay', () => {
  const error = { code:'STEP_EXECUTION_TIMEOUT', message:'Il passaggio ensure_page non ha terminato entro 45000 ms.',
    details:{stepType:'ensure_page', timeoutMs:45000, do_not_repeat_mutation:true} };
  const timeout = normalizeBrowserFailure(error);
  assert.equal(timeout.code, 'STEP_TIMEOUT');
  assert.equal(timeout.httpStatus, 504);
  assert.equal(timeout.retryable, false);
  assert.equal(timeout.details.stepType, 'ensure_page');
  assert.equal(timeout.details.do_not_repeat_mutation, true);
  assert.equal(normalizeBrowserFailure({...error,details:{retrySafe:true}}).retryable, true);
});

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
  'Runtime.getHeapUsage',
  'HeapProfiler.takeHeapSnapshot',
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
  assert.equal(validateCdpCommand('Runtime.getHeapUsage', {}, 'internal').ok, false);
  assert.equal(validateCdpCommand('HeapProfiler.takeHeapSnapshot', {}, 'internal').ok, false);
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

test('raw CDP denies inherited schema keys and non-diagnostic target selectors', () => {
  for (const key of ['constructor','toString','__proto__','sessionId','targetId','frameId']) {
    assert.equal(validateCdpCommand('Page.getFrameTree', JSON.parse('{"'+key+'":"foreign"}'), 'raw').ok, false, key);
  }
  assert.equal(validateCdpCommand('Page.getFrameTree', {}, 'raw').ok, true);
});
