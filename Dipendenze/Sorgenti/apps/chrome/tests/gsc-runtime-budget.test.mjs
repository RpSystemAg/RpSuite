import fs from 'node:fs';
import assert from 'node:assert/strict';

const worker = fs.readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');

assert.match(worker, /case "search_console":\s*return executeSearchConsoleStep\(state, step\);/);
assert.ok(worker.includes('searchConsoleComposite ? 120_000 : STEP_EXECUTION_DEADLINE_MS'));
assert.ok(worker.includes('searchConsoleComposite ? 150_000 : 120_000'));
assert.ok(worker.includes('timeoutMs: 25000, reason: `search_console_${step.mode}_open`'));
assert.ok(worker.includes('async function executeSearchConsoleStep('));
console.log('gsc-runtime-budget: ok');
