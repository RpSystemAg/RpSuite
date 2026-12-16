export const BROWSER_FAILURE_CODES = new Set([
  "DEVICE_OFFLINE",
  "CONTROLLED_TAB_CLOSED",
  "SITEMAP_SNAPSHOT_CHANGED",
  "CDP_SESSION_BUSY",
  "CDP_TARGET_NOT_STABLE",
  "ELEMENT_NOT_FOUND",
  "SEMANTIC_TARGET_STALE",
  "SEMANTIC_TARGET_AMBIGUOUS",
  "GUEST_CONTEXT_BUSY",
  "GUEST_CONTEXT_NOT_OWNED",
  "GUEST_CONTEXT_UNVERIFIED",
  "GUEST_CONTEXT_FOREIGN_TAB",
  "GUEST_ORIGIN_MISMATCH",
  "GUEST_INCOGNITO_PERMISSION_REQUIRED",
  "TAB_NOT_CONTROLLED",
  "ORIGIN_MISMATCH",
  "VISUAL_FOREGROUND_BLOCKED",
  "VISUAL_STRICT_BLOCKED",
  "NAVIGATION_FAILED",
  "AUTH_CHALLENGE",
  "GSC_PROPERTY_ACCESS_DENIED",
  "NETWORK_TIMEOUT",
  "STEP_TIMEOUT",
  "PAGE_RUNTIME_ERROR",
  "SCREENSHOT_FAILED",
  "INPUT_FAILED",
  "VERIFICATION_FAILED",
  "QUEUE_TIMEOUT",
  "EXTENSION_RESTARTED",
]);

const EXACT = new Map([
  ["device_offline", "DEVICE_OFFLINE"],
  ["cdp_target_busy_unowned", "CDP_SESSION_BUSY"],
  ["controlled_tab_closed", "CONTROLLED_TAB_CLOSED"],
  ["tab_not_controlled", "TAB_NOT_CONTROLLED"],
  ["technical_tab_not_controlled", "TAB_NOT_CONTROLLED"],
  ["explicit_tab_not_owned", "TAB_NOT_CONTROLLED"],
  ["controlled_tab_missing", "TAB_NOT_CONTROLLED"],
  ["target_tab_missing", "TAB_NOT_CONTROLLED"],
  ["target_origin_mismatch", "ORIGIN_MISMATCH"],
  ["target_origin_not_allowed", "ORIGIN_MISMATCH"],
  ["browser_foreground_guard_blocked", "VISUAL_FOREGROUND_BLOCKED"],
  ["visual_foreground_blocked", "VISUAL_FOREGROUND_BLOCKED"],
  ["VISUAL_STRICT_BLOCKED", "VISUAL_STRICT_BLOCKED"],
  ["navigation_failed", "NAVIGATION_FAILED"],
  ["navigation_effect_unverified", "NAVIGATION_FAILED"],
  ["agent_tab_navigation_not_committed", "NAVIGATION_FAILED"],
  ["external_auth_challenge", "AUTH_CHALLENGE"],
  ["network_timeout", "NETWORK_TIMEOUT"],
  ["page_runtime_error", "PAGE_RUNTIME_ERROR"],
  ["screenshot_failed", "SCREENSHOT_FAILED"],
  ["SCREENSHOT_TIMEOUT", "SCREENSHOT_FAILED"],
  ["native_input_failed", "INPUT_FAILED"],
  ["verification_failed", "VERIFICATION_FAILED"],
  ["queue_timeout", "QUEUE_TIMEOUT"],
  ["EXTENSION_RESTARTED", "EXTENSION_RESTARTED"],
  ["HOST_PERMISSION_REQUIRED", "VISUAL_FOREGROUND_BLOCKED"],
  ["CDP_TIMEOUT", "NETWORK_TIMEOUT"],
  ["API_TIMEOUT", "NETWORK_TIMEOUT"],
  ["API_BODY_TIMEOUT", "NETWORK_TIMEOUT"],
  ["SITEMAP_FETCH_TIMEOUT", "NETWORK_TIMEOUT"],
  ["AGENT_TAB_NAVIGATION_TIMEOUT", "NETWORK_TIMEOUT"],
  ["CHROME_API_TIMEOUT", "NETWORK_TIMEOUT"],
  ["STEP_EXECUTION_TIMEOUT", "STEP_TIMEOUT"],
  ["OPERATION_TIMEOUT", "STEP_TIMEOUT"],
]);

const TIMEOUT_STAGES = new Map([
  ["api_timeout", "gateway_headers"],
  ["api_body_timeout", "gateway_body"],
  ["cdp_timeout", "debugger_command"],
  ["agent_tab_navigation_timeout", "navigation"],
  ["chrome_api_timeout", "browser_api"],
  ["sitemap_fetch_timeout", "sitemap_fetch"],
]);

const TARGET_PRECONDITIONS = new Set(["CONTROLLED_TAB_CLOSED", "TAB_NOT_CONTROLLED", "SITEMAP_SNAPSHOT_CHANGED",
  "CDP_SESSION_BUSY", "CDP_TARGET_NOT_STABLE", "ELEMENT_NOT_FOUND", "SEMANTIC_TARGET_STALE", "SEMANTIC_TARGET_AMBIGUOUS",
  "GUEST_CONTEXT_BUSY", "GUEST_CONTEXT_NOT_OWNED", "GUEST_CONTEXT_UNVERIFIED", "GUEST_CONTEXT_FOREIGN_TAB", "GUEST_ORIGIN_MISMATCH"]);

function failureSemantics(originalCode, canonicalCode, details = {}, message = "") {
  if (canonicalCode === "GSC_PROPERTY_ACCESS_DENIED") {
    return { failureClass: "permission_failure", httpStatus: 403, retryable: false, userActionRequired: true };
  }
  const raw = String(originalCode || "runtime_error");
  const lower = raw.toLowerCase();
  const text = String(message || "").toLowerCase();
  if (TARGET_PRECONDITIONS.has(canonicalCode)) {
    return { failureClass: "precondition_failure", httpStatus: 409, retryable: false, userActionRequired: canonicalCode === "CDP_SESSION_BUSY" };
  }
  if (lower === "host_permission_required" || /permission|forbidden|not_allowed/.test(lower) || /permission/.test(text)) {
    return { failureClass: "permission_failure", httpStatus: 403, retryable: Boolean(details?.retryable), userActionRequired: true };
  }
  if (/(_required|_invalid|_missing|_too_large|invalid_|missing_)/.test(lower) && !/tab_.*missing|controlled_tab_missing|target_tab_missing/.test(lower)) {
    return { failureClass: "schema_or_semantic_failure", httpStatus: 400, retryable: false, userActionRequired: false };
  }
  if (/auth|credential|login|challenge/.test(lower) || canonicalCode === "AUTH_CHALLENGE") {
    return { failureClass: "authentication_failure", httpStatus: 401, retryable: false, userActionRequired: true };
  }
  if (canonicalCode === "ORIGIN_MISMATCH" || canonicalCode === "VISUAL_FOREGROUND_BLOCKED" || canonicalCode === "VISUAL_STRICT_BLOCKED") {
    return { failureClass: "precondition_failure", httpStatus: 409, retryable: canonicalCode === "VISUAL_FOREGROUND_BLOCKED", userActionRequired: true };
  }
  if (canonicalCode === "VERIFICATION_FAILED") {
    return { failureClass: "executor_no_effect", httpStatus: 409, retryable: false, userActionRequired: false };
  }
  if (canonicalCode === "NAVIGATION_FAILED" && details.do_not_repeat_mutation === true) {
    return { failureClass: "executor_no_effect", httpStatus: 409, retryable: false, userActionRequired: false };
  }
  if (canonicalCode === "STEP_TIMEOUT" || canonicalCode === "NETWORK_TIMEOUT") {
    const retryable = details.do_not_repeat_mutation !== true && (details.retrySafe === true || details.preDispatch === true);
    return { failureClass: "provider_timeout", httpStatus: 504, retryable, userActionRequired: false };
  }
  if (canonicalCode === "QUEUE_TIMEOUT") {
    return { failureClass: "provider_timeout", httpStatus: 504, retryable: true, userActionRequired: false };
  }
  if (canonicalCode === "DEVICE_OFFLINE" || canonicalCode === "EXTENSION_RESTARTED") {
    return { failureClass: "provider_unavailable", httpStatus: 503, retryable: true, userActionRequired: canonicalCode === "DEVICE_OFFLINE" };
  }
  if (canonicalCode === "INPUT_FAILED") {
    // A partially dispatched sequence can already have changed the page.
    const retryable = details.do_not_repeat_mutation !== true && details.preDispatch === true
      && details.executed !== true && details.mutated !== true;
    return { failureClass: "provider_failure", httpStatus: 502, retryable, userActionRequired: false };
  }
  if (canonicalCode === "NAVIGATION_FAILED" || canonicalCode === "SCREENSHOT_FAILED") {
    return { failureClass: "provider_failure", httpStatus: 502, retryable: true, userActionRequired: false };
  }
  return { failureClass: "provider_failure", httpStatus: 500, retryable: false, userActionRequired: false };
}

export function normalizeBrowserFailure(error = {}) {
  const originalCode = String(error?.legacyCode || error?.code || "runtime_error");
  const upperCode = String(error?.code || "").toUpperCase();
  let code = BROWSER_FAILURE_CODES.has(upperCode) ? upperCode : (EXACT.get(originalCode) || "");
  const message = String(error?.message || error || "");
  if (!code) {
    if (/screenshot|capturevisible|capture screenshot/i.test(message)) code = "SCREENSHOT_FAILED";
    else if (/origin|origine/i.test(message)) code = "ORIGIN_MISMATCH";
    else if (/tab.+not.+control|scheda.+non.+registrata/i.test(message)) code = "TAB_NOT_CONTROLLED";
    else if (/network|timeout|timed out/i.test(message)) code = "NETWORK_TIMEOUT";
    else if (/input|mouse|keyboard|pointer|wheel/i.test(message)) code = "INPUT_FAILED";
    else if (/navigation|navigate|navigaz/i.test(message)) code = "NAVIGATION_FAILED";
    else code = "PAGE_RUNTIME_ERROR";
  }
  const semantics = failureSemantics(originalCode, code, error?.details || {}, message);
  const rawPolicyDenial = originalCode === "cdp_method_forbidden" && error?.details?.scope === "raw";
  const timeoutStage = code === "NETWORK_TIMEOUT" ? TIMEOUT_STAGES.get(originalCode.toLowerCase()) || "unknown" : null;
  const replayRestricted = TARGET_PRECONDITIONS.has(code) || ["NETWORK_TIMEOUT", "STEP_TIMEOUT", "INPUT_FAILED"].includes(code)
    || (code === "NAVIGATION_FAILED" && error?.details?.do_not_repeat_mutation === true);
  return {
    ...error,
    code,
    legacyCode: originalCode === code || originalCode === "runtime_error" ? (error?.legacyCode || null) : originalCode,
    failureClass: error?.failureClass || semantics.failureClass,
    httpStatus: Number(error?.httpStatus || semantics.httpStatus),
    retryable: !rawPolicyDenial && (replayRestricted ? semantics.retryable && error?.retryable !== false
      : (typeof error?.retryable === "boolean" ? error.retryable : semantics.retryable)),
    userActionRequired: code === "CDP_SESSION_BUSY" || (typeof error?.userActionRequired === "boolean" ? error.userActionRequired : semantics.userActionRequired),
    ...(timeoutStage ? { timeoutStage } : {}),
  };
}
