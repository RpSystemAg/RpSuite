const DEFAULT_TTL_MS = 5 * 60 * 1000;
const MAX_TTL_MS = 15 * 60 * 1000;

function normalizedOrigin(value) {
  const raw = String(value || "").trim();
  if (!raw) return "";
  try {
    const url = new URL(raw);
    return ["http:", "https:"].includes(url.protocol) ? url.origin : "";
  } catch { return ""; }
}

function blocked(reason, details = {}) {
  return { ok: false, code: "VISUAL_STRICT_BLOCKED", reason, ...details };
}

function ownedBrowserId(value) {
  // Chrome window/tab ownership is defined by positive, safe integral IDs.
  // Number('bad') is NaN, and NaN/0 used to disable the identity check.
  // Reject booleans, arrays and coercible objects as untrusted identifiers.
  if (typeof value !== 'number' || !Number.isSafeInteger(value) || value <= 0) return null;
  return value;
}

export function createVisualSessionLease(input = {}) {
  const now = Number(input.now ?? Date.now());
  const requestedTtl = Number(input.ttlMs ?? DEFAULT_TTL_MS);
  // Never persist leases with NaN/Infinity timestamps or a nonpositive TTL.
  if (!Number.isFinite(now) || now < 0 || !Number.isFinite(requestedTtl) || requestedTtl <= 0) {
    const error = new Error("Invalid visual session time or TTL");
    error.code = "VISUAL_STRICT_BLOCKED";
    throw error;
  }
  const ttlMs = Math.max(1_000, Math.min(MAX_TTL_MS, requestedTtl));
  const missionId = String(input.missionId || "").trim();
  const laneId = String(input.laneId || "").trim();
  const origin = normalizedOrigin(input.origin);
  const windowId = ownedBrowserId(input.windowId);
  const tabId = ownedBrowserId(input.tabId);
  const mode = String(input.mode || "visual_strict");
  if (!missionId || !origin || windowId === null || tabId === null || mode !== "visual_strict") {
    const error = new Error("Visual session lease requires mission, origin, owned agent window/tab and visual_strict mode.");
    error.code = "VISUAL_STRICT_BLOCKED";
    throw error;
  }
  return Object.freeze({
    version: "2.0.0",
    id: String(input.id || `visual_${missionId}_${tabId}_${now}`),
    missionId,
    laneId,
    origin,
    windowId,
    tabId,
    mode,
    readOnly: input.readOnly === true,
    issuedAt: now,
    expiresAt: now + ttlMs,
  });
}

export function validateVisualSessionLease(lease, expected = {}) {
  if (!lease || typeof lease !== "object") return blocked("lease_missing");
  if (ownedBrowserId(lease.windowId) === null || ownedBrowserId(lease.tabId) === null) return blocked("lease_browser_identity_invalid");
  const now = Number(expected.now ?? Date.now());
  if (String(lease.mode || "") !== "visual_strict" || String(expected.mode || "visual_strict") !== "visual_strict") return blocked("mode_mismatch");
  const missionId = String(expected.missionId || "").trim();
  if (missionId && String(lease.missionId || "") !== missionId) return blocked("mission_mismatch");
  const laneId = String(expected.laneId || "").trim();
  if (laneId && String(lease.laneId || "") !== laneId) return blocked("lane_mismatch");
  const hasExpectedOrigin = Object.prototype.hasOwnProperty.call(expected, "origin");
  const origin = normalizedOrigin(expected.origin);
  // Fail closed on a malformed explicitly provided origin: previously an
  // invalid URL yielded "" and silently disabled the origin check.
  if (hasExpectedOrigin && !origin) return blocked("expected_origin_invalid");
  if (origin && normalizedOrigin(lease.origin) !== origin) return blocked("origin_mismatch", { expectedOrigin: origin, leaseOrigin: normalizedOrigin(lease.origin) });
  if (Object.prototype.hasOwnProperty.call(expected, "windowId")) {
    const windowId = ownedBrowserId(expected.windowId);
    if (windowId === null) return blocked("expected_window_invalid");
    if (lease.windowId !== windowId) return blocked("window_mismatch");
  }
  if (Object.prototype.hasOwnProperty.call(expected, "tabId")) {
    const tabId = ownedBrowserId(expected.tabId);
    if (tabId === null) return blocked("expected_tab_invalid");
    if (lease.tabId !== tabId) return blocked("tab_mismatch");
  }
  const expiresAt = Number(lease.expiresAt);
  const issuedAt = Number(lease.issuedAt);
  if (!Number.isFinite(now) || !Number.isFinite(issuedAt) || !Number.isFinite(expiresAt)
    || issuedAt < 0 || expiresAt <= issuedAt || expiresAt - issuedAt > MAX_TTL_MS) {
    return blocked("lease_invalid_lifetime");
  }
  // A stale lease must be reacquired by ensureVisualSessionLease. Returning
  // ok:true here previously allowed the old lease to be reused indefinitely.
  if (now >= expiresAt) return blocked("lease_expired", { expiresAt, now });
  if (now < issuedAt) return blocked("lease_not_yet_valid", { issuedAt, now });
  return { ok: true, code: "OK", lease, timeElapsed: false, expiresAt, now };
}
