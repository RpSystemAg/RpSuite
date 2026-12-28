import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

function fixture(owned = true) {
  const source = fs.readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');
  const start = source.indexOf('async function executeStep(state, step, internal = null) {');
  const end = source.indexOf('\nfunction cdpDomArgs(', start);
  assert.ok(start >= 0 && end > start, 'must exercise resident executeStep');
  const revealStart = source.indexOf('async function revealOwnedTab(');
  const revealEnd = source.indexOf('async function verifyPairedBrowserOpening(', revealStart);
  assert.ok(revealStart >= 0 && revealEnd > revealStart, 'must exercise resident foreground activation');
  const tab = { id: 17, windowId: 2, active: false };
  const window = { id: 2, state: 'normal', focused: false };
  const calls = [];
  const context = {
    VISUAL_STRICT_MODE: 'visual_strict',
    stateExecutionMode: () => 'standard',
    assertVisualStrictOperation() {},
    resolveTabId: async (_state, step) => Number(step.tabId),
    assertOwnedTab: async id => {
      if (!owned || Number(id) !== tab.id) throw new Error('browser_tab_not_owned');
      return tab;
    },
    listOwnedTabs: async () => [{ tabId: tab.id, windowId: tab.windowId, laneId: 'lane-1' }],
    chrome: {
      tabs: {
        update: async (id, value) => { calls.push(['tabs.update', id]); Object.assign(tab, value); return { ...tab }; },
        get: async id => { calls.push(['tabs.get', id]); return { ...tab }; },
      },
      windows: {
        get: async id => { calls.push(['windows.get', id]); return { ...window }; },
        update: async (id, value) => { calls.push(['windows.update', id]); Object.assign(window, value); return { ...window }; },
      },
    },
    displayGeometryCache: new Map(),
    perceptionFrameCache: new Map(),
    screenshotCoordinateContexts: new Map(),
    codedError: (code, message, details) => Object.assign(new Error(message), { code, details }),
  };
  vm.createContext(context);
  vm.runInContext(`${source.slice(start, end)}\n${source.slice(revealStart, revealEnd)}\nglobalThis.runResidentStep = executeStep;`, context, { timeout: 2000 });
  return { executeStep: context.runResidentStep, calls, tab, window };
}

test('window activation checks tab ownership before touching Chrome window APIs', async () => {
  const denied = fixture(false);
  await assert.rejects(denied.executeStep({ tabId: 17, arguments: {} }, { type: 'list_tabs', tabId: 17, activate: true }), /browser_tab_not_owned/);
  assert.deepEqual(denied.calls, []);
});

test('resident window activation verifies the owned tab and focused window by readback', async () => {
  const allowed = fixture();
  const result = await allowed.executeStep({ tabId: 17, arguments: {} }, { type: 'list_tabs', tabId: 17, activate: true });
  assert.equal(result.verified, true);
  assert.equal(result.tabId, 17);
  assert.equal(allowed.window.focused, true);
  assert.ok(allowed.calls.some(([name]) => name === 'windows.get'));
  assert.ok(allowed.calls.some(([name]) => name === 'windows.update'));
});

test('listing resident tabs remains scoped to the owned registry', async () => {
  const scoped = fixture();
  const result = await scoped.executeStep({ arguments: { _prstudio_lane_id: 'lane-1' } }, { type: 'list_tabs' });
  assert.equal(result.count, 1);
  assert.equal(result.isolated, true);
  assert.deepEqual(scoped.calls, []);
});
