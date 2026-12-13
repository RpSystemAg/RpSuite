import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
class Event {listeners=new Set();addListener(fn){this.listeners.add(fn)}removeListener(fn){this.listeners.delete(fn)}fire(...args){for(const fn of this.listeners)fn(...args)}}
const originalSet=globalThis.setTimeout,originalClear=globalThis.clearTimeout;
let clock=0;const timers=new Map();globalThis.setTimeout=(fn)=>{timers.set(++clock,fn);return clock};globalThis.clearTimeout=id=>timers.delete(id);
let connects=0,bootstrapCount=0,session='11111111-1111-4111-8111-111111111111';
let wrongSession=false;
const ports=[],sockets=[];
globalThis.chrome={windows:{getAll:async()=>[{id:1,type:"normal"}],onRemoved:new Event(),onCreated:new Event()},runtime:{id:'fixture-extension',getManifest:()=>({version:'2.0.0'}),connectNative:()=>{connects++;const port={onMessage:new Event(),onDisconnect:new Event(),postMessage:()=>{bootstrapCount++;queueMicrotask(()=>port.onMessage.fire({ok:true,protocol_version:2,extension_ws_url:`ws://127.0.0.1:18777/browser-bridge/extension/${wrongSession ? '33333333-3333-4333-8333-333333333333' : session}?token=fixture`,browser_session_id:session}))}};ports.push(port);return port}},storage:{local:{get:async()=>({}),set:async()=>{}}},debugger:{onEvent:new Event(),onDetach:new Event()},tabs:Object.fromEntries(['onCreated','onUpdated','onActivated','onRemoved'].map(name=>[name,new Event()]))};
class Socket {static OPEN=1;readyState=0;sent=[];constructor(url){this.url=url;sockets.push(this);queueMicrotask(()=>{this.readyState=1;this.onopen?.()})}send(data){this.sent.push(JSON.parse(data))}close(){this.readyState=3;queueMicrotask(()=>this.onclose?.())}}
globalThis.WebSocket=Socket;
try {
  const {ensureRpBrowserBridge,rpBrowserBridgeStatus}=await import('../lib/rp-playwright-extension-bridge.js');
  const worker=readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
  const wake=worker.match(/nativeLocalCoreWake: (\{[^\n]*\}),/u)[1];
  const context={rpBrowserBridgeStatus,NATIVE_BRIDGE_HOST:'com.rpsuite.browser_bridge',nativeBridgeReady:false};
  const advertised=()=>runInNewContext('('+wake+')',context);
  assert.equal(advertised().supported,false,'the retired native bridge must not be advertised');
  assert.equal(advertised().supported,false);
  const start=await Promise.all([ensureRpBrowserBridge('one'),ensureRpBrowserBridge('two')]);
  assert.ok(start.every(r=>r.ok));assert.equal(connects,1);assert.equal(bootstrapCount,1);assert.equal(sockets.length,1);
  await ensureRpBrowserBridge('already-open');assert.equal(sockets.length,1);
  assert.equal(advertised().supported,false);
  context.nativeBridgeReady=true;
  const oldEpoch=rpBrowserBridgeStatus().connectionEpoch;assert.ok(oldEpoch);
  let finish;globalThis.__RPSUITE_EXECUTE_ACTION__=()=>new Promise(resolve=>{finish=resolve});
  sockets[0].onmessage({data:JSON.stringify({id:7,method:'rpsuite.executeAction',params:[{action:'fixture'}]})});
  assert.ok(finish);sockets[0].close();await Promise.resolve();session='22222222-2222-4222-8222-222222222222';await ensureRpBrowserBridge('new-session');
  assert.notEqual(rpBrowserBridgeStatus().connectionEpoch,oldEpoch);assert.equal(rpBrowserBridgeStatus().connected,true);
  finish({executed:true});await Promise.resolve();await Promise.resolve();
  assert.equal(sockets[1].sent.some(row=>row.id===7),false,'old operation response crossed to the new socket');
  sockets[0].onclose();assert.equal(rpBrowserBridgeStatus().connected,true,'stale close changed the new connection');
  ports[0].onDisconnect.fire();assert.equal(rpBrowserBridgeStatus().nativeConnected,false);
  assert.equal(advertised().supported,false);
  await Promise.resolve();assert.equal(rpBrowserBridgeStatus().connected,false);
  assert.equal(advertised().supported,false);
  assert.equal(ports[0].onMessage.listeners.size,0,'native response listener leaked');
  wrongSession=true;
  const mismatched=await ensureRpBrowserBridge('mismatched-session');
  assert.equal(mismatched.ok,false,'endpoint for a different session was accepted');
  assert.equal(sockets.length,2,'endpoint must be rejected before WebSocket creation');
  assert.equal(rpBrowserBridgeStatus().nativeConnected,false);
  console.log('Native bootstrap single-flight, socket epochs, stale response/close isolation and disconnect cleanup: passed');
} finally {globalThis.setTimeout=originalSet;globalThis.clearTimeout=originalClear;delete globalThis.chrome;delete globalThis.WebSocket;delete globalThis.__RPSUITE_EXECUTE_ACTION__}

class ResidentEvent { listeners=[]; addListener(fn){this.listeners.push(fn)} fire(...args){for(const fn of this.listeners)fn(...args)} }
const clicked=new ResidentEvent(), updated=new ResidentEvent(), removed=new ResidentEvent(), detached=new ResidentEvent();
let tab={id:71,windowId:3,url:'https://example.test/a'}, nativeAttempts=0;
globalThis.chrome={runtime:{onInstalled:new ResidentEvent(),connectNative(){nativeAttempts++;throw Error('native transport forbidden')}},contextMenus:{create(){},onClicked:clicked},tabs:{get:async()=>({...tab}),onUpdated:updated,onRemoved:removed,onDetached:detached},windows:{getAll:async()=>[{id:3,type:'normal'}]}};
try {
 const resident=await import('../lib/resident-tab-consent.js');
 assert.equal((await resident.ensureRpBrowserBridge()).connected,false);
 assert.equal(nativeAttempts,0);
 assert.equal(await resident.hasBrowserWindows(),true);
 await assert.rejects(resident.consumeRpBrowserExistingTabConsent(tab),/consent_required/);
 async function grant(){clicked.fire({menuItemId:'rpsuite-authorize-existing-tab'},{...tab});await Promise.resolve();await Promise.resolve();}
 await grant();
 const consent=await resident.consumeRpBrowserExistingTabConsent(tab);
 assert.equal(resident.rpBrowserExistingTabScopeActive(tab.id,consent),true);
 await assert.rejects(resident.consumeRpBrowserExistingTabConsent(tab),/consent_required/);
 updated.fire(tab.id,{url:'https://other.test/'});
 assert.equal(resident.rpBrowserExistingTabScopeActive(tab.id,consent),false);
 await grant(); const moved=await resident.consumeRpBrowserExistingTabConsent(tab);
 detached.fire(tab.id,{oldWindowId:3});
 assert.equal(resident.rpBrowserExistingTabScopeActive(tab.id,moved),false);
 await grant(); const closed=await resident.consumeRpBrowserExistingTabConsent(tab);
 removed.fire(tab.id);
 assert.equal(resident.rpBrowserExistingTabScopeActive(tab.id,closed),false);
 assert.equal(resident.rpBridgeCreatedTabScope(tab.id),false);
 assert.equal(nativeAttempts,0);
 console.log('Resident consent: no native transport, one-time grant, navigation, move and close revocation passed');
} finally {delete globalThis.chrome}
