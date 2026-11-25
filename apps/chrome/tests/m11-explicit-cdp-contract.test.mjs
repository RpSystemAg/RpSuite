import test from 'node:test';
import assert from 'node:assert/strict';
import {authorizeBridgeCdpCommand} from '../lib/bridge-cdp-policy.js';

const tab={ownedTab:true,attachedTab:true,knownChildSessionIds:[]};
const check=(name,params)=>authorizeBridgeCdpCommand(name,params,tab);

test('M11 SEC-M11 denies undeclared CDP methods even in page-scoped domains',()=>{
  for (const method of [
    'Page.unknownCommand','Runtime.unknownCommand','Network.unknownCommand',
    'DOMDebugger.unknownCommand','Tracing.start','IO.read',
    'Page.crash','Network.clearBrowserCookies',
  ]) assert.equal(check(method,{}).ok,false,method);
});

test('M11 SEC-M11 rejects unknown parameters of explicitly permitted methods',()=>{
  for (const [method,params] of [
    ['Page.enable',{accidentalPrivilege:true}],
    ['Page.navigate',{url:'https://example.test/ok',extraFrameOverride:77}],
    ['Runtime.evaluate',{expression:'1 + 1',unexpected:true}],
    ['DOM.getDocument',{depth:1,allOrigins:true}],
    ['Input.dispatchMouseEvent',{type:'mousePressed',x:1,y:1,extra:'x'}],
    ['Page.captureScreenshot',{format:'png',outsideTab:true}],
    ['Network.enable',{includeAllProfiles:true}],
    ['Fetch.continueRequest',{requestId:'r',unexpected:true}],
  ]) assert.equal(check(method,params).ok,false,method);
});

test('M11 SEC-M11 still permits known tab-scoped Playwright CDP method shapes',()=>{
  for (const [method,params] of [
    ['Page.enable',{}],['Runtime.evaluate',{expression:'2+2',returnByValue:true}],
    ['DOM.getDocument',{depth:1,pierce:true}],
    ['Input.dispatchMouseEvent',{type:'mousePressed',x:4,y:8,button:'left',clickCount:1}],
    ['Page.captureScreenshot',{format:'png',captureBeyondViewport:false}],
    ['Network.enable',{}],['Fetch.continueRequest',{requestId:'request-fixture'}],
    ['Page.navigate',{url:'https://example.test/ok'}],
  ]) assert.equal(check(method,params).ok,true,method);
});

test('M11 SEC-M11 bridge rejects unclassified command and field before chrome.debugger dispatch',async()=>{
  const fs=await import('node:fs');
  const vm=await import('node:vm');
  const source=fs.readFileSync(new URL('../lib/rp-playwright-extension-bridge.js',import.meta.url),'utf8')
    .replace(/^import\s+\{[^\n]+\}\s+from\s+[^\n]+;\s*$/gm,'')
    .replace(/^export\s+/gm,'');
  const event=()=>({addListener(){}});
  const sent=[];
  const chrome={
    debugger:{sendCommand:async (...args)=>{sent.push(args);return {};},attach:async()=>{},detach:async()=>{},onEvent:event(),onDetach:event()},
    tabs:{get:async(id)=>({id,url:'https://fixture.invalid',windowId:1}),group:async()=>1,
      query:async()=>[],onCreated:event(),onUpdated:event(),onActivated:event(),onRemoved:event()},
    windows:{getAll:async()=>[],onRemoved:event(),onCreated:event()},
    tabGroups:{update:async()=>{}},runtime:{id:'fixture'}
  };
  const sandbox={chrome,console,WebSocket:{OPEN:1},setTimeout,clearTimeout,
    authorizeBridgeCdpCommand,
    authorizeBridgeTabCreation:(await import('../lib/bridge-cdp-policy.js')).authorizeBridgeTabCreation,
    bridgeChildSessionEvent:(await import('../lib/bridge-cdp-policy.js')).bridgeChildSessionEvent};
  sandbox.crypto = globalThis.crypto;
  vm.createContext(sandbox);
  vm.runInContext(source+'\n;globalThis.fixtureBridge={invokeCommand,ownedTabs,attachedTabs};',sandbox,{timeout:1500});
  sandbox.fixtureBridge.ownedTabs.add(7);
  sandbox.fixtureBridge.attachedTabs.add(7);
  const send=(method,params)=>sandbox.fixtureBridge.invokeCommand('chrome.debugger.sendCommand',[{tabId:7},method,params]);
  await assert.rejects(()=>send('Page.someFutureMethod',{}),/bridge_cdp_method_unclassified/);
  await assert.rejects(()=>send('Page.enable',{rogue:true}),/bridge_cdp_parameter_unclassified/);
  assert.equal(sent.length,0,'no unclassified command reaches debugger transport');
  await send('Page.enable',{});
  assert.equal(sent.length,1,'known valid command still reaches debugger transport');
});
