import assert from "node:assert/strict";
import { test } from "node:test";

class Event {
  listeners = new Set();
  addListener(fn) { this.listeners.add(fn); }
  removeListener(fn) { this.listeners.delete(fn); }
  fire(...args) { for (const fn of this.listeners) fn(...args); }
}

const session = "11111111-1111-4111-8111-111111111111";
const profile = "22222222-2222-4222-8222-222222222222";
const sockets = [];
let nativeRequest;
let helloAckVersion = 1;
globalThis.chrome = {
  windows: { getAll: async () => [{ type: "normal" }], onRemoved: new Event(), onCreated: new Event() },
  runtime: {
    id: "fixture-extension",
    getManifest: () => ({version:"2.0.9"}),
    connectNative: () => {
      const port = {
        onMessage: new Event(), onDisconnect: new Event(), disconnect() {},
        postMessage(request) {
          nativeRequest = request;
          queueMicrotask(() => port.onMessage.fire({
            ok: true, protocol_version: 2, browser_session_id: session,
            extension_ws_url: `ws://127.0.0.1:18777/browser-bridge/extension/${session}?token=fixture`,
            ...(helloAckVersion ? {hello_ack_version:helloAckVersion} : {}),
          }));
        },
      };
      return port;
    },
  },
  storage: {local:{get:async () => ({rpBrowserProfileInstanceId:profile}),set:async () => {}}},
  debugger: {onEvent:new Event(),onDetach:new Event()},
  tabs: Object.fromEntries(["onCreated","onUpdated","onActivated","onRemoved"].map(name => [name, new Event()])),
};

class Socket {
  static OPEN = 1;
  readyState = 0;
  sent = [];
  constructor() {
    sockets.push(this);
    queueMicrotask(() => { this.readyState = 1; this.onopen?.(); });
  }
  send(data) { this.sent.push(JSON.parse(data)); }
  incoming(data) { this.onmessage?.({data:JSON.stringify(data)}); }
  ack(overrides = {}) {
    const hello = this.sent[0].params;
    this.incoming({method:"rpsuite.hello_ack",params:{
      hello_ack_version:1, protocol_version:2, browser_session_id:session,
      profile_instance_id:profile, extension_id:"fixture-extension",
      connection_epoch:hello.connection_epoch, ...overrides,
    }});
  }
  close() { this.readyState = 3; queueMicrotask(() => this.onclose?.()); }
}
globalThis.WebSocket = Socket;
const {ensureRpBrowserBridge, rpBrowserBridgeStatus, disconnectRpBrowserBridge} =
  await import("../lib/rp-playwright-extension-bridge.js");
const tick = () => new Promise(resolve => setImmediate(resolve));

test("negotiated hello waits for exact acknowledgement and fences old socket responses", async () => {
  let calls = 0, finish;
  globalThis.__RPSUITE_EXECUTE_ACTION__ = () => {
    calls++;
    return new Promise(resolve => { finish = resolve; });
  };
  try {
    const pending = ensureRpBrowserBridge("first");
    await tick();
    const first = sockets[0];
    assert.equal(nativeRequest.hello_ack_version, 1);
    assert.equal(rpBrowserBridgeStatus().socketConnected, true);
    assert.equal(rpBrowserBridgeStatus().connected, false);
    first.incoming({id:7,method:"rpsuite.executeAction"});
    assert.equal(calls, 0, "commands need a completed handshake");
    first.ack();
    assert.equal((await pending).ok, true);
    assert.equal(rpBrowserBridgeStatus().handshake, "confirmed");
    first.incoming({id:7,method:"rpsuite.executeAction"});
    assert.equal(calls, 1);
    first.close();
    await tick();
    const reconnecting = ensureRpBrowserBridge("reconnect");
    await tick();
    const second = sockets[1];
    first.ack();
    assert.equal(rpBrowserBridgeStatus().connected, false);
    second.ack();
    assert.equal((await reconnecting).ok, true);
    finish({ok:true});
    await tick();
    assert.equal(second.sent.some(row => row.id === 7), false);
  } finally {
    disconnectRpBrowserBridge("test");
    delete globalThis.__RPSUITE_EXECUTE_ACTION__;
  }
});

test("wrong handshake identity fails closed and previous host has explicit legacy status", async () => {
  try {
    const pending = ensureRpBrowserBridge("wrong-peer");
    await tick();
    sockets.at(-1).ack({profile_instance_id:"wrong-profile"});
    const rejected = await pending;
    assert.equal(rejected.ok, false);
    assert.match(rejected.lastError, /hello_ack_mismatch/);
    helloAckVersion = 0;
    const legacy = await ensureRpBrowserBridge("old-host");
    assert.equal(legacy.ok, true);
    assert.equal(legacy.handshake, "legacy_unconfirmed");
  } finally {
    disconnectRpBrowserBridge("test");
  }
});
