import fs from 'node:fs';
import assert from 'node:assert/strict';

const worker = fs.readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');
const bridge = fs.readFileSync(new URL('../lib/rp-playwright-extension-bridge.js', import.meta.url), 'utf8');

assert.ok(worker.includes('globalThis.__RPSUITE_EXECUTE_ACTION__ = executeResidentBridgeAction'));
assert.ok(worker.includes('searchConsoleComposite ? 120_000 : STEP_EXECUTION_DEADLINE_MS'));
assert.ok(worker.includes('searchConsoleComposite ? 150_000 : 120_000'));
assert.ok(worker.includes('timeoutMs: 25000, reason: `search_console_${step.mode}_open`'));
assert.ok(bridge.includes('method === "rpsuite.executeAction"'));
console.log('gsc-runtime-budget: ok');
