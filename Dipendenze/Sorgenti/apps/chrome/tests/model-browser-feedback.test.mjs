import assert from 'node:assert/strict';
import fs from 'node:fs';
import { buildModelBrowserFeedback } from '../lib/model-browser-feedback.js';
const state={taskId:'task-1',tabId:42,arguments:{_prstudio_lane_id:'lane-1'}};
const step={type:'click'};
const known=buildModelBrowserFeedback(state,step,
 {tabId:42,verified:true,effectVerified:true,verificationStrength:'explicit_postcondition'},
 {mutating:true,documentFingerprint:'root:epoch1'});
assert.equal(known.action.status,'verified');
assert.equal(known.session.tab_id,42);
assert.equal(known.session.lane_id,'lane-1');
assert.equal(known.continuation.readback_required_before_retry,false);
const unknown=buildModelBrowserFeedback(state,step,{verified:false,effectVerified:null},{mutating:true});
assert.equal(unknown.action.status,'unverified');
assert.equal(unknown.continuation.readback_required_before_retry,true);
assert.equal(unknown.continuation.observe_again,true);
const rejected=buildModelBrowserFeedback(state,step,{verified:false,effectVerified:false},{mutating:true});
assert.equal(rejected.action.status,'effect_not_confirmed');
const noDispatch=buildModelBrowserFeedback(state,step,{executed:false,effectVerified:false},{mutating:true});
assert.equal(noDispatch.action.status,'not_dispatched');
assert.equal(noDispatch.continuation.readback_required_before_retry,false);
const read=buildModelBrowserFeedback(state,{type:'list_tabs'},{verified:true},{mutating:false});
assert.equal(read.action.status,'verified');
assert.equal(read.continuation.readback_required_before_retry,false);
const sw=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
assert.match(sw,/modelFeedback: buildModelBrowserFeedback/);
assert.match(sw,/documentFingerprint: tabId \? runtimeDocumentFingerprint/);
console.log('feedback tests PASS');
