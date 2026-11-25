import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import * as policy from '../lib/bridge-cdp-policy.js';

test('R15 bridge dispatch: invalid scalar ranges/types never reach debugger; valid typed method remains live',async()=>{
  const src=fs.readFileSync(new URL('../lib/rp-playwright-extension-bridge.js',import.meta.url),'utf8')
    .replace(/^import\s+\{[^\n]+\}\s+from\s+[^\n]+;\s*$/gm,'')
    .replace(/^export\s+/gm,'');
  const listeners=()=>({addListener(){}});
  const sent=[];
  const chrome={
    debugger:{sendCommand:async (...args)=>{sent.push(args);return {ok:true};},
      attach:async()=>{},detach:async()=>{},onEvent:listeners(),onDetach:listeners()},
    tabs:{get:async id=>({id,url:'https://test.example/',windowId:17}),group:async()=>17,query:async()=>[],
      onCreated:listeners(),onUpdated:listeners(),onActivated:listeners(),onRemoved:listeners()},
    windows:{getAll:async()=>[],onRemoved:listeners(),onCreated:listeners()},
    tabGroups:{update:async()=>{}},runtime:{id:'r15-isolated-test'}
  };
  const context={chrome,console,WebSocket:{OPEN:1},setTimeout,clearTimeout,
    authorizeBridgeCdpCommand:policy.authorizeBridgeCdpCommand,
    authorizeBridgeTabCreation:policy.authorizeBridgeTabCreation,
    bridgeChildSessionEvent:policy.bridgeChildSessionEvent};
  context.crypto = globalThis.crypto;
  vm.createContext(context);
  vm.runInContext(src+'\n;globalThis.R15={invokeCommand,ownedTabs,attachedTabs};',context,{timeout:2000});
  context.R15.ownedTabs.add(4);
  context.R15.attachedTabs.add(4);
  const run=(method,params)=>context.R15.invokeCommand('chrome.debugger.sendCommand',[{tabId:4},method,params]);
  for(const [method,params] of [
    ['Page.captureScreenshot',{format:'png',quality:300}],
    ['Page.captureScreenshot',{format:'png',quality:'75'}],
    ['Input.dispatchMouseEvent',{type:'keyDown',x:1,y:1}],
    ['Page.printToPDF',{scale:-1}],
    ['Network.emulateNetworkConditions',{packetLoss:150}],
    ['Emulation.setDeviceMetricsOverride',{width:-50,height:200,mobile:false,deviceScaleFactor:1}]
  ]){
    await assert.rejects(()=>run(method,params),/bridge_cdp_nested_parameter_invalid/,method);
  }
  assert.equal(sent.length,0,'No bad scalar sent to real bridge debugger interface');
  await run('Page.captureScreenshot',{format:'png',quality:90});
  assert.equal(sent.length,1);
  assert.equal(sent[0][1],'Page.captureScreenshot');
});
