// RpSuite Browser Bridge 3.1.0
// Compatibility transport derived from Microsoft Playwright 1.63.0 extension protocol v2
// (packages/extension + packages/playwright-core/src/tools/mcp). Apache-2.0 attribution
// is included in THIRD-PARTY-NOTICES.md. RpSuite-specific Native Messaging bootstrap,
// WordPress identity delegation and ownership policy are original integration code.

import { authorizeBridgeCdpCommand, authorizeBridgeTabCreation, bridgeChildSessionEvent } from "./bridge-cdp-policy.js";

const NATIVE_HOST = "com.rpsuite.browser_bridge";
const PROFILE_KEY = "rpBrowserProfileInstanceId";
const LOCAL_CONFIG_KEY = "prstudioLocalCoreConfig";
const WP_CONFIG_KEY = "prstudioConfig";
const PROTOCOL_VERSION = 2;
const HELLO_ACK_VERSION = 1;
// One identity per worker lifetime, including across socket reconnects.
const WORKER_INSTANCE_ID = crypto.randomUUID();
const GROUP_TITLE = "RpSuite · Playwright";
const GROUP_COLOR = "green";
const NON_DEBUGGABLE = ["chrome:", "edge:", "devtools:", "chrome-extension:"];
const ALLOWED_COMMANDS = new Set([
  "chrome.debugger.attach",
  "chrome.debugger.detach",
  "chrome.debugger.sendCommand",
  "chrome.tabs.create",
  "chrome.tabs.remove",
  "chrome.tabs.query",
  "chrome.tabs.get",
  "chrome.tabs.update",
  "chrome.windows.get",
  "chrome.windows.getCurrent",
  "chrome.windows.getAll",
]);

let nativePort = null;
let browserWindowsOpen = false;
let bridgeLifecycleEpoch = 0;
let connectingPromise = null;
let ws = null;
const state = { connected: false, socketConnected: false, handshake: "disconnected", nativeConnected: false, lastError: "", wordpressError: "", wordpressPaired: false, browserSessionId: "", profileInstanceId: "", family: "chromium", connectedAt: 0, connectionEpoch: "" };
let reconnectTimer = null;
let reconnectAttempt = 0;
const ownedTabs = new Set();
const attachedTabs = new Set();
const attachingTabs = new Set();
const knownChildSessionsByTab = new Map();
const manualExistingTabConsents = new Map();
const approvedExistingTabScopes = new Map();
const MANUAL_MENU_ID = "rpsuite-authorize-existing-tab";
let groupId = null;

function family() {
  const ua = String(globalThis.navigator?.userAgent || "");
  if (/Edg\//u.test(ua)) return "edge";
  if (/Chrome\//u.test(ua)) return "chrome";
  return "chromium";
}

async function profileInstanceId() {
  const stored = await chrome.storage.local.get(PROFILE_KEY);
  let value = String(stored?.[PROFILE_KEY] || "");
  if (!/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iu.test(value)) {
    value = crypto.randomUUID();
    await chrome.storage.local.set({ [PROFILE_KEY]: value });
  }
  return value;
}

function safeTab(tab) {
  if (!tab || !Number.isInteger(Number(tab.id))) return null;
  return {
    id: Number(tab.id), index: Number(tab.index || 0), windowId: Number(tab.windowId),
    openerTabId: Number.isInteger(Number(tab.openerTabId)) ? Number(tab.openerTabId) : undefined,
    url: String(tab.url || ""), title: String(tab.title || ""), active: Boolean(tab.active), pinned: Boolean(tab.pinned),
  };
}

function debuggable(tab) {
  const url = String(tab?.url || "");
  return !NON_DEBUGGABLE.some((prefix) => url.startsWith(prefix));
}

async function addToGroup(tabId) {
  try {
    if (groupId === null) {
      groupId = await chrome.tabs.group({ tabIds: [tabId] });
      await chrome.tabGroups.update(groupId, { title: GROUP_TITLE, color: GROUP_COLOR });
    } else {
      await chrome.tabs.group({ groupId, tabIds: [tabId] });
    }
  } catch { /* ownership still rests on exact tab id, not grouping success */ }
}

async function own(tab) {
  const normalized = safeTab(tab);
  if (!normalized || !debuggable(normalized)) throw new Error("browser_tab_not_debuggable");
  ownedTabs.add(normalized.id);
  await addToGroup(normalized.id);
  return normalized;
}

function browserOrigin(url) {
  try {
    const parsed = new URL(String(url || ""));
    if (!["http:", "https:"].includes(parsed.protocol) || parsed.username || parsed.password) return "";
    return parsed.origin;
  } catch { return ""; }
}

async function grantExistingTabFromNativeChromeClick(info, clickedTab) {
  if (info?.menuItemId !== MANUAL_MENU_ID) return;
  // This is a Chrome-generated native context-menu selection, not RPC input.
  const id = Number(clickedTab?.id);
  if (!Number.isSafeInteger(id) || id <= 0) return;
  const live = safeTab(await chrome.tabs.get(id));
  if (!live || live.id !== id || live.windowId !== Number(clickedTab.windowId)
      || browserOrigin(live.url) !== browserOrigin(clickedTab.url)
      || !browserOrigin(live.url) || !debuggable(live)) return;
  manualExistingTabConsents.set(id, {
    origin: browserOrigin(live.url), windowId: live.windowId,
    expiresAt: Date.now() + 60_000,
  });
}

function isVisibleToBridge(tab) {
  const t = safeTab(tab);
  if (!t) return false;
  const grant = manualExistingTabConsents.get(t.id);
  if (ownedTabs.has(t.id)) {
    const scope = approvedExistingTabScopes.get(t.id);
    return !scope || (scope.windowId === t.windowId && scope.origin === browserOrigin(t.url));
  }
  return Boolean(grant && grant.expiresAt >= Date.now()
    && grant.windowId === t.windowId && grant.origin === browserOrigin(t.url));
}

function revokeExistingTab(id) {
  const tabId = Number(id);
  manualExistingTabConsents.delete(tabId);
  if (!approvedExistingTabScopes.has(tabId)) return;
  approvedExistingTabScopes.delete(tabId);
  ownedTabs.delete(tabId);
  attachedTabs.delete(tabId);
  knownChildSessionsByTab.delete(tabId);
  void chrome.debugger.detach({tabId}).catch(() => {});
}

async function assertOwnedTabScope(id) {
  const tabId = Number(id);
  if (!ownedTabs.has(tabId)) throw new Error("browser_tab_not_owned");
  const grant = approvedExistingTabScopes.get(tabId);
  if (!grant) return;
  let tab;
  try { tab = safeTab(await chrome.tabs.get(tabId)); }
  catch { revokeExistingTab(tabId); throw new Error("browser_existing_tab_scope_changed"); }
  if (!tab || tab.windowId !== grant.windowId || browserOrigin(tab.url) !== grant.origin) {
    revokeExistingTab(tabId);
    throw new Error("browser_existing_tab_scope_changed");
  }
}

// Shared authorization boundary for both Playwright bridge and resident Local
// Agent actions. Only the Chrome context-menu listener creates these grants.
export async function consumeRpBrowserExistingTabConsent(tab) {
  const normalized = safeTab(tab);
  const id = normalized?.id;
  const grant = manualExistingTabConsents.get(id);
  manualExistingTabConsents.delete(id); // one-time, including denial
  if (!normalized || !grant || grant.expiresAt < Date.now()
      || grant.windowId !== normalized.windowId
      || grant.origin !== browserOrigin(normalized.url))
    throw new Error("browser_existing_tab_consent_required");
  // Resident adoption and Playwright bind must share an ephemeral scope,
  // rather than relying on a durable self-asserted Chrome storage record.
  approvedExistingTabScopes.set(id, {origin:grant.origin,windowId:grant.windowId});
  return {
    tabId: id, origin: grant.origin, windowId: grant.windowId,
    grantedAt: Date.now(), source: "chrome_native_context_menu",
  };
}

export function rpBrowserExistingTabScopeActive(tabId, consent={}) {
  const id=Number(tabId);
  const scope=approvedExistingTabScopes.get(id);
  return Number.isSafeInteger(id) && id>0 && !!scope &&
    consent?.source==="chrome_native_context_menu" &&
    scope.origin===consent.origin && scope.windowId===Number(consent.windowId);
}

async function requireExistingTabConsent(tab) {
  const normalized = safeTab(tab);
  const id = normalized?.id;
  if (ownedTabs.has(id)) { await assertOwnedTabScope(id); return; }
  const grant = await consumeRpBrowserExistingTabConsent(normalized);
  approvedExistingTabScopes.set(id, { origin: grant.origin, windowId: grant.windowId });
}

function strictWindowId(value) {
  const n = Number(value);
  if (!Number.isSafeInteger(n) || n <= 0) throw new Error("browser_window_id_invalid");
  return n;
}

async function assertVisibleWindow(windowId) {
  const id = strictWindowId(windowId);
  const tabs = await chrome.tabs.query({ windowId: id });
  if (!tabs.some(isVisibleToBridge)) throw new Error("browser_window_not_owned");
  return id;
}

function safeWindow(window, visibleTabs, populate = false) {
  const id = Number(window?.id);
  if (!Number.isSafeInteger(id) || !visibleTabs.length) return null;
  const result = {
    id, type: String(window.type || "normal"),
    state: String(window.state || "normal"),
    focused: Boolean(window.focused),
    alwaysOnTop: Boolean(window.alwaysOnTop),
  };
  for (const key of ["left", "top", "width", "height"]) {
    if (Number.isFinite(window[key])) result[key] = Number(window[key]);
  }
  if (populate) result.tabs = visibleTabs.map(safeTab).filter(Boolean);
  return result;
}

async function permittedWindows(requestedOptions = {}) {
  const options = requestedOptions && typeof requestedOptions === "object" && !Array.isArray(requestedOptions) ? requestedOptions : {};
  // Never forward caller-supplied filters or populate to privileged Chrome.
  const [windows, tabs] = await Promise.all([
    chrome.windows.getAll({populate:false}), chrome.tabs.query({}),
  ]);
  const included = tabs.filter(tab => debuggable(tab) && isVisibleToBridge(tab));
  return windows.map(window => safeWindow(window, included.filter(tab => Number(tab.windowId) === Number(window.id)),
    options.populate === true)).filter(Boolean);
}

async function exactBind(request, assertConnection) {
  const mode = String(request.mode || "").toLowerCase();
  let tab = null;
  if (mode === "tab_id") {
    const id = Number(request.tab_id);
    if (!Number.isInteger(id) || id <= 0) throw new Error("browser_tab_id_required");
    tab = await chrome.tabs.get(id);
    if (request.window_id !== undefined && Number(tab.windowId) !== strictWindowId(request.window_id)) throw new Error("browser_window_binding_mismatch");
  } else if (mode === "active" || mode === "selected") {
    const query = { active: true, currentWindow: request.window_id === undefined };
    if (request.window_id !== undefined) query.windowId = strictWindowId(request.window_id);
    const rows = await chrome.tabs.query(query);
    if (rows.length !== 1) throw new Error("browser_active_tab_binding_ambiguous");
    tab = rows[0];
  } else if (mode === "new") {
    const options = { url: request.url || "about:blank", active: request.active !== false,
      ...(request.window_id !== undefined ? { windowId: await assertVisibleWindow(request.window_id) } : {}) };
    const verdict = authorizeBridgeTabCreation(options);
    if (!verdict.ok) throw new Error(String(verdict.code));
    assertConnection();
    tab = await chrome.tabs.create(options);
  } else {
    throw new Error("deterministic_tab_binding_required");
  }
  assertConnection();
  if (mode !== "new") await requireExistingTabConsent(tab);
  assertConnection();
  return await own(tab);
}

function revokeBridgeOwnership() {
  // No consent or attached CDP session survives an untrusted transport epoch.
  for (const tabId of attachedTabs) {
    try { void chrome.debugger.detach({tabId}).catch(() => {}); } catch {}
  }
  attachedTabs.clear(); ownedTabs.clear(); knownChildSessionsByTab.clear();
  manualExistingTabConsents.clear(); approvedExistingTabScopes.clear();
}

function sendEvent(method, params) {
  if (!state.connected || ws?.readyState !== WebSocket.OPEN) return;
  const socket = ws;
  try { socket.send(JSON.stringify({ method, params })); }
  catch {
    // Never let a failed telemetry event crash the resident worker. The
    // browser action may already have happened: do not replay it.
    if (ws !== socket) return;
    state.lastError = "browser_bridge_event_send_failed";
    state.connected = false;
    revokeBridgeOwnership();
    try { socket.close(1011, "bridge_send_failed"); } catch {}
    scheduleReconnect();
  }
}

async function invokeCommand(method, params = [], assertConnection = () => {}) {
  assertConnection();
  if (method === "rpsuite.listTabs") {
    const tabs = (await chrome.tabs.query({})).filter(tab => debuggable(tab) && isVisibleToBridge(tab)).map(safeTab).filter(Boolean);
    return { tabs };
  }
  if (method === "rpsuite.bind") return { tab: await exactBind(params?.[0] || {}, assertConnection) };
  // RP Local Agent uses this resident lane for ordinary exact browser actions
  // (including page enumeration) when official Playwright offload is not
  // explicitly requested. Keep one execution plane by forwarding the exact
  // structured action into service-worker.js rather than creating a second
  // queue or attempting to reinterpret it inside the bridge transport.
  if (method === "rpsuite.executeAction") {
    const payload = params?.[0] && typeof params[0] === "object" ? params[0] : {};
    const handler = globalThis.__RPSUITE_EXECUTE_ACTION__;
    if (typeof handler !== "function") throw new Error("rpsuite_execute_action_unavailable");
    return await handler(payload);
  }
  if (!ALLOWED_COMMANDS.has(method)) throw new Error(`unknown_browser_bridge_method:${method}`);
  if (method === "chrome.debugger.attach") {
    const target = params?.[0] || {}; const tabId = Number(target.tabId);
    await assertOwnedTabScope(tabId);
    assertConnection();
    if (attachingTabs.has(tabId)) throw new Error("browser_tab_attach_in_progress");
    attachingTabs.add(tabId);
    try {
      await chrome.debugger.attach({ tabId }, String(params?.[1] || "1.3"));
      try { assertConnection(); }
      catch (error) {
        await chrome.debugger.detach({ tabId }).catch(() => {});
        throw error;
      }
      attachedTabs.add(tabId);
      knownChildSessionsByTab.set(tabId, new Set());
      return {};
    } finally { attachingTabs.delete(tabId); }
  }
  if (method === "chrome.debugger.detach") {
    const tabId = Number(params?.[0]?.tabId);
    await assertOwnedTabScope(tabId);
    assertConnection();
    await chrome.debugger.detach({ tabId }).catch(() => {}); attachedTabs.delete(tabId); knownChildSessionsByTab.delete(tabId); return {};
  }
  if (method === "chrome.debugger.sendCommand") {
    const target = params?.[0] || {}; const tabId = Number(target.tabId);
    const candidate = String(params?.[1] || "");
    const payload = params?.[2] === undefined ? {} : params[2];
    const sessionId = String(target.sessionId || "");
    if (ownedTabs.has(tabId)) await assertOwnedTabScope(tabId);
    assertConnection();
    const existingScope = approvedExistingTabScopes.get(tabId);
    if (existingScope && candidate === "Page.navigate"
        && browserOrigin(payload?.url) !== existingScope.origin)
      throw new Error("browser_existing_tab_origin_navigation_denied");
    const decision = authorizeBridgeCdpCommand(candidate, payload, {
      ownedTab: ownedTabs.has(tabId), attachedTab: attachedTabs.has(tabId),
      manualExistingTab: Boolean(existingScope),
      sessionId, knownChildSessionIds: [...(knownChildSessionsByTab.get(tabId) || [])],
    });
    if (!decision.ok) throw new Error(String(decision.code));
    const debuggee = { tabId, ...(sessionId ? { sessionId } : {}) };
    return await chrome.debugger.sendCommand(debuggee, candidate, payload);
  }
  if (method === "chrome.tabs.query") {
    const query = params?.[0] && typeof params[0] === "object" ? { ...params[0] } : {};
    const tabs = await chrome.tabs.query(query);
    return tabs.filter(tab => debuggable(tab) && isVisibleToBridge(tab)).map(safeTab).filter(Boolean);
  }
  if (method === "chrome.tabs.get") {
    const tab = await chrome.tabs.get(Number(params?.[0]));
    if (!isVisibleToBridge(tab)) throw new Error("browser_tab_not_visible");
    return safeTab(tab);
  }
  if (method === "chrome.tabs.update") {
    const tabId = Number(params?.[0]);
    await assertOwnedTabScope(tabId);
    assertConnection();
    const requested = params?.[1] && typeof params[1] === "object" ? params[1] : {};
    // Keep navigation on the verified Playwright/CDP lane. The compatibility
    // bridge only permits tab chrome-state updates required by upstream page
    // selection/focus semantics.
    const safe = {};
    for (const key of ["active", "highlighted", "pinned", "muted"]) if (requested[key] !== undefined) safe[key] = requested[key];
    const tab = await chrome.tabs.update(tabId, safe);
    return safeTab(tab);
  }
  if (method === "chrome.windows.get" || method === "chrome.windows.getCurrent" || method === "chrome.windows.getAll") {
    const all = await permittedWindows(method === "chrome.windows.get" ? params?.[1] : params?.[0]);
    if (method === "chrome.windows.getAll") return all;
    if (method === "chrome.windows.get") {
      const id = strictWindowId(params?.[0]);
      const found = all.find(w => w.id === id);
      if (!found) throw new Error("browser_window_not_owned");
      return found;
    }
    // Prefer the real current window but never return unowned tabs.
    const actual = await chrome.windows.getCurrent({populate:false});
    const found = all.find(w => w.id === Number(actual.id));
    if (!found) throw new Error("browser_window_not_owned");
    return found;
  }
  if (method === "chrome.tabs.create") {
    const options = params?.[0] ?? {};
    const verdict = authorizeBridgeTabCreation(options);
    if (!verdict.ok) throw new Error(String(verdict.code));
    if (options.windowId !== undefined) await assertVisibleWindow(options.windowId);
    assertConnection();
    const tab = await chrome.tabs.create(options);
    assertConnection();
    return await own(tab);
  }
  if (method === "chrome.tabs.remove") {
    const ids = Array.isArray(params?.[0]) ? params[0].map(Number) : [Number(params?.[0])];
    if (!ids.length || ids.some((id) => !ownedTabs.has(id))) throw new Error("browser_tab_not_owned");
    for (const id of ids) await assertOwnedTabScope(id);
    assertConnection();
    await chrome.tabs.remove(ids); ids.forEach((id) => { ownedTabs.delete(id); attachedTabs.delete(id); knownChildSessionsByTab.delete(id); }); return {};
  }
  throw new Error(`unsupported_browser_bridge_method:${method}`);
}

async function onWsMessage(message, socket, epoch) {
  if (!Number.isSafeInteger(message?.id) || message.id <= 0) return;
  const assertConnection = () => {
    if (!state.connected || ws !== socket || state.connectionEpoch !== epoch || socket.readyState !== WebSocket.OPEN)
      throw new Error("browser_bridge_connection_changed");
  };
  const response = { id: message.id };
  try { response.result = await invokeCommand(String(message.method || ""), Array.isArray(message.params) ? message.params : [], assertConnection); }
  catch (error) { response.error = String(error?.message || error || "bridge_command_failed"); }
  // An operation may finish after disconnect. Its result belongs only to the
  // original channel; never deliver it under a reused RPC id on a new socket.
  if (ws === socket && state.connectionEpoch === epoch && socket.readyState === WebSocket.OPEN) {
    try { socket.send(JSON.stringify(response)); }
    catch {
      // The action may already be committed. Close transport; caller must
      // independently read back before retrying a mutation.
      state.lastError = "browser_bridge_result_send_failed_outcome_unverified";
      state.connected = false;
      revokeBridgeOwnership();
      try { socket.close(1011, "receipt_send_failed"); } catch {}
      scheduleReconnect();
    }
  }
}

function installEventForwarders() {
  chrome.debugger.onEvent.addListener((source, method, params) => {
    const tabId = Number(source?.tabId);
    if (!attachedTabs.has(tabId)) return;
    const delta = bridgeChildSessionEvent(method, params || {});
    if (delta?.add) {
      const known = knownChildSessionsByTab.get(tabId) || new Set();
      known.add(delta.add); knownChildSessionsByTab.set(tabId, known);
    }
    if (delta?.remove) knownChildSessionsByTab.get(tabId)?.delete(delta.remove);
    sendEvent("chrome.debugger.onEvent", [source, method, params || {}]);
  });
  chrome.debugger.onDetach.addListener((source, reason) => {
    const tabId = Number(source?.tabId);
    if (!attachedTabs.has(tabId)) return;
    attachedTabs.delete(tabId); knownChildSessionsByTab.delete(tabId); sendEvent("chrome.debugger.onDetach", [source, String(reason || "")]);
  });
  chrome.tabs.onCreated.addListener((tab) => {
    // openerTabId alone is not RpSuite authorization. Never auto-claim popups.
    // Extension-created tabs are owned by explicit create/bind operations.
  });
  chrome.tabs.onUpdated.addListener((tabId, changeInfo, tab) => {
    if (changeInfo?.url) {
      manualExistingTabConsents.delete(Number(tabId));
      const grant = approvedExistingTabScopes.get(Number(tabId));
      if (grant && browserOrigin(changeInfo.url) !== grant.origin) {
        revokeExistingTab(tabId); return;
      }
    }
    if (!ownedTabs.has(Number(tabId))) return;
    sendEvent("chrome.tabs.onUpdated", [Number(tabId), changeInfo || {}, safeTab(tab)]);
  });
  chrome.tabs.onActivated.addListener((activeInfo) => {
    if (!ownedTabs.has(Number(activeInfo?.tabId))) return;
    sendEvent("chrome.tabs.onActivated", [activeInfo]);
  });
  chrome.tabs.onRemoved.addListener((tabId, removeInfo) => {
    manualExistingTabConsents.delete(Number(tabId));
    approvedExistingTabScopes.delete(Number(tabId));
    if (!ownedTabs.has(tabId)) return;
    ownedTabs.delete(tabId); attachedTabs.delete(tabId); knownChildSessionsByTab.delete(tabId); sendEvent("chrome.tabs.onRemoved", [tabId, removeInfo]);
  });
}

async function storeIdentity(identity) {
  const local = identity?.local_core;
  if (local?.api_base && local?.device_key && local?.device_id) {
    const origin = new URL(local.api_base).origin;
    await chrome.storage.local.set({ [LOCAL_CONFIG_KEY]: {
      hostType: "local_core", siteUrl: origin, localPort: Number(new URL(origin).port || 18887), apiBase: String(local.api_base).replace(/\/$/u, ""),
      deviceKey: String(local.device_key), deviceId: String(local.device_id), sessionToken: String(local.session_token || ""),
      sessionExpiresAt: Number(local.session_expires_at || 0) * 1000, signedRequestsRequired: true, pairedAt: Date.now(), authExpired: false,
      lastAuthError: null, executorProtocolVersion: "3.1.0", negotiatedExecutorProtocol: String(local.protocol_version || "3.1.0"),
      suiteVersion: "3.1.0", serverCapabilities: local.server_capabilities || { localAgent: true, browserBridge: true, signedRequests: true },
      nativeMessaging: local.native_messaging || { available: true, host_name: NATIVE_HOST },
    }});
  }
  const wp = identity?.wordpress;
  if (wp?.delegated && wp?.api_base && wp?.device_key && wp?.device_id) {
    // A delegated identity returned by the paired Local Agent is authoritative.
    // This path is also used to rotate a revoked/expired browser_executor, so it
    // must replace stale local credentials instead of preserving them.
    const origin = new URL(wp.api_base).origin;
    await chrome.storage.local.set({ [WP_CONFIG_KEY]: {
      hostType: "wordpress", siteUrl: String(wp.site_url || origin).replace(/\/$/u, ""), canonicalUrl: String(wp.canonical_url || ""), apiBase: String(wp.api_base).replace(/\/$/u, ""),
      deviceKey: String(wp.device_key), deviceId: String(wp.device_id), pairedAt: Date.now(), authExpired: false, lastAuthError: null,
      executorProtocolVersion: "3.1.0", negotiatedExecutorProtocol: String(wp.browser_executor_protocol || wp.protocol_version || "3.1.0"), suiteVersion: "3.1.0",
      rootIdentity: String(wp.root_identity || "wordpress_url_plus_pairing_via_paired_local_agent"),
    }});
  }

}

function nativeRequest(payload, timeoutMs = 30_000) {
  return new Promise((resolve, reject) => {
    if (!nativePort) {
      try {
        const port = chrome.runtime.connectNative(NATIVE_HOST); nativePort = port;
        // A Port object is transport allocation, not a completed handshake.
        state.nativeConnected = false;
        port.onDisconnect.addListener(() => {
          if (nativePort !== port) return;
          state.nativeConnected = false; nativePort = null;
          const currentSocket = ws;
          if (currentSocket) {
            // The async websocket close event may run after the next heartbeat.
            state.connected = false;
            state.handshake = "disconnected";
            currentSocket.close(1000, "native_disconnected");
          }
        });
      } catch (error) { nativePort = null; reject(error); return; }
    }
    const port = nativePort;
    let finished = false;
    const finish = (error, message) => {
      if (finished) return; finished = true;
      clearTimeout(timer); port.onMessage.removeListener(onMessage); port.onDisconnect.removeListener(onDisconnect);
      if (error) reject(error); else resolve(message);
    };
    const onMessage = message => finish(null, message);
    const onDisconnect = () => finish(new Error("native_bootstrap_disconnected: " + String(chrome.runtime.lastError?.message || "no_runtime_last_error")));
    const timer = setTimeout(() => { finish(new Error("native_bootstrap_timeout")); if (nativePort === port) { nativePort = null; state.nativeConnected = false; try { port.disconnect(); } catch {} } }, timeoutMs);
    port.onMessage.addListener(onMessage); port.onDisconnect.addListener(onDisconnect);
    try { port.postMessage(payload); } catch (error) { finish(error); }
  });
}

async function bootstrap() {
  const pid = await profileInstanceId();
  const wp = (await chrome.storage.local.get(WP_CONFIG_KEY))?.[WP_CONFIG_KEY] || null;
  state.nativeConnected = false;
  const message = await nativeRequest({ type: "bootstrap", hello_ack_version: HELLO_ACK_VERSION, extension_id: chrome.runtime.id, profile_instance_id: pid, browser_family: family(), wordpress_device_id: String(wp?.deviceId || ""), wordpress_auth_expired: Boolean(wp?.authExpired) });
  if (!message?.ok || !message?.extension_ws_url) throw new Error(String(message?.code || message?.message || "native_bootstrap_failed"));
  if (message.protocol_version !== PROTOCOL_VERSION) throw new Error("browser_bridge_protocol_mismatch");
  if (message.hello_ack_version !== undefined && message.hello_ack_version !== HELLO_ACK_VERSION)
    throw new Error("browser_bridge_hello_ack_version_unsupported");
  const sessionId = String(message.browser_session_id || "");
  const endpoint = new URL(message.extension_ws_url);
  if (!["ws:", "wss:"].includes(endpoint.protocol) || !["127.0.0.1", "localhost", "[::1]"].includes(endpoint.hostname) || endpoint.username || endpoint.password) throw new Error("browser_bridge_loopback_required");
  if (!/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(sessionId) ||
      endpoint.pathname !== "/browser-bridge/extension/" + sessionId ||
      endpoint.searchParams.getAll("token").length !== 1 || !endpoint.searchParams.get("token")) {
    throw new Error("browser_bridge_session_endpoint_mismatch");
  }
  await storeIdentity(message.identity || {});
  state.nativeConnected = true;
  state.wordpressPaired = Boolean(message.identity?.wordpress_paired);
  state.wordpressError = String(message.identity?.wordpress_bootstrap_error?.detail || "");
  state.profileInstanceId = pid; state.browserSessionId = sessionId; state.family = String(message.browser_family || family());
  return { endpoint, expectsAck: message.hello_ack_version === HELLO_ACK_VERSION };
}

async function connectDataPlane() {
  const lifecycleEpoch = bridgeLifecycleEpoch;
  const previousSessionId = state.browserSessionId;
  const { endpoint, expectsAck } = await bootstrap();
  if (lifecycleEpoch !== bridgeLifecycleEpoch || !await hasBrowserWindows()) throw new Error("browser_windows_closed");
  if (previousSessionId && state.browserSessionId !== previousSessionId) {
    // Compatibility attachments never transfer to an unrelated native session.
    for (const tabId of attachedTabs) await chrome.debugger.detach({tabId}).catch(() => {});
    attachedTabs.clear(); ownedTabs.clear(); knownChildSessionsByTab.clear();
    approvedExistingTabScopes.clear(); manualExistingTabConsents.clear();
  }
  if (ws) { try { ws.close(1000, "reconnect"); } catch {} }
  await new Promise((resolve, reject) => {
    const epoch = crypto.randomUUID();
    const socket = new WebSocket(endpoint.href); ws = socket; state.connectionEpoch = epoch;
    state.connected = false;
    state.socketConnected = false;
    state.handshake = "connecting";
    const hello = {
      extension_id: chrome.runtime.id, profile_instance_id: state.profileInstanceId,
      browser_family: state.family, protocol_version: PROTOCOL_VERSION,
      extension_version: chrome.runtime.getManifest().version,
      worker_instance_id: WORKER_INSTANCE_ID,
      ...(expectsAck ? {hello_ack_version: HELLO_ACK_VERSION, connection_epoch: epoch} : {}),
    };
    const isCurrent = () => ws === socket && state.connectionEpoch === epoch;
    const fail = (code) => {
      clearTimeout(timer);
      reject(new Error(code));
      try { socket.close(1000, code); } catch {}
    };
    const timer = setTimeout(() => fail(state.socketConnected ? "browser_bridge_hello_ack_timeout" : "browser_bridge_ws_timeout"), 10_000);
    const ready = () => {
      clearTimeout(timer);
      if (reconnectTimer) { clearTimeout(reconnectTimer); reconnectTimer = null; }
      reconnectAttempt = 0;
      state.connected = true;
      state.handshake = expectsAck ? "confirmed" : "legacy_unconfirmed";
      state.connectedAt = Date.now();
      state.lastError = "";
      resolve();
    };
    socket.onopen = () => {
      if (!isCurrent()) return fail("browser_bridge_superseded");
      state.socketConnected = true;
      state.handshake = expectsAck ? "awaiting_confirmation" : "connecting";
      try { socket.send(JSON.stringify({ method: "rpsuite.hello", params: hello })); }
      catch { return fail("browser_bridge_hello_send_failed"); }
      if (!expectsAck) ready();
    };
    socket.onmessage = (event) => {
      if (!isCurrent() || socket.readyState !== WebSocket.OPEN) return;
      let message;
      try { message = JSON.parse(String(event.data || "")); } catch { return; }
      if (state.connected) { void onWsMessage(message, socket, epoch); return; }
      if (!expectsAck || message?.method !== "rpsuite.hello_ack") return;
      const ack = message.params;
      if (ack?.hello_ack_version !== HELLO_ACK_VERSION || ack.protocol_version !== PROTOCOL_VERSION
          || ack.browser_session_id !== state.browserSessionId || ack.profile_instance_id !== hello.profile_instance_id
          || ack.extension_id !== hello.extension_id || ack.connection_epoch !== epoch)
        return fail("browser_bridge_hello_ack_mismatch");
      ready();
    };
    socket.onerror = () => { if (ws === socket) state.lastError = "browser_bridge_ws_error"; };
    socket.onclose = () => {
      clearTimeout(timer);
      reject(new Error("browser_bridge_disconnected"));
      if (!isCurrent()) return;
      ws = null; state.connected = false; state.socketConnected = false; state.handshake = "disconnected";
      revokeBridgeOwnership();
      scheduleReconnect();
    };
  });
}

function scheduleReconnect() {
  if (!browserWindowsOpen || reconnectTimer) return;
  const delay = Math.min(30_000, 500 * (2 ** Math.min(reconnectAttempt++, 6)));
  reconnectTimer = setTimeout(() => { reconnectTimer = null; void ensureRpBrowserBridge("reconnect"); }, delay);
}

export async function hasBrowserWindows() {
  const windows = await chrome.windows.getAll({ populate: false });
  browserWindowsOpen = windows.some(window => ["normal", "popup"].includes(String(window.type || "")));
  return browserWindowsOpen;
}

export function disconnectRpBrowserBridge(reason = "browser_windows_closed") {
  ++bridgeLifecycleEpoch;
  browserWindowsOpen = false;
  if (reconnectTimer) clearTimeout(reconnectTimer);
  reconnectTimer = null;
  const socket = ws; ws = null;
  const port = nativePort; nativePort = null;
  state.connected = false; state.socketConnected = false; state.handshake = "disconnected";
  state.nativeConnected = false; state.lastError = reason; state.connectionEpoch = "";
  revokeBridgeOwnership();
  try { socket?.close(1000, reason); } catch {}
  try { port?.disconnect(); } catch {}
}

export async function ensureRpBrowserBridge(reason = "startup") {
  if (connectingPromise) return connectingPromise;
  connectingPromise = (async () => {
    try {
      if (!await hasBrowserWindows()) { disconnectRpBrowserBridge(); return { ok: false, skipped: "browser_windows_closed", reason, ...state }; }
      if (ws?.readyState === WebSocket.OPEN && state.connected) return { ok: true, reason, ...state };
      await connectDataPlane(); return { ok: true, reason, ...state };
    } catch (error) {
      state.connected = false; state.lastError = String(error?.message || error || "bridge_start_failed");
      scheduleReconnect(); return { ok: false, reason, ...state };
    }
  })().finally(() => { connectingPromise = null; });
  return connectingPromise;
}

chrome.windows?.onRemoved?.addListener(() => {
  void hasBrowserWindows().then(open => { if (!open) disconnectRpBrowserBridge(); }).catch(() => disconnectRpBrowserBridge("browser_window_inventory_failed"));
});
chrome.windows?.onCreated?.addListener(() => { void ensureRpBrowserBridge("browser_window_opened"); });

export function rpBrowserBridgeStatus() { return { ...state, workerInstanceId: WORKER_INSTANCE_ID, ownedTabIds: [...ownedTabs].sort((a,b) => a-b), attachedTabIds: [...attachedTabs].sort((a,b) => a-b), protocolVersion: PROTOCOL_VERSION, nativeHost: NATIVE_HOST }; }

// Only a tab explicitly created by the privileged bridge can be mirrored as
// agent-created. Existing tabs approved via the native menu are NEVER
// promoted to this provenance class by a provider's claimed tab ID.
export function rpBridgeCreatedTabScope(tabId) {
  const id = Number(tabId);
  return Number.isSafeInteger(id) && id > 0 &&
    ownedTabs.has(id) && !approvedExistingTabScopes.has(id);
}

// Only Chrome's native context-menu click can grant an existing tab.
chrome.runtime?.onInstalled?.addListener?.(() => {
  chrome.contextMenus.create({
    id: MANUAL_MENU_ID, title: "RpSuite: autorizza questa scheda (60 secondi)",
    contexts: ["page"],
  });
});
chrome.contextMenus?.onClicked?.addListener?.((info, tab) => {
  if (info?.menuItemId !== MANUAL_MENU_ID) return;
  void grantExistingTabFromNativeChromeClick(info, tab).catch(() => {});
});

installEventForwarders();
