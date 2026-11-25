import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { authorizeBridgeCdpCommand, authorizeBridgeTabCreation, bridgeChildSessionEvent } from '../lib/bridge-cdp-policy.js';

function makeFixture() {
  const listeners = {};
  const event = name => ({ addListener(fn) { listeners[name] = fn; } });
  const tabs = new Map([
    [11,{id:11,url:'https://personal.test/private',windowId:1,active:true}],
    [22,{id:22,url:'https://personal.test/other',windowId:2,active:true}],
  ]);
  let nextTabId = 50;
  const created=[],removed=[],detached=[];
  const windows = [
    {id:1,type:'normal',focused:true,incognito:false,state:'normal',tabs:[tabs.get(11)]},
    {id:2,type:'normal',focused:false,incognito:true,state:'normal',tabs:[tabs.get(22)]},
  ];
  const chrome = {
    runtime:{id:'fixture',onInstalled:event('runtime.onInstalled'),onMessage:event('runtime.onMessage')},
    contextMenus:{create:()=>{},onClicked:event('contextMenus.onClicked')},
    debugger:{onEvent:event('debugger.onEvent'),onDetach:event('debugger.onDetach'),
      attach:async()=>{},detach:async target=>{detached.push(target);},sendCommand:async()=>({})},
    tabs:{onCreated:event('tabs.onCreated'),onUpdated:event('tabs.onUpdated'),
      onRemoved:event('tabs.onRemoved'),onActivated:event('tabs.onActivated'),
      get:async id=>{if(!tabs.has(Number(id)))throw Error('no_tab');return {...tabs.get(Number(id))};},
      query:async query=>[...tabs.values()].filter(t=> query.windowId===undefined || t.windowId===query.windowId).map(t=>({...t})),
      create:async opts=>{created.push(opts);const tab={id:nextTabId++,url:opts.url||'about:blank',windowId:opts.windowId||1};tabs.set(tab.id,tab);return {...tab};},
      remove:async ids=>{for(const id of [ids].flat()){removed.push(id);tabs.delete(id);}},
      update:async(id,props)=>{const tab=tabs.get(id);Object.assign(tab,props);return {...tab};},
      group:async()=>1},
    tabGroups:{update:async()=>{}},
    windows:{onCreated:event('windows.onCreated'),onRemoved:event('windows.onRemoved'),
      getAll:async()=>windows.map(w=>({...w,tabs:[...tabs.values()].filter(t=>t.windowId===w.id)})),
      getCurrent:async()=>({...windows[0],tabs:[...tabs.values()].filter(t=>t.windowId===1)}),
      get:async id=>({...windows.find(w=>w.id===id)})},
  };
  let script=fs.readFileSync(new URL('../lib/rp-playwright-extension-bridge.js',import.meta.url),'utf8');
  script=script.replace(/^import[^\n]+\n/gm,'').replace(/^export\s+/gm,'');
  const context={chrome,console,Date,URL,crypto,WebSocket:{OPEN:1},setTimeout,clearTimeout,
    authorizeBridgeCdpCommand,authorizeBridgeTabCreation,bridgeChildSessionEvent};
  vm.createContext(context);
  vm.runInContext(script+'\n;globalThis.testApi={invokeCommand, disconnectRpBrowserBridge, ownedTabs,manualExistingTabConsents,consumeRpBrowserExistingTabConsent, rpBrowserExistingTabScopeActive:globalThis.rpBrowserExistingTabScopeActive};',context,{timeout:2000});
  const api=context.testApi;
  return {api,tabs,chrome,created,removed,detached,listeners,
    run:(method,params)=>api.invokeCommand(method,params),
    menuClick: async(tabId=11)=>{
      listeners['contextMenus.onClicked']({menuItemId:'rpsuite-authorize-existing-tab'}, {...tabs.get(tabId)});
      for(let i=0;i<20;i++)await Promise.resolve();
    },
  };
}

test('M11: before consent no personal tab or window metadata leaks through RPC',async()=>{
  const f=makeFixture();
  assert.equal((await f.run('rpsuite.listTabs')).tabs.length,0);
  assert.equal((await f.run('chrome.tabs.query',[{}])).length,0);
  await assert.rejects(f.run('chrome.tabs.get',[11]),/browser_tab_not_visible/);
  assert.equal((await f.run('chrome.windows.getAll',[{populate:true}])).length,0);
  await assert.rejects(f.run('chrome.windows.get',[1,{populate:true}]),/browser_window_not_owned/);
  await assert.rejects(f.run('chrome.windows.getCurrent',[{populate:true}]),/browser_window_not_owned/);
});

test('M11: user-created extension tab opens only its own scoped window and tab',async()=>{
  const f=makeFixture();
  const result=await f.run('rpsuite.bind',[{mode:'new',url:'https://fixture.test/owned'}]);
  assert.equal(result.tab.id,50);
  const all=await f.run('chrome.windows.getAll',[{populate:true}]);
  assert.equal(all.length,1);
  assert.equal(all[0].id,1);
  assert.deepEqual([...all[0].tabs.map(t=>t.id)],[50]);
  assert.equal(Object.hasOwn(all[0],'incognito'),false);
  assert.equal((await f.run('chrome.tabs.query',[{}])).length,1);
  await assert.rejects(f.run('chrome.tabs.create',[{url:'https://fixture.test/x',windowId:2}]),/browser_window_not_owned/);
  await assert.rejects(f.run('rpsuite.bind',[{mode:'new',url:'https://fixture.test/x',window_id:2}]),/browser_window_not_owned/);
  assert.equal(f.created.length,1,'invalid target window must not create a tab');
});

test('M11: native grant is one-use, bound to tab and window, and never inherits popup',async()=>{
  const f=makeFixture();
  await f.menuClick();
  assert.equal(f.api.manualExistingTabConsents.has(11),true);
  const out=await f.run('rpsuite.bind',[{mode:'tab_id',tab_id:11,window_id:1}]);
  assert.equal(out.tab.id,11);
  assert.equal(f.api.manualExistingTabConsents.has(11),false);
  f.listeners['tabs.onCreated']({id:99,url:'https://personal.test/popup',windowId:1,openerTabId:11});
  assert.equal(f.api.ownedTabs.has(99),false);
  assert.equal(f.api.ownedTabs.has(11),true);
  f.tabs.get(11).windowId=2;
  await assert.rejects(f.run('chrome.debugger.attach',[{tabId:11},'1.3']),/browser_existing_tab_scope_changed/);
  assert.equal(f.api.ownedTabs.has(11),false);
});

test('M11: disconnection revokes grants and existing owned tab ID',async()=>{
  const f=makeFixture();
  await f.menuClick();
  await f.run('rpsuite.bind',[{mode:'tab_id',tab_id:11}]);
  await f.run('chrome.debugger.attach',[{tabId:11},'1.3']);
  f.api.disconnectRpBrowserBridge('test_disconnect');
  assert.equal(f.api.ownedTabs.size,0);
  assert.equal(f.api.manualExistingTabConsents.size,0);
  assert.equal(f.detached.length,1);
  await assert.rejects(f.run('chrome.debugger.attach',[{tabId:11},'1.3']),/browser_tab_not_owned/);
});

test('M11: manual tab consent prevents cross-origin CDP navigation before dispatch',async()=>{
  const f=makeFixture();
  await f.menuClick();
  await f.run('rpsuite.bind',[{mode:'tab_id',tab_id:11}]);
  await f.run('chrome.debugger.attach',[{tabId:11},'1.3']);
  await assert.rejects(f.run('chrome.debugger.sendCommand',[
    {tabId:11},'Page.navigate',{url:'https://outside.example/other'}
  ]),/browser_existing_tab_origin_navigation_denied/);
  for (const extra of [
    {frameId:'foreign-frame'},
    {referrer:'https://foreign.example/'},
  ]) {
    await assert.rejects(f.run('chrome.debugger.sendCommand',[
      {tabId:11},'Page.navigate',{url:'https://personal.test/next',...extra}
    ]),/bridge_cdp_manual_navigation_params_forbidden/);
  }
  await f.run('chrome.debugger.sendCommand',[
    {tabId:11},'Page.navigate',{url:'https://personal.test/next'}
  ]);
});

test('M11: resident manual tab grant is scoped to browser epoch and revoked on disconnect',async()=>{
  const f=makeFixture();
  const grant={source:'chrome_native_context_menu',origin:'https://personal.test',windowId:1};
  assert.equal(typeof f.api.rpBrowserExistingTabScopeActive,'function','resident must verify live scope rather than persisted metadata alone');
  assert.equal(f.api.rpBrowserExistingTabScopeActive(11,grant),false,'an unconsumed approval is not active ownership');
  await f.menuClick();
  const consent=await f.api.consumeRpBrowserExistingTabConsent(f.tabs.get(11));
  assert.equal(consent.origin,grant.origin);
  assert.equal(f.api.rpBrowserExistingTabScopeActive(11,grant),true);
  f.api.disconnectRpBrowserBridge('test_epoch_disconnect');
  assert.equal(f.api.rpBrowserExistingTabScopeActive(11,grant),false,'transport disconnect revokes resident consent');
});
