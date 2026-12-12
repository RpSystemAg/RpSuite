import assert from "node:assert/strict";
import {pathToFileURL} from "node:url";

class Event {
  listeners = new Set();
  addListener(fn) { this.listeners.add(fn); }
  removeListener(fn) { this.listeners.delete(fn); }
  fire(...args) { for (const fn of this.listeners) fn(...args); }
}

const [base, bridgeModule] = process.argv.slice(2);
globalThis.chrome = {
  windows: {getAll:async () => [{type:"normal"}],onRemoved:new Event(),onCreated:new Event()},
  runtime:{
    id:"a".repeat(32),
    getManifest:() => ({version:"2.0.9"}),
    connectNative:() => {
      const port = {
        onMessage:new Event(),onDisconnect:new Event(),disconnect(){},
        async postMessage(request) {
          try {
            const response = await fetch(`${base}/fixture-native-bootstrap`, {
              method:"POST",body:JSON.stringify(request),
            });
            port.onMessage.fire(await response.json());
          } catch {
            port.onDisconnect.fire();
          }
        },
      };
      return port;
    },
  },
  storage:{local:{get:async () => ({}),set:async () => {}}},
  debugger:{onEvent:new Event(),onDetach:new Event()},
  tabs:Object.fromEntries(["onCreated","onUpdated","onActivated","onRemoved"].map(name => [name,new Event()])),
};
const {ensureRpBrowserBridge,disconnectRpBrowserBridge} = await import(pathToFileURL(bridgeModule));
globalThis.__RPSUITE_EXECUTE_ACTION__ = ({action}) => ({observed:action});
try {
  const status = await ensureRpBrowserBridge("wire-fixture");
  assert.equal(status.ok,true,status.lastError);
  assert.equal(status.handshake,"confirmed");
  const passed = await fetch(`${base}/fixture-execute`, {method:"POST"});
  assert.deepEqual(await passed.json(), {observed:"fixture.read"});
} finally {
  disconnectRpBrowserBridge("fixture_done");
}
