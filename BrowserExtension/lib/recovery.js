let attemptSequence = 0;

function nextAttemptNonce() {
  attemptSequence = attemptSequence >= Number.MAX_SAFE_INTEGER ? 1 : attemptSequence + 1;
  try {
    const words = new Uint32Array(2);
    crypto.getRandomValues(words);
    return `${words[0].toString(16).padStart(8, "0")}${words[1].toString(16).padStart(8, "0")}:${attemptSequence}`;
  } catch {
    return `seq:${attemptSequence}`;
  }
}

function normalizedTabId(value) {
  if (typeof value === "string" && !value.trim()) return null;
  const numeric = Number(value);
  return Number.isSafeInteger(numeric) ? numeric : null;
}

function sameTabId(left, right) {
  const normalizedLeft = normalizedTabId(left);
  const normalizedRight = normalizedTabId(right);
  return normalizedLeft !== null && normalizedRight !== null && normalizedLeft === normalizedRight;
}

export function interruptionReason(event, activeTask, details = {}) {
  if (!activeTask?.taskId) return null;
  if (event === "tab_removed") {
    return sameTabId(details.tabId, activeTask.tabId) ? "tab_closed" : null;
  }
  if (event === "debugger_detached") {
    if (activeTask.intentionalDetach === true) return null;
    return sameTabId(details.tabId, activeTask.tabId)
      ? `debugger_detached:${details.reason || "unknown"}`
      : null;
  }
  if (event === "service_worker_restart") return "recover_from_checkpoint";
  if (event === "lease_expired") return "preserve";
  return null;
}

function canonicalValue(value, stack = new WeakSet(), inArray = false) {
  if (value === undefined) return inArray ? null : undefined;
  if (value === null || typeof value === "boolean" || typeof value === "string") return value;
  if (typeof value === "number") {
    if (!Number.isFinite(value)) throw new Error("step_canonicalization_non_finite_number");
    return value;
  }
  if (typeof value !== "object") throw new Error(`step_canonicalization_unsupported_type:${typeof value}`);
  if (stack.has(value)) throw new Error("step_canonicalization_cycle");
  const isArray = Array.isArray(value);
  const prototype = Object.getPrototypeOf(value);
  if (!isArray && prototype !== Object.prototype && prototype !== null) throw new Error("step_canonicalization_unsupported_object");
  stack.add(value);
  try {
    if (isArray) return value.map((item) => canonicalValue(item, stack, true));
    return Object.fromEntries(Object.keys(value).sort().filter((key) => value[key] !== undefined).map((key) => [key, canonicalValue(value[key], stack, false)]));
  } finally {
    stack.delete(value);
  }
}

export function canonicalStep(step = {}) {
  return JSON.stringify(canonicalValue(step));
}

export async function digestStep(step = {}) {
  const bytes = new TextEncoder().encode(canonicalStep(step));
  const digest = await crypto.subtle.digest("SHA-256", bytes);
  return [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, "0")).join("");
}

export function beginInFlightState(state = {}, step = {}, stepIndex = 0, digest = "", mutating = false) {
  const now = Date.now();
  return {
    ...state,
    phase: "in_flight",
    stepIndex: Number(stepIndex),
    inFlight: {
      stepIndex: Number(stepIndex),
      digest: String(digest || ""),
      type: String(step.type || ""),
      action: String(step.action || ""),
      mutating: Boolean(mutating),
      attemptId: `${String(state.taskId || "task")}:${Number(stepIndex)}:${now}:${nextAttemptNonce()}`,
      startedAt: now,
    },
  };
}

export function markCommittingState(state = {}, resultDigest = "") {
  return {
    ...state,
    phase: "committing",
    inFlight: state.inFlight ? { ...state.inFlight, resultDigest: String(resultDigest || ""), completedAt: Date.now() } : null,
  };
}

export function clearInFlightState(state = {}) {
  return { ...state, phase: "ready", inFlight: null };
}

export function recoveryDisposition(state = {}) {
  if (!state?.taskId) return { action: "none" };
  if (state.phase === "cancel_requested" || state.phase === "cancelled") return { action: "preserve_cancel" };
  if (state.phase === "lease_lost") return { action: "lease_lost" };
  if (["in_flight", "committing"].includes(state.phase)) {
    const inFlight = state.inFlight;
    const valid = Boolean(
      inFlight
      && typeof inFlight === "object"
      && Number.isSafeInteger(Number(inFlight.stepIndex))
      && Number(inFlight.stepIndex) >= 0
      && typeof inFlight.digest === "string"
      && inFlight.digest.length > 0
      && typeof inFlight.type === "string"
      && inFlight.type.length > 0
      && typeof inFlight.mutating === "boolean"
      && typeof inFlight.attemptId === "string"
      && inFlight.attemptId.length > 0
      && Number.isFinite(Number(inFlight.startedAt))
      && Number(inFlight.startedAt) > 0
    );
    // RpSuite 2.0.0 IDEMPOTENT RECOVERY: after a transport/runtime interruption, avoid duplicate replay when a durable mutation receipt is uncertain; this is recovery bookkeeping, not an approval gate.
    if (!valid || inFlight.mutating === true || state.phase === "committing") {
      return { action: "uncertain_side_effect", reason: "uncertain_side_effect_after_restart" };
    }
    return { action: "resume_readonly" };
  }
  return { action: "resume" };
}


// A task read is not proof of lease ownership. The resident gateway stores a
// hash, so identity is checked here and possession is proved by a subsequent
// authenticated require_unexpired heartbeat. Legacy issuers still echo the
// lease token and must continue to match it exactly.
export function crawlLeaseIdentityMatches(state, task, deviceId = null) {
  if (!state?.taskId || !state.jobUuid || !state.leaseToken ||
      task?.task_uuid !== state.taskId || task.job_uuid !== state.jobUuid ||
      !Number.isSafeInteger(state.stepIndex) || state.stepIndex < 0 ||
      task.step_index !== state.stepIndex ||
      !["leased", "running"].includes(task.status)) return false;
  if (state.remoteHostType === "rpconnector") {
    return typeof deviceId === "string" && deviceId.length > 0 &&
      task.device_uuid === deviceId &&
      (!Object.hasOwn(task, "lease_token") || task.lease_token === state.leaseToken);
  }
  return task.lease_token === state.leaseToken;
}

export function pendingTerminalReceipt(state) {
  if (state?.phase !== "terminal_pending" || !state.taskId || !state.leaseToken) return null;
  const kind = state.pendingTerminalKind || "complete";
  const payload = kind === "complete" ? state.checkpoint?.last_result : state.pendingTerminalPayload;
  if (!["complete", "fail"].includes(kind) || !payload || typeof payload !== "object" || Array.isArray(payload)) return null;
  return { kind, payload };
}

export function residentTaskIdentityMatches(state, response, deviceId) {
  return Boolean(state?.taskId && state?.jobUuid && deviceId && response?.task_uuid === state.taskId &&
    response.job_uuid === state.jobUuid && response.device_uuid === deviceId);
}

export function terminalReceiptAcknowledgement(entry, response) {
  if (!entry?.taskId || response?.task_uuid !== entry.taskId || !["complete", "fail"].includes(entry.kind)) return null;
  const expectedStatus = entry.kind === "complete" ? "completed" : "failed";
  if (response.status === expectedStatus &&
      (!Object.hasOwn(response, "terminal_receipt_ack") || response.terminal_receipt_ack === entry.kind)) return "terminal";
  if (entry.remoteHostType !== "rpconnector" || response.late_receipt_ack !== entry.kind) return null;
  const afterExpiry = response.status === "expired" && response.error?.code === "browser_lease_lost";
  const afterCancellation = response.status === "cancelled" && response.error?.code === "browser_task_cancelled" &&
    response.error?.cancelled_after_start === true;
  if (afterExpiry || afterCancellation) return "late";
  return null;
}

// Serialize only local storage updates, not network delivery. Rejected writes
// must not poison the gate or allow a later read-modify-write to lose data.
export function createSerialGate() {
  let tail = Promise.resolve();
  return (operation) => {
    const result = tail.then(operation);
    tail = result.catch(() => {});
    return result;
  };
}
