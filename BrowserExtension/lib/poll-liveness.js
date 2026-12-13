export const POLL_LIVENESS_VERSION = "2.0.0";
export const POLL_LIVENESS_STALE_MS = 75_000;
export const HEARTBEAT_FRESH_MS = 45_000;
export const POLL_RECOVERY_COOLDOWN_MS = 5 * 60_000;

export const RUNTIME_ALARM_SPECS = Object.freeze([
  Object.freeze({ name: "prstudio-reconnect", spec: Object.freeze({ periodInMinutes: 0.5 }) }),
  Object.freeze({ name: "prstudio-task-heartbeat", spec: Object.freeze({ periodInMinutes: 0.5 }) }),
  Object.freeze({ name: "prstudio-device-heartbeat", spec: Object.freeze({ periodInMinutes: 0.5 }) }),
]);

function finiteTimestamp(value) {
  const number = Number(value || 0);
  return Number.isFinite(number) && number > 0 ? number : 0;
}

function ageMs(timestamp, now) {
  const value = finiteTimestamp(timestamp);
  if (!value) return Number.POSITIVE_INFINITY;
  return Math.max(0, now - value);
}

export function assessPollLiveness(input = {}, nowInput = Date.now()) {
  const now = Number.isFinite(Number(nowInput)) ? Number(nowInput) : Date.now();
  const paired = Boolean(input.paired);
  const authExpired = Boolean(input.authExpired);
  const pollLoopRunning = Boolean(input.pollLoopRunning);
  const activeTaskHealthy = Boolean(input.activeTaskHealthy);
  const pollAgeMs = ageMs(input.lastPollProgressAt, now);
  const heartbeatAttemptAgeMs = ageMs(input.lastHeartbeatAttemptAt, now);
  const heartbeatSuccessAgeMs = ageMs(input.lastHeartbeatSuccessAt, now);
  const recoveryAgeMs = ageMs(input.lastRecoveryAt, now);
  const pollStale = pollLoopRunning && pollAgeMs > POLL_LIVENESS_STALE_MS;
  const heartbeatFresh = heartbeatSuccessAgeMs <= HEARTBEAT_FRESH_MS;
  const recoveryCoolingDown = recoveryAgeMs < POLL_RECOVERY_COOLDOWN_MS;

  const base = {
    pollStale,
    heartbeatFresh,
    pollAgeMs: Number.isFinite(pollAgeMs) ? pollAgeMs : null,
    heartbeatAttemptAgeMs: Number.isFinite(heartbeatAttemptAgeMs) ? heartbeatAttemptAgeMs : null,
    heartbeatSuccessAgeMs: Number.isFinite(heartbeatSuccessAgeMs) ? heartbeatSuccessAgeMs : null,
    recoveryCoolingDown,
    shouldReload: false,
  };

  if (!paired) return { ...base, connectionState: "unpaired", reason: "not_paired" };
  if (authExpired) return { ...base, connectionState: "auth_expired", reason: "auth_expired" };
  if (!pollLoopRunning) {
    if (activeTaskHealthy) return { ...base, connectionState: "connected", reason: "active_task_event_driven" };
    if (heartbeatFresh) return { ...base, connectionState: "standby", reason: "event_driven_idle" };
    if (heartbeatAttemptAgeMs <= HEARTBEAT_FRESH_MS) return { ...base, connectionState: "reconnecting", reason: "heartbeat_attempt_without_fresh_success" };
    if (finiteTimestamp(input.lastHeartbeatSuccessAt)) return { ...base, connectionState: "degraded", reason: "heartbeat_success_stale" };
    return { ...base, connectionState: "reconnecting", reason: "awaiting_first_heartbeat" };
  }

  if (pollStale) {
    if (activeTaskHealthy) {
      return { ...base, connectionState: "degraded", reason: "active_task_owns_recovery" };
    }
    if (recoveryCoolingDown) {
      return { ...base, connectionState: "degraded", reason: "recovery_cooldown" };
    }
    return { ...base, connectionState: "degraded", reason: "poll_stalled_observed", shouldReload: true };
  }

  if (heartbeatFresh) return { ...base, connectionState: "connected", reason: "healthy" };
  if (!finiteTimestamp(input.lastHeartbeatSuccessAt)) {
    return { ...base, connectionState: "reconnecting", reason: "awaiting_first_heartbeat" };
  }
  return { ...base, connectionState: "degraded", reason: "remote_unhealthy_poll_alive" };
}

export async function ensureRuntimeAlarms(chromeApi = globalThis.chrome) {
  if (!chromeApi?.alarms?.get || !chromeApi?.alarms?.create) {
    return { ok: false, error: "alarms_unavailable", created: [], reconciled: [] };
  }
  const created = [];
  const reconciled = [];
  for (const item of RUNTIME_ALARM_SPECS) {
    const existing = await chromeApi.alarms.get(item.name).catch(() => null);
    const desiredPeriod = Number(item.spec.periodInMinutes || 0);
    const currentPeriod = Number(existing?.periodInMinutes || 0);
    if (existing && Math.abs(currentPeriod - desiredPeriod) < 1e-9) continue;
    await chromeApi.alarms.create(item.name, { ...item.spec });
    if (existing) reconciled.push(item.name); else created.push(item.name);
  }
  return { ok: true, created, reconciled };
}
