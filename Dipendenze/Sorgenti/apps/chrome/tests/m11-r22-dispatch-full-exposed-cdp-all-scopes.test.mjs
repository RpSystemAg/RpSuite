import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import * as policy from '../lib/bridge-cdp-policy.js';
const policySource=fs.readFileSync(new URL('../lib/bridge-cdp-policy.js',import.meta.url),'utf8');
const reflect={};
vm.runInNewContext(policySource.slice(0,policySource.indexOf('const BLOCKED_METHODS'))+
  '\n globalThis.x=Object.keys(CDP_METHOD_PARAMETERS);',reflect);
const methods=reflect.x;
const params=m=>m==='Page.navigate'?{url:'https://example.test/path'}:
  m==='Page.createIsolatedWorld'?{frameId:'frame-one'}:{};
const src=fs.readFileSync(new URL('../lib/rp-playwright-extension-bridge.js',import.meta.url),'utf8')
 .replace(/^import\s+\{[^\n]+\}\s+from\s+[^\n]+;\s*$/gm,'')
 .replace(/^export\s+/gm,'');
const listeners=()=>({addListener(){}});
function fixture(){
 const sent=[];
 const chrome={
  debugger:{
   sendCommand:async (...a)=>{sent.push(a);return {ok:true};},
   attach:async()=>{},detach:async()=>{},onEvent:listeners(),onDetach:listeners()
  },
  tabs:{get:async id=>({id,url:'https://example.test/path',windowId:17}),
   group:async()=>17,query:async()=>[],onCreated:listeners(),
   onUpdated:listeners(),onActivated:listeners(),onRemoved:listeners()},
  windows:{getAll:async()=>[],onRemoved:listeners(),onCreated:listeners()},
  tabGroups:{update:async()=>{}},runtime:{id:'r22-isolated-dispatch'}
 };
 const context={chrome,console,URL,WebSocket:{OPEN:1},setTimeout,clearTimeout,
  authorizeBridgeCdpCommand:policy.authorizeBridgeCdpCommand,
  authorizeBridgeTabCreation:policy.authorizeBridgeTabCreation,
  bridgeChildSessionEvent:policy.bridgeChildSessionEvent};
 context.crypto = globalThis.crypto;
 vm.createContext(context);
 vm.runInContext(src+
  '\n;globalThis.R22={invokeCommand,ownedTabs,attachedTabs,knownChildSessionsByTab,approvedExistingTabScopes};',
   context,{timeout:2000});
 return {ctx:context.R22,sent};
}
test('R22 full 113 allowlisted CDP methods reach stub dispatch on owned+attached root only',async()=>{
 const {ctx,sent}=fixture();
 ctx.ownedTabs.add(4);ctx.attachedTabs.add(4);
 for(const m of methods)await ctx.invokeCommand('chrome.debugger.sendCommand',[{tabId:4},m,params(m)]);
 assert.equal(sent.length,113);
 assert.deepEqual(sent.map(x=>x[1]),Array.from(methods));
});
test('R22 all allowlisted methods rejected at real bridge dispatch on unowned tab (zero sendCommand)',async()=>{
 const {ctx,sent}=fixture();
 ctx.attachedTabs.add(15);
 for(const m of methods)
  await assert.rejects(ctx.invokeCommand('chrome.debugger.sendCommand',[{tabId:15},m,params(m)]),
    /bridge_cdp_tab_not_owned/,m);
 assert.equal(sent.length,0);
});
test('R22 all allowlisted methods rejected on non-attached tab (zero sendCommand)',async()=>{
 const {ctx,sent}=fixture();ctx.ownedTabs.add(4);
 for(const m of methods)
  await assert.rejects(ctx.invokeCommand('chrome.debugger.sendCommand',[{tabId:4},m,params(m)]),
   /bridge_cdp_tab_not_attached/,m);
 assert.equal(sent.length,0);
});
test('R22 all 113 allowlisted commands reject foreign child ID and allow owned child at dispatch',async()=>{
 const {ctx,sent}=fixture();ctx.ownedTabs.add(4);ctx.attachedTabs.add(4);
 ctx.knownChildSessionsByTab.set(4,new Set(['child-real']));
 for(const m of methods)
  await assert.rejects(ctx.invokeCommand('chrome.debugger.sendCommand',[{tabId:4,sessionId:'child-forged'},m,params(m)]),
   /bridge_cdp_session_not_owned/,m);
 assert.equal(sent.length,0);
 for(const m of methods) await ctx.invokeCommand('chrome.debugger.sendCommand',[{tabId:4,sessionId:'child-real'},m,params(m)]);
 assert.equal(sent.length,113);
 assert.ok(sent.every(x=>x[0].sessionId==='child-real'));
});
test('R22 all 113 methods forbidden unknown top-level parameter on bridge prior to debugger sendCommand',async()=>{
 const {ctx,sent}=fixture();ctx.ownedTabs.add(4);ctx.attachedTabs.add(4);
 for(const m of methods)
  await assert.rejects(ctx.invokeCommand('chrome.debugger.sendCommand',
   [{tabId:4},m,{...params(m),crossProfileEscape:true}]),/bridge_cdp_parameter_unclassified/,m);
 assert.equal(sent.length,0);
});
test('R22 adopted-existing tab origin grant denies cross-origin and forged navigation before debugger call',async()=>{
 const {ctx,sent}=fixture();ctx.ownedTabs.add(4);ctx.attachedTabs.add(4);
 ctx.approvedExistingTabScopes.set(4,{origin:'https://example.test',windowId:17});
 await assert.rejects(
  ctx.invokeCommand('chrome.debugger.sendCommand',[{tabId:4},'Page.navigate',{url:'https://another.test/'}]),
  /browser_existing_tab_origin_navigation_denied/);
 await assert.rejects(
  ctx.invokeCommand('chrome.debugger.sendCommand',[{tabId:4},'Page.navigate',
   {url:'https://example.test/allowed',referrer:'https://evil.test'}]),
  /bridge_cdp_manual_navigation_params_forbidden/);
 await assert.rejects(
  ctx.invokeCommand('chrome.debugger.sendCommand',[{tabId:4},'Page.createIsolatedWorld',
   {frameId:'frame-one',grantUniveralAccess:true}]),
  /bridge_cdp_adopted_tab_universal_access_forbidden/);
 assert.equal(sent.length,0);
 await ctx.invokeCommand('chrome.debugger.sendCommand',[{tabId:4},'Page.navigate',
  {url:'https://example.test/allowed'}]);
 assert.equal(sent.length,1);
});
test('R22 all 113 methods execute only within same-origin manual adopted tab on root and owned child',async()=>{
 const {ctx,sent}=fixture();
 ctx.ownedTabs.add(4);ctx.attachedTabs.add(4);
 ctx.knownChildSessionsByTab.set(4,new Set(['child-verified']));
 ctx.approvedExistingTabScopes.set(4,{origin:'https://example.test',windowId:17});
 for(const m of methods)await ctx.invokeCommand('chrome.debugger.sendCommand',[{tabId:4},m,params(m)]);
 for(const m of methods)await ctx.invokeCommand('chrome.debugger.sendCommand',[{tabId:4,sessionId:'child-verified'},m,params(m)]);
 assert.equal(sent.length,226);
 assert.ok(sent.slice(0,113).every(entry=>entry[0].tabId===4 && !entry[0].sessionId));
 assert.ok(sent.slice(113).every(entry=>entry[0].sessionId==='child-verified'));
});
test('R22 all 304 field type-invalid payloads in approved manual tab denied before debugger sendCommand',async()=>{
 const {ctx,sent}=fixture();
 ctx.ownedTabs.add(4);ctx.attachedTabs.add(4);
 ctx.approvedExistingTabScopes.set(4,{origin:'https://example.test',windowId:17});
 const src=fs.readFileSync(new URL('../lib/bridge-cdp-policy.js',import.meta.url),'utf8');
 const r={};
 vm.runInNewContext(src.slice(0,src.indexOf('const BLOCKED_METHODS'))+
  '\n globalThis.r={methods:CDP_METHOD_PARAMETERS,struct:CDP_STRUCTURED_FIELDS,scalar:CDP_SCALAR_FIELDS};',r);
 let checked=0;
 for(const [m,fields] of Object.entries(r.r.methods)){
  for(const k of fields){
   const isStruct=Object.hasOwn(r.r.struct[m]||{},k);
   const scalarKind=r.r.scalar[k];
   const invalid=isStruct?123:scalarKind==='boolean'?123:scalarKind==='string'?false:'not-a-number';
   await assert.rejects(ctx.invokeCommand('chrome.debugger.sendCommand',
    [{tabId:4},m,{...params(m),[k]:invalid}]),/(bridge_cdp_|browser_existing_tab_origin_navigation_denied)/,
    m+'.'+k);
   checked++;
  }
 }
 assert.equal(checked,304);
 assert.equal(sent.length,0);
});
test('R22 actual bridge method gate rejects browser-wide and unclassified methods before debugger',async()=>{
 const {ctx,sent}=fixture();ctx.ownedTabs.add(4);ctx.attachedTabs.add(4);
 const blocked=['Page.crash','Runtime.terminateExecution','Network.clearBrowserCookies',
  'Network.setCookies','Storage.clearDataForOrigin','Target.createTarget','Page.setBypassCSP'];
 for(const m of blocked)
  await assert.rejects(ctx.invokeCommand('chrome.debugger.sendCommand',[{tabId:4},m,{}]),/bridge_cdp_/);
 assert.equal(sent.length,0);
});
