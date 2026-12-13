// Resident browser authorization; no native transport or remote command channel.
const manualExistingTabConsents = new Map();
const approvedExistingTabScopes = new Map();
const MANUAL_MENU_ID = "rpsuite-authorize-existing-tab";
const NON_DEBUGGABLE = ["chrome:", "edge:", "devtools:", "chrome-extension:"];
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
export async function hasBrowserWindows() {
  const windows = await chrome.windows.getAll({populate:false});
  return windows.some(window => ["normal","popup"].includes(String(window.type || "")));
}
export function disconnectRpBrowserBridge() { manualExistingTabConsents.clear(); approvedExistingTabScopes.clear(); }
export async function ensureRpBrowserBridge() { return {ok:false, connected:false, lastError:"native_executor_retired"}; }
export function rpBrowserBridgeStatus() { return {connected:false,nativeConnected:false,socketConnected:false,handshake:"retired"}; }
export function rpBridgeCreatedTabScope() { return false; }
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
chrome.tabs.onUpdated.addListener((tabId, changeInfo) => {
  if (!changeInfo?.url) return;
  const id = Number(tabId);
  manualExistingTabConsents.delete(id);
  const scope = approvedExistingTabScopes.get(id);
  if (scope && browserOrigin(changeInfo.url) !== scope.origin) approvedExistingTabScopes.delete(id);
});
chrome.tabs.onRemoved.addListener(tabId => {
  manualExistingTabConsents.delete(Number(tabId));
  approvedExistingTabScopes.delete(Number(tabId));
});
chrome.tabs.onDetached?.addListener(tabId => {
  manualExistingTabConsents.delete(Number(tabId));
  approvedExistingTabScopes.delete(Number(tabId));
});
