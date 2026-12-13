import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { validateCdpCommand } from '../lib/policy.js';

const source = fs.readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');
const start = source.indexOf('async function cdp(tabId, method, params, scope = "internal") {');
const end = source.indexOf('\nasync function tabDomReadiness(', start);
assert.ok(start >= 0 && end > start, 'resident CDP command boundary must exist');

export function createResidentCdpFixture(ownedTabIds = [7]) {
  const owned = new Set(ownedTabIds.map(Number));
  const attachments = [];
  const commands = [];
  const context = {
    CDP_DEFAULT_TIMEOUT_MS: 30_000,
    validateCdpCommand,
    codedError: (code, message, details) => Object.assign(new Error(message), { code, details }),
    attachDebuggerIfNeeded: async tabId => {
      if (!owned.has(Number(tabId))) throw new Error('browser_tab_not_owned');
      attachments.push(Number(tabId));
    },
    debuggerCommandWithTimeout: async (tabId, method, params, timeoutMs, reason) => {
      commands.push({ tabId, method, params, timeoutMs, reason });
      return { tabId, method, params };
    },
  };
  vm.createContext(context);
  vm.runInContext(`${source.slice(start, end)}\nglobalThis.runResidentCdp = cdp;`, context, { timeout: 1000 });
  return { cdp: context.runResidentCdp, attachments, commands };
}
