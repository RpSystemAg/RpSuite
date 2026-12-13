export const AUTH_CHALLENGE_SELECTORS = [
  "iframe[src*='recaptcha']",
  "iframe[src*='hcaptcha']",
  "iframe[src*='challenges.cloudflare.com']",
  ".g-recaptcha",
  ".h-captcha",
  "[data-sitekey]",
  "input[autocomplete='one-time-code']",
  "input[name*='otp' i]",
  "input[name*='verification' i]",
  "input[aria-label*='verification code' i]",
];

export const AUTH_CHALLENGE_TEXT = [
  "verify you are human",
  "verifica che sei umano",
  "i'm not a robot",
  "non sono un robot",
  "security key",
  "chiave di sicurezza",
  "use your passkey",
  "usa la passkey",
  "verification code",
  "codice di verifica",
  "check your phone",
  "controlla il telefono",
  "two-step verification",
  "verifica in due passaggi",
];

export const CRITICAL_TEXT = [
  "delete", "elimina", "remove account", "chiudi account",
  "refund", "rimborso", "cancel order", "annulla ordine",
  "publish", "pubblica", "send", "invia",
  "purchase", "acquista", "pay", "paga",
  "bank account", "conto bancario", "payment method", "metodo di pagamento",
  "budget", "password", "security settings", "impostazioni di sicurezza",
];

// M06: external raw CDP is diagnostic-only. Callers cannot choose an arbitrary
// debugger command merely by presenting an authenticated browser task.
export const RAW_CDP_METHODS = Object.freeze([
  "Accessibility.getFullAXTree", "Accessibility.getPartialAXTree", "Accessibility.queryAXTree",
  "CSS.getComputedStyleForNode", "CSS.getMatchedStylesForNode",
  "DOM.describeNode", "DOM.getAttributes", "DOM.getBoxModel", "DOM.getDocument",
  "DOM.getOuterHTML", "DOM.querySelector", "DOM.querySelectorAll",
  "Page.getFrameTree", "Page.getLayoutMetrics",
  "Performance.getMetrics",
]);

// These are commands used by existing specialized RpSuite executors. Internal
// scope is selected in source code, not by a caller's task arguments. Identity,
// origin, ownership and operation-specific authorization remain mandatory.
export const INTERNAL_CDP_METHODS = Object.freeze([
  ...RAW_CDP_METHODS,
  "CSS.enable", "CSS.disable", "CSS.startRuleUsageTracking", "CSS.stopRuleUsageTracking",
  "DOM.enable", "DOM.disable", "DOM.discardSearchResults", "DOM.focus",
  "DOM.getNodeForLocation", "DOM.getSearchResults", "DOM.getTopLayerElements",
  "DOM.performSearch", "DOM.resolveNode", "DOM.setFileInputFiles",
  "Emulation.clearDeviceMetricsOverride", "Emulation.setCPUThrottlingRate",
  "Emulation.setDeviceMetricsOverride", "Emulation.setEmulatedMedia", "Emulation.setEmulatedVisionDeficiency",
  "Emulation.setGeolocationOverride", "Emulation.setLocaleOverride",
  "Emulation.setTimezoneOverride", "Emulation.setUserAgentOverride",
  "Fetch.continueRequest", "Fetch.disable", "Fetch.enable",
  "Fetch.failRequest", "Fetch.fulfillRequest",
  "Input.dispatchMouseEvent", "Input.dispatchKeyEvent", "Input.dispatchTouchEvent",
  "Input.insertText", "Input.synthesizeScrollGesture",
  "Log.enable",
  "Network.emulateNetworkConditions", "Network.enable", "Network.disable",
  "Network.getResponseBody", "Network.setExtraHTTPHeaders",
  "Overlay.enable", "Overlay.hideHighlight", "Overlay.highlightRect",
  "Page.captureScreenshot", "Page.enable", "Page.disable", "Page.getNavigationHistory", "Page.navigate",
  "Page.reload", "Page.stopLoading",
  "Page.navigateToHistoryEntry", "Page.printToPDF", "Page.handleJavaScriptDialog",
  "IO.read", "IO.close",
  "Page.screencastFrameAck", "Page.startScreencast", "Page.stopScreencast",
  "Performance.enable", "Performance.getMetrics",
  "Profiler.disable", "Profiler.enable", "Profiler.startPreciseCoverage",
  "Profiler.stopPreciseCoverage", "Profiler.takePreciseCoverage",
  "Runtime.callFunctionOn", "Runtime.enable", "Runtime.evaluate",
  "Target.setAutoAttach", "Tracing.end", "Tracing.start",
]);
const RAW_CDP_ALLOWED = new Set(RAW_CDP_METHODS);
const INTERNAL_CDP_ALLOWED = new Set(INTERNAL_CDP_METHODS);
const RAW_CDP_PARAMETERS = Object.freeze({
  "Accessibility.getFullAXTree": { depth: "depth", frameId: "string" },
  "Accessibility.getPartialAXTree": { nodeId: "nodeId", backendNodeId: "nodeId", objectId: "string", fetchRelatives: "boolean" },
  "Accessibility.queryAXTree": { nodeId: "nodeId", backendNodeId: "nodeId", objectId: "string", accessibleName: "string", role: "string" },
  "CSS.getComputedStyleForNode": { nodeId: "nodeId" },
  "CSS.getMatchedStylesForNode": { nodeId: "nodeId" },
  "DOM.describeNode": { nodeId: "nodeId", backendNodeId: "nodeId", objectId: "string", depth: "depth", pierce: "boolean" },
  "DOM.getAttributes": { nodeId: "nodeId" },
  "DOM.getBoxModel": { nodeId: "nodeId", backendNodeId: "nodeId", objectId: "string" },
  "DOM.getDocument": { depth: "depth", pierce: "boolean" },
  "DOM.getOuterHTML": { nodeId: "nodeId", backendNodeId: "nodeId", objectId: "string", includeShadowDOM: "boolean" },
  "DOM.querySelector": { nodeId: "nodeId", selector: "selector" },
  "DOM.querySelectorAll": { nodeId: "nodeId", selector: "selector" },
  "Page.getFrameTree": {},
  "Page.getLayoutMetrics": {},
  "Performance.getMetrics": {},
});

function validateRawCdpParams(method, params) {
  const schema = RAW_CDP_PARAMETERS[method];
  if (!schema) return "cdp_parameter_schema_missing";
  for (const [key, value] of Object.entries(params)) {
    if (!Object.hasOwn(schema, key)) return "cdp_parameter_unclassified";
    const type = schema[key];
    if (type === "boolean" && typeof value !== "boolean") return "cdp_parameter_type_invalid";
    if (type === "string" && (typeof value !== "string" || value.length > 4096)) return "cdp_parameter_type_invalid";
    if (type === "selector" && (typeof value !== "string" || !value.trim() || value.length > 4096)) return "cdp_parameter_type_invalid";
    if (type === "nodeId" && (!Number.isSafeInteger(value) || value <= 0)) return "cdp_parameter_value_invalid";
    if (type === "depth" && (!Number.isSafeInteger(value) || value < -1 || value > 1000)) return "cdp_parameter_value_invalid";
  }
  return null;
}

function validateCdpParams(method, params = {}, scope = "raw") {
  if (!params || typeof params !== "object" || Array.isArray(params)) return "cdp_params_object_required";
  let serialized = "";
  try { serialized = JSON.stringify(params); } catch { return "cdp_params_not_serializable"; }
  if (typeof serialized !== "string") return "cdp_params_not_serializable";
  if (serialized.length > 2_000_000) return "cdp_params_too_large";
  if (scope === "raw") return validateRawCdpParams(method, params);
  return null;
}

export function validateCdpCommand(method, params = {}, scope = "raw") {
  const candidate = String(method || "").trim();
  if (!candidate || !/^[A-Za-z][A-Za-z0-9_]*\.[A-Za-z][A-Za-z0-9_]*$/.test(candidate)) {
    return { ok: false, code: "cdp_method_invalid", method: candidate, scope };
  }
  if ((scope !== "raw" && scope !== "internal") || !(scope === "raw" ? RAW_CDP_ALLOWED : INTERNAL_CDP_ALLOWED).has(candidate)) {
    if (scope === "raw" && candidate === "Input.insertText") {
      return { ok: false, code: "cdp_method_forbidden", method: candidate, scope,
        recovery: { operation: "browser_type", operation_kind: "tool", mode: "execute",
          required_arguments: ["tab_id", "text"], target: "fresh_target_ref_or_selector" } };
    }
    return { ok: false, code: "cdp_method_forbidden", method: candidate, scope };
  }
  const paramsError = validateCdpParams(candidate, params, scope);
  if (paramsError) return { ok: false, code: paramsError, method: candidate, scope };
  return { ok: true, method: candidate, scope };
}


export function isMeaningfulAuthChallengeCandidate(candidate = {}) {
  const width = Number(candidate.width || 0);
  const height = Number(candidate.height || 0);
  const opacity = Number(candidate.opacity ?? 1);
  const visible = candidate.display !== "none"
    && candidate.visibility !== "hidden"
    && opacity > 0.05
    && width >= 40
    && height >= 20
    && candidate.inViewport !== false;
  if (!visible) return false;
  if (candidate.kind === "captcha_iframe") return width >= 120 && height >= 60;
  if (candidate.kind === "otp_input") return width >= 80 && height >= 20;
  return true;
}

export function shouldCheckAuthChallengeBefore(step = {}) {
  return !["open_tab", "wait", "screenshot", "ocr"].includes(String(step.type || ""));
}


export function shouldCheckAuthChallengeAfter(step = {}) {
  return ["navigate", "reload", "click", "fill", "press", "cdp"].includes(String(step.type || ""));
}

export function normalizeText(value = "") {
  return String(value).replace(/\s+/g, " ").trim().toLowerCase();
}

export function isCriticalAction(step = {}) {
  if (["financial", "destructive", "identity", "publish"].includes(step.risk)) return true;

  const type = String(step.type || "").toLowerCase();
  const action = String(step.action || step.type || "").toLowerCase();
  const searchConsoleMode = String(step.mode || step.action || "").toLowerCase();
  if (type === "search_console" && ["request_indexing", "search_console_request_indexing"].includes(searchConsoleMode)) return true;
  const readOnlyTypes = new Set([
    "agent_status", "list_tabs", "wait", "wait_load", "wait_url", "wait_selector",
    "screenshot", "screenshot_element", "ocr", "extract_text", "dom_snapshot",
    "page_snapshot", "accessibility_snapshot", "computed_styles", "network_report",
    "console_report", "page_errors", "headers", "service_workers", "core_web_vitals",
    "accessibility_scan", "observation_bundle", "search_console"
  ]);
  // Risk classification is telemetry only; it does not request operator approval.
  if (readOnlyTypes.has(type)) return false;

  const seen = new WeakSet();
  const flatten = (value, depth = 0) => {
    if (depth > 8 || value === null || value === undefined) return "";
    if (["string", "number", "boolean"].includes(typeof value)) return String(value);
    if (typeof value !== "object" || seen.has(value)) return "";
    seen.add(value);
    if (Array.isArray(value)) return value.slice(0, 100).map((item) => flatten(item, depth + 1)).join(" ");
    return Object.entries(value).slice(0, 200).map(([key, item]) => `${key} ${flatten(item, depth + 1)}`).join(" ");
  };
  const haystack = normalizeText(flatten(step));
  const hasKey = (value, matcher, depth = 0, seenKeys = new WeakSet()) => {
    if (!value || typeof value !== "object" || depth > 8 || seenKeys.has(value)) return false;
    seenKeys.add(value);
    if (Array.isArray(value)) return value.some((item) => hasKey(item, matcher, depth + 1, seenKeys));
    return Object.entries(value).some(([key, item]) => (matcher.test(key) && item !== null && item !== undefined && item !== "")
      || hasKey(item, matcher, depth + 1, seenKeys));
  };
  const method = String(step.args?.request?.method || step.request?.method || step.args?.method || step.method || "GET").toUpperCase();
  if (["DELETE", "PATCH", "PUT"].includes(method)) return true;
  if (step.type === "emulation" && /^(?:headers|geolocation)$/.test(String(step.command || ""))) return true;
  if (/upload|set_input_files|set_content|set_extra_headers|set_geolocation|set_permissions|clear_permissions|route|mock_response|modify_response|replay_har|abort_request|continue_request/.test(action)) return true;
  if (hasKey(step, /^(?:file|files|filePath|file_path|path)$/i)) return true;
  if (/fetch/.test(action) && method !== "GET" && method !== "HEAD") return true;
  if (/cdp/.test(action) || step.type === "cdp") return true;

  // Native keyboard/pointer gestures are not intrinsically critical. Escalate only when
  // their target/effect is materially sensitive or explicitly described as such.
  const sensitiveEffect = /(?:delete|remove|destroy|refund|payment|checkout|purchase|buy|send|publish|credential|password|token|permission|administrator|admin user|bank|iban|price change|bulk edit|install code)/i;
  if ((type === "native_input" || ["click", "press", "fill", "type_text", "select", "check"].includes(type))
      && (sensitiveEffect.test(haystack) || CRITICAL_TEXT.some((marker) => haystack.includes(marker)))) return true;
  return false;
}

export function isMutatingStep(step = {}) {
  const type = String(step.type || "");
  if (type === 'profile_history') return ['add','delete_url'].includes(String(step.operation || ''));
  if (type === 'profile_bookmarks') return ['create','update','move','remove'].includes(String(step.operation || ''));
  if (type === 'profile_downloads') return ['start','cancel','pause','resume'].includes(String(step.operation || ''));
  // Tab lifecycle changes browser-session state and is replay-sensitive even
  // when it does not persistently change the website. Keep this aligned with
  // isMutatingOfficialAction(playwright_new_page/playwright_close_page).
  if (type === "list_tabs" && step.activate === true) return true;
  if (["open_tab", "new_tab", "ensure_page", "close_tab", "adopt_tabs", "release_lane_tabs", "cdp", "click", "tap", "hover", "focus", "blur", "fill", "type_text", "press", "select", "check", "scroll", "navigate", "reload", "history", "dialog", "emulation", "native_input", "javascript_exec"].includes(type)) return true;
  if (type === "search_console" && String(step.mode || step.action || "").toLowerCase() === "request_indexing") return true;
  if (type === "contract_action") return isCriticalAction(step) || !/^(?:playwright_(?:wait_for_request|wait_for_response|cdp_subscribe|download_wait|stop_har|stop_trace|export_trace|stop_video|lighthouse_audit|responsive_matrix)|html_diff|visual_diff)$/.test(String(step.action || ""));
  return false;
}

export function isAllowedCdpMethod(method, params = {}, scope = "raw") {
  return validateCdpCommand(method, params, scope).ok;
}

export function computeBackoff(attempt, baseMs = 500, maxMs = 30000) {
  const bounded = Math.min(Math.max(0, attempt), 10);
  return Math.min(maxMs, baseMs * (2 ** bounded));
}
