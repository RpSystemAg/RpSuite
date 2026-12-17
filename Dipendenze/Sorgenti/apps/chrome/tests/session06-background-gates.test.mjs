import assert from 'node:assert/strict';
import fs from 'node:fs';import vm from 'node:vm';
const source=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
const guarded=['startRuntime','startPolling'];
for(const name of ['startRuntime','drainRemoteQueues','recoverStalledPolling','runLocalScheduledCheck','startPolling']) {
 const a=source.indexOf('async function '+name+'(');assert.ok(a>=0);
 const guard=source.indexOf('if (!await hasBrowserWindows())',a);assert.ok(guard>a);
 const b=source.indexOf('\n',guard)+1;assert.ok(b>guard);
 // No later production dependency is supplied: an incorrectly bypassed guard fails.
 const prefix=source.slice(a,b);let disconnected=false,windowChecks=0;
 const context={pairingInProgress:false,hasBrowserWindows:async()=>{windowChecks++;return false;},clearResidentTabConsents:()=>{disconnected=true}};
 vm.runInNewContext(prefix+'\n}',context);
 const result=await vm.runInNewContext(name+'()',context);
 assert.equal(result.skipped,'browser_windows_closed',name);assert.equal(result.continuationRequired,false);assert.equal(disconnected,true);assert.equal(windowChecks,1);
 if(guarded.includes(name)){
  context.pairingInProgress=true;disconnected=false;windowChecks=0;
  const paired=await vm.runInNewContext(name+'()',context);
  assert.equal(paired.skipped,'pairing_in_progress',name);assert.equal(windowChecks,0);assert.equal(disconnected,false);
 }
}
console.log('Session06 no-window wake, drain, recovery, schedule, polling and pairing gates: passed');

import test from 'node:test';
import {shouldClaimRemoteTask} from '../lib/mv3-wake.js';

test('connector hints only wake the original idle issuer, twice at most', async () => {
  const timers = new Map(), calls = [];
  let serial = 0, config = {hostType:'rpconnector',deviceId:'owned',deviceKey:'fixture',apiBase:'https://example.invalid'};
  const context = {
    setTimeout(fn, delay) { timers.set(++serial, {fn,delay}); return serial; },
    clearTimeout(id) { timers.delete(id); },
    pairingInProgress:false, runtimeWakePromise:null, remoteDrainPromise:null,
    getControlPlaneConfig: async () => config,
    getActiveTask:async () => null, shouldClaimRemoteTask,
    startRuntime:async (reason,options) => calls.push([reason,options.connectorIssuer]),
    logError:err=>{throw err;},
  };
  const helper = source.slice(source.indexOf('const connectorWakeTimers'), source.indexOf('async function drainRemoteQueues('));
  const issuerFunctions = source.slice(source.indexOf('function pairedHostType('),source.indexOf('function matchesPairedIssuer('));
  vm.runInNewContext(issuerFunctions+helper, context);
  const issuer = context.pairedIssuer(config);
  const schedule = (delays=[4500,11000]) => context.scheduleConnectorFollowUp(issuer,delays);
  for(const hint of [null,{},[],[1,2],[4500,11000,15000],['4500',11000]]) {
    schedule(hint);
    assert.equal(timers.size,0);
  }
  schedule();
  const stale=[...timers.values()];
  schedule();
  assert.deepEqual([...timers.values()].map(t=>t.delay),[4500,11000]);
  for (const t of stale) await t.fn();
  assert.equal(calls.length,0);
  for (const t of timers.values()) { await t.fn(); await t.fn(); }
  assert.deepEqual(calls,[['connector_follow_up',issuer],['connector_follow_up',issuer]]);
  const original=config;
  for (const change of [{deviceId:'other'}, {authExpired:true}, {hostType:'wordpress'}, {deviceKey:''}]) {
    config={...original,...change};
    schedule();
    for(const t of timers.values()) await t.fn();
    timers.clear();
  }
  config=original;
  for (const blocker of ['runtimeWakePromise','remoteDrainPromise','pairingInProgress']) {
    context[blocker]=true;
    schedule();
    for(const t of timers.values()) await t.fn();
    timers.clear();
    context[blocker]=null;
  }
  // A new lease can arrive while a timer is checking persisted lane state.
  context.getActiveTask=async()=>{context.scheduleConnectorFollowUp(null,null);return null;};
  schedule();
  await [...timers.values()][0].fn();
  assert.equal(calls.length,2);
  context.getActiveTask=async()=>({taskId:'busy'});
  schedule();
  for(const t of timers.values()) await t.fn();
  assert.equal(calls.length,2);
});
