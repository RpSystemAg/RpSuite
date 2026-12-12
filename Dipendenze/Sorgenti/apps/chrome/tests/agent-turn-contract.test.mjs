import assert from 'node:assert/strict';
import fs from 'node:fs';
import {postActionObservationRequest,createAgentTurnReceipt,initializeMutationVerification,recordMutationVerification} from '../lib/agent-turn-contract.js';

assert.equal(postActionObservationRequest({}), null);
assert.equal(postActionObservationRequest({observe_after:'true'}), null);
assert.deepEqual(postActionObservationRequest({observe_after:true,observation_max_bytes:999999,observation_max_chars:999999,observation_max_items:999}),
 {type:'dom_snapshot',maxBytes:16000,maxChars:8000,maxItems:30,includeInteractive:true});
assert.deepEqual(postActionObservationRequest({observe_after:true,observation_max_bytes:-10,observation_max_chars:1,observation_max_items:0}),
 {type:'dom_snapshot',maxBytes:4096,maxChars:256,maxItems:1,includeInteractive:true});
const args={observe_after:true,_prstudio_lane_id:'lane-a'};
const state={taskId:'bridge-a',action:'playwright_click',tabId:52};
const verified={tabId:52,modelFeedback:{action:{verified:true,status:'verified',effect_verified:true},continuation:{readback_required_before_retry:false}}};
const unknown={tabId:52,modelFeedback:{action:{verified:false,status:'unverified',effect_verified:null},continuation:{readback_required_before_retry:true}}};
const a=createAgentTurnReceipt(args,state,verified,{status:'available'});
assert.equal(a.observation_status,'available');assert.equal(a.verified,true);
assert.equal(a.tab_id,52);assert.equal(a.lane_id,'lane-a');assert.equal(a.observe_again,false);
const b=createAgentTurnReceipt(args,state,unknown,{status:'unavailable'});
assert.equal(b.verified,false);assert.equal(b.do_not_replay_mutation,true);
assert.equal(b.observe_again,true);assert.equal(b.observation_status,'unavailable');
const noArg=createAgentTurnReceipt({},state,verified);
assert.equal(noArg.observation_status,'not_requested');
const flowUnknown=createAgentTurnReceipt(args,{...state,hasMutation:true,action:'playwright_flow'}, {flow:true});
assert.equal(flowUnknown.verified,false);
assert.equal(flowUnknown.do_not_replay_mutation,true);
const readOnlyUnknown=createAgentTurnReceipt(args,{...state,hasMutation:false},{verified:false});
assert.equal(readOnlyUnknown.do_not_replay_mutation,false);
const sw=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
assert.match(sw,/postActionObservationRequest\(args\)/);
assert.match(sw,/turnObservation/);
assert.match(sw,/createAgentTurnReceipt\(args, state/);
assert.match(sw,/capturePostActionObservation\(state.arguments \|\| \{\}, state\)\.catch/);
assert.match(sw,/createAgentTurnReceipt\(state.arguments \|\| \{\}, state, prior, turnObservation\)/);
assert.ok(sw.indexOf('capturePostActionObservation(state.arguments || {}, state)') < sw.indexOf('queueTerminalDelivery(state, "complete"'));
const plan=[{__rpsuite_mutating_step:true},{__rpsuite_mutating_step:false},{__rpsuite_mutating_step:true}];
const initial=initializeMutationVerification(null,plan,'digest-1');
assert.equal(initial.planned_count,2);
assert.equal(initial.verified_indices.length,0);
const first=recordMutationVerification(initial,0,true);
assert.deepEqual(first.verified_indices,[0]);
const same=recordMutationVerification(first,0,true);
assert.deepEqual(same.verified_indices,[0]);
const preserved=initializeMutationVerification(first,plan,'digest-1');
assert.deepEqual(preserved.verified_indices,[0]);
const invalidated=initializeMutationVerification(first,plan,'digest-CHANGED');
assert.deepEqual(invalidated.verified_indices,[]);
const afterLastRead=createAgentTurnReceipt(args,
 {...state,hasMutation:true,mutationVerification:first},
 {verified:true,modelFeedback:{action:{verified:true,status:'verified'}}},{status:'available'});
assert.equal(afterLastRead.verified,false,'last read cannot verify pending mutations');
assert.equal(afterLastRead.mutation_step_verified_count,1);
assert.equal(afterLastRead.mutation_step_count,2);
assert.equal(afterLastRead.do_not_replay_mutation,true);
const confirmed=recordMutationVerification(first,2,true);
const full=createAgentTurnReceipt(args,
 {...state,hasMutation:true,mutationVerification:confirmed},
 {modelFeedback:{action:{verified:false,status:'unverified'}}},{status:'available'});
assert.equal(full.verified,true,'all independent mutations have positive evidence');
assert.equal(full.mutation_step_verified_count,2);
assert.equal(full.do_not_replay_mutation,false);
const readOnlyReceipt=createAgentTurnReceipt(args,
 {...state,hasMutation:false},{verified:true,observation:{kind:'dom_snapshot'}},{status:'available'});
assert.equal(readOnlyReceipt.verified,true,'read-only successful observation is verified');
assert.equal(readOnlyReceipt.mutation_step_count,0);
const absentFeedback=createAgentTurnReceipt(args,
 {...state,hasMutation:true},{verified:true},{status:'available'});
assert.equal(absentFeedback.verified,false,'unproven mutation cannot inherit transport verified');
assert.match(sw,/recordMutationVerification\(/);
assert.match(sw,/initializeMutationVerification\(/);

console.log('agent-turn-contract: PASS (aggregate multi-step effect and read-only evidence)');
