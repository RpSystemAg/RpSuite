import test from 'node:test';
import assert from 'node:assert/strict';
import {authorizeBridgeCdpCommand} from '../lib/bridge-cdp-policy.js';

const owned={ownedTab:true,attachedTab:true,knownChildSessionIds:[]};
const manual={...owned,manualExistingTab:true};
const allow=(method,params,ctx=owned)=>assert.equal(authorizeBridgeCdpCommand(method,params,ctx).ok,true,method);
const deny=(method,params,ctx=owned)=>assert.equal(authorizeBridgeCdpCommand(method,params,ctx).ok,false,method+' '+JSON.stringify(params));

test('M11 CDP Browser.getVersion must accept no caller-supplied parameters',()=>{
  allow('Browser.getVersion',{});
  deny('Browser.getVersion',{command:'Browser.close'});
});
test('M11 CDP child autoattach validates exact fields, types, filter and disable',()=>{
  const valid={autoAttach:true,flatten:true,waitForDebuggerOnStart:false,filter:[{type:'iframe',exclude:false}]};
  allow('Target.setAutoAttach',valid);
  allow('Target.setAutoAttach',{autoAttach:false,flatten:true});
  for(const bad of [
    {...valid,waitForDebuggerOnStart:'false'},
    {...valid,filter:[{type:'iframe',exclude:0}]},
    {...valid,filter:[{type:'iframe',url:'*'}]},
    {...valid,filter:[{type:'iframe',exclude:false},{type:'iframe'}]},
    {...valid,discover:true},
    {autoAttach:false,flatten:true,filter:[{type:'page'}]},
  ]) deny('Target.setAutoAttach',bad);
});
test('M11 manual tab CDP navigation only targets main frame with URL alone',()=>{
  allow('Page.navigate',{url:'https://owned.example/next'},manual);
  deny('Page.navigate',{url:'https://owned.example/next',frameId:'other-frame'},manual);
  deny('Page.navigate',{url:'https://owned.example/next',referrer:'https://foreign.example/'},manual);
  allow('Page.navigate',{url:'https://owned.example/next',frameId:'child'},owned);
});
