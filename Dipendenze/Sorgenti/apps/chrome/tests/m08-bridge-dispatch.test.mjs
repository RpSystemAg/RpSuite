import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { authorizeBridgeCdpCommand, authorizeBridgeTabCreation, bridgeChildSessionEvent } from '../lib/bridge-cdp-policy.js';

// Exercise invokeCommand in the real bridge source against a deterministic
// chrome.debugger fake. No browser/user profile/network process is touched.
function fixture() {
  const path=new URL('../lib/rp-playwright-extension-bridge.js',import.meta.url);
  const script=fs.readFileSync(path,'utf8')
    .replace(/^import\s+\{[^\n]+\}\s+from\s+[^\n]+;\s*$/gm,'')
    .replace(/^export\s+/gm,'');
  const listeners={};
  const event=(name)=>({addListener(fn){listeners[name]=fn;}});
  const sent=[]; const created=[];
  const chrome={
    debugger:{
      sendCommand:async (target,method,params)=>{sent.push({target,method,params});return {sent:true,method};},
      attach:async()=>{},detach:async()=>{},
      onEvent:event('debugger.onEvent'),onDetach:event('debugger.onDetach'),
    },
    windows:{onRemoved:event('windows.onRemoved'),onCreated:event('windows.onCreated'),getAll:async()=>[]},
    tabs:{onCreated:event('tabs.onCreated'),onUpdated:event('tabs.onUpdated'),
      onActivated:event('tabs.onActivated'),onRemoved:event('tabs.onRemoved'),
      get:async(id)=>({id,url:'https://fixture.invalid',windowId:1}),query:async()=>[],
      group:async()=>1,create:async(options)=>{created.push(options);return {id:7,url:'https://fixture.invalid',windowId:1};},
      remove:async()=>{},update:async()=>({id:7,url:'https://fixture.invalid',windowId:1})},
    tabGroups:{update:async()=>{}},
    runtime:{id:'fixture'},
  };
  const sandbox={chrome,console,WebSocket:{OPEN:1},setTimeout,clearTimeout,crypto:{randomUUID:()=> 'fixture-uuid'},
    authorizeBridgeCdpCommand,authorizeBridgeTabCreation,bridgeChildSessionEvent};
  vm.createContext(sandbox);
  vm.runInContext(script+'\n;globalThis.__test={invokeCommand,ownedTabs,attachedTabs,knownChildSessionsByTab};',sandbox,{timeout:1500});
  sandbox.__test.ownedTabs.add(7);
  sandbox.__test.attachedTabs.add(7);
  return {run:sandbox.__test.invokeCommand,listener:listeners,sent,created};
}

test('M08 actual bridge dispatch denies Browser.close and cross-profile cookie writes',async()=>{
  const f=fixture();
  await f.run('chrome.debugger.sendCommand',[{tabId:7},'Page.enable',{}]);
  assert.equal(f.sent.length,1);
  for (const method of ['Browser.close','Target.createBrowserContext','Storage.getCookies','Network.setCookies','DOM.setFileInputFiles']) {
    await assert.rejects(()=>f.run('chrome.debugger.sendCommand',[{tabId:7},method,{}]),/bridge_cdp_/);
  }
  await assert.rejects(()=>f.run('chrome.debugger.sendCommand',[{tabId:8},'Page.enable',{}]),/bridge_cdp_tab_not_owned/);
  assert.equal(f.sent.length,1,'blocked CDP command was never dispatched');
});

test('M08 exact child session is bound to tab and invalidated on detach',async()=>{
  const f=fixture();
  await assert.rejects(()=>f.run('chrome.debugger.sendCommand',[{tabId:7,sessionId:'child-a'},'Page.enable',{}]),/bridge_cdp_session_not_owned/);
  f.listener['debugger.onEvent']({tabId:7},'Target.attachedToTarget',{sessionId:'child-a',targetInfo:{type:'iframe'}});
  await f.run('chrome.debugger.sendCommand',[{tabId:7,sessionId:'child-a'},'Page.enable',{}]);
  assert.equal(f.sent.length,1);
  f.listener['debugger.onEvent']({tabId:7},'Target.detachedFromTarget',{sessionId:'child-a'});
  await assert.rejects(()=>f.run('chrome.debugger.sendCommand',[{tabId:7,sessionId:'child-a'},'Page.enable',{}]),/bridge_cdp_session_not_owned/);
  assert.equal(f.sent.length,1);
});

test('M08 tab creation rejects restricted URL before any Chrome side effect',async()=>{
  const f=fixture();
  await assert.rejects(()=>f.run('chrome.tabs.create',[{url:'chrome://settings'}]),/bridge_tab_create_url_forbidden/);
  await assert.rejects(()=>f.run('rpsuite.bind',[{mode:'new',url:'file:///C:/private'}]),/bridge_tab_create_url_forbidden/);
  assert.equal(f.created.length,0,'no browser tab must be created before validation');
  await f.run('chrome.tabs.create',[{url:'https://fixture.invalid/page'}]);
  assert.equal(f.created.length,1,'safe HTTP(S) tab creation remains functional');
});
