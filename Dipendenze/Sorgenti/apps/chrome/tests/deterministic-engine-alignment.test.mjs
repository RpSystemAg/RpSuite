import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '..');
const load = (rel) => JSON.parse(fs.readFileSync(path.join(root, rel), 'utf8'));
const sw = fs.readFileSync(path.join(root, 'service-worker.js'), 'utf8');

test('browser runtime registry is single-owner CDP and fail-closed', () => {
  const registry = load('generated/rpsuite-complete-runtime-registry.json');
  const actions = Object.values(registry.browser_actions || {});
  assert.ok(actions.length > 0);
  for (const action of actions) {
    assert.deepEqual(action.execution_chain, ['browser_extension'], action.id || action.action);
    assert.equal(action.fallback_policy, 'browser_cdp_deterministic', action.id || action.action);
  }
  const policy = registry.fallback_policies?.browser_cdp_deterministic;
  assert.ok(policy);
  assert.ok(policy.forbidden.includes('automatic_cross_peer_failover'));
  assert.ok(policy.forbidden.includes('automatic_playwright_offload'));
  assert.ok(policy.forbidden.includes('mutation_replay'));
  assert.equal(registry.federation?.execution_lanes?.local_playwright?.automatic, false);
  assert.equal(registry.federation?.execution_lanes?.local_playwright?.compatibility_only, true);
});

test('build metadata names CDP as authoritative and Playwright as explicit compatibility only', () => {
  const build = load('BUILD-INFO.json');
  assert.equal(build.browser_engine_v3?.source_of_truth, 'chrome_debugger_cdp');
  assert.deepEqual(build.browser_engine_v3?.registry_execution_chain, ['browser_extension']);
  assert.equal(build.browser_engine_v3?.registry_browser_action_policy, 'browser_cdp_deterministic');
  assert.equal(build.browser_local_hardening?.rp_playwright_protocol_v2_primary, false);
  assert.equal(build.browser_local_hardening?.official_playwright_automatic, false);
  assert.equal(build.official_playwright_optional, true);
  assert.equal(build.playwright_runtime_required, false);
  assert.match(build.locator_semantics, /CDP-first Browser Engine is authoritative/i);
  assert.match(build.locator_semantics, /never selected automatically/i);
});

test('service worker gates the entire Playwright lane behind explicit compatibility mode', () => {
  assert.match(sw, /function officialPlaywrightCompatibilityEnabled\(state = \{\}, step = \{\}\)/);
  assert.match(sw, /const explicitOfficialCompatibility = Boolean\(plannedOfficialAction\)[\s\S]{0,240}officialPlaywrightCompatibilityEnabled\(state, step\)/);
  assert.match(sw, /if \(explicitOfficialCompatibility\) \{/);
  assert.match(sw, /if \(durableMutation && explicitOfficialCompatibility\) \{/);
  assert.match(sw, /async function maybeExecuteOfficialPlaywrightStep[\s\S]{0,240}if \(!officialPlaywrightCompatibilityEnabled\(state, step\)\) return null;/);
  assert.doesNotMatch(sw, /if \(plannedOfficialAction && !residentEvidenceStep\) \{/);
});
