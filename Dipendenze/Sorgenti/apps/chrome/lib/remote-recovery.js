export const REMOTE_RECOVERY_POLICY_VERSION = "2.0.0";
export const REMOTE_MAX_STEP_ATTEMPTS = 3;
export const REMOTE_MAX_FRESH_RESTARTS = 1;
// Only operations whose repetition cannot duplicate an application mutation are
// generically retryable. Mutating input is retried only when the failure is
// positively known to be pre-dispatch/pre-effect. We never retry a mutation after delivery may have occurred.
// Relative scrolling is not idempotent: replay can overscroll the target.
// Retry it only after an explicit pre-dispatch proof, not on generic failure.
const RETRY_SAFE_TYPES = new Set(["wait_selector", "wait_url", "wait_load", "accessibility_snapshot", "find_elements", "page_snapshot", "dom_snapshot", "extract_text", "computed_styles", "network_report", "console_report"]);
const PRE_DISPATCH_CODES = [
  "pointer_event_invalid",
  "pointer_sequence_required",
  "pointer_sequence_too_long",
  "keyboard_event_invalid",
  "keyboard_sequence_required",
  "keyboard_sequence_too_long",
  "keyboard_key_required",
  "native_input_mode_invalid",
];
// These failures are emitted by ownership/binding assertions before page input
// or application mutation is dispatched. They are therefore safe to retry even
// when the requested step itself is mutating. Treating safety by error phase,
// rather than by the eventual action type, lets a lost provisional claim recover
// without making click/fill/upload generally retryable.
const PRE_EFFECT_OWNERSHIP_CODES = [
  "technical_tab_not_controlled",
  "controlled_tab_missing",
  "tab_ownership_missing",
  "tab_ownership_nonce_mismatch",
  "tab_lane_mismatch",
  "tab_affinity_mismatch",
  "element_not_found",
  "target_tab_missing",
  "explicit_tab_not_owned",
];

function isRecord(value) {
  return Boolean(value) && typeof value === "object" && !Array.isArray(value);
}

function stepType(step) {
  return isRecord(step) && typeof step.type === "string" ? step.type : "";
}

function authoritativeErrorCode(error = {}) {
  // Human-readable messages can contain content from an untrusted page. A
  // substring in message text must never prove pre-dispatch safety for replay.
  return isRecord(error) && typeof error.code === "string" ? error.code.trim().toLowerCase() : "";
}

function normalizedRestartCount(value) {
  const candidate = typeof value === "string" && /^(0|[1-9]\d*)$/.test(value)
    ? Number(value)
    : value;
  return Number.isSafeInteger(candidate) && candidate >= 0 ? candidate : null;
}

export function isPreDispatchInputError(error = {}) {
  const code = authoritativeErrorCode(error);
  return PRE_DISPATCH_CODES.includes(code);
}

export function isPreEffectOwnershipError(error = {}) {
  const code = authoritativeErrorCode(error);
  return PRE_EFFECT_OWNERSHIP_CODES.includes(code);
}

export function isDebuggerSessionBusy(error) {
  const code = authoritativeErrorCode(error);
  return code === "cdp_target_busy_unowned" || code === "cdp_session_busy";
}

export function isRetrySafeFailure(step = {}, error = {}) {
  // Neither polling nor restarting this task can grant debugger ownership.
  if (isDebuggerSessionBusy(error)) return false;
  const type = stepType(step);
  // Explicit uncertainty or observed dispatch always overrides retry hints.
  for (const receipt of [error, error?.details]) {
    if (receipt?.do_not_repeat_mutation === true || receipt?.do_not_replay === true || receipt?.readback_required_before_retry === true || receipt?.executed === true || receipt?.mutated === true) return false;
  }
  if (isPreEffectOwnershipError(error)) return true;
  if (error?.details?.preDispatch === true || error?.preDispatch === true) return true;
  // STEP_NO_PROGRESS is a reason string, not proof that an input wasn't
  // delivered. Only the explicit preDispatch contract above permits retry.
  if (type === "native_input" && isPreDispatchInputError(error)) return true;
  if (RETRY_SAFE_TYPES.has(type)) return true;
  return false;
}

export function freshRestartCount(state = {}) {
  if (!isRecord(state)) return REMOTE_MAX_FRESH_RESTARTS;
  const checkpointPresent = state.checkpoint !== undefined && state.checkpoint !== null;
  if (checkpointPresent) {
    if (!isRecord(state.checkpoint) || !Object.prototype.hasOwnProperty.call(state.checkpoint, "fresh_restart_count")) {
      return REMOTE_MAX_FRESH_RESTARTS;
    }
    return normalizedRestartCount(state.checkpoint.fresh_restart_count) ?? REMOTE_MAX_FRESH_RESTARTS;
  }
  return normalizedRestartCount(state.freshRestartCount ?? 0) ?? REMOTE_MAX_FRESH_RESTARTS;
}

export function canFreshRestart(state = {}, step = {}, error = {}, attempts = 0) {
  if (!Number.isSafeInteger(attempts) || attempts !== REMOTE_MAX_STEP_ATTEMPTS) return false;
  if (!isRetrySafeFailure(step, error)) return false;
  if (freshRestartCount(state) >= REMOTE_MAX_FRESH_RESTARTS) return false;
  // A full restart from step zero is only automatic when no prior server
  // checkpoint exists. This prevents replaying an already-completed mutation.
  if (!isRecord(state)) return false;
  if (state.stepIndex !== undefined && state.stepIndex !== 0) return false;
  if (state.checkpoint !== undefined && state.checkpoint !== null) {
    if (!isRecord(state.checkpoint)) return false;
    if (!Number.isSafeInteger(state.checkpoint.last_completed_step) || state.checkpoint.last_completed_step !== -1) return false;
  }
  return true;
}
