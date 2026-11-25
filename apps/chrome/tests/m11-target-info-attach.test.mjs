import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {authorizeBridgeCdpCommand,authorizeBridgeTabCreation,bridgeChildSessionEvent} from '../lib/bridge-cdp-policy.js';

const tab={ownedTab:true,attachedTab:true,knownChildSessionIds:[]};
test('M11 P0 attach requires Target.getTargetInfo on owned attached tab',()=>{
  const allowed=authorizeBridgeCdpCommand('Target.getTargetInfo',{},tab);
  assert.equal(allowed.ok,true,JSON.stringify(allowed));
  assert.equal(authorizeBridgeCdpCommand('Target.getTargetInfo',{targetId:'unowned'},tab).ok,false);
  assert.equal(authorizeBridgeCdpCommand('Target.getTargetInfo',{}, {...tab,attachedTab:false}).ok,false);
});

test('M11 P0 actual bridge invokeCommand forwards exact tab-scoped target info',async()=>{
  const source=fs.readFileSync(new URL('../lib/rp-playwright-extension-bridge.js',import.meta.url),'utf8')
    .replace(/^import\s+\{[^\n]+\}\s+from\s+[^\n]+;\s*$/gm,'')
    .replace(/^export\s+/gm,'');
  const event=()=>({addListener(){}});
  const sent=[];
  const chrome={
    debugger:{sendCommand:async(...params)=>{sent.push(params);return {targetInfo:{targetId:'fixture-only'}};},
      attach:async()=>{},detach:async()=>{},onEvent:event(),onDetach:event()},
    tabs:{get:async(id)=>({id,url:'https://fixture.invalid',windowId:1}),group:async()=>1,query:async()=>[],
      onCreated:event(),onUpdated:event(),onActivated:event(),onRemoved:event()},
    windows:{getAll:async()=>[],onRemoved:event(),onCreated:event()},tabGroups:{update:async()=>{}},
    runtime:{id:'fixture'}
  };
  const sandbox={chrome,console,WebSocket:{OPEN:1},setTimeout,clearTimeout,
    authorizeBridgeCdpCommand,authorizeBridgeTabCreation,bridgeChildSessionEvent};
  sandbox.crypto = globalThis.crypto;
  vm.createContext(sandbox);
  vm.runInContext(source+'\n;globalThis.fixtureBridge={invokeCommand,ownedTabs,attachedTabs};',sandbox,{timeout:1500});
  sandbox.fixtureBridge.ownedTabs.add(7);
  sandbox.fixtureBridge.attachedTabs.add(7);
  const cmd=(tabId,method,p={})=>sandbox.fixtureBridge.invokeCommand('chrome.debugger.sendCommand',[{tabId},method,p]);
  const info=await cmd(7,'Target.getTargetInfo');
  assert.equal(info.targetInfo.targetId,'fixture-only');
  assert.equal(sent.length,1);
  await assert.rejects(()=>cmd(8,'Target.getTargetInfo'),/bridge_cdp_tab_not_owned/);
  await assert.rejects(()=>cmd(7,'Target.getTargetInfo',{targetId:'foreign'}),/bridge_cdp_/);
  assert.equal(sent.length,1,'rejected calls must not be forwarded');
});
