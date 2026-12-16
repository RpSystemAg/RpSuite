import assert from 'node:assert/strict';
import test from 'node:test';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import {createVisualSessionLease,validateVisualSessionLease} from '../lib/visual-session-lease.js';
import {migrateTabReplacementState, tabBindingCompatibility} from '../lib/tab-ownership.js';
import {interruptionReason,residentTaskIdentityMatches,terminalReceiptAcknowledgement} from '../lib/recovery.js';

const worker = readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');

test('a late heartbeat rejection cannot abort a newer task or overwrite its checkpoint', async () => {
  const task = {taskId: 'original', jobUuid: 'job', leaseToken: 'lease', remoteIssuer: 'issuer', remoteHostType: 'rpconnector', phase: 'in_flight'};
  let active = task;
  let request;
  let writes = 0;
  let aborts = 0;
  const config = {deviceId: 'paired'};
  const context = {
    taskExecutionGeneration: 1, taskAbortController: {abort: () => { aborts++; }},
    getActiveTask: async () => active, getConfig: async () => config, matchesPairedIssuer: () => true,
    apiWithConfig: (...args) => new Promise((resolve, reject) => { request = {args, resolve, reject}; }),
    saveActiveTask: async () => { writes++; }, stopHeartbeat: () => {}, cleanupTaskRuntime: async () => {},
    setBadge: async () => {}, residentTaskIdentityMatches, codedError: code => Object.assign(Error(code), {code}),
  };
  runInNewContext(worker.slice(worker.indexOf('let activeLeaseHeartbeat'), worker.indexOf('function throwIfTaskAborted')), context);
  const heartbeat = context.heartbeatActiveTask();
  await heartbeatRequestStarted();
  assert.equal(request.args[0], config);
  assert.equal(request.args[2].body.lease_token, 'lease');
  active = {...task, taskId: 'newer', checkpoint: {last_completed_step: 2}};
  context.taskExecutionGeneration++;
  request.reject(Object.assign(Error('late conflict'), {status: 409}));
  assert.equal((await heartbeat).skipped, 'superseded_lease');
  assert.equal(aborts, 0);
  assert.equal(writes, 0);

  active = task;
  request = null;
  const accepted = context.heartbeatActiveTask();
  await heartbeatRequestStarted();
  request.resolve({ok: true, task_uuid: task.taskId, job_uuid: task.jobUuid, device_uuid: 'paired', status: 'running'});
  assert.equal((await accepted).ok, true);
  assert.equal(writes, 0);

  async function heartbeatRequestStarted() {
    await new Promise(resolve => setImmediate(resolve));
    assert.ok(request);
  }
});

test('only an authenticated terminal read of the original resident job releases a lost lease', async () => {
  const saved = {taskId:'task',jobUuid:'job',phase:'lease_lost',remoteHostType:'rpconnector',remoteIssuer:'issuer'};
  const remote = {task_uuid:'task',job_uuid:'job',device_uuid:'device',status:'cancelled'};
  let response = remote;
  let cleared = 0;
  const context = {
    taskExecutionGeneration:1, getActiveTask: async () => saved, getConfig: async () => ({deviceId:'device'}),
    matchesPairedIssuer: () => true, residentTaskIdentityMatches, apiWithConfig: async () => response,
    clearActiveTask: async () => { cleared++; }, appendLog: async () => {},
  };
  runInNewContext(worker.slice(worker.indexOf('async function recoverSavedTask'), worker.indexOf('async function executeTask')), context);
  for (const candidate of [{...remote,status:'running'},{...remote,task_uuid:'other'},{...remote,device_uuid:'other'},{...remote,job_uuid:'other'},null]) {
    response = candidate;
    assert.equal((await context.recoverSavedTask()).action, 'lease_lost');
  }
  assert.equal(cleared, 0);
  response = remote;
  assert.equal((await context.recoverSavedTask()).action, 'terminal');
  assert.equal(cleared, 1);
  const entry = {taskId:'task',kind:'complete',remoteHostType:'rpconnector'};
  const ack = {...remote,late_receipt_ack:'complete',error:{code:'browser_task_cancelled',cancelled_after_start:true}};
  assert.equal(terminalReceiptAcknowledgement(entry, ack), 'late');
  assert.equal(terminalReceiptAcknowledgement(entry, {...ack,error:{...ack.error,cancelled_after_start:false}}), null);
});

function rand(seed=690){return ()=>((seed=(Math.imul(seed,1103515245)+12345)>>>0)/2**32)}
const r=rand();const int=max=>Math.floor(r()*max);
const expected={missionId:'m-1',laneId:'lane-1',origin:'https://store.example/a',windowId:55,tabId:101,mode:'visual_strict'};

test('1000 leases expire at the exact boundary and never validate after expiry',()=>{
 for(let i=0;i<1000;i++) {
  const now=1000000+i*1800000,ttl=1000+int(899000);
  const lease=createVisualSessionLease({...expected,now,ttlMs:ttl});
  assert.equal(validateVisualSessionLease(lease,{...expected,now:lease.expiresAt-1}).ok,true);
  assert.equal(validateVisualSessionLease(lease,{...expected,now:lease.expiresAt}).reason,'lease_expired');
  assert.equal(validateVisualSessionLease(lease,{...expected,now:lease.expiresAt+1}).ok,false);
 }
});

test('500 forged or incomplete leases cannot silently acquire a perpetual lifetime',()=>{
 for(let n=0;n<500;n++){
  const lease=createVisualSessionLease({...expected,now:1000+n*10000,ttlMs:2000});
  const damaged={...lease,...[
   {expiresAt:0}, {expiresAt:null}, {expiresAt:'not-a-timestamp'},
   {expiresAt:lease.issuedAt}, {expiresAt:Infinity},
   {expiresAt:lease.issuedAt+2e9},{issuedAt:-1},
  ][n%7]};
  assert.equal(validateVisualSessionLease(damaged,{...expected,now:lease.issuedAt+1}).ok,false);
 }
});

test('500 wrong-identity leases fail closed, even with nonexpired TTL',()=>{
 for(let i=0;i<500;i++){
  const lease=createVisualSessionLease({...expected,now:10000+i*10000});
  const mutation=[{missionId:'wrong'},{laneId:'other'},{origin:'https://other.example'},{windowId:5},{tabId:3},{mode:'other'}][i%6];
  assert.equal(validateVisualSessionLease(lease,{...expected,...mutation,now:lease.issuedAt+1}).ok,false);
 }
});

test('tab replacement remaps all owned identities and never leaks lane to another lane (700)',()=>{
 for(let i=0;i<700;i++){
  const old=100+i, next=3000+i, now=10000+i;
  const record={tabId:old,url:'https://store.example/p/1',laneId:'lane-A',taskId:'task-A',windowId:8};
  const state={registry:{[old]:record},affinityTasks:{T:{tabId:old}},lastTabId:old,activeTask:{tabId:old},runtimeSessions:{R:{tabId:old}}};
  const replacement=migrateTabReplacementState(state,{id:next,url:'https://store.example/p/2',windowId:8},old,now);
  assert.equal(replacement.registry[String(old)],undefined);
  assert.equal(replacement.registry[String(next)].laneId,'lane-A');
  assert.equal(replacement.activeTask.tabId,next);
  assert.equal(replacement.affinityTasks.T.tabId,next);
  assert.equal(replacement.runtimeSessions.R.tabId,next);
  assert.equal(tabBindingCompatibility(replacement.registry[String(next)],{laneId:'lane-B',taskId:'T'}).ok,false);
 }
});

test('tab replacement does not claim random tabs and interruption does not affect unrelated tabs (700)',()=>{
 for(let i=0;i<700;i++){
  const active={taskId:'task-A',tabId:100+i};
  assert.equal(interruptionReason('tab_removed',active,{tabId:9000+i}),null);
  assert.equal(interruptionReason('tab_removed',active,{tabId:100+i}),'tab_closed');
  assert.equal(migrateTabReplacementState({registry:{}},{id:9000+i,url:'https://site.example'},100+i),null);
 }
});

import {isRetrySafeFailure,canFreshRestart} from '../lib/remote-recovery.js';
test('timeouts repeat only read steps or proven pre-dispatch failures; uncertain effects never restart',()=>{
 const timeout={code:'NETWORK_TIMEOUT',details:{retrySafe:true}};
 for(const type of ['dom_snapshot','page_snapshot','extract_text','computed_styles','network_report','console_report']) assert.equal(isRetrySafeFailure({type},timeout),true,type);
 for(const type of ['click','fill','press','scroll','hover','focus','blur']) assert.equal(isRetrySafeFailure({type},timeout),false,type);
 for(const flag of ['do_not_repeat_mutation','do_not_replay','readback_required_before_retry','executed','mutated']){
  const error={code:'technical_tab_not_controlled',details:{preDispatch:true,[flag]:true}};
  assert.equal(isRetrySafeFailure({type:'click'},error),false,flag);
  assert.equal(canFreshRestart({stepIndex:0},{type:'dom_snapshot'},error,3),false,flag);
 }
 assert.equal(canFreshRestart({stepIndex:1},{type:'dom_snapshot'},timeout,3),false);
 assert.equal(canFreshRestart({stepIndex:0,checkpoint:{last_completed_step:0,fresh_restart_count:0}},{type:'dom_snapshot'},timeout,3),false);
 assert.equal(canFreshRestart({stepIndex:0,checkpoint:{last_completed_step:-1,fresh_restart_count:0}},{type:'dom_snapshot'},timeout,3),true);
});
