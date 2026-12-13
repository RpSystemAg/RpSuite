export const MV3_WAKE_VERSION = "2.0.0";
export const TASK_LEASE_HEARTBEAT_INTERVAL_MS = 10_000;
export const TASK_EXTENSION_KEEPALIVE_INTERVAL_MS = 25_000;
export const MAX_WAKE_TASKS_PER_HOST = 4;

export function mergeWakeRequest(current = null, incoming = null) {
  if (!current) return incoming ? { reason: String(incoming.reason || "worker_wake"), options: { ...(incoming.options || {}) } } : null;
  if (!incoming) return { reason: String(current.reason || "worker_wake"), options: { ...(current.options || {}) } };
  const currentOptions = current.options || {};
  const incomingOptions = incoming.options || {};
  return {
    reason: [current.reason, incoming.reason].filter(Boolean).map(String).join("+") || "worker_wake",
    options: {
      ...currentOptions,
      ...incomingOptions,
      wordpressFirst: Boolean(currentOptions.wordpressFirst || incomingOptions.wordpressFirst),
      // `wordpressOnly` is a restrictive scope, not a priority flag. A merged
      // wake may stay WP-only only when every pending request is WP-only; a
      // general/local wake must widen the follow-up drain so no host is lost.
      wordpressOnly: Boolean(currentOptions.wordpressOnly === true && incomingOptions.wordpressOnly === true),
    },
  };
}

export function shouldClaimRemoteTask(activeTask) {
  return !Boolean(activeTask?.taskId);
}

export function drainContinuationRequired({ claimed = 0, queueExhausted = false, budgetExpired = false, activeTask = null } = {}) {
  if (activeTask?.taskId) return false;
  return Boolean(budgetExpired || (!queueExhausted && Number(claimed || 0) >= MAX_WAKE_TASKS_PER_HOST));
}

export function base64UrlToUint8Array(value) {
  const input = String(value || "").trim();
  if (!input) return new Uint8Array();
  const padding = "=".repeat((4 - (input.length % 4)) % 4);
  const base64 = (input + padding).replace(/-/g, "+").replace(/_/g, "/");
  const binary = globalThis.atob
    ? globalThis.atob(base64)
    : Buffer.from(base64, "base64").toString("binary");
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i += 1) bytes[i] = binary.charCodeAt(i);
  return bytes;
}

export function webPushConfigUsable(webPush = {}) {
  return Boolean(
    webPush
    && webPush.enabled === true
    && typeof webPush.public_key === "string"
    && webPush.public_key.length >= 80
  );
}

export async function ensureSilentPushSubscription({ registration, webPush, previousPublicKey = "" } = {}) {
  if (!registration?.pushManager || !webPushConfigUsable(webPush)) {
    return { ok: false, registered: false, reason: "push_unavailable" };
  }
  const publicKey = String(webPush.public_key);
  let subscription = await registration.pushManager.getSubscription();
  let replaced = false;
  if (subscription && previousPublicKey && previousPublicKey !== publicKey) {
    await subscription.unsubscribe().catch(() => false);
    subscription = null;
    replaced = true;
  }
  if (!subscription) {
    subscription = await registration.pushManager.subscribe({
      userVisibleOnly: false,
      applicationServerKey: base64UrlToUint8Array(publicKey),
    });
  }
  const json = typeof subscription?.toJSON === "function" ? subscription.toJSON() : null;
  if (!json?.endpoint) return { ok: false, registered: false, reason: "push_subscription_invalid" };
  return {
    ok: true,
    registered: true,
    replaced,
    publicKey,
    subscription: json,
  };
}

export function orderedRemoteHosts({ wordpress = null, localCore = null, preference = "auto", wordpressFirst = false, wordpressOnly = false } = {}) {
  if (wordpressOnly) return wordpress?.deviceKey && wordpress?.apiBase && !wordpress?.authExpired ? [wordpress] : [];
  const validWordPress = wordpress?.deviceKey && wordpress?.apiBase && !wordpress?.authExpired ? wordpress : null;
  const validLocal = localCore?.deviceKey && localCore?.apiBase && !localCore?.authExpired ? localCore : null;
  if (wordpressFirst) return [validWordPress, validLocal].filter(Boolean);
  if (preference === "wordpress") return [validWordPress, validLocal].filter(Boolean);
  if (preference === "local_core") return [validLocal, validWordPress].filter(Boolean);
  return [validLocal, validWordPress].filter(Boolean);
}
