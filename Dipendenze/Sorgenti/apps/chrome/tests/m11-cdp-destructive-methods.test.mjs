import test from 'node:test';
import assert from 'node:assert/strict';
import {authorizeBridgeCdpCommand} from '../lib/bridge-cdp-policy.js';

const context={ownedTab:true,attachedTab:true,sessionId:'',knownChildSessionIds:[]};
test('M11 P0: scoped CDP authority does not permit intentionally crashing/freezing/bypassing a page',()=>{
  for(const method of [
    'Page.crash',
    'Page.setWebLifecycleState',
    'Page.setBypassCSP',
    'Runtime.terminateExecution',
  ]){
    const result=authorizeBridgeCdpCommand(method,{},context);
    assert.equal(result.ok,false,method);
  }
});

test('M11: required explicit read and input methods still authorize on owned attached tab',()=>{
  for(const method of ['Runtime.evaluate','DOM.getDocument','Input.dispatchMouseEvent','Page.captureScreenshot']){
    assert.equal(authorizeBridgeCdpCommand(method,{},context).ok,true,method);
  }
});
