import { normalizeResponsiveMatrixViewports } from "./responsive-contract.js";
// RpSuite Browser Bridge — Playwright Core execution policy.
//
// The RP Local Agent embeds Playwright Python/Core and speaks the verified
// Playwright Extension protocol-v2 compatibility surface. No npx/MCP config is
// required. This module only selects the execution lane; Durable Objective
// Supervisor remains authoritative for retries/recovery/mutation safety.

const OFFICIAL_STEP_TYPES = Object.freeze({
  playwright_goto: new Set(["navigate", "goto", "navigation"]),
  playwright_go_back: new Set(["history"]),
  playwright_go_forward: new Set(["history"]),
  playwright_reload: new Set(["reload"]),
  playwright_new_page: new Set(["new_tab", "open_tab", "ensure_page"]),
  playwright_close_page: new Set(["close_tab"]),
  playwright_click: new Set(["click"]),
  playwright_double_click: new Set(["click"]),
  playwright_hover: new Set(["hover"]),
  playwright_focus: new Set(["focus"]),
  playwright_blur: new Set(["blur"]),
  playwright_fill: new Set(["fill"]),
  playwright_type: new Set(["type_text"]),
  playwright_press: new Set(["press"]),
  playwright_select_option: new Set(["select"]),
  playwright_check: new Set(["check"]),
  playwright_uncheck: new Set(["check"]),
  playwright_content: new Set(["extract_text"]),
  playwright_scroll: new Set(["scroll"]),
  playwright_set_viewport: new Set(["emulation"]),
  playwright_keyboard_sequence: new Set(["native_input"]),
  playwright_pointer_sequence: new Set(["native_input"]),
  playwright_screenshot_page: new Set(["screenshot"]),
  playwright_screenshot_element: new Set(["screenshot_element"]),
  playwright_locator_snapshot: new Set(["observation_bundle", "page_snapshot"]),
  playwright_accessibility_snapshot: new Set(["accessibility_snapshot"]),
  playwright_dom_snapshot: new Set(["dom_snapshot"]),
  playwright_evaluate: new Set(["javascript_exec"]),
  playwright_network_idle_report: new Set(["network_report"]),
  playwright_console_report: new Set(["console_report"]),
  playwright_wait_for_selector: new Set(["wait_selector"]),
  playwright_wait_for_url: new Set(["wait_url"]),
  playwright_wait_for_load_state: new Set(["wait_load"]),
  playwright_drag_and_drop: new Set(["contract_action"]),
  playwright_upload_file: new Set(["contract_action"]),
  playwright_set_input_files: new Set(["contract_action"]),
  // Dialog settlement and PDF capture remain resident-specialized. They are not
  // advertised as official candidates until BrowserProvider implements equivalent
  // event-time dialog semantics / PDF semantics over the existing-profile bridge.
  playwright_find_elements: new Set(["find_elements"]),
  playwright_list_pages: new Set(["list_tabs"]),
});

const MUTATING = new Set([
  "playwright_goto", "playwright_go_back", "playwright_go_forward", "playwright_reload",
  "playwright_new_page", "playwright_close_page", "playwright_click", "playwright_double_click", "playwright_hover", "playwright_focus", "playwright_blur",
  "playwright_fill", "playwright_type", "playwright_press",
  "playwright_select_option", "playwright_check", "playwright_uncheck", "playwright_scroll", "playwright_drag_and_drop",
  "playwright_upload_file", "playwright_set_input_files", "playwright_set_viewport", "playwright_keyboard_sequence", "playwright_pointer_sequence",
  "playwright_evaluate",
]);

const SAFE_PAGE_SCHEMES = new Set(["http:", "https:"]);
const PLAYWRIGHT_READINESS_ALIASES = new Map([
  ["interactive", "domcontentloaded"], ["dom_content_loaded", "domcontentloaded"],
  ["complete", "load"], ["network_idle", "networkidle"],
]);

export function isOfficialPlaywrightCandidate(action = "") {
  return Object.prototype.hasOwnProperty.call(OFFICIAL_STEP_TYPES, String(action || ""));
}

export function officialStepMatches(action = "", stepType = "") {
  return Boolean(OFFICIAL_STEP_TYPES[String(action || "")]?.has(String(stepType || "")));
}


export function officialActionForStep(taskAction = "", step = {}) {
  const requested = String(taskAction || "");
  const type = String(step?.type || "");
  if (isOfficialPlaywrightCandidate(requested) && officialStepMatches(requested, type)) return requested;
  if (["ensure_page", "open_tab"].includes(type)) return "playwright_new_page";
  if (type === "navigate") return "playwright_goto";
  if (type === "close_tab") return "playwright_close_page";
  if (type === "list_tabs") return "playwright_list_pages";
  if (type === "reload") return "playwright_reload";
  if (type === "history") return String(step?.direction || "back").toLowerCase() === "forward" ? "playwright_go_forward" : "playwright_go_back";
  if (type === "click") return Number(step?.clickCount || step?.click_count || 1) === 2 ? "playwright_double_click" : "playwright_click";
  if (type === "hover") return "playwright_hover";
  if (type === "focus") return "playwright_focus";
  if (type === "blur") return "playwright_blur";
  if (type === "fill") return "playwright_fill";
  if (type === "type_text") return "playwright_type";
  if (type === "press") return "playwright_press";
  if (type === "select") return "playwright_select_option";
  if (type === "check") return step?.checked === false ? "playwright_uncheck" : "playwright_check";
  if (type === "extract_text") return "playwright_content";
  if (type === "scroll") return "playwright_scroll";
  if (type === "emulation" && String(step?.command || "") === "viewport") return "playwright_set_viewport";
  if (type === "native_input") {
    const mode = String(step?.mode || "");
    if (mode === "keyboard_sequence") return "playwright_keyboard_sequence";
    if (mode === "pointer_sequence") return "playwright_pointer_sequence";
  }
  if (type === "javascript_exec") return "playwright_evaluate";
  if (["page_snapshot", "observation_bundle"].includes(type)) return "playwright_locator_snapshot";
  if (type === "accessibility_snapshot") return "playwright_accessibility_snapshot";
  if (type === "dom_snapshot") return "playwright_dom_snapshot";
  if (type === "network_report") return "playwright_network_idle_report";
  if (type === "console_report") return "playwright_console_report";
  if (type === "wait_selector") return "playwright_wait_for_selector";
  if (type === "wait_url") return "playwright_wait_for_url";
  if (type === "wait_load") return "playwright_wait_for_load_state";
  if (type === "find_elements") return "playwright_find_elements";
  if (type === "contract_action" && isOfficialPlaywrightCandidate(String(step?.action || ""))) return String(step.action);
  return null;
}

export function officialArgumentsForStep(taskAction = "", taskArgs = {}, step = {}) {
  const action = officialActionForStep(taskAction, step);
  if (!action) return null;
  const base = taskArgs && typeof taskArgs === "object" && !Array.isArray(taskArgs) ? { ...taskArgs } : {};
  delete base.steps;
  let args = { ...base, ...(step && typeof step === "object" && !Array.isArray(step) ? step : {}) };
  delete args.type;
  if (step?.type === "contract_action" && step?.args && typeof step.args === "object" && !Array.isArray(step.args)) args = { ...base, ...step.args };
  const stepArgs = step?.type === "contract_action" ? step.args || {} : step;
  const timeout = stepArgs.timeout_ms ?? stepArgs.timeoutMs ?? stepArgs.timeout
    ?? base.timeout_ms ?? base.timeoutMs ?? base.timeout;
  if (timeout !== undefined) args.timeout_ms = timeout;
  const readiness = stepArgs.wait_until ?? stepArgs.waitUntil ?? base.wait_until ?? base.waitUntil;
  if (readiness !== undefined) {
    args.wait_until = PLAYWRIGHT_READINESS_ALIASES.get(readiness) ?? readiness;
  }
  if (action === "playwright_set_viewport") {
    const value = step?.value && typeof step.value === "object" && !Array.isArray(step.value) ? step.value : {};
    const viewport = args.viewport && typeof args.viewport === "object" && !Array.isArray(args.viewport) ? args.viewport : {};
    const size = normalizeResponsiveMatrixViewports({ viewport: { ...viewport, ...args, ...value } })[0];
    args = { ...args, width: size.width, height: size.height,
      device_scale_factor: size.deviceScaleFactor, mobile: size.mobile };
  }
  if (action === "playwright_type" && args.text === undefined && step?.value !== undefined) args.text = step.value;
  if (action === "playwright_click" || action === "playwright_double_click") args.click_count = Number(step?.clickCount || step?.click_count || (action === "playwright_double_click" ? 2 : 1));
  if (action === "playwright_new_page" && !args.url) args.url = String(step?.url || "about:blank");
  return args;
}

export function hasExtensionTargetRef(args = {}) {
  if (!args || typeof args !== "object" || Array.isArray(args)) return false;
  return Boolean(String(args.targetRef || args.target_ref || "").trim());
}

export function isMutatingOfficialAction(action = "") {
  return MUTATING.has(String(action || ""));
}

export function normalizeOfficialBinding(tab) {
  if (!tab || typeof tab !== "object" || Array.isArray(tab)) return null;
  const url = String(tab.url || "").trim();
  if (!url) return null;
  let parsed;
  try { parsed = new URL(url); } catch { return null; }
  if (!SAFE_PAGE_SCHEMES.has(parsed.protocol)) return null;
  const rawId = tab.id ?? tab.tabId ?? tab.tab_id;
  const id = Number(rawId);
  if (!Number.isInteger(id) || id <= 0) return null;
  return {
    chrome_tab_id: id,
    url: parsed.href,
    title: String(tab.title || "").slice(0, 1000),
    window_id: Number.isInteger(Number(tab.windowId ?? tab.window_id)) ? Number(tab.windowId ?? tab.window_id) : null,
  };
}

export function classifyOfficialResult(response, { mutating = false } = {}) {
  // A malformed receipt after a mutating POST is not evidence that nothing was
  // dispatched. Fail closed unless the peer explicitly proves pre-dispatch.
  if (!response || typeof response !== "object" || Array.isArray(response)) {
    return mutating ? "terminal_error" : "fallback";
  }
  if (response.readback_required_before_retry === true && response.handled === true && response.operation_id) return "needs_verification";
  if (response.uncertain === true || response.delivery_attempted === true && response.ok !== true) return "terminal_error";
  if (response.ok === true && response.handled === true && response.isError !== true && response.result?.isError !== true) return "success";
  if (mutating) {
    const preDispatch = response.pre_dispatch === true
      || response.preDispatch === true
      || response.dispatch_state === "not_dispatched"
      || response.dispatchState === "not_dispatched";
    return preDispatch && response.handled !== true ? "fallback" : "terminal_error";
  }
  if (response.handled !== true) return "fallback";
  return "terminal_error";
}

export function officialEngineReady(status = {}) {
  // Configuration is not proof of a runnable engine. Preserve the resident
  // attachment until the paired peer advertises actual availability.
  return status.ready === true || status.available === true || status.running === true;
}

export function officialStatusPeerKey(config = {}) {
  return JSON.stringify([config.apiBase || '', config.deviceId || '', config.deviceKey || '', Boolean(config.authExpired)]);
}

export function boundedOfficialTimeoutMs(action = "", requested = 0) {
  const navigation = ["playwright_goto", "playwright_go_back", "playwright_go_forward", "playwright_reload", "playwright_new_page", "playwright_wait_for_url"].includes(String(action || ""));
  const fallback = navigation ? 18_000 : 12_000;
  const numeric = Number(requested || fallback);
  return Math.max(2_000, Math.min(navigation ? 45_000 : 30_000, Number.isFinite(numeric) ? numeric : fallback));
}

export function buildOfficialRequest(action, args = {}, binding = null) {
  if (!isOfficialPlaywrightCandidate(action)) return null;
  if (!args || typeof args !== "object" || Array.isArray(args)) return null;
  const normalizedBinding = binding ? normalizeOfficialBinding(binding) : null;
  if (action === "playwright_list_pages") {
    return { action: String(action), arguments: { ...args }, binding: {} };
  }
  // Creating a new tab is deterministically bound by the bridge itself. It is
  // the only mutating tab-scoped operation that intentionally has no old tab.
  if (action === "playwright_new_page") {
    return { action: String(action), arguments: { ...args }, binding: { mode: "new" } };
  }
  // A navigation without an old tab deterministically creates one through the
  // extension protocol, then Playwright performs the navigation. This avoids
  // resident/CDP page preparation while preserving the natural "go to URL" UX.
  if (action === "playwright_goto" && !normalizedBinding && args.url) {
    return { action: String(action), arguments: { ...args }, binding: { mode: "new" } };
  }
  // Never let any other tab-scoped action run against whichever page happens
  // to be active. Exact Chrome tab identity is mandatory.
  if (!normalizedBinding) return null;
  return {
    action: String(action),
    arguments: { ...args },
    binding: normalizedBinding,
  };
}

export async function executeOfficialCandidate({ action, args = {}, tab = null, localCoreConfig = null, request, meta = {} }) {
  if (!isOfficialPlaywrightCandidate(action)) return { disposition: "fallback", reason: "not_candidate" };
  if (!localCoreConfig?.apiBase || !localCoreConfig?.deviceKey || localCoreConfig?.authExpired) {
    return { disposition: "fallback", reason: "local_core_not_paired" };
  }
  if (typeof request !== "function") return { disposition: "fallback", reason: "transport_unavailable" };
  const body = buildOfficialRequest(action, args, tab);
  if (body && meta && typeof meta === "object") Object.assign(body, meta);
  if (!body) return { disposition: "fallback", reason: "invalid_request" };
  try {
    const response = await request(localCoreConfig, "/playwright/execute", {
      method: "POST",
      timeoutMs: boundedOfficialTimeoutMs(action, args.timeout_ms ?? args.timeout),
      body,
    });
    const mutating = isMutatingOfficialAction(action);
    const disposition = classifyOfficialResult(response, { mutating });
    if (mutating && disposition === "terminal_error"
        && (!response || typeof response !== "object" || Array.isArray(response) || response.handled !== true)) {
      return {
        disposition,
        reason: "official_mutation_receipt_uncertain",
        response: {
          ...(response && typeof response === "object" && !Array.isArray(response) ? response : {}),
          handled: true,
          ok: false,
          uncertain: true,
          do_not_replay: true,
          readback_required_before_retry: true,
        },
      };
    }
    return { disposition, response };
  } catch (error) {
    // Once a mutating POST has been attempted, a network timeout/disconnect is
    // ambiguous: Local Core may already have delivered the command to
    // Playwright. Never replay it through resident CDP. Read-only actions may
    // safely fall back because duplicate observation has no external effect.
    if (isMutatingOfficialAction(action)) {
      return {
        disposition: "terminal_error",
        reason: "official_transport_uncertain_mutation",
        response: { handled: true, ok: false, uncertain: true, error: String(error?.message || error || "official_transport_error") },
        error,
      };
    }
    return {
      disposition: "fallback",
      reason: "official_transport_readonly_fallback",
      error,
    };
  }
}
