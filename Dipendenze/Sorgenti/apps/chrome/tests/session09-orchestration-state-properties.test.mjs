import test from 'node:test';
import assert from 'node:assert/strict';
import { createRuntimeState, resumableState, TASK_STATUS } from '../lib/protocol.js';
import { beginInFlightState, clearInFlightState, recoveryDisposition, markCommittingState, canonicalStep } from '../lib/recovery.js';
import { canFreshRestart, isRetrySafeFailure, REMOTE_MAX_STEP_ATTEMPTS } from '../lib/remote-recovery.js';

function rand(seed=1742026){ return ()=>((seed=(Math.imul(seed,1664525)+1013904223)>>>0)/4294967296); }
const rng=rand();
const int=(max)=>Math.floor(rng()*max);
const TASK={task_uuid:'task-1',lease_token:'new-lease',job_uuid:'job-A',objective_id:'objective-A',idempotency_key:'key-A',remote_host_type:'wordpress',action:'navigate'};

test('server cursor zero is authoritative even when local progress is nonzero (1600 states)', ()=>{
 for(let n=0;n<1600;n++) {
  const index=int(1500)+1;
  const saved={...createRuntimeState(TASK),stepIndex:index, checkpoint:{last_completed_step:index-1},leaseToken:'old-lease'};
  const result=resumableState(saved,{...TASK,step_index:0,checkpoint:{last_completed_step:-1}});
  assert.equal(result.stepIndex,0,`server 0 must reset cursor from ${index}`);
  assert.equal(result.leaseToken,'new-lease');
  assert.equal(result.checkpoint.last_completed_step,-1);
 }
});

test('resumption rejects cross-owner, cross-job, cross-objective and idempotency collisions (1200)',()=>{
 const variants = [
  {remote_host_type:'local_core'}, {job_uuid:'job-B'},
  {objective_id:'objective-B'}, {idempotency_key:'key-B'},
  {task_uuid:'task-2'},
 ];
 for(let n=0;n<1200;n++){
  const server={...TASK,...variants[int(variants.length)], step_index:0};
  const saved={...createRuntimeState(TASK),stepIndex:50+int(500),phase:'committing',inFlight:{mutating:true}};
  const state=resumableState(saved,server);
  assert.equal(state.stepIndex,0);
  assert.equal(state.phase,undefined,'must not import previous owner in-flight state');
  assert.equal(state.inFlight,undefined);
 }
});

test('missing server cursor preserves safe saved cursor; explicit server cursor overrides (1000)',()=>{
 for(let n=0;n<1000;n++){
  const savedIndex=int(200);
  const serverIndex=int(200);
  const saved={...createRuntimeState(TASK),stepIndex:savedIndex};
  assert.equal(resumableState(saved,TASK).stepIndex,savedIndex);
  assert.equal(resumableState(saved,{...TASK,step_index:serverIndex}).stepIndex,serverIndex);
  assert.equal(resumableState(saved,{...TASK,step_index:-9}).stepIndex,0);
 }
});

test('uncertain dispatched mutations never replay after restart (800)',()=>{
 for(let n=0;n<800;n++){
  const state=beginInFlightState({taskId:'t',phase:'ready'}, {type:'native_input',action:'click'},int(12),'abc123',true);
  assert.equal(recoveryDisposition(state).action,'uncertain_side_effect');
  assert.equal(recoveryDisposition(markCommittingState(state,'receipt')).action,'uncertain_side_effect');
  assert.equal(recoveryDisposition(clearInFlightState(state)).action,'resume');
 }
});

test('recovery does not fresh-restart after checkpointed mutation (800)',()=>{
 for(let n=0;n<800;n++){
  const checkpoint={last_completed_step:int(200),fresh_restart_count:0};
  assert.equal(canFreshRestart({checkpoint}, {type:'wait_url'}, {code:'TIMEOUT'},REMOTE_MAX_STEP_ATTEMPTS),false);
 }
});

test('only recognized pre-dispatch ownership errors permit mutating step retry (1200)',()=>{
 const mutators=['click','fill','type_text','upload','native_input','drag'];
 for(let n=0;n<1200;n++){
  const type=mutators[int(mutators.length)];
  assert.equal(isRetrySafeFailure({type},{code:'network_timeout'}),false,`${type}: generic timeout is uncertain`);
  assert.equal(isRetrySafeFailure({type},{code:'technical_tab_not_controlled'}),true,`${type}: ownership rejection predates input`);
 }
});

test('canonicalStep remains deterministic under map insertion permutation and rejects cycles (500)',()=>{
 for(let n=0;n<500;n++){
  const a={tabId:int(100),command:'goto',url:`https://site.example/${n}`,options:{waitUntil:'load',retries:int(3)}};
  const b={options:{retries:a.options.retries,waitUntil:'load'},url:a.url,command:'goto',tabId:a.tabId};
  assert.equal(canonicalStep(a),canonicalStep(b));
 }
 const x={type:'click'}; x.self=x;
 assert.throws(()=>canonicalStep(x),/cycle/);
});

test('task lifecycle status taxonomy cannot silently redefine success',()=>{
 const terminal=new Set([TASK_STATUS.COMPLETED,TASK_STATUS.FAILED,TASK_STATUS.CANCELLED,TASK_STATUS.EXPIRED]);
 assert.equal(terminal.size,4);
 assert.equal(terminal.has(TASK_STATUS.RUNNING),false);
 assert.equal(terminal.has(TASK_STATUS.QUEUED),false);
});

test('2000 ambiguous post-dispatch no-progress failures cannot replay click, fill or relative scroll',()=>{
 const variants=['click','fill','type_text','upload','native_input','scroll'];
 for(let i=0;i<2000;i++){
  const step={type:variants[i%variants.length]};
  assert.equal(isRetrySafeFailure(step,{code:'STEP_NO_PROGRESS'}),false);
  assert.equal(isRetrySafeFailure(step,{code:'STEP_NO_PROGRESS',details:{preDispatch:true}}),true);
 }
});

test('2000 untrusted error-message hints cannot be promoted to pre-effect retry authority',()=>{
 const messages=['technical_tab_not_controlled','element_not_found','pointer_sequence_required','tab_ownership_missing'];
 for(let i=0;i<2000;i++){
  const detail={code:'application_effect_unknown',message:`Page says: ${messages[i%4]}`};
  assert.equal(isRetrySafeFailure({type:'click'},detail),false);
  assert.equal(isRetrySafeFailure({type:'native_input'},detail),false);
 }
});

import { crawlLeaseIdentityMatches, pendingTerminalReceipt, createSerialGate } from '../lib/recovery.js';

test('resident crawl binds exact job, device and cursor without exposing lease secret', () => {
 const state={taskId:'task-1',jobUuid:'job-1',leaseToken:'secret',stepIndex:0,remoteHostType:'rpconnector'};
 const task={task_uuid:'task-1',job_uuid:'job-1',device_uuid:'device-1',step_index:0,status:'running'};
 assert.equal(crawlLeaseIdentityMatches(state,task,'device-1'),true);
 for (const patch of [{task_uuid:'other'},{job_uuid:'other'},{device_uuid:'other'},{step_index:1},{step_index:null},{status:'expired'},{lease_token:'wrong'}]) {
  assert.equal(crawlLeaseIdentityMatches(state,{...task,...patch},'device-1'),false);
 }
 assert.equal(crawlLeaseIdentityMatches(state,task,null),false);
 const legacy={...state,remoteHostType:'wordpress'};
 assert.equal(crawlLeaseIdentityMatches(legacy,task),false);
 assert.equal(crawlLeaseIdentityMatches(legacy,{...task,lease_token:'secret'}),true);
});

test('terminal recovery retains the original payload, never synthesizes success', () => {
 const payload={ok:true,tabId:8};
 const state={taskId:'t',leaseToken:'l',phase:'terminal_pending',checkpoint:{last_result:payload}};
 assert.deepEqual(pendingTerminalReceipt(state),{kind:'complete',payload});
 assert.equal(pendingTerminalReceipt({...state,checkpoint:{}}),null);
 assert.equal(pendingTerminalReceipt({...state,phase:'ready'}),null);
 assert.equal(pendingTerminalReceipt({...state,pendingTerminalKind:'fail'}),null);
 const failure={code:'ORIGINAL_ERROR'};
 assert.deepEqual(pendingTerminalReceipt({...state,pendingTerminalKind:'fail',pendingTerminalPayload:failure}),{kind:'fail',payload:failure});
});

test('terminal storage gate preserves ordered writes despite rejection', async () => {
 const gate=createSerialGate(), order=[];
 let release;
 const first=gate(async()=>{order.push('first-start');await new Promise(r=>release=r);order.push('first-end');});
 const second=gate(async()=>{order.push('second');throw Error('storage error');});
 const third=gate(async()=>order.push('third'));
 await Promise.resolve();
 assert.deepEqual(order,['first-start']);
 release();
 await first;
 await assert.rejects(second,/storage error/);
 await third;
 assert.deepEqual(order,['first-start','first-end','second','third']);
});
