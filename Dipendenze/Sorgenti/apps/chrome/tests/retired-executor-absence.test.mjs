import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const worker=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
test('retired or unknown executor is rejected before resolving a target',()=>{
  const start=worker.indexOf('function requestedBrowserExecutionEngine('),end=worker.indexOf('async function executeStepWithRetry(',start);
  assert.ok(start>=0&&end>start);
  const sandbox={BROWSER_ENGINE_ID:'cdp_first_v4_deterministic',PAGE_RUNTIME_COMPAT_ENGINE:'page_runtime_compat',codedError:(code,message,data)=>Object.assign(Error(message),{code,data})};
  vm.createContext(sandbox);vm.runInContext(worker.slice(start,end),sandbox);
  for(const engine of ['official_playwright_compat','retired','unknown']) assert.throws(()=>sandbox.assertResidentExecutionEngine({}, {execution_engine:engine}),e=>e.code==='browser_execution_engine_unsupported'&&e.data.executed===false&&e.data.mutated===false);
  sandbox.assertResidentExecutionEngine({},{});sandbox.assertResidentExecutionEngine({}, {execution_engine:'page_runtime_compat'});
  assert.equal(fs.existsSync(new URL('../lib/playwright-official-lane.js',import.meta.url)),false);
});
test('old issuer receipts cannot be replayed or reassigned to the WordPress device',async()=>{
  const start=worker.indexOf('async function terminalDeliveryConfig('),end=worker.indexOf('async function deliverTerminalEntry(',start);
  assert.ok(start>=0&&end>start);let calls=0;
  const sandbox={getConfig:async()=>{calls++;return {deviceKey:'fixture'}}};vm.createContext(sandbox);vm.runInContext(worker.slice(start,end),sandbox);
  assert.equal(await sandbox.terminalDeliveryConfig('retired'),null);assert.equal(calls,0);
  assert.equal((await sandbox.terminalDeliveryConfig('wordpress')).deviceKey,'fixture');assert.equal(calls,1);
});
