import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { redactObservation } from '../lib/observation-security.js';

function fixture({ failReadiness = false } = {}) {
  const source = fs.readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');
  const start = source.indexOf('async function createOwnedAgentTab(state, urlInput, meta = {}) {');
  const end = source.indexOf('\nasync function registerAdoptedTab(', start);
  const guard = source.indexOf('function exactNavigationDestination(value) {');
  const guardEnd = source.indexOf('\nfunction urlMatches(', guard);
  assert.ok(start >= 0 && end > start, 'must exercise resident owned-tab creation');
  assert.ok(guard >= 0 && guardEnd > guard, 'must exercise the production destination guard');
  const calls = [];
  const liveTab = { id: 41, windowId: 2, url: 'https://example.test/', title: 'Fixture', status: 'complete' };
  const context = {
    URL,
    VISUAL_STRICT_MODE: 'visual_strict',
    taskAbortController: null,
    stateExecutionMode: () => 'standard',
    validateNavigationUrl: value => {
      const url = new URL(value);
      if (!['http:', 'https:'].includes(url.protocol)) throw new Error('navigation_scheme_rejected');
      return url.href;
    },
    ensureAgentWindow: async () => 2,
    assertNavigationBudget() {},
    assertOwnedTab: async () => {},
    isRestrictedLocalUrl: () => false,
    candidateTabUrl: (tab, fallback) => String(tab?.url || tab?.pendingUrl || fallback || ''),
    compareUrlEvidence: (actual, expected) => ({ matched: actual === expected }),
    redactObservation,
    registerOwnedTab: async (id, meta) => { calls.push(['register', id, meta]); },
    updateOwnedTab: async (id, meta) => { calls.push(['updateOwned', id, meta]); },
    bindTabAffinity: async (_state, id) => { calls.push(['bindAffinity', id]); },
    clearTabAffinityForTab: async id => { calls.push(['clearAffinity', id]); },
    unregisterOwnedTab: async id => { calls.push(['unregister', id]); },
    waitForTab: async id => {
      calls.push(['wait', id]);
      if (failReadiness) throw new Error('fixture_navigation_failed');
      return { ready: true };
    },
    fileTabIntoAgentGroup: async (_id, windowId) => { calls.push(['group', windowId]); },
    ensureVisualSessionLease: async () => null,
    visualSessionReceipt: () => null,
    codedError: (code, message, details) => Object.assign(new Error(message), { code, details }),
    chrome: {
      tabs: {
        create: async options => { calls.push(['create', options]); return { ...liveTab, url: options.url }; },
        update: async (id, options) => { calls.push(['navigate', id, options]); return { ...liveTab, ...options }; },
        get: async id => { calls.push(['get', id]); return { ...liveTab }; },
        remove: async id => { calls.push(['remove', id]); },
      },
      scripting: { executeScript: async () => [{ result: { readyState: 'complete', href: liveTab.url, hasDocumentElement: true, bodyLength: 10 } }] },
    },
  };
  vm.createContext(context);
  vm.runInContext(`${source.slice(guard, guardEnd)}\n${source.slice(start, end)}\nglobalThis.createResidentTab = createOwnedAgentTab;`, context, { timeout: 1500 });
  return { create: context.createResidentTab, calls };
}

test('resident tab is owned before the requested navigation and committed after readback', async () => {
  const f = fixture();
  const state = { taskId: 'task-1', tabId: 33, arguments: { _prstudio_lane_id: 'lane-1' } };
  const result = await f.create(state, 'https://example.test/', { waitUntil: 'interactive' });
  assert.equal(result.created, true);
  assert.equal(result.ownedBeforeNavigation, true);
  assert.equal(result.tabId, 41);
  assert.ok(f.calls.findIndex(([name]) => name === 'register') < f.calls.findIndex(([name]) => name === 'navigate'));
  assert.ok(f.calls.some(([name]) => name === 'bindAffinity'));
  assert.equal(state.tabId, 33);
});

test('failed navigation removes only the provisional tab and preserves prior lane affinity', async () => {
  const f = fixture({ failReadiness: true });
  const state = { taskId: 'task-1', tabId: 33, arguments: {} };
  await assert.rejects(f.create(state, 'https://example.test/'));
  assert.ok(f.calls.some(([name]) => name === 'unregister'));
  assert.ok(f.calls.some(([name]) => name === 'clearAffinity'));
  assert.ok(f.calls.some(([name, id]) => name === 'remove' && id === 41));
  assert.equal(f.calls.some(([name]) => name === 'bindAffinity'), false);
  assert.equal(state.tabId, 33);
});

test('a new tab binds only after the exact approved redirect destination commits', async () => {
  const accepted = fixture();
  const result = await accepted.create({tabId: 33}, 'https://example.test/entry', {expectedFinalUrl: 'https://example.test/'});
  assert.equal(result.redirected, true);
  assert.equal(result.urlEvidence.matchStrategy, 'exact_final_url');
  assert.ok(accepted.calls.some(([name]) => name === 'bindAffinity'));

  const rejected = fixture();
  await assert.rejects(rejected.create({tabId: 33}, 'https://example.test/entry', {expectedFinalUrl: 'https://example.test/other'}),
    error => error.code === 'navigation_effect_unverified' && error.details.do_not_repeat_mutation === true);
  assert.equal(rejected.calls.some(([name]) => name === 'bindAffinity'), false);
  assert.ok(rejected.calls.some(([name, id]) => name === 'remove' && id === 41));
});
