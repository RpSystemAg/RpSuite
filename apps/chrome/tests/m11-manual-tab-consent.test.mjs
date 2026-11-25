import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {authorizeBridgeCdpCommand,authorizeBridgeTabCreation,bridgeChildSessionEvent} from '../lib/bridge-cdp-policy.js';

function fixture() {
  const source=fs.readFileSync(new URL('../lib/rp-playwright-extension-bridge.js',import.meta.url),'utf8')
    .replace(/^import\s+\{[^\n]+\}\s+from\s+[^\n]+;\s*$/gm,'').replace(/^export\s+/gm,'');
  const events={};let grouped=0;const created=[];
  const event=name=>({addListener(fn){events[name]=fn;}});
  const old={id:11,index:0,url:'https://fixture.test/one',windowId:1,active:true};
  const chrome={
    runtime:{id:'fixture',onMessage:event('runtime.onMessage')},
    contextMenus:{onClicked:event('contextMenus.onClicked'),create:async()=>{}},
    tabs:{get:async()=>({...old}),query:async()=>[{...old}],create:async(opts)=>{created.push(opts);return {id:12,windowId:1,url:opts.url,active:true};},
      group:async()=>{grouped++;return 7;},onCreated:event('tabs.onCreated'),
      onUpdated:event('tabs.onUpdated'),onActivated:event('tabs.onActivated'),onRemoved:event('tabs.onRemoved')},
    tabGroups:{update:async()=>{}},
    debugger:{attach:async()=>{},detach:async()=>{},sendCommand:async()=>({}),
      onEvent:event('debugger.onEvent'),onDetach:event('debugger.onDetach')},
    windows:{onCreated:event('windows.onCreated'),onRemoved:event('windows.onRemoved')},
  };
  const sandbox={chrome,Date,URL,console,setTimeout,clearTimeout,WebSocket:{OPEN:1},
    authorizeBridgeCdpCommand,authorizeBridgeTabCreation,bridgeChildSessionEvent};
  sandbox.crypto = globalThis.crypto;
  vm.createContext(sandbox);
  vm.runInContext(source+'\n;globalThis.fixtureApi={invokeCommand,ownedTabs};',sandbox,{timeout:1000});
  async function nativeClick(menuId='rpsuite-authorize-existing-tab', clicked={...old}) {
    assert.equal(typeof events['contextMenus.onClicked'], 'function', 'Chrome native listener must exist');
    events['contextMenus.onClicked']({menuItemId:menuId},clicked);
    for(let i=0;i<12;i++) await Promise.resolve();
  }
  return {run:sandbox.fixtureApi.invokeCommand,owned:sandbox.fixtureApi.ownedTabs,old,nativeClick,
    created,get grouped(){return grouped;}};
}

test('M11: implicit takeover of an existing personal tab is denied',async()=>{
  const f=fixture();
  await assert.rejects(()=>f.run('rpsuite.bind',[{mode:'tab_id',tab_id:11}]),/browser_existing_tab_consent_required/);
  await assert.rejects(()=>f.run('rpsuite.bind',[{mode:'active'}]),/browser_existing_tab_consent_required/);
  assert.equal(f.owned.has(11),false);
  assert.equal(f.grouped,0,'unauthorized tab must not be grouped');
});

test('M11: only native Chrome context-menu approval can authorize an existing tab',async()=>{
  const f=fixture();
  await f.nativeClick('untrusted-menu-id');
  await assert.rejects(()=>f.run('rpsuite.bind',[{mode:'tab_id',tab_id:11}]),/browser_existing_tab_consent_required/);
  await f.nativeClick();
  const out=await f.run('rpsuite.bind',[{mode:'tab_id',tab_id:11}]);
  assert.equal(out.tab.id,11);
  assert.equal(f.owned.has(11),true);
});

test('M11: native approval is bound to original origin, window and is single-use',async()=>{
  const f=fixture();
  await f.nativeClick();
  f.old.url='https://other.test/redirect';
  await assert.rejects(()=>f.run('rpsuite.bind',[{mode:'tab_id',tab_id:11}]),/browser_existing_tab_consent_required/);
  assert.equal(f.owned.has(11),false);
  f.old.url='https://fixture.test/one';
  await assert.rejects(()=>f.run('rpsuite.bind',[{mode:'tab_id',tab_id:11}]),/browser_existing_tab_consent_required/);
});

test('M11: newly created safe browser tab remains usable without approval',async()=>{
  const f=fixture();
  const result=await f.run('rpsuite.bind',[{mode:'new',url:'https://fixture.test/owned'}]);
  assert.equal(result.tab.id,12);
  assert.equal(f.created.length,1);
  assert.equal(f.owned.has(12),true);
});
