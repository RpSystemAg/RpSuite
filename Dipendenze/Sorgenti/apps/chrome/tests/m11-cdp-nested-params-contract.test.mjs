import test from 'node:test';
import assert from 'node:assert/strict';
import {authorizeBridgeCdpCommand} from '../lib/bridge-cdp-policy.js';

const context = {ownedTab:true, attachedTab:true, knownChildSessionIds:[]};
const run = (method,params) => authorizeBridgeCdpCommand(method,params,context);

test('nested CDP fields fail closed before debugger dispatch', () => {
  const invalid = [
    ['Page.captureScreenshot',{format:'png',clip:{x:0,y:0,width:80,height:60,scale:1,unclassified:true}}],
    ['Fetch.enable',{patterns:[{urlPattern:'*',requestStage:'Request',unexpected:true}]}],
    ['Runtime.callFunctionOn',{functionDeclaration:'()=>1',arguments:[{objectId:'obj',forbidden:true}]}],
    ['Emulation.setDeviceMetricsOverride',{width:900,height:600,deviceScaleFactor:1,mobile:false,screenOrientation:{type:'portraitPrimary',angle:0,extra:1}}],
    ['Network.setExtraHTTPHeaders',{headers:{'X-Test':42}}],
    ['Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x:2,y:3,unknown:true}]}],
    ['Runtime.evaluate',{expression:'1',serializationOptions:{serialization:'json',excess:true}}],
  ];
  for (const [method,params] of invalid) {
    assert.equal(run(method,params).ok,false,method+' unexpectedly accepts nested invalid input');
  }
});

test('documented nested CDP objects remain accepted', () => {
  const valid = [
    ['Page.captureScreenshot',{format:'png',clip:{x:0,y:0,width:80,height:60,scale:1}}],
    ['Fetch.enable',{patterns:[{urlPattern:'*',requestStage:'Request'}]}],
    ['Runtime.callFunctionOn',{functionDeclaration:'()=>1',arguments:[{objectId:'obj'}]}],
    ['Emulation.setDeviceMetricsOverride',{width:900,height:600,deviceScaleFactor:1,mobile:false,screenOrientation:{type:'portraitPrimary',angle:0}}],
    ['Network.setExtraHTTPHeaders',{headers:{'X-Test':'value'}}],
    ['Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x:2,y:3}]}],
    ['Runtime.evaluate',{expression:'1',serializationOptions:{serialization:'json'}}],
  ];
  for (const [method,params] of valid) assert.equal(run(method,params).ok,true,method);
});

test('unclassified array or object in any declared method is not implicitly authorized', () => {
  for (const [method,params] of [
    ['Page.captureScreenshot',{quality:[70]}],
    ['Page.navigate',{url:'https://example.test',referrerPolicy:{foo:true}}],
    ['DOM.getDocument',{depth:{unclassified:1}}],
  ]) assert.equal(run(method,params).ok,false,method);
});

test('nested invalid CDP payload is denied on invokeCommand before transport dispatch', async () => {
  const fs=await import('node:fs');
  const vm=await import('node:vm');
  const policy=await import('../lib/bridge-cdp-policy.js');
  const source=fs.readFileSync(new URL('../lib/rp-playwright-extension-bridge.js',import.meta.url),'utf8')
    .replace(/^import\s+\{[^\n]+\}\s+from\s+[^\n]+;\s*$/gm,'')
    .replace(/^export\s+/gm,'');
  const listeners=()=>({addListener(){}});
  const sent=[];
  const chrome={
    debugger:{sendCommand:async (...args)=>{sent.push(args);return {};},attach:async()=>{},detach:async()=>{},onEvent:listeners(),onDetach:listeners()},
    tabs:{get:async(id)=>({id,url:'https://fixture.invalid',windowId:1}),group:async()=>1,query:async()=>[],
      onCreated:listeners(),onUpdated:listeners(),onActivated:listeners(),onRemoved:listeners()},
    windows:{getAll:async()=>[],onRemoved:listeners(),onCreated:listeners()},
    tabGroups:{update:async()=>{}},runtime:{id:'isolated-fixture'}
  };
  const sandbox={chrome,console,WebSocket:{OPEN:1},setTimeout,clearTimeout,
    authorizeBridgeCdpCommand:policy.authorizeBridgeCdpCommand,
    authorizeBridgeTabCreation:policy.authorizeBridgeTabCreation,
    bridgeChildSessionEvent:policy.bridgeChildSessionEvent};
  sandbox.crypto = globalThis.crypto;
  vm.createContext(sandbox);
  vm.runInContext(source+'\n;globalThis.fixture={invokeCommand,ownedTabs,attachedTabs};',sandbox,{timeout:2000});
  sandbox.fixture.ownedTabs.add(7);
  sandbox.fixture.attachedTabs.add(7);
  const send=(method,params)=>sandbox.fixture.invokeCommand('chrome.debugger.sendCommand',[{tabId:7},method,params]);
  await assert.rejects(()=>send('Page.captureScreenshot',{format:'png',clip:{x:0,y:0,width:80,height:60,scale:1,rogue:true}}),
    /bridge_cdp_nested_parameter_invalid/);
  assert.equal(sent.length,0);
  await send('Page.captureScreenshot',{format:'png',clip:{x:0,y:0,width:80,height:60,scale:1}});
  assert.equal(sent.length,1);
});
