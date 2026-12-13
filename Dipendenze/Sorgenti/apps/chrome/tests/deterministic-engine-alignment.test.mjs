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
  assert.deepEqual(Object.keys(registry.federation.execution_lanes).sort(), ['browser_extension','federated_phase_router','wordpress_native','wordpress_rest']);
});

test('build metadata names CDP as authoritative and unsupported engines are rejected', () => {
  const build = load('BUILD-INFO.json');
  assert.equal(build.browser_engine_v3?.source_of_truth, 'chrome_debugger_cdp');
  assert.deepEqual(build.browser_engine_v3?.registry_execution_chain, ['browser_extension']);
  assert.equal(build.browser_engine_v3?.registry_browser_action_policy, 'browser_cdp_deterministic');
  assert.equal(build.browser_executor_hardening?.rp_playwright_protocol_v2_primary, false);
  assert.equal(build.browser_executor_hardening?.official_playwright_automatic, false);
  assert.equal(build.official_playwright_optional, false);
  assert.equal(build.playwright_runtime_required, false);
  assert.match(build.locator_semantics, /CDP-first Browser Engine is authoritative/i);
  assert.match(build.locator_semantics, /unsupported engines are rejected/i);
});

test('service worker uses resident execution only and rejects unsupported engines', () => {
  assert.match(sw, /function assertResidentExecutionEngine\(/);
  assert.match(sw, /assertResidentExecutionEngine\(state, step\)/);
  assert.doesNotMatch(sw, /maybeExecuteOfficialPlaywrightStep|executeOfficialCandidate|\/playwright\/(?:execute|verify|status)/);
  assert.match(sw, /const result = await executeStepWithRetry\(state, step\)/);
});
