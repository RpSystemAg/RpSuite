import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { terminalReceiptAcknowledgement } from '../lib/recovery.js';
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
test('terminal receipts are delivered only to their original issuer, never to a replacement control plane',async()=>{
  const start=worker.indexOf('function pairedHostType('),end=worker.indexOf('async function flushTerminalOutbox(',start);
  assert.ok(start>=0&&end>start);
  const wordpress={hostType:'wordpress',apiBase:'https://wp.fixture.invalid',deviceId:'wp-device',deviceKey:'fixture-wp'};
  const gateway={hostType:'rpconnector',apiBase:'https://gateway.fixture.invalid',deviceId:'gateway-device',deviceKey:'fixture-gateway'};
  let config=wordpress;const calls=[];
  let response = {task_uuid:'fixture-task',status:'completed'};
  const sandbox={getConfig:async()=>config,codedError:(code,message,data)=>Object.assign(Error(message),{code,data}),terminalReceiptAcknowledgement,apiWithConfig:async(...args)=>{calls.push(args);return response;}};
  vm.createContext(sandbox);vm.runInContext(worker.slice(start,end),sandbox);
  const entry=(host,issuer)=>({remoteHostType:host,remoteIssuer:issuer,taskId:'fixture-task',leaseToken:'fixture-lease',kind:'complete',payload:{verified:true}});
  const wp=entry('wordpress',sandbox.pairedIssuer(wordpress)),resident=entry('rpconnector',sandbox.pairedIssuer(gateway));
  const rejected=async(receipt)=>{const count=calls.length;await assert.rejects(sandbox.deliverTerminalEntry(receipt),e=>e.code==='TERMINAL_CONTROL_PLANE_UNAVAILABLE');assert.equal(calls.length,count);};
  await rejected(entry('retired','old-issuer'));await rejected(resident);
  assert.equal(await sandbox.deliverTerminalEntry(wp),'terminal');
  config=gateway;await rejected(wp);await rejected(entry('rpconnector',null));
  await rejected(entry('rpconnector',sandbox.pairedIssuer({...gateway,apiBase:'https://other.fixture.invalid'})));
  await rejected(entry('rpconnector',sandbox.pairedIssuer({...gateway,deviceId:'other-device'})));
  config={...gateway,authExpired:true};await rejected(resident);
  config=null;await rejected(resident);
  config=gateway;assert.equal(await sandbox.deliverTerminalEntry(resident),'terminal');
  assert.equal(calls.length,2);
  for(const [index,expected] of [wordpress,gateway].entries()){
    const [target,path,request]=calls[index];assert.equal(target,expected);assert.equal(path,'/tasks/fixture-task/complete');
    assert.equal(request.method,'POST');assert.equal(request.body.lease_token,'fixture-lease');assert.equal(request.body.result.verified,true);
  }
  for (const invalid of [{ok:true}, {...response,task_uuid:'other-task'}, {...response,terminal_receipt_ack:'fail'}]) {
    response = invalid;
    await assert.rejects(sandbox.deliverTerminalEntry(resident),error=>error.code==='TERMINAL_RECEIPT_ACK_INVALID');
  }
  response = {task_uuid:'fixture-task',status:'expired',error:{code:'browser_lease_lost'},late_receipt_ack:'complete'};
  assert.equal(await sandbox.deliverTerminalEntry(resident),'late');
  config=wordpress;
  await assert.rejects(sandbox.deliverTerminalEntry(wp),error=>error.code==='TERMINAL_RECEIPT_ACK_INVALID');
  response = {task_uuid:'fixture-task',status:'failed',terminal_receipt_ack:'fail'};
  assert.equal(await sandbox.deliverTerminalEntry({...wp,kind:'fail'}),'terminal');
});
