import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { canFreshRestart, isDebuggerSessionBusy, isRetrySafeFailure, REMOTE_MAX_STEP_ATTEMPTS } from '../lib/remote-recovery.js';
import { validateCdpCommand, RAW_CDP_METHODS } from '../lib/policy.js';
import { actionToSteps } from '../lib/protocol.js';
import { normalizeBrowserFailure } from '../lib/browser-failure-taxonomy.js';

test('foreign debugger blocks waits without AX fallback, timeout, retry or fresh restart', async () => {
  const source = readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');
  const section = (start, end) => {
    const from = source.indexOf(start), to = source.indexOf(end, from);
    assert.ok(from >= 0 && to > from);
    return source.slice(from, to);
  };
  const functions = [
    section('async function waitForCdpSelector(', 'async function waitForOwnedSelectorCondition('),
    section('function unavailableCdpMatch(', 'async function focusViaCdp('),
    section('function serializeError(', 'function logError('),
  ].join('\n');
  for (const code of ['cdp_target_busy_unowned', 'CDP_SESSION_BUSY']) {
    const busy = Object.assign(new Error('debugger unavailable'), { code, details: { tabId: 7, owned: false } });
    const calls = [];
    const runtime = runInNewContext(functions + '\n({waitForCdpSelector,serializeTerminalBrowserError})', {
      normalizeBrowserFailure, isDebuggerSessionBusy, isCdpElementRef: () => false, cdpDomArgs: step => step,
      attachDebuggerIfNeeded: async id => { calls.push(id); throw busy; },
      locateViaAccessibilityCdp: async () => { calls.push('AX'); return null; },
      sleep: () => assert.fail('debugger conflict must not be polled'),
    });
    await assert.rejects(runtime.waitForCdpSelector(7, { selector: '#proof' }), error => error === busy);
    assert.deepEqual(calls, [7]);
    const receipt = runtime.serializeTerminalBrowserError(busy);
    assert.equal(receipt.code, 'CDP_SESSION_BUSY');
    assert.equal(receipt.legacyCode, code === receipt.code ? null : code);
    assert.equal(receipt.httpStatus, 409);
    assert.equal(receipt.failureClass, 'precondition_failure');
    assert.equal(receipt.userActionRequired, true);
    assert.equal(receipt.retryable, false);
    assert.equal(receipt.details.owned, false);
    for (const raw of [busy, receipt]) {
      const hints = { ...raw, preDispatch: true, retryable: true, userActionRequired: false };
      assert.equal(normalizeBrowserFailure(hints).retryable, false);
      assert.equal(normalizeBrowserFailure(hints).userActionRequired, true);
      for (const type of ['wait_selector', 'dom_snapshot', 'click']) {
        assert.equal(isRetrySafeFailure({ type }, hints), false);
        assert.equal(canFreshRestart({ stepIndex: 0 }, { type }, hints, REMOTE_MAX_STEP_ATTEMPTS), false);
      }
    }
  }
});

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

test('browser close, stale ownership and timeout receipts have distinct recovery semantics', () => {
  for (const [raw, expected] of [['controlled_tab_closed', 'CONTROLLED_TAB_CLOSED'],
    ['explicit_tab_not_owned', 'TAB_NOT_CONTROLLED'], ['tab_not_controlled', 'TAB_NOT_CONTROLLED']]) {
    const failure = normalizeBrowserFailure({ code: raw, retryable: true });
    assert.equal(failure.code, expected);
    assert.equal(failure.httpStatus, 409);
    assert.equal(failure.retryable, false);
  }
  for (const [raw, stage] of [['API_TIMEOUT', 'gateway_headers'], ['API_BODY_TIMEOUT', 'gateway_body'],
    ['CDP_TIMEOUT', 'debugger_command'], ['AGENT_TAB_NAVIGATION_TIMEOUT', 'navigation'],
    ['CHROME_API_TIMEOUT', 'browser_api'], ['network_timeout', 'unknown']]) {
    const failure = normalizeBrowserFailure({ code: raw, retryable: true });
    assert.equal(failure.code, 'NETWORK_TIMEOUT');
    assert.equal(failure.timeoutStage, stage);
    assert.equal(failure.httpStatus, 504);
    assert.equal(failure.retryable, false);
    assert.equal(normalizeBrowserFailure({ code: raw, details: { preDispatch: true } }).retryable, true);
    assert.equal(normalizeBrowserFailure({ code: raw, details: { preDispatch: true, do_not_repeat_mutation: true } }).retryable, false);
  }
});

test('element preconditions and committed navigation mismatches carry no replay authority', () => {
  for (const raw of ['element_not_found', 'cdp_target_not_stable', 'semantic_target_stale', 'semantic_target_ambiguous']) {
    const outcome = normalizeBrowserFailure({ code: raw, retryable: true, details: { preDispatch: true } });
    assert.equal(outcome.code, raw.toUpperCase());
    assert.equal(outcome.httpStatus, 409);
    assert.equal(outcome.retryable, false);
  }
  const nav = normalizeBrowserFailure({ code: 'navigation_effect_unverified', retryable: true,
    details: { executed: true, do_not_repeat_mutation: true } });
  assert.equal(nav.code, 'NAVIGATION_FAILED');
  assert.equal(nav.retryable, false);
  const url = 'https://example.test/actual';
  assert.equal(actionToSteps('playwright_goto', { tab_id: 7, url: 'https://example.test/start', expected_final_url: url })[0].expectedFinalUrl, url);
  assert.equal(actionToSteps('playwright_new_page', { url: 'https://example.test/start', expected_final_url: url })[0].expectedFinalUrl, url);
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
