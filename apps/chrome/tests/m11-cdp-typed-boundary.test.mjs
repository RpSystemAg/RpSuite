import test from 'node:test';
import assert from 'node:assert/strict';
import {authorizeBridgeCdpCommand} from '../lib/bridge-cdp-policy.js';

const owned={ownedTab:true,attachedTab:true,knownChildSessionIds:[]};
const adopted={...owned,manualExistingTab:true};
const permit=(name,params,ctx=owned)=>authorizeBridgeCdpCommand(name,params,ctx);

test('M11 P0 isolated world validates types and forbids universal access for adopted tabs',()=>{
  for(const params of [
    {frameId:'frame-1',grantUniveralAccess:true},
    {frameId:'frame-1',grantUniveralAccess:'false'},
    {frameId:'frame-1',grantUniveralAccess:1},
    {frameId:17,grantUniveralAccess:false},
    {frameId:'frame-1',worldName:42}
  ]) assert.equal(permit('Page.createIsolatedWorld',params,adopted).ok,false,JSON.stringify(params));
  assert.equal(permit('Page.createIsolatedWorld',{frameId:'frame-1',grantUniveralAccess:false},adopted).ok,true);
  assert.equal(permit('Page.createIsolatedWorld',{frameId:'frame-1'},adopted).ok,true);
  // Playwright normally creates this utility world on tabs it owns from birth.
  // Denying it there breaks Playwright; unlike a manually adopted tab the
  // tab has never inherited external tab/user origins.
  assert.equal(permit('Page.createIsolatedWorld',{frameId:'frame-1',worldName:'__playwright_utility_world__',grantUniveralAccess:true},owned).ok,true);
});

test('M11 P0 evaluation flags and mutually exclusive contexts validated',()=>{
  for(const params of [
    {expression:'1',allowUnsafeEvalBlockedByCSP:'true'},
    {expression:'1',awaitPromise:'false'},
    {expression:'1',returnByValue:1},
    {expression:'1',contextId:3,uniqueContextId:'other'},
    {expression:'1',contextId:'3'},
    {expression:'1',uniqueContextId:42},
  ]) assert.equal(permit('Runtime.evaluate',params).ok,false,JSON.stringify(params));
  assert.equal(permit('Runtime.evaluate',{expression:'1',awaitPromise:true,returnByValue:true}).ok,true);
});
