import assert from 'node:assert/strict';
class Event {
  listeners=new Set();
  addListener(fn){ this.listeners.add(fn); }
  removeListener(fn){ this.listeners.delete(fn); }
  fire(...args){ for(const fn of this.listeners) fn(...args); }
}
const savedSetTimeout=globalThis.setTimeout, savedClearTimeout=globalThis.clearTimeout;
let ticker=0;
const timers=new Map();
globalThis.setTimeout=fn=>{ timers.set(++ticker,fn); return ticker; };
globalThis.clearTimeout=id=>timers.delete(id);
const sockets=[],ports=[];
let actionCalls=0;
globalThis.__RPSUITE_EXECUTE_ACTION__=async()=>{actionCalls++;return {ok:true,effect:'fixture_only'};};
globalThis.chrome={
  runtime:{id:'fixture-offline',getManifest:()=>({version:'3.1.0'}),connectNative(){
    const port={onMessage:new Event(),onDisconnect:new Event(),postMessage(){
      queueMicrotask(()=>port.onMessage.fire({ok:true,protocol_version:2,extension_ws_url:'ws://127.0.0.1:18777/browser-bridge/extension/11111111-1111-4111-8111-111111111111?token=fixture',browser_session_id:'11111111-1111-4111-8111-111111111111'}));
    },disconnect(){this.onDisconnect.fire();}};
    ports.push(port);return port;
  }},
  windows:{getAll:async()=>[{id:1,type:'normal'}],onCreated:new Event(),onRemoved:new Event()},
  storage:{local:{get:async()=>({}),set:async()=>{}}},
  debugger:{onEvent:new Event(),onDetach:new Event(),attach:async()=>({}),detach:async()=>({})},
  tabs:{onCreated:new Event(),onUpdated:new Event(),onActivated:new Event(),onRemoved:new Event(),
    get:async id=>({id:Number(id),windowId:1,url:'https://example.test/sandbox',active:true}),
    create:async opts=>({id:11,windowId:1,index:0,url:opts.url,active:true}),
    group:async()=>17,query:async()=>[]},
  tabGroups:{update:async()=>({})}
};
class FakeSocket {
  static OPEN=1;
  readyState=0;
  sent=[];
  constructor(url){this.url=url;this.ordinal=sockets.length;sockets.push(this);queueMicrotask(()=>{this.readyState=1;this.onopen?.();});}
  send(raw) {
    const msg=JSON.parse(raw);
    if(this.ordinal===0 && msg.method==='rpsuite.hello') throw new Error('simulated_hello_channel_failure');
    if(this.ordinal===1 && msg.id===9) throw new Error('simulated_receipt_send_failure');
    if(this.ordinal===2 && msg.method==='chrome.debugger.onEvent') throw new Error('simulated_event_send_failure');
    this.sent.push(msg);
  }
  close(){this.readyState=3;queueMicrotask(()=>this.onclose?.());}
}
globalThis.WebSocket=FakeSocket;
try {
  const mod=await import('../lib/rp-playwright-extension-bridge.js');
  const first=await mod.ensureRpBrowserBridge('fixture_hello_fail');
  assert.equal(first.ok,false,'failed handshake must not be healthy');
  assert.equal(first.connected,false);
  assert.equal(first.lastError,'browser_bridge_hello_send_failed');
  const second=await mod.ensureRpBrowserBridge('recover_after_hello');
  assert.equal(second.ok,true);
  assert.equal(sockets.length,2);
  sockets[1].onmessage({data:JSON.stringify({id:9,method:'rpsuite.executeAction',
    params:[{action:'fixture_action',arguments:{}}]})});
  for(let n=0;n<10;n++)await Promise.resolve();
  assert.equal(actionCalls,1,'fixture action executed exactly once');
  assert.equal(mod.rpBrowserBridgeStatus().connected,false,'receipt send failure must break transport');
  assert.equal(mod.rpBrowserBridgeStatus().lastError,'browser_bridge_result_send_failed_outcome_unverified');
  const third=await mod.ensureRpBrowserBridge('recover_after_receipt_loss');
  assert.equal(third.ok,true);
  assert.equal(sockets.length,3);
  assert.equal(actionCalls,1,'transport recovery must not replay the lost action');
  // Explicitly bind and attach one safe sandbox tab to trigger an event.
  // Create an RpSuite-owned sandbox tab. A personal tab_id cannot be silently
  // adopted without the user's native Chrome context-menu gesture.
  sockets[2].onmessage({data:JSON.stringify({id:20,method:'rpsuite.bind',
    params:[{mode:'new',url:'https://example.test/sandbox'}]})});
  for(let n=0;n<10;n++)await Promise.resolve();
  sockets[2].onmessage({data:JSON.stringify({id:21,method:'chrome.debugger.attach',
    params:[{tabId:11},'1.3']})});
  for(let n=0;n<10;n++)await Promise.resolve();
  chrome.debugger.onEvent.fire({tabId:11},'Network.testEvent',{offline:true});
  assert.equal(mod.rpBrowserBridgeStatus().connected,false,'event send errors must not leave false connected state');
  assert.equal(mod.rpBrowserBridgeStatus().lastError,'browser_bridge_event_send_failed');
  assert.equal(actionCalls,1);
  console.log('S54 offline: broken hello, lost mutation receipt and event-send recovery pass');
} finally {
  globalThis.setTimeout=savedSetTimeout;globalThis.clearTimeout=savedClearTimeout;
  delete globalThis.chrome;delete globalThis.WebSocket;delete globalThis.__RPSUITE_EXECUTE_ACTION__;
}
