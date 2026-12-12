import assert from 'node:assert/strict';
class Event { listeners=new Set(); addListener(fn){this.listeners.add(fn)} removeListener(fn){this.listeners.delete(fn)} fire(...a){for(const fn of this.listeners)fn(...a)} }
let windows=[{id:1,type:'normal'},{id:2,type:'normal'}],connects=0,reply=true;
const ports=[];globalThis.chrome={windows:{getAll:async()=>windows,onRemoved:new Event(),onCreated:new Event()},runtime:{id:'fixture',getManifest:()=>({version:'2.0.0'}),connectNative:()=>{connects++;const port={disconnected:false,onMessage:new Event(),onDisconnect:new Event(),postMessage(){if(reply)queueMicrotask(()=>this.onMessage.fire({ok:true,protocol_version:2,browser_session_id:'11111111-1111-4111-8111-111111111111',extension_ws_url:'ws://127.0.0.1:18777/browser-bridge/extension/11111111-1111-4111-8111-111111111111?token=fixture'}))},disconnect(){this.disconnected=true;this.onDisconnect.fire()}};ports.push(port);return port}},storage:{local:{get:async()=>({}),set:async()=>{}}},debugger:{onEvent:new Event(),onDetach:new Event()},tabs:Object.fromEntries(['onCreated','onUpdated','onActivated','onRemoved'].map(n=>[n,new Event()]))};
class Socket {static OPEN=1;readyState=0;constructor(){queueMicrotask(()=>{this.readyState=1;this.onopen?.()})}send(){}close(){this.readyState=3;queueMicrotask(()=>this.onclose?.())}}
globalThis.WebSocket=Socket;
const {ensureRpBrowserBridge,rpBrowserBridgeStatus,disconnectRpBrowserBridge}=await import('../lib/rp-playwright-extension-bridge.js');
const settle=()=>new Promise(r=>setTimeout(r,20));
try {
 assert.equal((await ensureRpBrowserBridge()).ok,true);assert.equal(connects,1);
 windows=windows.slice(1);chrome.windows.onRemoved.fire(1);await settle();assert.equal(ports[0].disconnected,false,'closing one of two windows disconnected the host');
 windows=[];chrome.windows.onRemoved.fire(2);await settle();assert.equal(ports[0].disconnected,true);assert.equal(rpBrowserBridgeStatus().connected,false);assert.equal(rpBrowserBridgeStatus().nativeConnected,false);
 const closed=await ensureRpBrowserBridge('alarm');assert.equal(closed.skipped,'browser_windows_closed');assert.equal(connects,1,'an alarm respawned Native Host without windows');
 windows=[{id:3,type:'normal'}];chrome.windows.onCreated.fire(windows[0]);await settle();assert.equal(rpBrowserBridgeStatus().connected,true);assert.equal(connects,2,'reopening failed to handshake');
 disconnectRpBrowserBridge();reply=false;const inFlight=ensureRpBrowserBridge();await settle();assert.equal(rpBrowserBridgeStatus().nativeConnected,false,'allocated port was called connected before handshake');
 windows=[];chrome.windows.onRemoved.fire(3);await settle();assert.equal((await inFlight).ok,false);assert.equal(ports[2].disconnected,true);assert.equal(rpBrowserBridgeStatus().connected,false);
 await settle();assert.equal(connects,3,'closed-window recovery respawned a port');
 console.log('Session06 last-window shutdown, multi-window survival, no alarm respawn, reopen and handshake-close race: passed');
} finally {disconnectRpBrowserBridge('test_finished');delete globalThis.chrome;delete globalThis.WebSocket}
