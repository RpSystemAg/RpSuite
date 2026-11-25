export const STORAGE_CLEANUP_VERSION = "2.0.0";

// These values are deliberately storage-key strings rather than a broad
// "delete everything beginning with prstudio" rule. Pairing and user-authored
// local assets must survive extension updates and cleanup.
export const PRESERVED_STORAGE_KEYS = Object.freeze([
  "prstudioConfig",
  "prstudioLocalCoreConfig",
  "prstudioRemoteHostPreference",
  "prstudioSuiteMigration",
  "prstudioLocalWorkflows",
  "prstudioLocalBaselines",
  "prstudioLocalWorkspaces",
  "prstudioLocalSchedules",
  "prstudioLocalOriginProfiles",
  "prstudioVisualBaselines",
  "prstudioTerminalOutbox",
]);

export const RUNTIME_STORAGE_KEYS = Object.freeze([
  "prstudioActiveTask",
  "prstudioLogs",
  "prstudioLogQueue",
  "prstudioAgentWindow",
  "prstudioVisualSessionLease",
  "prstudioAgentTabGroup",
  "prstudioTabRegistry",
  "prstudioTabAffinity",
  "prstudioLastAgentTab",
  "prstudioGscSession",
  "prstudioLocalRecorder",
  "prstudioLocalInspector",
  "prstudioLocalFlightRecorder",
  "prstudioLocalScheduledResults",
  "prstudioLocalActive",
  "prstudioSensitiveBrowserStates",
  "prstudioRuntimeSessions",
  "prstudioDebuggerOwnership",
]);

const LEGACY_RUNTIME_KEY_RE = /^prstudio.*(?:session|history|flight|log|trace|queue|active|window|lease|debugger|recorder|inspector|result)/iu;

// Reconciliation owns deletion of stale tab claims. A surviving claim is live
// coordination state, even between two tasks; it is not disposable history.
const RECONCILED_OWNERSHIP_KEYS = new Set([
  "prstudioAgentWindow", "prstudioVisualSessionLease", "prstudioAgentTabGroup",
  "prstudioTabRegistry", "prstudioTabAffinity", "prstudioLastAgentTab",
  "prstudioDebuggerOwnership",
]);

function objectValue(value) {
  return value && typeof value === "object" && !Array.isArray(value) ? value : null;
}

export function hasActiveExecution(storage = {}) {
  const active = objectValue(storage.prstudioActiveTask);
  const localActive = objectValue(storage.prstudioLocalActive);
  const recorder = objectValue(storage.prstudioLocalRecorder);
  const inspector = objectValue(storage.prstudioLocalInspector);
  return Boolean(
    active?.taskId && !["completed", "cancelled", "failed"].includes(String(active.status || active.phase || "").toLowerCase())
    || localActive?.active
    || recorder?.active
    || inspector?.active,
  );
}

/**
 * Return the exact storage deletion plan. This function has no Chrome
 * dependency so the destructive scope is unit-testable before it is used.
 */
export function planStorageCleanup(storage = {}, allKeys = Object.keys(storage)) {
  const active = hasActiveExecution(storage);
  const remove = new Set([
    "prstudioLogs",
    "prstudioLogQueue",
    "prstudioLocalFlightRecorder",
    "prstudioLocalScheduledResults",
    "prstudioSensitiveBrowserStates",
  ]);

  // During an active task preserve the durable recovery/ownership state. The
  // next worker wake or explicit manual cleanup can remove it after recovery.
  if (!active) for (const key of RUNTIME_STORAGE_KEYS) remove.add(key);

  for (const key of allKeys) {
    const normalized = String(key);
    if (active && RUNTIME_STORAGE_KEYS.includes(normalized)) continue;
    if (LEGACY_RUNTIME_KEY_RE.test(normalized) && !PRESERVED_STORAGE_KEYS.includes(normalized)) {
      remove.add(normalized);
    }
  }

  for (const key of RECONCILED_OWNERSHIP_KEYS) remove.delete(key);
  const preserved = allKeys.filter((key) => !remove.has(String(key)));
  return {
    version: STORAGE_CLEANUP_VERSION,
    activeExecution: active,
    deferredRuntimeCleanup: active,
    // Do not remove keys absent from the snapshot: another asynchronous task
    // may have created them after get(null) completed.
    removeKeys: [...remove].filter((key) => allKeys.includes(key) && !PRESERVED_STORAGE_KEYS.includes(key)),
    preservedKeys: preserved,
  };
}
