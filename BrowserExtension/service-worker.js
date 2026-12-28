import { createSemanticObservationLedger, sameLiveTargetIdentity } from "./lib/semantic-observations.js";
import { createParser as createXmlParser } from "./lib/sax.js";
import { buildModelBrowserFeedback } from "./lib/model-browser-feedback.js";
import { postActionObservationRequest, createAgentTurnReceipt,
  initializeMutationVerification, recordMutationVerification } from "./lib/agent-turn-contract.js";
import { composeStandaloneGatewayUrl, wordpressPairingProof, composeWordPressRestUrl, isStandaloneGatewayUrl } from "./lib/wp-rest-url.js";
import { executeBrowserProfileStep } from "./lib/browser-profile-api.js";
import { cdpBoundDomPrimitive } from "./lib/cdp-dom-primitives.js";
import {
  AUTH_CHALLENGE_SELECTORS,
  AUTH_CHALLENGE_TEXT,
  isCriticalAction,
  computeBackoff,
  shouldCheckAuthChallengeBefore,
  shouldCheckAuthChallengeAfter,
  validateCdpCommand,
  isMutatingStep,
} from "./lib/policy.js";
import {
  resumableState,
  restoreBrowserFlowResults,
  actionToSteps,
  normalizeUrlForEvidence,
  compareUrlEvidence,
  testUserUrlRegex,
  matchLiteralWildcard,
} from "./lib/protocol.js";
import { interruptionReason, digestStep, beginInFlightState, markCommittingState, clearInFlightState, recoveryDisposition, crawlLeaseIdentityMatches, pendingTerminalReceipt, residentTaskIdentityMatches, terminalReceiptAcknowledgement, createSerialGate } from "./lib/recovery.js";
import {
  SUITE_VERSION,
  EXECUTOR_PROTOCOL_VERSION,
  GSC_DIMENSION_SESSION_VERSION,
  OBSERVATION_SECURITY_VERSION,
  CAPABILITY_CONTRACT_SHA256,
  EXECUTOR_SOURCE_SHA,
  EXECUTOR_BUILD_TIMESTAMP,
  EXECUTOR_BUILD_ID,
} from "./lib/executor-meta.js";
import { adaptivePollDelay, failingTaskBackoffMs } from "./lib/enterprise-runtime.js";
import { selectOwnedTabCandidate, normalizeMetricGrid, extractMetricRowsFromPayload, dedupeMetricRows, boundedCrawlerOptions, publicCrawlUrl, PUBLIC_CRAWL_SCOPE_VERSION, parseRobotsRules, robotsPathAllowed, extractSearchConsoleInspection } from "./lib/resilience.js";
import { RUNTIME_CONTRACT_ACTIONS, hasRuntimeContractAction, isSensitiveRuntimeContractAction } from "./lib/runtime-capabilities.js";
import { normalizeGscDimensions, unsupportedGscDimensions, gscDimensionAliases, headerMatchesGscDimension, labelMatchesGscDimension, inferGscDimensionFromHeaders, validateGscDimensionRows, shouldNavigateSearchConsole, mergeGscDimensionCollections, normalizeGscProperty, gscPropertyMatches, gscPropertyLabels } from "./lib/gsc-session.js";
import { DEBUGGER_PROTOCOL_CANDIDATES, attachWithProtocolFallback } from "./lib/cdp-protocol.js";
import { pointerSequence, dragSequence, keyboardSequence } from "./lib/native-input.js";
import { mapPointThroughFrameOwner, selectFrameOwnerCandidate } from "./lib/frame-coordinates.js";
import { bestSemanticTarget, rankSemanticTargets, semanticSelectionAmbiguous } from "./lib/semantic-ranking.js";
import { selectArmForCdpDownload } from "./lib/download-correlation.js";
import { candidateTabUrl, provisionalOwnershipState, migrateTabReplacementState, tabBindingCompatibility, mergeTabRegistryDelta } from "./lib/tab-ownership.js";
import { REMOTE_MAX_STEP_ATTEMPTS, canFreshRestart, isDebuggerSessionBusy, isRetrySafeFailure } from "./lib/remote-recovery.js";
const STEP_EXECUTION_DEADLINE_MS = 60_000;
import { createObservationEnvelope, redactObservation } from "./lib/observation-security.js";
import { migrateOneGuardLegacyState } from "./lib/legacy-one-guard-migration.js";
import { parseUserUrl, describeUrlInput, resolveWordPressPairingEndpoint } from "./lib/url-input.js";
import { agentCursorPainter, isDrawablePoint, cursorModeForEvent, CURSOR_ELEMENT_ID } from "./lib/agent-cursor.js";
import { buildScreenshotCandidates, captureMatchesExactViewport, chooseStrictViewportClip } from "./lib/screenshot-candidates.js";
import { readScreenshotComparison, screenshotComparison, screenshotComparisonOptions } from "./lib/screenshot-comparison.js";
import { findFreshBufferedEvent } from "./lib/event-waits.js";
import { readHeapUsage, summarizeHeapUsage } from "./lib/heap-usage.js";
import { VISUAL_STRICT_MODE, assertVisualStrictOperation, visualStrictCapabilityDescriptor } from "./lib/visual-strict.js";
import { createVisualSessionLease, validateVisualSessionLease } from "./lib/visual-session-lease.js";
import { normalizeBrowserFailure } from "./lib/browser-failure-taxonomy.js";
import { normalizeResponsiveMatrixViewports, compareResponsiveViewportEvidence, normalizeScreenOrientation } from "./lib/responsive-contract.js";
import { originBindingDecision } from "./lib/origin-safety.js";
import { AGENT_GROUP_TITLE, AGENT_GROUP_COLOR, isReusableGroup } from "./lib/agent-tab-group.js";
import {
  BROWSER_STUDIO_VERSION,
  BROWSER_STUDIO_FEATURES,
  featureAdvertisement,
  isRestrictedLocalUrl,
  normalizeOriginProfile,
  pageHealthScore,
  validateLocalWorkflow,
  normalizeWorkflowStep,
  localStepMutates,
} from "./lib/browser-studio.js";
import {
  collectLocalPageHealth,
  collectLocalSemanticSnapshot,
  collectLocalResponsiveSnapshot,
  installLocalInspector,
  installLocalRecorder,
  uninstallLocalRecorder,
  resolveLocalWorkflowTarget,
  executeLocalWorkflowStep,
} from "./lib/local-page-functions.js";
import { hardenStepsForUntrustedPage, containmentDecision, containmentFallbackStep } from "./lib/trap-page-policy.js";
import { createHorizonSession, planHorizonStep } from "./lib/horizon-stability.js";
import { classifyStepEvidence } from "./lib/effect-verification.js";
import "./lib/observation-budget.js";
import { remoteCompatibilityTelemetry } from "./lib/pairing-compat.js";
import { planStorageCleanup, STORAGE_CLEANUP_VERSION } from "./lib/storage-cleanup.js";
import { assessPollLiveness, ensureRuntimeAlarms, POLL_RECOVERY_COOLDOWN_MS, POLL_LIVENESS_VERSION } from "./lib/poll-liveness.js";
import { ensureSilentPushSubscription, mergeWakeRequest, shouldClaimRemoteTask, drainContinuationRequired, TASK_LEASE_HEARTBEAT_INTERVAL_MS, TASK_EXTENSION_KEEPALIVE_INTERVAL_MS, MAX_WAKE_TASKS_PER_HOST, MV3_WAKE_VERSION } from "./lib/mv3-wake.js";
import { BROWSER_NEUTRALITY_VERSION, emulationMutationKey, mergeNeutralityLedger, neutralizationCommandsForLedger, neutralityLedgerPending } from "./lib/browser-neutrality.js";
import { inspectLocalObstruction } from "./lib/local-overlay-recovery.js";
import { createObservationStore } from "./lib/observation-store.js";
import { isNetworkStreamEvent, startConnectionObservation } from "./lib/network-diagnostics.js";
import { encodeScreencastWebm, traceEvidence, evidenceDigest, evidenceBase64 } from "./lib/browser-evidence.js";
import { hasBrowserWindows, clearResidentTabConsents, consumeRpBrowserExistingTabConsent, rpBrowserExistingTabScopeActive } from "./lib/resident-tab-consent.js";
import { authorizeAdoptedTabReplacement } from "./lib/tab-replacement-provenance.js";
import { CDP_FIRST_ENGINE_VERSION, CDP_REGISTRY_SCHEMA_VERSION, CDP_REGISTRY_TTL_MS, isCdpElementRef, makeCdpElementRef, parseCdpElementRef, chooseUniqueRebindCandidate, normalizePersistentDescriptor, pruneRegistryState } from "./lib/cdp-first-engine.js";

const BROWSER_ENGINE_ID = "cdp_first_v4_deterministic";
const PAGE_RUNTIME_COMPAT_ENGINE = "page_runtime_compat";

const STORAGE_KEYS = {
  CONFIG: "prstudioConfig",
  ACTIVE: "prstudioActiveTask",
  LOGS: "prstudioLogs",
  LOG_QUEUE: "prstudioLogQueue",
  TERMINAL_OUTBOX: "prstudioTerminalOutbox",
  AGENT_WINDOW: "prstudioAgentWindow",
  VISUAL_SESSION: "prstudioVisualSessionLease",
  AGENT_TAB_GROUP: "prstudioAgentTabGroup",
  TAB_REGISTRY: "prstudioTabRegistry",
  TAB_AFFINITY: "prstudioTabAffinity",
  LAST_AGENT_TAB: "prstudioLastAgentTab",
  BASELINES: "prstudioVisualBaselines",
  GSC_SESSION: "prstudioGscSession",
  LOCAL_WORKFLOWS: "prstudioLocalWorkflows",
  LOCAL_RECORDER: "prstudioLocalRecorder",
  LOCAL_INSPECTOR: "prstudioLocalInspector",
  LOCAL_FLIGHT: "prstudioLocalFlightRecorder",
  LOCAL_BASELINES: "prstudioLocalBaselines",
  LOCAL_WORKSPACES: "prstudioLocalWorkspaces",
  LOCAL_SCHEDULES: "prstudioLocalSchedules",
  LOCAL_RESULTS: "prstudioLocalScheduledResults",
  LOCAL_ACTIVE: "prstudioLocalActive",
  LOCAL_PROFILES: "prstudioLocalOriginProfiles",
  SENSITIVE_STATES: "prstudioSensitiveBrowserStates",
  SUITE_MIGRATION: "prstudioSuiteMigration",
  RUNTIME_SESSIONS: "prstudioRuntimeSessions",
  DEBUGGER_OWNERSHIP: "prstudioDebuggerOwnership",
  POLL_RECOVERY: "prstudioPollRecovery",
  PUSH_STATE: "prstudioPushState",
  TASK_NEUTRALITY: "prstudioTaskNeutrality",
  PERMISSION_SETTINGS: "prstudioPermissionSettings",
  HOST_PERMISSION_CHALLENGE: "prstudioHostPermissionChallenge",
  DOWNLOAD_LEDGER: "prstudioDownloadLedger",
  DOWNLOAD_ARMS: "prstudioDownloadArms",
  CDP_ELEMENT_REGISTRY: "prstudioCdpElementRegistryV3",
};

const API_VERSION = SUITE_VERSION;
const HEARTBEAT_MS = 10000;
const SCREENSHOT_MAX_OUTPUT_BYTES = 11_500_000;
const SCREENSHOT_MAX_PIXELS = 28_000_000;
const SCREENSHOT_MAX_DIMENSION = 16_384;
const PERCEPTION_MAX_PIXELS = 1_200_000;
const PERCEPTION_MAX_DIMENSION = 1440;
const PERCEPTION_CACHE_TTL_MS = 1_500;
const PERCEPTION_ZOOM_MIN_TARGET_PX = 18;
// The WordPress artifact store accepts at most 6 MiB. Prefer JPEG before a
// high-resolution PNG becomes too large to persist and read back.
const SCREENSHOT_LARGE_PIXEL_THRESHOLD = 2_000_000;
const SCREENSHOT_STORAGE_CACHE_MS = 60_000;
// Screenshot work uses bounded technical timeouts. Timeout telemetry never authorizes or vetoes a valid action before execution.
const SCREENSHOT_STEP_TIMEOUT_MS = 22_000;
const SCREENSHOT_PREFLIGHT_TIMEOUT_MS = 2_000;
const SCREENSHOT_CAPTURE_TIMEOUT_MS = 14_000;
const SCREENSHOT_ATTACH_TIMEOUT_MS = 3_000;
const SCREENSHOT_CDP_TIMEOUT_MS = 4_000;
const SCREENSHOT_VISIBLE_TIMEOUT_MS = 3_000;
const SCREENSHOT_MEASURE_TIMEOUT_MS = 1_000;
const SCREENSHOT_SCROLL_TIMEOUT_MS = 2_500;
const SCREENSHOT_UPLOAD_TIMEOUT_MS = 5_000;
const RESPONSIVE_MATRIX_VIEWPORT_TIMEOUT_MS = 8_500;
const RESPONSIVE_MATRIX_CDP_TIMEOUT_MS = 1_800;
const RESPONSIVE_MATRIX_RESTORE_TIMEOUT_MS = 2_500;
const RESPONSIVE_MATRIX_MAX_TIMEOUT_MS = 60_000;
const API_DEFAULT_TIMEOUT_MS = 30_000;
const CDP_DEFAULT_TIMEOUT_MS = 20_000;
const LOCAL_CAPTURE_TIMEOUT_MS = 30_000;
const RUNTIME_SESSION_TTL_MS = 30 * 60 * 1_000;
const EVENT_BUFFER_MAX_BYTES = 4_000_000;
const TRACE_BUFFER_MAX_BYTES = 6_000_000;
const SCREENCAST_BUFFER_MAX_BYTES = 16_000_000;
const GSC_PAYLOAD_ITEM_MAX_BYTES = 2_000_000;
const GSC_PAYLOAD_TOTAL_MAX_BYTES = 8_000_000;
const USER_INTERACTION_DEBOUNCE_MS = 350;
const AUTOMATION_INPUT_SUPPRESSION_MS = 1_500;
const NATIVE_FOREGROUND_SETTLE_MS = 32;
const INTENTIONAL_DETACH_TTL_MS = 10_000;
// Browser task acquisition intentionally uses short polling. A held /tasks/next
// request consumes a PHP-FPM worker on WordPress and can deadlock a one-worker
// pool against task creation/completion callbacks. Adaptive polling + heartbeat
// keep this lane live without pinning a server worker.
let pollLoopRunning = false;
const pollRuntimeLiveness = {
  startedAt: 0,
  lastPollProgressAt: 0,
  lastHeartbeatAttemptAt: 0,
  lastHeartbeatSuccessAt: 0,
  lastHeartbeatErrorAt: 0,
  lastHeartbeatError: "",
};

function markPollProgress(at = Date.now()) {
  pollRuntimeLiveness.lastPollProgressAt = Number(at || Date.now());
}
const perceptionFrameCache = new Map();
const screenshotCoordinateContexts = new Map();
const displayGeometryCache = new Map();
const webMcpToolsByTab = new Map();
const webMcpRegistryMetadataByTab = new Map();
const javascriptObservationStore = createObservationStore();
const semanticObservationLedger = createSemanticObservationLedger();
let pollGeneration = 0;
let pollLoopDonePromise = Promise.resolve();
let resolvePollLoopDone = null;
let abortController = null;
let runtimeReadyPromise = null;
let runtimeWakePromise = null;
let pendingRuntimeWake = null;
let remoteDrainPromise = null;
let taskLeaseHeartbeatTimer = null;
let taskExtensionKeepaliveTimer = null;
const networkBuffers = new Map();
const connectionObservations = new Map();
const networkIdleObservers = new Map();
const consoleBuffers = new Map();
const cdpEventBuffers = new Map();
const traceBuffers = new Map();
const screencastBuffers = new Map();
const screencastScopes = new Map();
const routeRules = new Map();
const downloadBuffers = new Map();
let downloadArmWrites = Promise.resolve();

function queueDownloadArmWrite(write) {
  const operation = downloadArmWrites.then(write);
  downloadArmWrites = operation.catch(() => {});
  return operation;
}
const structuredNetworkPayloads = new Map();
const gscCollectionGenerations = new Map();
const gscRequestGenerations = new Map();
const debuggerProtocolByTab = new Map();
const debuggerAttachPromisesByTab = new Map();
const intentionalDebuggerDetaches = new Map();
// A tab removed by an explicit close_tab/release request is an expected
// mutation, not an ownership-loss crash. Keep the intent in memory for the
// event hot path and in the active task (see closeOwnedAgentTab) so an MV3
// worker restart cannot turn the same removal into CONTROLLED_TAB_CLOSED.
const intentionalTabCloses = new Set();
const automationInputUntilByTab = new Map();
const bufferSizeState = new WeakMap();
const pendingUserInteractionTimers = new Map();
const semanticTargetCache = new Map(); // tabId -> {url,generation,targets}; reusable snapshot interaction map.
const cdpElementRegistryCache = new Map(); // Hot cache only; chrome.storage.local is authoritative across MV3 restarts.
const pageRuntimePorts = new Map(); // tabId -> main-frame entry; kept for hot-path compatibility.
const pageRuntimeFrames = new Map(); // tabId -> Map(frameId -> {port,domVersion,url,documentId,parentFrameId});
const pageRuntimePending = new Map(); // requestKey -> {resolve,reject,timer};
const pageEffectListeners = new Map(); // tabId -> Set(listener); bounded post-input effect observers.
const cdpChildSessionsByTab = new Map(); // tabId -> Map(sessionId -> target metadata) for OOPIF recursion.
const cdpAutoAttachTabs = new Set();
const pendingBrowserDialogs = new Map(); // tabId -> latest Page.javascriptDialogOpening payload.
let lastVisibleCaptureAt = 0;
let screenshotStorageCache = null;
let screenshotStorageCacheAt = 0;
let remoteLogFlushTimer = null;
let remoteLogFlushRunning = false;
let terminalOutboxFlushRunning = false;
const withTerminalOutboxStorage = createSerialGate();
let taskAbortController = null;
// Tasks that failed in a row. The polling loop uses this to keep a
// deterministically-failing task from being re-claimed with no delay: see
// failingTaskBackoffMs. Reset by a task that completes, so a healthy run keeps
// the zero-delay fast path.
let consecutiveTaskFailures = 0;
let taskExecutionGeneration = 0;
let localExecutionGeneration = 0;

async function cleanupExtensionStorageHistory({ force = false } = {}) {
  const all = await chrome.storage.local.get(null).catch(() => ({}));
  const migration = all?.[STORAGE_KEYS.SUITE_MIGRATION] && typeof all[STORAGE_KEYS.SUITE_MIGRATION] === "object"
    ? all[STORAGE_KEYS.SUITE_MIGRATION]
    : {};
  if (!force && migration.storageCleanupVersion === STORAGE_CLEANUP_VERSION) return { ok: true, skipped: true, version: STORAGE_CLEANUP_VERSION };
  const plan = planStorageCleanup(all, Object.keys(all));
  const removeKeys = force
    ? plan.removeKeys.concat([STORAGE_KEYS.ACTIVE, STORAGE_KEYS.LOCAL_ACTIVE, STORAGE_KEYS.LOCAL_RECORDER, STORAGE_KEYS.LOCAL_INSPECTOR, STORAGE_KEYS.RUNTIME_SESSIONS])
    : plan.removeKeys;
  const uniqueRemoveKeys = [...new Set(removeKeys)].filter((key) => ![STORAGE_KEYS.CONFIG, STORAGE_KEYS.LOCAL_WORKFLOWS, STORAGE_KEYS.LOCAL_BASELINES, STORAGE_KEYS.LOCAL_WORKSPACES, STORAGE_KEYS.LOCAL_SCHEDULES, STORAGE_KEYS.LOCAL_PROFILES, STORAGE_KEYS.BASELINES].includes(key));
  if (uniqueRemoveKeys.length) await chrome.storage.local.remove(uniqueRemoveKeys);
  const marker = {
    ...migration,
    storageCleanupVersion: STORAGE_CLEANUP_VERSION,
    storageCleanupAt: new Date().toISOString(),
    storageCleanupRemoved: uniqueRemoveKeys,
    storageCleanupDeferredRuntime: Boolean(plan.deferredRuntimeCleanup && !force),
  };
  // Do not mark a deferred cleanup as complete: a later worker wake must get
  // another chance after the active task has settled.
  if (force || !plan.deferredRuntimeCleanup) await chrome.storage.local.set({ [STORAGE_KEYS.SUITE_MIGRATION]: marker });
  return { ok: true, skipped: false, version: STORAGE_CLEANUP_VERSION, removedKeys: uniqueRemoveKeys, deferredRuntimeCleanup: plan.deferredRuntimeCleanup && !force };
}

chrome.runtime.onConnect.addListener((port) => {
  if (port?.name !== "prstudio-page-runtime") return;
  const tabId = Number(port.sender?.tab?.id || 0);
  if (!tabId) return;
  const frameId = Number(port.sender?.frameId ?? 0);
  const documentId = String(port.sender?.documentId || "");
  const documentLifecycle = String(port.sender?.documentLifecycle || "");
  let frames = pageRuntimeFrames.get(tabId);
  if (!frames) { frames = new Map(); pageRuntimeFrames.set(tabId, frames); }
  const previous = frames.get(frameId);
  if (previous?.port && previous.port !== port) {
    try { previous.port.disconnect(); } catch { /* replaced by fresher document in the same frame */ }
  }
  const entry = {
    port,
    frameId,
    documentId,
    documentLifecycle,
    domVersion: 0,
    url: String(port.sender?.url || port.sender?.tab?.url || ""),
    connectedAt: Date.now(),
  };
  frames.set(frameId, entry);
  if (frameId === 0) pageRuntimePorts.set(tabId, entry);
  port.onMessage.addListener((message = {}) => {
    if (message?.type === "runtime_ready" || message?.type === "dom_mutation") {
      entry.domVersion = Number(message.domVersion || entry.domVersion || 0);
      if (message.url) entry.url = String(message.url);
      if (message.documentId) entry.documentId = String(message.documentId);
      for (const listener of pageEffectListeners.get(tabId) || []) {
        try { listener({ kind: message.type, tabId, frameId, domVersion: entry.domVersion, url: entry.url }); } catch { /* observer isolation */ }
      }
      return;
    }
    if (message?.type !== "runtime_response" || !message.id) return;
    const key = `${tabId}:${frameId}:${String(message.id)}`;
    const pending = pageRuntimePending.get(key);
    if (!pending) return;
    pageRuntimePending.delete(key);
    clearTimeout(pending.timer);
    if (message.ok === false) pending.reject(codedError(message.error || "page_runtime_error", message.message || "Page runtime request failed."));
    else pending.resolve(message.result);
  });
  port.onDisconnect.addListener(() => {
    const currentFrames = pageRuntimeFrames.get(tabId);
    if (currentFrames?.get(frameId)?.port === port) currentFrames.delete(frameId);
    if (currentFrames && currentFrames.size === 0) pageRuntimeFrames.delete(tabId);
    if (frameId === 0 && pageRuntimePorts.get(tabId)?.port === port) pageRuntimePorts.delete(tabId);
    const prefix = `${tabId}:${frameId}:`;
    for (const [key, pending] of [...pageRuntimePending.entries()]) {
      if (!key.startsWith(prefix)) continue;
      pageRuntimePending.delete(key);
      clearTimeout(pending.timer);
      pending.reject(codedError("page_runtime_disconnected", "Il runtime pagina persistente si è disconnesso."));
    }
  });
});

function ensureWorkerRuntimeReady() {
  if (runtimeReadyPromise) return runtimeReadyPromise;
  // Every service-worker incarnation has one ordered recovery barrier. All
  // wake sources share this exact promise, so polling cannot race ahead of
  // ownership/session reconciliation and cannot recover one task twice.
  runtimeReadyPromise = (async () => {
    await chrome.storage.local.setAccessLevel?.({ accessLevel: "TRUSTED_CONTEXTS" }).catch(logError);
    // Remove obsolete credentials without contacting the previous issuer.
    await chrome.storage.local.remove(["prstudioLocalCoreConfig", "prstudioRemoteHostPreference"]).catch(logError);
    await ensureRuntimeAlarms(chrome).catch(logError);
    await reconcileRuntimeSessionsAfterRestart().catch(logError);
    await reconcilePendingBrowserNeutrality().catch(logError);
    await recoverLocalExecution().catch(logError);
    await reconcileAgentOwnership().catch(logError);
    await pruneCrawlBoundary().catch(logError);
    await cleanupExtensionStorageHistory().catch(logError);
    // The paired gateway remains the sole issuer of remote browser tasks.
    return { ok: true };
  })();
  return runtimeReadyPromise;
}

async function startRuntime(reason = "worker_wake", options = {}) {
  if (pairingInProgress) return { ok: true, skipped: "pairing_in_progress" };
  if (!await hasBrowserWindows()) { clearResidentTabConsents(); return { ok: false, skipped: "browser_windows_closed", continuationRequired: false }; }
  if (runtimeWakePromise) {
    pendingRuntimeWake = mergeWakeRequest(pendingRuntimeWake, { reason, options });
    return runtimeWakePromise;
  }
  runtimeWakePromise = (async () => {
    await ensureWorkerRuntimeReady();
    await flushTerminalOutbox().catch((error) => appendLog("terminal.outbox_wake_error", serializeError(error)).catch(() => {}));
    const resumed = await resumeSavedTaskAfterWake().catch(async (error) => {
      await appendLog("wake.resume_error", { reason, error: serializeError(error) }).catch(() => {});
      return { ok: false, resumed: false, blocked: true, error: serializeError(error) };
    });
    await ensureWordPressPushSubscription().catch((error) => appendLog("push.subscription_refresh_error", serializeError(error)).catch(() => {}));
    const drain = (resumed?.resumed || resumed?.blocked)
      ? { ok: true, skipped: resumed?.resumed ? "resumed_saved_task" : "saved_task_blocks_new_claim" }
      : await drainRemoteQueues(reason, options).catch(async (error) => {
          await appendLog("wake.drain_error", { reason, error: serializeError(error) }).catch(() => {});
          return { ok: false, error: serializeError(error) };
        });
    if (drain?.continuationRequired) {
      pendingRuntimeWake = mergeWakeRequest(pendingRuntimeWake, { reason: "drain_continuation", options });
    }
    flushRemoteLogs().catch(() => {});
    return { ok: true, reason, mode: "mv3_event_driven", resumed, drain };
  })().finally(() => {
    runtimeWakePromise = null;
    const pending = pendingRuntimeWake;
    pendingRuntimeWake = null;
    if (pending) queueMicrotask(() => startRuntime(pending.reason, pending.options).catch(logError));
  });
  return runtimeWakePromise;
}

if (typeof globalThis.addEventListener === "function") {
  globalThis.addEventListener("push", (event) => {
    event.waitUntil?.(startRuntime("web_push", { wordpressFirst: true, wordpressOnly: true }));
  });
  globalThis.addEventListener("pushsubscriptionchange", (event) => {
    event.waitUntil?.(ensureWordPressPushSubscription({ force: true }).then(() => startRuntime("push_subscription_changed", { wordpressFirst: true })));
  });
}

// Configure the toolbar action as early as possible. Chrome documents this
// top-level pattern for side panels; keeping it independent from migrations
// and runtime recovery prevents an unrelated startup task from making the
// toolbar icon inert.
const sidePanelBehaviorReady = chrome.sidePanel?.setPanelBehavior
  ? chrome.sidePanel.setPanelBehavior({ openPanelOnActionClick: true }).catch(logError)
  : Promise.resolve();

chrome.runtime.onInstalled.addListener(async (details = {}) => {
  await sidePanelBehaviorReady;
  await migrateOneGuardLegacyState(chrome.storage.local, SUITE_VERSION, details).catch(logError);
  await ensureRuntimeAlarms(chrome);
  await chrome.storage.local.setAccessLevel?.({ accessLevel: "TRUSTED_CONTEXTS" }).catch(() => {});
  await ensureLocalScheduleAlarms().catch(logError);
  const config = await getActiveRemoteConfig();
  await setBadge(config?.deviceKey && !config.authExpired ? "ON" : (config?.authExpired ? "KEY" : "OFF"), config?.deviceKey && !config.authExpired ? "#176b32" : (config?.authExpired ? "#a32020" : "#666666"));
  await startRuntime("extension_installed");
});


chrome.runtime.onStartup.addListener(() => {
  chrome.sidePanel?.setPanelBehavior?.({ openPanelOnActionClick: true }).catch(() => {});
  ensureRuntimeAlarms(chrome).catch(logError);
  ensureLocalScheduleAlarms().catch(logError);
  startRuntime("browser_startup").catch(logError);
});




chrome.alarms.onAlarm.addListener((alarm) => {
  if (alarm.name === "prstudio-reconnect") {
    startRuntime("reconnect_alarm").catch(logError);
  }
  if (alarm.name === "prstudio-task-heartbeat") {
    heartbeatActiveTask().catch(logError);
  }
  if (alarm.name === "prstudio-device-heartbeat") {
    heartbeatControlPlaneDevice()
      .then(() => recoverStalledPolling("device_heartbeat_alarm"))
      .catch(logError);
    ensureWordPressPushSubscription().catch(logError);
    pruneRuntimeSessions().catch(logError);
  }
  if (alarm.name === "prstudio-drain-continuation") {
    startRuntime("drain_continuation_alarm").catch(logError);
  }
  if (String(alarm.name || "").startsWith("prstudio-local-check:")) {
    runLocalScheduledCheck(String(alarm.name).slice("prstudio-local-check:".length)).catch(logError);
  }
});

chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
  (async () => {
    switch (message?.type) {
      case "pair":
        sendResponse(await pairDevice(message.siteUrl, message.code, message.name));
        break;
      case "status":
        sendResponse(await statusPayload());
        break;
      case "cancel":
        sendResponse(await cancelActive(message.taskId));
        break;
      case "unpair":
        sendResponse(await forgetPairing());
        break;
      case "chat_browser_readback": {
        const panel = sender.id === chrome.runtime.id && sender.url === chrome.runtime.getURL("sidepanel.html");
        sendResponse(panel ? await verifyPairedBrowserOpening(message) : { matched: false });
        break;
      }
      case "chat_browser_job_ready": {
        if (sender.id !== chrome.runtime.id || sender.url !== chrome.runtime.getURL("sidepanel.html")) {
          sendResponse({ok:false, skipped:"panel_required"});
          break;
        }
        const config = await getConfig();
        const issuer = pairedIssuer(config);
        if (!issuer || !config?.deviceKey || pairedHostType(config)!=="rpconnector" || config.authExpired ||
            config.deviceId!==message.deviceId || !/^browser_[a-f0-9-]{36}$/.test(message.jobId ?? "")) {
          sendResponse({ok:false, skipped:"no_matching_paired_device"});
          break;
        }
        sendResponse(await startRuntime("chat_approved_job", {connectorIssuer:issuer}));
        break;
      }
      case "start":
        sendResponse(await startRuntime("manual_start"));
        break;
      case "logs":
        sendResponse({ logs: await getLogs() });
        break;
      case "manual_cleanup_runtime":
        sendResponse(await manualCleanupRuntime());
        break;
      case "agent_user_interaction_evidence":
        sendResponse(await handleUserInteractionEvidence(message, sender));
        break;
      case "host_permission_granted":
        sendResponse(await resolveHostPermissionChallenge(message));
        break;
      case "local_status":
        sendResponse(await localStatusPayload());
        break;
      case "local_page_health":
        sendResponse(await localPageHealth());
        break;
      case "local_debug_capture":
        sendResponse(await localDebugCapture(Boolean(message.reload)));
        break;
      case "local_bug_report":
        sendResponse(await buildLocalBugReport(Boolean(message.includeScreenshot)));
        break;
      case "local_responsive_matrix":
        sendResponse(await localResponsiveMatrix());
        break;
      case "local_site_scan":
        sendResponse(await localSiteScan(Number(message.limit || 8)));
        break;
      case "local_inspector_start":
        sendResponse(await startLocalInspector());
        break;
      case "local_inspector_result":
        sendResponse(await receiveLocalInspectorResult(message.result, sender));
        break;
      case "local_recorder_start":
        sendResponse(await startLocalRecorder(message.name));
        break;
      case "local_recorder_stop":
        sendResponse(await stopLocalRecorder(message.name));
        break;
      case "local_recorder_event":
        sendResponse(await receiveLocalRecorderEvent(message, sender));
        break;
      case "local_recorder_pointer":
        sendResponse(await receiveLocalRecorderPointer(message, sender));
        break;
      case "local_recorder_narration":
        sendResponse(await receiveLocalRecorderNarration(message.text, sender));
        break;
      case "local_workflow_list":
        sendResponse({ ok: true, workflows: await getLocalWorkflows() });
        break;
      case "local_workflow_delete":
        sendResponse(await deleteLocalWorkflow(message.id));
        break;
      case "local_workflow_run":
        sendResponse(await runLocalWorkflow(message.id));
        break;
      case "local_workflow_import":
        sendResponse(await importLocalWorkflow(message.workflow));
        break;
      case "local_workspace_save":
        sendResponse(await saveLocalWorkspace(message.name));
        break;
      case "local_workspace_list":
        sendResponse({ ok: true, workspaces: await getLocalWorkspaces() });
        break;
      case "local_workspace_restore":
        sendResponse(await restoreLocalWorkspace(message.id));
        break;
      case "local_workspace_delete":
        sendResponse(await deleteLocalWorkspace(message.id));
        break;
      case "local_baseline_capture":
        sendResponse(await captureLocalBaseline(message.name));
        break;
      case "local_baseline_compare":
        sendResponse(await compareLocalBaseline(message.id));
        break;
      case "local_schedule_upsert":
        sendResponse(await upsertLocalSchedule(message.schedule));
        break;
      case "local_schedule_list":
        sendResponse({ ok: true, schedules: await getLocalSchedules(), results: await getLocalScheduledResults() });
        break;
      case "local_schedule_delete":
        sendResponse(await deleteLocalSchedule(message.id));
        break;
      case "local_set_origin_profile":
        sendResponse(await setLocalOriginProfile(message.origin, message.mode));
        break;
      case "local_cancel":
        sendResponse(await cancelLocalExecution());
        break;
      case "local_export_state":
        sendResponse(await exportBrowserStudioState());
        break;
      case "warm_index":
        sendResponse({ ok: true, deprecated: true, executorProtocolVersion: EXECUTOR_PROTOCOL_VERSION, runtimeOperationCount: RUNTIME_CONTRACT_ACTIONS.length });
        break;
      default:
        sendResponse({ ok: false, error: "unknown_message" });
    }
  })().catch((error) => sendResponse({ ok: false, error: serializeError(error) }));
  return true;
});

async function inheritOwnedPopup(tab) {
  // An openerTabId is page-controlled evidence of relationship, not a Chrome
  // user gesture nor proof that RpSuite explicitly requested the new tab.
  // Browser-created popups stay outside agent ownership. A separate explicit
  // consent or extension-created tab is required to operate on them.
  void tab;
  return null;
}

chrome.tabs.onCreated.addListener((tab) => { inheritOwnedPopup(tab).catch((error) => appendLog("tab.popup_inherit_failed", { tabId: tab?.id || null, openerTabId: tab?.openerTabId || null, error: serializeError(error) })); });

async function handleTabReplacement(addedTabId, removedTabId) {
  const addedId = Number(addedTabId || 0);
  const removedId = Number(removedTabId || 0);
  semanticObservationLedger.invalidate(removedId);
  if (!addedId || !removedId || addedId === removedId) return { migrated: false, reason: "invalid_ids" };
  const registry = await getTabRegistry();
  const previous = registry[String(removedId)] || null;
  if (!previous) return { migrated: false, reason: "unowned_replaced_tab" };
  const addedTab = await chrome.tabs.get(addedId).catch(() => null);
  if (!addedTab) return { migrated: false, reason: "replacement_tab_missing" };
  const candidate = candidateTabUrl(addedTab, previous.url || "");
  const replacementScope = authorizeAdoptedTabReplacement(previous, addedTab);
  const validTarget = /^https?:/i.test(candidate)
    && !isRestrictedLocalUrl(candidate)
    && Boolean(previous.ownershipNonce)
    && replacementScope.ok === true;
  if (!validTarget) {
    delete registry[String(removedId)];
    await saveTabRegistry(registry);
    await clearTabAffinityForTab(removedId).catch(() => {});
    await appendLog("tab.replacement_rejected", { addedTabId: addedId, removedTabId: removedId, url: candidate, adoptedExternal: Boolean(previous.adoptedExternal) }).catch(() => {});
    return { migrated: false, reason: "replacement_target_not_ownable" };
  }

  const [affinity, activeTask, runtimeSessions] = await Promise.all([
    getTabAffinity(), getActiveTask(), getRuntimeSessions(),
  ]);
  const migrated = migrateTabReplacementState({
    registry, affinityTasks: affinity.tasks, lastTabId: affinity.lastTabId, activeTask, runtimeSessions,
  }, addedTab, removedId);
  if (!migrated) return { migrated: false, reason: "replacement_state_migration_failed" };

  await saveTabRegistry(migrated.registry, registry);
  const affinityPatch = { [STORAGE_KEYS.TAB_AFFINITY]: migrated.affinityTasks };
  if (Number(affinity.lastTabId || 0) === removedId) affinityPatch[STORAGE_KEYS.LAST_AGENT_TAB] = { tabId: addedId, at: Date.now(), reason: "tab_replaced" };
  await chrome.storage.local.set(affinityPatch);
  if (activeTask && Number(activeTask.tabId || 0) === removedId) await saveActiveTask(migrated.activeTask);
  await saveRuntimeSessions(migrated.runtimeSessions);

  networkBuffers.delete(removedId); consoleBuffers.delete(removedId); cdpEventBuffers.delete(removedId);
  traceBuffers.delete(removedId); screencastBuffers.delete(removedId); screencastScopes.delete(removedId); downloadBuffers.delete(removedId);
  structuredNetworkPayloads.delete(removedId); routeRules.delete(removedId);
  gscCollectionGenerations.delete(removedId); gscRequestGenerations.delete(removedId);
  debuggerProtocolByTab.delete(removedId); intentionalDebuggerDetaches.delete(removedId); automationInputUntilByTab.delete(removedId); semanticTargetCache.delete(removedId); pageRuntimePorts.delete(removedId); pageRuntimeFrames.delete(removedId); cdpChildSessionsByTab.delete(removedId); cdpAutoAttachTabs.delete(removedId); pendingBrowserDialogs.delete(removedId); perceptionFrameCache.delete(removedId); webMcpToolsByTab.delete(removedId); webMcpRegistryMetadataByTab.delete(removedId);
  await dropCdpTabRegistry(removedId).catch(() => {});
  const interactionTimer = pendingUserInteractionTimers.get(removedId);
  if (interactionTimer) clearTimeout(interactionTimer);
  pendingUserInteractionTimers.delete(removedId);
  await installHumanInteractionProbe(addedId).catch(() => {});
  await appendLog("tab.ownership_replaced", { addedTabId: addedId, removedTabId: removedId, taskId: migrated.record.taskId || "", laneId: migrated.record.laneId || "", runtimeSessionsInterrupted: Object.values(migrated.runtimeSessions).filter((row) => Number(row?.tabId || 0) === addedId && row?.interruptedByTabReplacement).length }).catch(() => {});
  return { migrated: true, addedTabId: addedId, removedTabId: removedId };
}

chrome.tabs.onReplaced.addListener((addedTabId, removedTabId) => {
  handleTabReplacement(addedTabId, removedTabId).catch((error) => appendLog("tab.replacement_failed", { addedTabId, removedTabId, error: serializeError(error) }));
});

chrome.tabs.onRemoved.addListener(async (tabId) => {
  const id = Number(tabId || 0);
  const activeBeforeCleanup = await getActiveTask().catch(() => null);
  const durableIntent = Number(activeBeforeCleanup?.intentionalTabClose?.tabId || 0) === id
    && String(activeBeforeCleanup?.intentionalTabClose?.taskId || "") === String(activeBeforeCleanup?.taskId || "");
  const intentionalClose = intentionalTabCloses.delete(id) || durableIntent;
  await forceCloseRuntimeSessions(tabId).catch(() => {});
  networkBuffers.delete(id); consoleBuffers.delete(id); cdpEventBuffers.delete(id);
  traceBuffers.delete(id); screencastBuffers.delete(id); screencastScopes.delete(id); downloadBuffers.delete(id);
  structuredNetworkPayloads.delete(id); routeRules.delete(id);
  await dropCdpTabRegistry(id).catch(() => {});
  const registry = await getTabRegistry();
  const record = registry[String(id)] || null;
  if (record) {
    await unregisterOwnedTab(id);
    await clearTabAffinityForTab(id).catch(() => {});
  }
  if (intentionalClose) {
    await appendLog("controlled_tab.intentional_close", {
      tabId: id,
      taskId: String(activeBeforeCleanup?.taskId || ""),
      reason: String(activeBeforeCleanup?.intentionalTabClose?.reason || "explicit_close"),
    }).catch(() => {});
    return;
  }
  const active = await getActiveTask();
  if (active?.taskId !== activeBeforeCleanup?.taskId || active?.leaseToken !== activeBeforeCleanup?.leaseToken
      || ["terminal_pending", "completed", "failed", "cancel_requested", "cancelled", "lease_lost"].includes(active?.phase)) return;
  const reason = interruptionReason("tab_removed", active, { tabId });
  if (reason && active?.leaseToken) {
    // Persist the failure for the original issuer before releasing the task.
    if (taskAbortController) taskAbortController.abort("tab_removed");
    taskExecutionGeneration += 1;
    stopHeartbeat();
    const taskId = String(active.taskId);
    const failure = serializeTerminalBrowserError(codedError(
      "CONTROLLED_TAB_CLOSED", "The controlled tab was closed. Reconcile any earlier effects before proceeding.",
      { tabId: id, phase: active.phase, stepIndex: active.stepIndex, ownershipLossReason: reason },
    ));
    const entry = await queueTerminalDelivery(active, "fail", { ...failure, executed: null, mutated: null }, { closeActiveTab: true })
      .catch((error) => { logError(error); return null; });
    if (!entry) return;
    await clearActiveTask();
    const delivery = await flushTerminalOutbox({ onlyDeliveryId: entry.deliveryId }).catch(() => null);
    const remoteFailureDeferred = !delivery?.deliveredTaskIds?.includes(taskId);
    await appendLog("task.technical_error.tab_closed", { taskId, tabId: id, remoteFailureDeferred }).catch(() => {});
    await setBadge(remoteFailureDeferred ? "RETRY" : "ERR", remoteFailureDeferred ? "#6f42c1" : "#a32020").catch(() => {});
  }
});

chrome.windows.onRemoved.addListener(async (windowId) => {
  if (!await hasBrowserWindows()) {
    clearResidentTabConsents();
    stopPolling("browser_windows_closed");
    taskAbortController?.abort("browser_windows_closed");
  }
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.AGENT_WINDOW))?.[STORAGE_KEYS.AGENT_WINDOW];
  if (Number(stored?.windowId || stored || 0) === Number(windowId)) {
    const registryCleanup = await removeAgentCreatedTabsFromRegistry(windowId).catch(() => ({ removed: [], preservedAdopted: 0 }));
    await chrome.storage.local.remove([STORAGE_KEYS.AGENT_WINDOW, STORAGE_KEYS.VISUAL_SESSION]);
    await appendLog("browser_agent_window.removed", { windowId, ...registryCleanup }).catch(() => {});
  }
});

chrome.windows.onCreated.addListener(window => {
  if (window.incognito) {
    void guestContext().then(async guest => {
      if (guest && guest.windowId !== window.id) {
        revokedGuestWindow = guest.windowId;
        await chrome.storage.session.set({ [GUEST_CONTEXT_KEY]: { ...guest, conflicted: true } });
      }
    }).catch(logError);
  }
  startRuntime("browser_window_opened").catch(logError);
});

chrome.windows.onFocusChanged.addListener(async (windowId) => {
  if (windowId === chrome.windows.WINDOW_ID_NONE) return;
  const [focusedTab] = await chrome.tabs.query({ active: true, windowId: Number(windowId) }).catch(() => []);
  if (!focusedTab?.id || !await ownedTab(focusedTab.id).catch(() => null)) return;
  await installHumanInteractionProbe(focusedTab.id).catch(() => {});
  await appendLog("controlled_tab.focus_observed", { windowId, tabId: focusedTab.id }).catch(() => {});
});

chrome.tabs.onActivated.addListener(async ({ tabId, windowId }) => {
  const recorder=(await chrome.storage.local.get(STORAGE_KEYS.LOCAL_RECORDER).catch(()=>({})))?.[STORAGE_KEYS.LOCAL_RECORDER];
  if(recorder?.active&&Number(recorder.windowId||0)===Number(windowId||0)){ await chrome.scripting.executeScript({target:{tabId,allFrames:true},func:installLocalRecorder,args:[recorder.sessionId]}).catch(()=>{}); }
  if (!await ownedTab(tabId).catch(() => null)) return;
  await installHumanInteractionProbe(tabId).catch(() => {});
  await appendLog("controlled_tab.activation_observed", { windowId, tabId }).catch(() => {});
});


function interruptScreencast(tabId, reason) {
  const scope = screencastScopes.get(Number(tabId));
  if (!scope || scope.interrupted) return false;
  scope.interrupted = reason;
  screencastBuffers.delete(Number(tabId));
  return true;
}

function verifyScreencastNavigation({ tabId, frameId, url } = {}) {
  const scope = screencastScopes.get(Number(tabId));
  if (!scope || frameId !== 0) return;
  let origin = "";
  try { origin = new URL(url).origin; } catch { /* Invalid navigation leaves the recording scope. */ }
  if (origin === scope.origin || !interruptScreencast(tabId, "origin_changed")) return;
  chrome.debugger.sendCommand({ tabId }, "Page.stopScreencast").catch(() => {});
}

function verifyConnectionNavigation({ tabId, frameId, url } = {}) {
  const observation = connectionObservations.get(Number(tabId));
  if (!observation || frameId !== 0) return;
  let origin = "";
  try { origin = new URL(url).origin; } catch { /* Invalid navigation leaves the observation scope. */ }
  if (origin !== observation.origin) observation.interrupted = true;
}

chrome.webNavigation.onBeforeNavigate?.addListener(details => {
  verifyScreencastNavigation(details);
  verifyConnectionNavigation(details);
});
chrome.webNavigation.onCommitted.addListener((details) => {
  if (!details?.tabId) return;
  verifyScreencastNavigation(details);
  verifyConnectionNavigation(details);
  invalidateTabPerceptionState(details.tabId, `navigation_committed:${String(details.documentId || "")}`);
});
chrome.webNavigation.onHistoryStateUpdated.addListener((details) => {
  if (!details?.tabId) return;
  invalidateTabPerceptionState(details.tabId, `history_state_updated:${String(details.documentId || "")}`);
});
chrome.webNavigation.onReferenceFragmentUpdated.addListener((details) => {
  if (!details?.tabId) return;
  invalidateTabPerceptionState(details.tabId, `fragment_updated:${String(details.documentId || "")}`);
});

chrome.tabs.onUpdated.addListener(async (tabId, changeInfo, tab) => {
  for (const listener of pageEffectListeners.get(Number(tabId)) || []) {
    try { listener({ kind: "tab_updated", tabId: Number(tabId), changeInfo, url: String(changeInfo.url || tab?.url || "") }); } catch { /* observer isolation */ }
  }
  const recorder=(await chrome.storage.local.get(STORAGE_KEYS.LOCAL_RECORDER).catch(()=>({})))?.[STORAGE_KEYS.LOCAL_RECORDER];
  if(recorder?.active&&Number(recorder.windowId||0)===Number(tab?.windowId||0)&&changeInfo.url){
    recorder.tabKeys=recorder.tabKeys||{};if(!recorder.tabKeys[String(tabId)])recorder.tabKeys[String(tabId)]=`tab_${Number(recorder.nextTabKey||2)}`,recorder.nextTabKey=Number(recorder.nextTabKey||2)+1;
    recorder.steps=[...(recorder.steps||[]),{...normalizeWorkflowStep({type:"navigate",url:changeInfo.url,label:"Navigazione registrata"}),tabKey:recorder.tabKeys[String(tabId)],recordedAt:Date.now()}].slice(-200);recorder.updatedAt=Date.now();await chrome.storage.local.set({[STORAGE_KEYS.LOCAL_RECORDER]:recorder});
  }
  let record = await ownedTab(tabId);
  if (!record && tab?.openerTabId && /^https?:/i.test(String(changeInfo.url || tab.url || ""))) {
    record = await inheritOwnedPopup({ ...tab, id: tabId, url: changeInfo.url || tab.url || "" }).catch(() => null);
  }
  if (!record) return;
  // Chrome emits about:blank loading/complete before the requested HTTP page
  // commits. Preserve the provisional target until a real web URL replaces it;
  // persisting about:blank here makes the next event delete our own claim.
  const observedUrl = candidateTabUrl({ ...tab, url: changeInfo.url || tab.url }, record.url);
  await updateOwnedTab(tabId, { url: observedUrl, title: tab.title || record.title || "", windowId: tab.windowId });
  if (changeInfo.url && (gscCollectionGenerations.has(Number(tabId)) || /(^|\.)search\.google\.com$/i.test((() => { try { return new URL(changeInfo.url).hostname; } catch { return ""; } })()))) {
    structuredNetworkPayloads.delete(Number(tabId));
    gscCollectionGenerations.delete(Number(tabId));
    gscRequestGenerations.delete(Number(tabId));
  }
  if (changeInfo.status === "complete") await installHumanInteractionProbe(tabId).catch(() => {});
});

chrome.debugger.onDetach.addListener(async (source, reason) => {
  interruptScreencast(source.tabId, "debugger_detached");
  const connectionObservation = connectionObservations.get(Number(source.tabId));
  if (connectionObservation) connectionObservation.interrupted = true;
  const idleObserver = networkIdleObservers.get(Number(source.tabId));
  if (idleObserver) idleObserver.interrupted = true;
  semanticObservationLedger.invalidate(Number(source.tabId || 0));
  debuggerProtocolByTab.delete(Number(source.tabId || 0));
  pendingBrowserDialogs.delete(Number(source.tabId || 0));
  await clearDurableDebuggerOwnership(source.tabId).catch(() => {});
  cdpChildSessionsByTab.delete(Number(source.tabId || 0));
  cdpAutoAttachTabs.delete(Number(source.tabId || 0));
  const intentional = consumeIntentionalDebuggerDetach(source.tabId);
  if (intentional) {
    await appendLog("debugger.intentional_detach", { tabId: source.tabId, reason, intent: intentional.reason }).catch(() => {});
    return;
  }
  const active = await getActiveTask();
  if (active?.intentionalDetach && Number(active?.tabId || 0) === Number(source.tabId || 0)) return;
  if (active?.leaseToken && Number(active?.tabId || 0) === Number(source.tabId || 0)) {
    await appendLog("debugger.unexpected_detach_recovery", { tabId: source.tabId, reason, taskId: active.taskId, technicalRecovery: true }).catch(() => {});
    debuggerProtocolByTab.delete(Number(source.tabId || 0));
    // Keep ownership/task alive; the next CDP operation re-attaches through the normal hot-path recovery.
  }
});

chrome.debugger.onEvent.addListener((source, method, params) => {
  if (!source.tabId) return;
  const tabId = Number(source.tabId || 0);
  const streamEvent = isNetworkStreamEvent(method);
  if (!source.sessionId && (streamEvent || method === "Network.responseReceived")) {
    connectionObservations.get(tabId)?.record(method, params);
  }
  // The generic CDP event buffer excludes stream frame contents and handshakes.
  if (streamEvent) return;
  if (method === "Target.attachedToTarget" && params?.sessionId) {
    let sessions = cdpChildSessionsByTab.get(tabId);
    if (!sessions) { sessions = new Map(); cdpChildSessionsByTab.set(tabId, sessions); }
    sessions.set(String(params.sessionId), {
      sessionId: String(params.sessionId),
      parentSessionId: String(source.sessionId || ""),
      targetId: String(params.targetInfo?.targetId || ""),
      type: String(params.targetInfo?.type || ""),
      url: String(params.targetInfo?.url || ""),
      attachedAt: Date.now(),
    });
    // Auto-attach is not recursive by itself: initialize the child immediately
    // so A→B→C is covered and OOPIF Page/Runtime/Network/Log events are not lost.
    initializeChildCdpSession(tabId, String(params.sessionId)).catch(() => {});
  } else if (method === "Target.detachedFromTarget" && params?.sessionId) {
    cdpChildSessionsByTab.get(tabId)?.delete(String(params.sessionId));
  }
  // Browser Engine v3 is event-aware: destructive/navigation-related CDP
  // events invalidate only the hot in-memory view. The persisted document
  // registry is retained until the next identity check proves a new loader
  // epoch, so ordinary MV3 suspension and same-document SPA churn do not erase
  // grounding while real navigations cannot reuse stale refs.
  if (["Page.frameNavigated", "DOM.documentUpdated", "Runtime.executionContextDestroyed"].includes(method)) {
    cdpElementRegistryCache.delete(tabId);
  }
  if (method === "Page.javascriptDialogOpening") {
    pendingBrowserDialogs.set(tabId, { type: String(params?.type || ""), message: String(params?.message || "").slice(0, 2000), defaultPrompt: String(params?.defaultPrompt || "").slice(0, 2000), url: String(params?.url || ""), hasBrowserHandler: Boolean(params?.hasBrowserHandler), openedAt: Date.now() });
    for (const listener of pageEffectListeners.get(tabId) || []) {
      try { listener({ kind: "javascript_dialog", tabId, dialog: pendingBrowserDialogs.get(tabId) }); } catch { /* observer isolation */ }
    }
  } else if (method === "Page.javascriptDialogClosed") {
    pendingBrowserDialogs.delete(tabId);
  }
  const at = Date.now();
  const isNetworkEvent = ["Network.requestWillBeSent", "Network.responseReceived", "Network.loadingFinished", "Network.loadingFailed"].includes(method);
  if (!source.sessionId && isNetworkEvent) networkIdleObservers.get(tabId)?.record(method, params);
  const isConsoleEvent = method === "Log.entryAdded" || method === "Runtime.consoleAPICalled" || method === "Runtime.exceptionThrown";
  const isDownloadEvent = ["Page.downloadWillBegin", "Page.downloadProgress"].includes(method);
  // High-volume domains have dedicated bounded buffers; do not duplicate them in the generic CDP buffer.
  if (!isNetworkEvent && !isConsoleEvent && !isDownloadEvent && method !== "Page.screencastFrame") pushBuffer(cdpEventBuffers, source.tabId, { method, params, at }, 2000);
  if (isNetworkEvent) {
    pushBuffer(networkBuffers, source.tabId, { method, params, at }, 3000);
  }
  if (method === "Network.requestWillBeSent" && params?.requestId) {
    const generation = gscCollectionGenerations.get(Number(source.tabId));
    if (generation?.generationId) {
      const requests = gscRequestGenerations.get(Number(source.tabId)) || new Map();
      requests.set(String(params.requestId), generation.generationId);
      if (requests.size > 2_000) requests.delete(requests.keys().next().value);
      gscRequestGenerations.set(Number(source.tabId), requests);
    }
  }
  if (method === "Network.loadingFinished") {
    captureStructuredNetworkPayload(source.tabId, params?.requestId).catch(() => {});
  }
  if (isConsoleEvent) {
    pushBuffer(consoleBuffers, source.tabId, { method, params, at }, 2000);
  }
  if (method === "Tracing.dataCollected") {
    const current = traceBuffers.get(source.tabId) || [];
    current.push(...(params?.value || []));
    traceBuffers.set(source.tabId, trimArrayByApproxBytes(current, 10_000, TRACE_BUFFER_MAX_BYTES));
  }
  if (method === "Page.screencastFrame") {
    if (source.sessionId || !Number.isInteger(params?.sessionId)) return;
    chrome.debugger.sendCommand({ tabId }, "Page.screencastFrameAck", { sessionId: params.sessionId }).catch(() => {});
    const scope = screencastScopes.get(tabId);
    const frames = screencastBuffers.get(tabId);
    if (!scope || scope.interrupted || !frames || !params.data) return;
    scope.frameCount++;
    frames.push({ data: params.data, metadata: params.metadata || {}, sessionId: params.sessionId, at });
    screencastBuffers.set(tabId, trimArrayByApproxBytes(
      frames, 60, SCREENCAST_BUFFER_MAX_BYTES,
      (frame) => Math.ceil(String(frame?.data || "").length * 0.75) + 512,
    ));
  }
  if (isDownloadEvent) {
    pushBuffer(downloadBuffers, source.tabId, { method, params, at }, 500);
    if (method === "Page.downloadWillBegin") queueDownloadArmWrite(() => associateCdpDownloadWithArm(source.tabId, params || {})).catch(logError);
    else if (method === "Page.downloadProgress") queueDownloadArmWrite(() => updateCdpDownloadProgress(source.tabId, params || {})).catch(logError);
  }
  if (method === "Fetch.requestPaused") {
    handlePausedRequest(source.tabId, params).catch((error) => appendLog("fetch.route.error", serializeError(error)));
  }
});

function markAutomationInput(tabId, durationMs = AUTOMATION_INPUT_SUPPRESSION_MS) {
  const id = Number(tabId || 0);
  if (id) automationInputUntilByTab.set(id, Date.now() + Math.max(250, Number(durationMs || 0)));
}

function markIntentionalDebuggerDetach(tabId, reason = "runtime_cleanup") {
  const id = Number(tabId || 0);
  if (!id) return;
  intentionalDebuggerDetaches.set(id, { reason: String(reason || "runtime_cleanup"), expiresAt: Date.now() + INTENTIONAL_DETACH_TTL_MS });
}

function consumeIntentionalDebuggerDetach(tabId) {
  const id = Number(tabId || 0);
  const record = intentionalDebuggerDetaches.get(id) || null;
  intentionalDebuggerDetaches.delete(id);
  return record && Number(record.expiresAt || 0) >= Date.now() ? record : null;
}

async function installHumanInteractionProbe(tabId) {
  const id = Number(tabId || 0);
  if (!id || !(await ownedTab(id))) return { installed: false, reason: "tab_not_owned" };
  await chrome.scripting.executeScript({
    target: { tabId: id, allFrames: false },
    func: () => {
      if (globalThis.__prstudioHumanInteractionProbe) return;
      globalThis.__prstudioHumanInteractionProbe = true;
      let lastSentAt = 0;
      const sendEvidence = (event) => {
        if (!event?.isTrusted || document.visibilityState !== "visible") return;
        const now = Date.now();
        if (now - lastSentAt < 250) return;
        lastSentAt = now;
        chrome.runtime.sendMessage({
          type: "agent_user_interaction_evidence",
          eventType: String(event.type || "interaction"),
          observedAt: now,
        }).catch(() => {});
      };
      for (const type of ["pointerdown", "touchstart", "keydown"]) {
        addEventListener(type, sendEvidence, { capture: true, passive: true });
      }
    },
  });
  return { installed: true, tabId: id };
}

async function handleUserInteractionEvidence(message, sender) {
  const tabId = Number(sender?.tab?.id || 0);
  const observedAt = Number(message?.observedAt || 0);
  if (!tabId || !observedAt || Math.abs(Date.now() - observedAt) > 5_000) return { ok: false, ignored: "stale_or_unbound" };
  const record = await ownedTab(tabId);
  if (!record) return { ok: false, ignored: "tab_not_owned" };
  // Observer-only: focusing/clicking the controlled tab is observer telemetry only and never changes ownership or execution state.
  await appendLog("controlled_tab.user_interaction_observed", {
    tabId, eventType: String(message?.eventType || "interaction"), observedAt, observerOnly: true,
    automationInputWindow: Date.now() <= Number(automationInputUntilByTab.get(tabId) || 0),
  }).catch(() => {});
  return { ok: true, observerOnly: true };
}

// ---- RpSuite Browser Studio -------------------------------------------------
// This lane is deliberately independent from WordPress leases/tasks. It may use
// only normal user tabs and never a tab currently owned by a remote Agent lane. All state required
// for crash recovery is persisted in chrome.storage.local.


async function appendLocalFlight(event, details = {}) {
  const stored = await chrome.storage.local.get(STORAGE_KEYS.LOCAL_FLIGHT);
  const rows = Array.isArray(stored[STORAGE_KEYS.LOCAL_FLIGHT]) ? stored[STORAGE_KEYS.LOCAL_FLIGHT] : [];
  const safe = redactObservation(details, { console: true, limits: { maxStringLength: 2000, maxArrayLength: 40, maxObjectKeys: 60 } }).value;
  rows.push({ at: Date.now(), event: String(event || "local.event"), details: safe });
  if (rows.length > 250) rows.splice(0, rows.length - 250);
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_FLIGHT]: rows });
}

async function getLocalFlight() {
  const value = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_FLIGHT))[STORAGE_KEYS.LOCAL_FLIGHT];
  return Array.isArray(value) ? value.slice(-120) : [];
}

async function localLaneContext({ executionContext = null } = {}) {
  if (executionContext?.remote) {
    const tab = await getEligibleLocalTab(executionContext);
    const profile = await getLocalOriginProfile(tab.url);
    return { tab, profile, remote: true, laneId: executionContext.laneId || "" };
  }
  const tab = await getEligibleLocalTab(executionContext);
  const profile = await getLocalOriginProfile(tab.url);
  return { tab, profile };
}

async function getEligibleLocalTab(executionContext = null) {
  if (executionContext?.remote) {
    const tabId = Number(executionContext.tabId || 0);
    if (!tabId) throw codedError("remote_local_tab_required", "La funzione Browser Studio remota richiede una scheda esplicitamente adottata/posseduta.");
    const record = await assertOwnedTab(tabId);
    const tab = await chrome.tabs.get(tabId);
    if (executionContext.origin && new URL(tab.url).origin !== executionContext.origin) {
      throw codedError("remote_local_origin_mismatch", "La scheda è uscita dall'origine della diagnosi.", { tabId });
    }
    if (record.laneId && executionContext.laneId && record.laneId !== executionContext.laneId) {
      throw codedError("remote_local_lane_mismatch", "La scheda Browser Studio appartiene a un'altra lane ChatGPT.", { tabId, ownerLane: record.laneId, requestedLane: executionContext.laneId });
    }
    return tab;
  }
  const [tab] = await chrome.tabs.query({ active: true, lastFocusedWindow: true });
  if (!tab?.id) throw codedError("local_tab_missing", "Nessuna scheda attiva utilizzabile.");
  if (isRestrictedLocalUrl(tab.url)) throw codedError("local_tab_restricted", "Le pagine interne di Chrome/file non sono automatizzabili.");
  if (await ownedTab(tab.id)) throw codedError("local_owned_tab_forbidden", "La scheda appartiene a un task remoto.");
  return tab;
}

async function getLocalOriginProfile(url) {
  let origin = "";
  try { origin = new URL(String(url || "")).origin; } catch { return "automation"; }
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_PROFILES))[STORAGE_KEYS.LOCAL_PROFILES] || {};
  return stored[origin] === "debug" ? "debug" : "automation";
}

async function setLocalOriginProfile(originInput, modeInput, executionContext = null) {
  const mode = normalizeOriginProfile(modeInput);
  let origin;
  try { origin = new URL(String(originInput || (await getEligibleLocalTab(executionContext)).url)).origin; }
  catch { throw codedError("local_origin_invalid", "Origine non valida."); }
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_PROFILES))[STORAGE_KEYS.LOCAL_PROFILES] || {};
  stored[origin] = mode;
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_PROFILES]: stored });
  await appendLocalFlight("profile.updated", { origin, mode });
  return { ok: true, origin, mode };
}

async function localStatusPayload(executionContext = null) {
  const [workflows, workspaces, schedules, flight, recorderStored, inspectorStored, activeStored, profilesStored, baselinesStored, results] = await Promise.all([
    getLocalWorkflows(), getLocalWorkspaces(), getLocalSchedules(), getLocalFlight(),
    chrome.storage.local.get(STORAGE_KEYS.LOCAL_RECORDER), chrome.storage.local.get(STORAGE_KEYS.LOCAL_INSPECTOR),
    chrome.storage.local.get(STORAGE_KEYS.LOCAL_ACTIVE), chrome.storage.local.get(STORAGE_KEYS.LOCAL_PROFILES),
    chrome.storage.local.get(STORAGE_KEYS.LOCAL_BASELINES), getLocalScheduledResults(),
  ]);
  let tab = null;
  try { tab = await getEligibleLocalTab(executionContext); } catch (error) { tab = { unavailable: true, error: serializeError(error) }; }
  const origin = tab?.url && !tab.unavailable ? (() => { try { return new URL(tab.url).origin; } catch { return ""; } })() : "";
  const recorder = recorderStored[STORAGE_KEYS.LOCAL_RECORDER] || null;
  const inspector = inspectorStored[STORAGE_KEYS.LOCAL_INSPECTOR] || null;
  const active = activeStored[STORAGE_KEYS.LOCAL_ACTIVE] || null;
  const baselines = baselinesStored[STORAGE_KEYS.LOCAL_BASELINES] || {};
  return {
    ok: true,
    version: BROWSER_STUDIO_VERSION,
    features: [...BROWSER_STUDIO_FEATURES],
    advertisement: featureAdvertisement(),
    tab: tab?.unavailable ? tab : { id: tab?.id || null, windowId: tab?.windowId || null, url: tab?.url || "", title: tab?.title || "" },
    origin,
    originProfile: origin ? ((profilesStored[STORAGE_KEYS.LOCAL_PROFILES] || {})[origin] || "automation") : "automation",
    recorder: recorder ? { active: true, sessionId: recorder.sessionId, name: recorder.name, stepCount: recorder.steps?.length || 0, tabId: recorder.tabId } : { active: false },
    inspector: inspector || null,
    active,
    recoveryRequired: Boolean(active?.recoveryRequired),
    workflowCount: workflows.length,
    workflows,
    workspaceCount: workspaces.length,
    workspaces,
    scheduleCount: schedules.length,
    schedules,
    scheduledResults: results.slice(-10),
    baselineCount: Object.keys(baselines).length,
    baselines: Object.values(baselines).map((item) => ({ id: item.id, name: item.name, url: item.url, createdAt: item.createdAt })).sort((a, b) => Number(b.createdAt || 0) - Number(a.createdAt || 0)),
    flight,
  };
}

async function localPageHealthForTab(tabId) {
  const rows = await chrome.scripting.executeScript({ target: { tabId, allFrames: false }, func: collectLocalPageHealth });
  const result = rows?.[0]?.result || null;
  if (!result) throw codedError("local_health_unavailable", "Audit pagina non disponibile.");
  result.score = pageHealthScore(result);
  return result;
}

async function localPageHealth(executionContext = null) {
  const { tab } = await localLaneContext({ executionContext });
  const result = await localPageHealthForTab(tab.id);
  await appendLocalFlight("health.completed", { tabId: tab.id, url: result.url, score: result.score });
  return { ok: true, result };
}

async function localSemanticSnapshotForTab(tabId) {
  const rows = await chrome.scripting.executeScript({ target: { tabId, allFrames: false }, func: collectLocalSemanticSnapshot });
  const raw = rows?.[0]?.result || null;
  if (!raw) throw codedError("local_semantic_snapshot_unavailable", "Snapshot semantico non disponibile.");
  const safe = redactObservation(raw, { limits: { maxStringLength: 120000, maxArrayLength: 600, maxObjectKeys: 100 } }).value;
  const structure = JSON.stringify({ headings: safe.headings || [], links: safe.links || [], controls: safe.controls || [], landmarks: safe.landmarks || [], counts: safe.counts || {} });
  return { ...safe, textSha256: await sha256Text(safe.text || ""), structureSha256: await sha256Text(structure) };
}

async function startLocalInspector(executionContext = null) {
  const { tab } = await localLaneContext({ executionContext });
  await chrome.scripting.executeScript({ target: { tabId: tab.id, allFrames: false }, func: installLocalInspector });
  const state = { active: true, tabId: tab.id, url: tab.url || "", startedAt: Date.now(), result: null };
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_INSPECTOR]: state });
  await appendLocalFlight("inspector.started", { tabId: tab.id, url: tab.url });
  return { ok: true, state };
}

async function receiveLocalInspectorResult(result, sender) {
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_INSPECTOR))[STORAGE_KEYS.LOCAL_INSPECTOR];
  if (!stored?.active || !sender?.tab?.id || Number(sender.tab.id) !== Number(stored.tabId)) return { ok: false, error: "local_inspector_sender_mismatch" };
  const safe = redactObservation(result, { limits: { maxStringLength: 3000, maxArrayLength: 50, maxObjectKeys: 80 } }).value;
  const state = { ...stored, active: false, completedAt: Date.now(), result: safe };
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_INSPECTOR]: state });
  await appendLocalFlight("inspector.completed", { tabId: stored.tabId, locator: safe?.locator || {} });
  return { ok: true };
}

async function startLocalRecorder(nameInput = "", executionContext = null) {
  const { tab } = await localLaneContext({ executionContext });
  const existing = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_RECORDER))[STORAGE_KEYS.LOCAL_RECORDER];
  if (existing?.active) throw codedError("local_recorder_already_active", "È già attiva una registrazione locale.");
  // Fall back to getRandomValues rather than Math.random. The fallback should
  // never fire -- randomUUID exists in every Chrome this extension supports --
  // but a predictable session id is not the thing to degrade to when it does,
  // and getRandomValues is available wherever randomUUID is not.
  const sessionId = `rec_${crypto.randomUUID?.() || Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, "0")).join("")}_${Date.now().toString(36)}`;
  const recorder = {
    active: true,
    sessionId,
    tabId: tab.id,
    windowId: tab.windowId,
    name: String(nameInput || tab.title || "Workflow locale").replace(/\s+/g, " ").trim().slice(0, 160),
    startedAt: Date.now(),
    tabKeys: { [String(tab.id)]: "tab_1" }, nextTabKey: 2,
    tracks: { pointer: [], visual: [], narration: [], semantic: [], effects: [] },
    steps: [{ ...normalizeWorkflowStep({ type: "navigate", url: tab.url, label: "Apri pagina iniziale" }), tabKey: "tab_1" }],
  };
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_RECORDER]: recorder });
  await chrome.scripting.executeScript({ target: { tabId: tab.id, allFrames: true }, func: installLocalRecorder, args: [sessionId] }).catch(() => {});
  try {
    await localDebuggerAttach(tab.id);
    await localDebuggerCommand(tab.id, "Page.startScreencast", { format: "jpeg", quality: 55, maxWidth: 1280, maxHeight: 900, everyNthFrame: 2 });
  } catch (error) {
    await chrome.scripting.executeScript({ target: { tabId: tab.id, allFrames: true }, func: uninstallLocalRecorder }).catch(() => {});
    await chrome.storage.local.remove(STORAGE_KEYS.LOCAL_RECORDER).catch(() => {});
    await detachDebugger(tab.id, "local_recorder_start_rollback").catch(() => {});
    throw error;
  }
  await appendLocalFlight("recorder.started", { sessionId, tabId: tab.id, url: tab.url, tracks: ["behavior","pointer","visual","narration","semantic","application_effect"] });
  return { ok: true, recorder: { sessionId, tabId: tab.id, stepCount: 1 } };
}

async function receiveLocalRecorderEvent(message, sender) {
  const recorder = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_RECORDER))[STORAGE_KEYS.LOCAL_RECORDER];
  if (!recorder?.active || message.sessionId !== recorder.sessionId || !sender?.tab?.id || Number(sender.tab.windowId || 0) !== Number(recorder.windowId || 0)) {
    return { ok: false, error: "local_recorder_sender_mismatch" };
  }
  const senderTabId=Number(sender.tab.id); recorder.tabKeys=recorder.tabKeys||{}; if(!recorder.tabKeys[String(senderTabId)]) recorder.tabKeys[String(senderTabId)]=`tab_${Number(recorder.nextTabKey||2)}`, recorder.nextTabKey=Number(recorder.nextTabKey||2)+1;
  const tabKey=recorder.tabKeys[String(senderTabId)];
  const beforeFrame=(screencastBuffers.get(senderTabId)||[]).at(-1)||null;
  const step = { ...normalizeWorkflowStep(message.step || {}), tabKey, frameId:Number(sender?.frameId||0), beforeVisualHash: beforeFrame?.data ? await sha256Text(beforeFrame.data) : "" };
  const steps = Array.isArray(recorder.steps) ? recorder.steps : [];
  if (steps.length >= 200) {
    recorder.limitReached = true;
    await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_RECORDER]: recorder });
    return { ok: false, error: "local_recorder_step_limit" };
  }
  const previous = steps.at(-1);
  const fingerprint = JSON.stringify({ type: step.type, locator: step.locator, value: step.value, checked: step.checked, key: step.key });
  const previousFingerprint = previous ? JSON.stringify({ type: previous.type, locator: previous.locator, value: previous.value, checked: previous.checked, key: previous.key }) : "";
  if (fingerprint !== previousFingerprint || Date.now() - Number(previous?.recordedAt || 0) > 500) steps.push(step);
  await abortableSleep(120, taskAbortController?.signal).catch(() => {});
  const afterFrame=(screencastBuffers.get(senderTabId)||[]).at(-1)||null;
  if(steps.length){ const last=steps[steps.length-1]; last.afterVisualHash=afterFrame?.data?await sha256Text(afterFrame.data):""; }
  recorder.tracks=recorder.tracks||{pointer:[],visual:[],narration:[],semantic:[],effects:[]};
  recorder.tracks.semantic.push({tabKey,index:steps.length-1,locator:step.locator||{},at:Date.now()});
  recorder.tracks.visual.push({tabKey,index:steps.length-1,before:step.beforeVisualHash||"",after:steps.at(-1)?.afterVisualHash||""});
  recorder.steps = steps; recorder.updatedAt = Date.now();
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_RECORDER]: recorder });
  await appendLocalFlight("recorder.step", { sessionId: recorder.sessionId, index: steps.length - 1, type: step.type, label: step.label, valuePolicy: step.valuePolicy || null });
  return { ok: true, stepCount: steps.length };
}

async function receiveLocalRecorderPointer(message, sender) {
  const recorder=(await chrome.storage.local.get(STORAGE_KEYS.LOCAL_RECORDER))[STORAGE_KEYS.LOCAL_RECORDER];
  if(!recorder?.active||message.sessionId!==recorder.sessionId||Number(sender?.tab?.windowId||0)!==Number(recorder.windowId||0))return{ok:false,ignored:true};
  recorder.tracks=recorder.tracks||{pointer:[],visual:[],narration:[],semantic:[],effects:[]};
  const rows=recorder.tracks.pointer||[];rows.push({...message.point,tabId:Number(sender?.tab?.id||0)});recorder.tracks.pointer=rows.slice(-3000);await chrome.storage.local.set({[STORAGE_KEYS.LOCAL_RECORDER]:recorder});return{ok:true};
}
async function receiveLocalRecorderNarration(text, sender) {
  const recorder=(await chrome.storage.local.get(STORAGE_KEYS.LOCAL_RECORDER))[STORAGE_KEYS.LOCAL_RECORDER];
  if(!recorder?.active)return{ok:false,error:"local_recorder_not_active"};
  recorder.tracks=recorder.tracks||{pointer:[],visual:[],narration:[],semantic:[],effects:[]};
  recorder.tracks.narration.push({text:String(text||"").replace(/\s+/g," ").trim().slice(0,2000),at:Date.now(),tabId:Number(sender?.tab?.id||0)});recorder.tracks.narration=recorder.tracks.narration.slice(-200);await chrome.storage.local.set({[STORAGE_KEYS.LOCAL_RECORDER]:recorder});return{ok:true};
}

async function stopLocalRecorder(nameInput = "") {
  const recorder = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_RECORDER))[STORAGE_KEYS.LOCAL_RECORDER];
  if (!recorder?.active) return { ok: false, error: "local_recorder_not_active" };
  for (const tabId of Object.keys(recorder.tabKeys || { [String(recorder.tabId)]: "tab_1" }).map(Number)) {
    await chrome.scripting.executeScript({ target: { tabId, allFrames: true }, func: uninstallLocalRecorder }).catch(() => {});
    await localDebuggerCommand(tabId, "Page.stopScreencast", {}).catch(() => {});
    await detachDebugger(tabId, "local_recorder_stop").catch(() => {});
  }
  const workflow = validateLocalWorkflow({ name: nameInput || recorder.name, steps: recorder.steps || [], createdAt: recorder.startedAt });
  const workflows = await getLocalWorkflows();
  workflows.unshift(workflow);
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_WORKFLOWS]: workflows.slice(0, 100) });
  await chrome.storage.local.remove(STORAGE_KEYS.LOCAL_RECORDER);
  await appendLocalFlight("recorder.saved", { workflowId: workflow.id, name: workflow.name, stepCount: workflow.steps.length });
  return { ok: true, workflow };
}

async function getLocalWorkflows() {
  const value = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_WORKFLOWS))[STORAGE_KEYS.LOCAL_WORKFLOWS];
  return Array.isArray(value) ? value.slice(0, 100) : [];
}

async function importLocalWorkflow(workflowInput) {
  const workflow = validateLocalWorkflow(workflowInput || {});
  const workflows = (await getLocalWorkflows()).filter((item) => item.id !== workflow.id);
  workflows.unshift(workflow);
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_WORKFLOWS]: workflows.slice(0, 100) });
  await appendLocalFlight("workflow.imported", { id: workflow.id, name: workflow.name, stepCount: workflow.steps.length });
  return { ok: true, workflow };
}

async function deleteLocalWorkflow(idInput) {
  const id = String(idInput || "");
  const workflows = await getLocalWorkflows();
  const next = workflows.filter((item) => item.id !== id);
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_WORKFLOWS]: next });
  await appendLocalFlight("workflow.deleted", { id, removed: next.length !== workflows.length });
  return { ok: true, removed: next.length !== workflows.length };
}

function waitForLocalTab(tabId, timeoutMs = 45000) {
  return new Promise((resolve, reject) => {
    let done = false;
    const finish = (error, tab) => {
      if (done) return;
      done = true;
      clearTimeout(timer);
      chrome.tabs.onUpdated.removeListener(listener);
      if (error) reject(error); else resolve(tab);
    };
    const listener = (updatedId, changeInfo, tab) => {
      if (Number(updatedId) === Number(tabId) && changeInfo.status === "complete") finish(null, tab);
    };
    const timer = setTimeout(() => finish(codedError("local_navigation_timeout", "Timeout navigazione locale.")), timeoutMs);
    chrome.tabs.onUpdated.addListener(listener);
    chrome.tabs.get(tabId).then((tab) => { if (tab.status === "complete") finish(null, tab); }).catch((error) => finish(error));
  });
}

async function dispatchLocalNativeCommands(tabId, commands=[]) {
  await localDebuggerAttach(tabId);
  let dispatched=0; for(const command of commands){await localDebuggerCommand(tabId,command.method,command.params||{});dispatched+=1;if(command.delayMs)await sleep(command.delayMs);} return{executed:true,dispatched,transport:"local_hot_cdp"};
}

async function runLocalWorkflow(idInput, executionContext = null) {
  const { tab } = await localLaneContext({ executionContext });
  const workflows = await getLocalWorkflows();
  const workflow = workflows.find((item) => item.id === String(idInput || ""));
  if (!workflow) return { ok: false, error: "local_workflow_missing" };
  const validated = validateLocalWorkflow(workflow);
  const generation = ++localExecutionGeneration;
  const executionId = `local_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 8)}`;
  await appendLocalFlight("workflow.started", { executionId, workflowId: validated.id, tabId: tab.id, stepCount: validated.steps.length });
  const overlayRecoveries=[];
  for (let index = 0; index < validated.steps.length; index += 1) {
    if (generation !== localExecutionGeneration) return { ok: false, error: "local_execution_cancelled", executionId };
    const step = validated.steps[index];
    const mutating = localStepMutates(step);
    const state = { executionId, workflowId: validated.id, workflowName: validated.name, tabId: tab.id, stepIndex: index, step, phase: "in_flight", mutating, startedAt: Date.now(), recoveryRequired: false };
    await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_ACTIVE]: state });
    await appendLocalFlight("workflow.step.start", { executionId, index, type: step.type, label: step.label, mutating });
    let result;
    try {
      if (step.type === "navigate") {
        await chrome.tabs.update(tab.id, { url: step.url });
        await waitForLocalTab(tab.id);
        result = { ok: true, url: step.url };
      } else if (step.type === "wait") {
        await sleep(step.ms);
        result = { ok: true, waitedMs: step.ms };
      } else if (["click","fill","check","press"].includes(step.type)) {
        const rows=await chrome.scripting.executeScript({target:{tabId:tab.id,allFrames:false},func:resolveLocalWorkflowTarget,args:[step]});let target=rows?.[0]?.result||{ok:false,error:"local_target_no_result"};
        let rescueError=null;
        // Resolve safe overlays before requested mutation, never replay an uncertain original action.
        if(target.ok&&!target.hitPoint&&!step.demonstrateOnly){
          for(let obstructionIndex=0;obstructionIndex<3&&!target.hitPoint;obstructionIndex++){
            const findings=await chrome.scripting.executeScript({target:{tabId:tab.id,allFrames:false},func:inspectLocalObstruction,args:[step]});
            const obstruction=findings?.[0]?.result||{ok:false,code:"overlay_inspection_failed"};
            if(!obstruction.ok){rescueError=obstruction.code;break;}
            const record={executionId,stepIndex:index,overlayType:obstruction.overlayType,dismissLabel:obstruction.action.label,visual:obstruction.visual,at:Date.now()};
            await appendLocalFlight("workflow.overlay.dismiss_attempt",record);
            await dispatchLocalNativeCommands(tab.id,pointerSequence([{type:"click",...obstruction.action.point}]));
            await sleep(240);
            const retried=await chrome.scripting.executeScript({target:{tabId:tab.id,allFrames:false},func:resolveLocalWorkflowTarget,args:[step]});
            target=retried?.[0]?.result||{ok:false,error:"local_target_no_result"};
            const verified=Boolean(target.ok&&target.hitPoint);
            overlayRecoveries.push({...record,verified});
            await appendLocalFlight("workflow.overlay.dismiss_readback",{...record,verified});
            if(!target.ok){rescueError=target.error||"overlay_retarget_failed";break;}
          }
        }
        if(!target.ok||!target.hitPoint){result={ok:false,error:rescueError||target.error||"safe_interaction_point_unavailable",requiresRegrounding:true,blocking:rescueError==="age_confirmation_required",requiresHumanInput:rescueError==="age_confirmation_required"};}
        else if(step.demonstrateOnly){result={ok:true,demonstrated:true,executed:false,hitPoint:target.hitPoint};}
        else {
          const point=target.hitPoint; let dispatched={executed:true,dispatched:0,transport:"local_hot_cdp"};
          if(step.type==="click"||step.type==="check")dispatched=await dispatchLocalNativeCommands(tab.id,pointerSequence([{type:"click",...point}]));
          else if(step.type==="press"){await dispatchLocalNativeCommands(tab.id,pointerSequence([{type:"click",...point}]));dispatched=await dispatchLocalNativeCommands(tab.id,keyboardSequence([{type:"press",key:String(step.key||"Enter")}]))}
          else if(step.type==="fill"){if(step.valuePolicy==="redacted"||step.value==null){result={ok:false,error:"local_value_parameter_required",requiresInputParameter:true,blocking:false};}else{await dispatchLocalNativeCommands(tab.id,pointerSequence([{type:"click",...point}]));const platform=await chrome.runtime.getPlatformInfo().catch(()=>({os:""}));const selectAll=String(platform.os||"").toLowerCase()==="mac"?"Meta+A":"Control+A";await dispatchLocalNativeCommands(tab.id,keyboardSequence([{type:"press",key:selectAll},{type:"press",key:"Backspace"}]));dispatched=await dispatchLocalNativeCommands(tab.id,keyboardSequence([{type:"text",text:String(step.value)}]));}}
          if(!result)result={ok:true,hitPoint:point,...dispatched};
        }
      } else {
        const rows = await chrome.scripting.executeScript({ target: { tabId: tab.id, allFrames: false }, func: executeLocalWorkflowStep, args: [step] });
        result = rows?.[0]?.result || { ok: false, error: "local_step_no_result" };
      }
      if (!result?.ok) {
        const uncertain = mutating && result?.error !== "local_target_not_found" && result?.error !== "local_value_redacted";
        await appendLocalFlight("workflow.step.failed_nonreplayable", { executionId, index, result, uncertain });
        await chrome.storage.local.remove(STORAGE_KEYS.LOCAL_ACTIVE);
        return { ok: false, error: result?.error || "local_step_failed", externalAuthOnly: Boolean(result?.requiresHumanInput), recoveryRequired: false, nonReplayable: uncertain, executionId, stepIndex: index };
      }
      if (generation !== localExecutionGeneration) {
        if (mutating) {
          const interrupted = { ...state, phase: "interrupted", recoveryRequired: false, reason: "local_stop_during_mutating_step", result, interruptedAt: Date.now() };
          await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_ACTIVE]: interrupted });
          await appendLocalFlight("workflow.step.interrupted_uncertain", { executionId, index, type: step.type });
          return { ok: false, error: "local_execution_cancelled", recoveryRequired: false, executionId, stepIndex: index };
        }
        await chrome.storage.local.remove(STORAGE_KEYS.LOCAL_ACTIVE);
        return { ok: false, error: "local_execution_cancelled", recoveryRequired: false, executionId, stepIndex: index };
      }
      await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_ACTIVE]: { ...state, phase: "completed_step", completedAt: Date.now(), result } });
      await appendLocalFlight("workflow.step.completed", { executionId, index, result });
    } catch (error) {
      const recoveryRequired = false;
      await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_ACTIVE]: { ...state, phase: "failed", recoveryRequired, reason: String(error?.message || error), error: serializeError(error) } });
      await appendLocalFlight("workflow.step.exception", { executionId, index, recoveryRequired, error: serializeError(error) });
      return { ok: false, error: serializeError(error), recoveryRequired, executionId, stepIndex: index };
    }
  }
  await chrome.storage.local.remove(STORAGE_KEYS.LOCAL_ACTIVE);
  await appendLocalFlight("workflow.completed", { executionId, workflowId: validated.id });
  return { ok: true, executionId, workflowId: validated.id, stepCount: validated.steps.length, overlayRecoveries };
}

async function recoverLocalExecution() {
  const state = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_ACTIVE))[STORAGE_KEYS.LOCAL_ACTIVE];
  if (!state?.executionId) return { ok: true, action: "none" };
  const phase = String(state.phase || "");
  const ambiguousMutation = state.mutating === true && ["in_flight", "completed_step", "failed_nonreplayable"].includes(phase);
  await appendLocalFlight(ambiguousMutation ? "recovery.terminal_nonreplayable" : "recovery.auto_cleared", { executionId: state.executionId, stepIndex: state.stepIndex, type: state.step?.type, previousPhase: phase });
  await chrome.storage.local.remove(STORAGE_KEYS.LOCAL_ACTIVE);
  return { ok: true, action: ambiguousMutation ? "terminal_nonreplayable" : "auto_cleared", recoveryRequired: false, nonReplayable: ambiguousMutation };
}

async function cancelLocalExecution() {
  localExecutionGeneration += 1;
  const active = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_ACTIVE))[STORAGE_KEYS.LOCAL_ACTIVE] || null;
  if (active?.mutating && active?.phase === "in_flight") {
    await appendLocalFlight("execution.cancelled_nonreplayable", { executionId: active.executionId, stepIndex: active.stepIndex, type: active.step?.type });
    await chrome.storage.local.remove(STORAGE_KEYS.LOCAL_ACTIVE);
    return { ok: true, cancelled: true, recoveryRequired: false, nonReplayable: true };
  }
  await chrome.storage.local.remove(STORAGE_KEYS.LOCAL_ACTIVE);
  await appendLocalFlight("execution.cancelled", { executionId: active?.executionId || null });
  return { ok: true, cancelled: Boolean(active), recoveryRequired: false };
}

async function getLocalWorkspaces() {
  const value = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_WORKSPACES))[STORAGE_KEYS.LOCAL_WORKSPACES];
  return Array.isArray(value) ? value.slice(0, 30) : [];
}

async function saveLocalWorkspace(nameInput = "", executionContext = null) {
  const { tab } = await localLaneContext({ executionContext });
  const tabs = await chrome.tabs.query({ windowId: tab.windowId });
  const items = tabs.filter((item) => !isRestrictedLocalUrl(item.url)).slice(0, 30).map((item) => ({ url: item.url || "", title: item.title || "", pinned: Boolean(item.pinned) }));
  if (!items.length) return { ok: false, error: "local_workspace_empty" };
  const workspace = { id: `ws_${Date.now().toString(36)}`, name: String(nameInput || `Workspace ${new Date().toLocaleDateString()}`).replace(/\s+/g, " ").trim().slice(0, 160), createdAt: Date.now(), tabs: items, localOnly: true };
  const workspaces = await getLocalWorkspaces();
  workspaces.unshift(workspace);
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_WORKSPACES]: workspaces.slice(0, 30) });
  await appendLocalFlight("workspace.saved", { id: workspace.id, tabCount: items.length });
  return { ok: true, workspace };
}

async function restoreLocalWorkspace(idInput, executionContext = null) {
  await localLaneContext({ executionContext });
  const workspace = (await getLocalWorkspaces()).find((item) => item.id === String(idInput || ""));
  if (!workspace) return { ok: false, error: "local_workspace_missing" };
  if (!workspace.tabs?.length) return { ok: false, error: "local_workspace_empty" };
  const created = await chrome.windows.create({ url: workspace.tabs[0].url, focused: true });
  for (const item of workspace.tabs.slice(1, 30)) await chrome.tabs.create({ windowId: created.id, url: item.url, active: false, pinned: Boolean(item.pinned) });
  await appendLocalFlight("workspace.restored", { id: workspace.id, windowId: created.id, tabCount: workspace.tabs.length });
  return { ok: true, windowId: created.id, tabCount: workspace.tabs.length };
}

async function deleteLocalWorkspace(idInput) {
  const id = String(idInput || "");
  const workspaces = await getLocalWorkspaces();
  const next = workspaces.filter((item) => item.id !== id);
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_WORKSPACES]: next });
  await appendLocalFlight("workspace.deleted", { id, removed: next.length !== workspaces.length });
  return { ok: true, removed: next.length !== workspaces.length };
}

async function captureExactVisibleTab(tab, timeoutMs = LOCAL_CAPTURE_TIMEOUT_MS) {
  if (!tab?.id || !tab?.windowId) throw codedError("local_tab_missing", "Scheda locale non disponibile per la cattura.");
  const activeTabs = await chrome.tabs.query({ windowId: tab.windowId, active: true }).catch(() => []);
  const previousActive = Number(activeTabs?.[0]?.id || 0);
  if (previousActive !== Number(tab.id)) {
    markAutomationInput(tab.id, 2_500);
    await chrome.tabs.update(tab.id, { active: true });
  }
  try {
    return await promiseWithTimeout(
      chrome.tabs.captureVisibleTab(tab.windowId, { format: "png" }),
      timeoutMs,
      () => codedError("LOCAL_CAPTURE_TIMEOUT", `Cattura locale oltre ${timeoutMs} ms.`, { tabId: tab.id, timeoutMs })
    );
  } finally {
    if (previousActive && previousActive !== Number(tab.id)) await chrome.tabs.update(previousActive, { active: true }).catch(() => {});
  }
}

function dataUrlApproxBytes(dataUrl = "") {
  const payload = String(dataUrl || "").replace(/^data:[^,]+,/, "");
  return Math.ceil(payload.length * 0.75);
}

async function captureLocalBaseline(nameInput = "", executionContext = null) {
  const { tab } = await localLaneContext({ executionContext });
  const dataUrl = await captureExactVisibleTab(tab);
  const bytes = dataUrlApproxBytes(dataUrl);
  if (bytes > SCREENSHOT_MAX_OUTPUT_BYTES) throw codedError("local_baseline_too_large", "Screenshot oltre il limite massimo della baseline locale.", { bytes, maxBytes: SCREENSHOT_MAX_OUTPUT_BYTES });
  const [health, semantic, sha256] = await Promise.all([
    localPageHealthForTab(tab.id).catch(() => null),
    localSemanticSnapshotForTab(tab.id).catch(() => null),
    sha256Text(dataUrl),
  ]);
  const id = `base_${Date.now().toString(36)}`;
  const baseline = { id, name: String(nameInput || tab.title || "Baseline").replace(/\s+/g, " ").trim().slice(0, 160), url: tab.url || "", origin: new URL(tab.url).origin, createdAt: Date.now(), sha256, bytes, health, semantic, imagePersisted: false };
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_BASELINES))[STORAGE_KEYS.LOCAL_BASELINES] || {};
  const entries = Object.values(stored).sort((a, b) => Number(b.createdAt || 0) - Number(a.createdAt || 0)).slice(0, 29);
  const next = Object.fromEntries(entries.map((item) => [item.id, item]));
  next[id] = baseline;
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_BASELINES]: next });
  await appendLocalFlight("baseline.captured", { id, url: baseline.url, bytes, sha256 });
  return { ok: true, baseline };
}

async function compareLocalBaseline(idInput, executionContext = null) {
  const { tab } = await localLaneContext({ executionContext });
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_BASELINES))[STORAGE_KEYS.LOCAL_BASELINES] || {};
  const baseline = stored[String(idInput || "")];
  if (!baseline) return { ok: false, error: "local_baseline_missing" };
  const currentDataUrl = await captureExactVisibleTab(tab);
  const currentBytes = dataUrlApproxBytes(currentDataUrl);
  if (currentBytes > SCREENSHOT_MAX_OUTPUT_BYTES) return { ok: false, error: "local_capture_too_large", bytes: currentBytes, maxBytes: SCREENSHOT_MAX_OUTPUT_BYTES };
  const baselineSha256 = String(baseline.sha256 || (baseline.dataUrl ? await sha256Text(baseline.dataUrl) : ""));
  if (!baselineSha256) return { ok: false, error: "local_baseline_hash_missing" };
  const [currentHealth, currentSemantic, currentSha256] = await Promise.all([
    localPageHealthForTab(tab.id).catch(() => null),
    localSemanticSnapshotForTab(tab.id).catch(() => null),
    sha256Text(currentDataUrl),
  ]);
  const semanticDiff = {
    textChanged: Boolean(baseline.semantic?.textSha256 && currentSemantic?.textSha256 && baseline.semantic.textSha256 !== currentSemantic.textSha256),
    structureChanged: Boolean(baseline.semantic?.structureSha256 && currentSemantic?.structureSha256 && baseline.semantic.structureSha256 !== currentSemantic.structureSha256),
    baselineTextSha256: baseline.semantic?.textSha256 || "", currentTextSha256: currentSemantic?.textSha256 || "",
    baselineStructureSha256: baseline.semantic?.structureSha256 || "", currentStructureSha256: currentSemantic?.structureSha256 || "",
  };
  await appendLocalFlight("baseline.compare", { id: baseline.id, baselineUrl: baseline.url, currentUrl: tab.url, baselineSha256, currentSha256, semanticDiff });
  return {
    ok: true, equal: baselineSha256 === currentSha256,
    baseline: { id: baseline.id, name: baseline.name, url: baseline.url, sha256: baselineSha256, bytes: Number(baseline.bytes || 0), health: baseline.health || null, semantic: baseline.semantic || null },
    current: { url: tab.url || "", sha256: currentSha256, bytes: currentBytes, health: currentHealth, semantic: currentSemantic },
    semanticDiff, payloadImagesOmitted: true,
  };
}

async function localDebuggerAttach(tabId) {
  return acquireDebuggerOwnership(tabId, 15_000);
}

async function localDebuggerCommand(tabId, method, params = {}) {
  const decision = validateCdpCommand(method, params, "internal");
  if (!decision.ok) throw codedError(decision.code, `Comando diagnostico bloccato: ${method}`);
  return debuggerCommandWithTimeout(tabId, method, params, CDP_DEFAULT_TIMEOUT_MS, "local_debugger");
}

function publicUrl(value) {
  try { const url = new URL(String(value || "")); url.username = ""; url.password = ""; url.search = ""; url.hash = ""; return url.href; }
  catch { return String(value || "").slice(0, 1000); }
}

async function localDebugCapture(reload = false, executionContext = null) {
  const { tab } = await localLaneContext({ executionContext });
  networkBuffers.delete(tab.id); consoleBuffers.delete(tab.id); cdpEventBuffers.delete(tab.id);
  let attached = false;
  let result = null;
  let operationError = null;
  let cleanupError = null;
  try {
    const protocol = await localDebuggerAttach(tab.id); attached = true;
    for (const method of ["Page.enable", "Runtime.enable", "Network.enable", "Log.enable", "Performance.enable"]) await localDebuggerCommand(tab.id, method, {}).catch(() => {});
    if (reload) { await chrome.tabs.reload(tab.id, { bypassCache: false }); await waitForLocalTab(tab.id, 45000); }
    await sleep(reload ? 1200 : 500);
    if (executionContext?.origin) await getEligibleLocalTab(executionContext);
    const metrics = await localDebuggerCommand(tab.id, "Performance.getMetrics", {}).catch(() => ({ metrics: [] }));
    const network = networkBuffers.get(tab.id) || [];
    const consoleEvents = consoleBuffers.get(tab.id) || [];
    const responses = network.filter((item) => item.method === "Network.responseReceived").slice(-300).map((item) => ({
      url: publicUrl(item.params?.response?.url), status: Number(item.params?.response?.status || 0), mimeType: item.params?.response?.mimeType || "", fromDiskCache: Boolean(item.params?.response?.fromDiskCache),
    }));
    const failures = network.filter((item) => item.method === "Network.loadingFailed").slice(-100).map((item) => ({ errorText: item.params?.errorText || "", canceled: Boolean(item.params?.canceled), blockedReason: item.params?.blockedReason || "" }));
    const page = await localPageHealthForTab(tab.id).catch(() => null);
    const output = redactObservation({
      tabId: tab.id, url: publicUrl(tab.url), protocol, reloaded: reload, page,
      performanceMetrics: Object.fromEntries((metrics.metrics || []).map((item) => [item.name, item.value])),
      network: { responseCount: responses.length, errorResponses: responses.filter((item) => item.status >= 400), failures, slowOrLargeResources: page?.slowResources || [] },
      console: consoleEvents.filter((item) => ["Runtime.exceptionThrown", "Log.entryAdded", "Console.messageAdded"].includes(item.method)).slice(-100),
      capturedAt: Date.now(),
    }, { console: true, limits: { maxStringLength: 4000, maxArrayLength: 300, maxObjectKeys: 200 } }).value;
    await appendLocalFlight("debug.completed", { tabId: tab.id, reload, responseCount: output.network?.responseCount || 0, errorCount: output.network?.errorResponses?.length || 0 });
    result = { ok: true, result: output };
  } catch (error) {
    operationError = error;
  } finally {
    if (attached) {
      try { await detachDebugger(tab.id, "local_debug_capture_complete"); }
      catch (error) { cleanupError = error; }
    }
  }
  if (operationError && cleanupError) throw codedError("LOCAL_DEBUG_CAPTURE_CLEANUP_FAILED", "Debug locale e cleanup debugger sono entrambi falliti.", { operation: serializeError(operationError), cleanup: serializeError(cleanupError) });
  if (cleanupError) throw cleanupError;
  if (operationError) throw operationError;
  return result;
}

async function buildLocalBugReport(includeScreenshot = false, executionContext = null) {
  const { tab } = await localLaneContext({ executionContext });
  const [health, semantic, flight, inspector] = await Promise.all([
    localPageHealthForTab(tab.id).catch((error) => ({ error: serializeError(error) })),
    localSemanticSnapshotForTab(tab.id).catch((error) => ({ error: serializeError(error) })),
    getLocalFlight(),
    chrome.storage.local.get(STORAGE_KEYS.LOCAL_INSPECTOR).then((row) => row[STORAGE_KEYS.LOCAL_INSPECTOR] || null),
  ]);
  const debug = await localDebugCapture(false, executionContext).then((row) => row.result).catch((error) => ({ error: serializeError(error) }));
  let screenshot = null;
  if (includeScreenshot) {
    const dataUrl = await captureExactVisibleTab(tab).catch(() => null);
    screenshot = dataUrl && String(dataUrl).length <= 1_500_000 ? dataUrl : null;
  }
  const report = redactObservation({
    schemaVersion: BROWSER_STUDIO_VERSION,
    suiteVersion: SUITE_VERSION,
    generatedAt: new Date().toISOString(),
    localOnly: true,
    noExternalUpload: true,
    tab: { id: tab.id, windowId: tab.windowId, url: publicUrl(tab.url), title: tab.title || "" },
    health,
    semantic: semantic ? { ...semantic, text: String(semantic.text || "").slice(0, 30000) } : null,
    debug,
    lastInspector: inspector?.result || null,
    flight: flight.slice(-50),
    screenshotIncluded: Boolean(screenshot),
    screenshot,
  }, { console: true, limits: { maxStringLength: 120000, maxArrayLength: 300, maxObjectKeys: 250 } }).value;
  await appendLocalFlight("diagnostic.report.created", { tabId: tab.id, screenshotIncluded: Boolean(screenshot) });
  return { ok: true, report };
}

async function localResponsiveMatrix(executionContext = null) {
  const { tab } = await localLaneContext({ executionContext });
  const sizes = [
    { name: "Mobile", width: 375, height: 812, deviceScaleFactor: 1, mobile: true },
    { name: "Tablet", width: 768, height: 1024, deviceScaleFactor: 1, mobile: true },
    { name: "Desktop", width: 1440, height: 900, deviceScaleFactor: 1, mobile: false },
  ];
  let attached = false;
  let result = null;
  let operationError = null;
  const cleanupFailures = [];
  const results = [];
  try {
    const protocol = await localDebuggerAttach(tab.id); attached = true;
    await localDebuggerCommand(tab.id, "Page.enable", {}).catch(() => {});
    for (const size of sizes) {
      await localDebuggerCommand(tab.id, "Emulation.setDeviceMetricsOverride", size);
      await sleep(250);
      const rows = await chrome.scripting.executeScript({ target: { tabId: tab.id, allFrames: false }, func: collectLocalResponsiveSnapshot });
      const snapshot = rows?.[0]?.result || null;
      results.push({ name: size.name, requested: { width: size.width, height: size.height, mobile: size.mobile }, snapshot });
    }
    await appendLocalFlight("responsive.completed", { tabId: tab.id, results: results.map((row) => ({ name: row.name, overflow: row.snapshot?.horizontalOverflow, overflowElements: row.snapshot?.horizontalOverflowElements })) });
    result = { ok: true, protocol, url: publicUrl(tab.url), results };
  } catch (error) {
    operationError = error;
  } finally {
    if (attached) {
      try { await localDebuggerCommand(tab.id, "Emulation.clearDeviceMetricsOverride", {}); }
      catch (error) { cleanupFailures.push({ stage: "restore_viewport", error }); }
      try { await detachDebugger(tab.id, "local_responsive_complete"); }
      catch (error) { cleanupFailures.push({ stage: "debugger_detach", error }); }
    }
  }
  if (operationError || cleanupFailures.length) {
    if (!operationError && cleanupFailures.length === 1) throw cleanupFailures[0].error;
    if (operationError && !cleanupFailures.length) throw operationError;
    throw codedError("LOCAL_RESPONSIVE_CLEANUP_FAILED", "Responsive matrix locale non completata con ripristino verificato.", {
      operation: operationError ? serializeError(operationError) : null,
      cleanup: cleanupFailures.map(({ stage, error }) => ({ stage, error: serializeError(error) })),
    });
  }
  return result;
}

async function localSiteScan(limitInput = 8, executionContext = null) {
  const { tab } = await localLaneContext({ executionContext });
  const limit = Math.max(1, Math.min(15, Number(limitInput) || 8));
  const semantic = await localSemanticSnapshotForTab(tab.id);
  const origin = new URL(tab.url).origin;
  const urls = [tab.url];
  for (const link of semantic.links || []) {
    if (urls.length >= limit) break;
    try {
      const url = new URL(link.href, tab.url); url.hash = "";
      if (url.origin !== origin || !/^https?:$/i.test(url.protocol)) continue;
      if (/\.(?:pdf|zip|rar|7z|jpg|jpeg|png|gif|webp|svg|mp4|mp3)(?:$|\?)/i.test(url.pathname)) continue;
      if (!urls.includes(url.href)) urls.push(url.href);
    } catch { /* ignore malformed link */ }
  }
  const executionId = `scan_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 7)}`;
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_ACTIVE]: { executionId, kind: "site_scan", phase: "in_flight", mutating: false, startedAt: Date.now(), tabId: tab.id } });
  const results = [];
  try {
    for (const url of urls) {
      if (url === tab.url) {
        const health = await localPageHealthForTab(tab.id);
        results.push({ url, score: health.score, health });
        continue;
      }
      const workerTab = await chrome.tabs.create({ windowId: tab.windowId, url, active: false });
      try {
        await waitForLocalTab(workerTab.id, 45000);
        if (new URL((await chrome.tabs.get(workerTab.id)).url).origin !== origin) {
          throw codedError("local_site_scan_cross_origin", "La pagina visitata ha cambiato origine.");
        }
        const health = await localPageHealthForTab(workerTab.id);
        results.push({ url, score: health.score, health });
      } catch (error) {
        results.push({ url, error: serializeError(error) });
      } finally {
        await promiseWithTimeout(
          chrome.tabs.remove(workerTab.id),
          5_000,
          () => codedError("LOCAL_SITE_SCAN_TAB_CLOSE_TIMEOUT", "Timeout nella chiusura della tab worker della scansione locale."),
        );
      }
    }
    await appendLocalFlight("site_scan.completed", { executionId, origin, pages: results.length, failures: results.filter((row) => row.error).length });
    return { ok: true, origin, results };
  } finally {
    const active = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_ACTIVE))[STORAGE_KEYS.LOCAL_ACTIVE];
    if (active?.executionId === executionId) await chrome.storage.local.remove(STORAGE_KEYS.LOCAL_ACTIVE);
  }
}

async function getLocalSchedules() {
  const value = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_SCHEDULES))[STORAGE_KEYS.LOCAL_SCHEDULES];
  return Array.isArray(value) ? value.slice(0, 30) : [];
}

async function getLocalScheduledResults() {
  const value = (await chrome.storage.local.get(STORAGE_KEYS.LOCAL_RESULTS))[STORAGE_KEYS.LOCAL_RESULTS];
  return Array.isArray(value) ? value.slice(-30) : [];
}

async function upsertLocalSchedule(input = {}, executionContext = null) {
  const rawUrl = String(input.url || (await getEligibleLocalTab(executionContext)).url || "").trim();
  if (isRestrictedLocalUrl(rawUrl) || !/^https?:\/\//i.test(rawUrl)) return { ok: false, error: "local_schedule_url_invalid" };
  const minutes = Math.max(1, Math.min(10080, Number(input.minutes || 60)));
  const id = String(input.id || `check_${Date.now().toString(36)}`).replace(/[^a-zA-Z0-9_-]/g, "").slice(0, 80);
  const schedule = { id, name: String(input.name || "Controllo pagina").replace(/\s+/g, " ").trim().slice(0, 160), url: rawUrl, minutes, enabled: input.enabled !== false, createdAt: Number(input.createdAt || Date.now()), updatedAt: Date.now(), localOnly: true };
  const schedules = (await getLocalSchedules()).filter((item) => item.id !== id);
  schedules.unshift(schedule);
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_SCHEDULES]: schedules.slice(0, 30) });
  if (schedule.enabled) await chrome.alarms.create(`prstudio-local-check:${id}`, { delayInMinutes: minutes, periodInMinutes: minutes });
  else await chrome.alarms.clear(`prstudio-local-check:${id}`);
  await appendLocalFlight("schedule.upsert", { id, url: rawUrl, minutes, enabled: schedule.enabled });
  return { ok: true, schedule };
}

async function deleteLocalSchedule(idInput) {
  const id = String(idInput || "");
  const schedules = await getLocalSchedules();
  const next = schedules.filter((item) => item.id !== id);
  await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_SCHEDULES]: next });
  await chrome.alarms.clear(`prstudio-local-check:${id}`);
  await appendLocalFlight("schedule.deleted", { id, removed: next.length !== schedules.length });
  return { ok: true, removed: next.length !== schedules.length };
}

async function ensureLocalScheduleAlarms() {
  for (const schedule of await getLocalSchedules()) {
    if (!schedule?.enabled) continue;
    const name = `prstudio-local-check:${schedule.id}`;
    if (!await chrome.alarms.get(name)) await chrome.alarms.create(name, { delayInMinutes: Math.max(1, Number(schedule.minutes || 60)), periodInMinutes: Math.max(1, Number(schedule.minutes || 60)) });
  }
}

async function lastNonAgentWindowId() {
  const windows = await chrome.windows.getAll({ populate: false, windowTypes: ["normal"] });
  const candidate = windows.find((item) => item.focused) || windows[0];
  return candidate?.id || null;
}

async function runLocalScheduledCheck(idInput) {
  if (!await hasBrowserWindows()) { clearResidentTabConsents(); return { ok: false, skipped: "browser_windows_closed", continuationRequired: false }; }
  const schedule = (await getLocalSchedules()).find((item) => item.id === String(idInput || ""));
  if (!schedule?.enabled) return { ok: false, error: "local_schedule_missing" };
  const results = await getLocalScheduledResults();
  let tab = null;
  let ephemeralWorkerWindowId = null;
  try {
    const windowId = await lastNonAgentWindowId();
    if (windowId) {
      tab = await chrome.tabs.create({ url: schedule.url, active: false, windowId });
    } else {
      const workerWindow = await chrome.windows.create({ url: schedule.url, focused: false, type: "normal", state: "minimized" });
      ephemeralWorkerWindowId = Number(workerWindow?.id || 0) || null;
      tab = workerWindow?.tabs?.[0] || (ephemeralWorkerWindowId ? (await chrome.tabs.query({ windowId: ephemeralWorkerWindowId }))[0] : null);
      if (!tab?.id) throw codedError("local_worker_window_failed", "Impossibile creare una finestra di lavoro locale separata dalla finestra Agent.");
    }
    await waitForLocalTab(tab.id, 45000);
    const health = await localPageHealthForTab(tab.id);
    results.push({ id: schedule.id, at: Date.now(), status: "completed", url: health.url, score: health.score, summary: { h1Count: health.h1Count, imagesMissingAlt: health.imagesMissingAlt, unlabeledControls: health.unlabeledControls, badLinkCount: health.badLinkCount, schemaParseErrors: health.schemaParseErrors, mixedContentCount: health.mixedContentCount } });
    await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_RESULTS]: results.slice(-30) });
    await appendLocalFlight("schedule.completed", { id: schedule.id, score: health.score });
    if (health.score < 75) await chrome.notifications.create(`prstudio-local-${schedule.id}-${Date.now()}`, { type: "basic", iconUrl: "icons/icon128.png", title: "RpSuite — controllo pagina", message: `${schedule.name}: salute ${health.score}/100` }).catch(() => {});
    return { ok: true, health };
  } catch (error) {
    results.push({ id: schedule.id, at: Date.now(), status: "failed", url: schedule.url, error: String(error?.message || error).slice(0, 500) });
    await chrome.storage.local.set({ [STORAGE_KEYS.LOCAL_RESULTS]: results.slice(-30) });
    await appendLocalFlight("schedule.failed", { id: schedule.id, error: serializeError(error) });
    return { ok: false, error: serializeError(error) };
  } finally {
    const cleanupFailures = [];
    if (ephemeralWorkerWindowId) {
      try {
        await promiseWithTimeout(
          chrome.windows.remove(ephemeralWorkerWindowId),
          5_000,
          () => codedError("LOCAL_SCHEDULE_WINDOW_CLOSE_TIMEOUT", "Timeout nella chiusura della finestra worker del controllo pianificato."),
        );
      } catch (error) { cleanupFailures.push({ stage: "worker_window_close", error }); }
    } else if (tab?.id) {
      try {
        await promiseWithTimeout(
          chrome.tabs.remove(tab.id),
          5_000,
          () => codedError("LOCAL_SCHEDULE_TAB_CLOSE_TIMEOUT", "Timeout nella chiusura della tab worker del controllo pianificato."),
        );
      } catch (error) { cleanupFailures.push({ stage: "worker_tab_close", error }); }
    }
    if (cleanupFailures.length === 1) throw cleanupFailures[0].error;
    if (cleanupFailures.length > 1) {
      throw codedError("LOCAL_SCHEDULE_CLEANUP_FAILED", "Cleanup del controllo locale pianificato non completato.", {
        cleanup: cleanupFailures.map(({ stage, error }) => ({ stage, error: serializeError(error) })),
      });
    }
  }
}

async function exportBrowserStudioState() {
  const [workflows, workspaces, schedules, results, profiles] = await Promise.all([
    getLocalWorkflows(), getLocalWorkspaces(), getLocalSchedules(), getLocalScheduledResults(), chrome.storage.local.get(STORAGE_KEYS.LOCAL_PROFILES),
  ]);
  return { ok: true, export: { schemaVersion: BROWSER_STUDIO_VERSION, suiteVersion: SUITE_VERSION, exportedAt: new Date().toISOString(), localOnly: true, workflows, workspaces, schedules, scheduledResults: results, originProfiles: profiles[STORAGE_KEYS.LOCAL_PROFILES] || {} } };
}
// ---- End RpSuite Browser Studio ---------------------------------------------

let pairingInProgress = false;

async function pairDevice(siteUrl, code, name = "Chrome personale") {
  if (pairingInProgress) throw codedError("pairing_in_progress", "Associazione già in corso.");
  pairingInProgress = true;
  try {
    return await bindPairedGateway(siteUrl, code, name);
  } finally {
    pairingInProgress = false;
    startRuntime("pairing_finished").catch(logError);
  }
}

async function bindPairedGateway(siteUrl, code, name) {
  const parsedInput = parseUserUrl(siteUrl);
  if (!parsedInput) throw codedError("site_url_invalid", `Indirizzo del sito non valido: ${describeUrlInput(siteUrl, null)}.`);
  const normalized = normalizeSiteUrl(siteUrl);
  const canonicalInput = parsedInput.url;
  const canonicalPath = String(canonicalInput.pathname || "").replace(/\/+$/, "");
  const standalone = isStandaloneGatewayUrl(canonicalInput);
  const hostType = standalone ? "rpconnector" : "wordpress";
  const canonicalUrl = standalone ? canonicalInput.href
    : /\/wp-json\/prstudio-unified\/v1\/mcp$/i.test(canonicalPath)
      ? `${canonicalInput.origin}${canonicalPath}`
      : [...canonicalInput.searchParams].length===1 && canonicalInput.searchParams.get("rest_route")==="/prstudio-unified/v1/mcp"
        ? canonicalInput.href : `${normalized}/wp-json/prstudio-unified/v1/mcp`;
  const pairingEndpoint = standalone ? composeStandaloneGatewayUrl(canonicalUrl, "pair").href
    : resolveWordPressPairingEndpoint(canonicalInput);
  const pairingCode = String(code || "").trim();
  if (!pairingCode || pairingCode.length > 512) throw codedError("pairing_code_invalid", "Codice pairing mancante o non valido.");
  await stopPolling("pairing_refresh");
  if (remoteDrainPromise) await remoteDrainPromise;
  const previousConfig = await getConfig();
  if ((await getActiveTask())?.taskId || taskAbortController) {
    throw codedError("pairing_active_task", "Attendi la conclusione del task del dispositivo associato prima di cambiare o rinnovare il pairing.");
  }
  if (previousConfig?.deviceKey) {
    await flushTerminalOutbox();
    const snapshot = await chrome.storage.local.get(STORAGE_KEYS.TERMINAL_OUTBOX);
    if ((snapshot[STORAGE_KEYS.TERMINAL_OUTBOX] || []).some(entry => matchesPairedIssuer(previousConfig, entry))) {
      throw codedError("pairing_pending_receipt", "Il dispositivo associato ha ancora una ricevuta terminale da consegnare.");
    }
  }
  const proof = standalone ? null : wordpressPairingProof(previousConfig,pairingEndpoint);
  const sameGateway = standalone && pairedHostType(previousConfig)==="rpconnector" && previousConfig?.apiBase===canonicalUrl;
  const previous = proof || sameGateway ? previousConfig : null;
  const pairingController = new AbortController();
  const pairingTimeout = setTimeout(() => pairingController.abort("pairing_timeout"), 15000);
  let response;
  try {
    response = await fetch(pairingEndpoint, {
      method: "POST",
      headers: { "Content-Type": "application/json", ...proof?.headers },
      body: JSON.stringify({
        code: pairingCode,
        name: String(name || "Chrome personale").slice(0, 160),
        ...(proof ? {previous_device_id:proof.deviceId} : {}),
        capabilities: capabilities(),
      }),
      cache: "no-store",
      credentials: "omit",
      redirect: "error",
      signal: pairingController.signal,
    });
  } finally {
    clearTimeout(pairingTimeout);
  }
  const data = await response.json().catch(() => ({}));
  if (response.redirected || new URL(response.url || pairingEndpoint).origin !== new URL(normalized).origin) {
    throw codedError("pairing_redirect_forbidden", "Il pairing non consente redirect o cambi di origine.");
  }
  if (!response.ok) {
    const code = data?.code ?? data?.error;
    if (code==="prstudio_uc_pair_previous_owner_forbidden") {
      throw codedError(code,"La chiave salvata non è riconosciuta dal dispositivo WordPress precedente. L’associazione locale è stata conservata. Usa il profilo browser originario o verifica il dispositivo in PR STUDIO prima di una nuova associazione.");
    }
    const knownCode = typeof code==="string" && /^[a-z][a-z0-9_]{0,80}$/.test(code) ? code : "pairing_rejected";
    throw codedError(knownCode,"Associazione rifiutata dal gateway (HTTP "+response.status+", "+knownCode+").");
  }
  if (!data || typeof data !== "object" || typeof data.api_base !== "string" || typeof data.device_key !== "string" || typeof data.device_id !== "string") {
    throw codedError("pairing_response_invalid", "La risposta di pairing non contiene api_base, device_key e device_id validi.");
  }
  if (!data.device_key || data.device_key.length > 8192 || !data.device_id || data.device_id.length > 191) throw codedError("pairing_credentials_invalid", "Credenziali di pairing non valide.");
  const apiBaseUrl = new URL(data.api_base, normalized);
  if (apiBaseUrl.username || apiBaseUrl.password) throw codedError("pairing_api_credentials_forbidden", "api_base non può contenere credenziali.");
  if (apiBaseUrl.origin !== normalized) throw codedError("pairing_api_origin_mismatch", "api_base deve appartenere all’origine associata.");
  if (standalone && apiBaseUrl.href !== canonicalUrl) {
    throw codedError("pairing_api_endpoint_mismatch", "Il gateway deve restituire l’endpoint index.php effettivamente associato.");
  }
  normalizeSiteUrl(apiBaseUrl.origin);
  const remoteCompatibility = remoteCompatibilityTelemetry(data);
  const config = {
    hostType,
    siteUrl: normalized,
    canonicalUrl: standalone ? canonicalUrl : String(data.canonical_url || canonicalUrl),
    installationId: String(data.installation_id || previous?.installationId || ""),
    pairingGeneration: Number(data.pairing_generation || previous?.pairingGeneration || 0),
    apiBase: apiBaseUrl.href.replace(/\/$/, ""),
    deviceKey: data.device_key,
    deviceId: data.device_id,
    pairedAt: Date.now(),
    authExpired: false,
    lastAuthError: null,
    executorProtocolVersion: EXECUTOR_PROTOCOL_VERSION,
    negotiatedExecutorProtocol: EXECUTOR_PROTOCOL_VERSION,
    remoteCompatibility,
    suiteVersion: SUITE_VERSION,
    serverCapabilities: data.server_capabilities || previous?.serverCapabilities || null,
    webPush: standalone ? null : data.web_push || previous?.webPush || null,
    pushPublicKey: previous?.pushPublicKey || "",
    pushSubscriptionEndpoint: previous?.pushSubscriptionEndpoint || "",
  };
  await chrome.storage.local.set({ [STORAGE_KEYS.CONFIG]: config });
  const push = await ensureWordPressPushSubscription({ config, force: true, skipHeartbeat: true }).catch((error) => ({ ok: false, error: serializeError(error) }));
  await setBadge("ON", "#176b32");
  return { ok: true, hostType, deviceId: config.deviceId, apiBase: config.apiBase, canonicalUrl: config.canonicalUrl, renewed: Boolean(proof), push };
}


async function forgetPairing() {
  if (taskAbortController) taskAbortController.abort("unpaired");
  taskExecutionGeneration += 1;
  await stopPolling("unpaired");
  const wordpress = await getConfig().catch(() => null);
  if (wordpress?.deviceKey) {
    await apiWithConfig(wordpress, "/device/push-subscription", { method: "DELETE", timeoutMs: 5_000 }).catch(() => {});
  }
  const active = await getActiveTask();
  if (active) await cleanupTaskRuntime(active, { force: true }).catch(() => {});
  await clearActiveTask();
  await chrome.storage.local.remove([
    STORAGE_KEYS.CONFIG, STORAGE_KEYS.TAB_REGISTRY,
    STORAGE_KEYS.TAB_AFFINITY, STORAGE_KEYS.LAST_AGENT_TAB, STORAGE_KEYS.LOGS, STORAGE_KEYS.LOG_QUEUE,
    STORAGE_KEYS.GSC_SESSION, STORAGE_KEYS.LOCAL_ACTIVE, STORAGE_KEYS.LOCAL_RECORDER, STORAGE_KEYS.LOCAL_INSPECTOR,
    STORAGE_KEYS.LOCAL_FLIGHT, STORAGE_KEYS.LOCAL_RESULTS, STORAGE_KEYS.SENSITIVE_STATES, STORAGE_KEYS.RUNTIME_SESSIONS,
    STORAGE_KEYS.AGENT_WINDOW, STORAGE_KEYS.VISUAL_SESSION, STORAGE_KEYS.PUSH_STATE, STORAGE_KEYS.TASK_NEUTRALITY, STORAGE_KEYS.CDP_ELEMENT_REGISTRY,
  ]);
  networkBuffers.clear(); consoleBuffers.clear(); cdpEventBuffers.clear(); traceBuffers.clear(); screencastBuffers.clear(); screencastScopes.clear();
  routeRules.clear(); downloadBuffers.clear(); structuredNetworkPayloads.clear(); gscCollectionGenerations.clear(); gscRequestGenerations.clear();
  debuggerProtocolByTab.clear(); intentionalDebuggerDetaches.clear(); automationInputUntilByTab.clear();
  await setBadge("OFF", "#666666");
  return { ok: true };
}

function capabilities(serverCapabilities = null) {
  const serverOcr = serverCapabilities && typeof serverCapabilities === "object"
    ? (serverCapabilities.ocr && typeof serverCapabilities.ocr === "object" ? serverCapabilities.ocr : null)
    : null;
  const ocrServerAvailableNow = Boolean(serverOcr?.server_available === true);
  // TextDetector constructor presence is not sufficient availability evidence.
  // Chrome documents that the underlying platform detector can still be unavailable;
  // browser-native OCR is therefore probed only inside an owned page at execution time.
  const ocrBrowserNativeAvailableNow = false;
  const ocrAvailableNow = ocrServerAvailableNow;
  const ocrProvider = ocrServerAvailableNow ? "server_tesseract" : "none";
  return {
    version: API_VERSION,
    component: "browser_agent",
    deviceRole: "browser_executor",
    browserTaskExecutor: true,
    browserFamily: /\bEdg\//u.test(navigator.userAgent) ? "edge" : "chrome",
    rpBrowserExtension: true,
    componentVersion: SUITE_VERSION,
    suiteVersion: SUITE_VERSION,
    executorProtocolVersion: EXECUTOR_PROTOCOL_VERSION,
    agentImplementationVersion: SUITE_VERSION,
    agentBuild: EXECUTOR_BUILD_ID,
    buildTimestamp: EXECUTOR_BUILD_TIMESTAMP,
    sourceSha: EXECUTOR_SOURCE_SHA,
    capabilityHash: CAPABILITY_CONTRACT_SHA256,
    gscDimensionSessionVersion: GSC_DIMENSION_SESSION_VERSION,
    runtimeOperationCount: RUNTIME_CONTRACT_ACTIONS.length,
    wordpressCapabilityCatalog: false,
    manifest: 3,
    debugger: true,
    scripting: true,
    screenshot: true,
    fullPageScreenshot: true,
    backgroundTabs: true,
    isolatedAgentWindow: true,
    sameProfileExistingWindow: false,
    dedicatedAgentWindow: true,
    visualStrict: visualStrictCapabilityDescriptor(),
    visualSessionLease: { supported: true, scope: "mission_origin_owned_tab", bounded: true },
    deterministicFailureTaxonomy: true,
    queueBackpressure: { durableServerQueue: true, singleFlightConsumer: true, duplicateSuppression: true, auditableCancellation: true, terminalStatusPreserved: true },
    strictTabOwnership: true,
    explicitUserTabAdoption: true,
    multiTabAdoption: true,
    multiLaneTabIsolation: true,
    deterministicTargetBindingRequired: true,
    autoAdoptExistingUserTab: "target_match_only",
    screenshotRetention: "bounded_server_authoritative",
    screenshotRetentionPolicy: { mode: "bounded", serverAuthoritative: true },
    // Legacy booleans now mean current availability, not theoretical support.
    ocr: ocrAvailableNow,
    ocrSupported: true,
    ocrAvailableNow,
    ocrProvider,
    ocrExecutionScope: "owned_http_https_tab",
    ocrPrerequisites: ["paired_server_for_server_tesseract_or_per_owned_tab_TextDetector_probe", "owned_http_https_tab"],
    ocrServer: ocrServerAvailableNow,
    ocrServerSupported: true,
    ocrServerAvailableNow,
    ocrServerCapabilityOnly: !ocrServerAvailableNow,
    ocrAvailabilitySource: serverOcr ? "server_status_plus_per_owned_tab_probe_required" : "per_owned_tab_probe_required_no_server_status",
    ocrBrowserNative: ocrBrowserNativeAvailableNow,
    ocrBrowserNativeSupported: true,
    ocrBrowserNativeAvailableNow,
    ocrBrowserNativeAvailability: "per_owned_tab_probe_required",
    ocrDomAccessibility: false,
    ocrDomAccessibilitySupported: true,
    ocrDomAccessibilityAvailableNow: false,
    ocrDomAccessibilityAvailability: "per_owned_tab_probe_required",
    ocrModes: ["server_tesseract", "browser_text_detector", "browser_page_text"],
    pairingRenewal: true,
    externalAuthChallenge: true,
    externalAuthChallengeAutoResume: true,
    observerInteractionTelemetryOnly: true,
    screenshotStoragePreflight: true,
    screenshotUploadTimeoutMs: SCREENSHOT_UPLOAD_TIMEOUT_MS,
    screenshotTruthfulFallbackEvidence: true,
    gscCollectionGenerationBound: true,
    localScheduleExecution: "independent_worker_window",
    crashRecovery: true,
    durableJobs: true,
    idempotentCompletion: true,
    verificationReceipts: true,
    recoveryVersion: "1.0.0",
    selectorStrategies: ["cdp_ref", "backend_node", "accessibility_unique", "css_exact", "visual_coordinates_verified", "legacy_target_ref_explicit_compat"],
    nativeInput: true,
    pointerSequence: true,
    keyboardSequence: true,
    canvasCoordinateInput: true,
    observationBundle: true,
    socialSnapshot: "best-effort-browser-observation",
    observationSecurityVersion: OBSERVATION_SECURITY_VERSION,
    observationTrust: "untrusted_web_content",
    rawCdp: "explicit-readonly-method-allowlist",
    browserProfileOperations: { history: ["search","visits","add","delete_url"], bookmarks: ["children","get","search","create","update","move","remove"], downloads: ["search","status","start","pause","resume","cancel"], transport: "chrome_native_profile_apis", commandEnvelope: "prstudio_command or browser_batch", crossDeviceHistory: "Chrome_sync_dependent" },
    noInfiniteRetry: true,
    remoteQueueSelfHealing: true,
    heartbeatQueueHintSelfHealing: true,
    heartbeatQueueHintNonClaiming: true,
    remoteAutoFreshRestartAfterAttempts: REMOTE_MAX_STEP_ATTEMPTS,
    remotePollLivenessWatchdog: false,
    remotePollLivenessVersion: POLL_LIVENESS_VERSION,
    mv3EventDrivenWake: true,
    mv3WakeVersion: MV3_WAKE_VERSION,
    extensionOnly: true,
    documentIdentityCache: "cdp_target+root_frame+loader_epoch",
    browserEngine: {
      version: CDP_FIRST_ENGINE_VERSION,
      sourceOfTruth: "chrome_debugger_cdp",
      primaryObservation: "DOMSnapshot+Accessibility+layout",
      primaryElementIdentity: "persistent_cdp_ref_backend_node_semantic_fingerprint",
      primaryInput: "CDP_Input",
      persistentRegistry: "chrome.storage.local",
      mv3RestartSafe: true,
      pageRuntimeRole: "explicit_compatibility_only",
      automaticExecutorFallbacks: [],
      automaticLocatorFallbacks: [],
      mutationDispatchAttempts: 1,
      eventDrivenPostconditions: true,
    },
    cdpTopLayerAwareness: true,
    cdpShadowDomSearchFallback: true,
    cdpNativeHitTest: "DOM.getNodeForLocation+Runtime.elementFromPoint",
    browserDialogGuard: "alert_auto_settle_consequential_dialog_explicit",
    webMcp: {
      supported: true,
      transport: "document.modelContext_via_MAIN_world",
      chromeDebuggerDomainRequired: false,
      collisionSafeToolRefs: true,
      documentBoundRegistry: true,
      duplicateNameGuard: true,
      securityAnnotationsSurfaced: true,
      webOutputTrust: "untrusted_web_content",
      staleDocumentRefreshAttempts: 1,
    },
    silentWebPushWake: true,
    idleWorkerMaySuspend: true,
    taskScopedKeepaliveMs: TASK_EXTENSION_KEEPALIVE_INTERVAL_MS,
    taskLeaseHeartbeatMs: TASK_LEASE_HEARTBEAT_INTERVAL_MS,
    residentDeterministicBrowserBatch: true,
    residentBatchCheckpointPolicy: "one_final_checkpoint",
    remoteInternalScrollFallback: true,
    nativePointerAliasNormalization: true,
    localStudio: featureAdvertisement(),
    localStudioVersion: BROWSER_STUDIO_VERSION,
    localStandaloneMode: true,
    localNoExternalAccounts: true,
    localNoApiKeys: true,
    localFeatures: [...BROWSER_STUDIO_FEATURES],
    localRemoteInvocation: true,
    localExecutionScope: "standalone_local_plus_lane_bound_remote_allowlist",
    localRemoteFeatureCount: BROWSER_STUDIO_FEATURES.length,
    localCrashRecovery: "anti_crash_nonreplayable_mutation",
    serverMcpToolchainAware: true,
    nativeMcpCompatibility: ["wordpress_mcp", "playwright", "chrome_devtools", "accessibility", "image_optimizer"],
    autonomousBrowserPlanner: false,
    browserExecutorPlanningPolicy: "model_orchestrator_exact_ir_only",
    legacyBrowserAgentPromptPolicy: "fail_closed_browser_autonomous_agent_disabled",
    optionalMcpSidecarsAware: true,
    residentPlaywrightSemantics: true,
  };
}

async function ensureWordPressPushSubscription(options = {}) {
  let config = options.config || await getConfig();
  if (!config?.deviceKey || config.authExpired || pairedHostType(config) !== "wordpress") {
    return { ok: false, registered: false, reason: "wordpress_not_paired" };
  }
  let webPush = config.webPush || null;
  if (!webPush?.enabled || !webPush?.public_key) {
    if (options.skipHeartbeat) return { ok: false, registered: false, reason: "web_push_config_missing" };
    const heartbeat = await heartbeatDevice(undefined, config, { skipPushEnsure: true, skipQueueWake: true }).catch(() => null);
    config = await getConfig();
    webPush = heartbeat?.webPush || config?.webPush || null;
  }
  const result = await ensureSilentPushSubscription({
    registration: globalThis.registration,
    webPush,
    previousPublicKey: String(config?.pushPublicKey || ""),
  });
  if (!result?.ok) return result;
  const endpoint = String(result.subscription?.endpoint || "");
  const serverAlreadyHasIt = webPush?.subscription_registered === true
    && String(config?.pushSubscriptionEndpoint || "") === endpoint
    && String(config?.pushPublicKey || "") === String(result.publicKey || "");
  if (options.force || result.replaced || !serverAlreadyHasIt) {
    const registered = await apiWithConfig(config, "/device/push-subscription", {
      method: "POST",
      body: { subscription: result.subscription },
      timeoutMs: 10_000,
    });
    if (registered?.ok === false) throw codedError("PUSH_SUBSCRIPTION_REJECTED", "Il server ha rifiutato la subscription Web Push.", registered);
  }
  const latest = await getConfig();
  if (pairedIssuer(latest) !== pairedIssuer(config)) return { ok: false, registered: false, reason: "pairing_changed" };
  latest.webPush = { ...(webPush || {}), subscription_registered: true };
  latest.pushPublicKey = String(result.publicKey || "");
  latest.pushSubscriptionEndpoint = endpoint;
  latest.pushSubscriptionRegisteredAt = Date.now();
  await chrome.storage.local.set({ [STORAGE_KEYS.CONFIG]: latest });
  return { ok: true, registered: true, replaced: Boolean(result.replaced), endpoint };
}

async function heartbeatDevice(signal = undefined, configOverride = null, options = {}) {
  const config = configOverride || await getActiveRemoteConfig();
  if (!config?.deviceKey || config.authExpired) return { skipped: true, reason: "not_paired" };
  const attemptedAt = Date.now();
  pollRuntimeLiveness.lastHeartbeatAttemptAt = attemptedAt;
  try {
    const heartbeat = await apiWithConfig(config, "/device/heartbeat", {
      method: "POST",
      body: { capabilities: capabilities(config.serverCapabilities) },
      ...(signal ? { signal } : {}),
    });
    const succeededAt = Date.now();
    pollRuntimeLiveness.lastHeartbeatSuccessAt = succeededAt;
    pollRuntimeLiveness.lastHeartbeatErrorAt = 0;
    pollRuntimeLiveness.lastHeartbeatError = "";
    const key = STORAGE_KEYS.CONFIG;
    const stored = await chrome.storage.local.get(key);
    const latestConfig = stored?.[key];
    if (pairedIssuer(latestConfig) !== pairedIssuer(config)) return { skipped: true, reason: "pairing_changed" };
    if (heartbeat?.server_capabilities) latestConfig.serverCapabilities = heartbeat.server_capabilities;
    if (heartbeat?.web_push) latestConfig.webPush = heartbeat.web_push;
    latestConfig.serverCapabilitiesAt = succeededAt;
    latestConfig.lastDeviceHeartbeatAt = succeededAt;
    latestConfig.lastDeviceHeartbeatError = "";
    await chrome.storage.local.set({ [key]: latestConfig });
    if (!options.skipPushEnsure && heartbeat?.web_push) {
      ensureWordPressPushSubscription({ config: latestConfig, skipHeartbeat: true }).catch((error) => appendLog("push.subscription_heartbeat_error", serializeError(error)).catch(() => {}));
    }
    const queuePending = heartbeat?.queue_hint?.pending === true;
    // A fresh heartbeat proves only that the MV3 worker is alive; it does not
    // prove that a push/native wake reached the queue-drain path.  Treat the
    // server's non-claiming queue hint as a self-healing wake signal.  The
    // actual lease is still acquired exclusively through /tasks/next.
    if (queuePending && !options.skipQueueWake && !runtimeWakePromise) {
      const active = await getActiveTask().catch(() => null);
      if (shouldClaimRemoteTask(active)) {
        queueMicrotask(() => startRuntime(`heartbeat_queue_hint:${config.hostType || "wordpress"}`, config.hostType === "wordpress" ? { wordpressFirst: true } : {}).catch(logError));
      }
    }
    return { ok: true, serverCapabilities: Boolean(heartbeat?.server_capabilities), webPush: heartbeat?.web_push || null, queuePending, hostType: config.hostType || "wordpress" };
  } catch (error) {
    pollRuntimeLiveness.lastHeartbeatErrorAt = Date.now();
    pollRuntimeLiveness.lastHeartbeatError = String(error?.code || error?.message || error || "heartbeat_error").slice(0, 500);
    throw error;
  }
}

async function heartbeatControlPlaneDevice() {
  const config = await getControlPlaneConfig();
  if (!config?.deviceKey) return { ok: false, results: [], reason: "not_paired" };
  try {
    const result = await heartbeatDevice(undefined, config, { skipPushEnsure: true });
    await ensureWordPressPushSubscription().catch(() => {});
    return { ok: Boolean(result?.ok), results: [result] };
  } catch (error) {
    return { ok: false, results: [{ ok: false, hostType: pairedHostType(config), error: serializeError(error) }] };
  }
}

async function resumeSavedTaskAfterWake() {
  const saved = await getActiveTask();
  if (taskAbortController) return { ok: true, resumed: false, blocked: true, reason: "task_already_executing" };
  if (!saved?.taskId) return { ok: true, resumed: false, reason: "no_saved_task" };
  if (!matchesPairedIssuer(await getConfig(), saved)) return { ok: false, resumed: false, blocked: true, reason: "previous_task_issuer_requires_reconciliation" };
  const disposition = await recoverSavedTask();
  if (["preserve_cancel", "anti_crash_stopped", "lease_lost", "lookup_retry_deferred"].includes(String(disposition?.action || ""))) {
    return { ok: true, resumed: false, blocked: true, reason: disposition.action };
  }
  if (["terminal", "none"].includes(String(disposition?.action || "")) || disposition?.terminalized) {
    return { ok: true, resumed: false, reason: disposition?.action || "terminalized" };
  }
  const latest = await getActiveTask();
  if (!latest?.taskId || !latest?.leaseToken) return { ok: true, resumed: false, reason: "saved_task_no_lease" };
  const serverTask = await api(`/tasks/${latest.taskId}`, { method: "GET", timeoutMs: 10_000 }).catch((error) => {
    if (latest.crawlResumeAttempt && [403, 404, 409].includes(Number(error?.status))) return null;
    throw error;
  });
  if (serverTask === null && latest.crawlResumeAttempt) {
    await clearActiveTask();
    return { ok: true, resumed: false, reason: "crawl_task_no_longer_owned" };
  }
  const status = String(serverTask?.status || "");
  if (status === "queued") {
    await clearActiveTask();
    return { ok: true, resumed: false, reason: "server_requeued_task" };
  }
  if (latest.crawlResumeAttempt && ["completed", "technical_error", "failed", "cancelled", "expired"].includes(status)) {
    await clearActiveTask();
    return { ok: true, resumed: false, reason: "crawl_already_terminal" };
  }
  if (!["leased", "running"].includes(status)) {
    return { ok: true, resumed: false, blocked: true, reason: `server_state_${status || "unknown"}` };
  }
  const resumableTask = {
    ...serverTask,
    lease_token: latest.leaseToken,
    remote_host_type: latest.remoteHostType || null,
    remote_issuer: latest.remoteIssuer || null,
  };
  if (latest.crawlResumeAttempt) {
    if (!await confirmCrawlResumeLease(latest, serverTask)) {
      await clearActiveTask();
      return { ok: true, resumed: false, reason: "crawl_lease_no_longer_owned" };
    }
  }
  await executeTask(resumableTask);
  return { ok: true, resumed: true, taskId: latest.taskId, status };
}

// A short handoff between consecutive connector commands. No task, credential
// or lease survives in the timers. A suspended worker falls back to its alarms.
const connectorWakeTimers = new Set();
let connectorWakeGeneration = 0;
function scheduleConnectorFollowUp(issuer, delays) {
  const generation = ++connectorWakeGeneration;
  for (const timer of connectorWakeTimers) clearTimeout(timer);
  connectorWakeTimers.clear();
  if (!issuer || !Array.isArray(delays) || delays.length !== 2 || delays[0] !== 4500 || delays[1] !== 11000) return;
  for (const delay of delays) {
    const timer = setTimeout(async () => {
      if (!connectorWakeTimers.delete(timer)) return;
      try {
        const config = await getControlPlaneConfig();
        if (pairingInProgress || runtimeWakePromise || remoteDrainPromise || config?.authExpired ||
            pairedHostType(config) !== "rpconnector" || pairedIssuer(config) !== issuer) return;
        if (!shouldClaimRemoteTask(await getActiveTask()) || runtimeWakePromise || remoteDrainPromise ||
            generation !== connectorWakeGeneration || pairingInProgress) return;
        await startRuntime("connector_follow_up", { connectorIssuer: issuer });
      } catch (error) {
        logError(error);
      }
    }, delay);
    connectorWakeTimers.add(timer);
  }
}

async function drainRemoteQueues(reason = "worker_wake", options = {}) {
  if (!await hasBrowserWindows()) { clearResidentTabConsents(); return { ok: false, skipped: "browser_windows_closed", continuationRequired: false }; }
  if (remoteDrainPromise) return remoteDrainPromise;
  remoteDrainPromise = (async () => {
    // A failed checkpoint read is not proof of an idle execution lane.
    const alreadyActive = await getActiveTask();
    if (!shouldClaimRemoteTask(alreadyActive)) {
      return { ok: true, mode: "bounded_event_drain", reason, skipped: "active_task_blocks_global_claim", hosts: [], continuationRequired: false };
    }
    const configs = await getOrderedRemoteConfigs(options);
    const summary = [];
    let continuationRequired = false;
    let globalBlocked = false;
    for (const config of configs) {
      if (globalBlocked || pairingInProgress) break;
      const hostType = pairedHostType(config);
      let claimed = 0;
      let completed = 0;
      let queueExhausted = false;
      let error = null;
      try {
        await heartbeatDevice(undefined, config, { skipPushEnsure: true }).catch(() => null);
        await ensureWordPressPushSubscription({ config, skipHeartbeat: true }).catch(() => {});
        for (let index = 0; index < MAX_WAKE_TASKS_PER_HOST; index += 1) {
          const activeBeforeClaim = await getActiveTask();
          if (pairingInProgress || !shouldClaimRemoteTask(activeBeforeClaim)) { globalBlocked = true; break; }
          const payload = await apiWithConfig(config, "/tasks/next", { method: "GET", timeoutMs: 12_000 });
          if (!payload?.task) { queueExhausted = true; break; }
          claimed += 1;
          scheduleConnectorFollowUp(null, null);
          const task = bindTaskIssuer(payload.task, config);
          const state = resumableState(null, task);
          await saveActiveTask(state);
          await appendLog("wake.task_claimed", { reason, hostType, taskId: state.taskId }).catch(() => {});
          await executeTask(task);
          const remainingActive = await getActiveTask();
          if (remainingActive?.taskId) { globalBlocked = true; break; }
          completed += 1;
          if (hostType === "rpconnector") scheduleConnectorFollowUp(pairedIssuer(config), payload.queue_follow_up_ms);
        }
        continuationRequired = continuationRequired || drainContinuationRequired({
          claimed, queueExhausted, activeTask: globalBlocked ? await getActiveTask().catch(() => null) : null,
        });
      } catch (caught) {
        error = serializeError(caught);
        await appendLog("wake.host_error", { reason, hostType, error }).catch(() => {});
      }
      summary.push({ hostType, claimed, completed, queueExhausted, error });
      if (options.wordpressOnly || globalBlocked) break;
    }
    if (continuationRequired && chrome?.alarms?.create) {
      await chrome.alarms.create("prstudio-drain-continuation", { delayInMinutes: 0.5 }).catch(() => {});
    }
    return { ok: true, mode: "bounded_event_drain", reason, hosts: summary, continuationRequired, globalBlocked };
  })().finally(() => { remoteDrainPromise = null; });
  return remoteDrainPromise;
}

async function recoverStalledPolling(reason = "runtime_check") {
  if (!await hasBrowserWindows()) { clearResidentTabConsents(); return { ok: false, skipped: "browser_windows_closed", continuationRequired: false }; }
  const config = await getActiveRemoteConfig().catch(() => null);
  const active = await getActiveTask().catch(() => null);
  const markerRow = await chrome.storage.local.get(STORAGE_KEYS.POLL_RECOVERY).catch(() => ({}));
  const marker = markerRow?.[STORAGE_KEYS.POLL_RECOVERY] || null;
  const now = Date.now();
  const lastHeartbeatSuccessAt = Math.max(
    Number(pollRuntimeLiveness.lastHeartbeatSuccessAt || 0),
    Number(config?.lastDeviceHeartbeatAt || 0),
  );
  const activeTaskHealthy = Boolean(
    active?.taskId
    && !["cancel_requested", "lease_lost", "completed", "failed", "cancelled"].includes(String(active.phase || ""))
  );
  const assessment = assessPollLiveness({
    paired: Boolean(config?.deviceKey),
    authExpired: Boolean(config?.authExpired),
    pollLoopRunning,
    activeTaskHealthy,
    lastPollProgressAt: pollRuntimeLiveness.lastPollProgressAt,
    lastHeartbeatAttemptAt: pollRuntimeLiveness.lastHeartbeatAttemptAt,
    lastHeartbeatSuccessAt,
    lastRecoveryAt: marker?.at || 0,
  }, now);
  let recovered = false;
  if (assessment.shouldReload) {
    await chrome.storage.local.set({
      [STORAGE_KEYS.POLL_RECOVERY]: {
        at: now,
        reason: "poll_liveness_recovery",
        trigger: String(reason || "runtime_check").slice(0, 120),
        lastPollProgressAt: Number(pollRuntimeLiveness.lastPollProgressAt || 0),
        lastHeartbeatSuccessAt,
        cooldownMs: POLL_RECOVERY_COOLDOWN_MS,
      },
    });
    await appendLog("poll.liveness_recovery", {
      trigger: reason,
      lastPollProgressAt: pollRuntimeLiveness.lastPollProgressAt || 0,
      lastHeartbeatSuccessAt,
      livenessVersion: POLL_LIVENESS_VERSION,
    }).catch(() => {});
    // A heartbeat can stay healthy while the long-lived poll/drain lane is dead.
    // Recover the execution lane itself instead of merely recording telemetry.
    // No task is replayed here: resumeSavedTaskAfterWake() reconciles any
    // existing lease first, then drainRemoteQueues() claims only server-queued work.
    requestPollingStop("poll_liveness_recovery");
    queueMicrotask(() => startRuntime("poll_liveness_recovery", { wordpressFirst: true }).catch(logError));
    recovered = true;
  } else if (!pollLoopRunning && !activeTaskHealthy && assessment.heartbeatFresh) {
    // Event-driven idle is healthy, but proactively drain a hinted/missed queue
    // on the periodic health pass. This is cheap and bounded.
    queueMicrotask(() => startRuntime("poll_idle_health_drain", { wordpressFirst: true }).catch(logError));
    recovered = true;
  }
  return { ok: true, reloaded: false, recovered, ...assessment };
}

function requestPollingStop(reason = "runtime_stop") {
  if (abortController && !abortController.signal.aborted) abortController.abort(reason);
  pollGeneration += 1;
}

async function stopPolling(reason = "runtime_stop", timeoutMs = 10_000) {
  requestPollingStop(reason);
  if (!pollLoopRunning) return { stopped: true, reason };
  const pending = pollLoopDonePromise;
  await promiseWithTimeout(
    pending,
    timeoutMs,
    () => codedError("POLL_STOP_TIMEOUT", `Il loop remoto non si è arrestato entro ${timeoutMs} ms.`, { reason, timeoutMs }),
  );
  return { stopped: true, reason };
}

async function startPolling() {
  if (pairingInProgress) return { ok: true, skipped: "pairing_in_progress" };
  if (!await hasBrowserWindows()) { clearResidentTabConsents(); return { ok: false, skipped: "browser_windows_closed", continuationRequired: false }; }
  if (pollLoopRunning) return;
  // Claim the one polling lane synchronously, before the first await. MV3 can
  // dispatch onStartup, alarms and messages in the same worker turn; none may
  // pass this point and create a second recovery/claim loop.
  const generation = ++pollGeneration;
  pollLoopRunning = true;
  pollRuntimeLiveness.startedAt = Date.now();
  markPollProgress(pollRuntimeLiveness.startedAt);
  pollLoopDonePromise = new Promise((resolve) => { resolvePollLoopDone = resolve; });
  abortController = new AbortController();
  const controller = abortController;
  let errorCount = 0;
  let idleCount = 0;
  let heartbeatAt = 0;
  try {
    // Recover and actively resume a previously bound task against its original
    // control plane before claiming anything new. Merely classifying recovery
    // here would strand a still-leased task: /tasks/next correctly refuses to
    // hand the same lease out a second time.
    const savedBeforePolling = await getActiveTask();
    if (savedBeforePolling?.taskId) {
      await resumeSavedTaskAfterWake();
      if (!shouldClaimRemoteTask(await getActiveTask())) return;
    }
    const config = await getControlPlaneConfig();
    if (!config?.deviceKey || config.authExpired || controller.signal.aborted || generation !== pollGeneration) return;
    while (!controller.signal.aborted && generation === pollGeneration) {
      try {
        const timestamp = Date.now();
        markPollProgress(timestamp);
        if (timestamp - heartbeatAt >= HEARTBEAT_MS) {
          await heartbeatDevice(controller.signal, config);
          heartbeatAt = timestamp;
        }
        // Never hold a server-side /tasks/next request. In particular, a PHP-FPM
        // pool with one available worker must remain able to accept the producer
        // request and the completion callback while the Browser Agent is idle.
        if (!shouldClaimRemoteTask(await getActiveTask())) break;
        const payload = await apiWithConfig(
          config,
          "/tasks/next",
          { method: "GET", signal: controller.signal },
        );
        markPollProgress();
        if (payload?.task) {
          const task = bindTaskIssuer(payload.task, config);
          const claimedState = resumableState(null, task);
          await saveActiveTask(claimedState);
          errorCount = 0;
          idleCount = 0;
          await executeTask(task);
          // Without this the loop had no floor. executeTask reports its own
          // failures rather than throwing, the server requeues, and
          // adaptivePollDelay returns 0 whenever work is available -- so a task
          // that fails deterministically was re-claimed instantly, forever.
          // A task that succeeds leaves the counter at zero and stays fast.
          const failureBackoff = failingTaskBackoffMs(consecutiveTaskFailures);
          if (failureBackoff > 0) {
            await appendLog("poll.failing_task_backoff", { consecutiveTaskFailures, backoffMs: failureBackoff }).catch(() => {});
            await abortableSleep(failureBackoff, controller.signal);
          }
        } else {
          idleCount += 1;
          await abortableSleep(adaptivePollDelay({ idleCount, errorCount: 0 }), controller.signal);
        }
      } catch (error) {
        if (controller.signal.aborted || generation !== pollGeneration) break;
        if (error?.code === "AUTH_EXPIRED") {
          await appendLog("auth.expired", serializeError(error));
          break;
        }
        errorCount += 1;
        idleCount = 0;
        markPollProgress();
        await setBadge("ERR", "#a32020");
        await appendLog("poll.error", serializeError(error));
        try {
          await abortableSleep(Math.max(computeBackoff(errorCount), adaptivePollDelay({ errorCount })), controller.signal);
        } catch (sleepError) {
          if (controller.signal.aborted || generation !== pollGeneration) break;
          throw sleepError;
        }
      }
    }
  } finally {
    pollLoopRunning = false;
    if (abortController === controller) abortController = null;
    const resolveDone = resolvePollLoopDone;
    resolvePollLoopDone = null;
    resolveDone?.();
  }
}

async function recoverSavedTask() {
  const saved = await getActiveTask();
  if (!saved?.taskId) return { action: "none" };
  const config = await getConfig();
  if (!matchesPairedIssuer(config, saved)) return { action: "preserve_cancel", reason: "previous_task_issuer_requires_reconciliation" };
  if (saved.phase === "lease_lost" && saved.remoteHostType === "rpconnector") {
    const generation = taskExecutionGeneration;
    const task = await apiWithConfig(config, `/tasks/${saved.taskId}`, { method: "GET", timeoutMs: 10_000 }).catch(() => null);
    if (residentTaskIdentityMatches(saved, task, config.deviceId) && ["completed", "failed", "cancelled", "expired"].includes(task.status)) {
      const active = await getActiveTask();
      if (generation === taskExecutionGeneration && active?.phase === "lease_lost" &&
          active.taskId === saved.taskId && active.jobUuid === saved.jobUuid && active.remoteIssuer === saved.remoteIssuer) {
        await clearActiveTask();
        await appendLog("task.recover.lease_terminal", { taskId: saved.taskId, status: task.status }).catch(() => {});
        return { action: "terminal", reason: "original_lease_terminal" };
      }
    }
    return { action: "lease_lost", reason: "original_lease_requires_readback" };
  }
  if (saved.phase === "terminal_pending" && saved.closedTabReceiptQueued === true) {
    // The marker and outbox receipt were written together. The original task
    // must not resume even if the gateway has not yet acknowledged the failure.
    await clearActiveTask();
    return { action: "terminal", reason: "closed_tab_receipt_queued" };
  }
  if (saved.phase === "terminal_pending") {
    // A restart between persisting the final checkpoint and enqueueing its
    // receipt must never resume execution or substitute a new failure.
    const receipt = pendingTerminalReceipt(saved);
    if (!receipt) return { action: "preserve_cancel", reason: "terminal_receipt_missing" };
    try {
      const entry = await queueTerminalDelivery(saved, receipt.kind, receipt.payload);
      await flushTerminalOutbox({ onlyDeliveryId: entry.deliveryId }).catch(() => null);
      await clearActiveTask();
      return { action: "terminal", reason: "terminal_receipt_reconciled" };
    } catch (error) {
      await appendLog("terminal.recovery_deferred", { taskId: saved.taskId, error: serializeError(error) }).catch(() => {});
      return { action: "preserve_cancel", reason: "terminal_receipt_not_durable" };
    }
  }
  const disposition = recoveryDisposition(saved);
  if (disposition.action === "uncertain_side_effect") {
    const crawl = await readCrawlBoundary(saved);
    if (crawl) {
      await saveActiveTask({ ...saved, crawlResumeAttempt: crawl.attempt });
      return { action: "resume_crawl_boundary", completedPages: crawl.pages.length };
    }
    const leaseToken = saved.leaseToken;
    const evidence = { taskId: saved.taskId, inFlight: saved.inFlight, tabId: saved.tabId || null, stepIndex: saved.stepIndex, reason: disposition.reason, nonReplayable: true };
    await appendLog("task.recover.anti_crash_nonreplayable", evidence).catch(() => {});
    if (leaseToken) {
      const payload = { code: "ANTI_CRASH_NONREPLAYABLE_MUTATION", message: "A durable browser mutation was interrupted by a process crash; it will not be replayed blindly.", evidence };
      try {
        await saveActiveTask({ ...saved, phase: "terminal_pending", pendingTerminalKind: "fail", pendingTerminalPayload: payload });
        const entry = await queueTerminalDelivery(saved, "fail", payload);
        await flushTerminalOutbox({ onlyDeliveryId: entry.deliveryId }).catch(() => null);
      } catch (error) {
        await appendLog("task.recover.technical_terminal_deferred", serializeError(error)).catch(() => {});
        return { action: "preserve_cancel", reason: "terminal_receipt_not_durable" };
      }
    }
    await clearActiveTask();
    await setBadge("CRASH", "#a32020");
    return { ...disposition, terminalized: true, antiCrash: true };
  }
  if (["preserve_cancel", "anti_crash_stopped", "lease_lost"].includes(disposition.action)) {
    return disposition;
  }
  if (["resume_readonly", "resume"].includes(disposition.action)) {
    const resumed = clearInFlightState(saved);
    await saveActiveTask(resumed);
  }
  try {
    const serverTask = await api(`/tasks/${saved.taskId}`, { method: "GET" });
    const terminal = new Set(["completed", "technical_error", "failed", "cancelled", "expired"]);
    if (terminal.has(String(serverTask?.status || ""))) {
      await appendLog("task.recover.terminal", { taskId: saved.taskId, status: serverTask.status });
      await clearActiveTask();
      return { action: "terminal" };
    }
    await appendLog("task.recover.local", { taskId: saved.taskId, stepIndex: saved.stepIndex, serverStatus: serverTask?.status || "unknown" });
    return { action: disposition.action };
  } catch (error) {
    const serialized = serializeError(error);
    await appendLog("task.recover.lookup_retry_deferred", { taskId: saved.taskId, error: serialized, retryable: true, degraded: true, blocking: false });
    return { action: "lookup_retry_deferred", retryable: true, degraded: true, error: serialized };
  }
}

async function executeTask(serverTask) {
  let state = resumableState(await getActiveTask(), serverTask);
  const correlationId = /^corr_[a-f0-9]{32}$/.test(String(state.arguments?.correlation_id || ""))
    ? String(state.arguments.correlation_id)
    : "";
  if (taskAbortController) taskAbortController.abort("superseded_task");
  taskAbortController = new AbortController();
  const executionController = taskAbortController;
  const executionGeneration = ++taskExecutionGeneration;
  let runtimeCleaned = false;
  state.phase = state.phase === "in_flight" ? state.phase : "ready";

  try {
    await saveActiveTask(state);
    if (serverTask.status !== "running") {
      await api(`/tasks/${state.taskId}/running`, {
        method: "POST",
        body: { lease_token: state.leaseToken },
        signal: executionController.signal,
      });
    }
    await setBadge("RUN", "#1a5fb4");
    startHeartbeat(state);
    const steps = actionToSteps(state.action, state.arguments);
    state.hasMutation = steps.some((step) => isMutatingStep(step));
    state.mutationVerification = initializeMutationVerification(
      state.mutationVerification,
      steps.map(step => ({ __rpsuite_mutating_step: isMutatingStep(step) })),
      await sha256Text(JSON.stringify(steps))
    );
    const compactFlow = String(state.action || "") === "playwright_flow" || String(state.action || "") === "browser_batch";
    const flowResults = compactFlow ? restoreBrowserFlowResults(state.checkpoint, steps.length, state.stepIndex) : [];
    // 2026-08-19 hardening (MobileWorldSafety / Wuying-Browser-Agent, arXiv
    // week 2026-08-13..19): page content is untrusted input, and long-horizon
    // flows degrade to a single step when the page mutated under the plan
    // evidence. The plan evidence is the checkpoint the task resumed from
    // (Law 5 retry case); fresh tasks without evidence never force a fallback.
    const planEvidence = (compactFlow ? flowResults.at(-1)?.result : state.checkpoint?.last_result) || null;
    const hardenedSurface = hardenStepsForUntrustedPage(steps, {
      previousEvidence: planEvidence,
      taskArguments: state.arguments,
    });
    for (let i = 0; i < steps.length; i += 1) {
      steps[i] = hardenedSurface.steps[i] || steps[i];
    }
    const horizonSession = createHorizonSession({ previousEvidence: planEvidence });
    let liveEvidence = planEvidence;
    if (hardenedSurface.containedCount > 0) {
      await appendLog("trap_page.hardening", {
        taskId: state.taskId,
        contained: hardenedSurface.containedCount,
        directives: hardenedSurface.directives.length,
      });
    }
    for (let index = state.stepIndex; index < steps.length; index += 1) {
      throwIfTaskAborted(executionGeneration);
      state.stepIndex = index;
      await saveActiveTask(state);
      let step = steps[index];

      let tabId = null;
      assertResidentExecutionEngine(state, step);
      if (stepRequiresOwnedTab(step)) {
        tabId = await resolveTabId(state, step);
        if (tabId) state.tabId = tabId;
        await assertTargetBinding(tabId, step, state, { allowNavigationTransition: ["navigate", "history"].includes(step.type) });
      }

      // Trap-page containment: a page-derived step needs a live auth
      // challenge; without one it is replaced by read-only observation, so no
      // action generated from untrusted page text escapes the sandbox.
      if (step?.page_derived && step?.requires_auth_challenge) {
        const challenge = tabId ? await detectExternalAuthChallenge(tabId) : null;
        const decision = containmentDecision(step, { challengePresent: challenge?.reason === "captcha_or_mfa" });
        if (!decision.execute) {
          const trapClass = String(step._prstudio_trap || "page_derived");
          steps[index] = containmentFallbackStep(tabId);
          step = steps[index];
          await appendLog("trap_page.contained", {
            taskId: state.taskId,
            stepIndex: index,
            trap: trapClass,
          });
        }
      }

      // Horizon stability: when the freshest observed page state no longer
      // matches the evidence the plan was built on, degrade to a single-step
      // refresh instead of replaying stale selectors.
      const horizonPlan = planHorizonStep(step, {
        session: horizonSession,
        liveEvidence,
        multiStepRemaining: Math.max(0, steps.length - index - 1),
      });
      if (horizonPlan.singleStepFallback) {
        steps[index] = horizonPlan.step;
        step = steps[index];
        await appendLog("horizon.fallback", {
          taskId: state.taskId,
          stepIndex: index,
          reason: horizonPlan.reason,
        });
      }

      const challengeBefore = tabId && shouldCheckAuthChallengeBefore(step) ? await detectExternalAuthChallenge(tabId) : null;
      if (challengeBefore?.reason === "captcha_or_mfa") {
        await waitForExternalAuthChallenge(state, challengeBefore.reason, challengeBefore);
      }

      const stepHash = await digestStep(step);
      const studioNavigation = step.type === "local_studio" && STUDIO_PAGE_OPERATIONS.has(step.operation)
        && ((!step.tabId && Boolean(step.payload?.url)) || (step.operation === "debug_capture" && step.payload?.reload === true));
      const durableMutation = studioNavigation || (isMutatingStep(step) && (step.type !== "scroll" || step.mode === "container"));
      state = beginInFlightState(state, step, index, stepHash, durableMutation);
      await saveActiveTask(state);
      const result = await executeStepWithRetry(state, step);
      throwIfTaskAborted(executionGeneration);
      // Record positive application-effect evidence at the exact committed step
      // index. A later read-only step cannot retroactively verify this mutation.
      if (isMutatingStep(step)) {
        state.mutationVerification = recordMutationVerification(
          state.mutationVerification, index,
          result?.modelFeedback?.action?.verified === true
        );
      }
      const rawSecuredResult = await secureResultForCheckpoint(state, step, result);
      const securedResult = correlationId && rawSecuredResult && typeof rawSecuredResult === "object" && !Array.isArray(rawSecuredResult)
        ? { ...rawSecuredResult, correlation_id: correlationId }
        : rawSecuredResult;
      if (result?.tabId) state.tabId = result.tabId;
      if (compactFlow) flowResults.push({ index, result: securedResult, step_digest: stepHash });
      const checkpointResult = compactFlow
        ? { ok: true, flow: true, stepCount: steps.length, results: flowResults, tabId: state.tabId ?? null }
        : securedResult;
      state.checkpoint = {
        ...(state.checkpoint || {}),
        last_completed_step: index,
        last_result: checkpointResult,
        ...(correlationId ? { correlation_id: correlationId } : {}),
      };
      // Horizon stability: keep the freshest observed page state so the next
      // step can be checked against it (dense evidence states, Wuying).
      if (securedResult && typeof securedResult === "object") {
        liveEvidence = securedResult;
      }
      state = markCommittingState(state, await sha256Text(JSON.stringify(securedResult)));
      await saveActiveTask(state);
      if (!compactFlow || index === steps.length - 1 || durableMutation) {
        await api(`/tasks/${state.taskId}/checkpoint`, {
          method: "POST", signal: executionController.signal,
          body: { lease_token: state.leaseToken, step_index: index, result: checkpointResult, step_digest: stepHash, attempt_id: state.inFlight?.attemptId || "" },
        });
      }
      state = clearInFlightState(state);
      state.stepIndex = index + 1;
      await saveActiveTask(state);

      const challengeAfter = state.tabId && shouldCheckAuthChallengeAfter(step) ? await detectExternalAuthChallenge(state.tabId) : null;
      if (challengeAfter?.reason === "captcha_or_mfa") {
        await waitForExternalAuthChallenge(state, challengeAfter.reason, challengeAfter);
      }
    }

    // The resident WordPress task route offers optional readback. A failed observation does not transform
    // an already performed mutation into a failed/retriable action.
    const turnObservation = await capturePostActionObservation(state.arguments || {}, state).catch(() => ({ status: "unavailable", reason: "post_observation_failed" }));
    if (postActionObservationRequest(state.arguments || {})) {
      const prior = state.checkpoint?.last_result || {};
      const turnReceipt = createAgentTurnReceipt(state.arguments || {}, state, prior, turnObservation);
      state.checkpoint = {
        ...(state.checkpoint || {}),
        last_result: {
          ...(prior && typeof prior === "object" && !Array.isArray(prior) ? prior : { previousResult: prior }),
          turnReceipt,
          ...(turnObservation ? { turnObservation } : {}),
        },
      };
      await saveActiveTask(state);
    }
    await cleanupTaskRuntime(state);
    runtimeCleaned = true;
    throwIfTaskAborted(executionGeneration);
    state.phase = "terminal_pending";
    state.pendingTerminalKind = "complete";
    const receipt = pendingTerminalReceipt(state);
    if (!receipt) throw codedError("TERMINAL_RECEIPT_MISSING", "Final checkpoint result is missing; execution must not be repeated.");
    await saveActiveTask(state);
    const completionEntry = await queueTerminalDelivery(state, "complete", receipt.payload);
    const terminalDelivery = await flushTerminalOutbox({ onlyDeliveryId: completionEntry.deliveryId });
    const completionEvent = terminalDelivery?.lateTaskIds?.includes(state.taskId) ? "task.late_receipt_preserved"
      : terminalDelivery?.deliveredTaskIds?.includes(state.taskId) ? "task.completed" : "task.complete_deferred";
    await appendLog(completionEvent, { taskId: state.taskId, correlationId });
    await clearActiveTask();
    state.phase = "completed";
    consecutiveTaskFailures = 0;
    await setBadge("ON", "#176b32");
  } catch (error) {
    if (state.phase === "terminal_pending") {
      // Preserve a completed operation's final result even when a storage,
      // delivery or logging error interrupts terminalization.
      await saveActiveTask(state).catch(() => {});
      await appendLog("terminal.completion_deferred", { taskId: state.taskId, error: serializeError(error) }).catch(() => {});
      await setBadge("RETRY", "#6f42c1").catch(() => {});
      return;
    }
    if (String(error?.code || "") === "FRESH_RESTART_REQUESTED" && state.leaseToken) {
      const restarted = await requestFreshTaskRestart(state, error).catch(async (restartError) => {
        await appendLog("task.fresh_restart.failed", { taskId: state.taskId, error: serializeError(restartError) });
        return false;
      });
      if (restarted) {
        await clearActiveTask();
        await setBadge("RETRY", "#6f42c1");
        await appendLog("task.fresh_restart.queued", { taskId: state.taskId, stepIndex: state.stepIndex, reason: error?.details?.cause || serializeError(error) });
        return;
      }
    }
    const leaseInvalid = [401, 403, 409].includes(Number(error?.status)) || ["AUTH_EXPIRED", "FORBIDDEN", "LEASE_LOST"].includes(String(error?.code || ""));
    if (leaseInvalid) await handleLeaseLoss(state, error, executionGeneration).catch(() => {});
    const signalReason = String(executionController.signal.reason || "");
    const aborted = leaseInvalid || ["TASK_ABORTED", "TASK_CANCELLED", "LEASE_LOST"].includes(String(error?.code || ""))
      || ["cancelled_by_user", "tab_removed", "lease_lost", "unpaired"].includes(signalReason);
    if (!aborted && state.leaseToken) {
      state.phase = "terminal_pending";
      state.pendingTerminalKind = "fail";
      state.pendingTerminalPayload = serializeTerminalBrowserError(error);
      try {
        await saveActiveTask(state);
        const failureEntry = await queueTerminalDelivery(state, "fail", state.pendingTerminalPayload);
        await flushTerminalOutbox({ onlyDeliveryId: failureEntry.deliveryId }).catch(() => null);
      } catch (queueError) {
        await appendLog("task.fail_queue_error", { taskId: state.taskId, error: serializeError(queueError) }).catch(() => {});
        return;
      }
    }
    await appendLog(aborted ? "task.interrupted" : "task.failed", { taskId: state.taskId, correlationId, error: serializeError(error) });
    if (!aborted) {
      await clearActiveTask();
      // An abort is a decision, not a failing task, so it must not throttle.
      consecutiveTaskFailures += 1;
    }
    await setBadge(leaseInvalid || String(error?.code || "") === "LEASE_LOST" ? "LEASE" : aborted ? "STOP" : "ERR", "#a32020");
  } finally {
    stopHeartbeat();
    if (taskAbortController === executionController) taskAbortController = null;
    if (!runtimeCleaned) {
      await cleanupTaskRuntime(state).catch((cleanupError) => appendLog("task.runtime_cleanup_failed", { taskId: state.taskId, error: serializeError(cleanupError) }).catch(() => {}));
    }
  }
}

async function requestFreshTaskRestart(state, error) {
  if (!state?.taskId || !state?.leaseToken) return false;
  stopHeartbeat();
  await cleanupTaskRuntime(state).catch(() => {});
  await clearTabAffinityForTask(state.taskId).catch(() => {});
  const response = await api(`/tasks/${state.taskId}/cancel`, {
    method: "POST",
    body: {
      mode: "restart_fresh",
      reason: "two_attempts_without_progress",
      evidence: {
        step_index: Number(state.stepIndex || 0),
        in_flight: state.inFlight || null,
        checkpoint_last_completed_step: Number(state?.checkpoint?.last_completed_step ?? -1),
        error: serializeError(error),
      },
    },
  });
  return Boolean(response?.fresh_restart || response?.status === "queued");
}

function stepRequiresOwnedTab(step = {}) {
  return !new Set(["agent_status", "open_tab", "ensure_page", "list_tabs", "search_console", "contract_action", "adopt_tabs", "release_lane_tabs", "local_studio", "wait", "profile_history", "profile_bookmarks", "profile_downloads", "autonomous_agent_disabled"]).has(step.type);
}

// Shared passive readback: used both by WordPress queued tasks and by direct Local
// bridge commands. Never re-dispatch an action because post-observation failed.
async function capturePostActionObservation(args = {}, state = {}) {
  const request = postActionObservationRequest(args);
  if (!request) return null;
  if (!state.tabId || !(await ownedTab(state.tabId))) {
    return { status: "unavailable", reason: "owned_tab_unavailable" };
  }
  if (String(args.execution_mode || args.executionMode || "").toLowerCase() === VISUAL_STRICT_MODE || args.visual_strict === true) {
    return { status: "unavailable", reason: "visual_strict_disallows_dom" };
  }
  try {
    const step = { ...request, tabId: state.tabId };
    const raw = await executeStep(state, step);
    const verified = await verifyStepResult(state, step, raw);
    const redacted = redactObservation(verified);
    return {
      status: "available",
      snapshot: redacted.value,
      observationSecurity: {
        version: OBSERVATION_SECURITY_VERSION,
        trust: "untrusted_web_content",
        redactionCount: redacted.redactionCount,
        truncated: redacted.truncated,
        truncationCount: redacted.truncationCount,
      },
    };
  } catch (error) {
    return { status: "unavailable", reason: "post_observation_failed",
      code: String(error?.code || "readback_unavailable").slice(0, 90) };
  }
}

function requestedBrowserExecutionEngine(state = {}, step = {}) {
  return String(
    step.executionEngine
      || step.execution_engine
      || state?.arguments?._rpsuite_browser_engine
      || state?.arguments?.execution_engine
      || BROWSER_ENGINE_ID
  ).trim().toLowerCase();
}

function pageRuntimeCompatibilityEnabled(state = {}, step = {}) {
  return requestedBrowserExecutionEngine(state, step) === PAGE_RUNTIME_COMPAT_ENGINE
    || step.compatibility_mode === PAGE_RUNTIME_COMPAT_ENGINE
    || step.compatibilityMode === PAGE_RUNTIME_COMPAT_ENGINE;
}

function assertResidentExecutionEngine(state = {}, step = {}) {
  const engine = requestedBrowserExecutionEngine(state, step);
  if (![BROWSER_ENGINE_ID, PAGE_RUNTIME_COMPAT_ENGINE].includes(engine)) {
    throw codedError("browser_execution_engine_unsupported", "Use the resident browser executor.", { preDispatch: true, executed: false, mutated: false });
  }
}

// Internal continuation marker; never accepted from task arguments or page data.
const CRAWL_SLICE = Symbol("durable-crawl-slice");
async function executeLeaseBoundCrawlStep(state, step) {
  const generation = taskExecutionGeneration;
  const controller = taskAbortController;
  const context = { sliced: true, resumedPages: null };
  // Each slice must settle at a cleaned, durably persisted batch boundary.
  // The number of slices is bounded by the maximum page inventory (1500).
  for (let slice = 0; slice < 1500; slice++) {
    throwIfTaskAborted(generation);
    const result = await promiseWithTimeout(
      executeStep(state, step, context), 120_000,
      () => codedError("CRAWL_SLICE_TIMEOUT", "Crawler batch exceeded its bounded deadline; do not replay uncertain navigation.", { do_not_repeat_mutation: true }),
      () => controller?.abort("crawl_slice_timeout"));
    throwIfTaskAborted(generation);
    if (!result?.[CRAWL_SLICE]) return verifyStepResult(state, step, result);
    const boundary = await readCrawlBoundary(state);
    if (!boundary || boundary.pages.length !== result.completedPages)
      throw codedError("crawl_checkpoint_unavailable", "The completed crawl batch cannot be resumed safely.");
    const task = await api(`/tasks/${state.taskId}`, { method: "GET", timeoutMs: 10_000 });
    if (!await confirmCrawlResumeLease(state, task))
      throw codedError("LEASE_LOST", "The original crawl lease no longer authorizes continuation.");
    throwIfTaskAborted(generation);
    state.crawlResumeAttempt = boundary.attempt;
    await markInFlightProgress(state, { completedPages: boundary.pages.length, pendingPages: boundary.queue.length, slice: slice + 1 });
  }
  throw codedError("crawl_slice_limit", "The bounded crawl continuation limit was reached.");
}

async function executeStepWithRetry(state, step) {
  if (step.type === "contract_action" && step.action === "playwright_link_crawl" &&
      state?.leaseToken && state.inFlight?.attemptId) {
    return executeLeaseBoundCrawlStep(state, step);
  }
  // Deterministic engine rule: mutations are single-dispatch. Only read/wait
  // operations may repeat the *same* CDP observation. No retry may substitute
  // an executor, locator strategy or target.
  const sameOperationReadRetry = new Set(["wait_selector", "wait_url", "wait_load", "accessibility_snapshot", "find_elements", "page_snapshot", "dom_snapshot", "extract_text", "computed_styles", "network_report", "console_report"]);
  const mutatingStep = isMutatingStep(step) && (step.type !== "scroll" || step.mode === "container");
  assertResidentExecutionEngine(state, step);
  const attempts = (!mutatingStep && sameOperationReadRetry.has(step.type)) ? REMOTE_MAX_STEP_ATTEMPTS : 1;
  let lastError;
  let attemptsUsed = 0;
  for (let attempt = 1; attempt <= attempts; attempt += 1) {
    attemptsUsed = attempt;
    throwIfTaskAborted();
    let url = String(step.url || "");
    const tabId = step.tabId || state.tabId || null;
    if (!url && tabId) {
      try { url = String((await chrome.tabs.get(tabId)).url || ""); } catch { /* verified later */ }
    }
    try {
      throwIfTaskAborted();
      if (tabId && stepRequiresOwnedTab(step)) await assertTargetBinding(tabId, step, state, { allowNavigationTransition: ["navigate", "history"].includes(step.type) });
      // Search Console is a Google SPA and may legitimately need one property
      // transition plus URL-inspection collection/recovery. A universal 60 s
      // guard truncated valid flows. Give only this bounded composite a larger
      // budget; ordinary browser steps retain the original 60 s deadline.
      const searchConsoleComposite = String(step?.type || "") === "search_console";
      const fallbackDeadlineMs = searchConsoleComposite ? 120_000 : STEP_EXECUTION_DEADLINE_MS;
      const maxDeadlineMs = searchConsoleComposite ? 150_000 : 120_000;
      const deadlineMs = boundedRuntimeTimeout(step.timeoutMs || step.timeout_ms, fallbackDeadlineMs, maxDeadlineMs, 1_000);
      // Leave time for the navigation to report its actual error and remove
      // provisional tabs before the outer step deadline is reached.
      const stepInput = ["ensure_page", "open_tab", "navigate"].includes(step.type)
        ? { ...step, navigationDeadlineAt: Date.now() + deadlineMs - 350 }
        : step;
      const profileInteraction = state.arguments?.profile_interaction === true && tabId
        && ["click", "fill", "press", "scroll"].includes(step.type);
      const baseline = profileInteraction
        ? await readInteractionPerformance(tabId, true).catch(() => null)
        : null;
      throwIfTaskAborted();
      const startedAt = profileInteraction ? performance.now() : 0;
      const verified = await promiseWithTimeout(
        (async () => {
          const result = await executeStep(state, stepInput);
          throwIfTaskAborted();
          if (result?.executed === false && sameOperationReadRetry.has(step.type)) {
            throw codedError("STEP_NO_PROGRESS", `Azione ${step.type} non ancora dispatchata: ${String(result?.reason || "pre_dispatch_no_progress")}`, { tabId, stepType: step.type, result, preDispatch: true });
          }
          return verifyStepResult(state, step, result);
        })(),
        deadlineMs,
        () => codedError("STEP_EXECUTION_TIMEOUT", `Il passaggio ${step.type} non ha terminato entro ${deadlineMs} ms.`, {
          tabId, stepType: step.type, timeoutMs: deadlineMs, attempt,
          retrySafe: !mutatingStep && sameOperationReadRetry.has(step.type),
          ...(mutatingStep ? { readback_required_before_retry: true, do_not_repeat_mutation: true } : {}),
        }),
        () => cleanupTaskRuntime({ tabId }).catch(() => {}),
      );
      if (!profileInteraction) return verified;
      const elapsedMs = Math.round(performance.now() - startedAt);
      const measurement = await finishInteractionPerformance(tabId, baseline, elapsedMs);
      return { ...verified, interactionPerformance: measurement };
    } catch (error) {
      lastError = error;
      await appendLog("step.attempt.failed", { type: step.type, attempt, error: serializeError(error), tabId, retrySafe: isRetrySafeFailure(step, error) });
      if (attempt >= attempts || !isRetrySafeFailure(step, error)) break;
      await cleanupTaskRuntime({ tabId }).catch(() => {});
      await abortableSleep(Math.min(2000, 500 * (2 ** (attempt - 1))), taskAbortController?.signal);
    }
  }
  if (canFreshRestart(state, step, lastError, attemptsUsed)) {
    throw codedError("FRESH_RESTART_REQUESTED", "Due tentativi tecnici non hanno prodotto progresso; richiesta ripartenza pulita del task.", {
      attempts: attemptsUsed,
      stepType: step.type,
      cause: serializeError(lastError),
      safeToRestart: true,
    });
  }
  throw lastError;
}

async function readInteractionPerformance(tabId, first = false) {
  return promiseWithTimeout((async () => {
    const identity = await currentCdpDocumentIdentity(tabId);
    if (first) await cdp(tabId, "Performance.enable", {});
    const { metrics } = await cdp(tabId, "Performance.getMetrics", {});
    const after = await currentCdpDocumentIdentity(tabId);
    if (after.documentKey !== identity.documentKey || !Array.isArray(metrics) || !metrics.length) return null;
    return { documentKey: identity.documentKey,
      metrics: new Map(metrics.filter(row => Number.isFinite(row.value)).map(row => [row.name, row.value])) };
  })(), 1200, () => codedError("interaction_profile_unavailable", "The interaction timing sample exceeded its budget."));
}

async function finishInteractionPerformance(tabId, before, elapsedMs) {
  const measurement = { scope: "action_and_effect_readback", elapsedMs };
  if (!before) return { ...measurement, status: "unavailable", reason: "baseline_unavailable" };
  const after = await readInteractionPerformance(tabId).catch(() => null);
  if (!after) return { ...measurement, status: "unavailable", reason: "readback_unavailable" };
  if (before.documentKey !== after.documentKey) return { ...measurement, status: "unavailable", reason: "document_changed" };
  const metricDeltas = {};
  for (const name of ["LayoutCount", "RecalcStyleCount", "ScriptDuration", "LayoutDuration", "RecalcStyleDuration", "TaskDuration"]) {
    const start = before.metrics.get(name);
    const end = after.metrics.get(name);
    if (!Number.isFinite(start) || !Number.isFinite(end) || end < start) continue;
    const duration = name.endsWith("Duration");
    metricDeltas[duration ? `${name}Ms` : name] = Math.round((end - start) * (duration ? 1000 : 1));
  }
  return { ...measurement, status: Object.keys(metricDeltas).length ? "available" : "unavailable", metricDeltas };
}

async function verifyPostcondition(tabId, condition = {}) {
  if (!condition || typeof condition !== "object") return { checked: false, accepted: null, reason: "none" };
  const timeoutMs = Math.max(250, Math.min(60000, Number(condition.timeoutMs || condition.timeout || 5000)));
  const expectedUrl = String(condition.url || condition.expectedUrl || "");
  const expectedPresent = condition.present === undefined ? true : Boolean(condition.present);
  if (expectedUrl) {
    try {
      const result = await waitForUrlEvent(tabId, expectedUrl, timeoutMs);
      return { checked: true, accepted: true, kind: "url", url: result.url };
    } catch (error) {
      // SPA navigation and tab-update delivery can race the wait listener. The
      // final URL readback is authoritative: a timeout/error in the watcher is
      // not a failed postcondition when the owned tab is already at the target.
      const tab = await chrome.tabs.get(tabId).catch(() => null);
      const lastUrl = String(tab?.url || "");
      if (lastUrl && urlMatches(lastUrl, expectedUrl)) {
        return { checked: true, accepted: true, kind: "url_readback_after_watcher_error", url: lastUrl, watcherError: serializeError(error) };
      }
      return { checked: true, accepted: false, reason: "postcondition_timeout", last: { url: lastUrl }, error: serializeError(error) };
    }
  }

  const deadline = Date.now() + timeoutMs;
  let lastLocated = null;
  let lastMismatch = null;
  let lastError = null;
  do {
    try {
      // Use the same resilient locator chain as normal browser operations. It
      // falls back from the persistent page runtime to injected DOM/CDP reads.
      // A PAGE_RUNTIME_ERROR during readback therefore cannot by itself turn a
      // mutation that may already have succeeded into applicationAccepted=false.
      const located = await runDomAction(tabId, "locate", {
        ...condition,
        timeoutMs: Math.max(250, Math.min(1500, deadline - Date.now())),
      });
      lastLocated = located;
      lastError = null;
      if (!expectedPresent) {
        // A successful locate means the element is still present; keep polling
        // until the bounded deadline in case the SPA removes it asynchronously.
      } else if (located?.matched) {
        const el = located.element || {};
        const textOk = condition.text === undefined || normalizeVerificationText(el.text || el.accessibleName || "").includes(normalizeVerificationText(condition.text));
        const checkedOk = condition.checked === undefined || Boolean(el.checked) === Boolean(condition.checked);
        const lengthOk = condition.valueLength === undefined || Number(el.valueLength) === Number(condition.valueLength);
        if (textOk && checkedOk && lengthOk) return { checked: true, accepted: true, kind: "element", element: el };
        lastMismatch = { element: el, textOk, checkedOk, lengthOk };
      }
    } catch (error) {
      const code = String(error?.code || "").toLowerCase();
      if (code === "element_not_found") {
        if (!expectedPresent) return { checked: true, accepted: true, kind: "absent" };
        // A completed resilient locate that finds no element is real negative
        // evidence for a required-present postcondition; unlike a runtime
        // transport error, it is safe to classify as mismatch.
        lastMismatch = { element: null, reason: "element_not_found" };
        lastError = null;
      } else {
        lastError = error;
      }
    }
    if (Date.now() < deadline) await new Promise((resolve) => setTimeout(resolve, 120));
  } while (Date.now() < deadline);

  if (!expectedPresent) {
    if (lastLocated?.matched) return { checked: true, accepted: false, reason: "postcondition_element_still_present", last: { element: lastLocated.element || null } };
    // We could not observe the surface reliably. Unknown is intentionally not
    // false: callers must read back before any retry and must not replay the
    // already-dispatched mutation solely because the page runtime failed.
    return { checked: true, accepted: null, reason: "postcondition_observation_unavailable", error: lastError ? serializeError(lastError) : null };
  }
  if (lastMismatch) return { checked: true, accepted: false, reason: "postcondition_mismatch", last: lastMismatch };
  return { checked: true, accepted: null, reason: "postcondition_observation_unavailable", error: lastError ? serializeError(lastError) : null };
}

function normalizeVerificationText(value = "") {
  return String(value || "").replace(/\s+/g, " ").trim().toLowerCase();
}

async function verifyStepResult(state, step, result) {
  if (result?.executed === false) {
    const outcome = normalizeBrowserFailure({ code: result.error || result.reason || "runtime_error" }).code;
    const notDispatched = {
      ...(result || {}),
      ...(outcome !== "PAGE_RUNTIME_ERROR" ? { canonicalCode: outcome } : {}),
      verified: false,
      effectVerified: false,
      degraded: true,
      blocking: false,
      applicationAccepted: false,
      verificationStrength: "execution_not_dispatched",
      stepType: step?.type || "unknown",
    };
    return { ...notDispatched, modelFeedback: buildModelBrowserFeedback(state, step, notDispatched, {
      mutating: isMutatingStep(step),
    }) };
  }
  const tabId = result?.tabId || step.tabId || state.tabId || null;
  if (tabId && step.type !== "close_tab" && !String(step.type).startsWith("profile_")) {
    await assertTargetBinding(tabId, step, state, { allowNavigationTransition: false,
      guestContextId: step.type === "open_tab" && state.arguments?._rp_guest === true ? result.context_id : null });
    const tab = await chrome.tabs.get(tabId);
    if (step.expectedFinalUrl) assertNavigationDestination(tab, step.url, exactNavigationDestination(step.expectedFinalUrl));
    const url = String(tab.url || result?.url || "");
    if (!url || url === "about:blank") throw codedError("blank_tab_detected", "Il Browser Agent ha rilevato about:blank e ha interrotto il task senza retry.");
    if (step.expectedOrigin && !step.expectedFinalUrl) {
      const actual = new URL(url).origin;
      if (actual !== new URL(step.expectedOrigin).origin) throw codedError("origin_mismatch", `Origine inattesa: ${actual}`);
    }
    result = { ...result, tabId, url, title: tab.title || result?.title || "" };
  }
  if (["screenshot", "screenshot_element"].includes(step.type) && !result?.artifact?.sha256) {
    throw codedError("screenshot_not_verified", "Screenshot non verificato o artefatto mancante.");
  }

  const actualUrl = String(result?.url || "");
  const targetAbsent = step.type === "close_tab" && tabId
    ? !(await chrome.tabs.get(Number(tabId)).catch(() => null))
    : null;
  const classified = classifyStepEvidence(step, result || {}, {
    actualUrl,
    urlMatched: step.expectedFinalUrl ? actualUrl === exactNavigationDestination(step.expectedFinalUrl)
      : !step.url || (Boolean(actualUrl) && urlMatches(actualUrl, String(step.url))),
    targetAbsent,
  });
  let { applicationAccepted, verificationStrength } = classified;

  if (tabId && step.postcondition) {
    const post = await verifyPostcondition(tabId, step.postcondition);
    applicationAccepted = post.accepted;
    verificationStrength = "explicit_postcondition";
    result = { ...result, postcondition: post };
    if (step.postcondition.required && !post.accepted) {
      result = { ...result, effectWarning: "effect_unverified", degraded: true, blocking: false };
    }
  }

  const effectObserved = applicationAccepted !== false;
  const effectKnown = applicationAccepted !== null;
  const mutationEffectUnknown = isMutatingStep(step) && !effectKnown;
  const verifiedResult = {
    ...result,
    // A transport/input dispatch is not proof that a mutation reached the
    // application. Unknown mutating effects remain explicitly unverified so
    // callers cannot truthfully report them as completed changes.
    verified: mutationEffectUnknown ? false : (effectKnown ? effectObserved : Boolean(result?.verified ?? true)),
    effectVerified: effectKnown ? effectObserved : null,
    degraded: Boolean(result?.degraded) || mutationEffectUnknown || (effectKnown && !effectObserved),
    blocking: false,
    applicationAccepted,
    verificationStrength,
    ...(mutationEffectUnknown ? { mutationEffectUnknown: true, effectWarning: "MUTATION_EFFECT_UNVERIFIED" } : {}),
    stepType: step.type,
  };
  return { ...verifiedResult, modelFeedback: buildModelBrowserFeedback(state, step, verifiedResult, {
    mutating: isMutatingStep(step),
    documentFingerprint: tabId ? runtimeDocumentFingerprint(tabId) : "",
  }) };
}

function runtimeFramesForTab(tabId) {
  return pageRuntimeFrames.get(Number(tabId || 0)) || new Map();
}

function runtimeEntryIsActive(entry = {}) {
  const lifecycle = String(entry?.documentLifecycle || "").toLowerCase();
  // Chrome 106+ exposes documentLifecycle. Unknown is allowed for backwards
  // compatibility; prerender/cached/pending-deletion documents must never be
  // selected as the active automation surface.
  return !lifecycle || lifecycle === "active";
}

function activeRuntimeFramesForTab(tabId) {
  return new Map([...runtimeFramesForTab(tabId)].filter(([, entry]) => runtimeEntryIsActive(entry)));
}

function runtimeDocumentFingerprint(tabId) {
  return [...activeRuntimeFramesForTab(tabId)]
    .map(([frameId, entry]) => `${Number(frameId)}:${String(entry?.documentId || "legacy")}:${String(entry?.documentLifecycle || "unknown")}`)
    .sort()
    .join("|");
}

function invalidateTabPerceptionState(tabId, reason = "document_changed") {
  const id = Number(tabId || 0);
  if (!id) return;
  semanticTargetCache.delete(id);
  perceptionFrameCache.delete(id);
  screenshotCoordinateContexts.delete(id);
  webMcpToolsByTab.delete(id);
  webMcpRegistryMetadataByTab.delete(id);
  appendLog("browser.document_cache_invalidated", { tabId: id, reason: String(reason || "document_changed") }).catch(() => {});
}


async function loadCdpRegistryState() {
  const stored = await chrome.storage.local.get(STORAGE_KEYS.CDP_ELEMENT_REGISTRY).catch(() => ({}));
  const raw = stored?.[STORAGE_KEYS.CDP_ELEMENT_REGISTRY];
  if (!raw || typeof raw !== "object" || raw.schema !== CDP_REGISTRY_SCHEMA_VERSION) {
    return { schema: CDP_REGISTRY_SCHEMA_VERSION, updatedAt: Date.now(), tabs: {} };
  }
  return pruneRegistryState(raw, Date.now());
}

async function loadCdpTabRegistry(tabId) {
  const id = Number(tabId || 0);
  if (!id) return null;
  const now = Date.now();
  const hot = cdpElementRegistryCache.get(id);
  if (hot && now - Number(hot?.updatedAt || hot?.capturedAt || 0) <= CDP_REGISTRY_TTL_MS) return hot;
  if (hot) cdpElementRegistryCache.delete(id);
  const state = await loadCdpRegistryState();
  const row = state.tabs?.[String(id)] || null;
  if (row) cdpElementRegistryCache.set(id, row);
  return row;
}

async function dropCdpTabRegistry(tabId) {
  const id = Number(tabId || 0);
  if (!id) return false;
  cdpElementRegistryCache.delete(id);
  const state = await loadCdpRegistryState();
  if (!state.tabs?.[String(id)]) return false;
  const tabs = { ...(state.tabs || {}) };
  delete tabs[String(id)];
  await chrome.storage.local.set({ [STORAGE_KEYS.CDP_ELEMENT_REGISTRY]: { ...state, updatedAt: Date.now(), tabs } });
  return true;
}

async function saveCdpTabRegistry(tabId, tabState = {}) {
  const id = Number(tabId || 0);
  if (!id) return null;
  const state = await loadCdpRegistryState();
  state.tabs = state.tabs && typeof state.tabs === "object" ? { ...state.tabs } : {};
  const normalized = { ...tabState, tabId: id, updatedAt: Date.now(), refs: tabState?.refs && typeof tabState.refs === "object" ? tabState.refs : {} };
  state.tabs[String(id)] = normalized;
  const pruned = pruneRegistryState(state, Date.now());
  await chrome.storage.local.set({ [STORAGE_KEYS.CDP_ELEMENT_REGISTRY]: pruned });
  const saved = pruned.tabs?.[String(id)] || normalized;
  cdpElementRegistryCache.set(id, saved);
  return saved;
}

async function currentCdpDocumentIdentity(tabId) {
  const id = Number(tabId || 0);
  if (!id) throw codedError("tab_id_required", "tabId mancante per Browser Engine CDP-first.");
  await attachDebuggerIfNeeded(id);
  const [tab, frameTree, targets] = await Promise.all([
    chrome.tabs.get(id),
    debuggerCommandWithTimeout(id, "Page.getFrameTree", {}, 5000, "cdp_v3_frame_tree_timeout").catch(() => null),
    chrome.debugger.getTargets().catch(() => []),
  ]);
  const root = frameTree?.frameTree?.frame || {};
  const target = (targets || []).find((row) => Number(row?.tabId || 0) === id) || {};
  const targetId = String(target?.id || target?.targetId || "");
  const frameId = String(root?.id || "");
  const loaderId = String(root?.loaderId || "");
  const url = String(root?.url || tab?.url || "");
  // loaderId is the destructive document boundary. History API / SPA route
  // changes retain the same epoch, while a real navigation creates a new one.
  const documentKey = `${targetId || `tab-${id}`}|${frameId || "root"}|${loaderId || url}`;
  const previous = await loadCdpTabRegistry(id);
  const sameDocument = Boolean(previous && String(previous.documentKey || "") === documentKey);
  const documentEpoch = sameDocument ? Math.max(1, Number(previous.documentEpoch || 1)) : Math.max(1, Number(previous?.documentEpoch || 0) + 1);
  const next = {
    ...(sameDocument ? previous : {}),
    tabId: id,
    targetId,
    frameId,
    loaderId,
    url,
    documentKey,
    documentEpoch,
    refs: sameDocument && previous?.refs && typeof previous.refs === "object" ? previous.refs : {},
    capturedAt: sameDocument ? Number(previous?.capturedAt || Date.now()) : Date.now(),
  };
  if (!sameDocument || String(previous?.url || "") !== url || String(previous?.targetId || "") !== targetId) await saveCdpTabRegistry(id, next);
  else cdpElementRegistryCache.set(id, next);
  return { tabId: id, targetId, frameId, loaderId, url, documentKey, documentEpoch };
}

function cdpSnapshotString(strings, index) {
  if (typeof index === "string") return index;
  const n = Number(index);
  return Number.isInteger(n) && n >= 0 && n < (strings?.length || 0) ? String(strings[n] ?? "") : "";
}

function cdpSnapshotAttributes(raw = [], strings = []) {
  const out = {};
  if (!Array.isArray(raw)) return out;
  for (let i = 0; i + 1 < raw.length; i += 2) {
    const key = cdpSnapshotString(strings, raw[i]);
    if (!key) continue;
    out[key] = cdpSnapshotString(strings, raw[i + 1]);
  }
  return out;
}

async function observeDomStructure(tabId, step) {
  const offset = Number(step.offset ?? 0);
  const expected = String(step.expectedFingerprint || "");
  if (!Number.isSafeInteger(offset) || offset < 0 || (offset > 0 && !/^[a-f0-9]{64}$/.test(expected))) {
    throw codedError("dom_structure_cursor_invalid", "Continuing the DOM structure requires the previous snapshot fingerprint and a valid offset.");
  }
  const properties = step.properties === undefined ? ["display", "position", "color", "font-size", "visibility"] : step.properties;
  if (!Array.isArray(properties) || properties.length > 12 || properties.some(name =>
    typeof name !== "string" || !/^[-a-zA-Z][-_a-zA-Z0-9]{0,80}$/.test(name))) {
    throw codedError("dom_structure_properties_invalid", "Specify at most twelve valid CSS property names.");
  }
  const maxItems = Math.max(1, Math.min(120, Math.floor(Number(step.maxItems) || 60)));
  const maxBytes = Math.max(2048, Math.min(64000, Math.floor(Number(step.maxBytes) || 64000)));
  const { origin } = await currentTabOrigin(tabId);
  const identity = await currentCdpDocumentIdentity(tabId);
  const capture = await debuggerCommandWithTimeout(tabId, "DOMSnapshot.captureSnapshot", {
    computedStyles: properties, includePaintOrder: true, includeDOMRects: true,
  }, 8000, "dom_structure_capture_timeout");
  const current = await currentCdpDocumentIdentity(tabId);
  if (identity.documentKey !== current.documentKey || (await currentTabOrigin(tabId)).origin !== origin) {
    throw codedError("dom_structure_document_changed", "The controlled document changed during capture.");
  }
  const strings = capture.strings || [];
  const text = index => cdpSnapshotString(strings, index);
  const rows = [];
  const frames = [];
  const limit = 20_000;
  let truncated = false;
  for (const document of capture.documents || []) {
    const url = text(document.documentURL);
    let sameOrigin = false;
    try { sameOrigin = new URL(url).origin === origin; } catch { /* Unknown document ownership. */ }
    if (!sameOrigin) continue;
    if (frames.length >= 64) {
      truncated = true;
      break;
    }
    const frame = frames.length;
    frames.push({ frameId: text(document.frameId), scrollX: document.scrollOffsetX, scrollY: document.scrollOffsetY });
    const nodes = document.nodes || {};
    const layout = document.layout || {};
    const layoutIndex = new Map((layout.nodeIndex || []).map((node, index) => [node, index]));
    const shadowRoots = new Map((nodes.shadowRootType?.index || []).map((node, index) => [node, text(nodes.shadowRootType.value[index])]));
    const attributes = new Set(["id", "class", "role", "type"]);
    for (let node = 0; node < (nodes.nodeName?.length || 0); node++) {
      if (rows.length >= limit) {
        truncated = true;
        break;
      }
      const layoutRow = layoutIndex.get(node);
      const rawAttributes = nodes.attributes?.[node] || [];
      const filtered = {};
      for (let i = 0; i + 1 < rawAttributes.length; i += 2) {
        const name = text(rawAttributes[i]);
        if (attributes.has(name)) filtered[name] = text(rawAttributes[i + 1]).slice(0, 100);
      }
      const row = { frame, node, parent: nodes.parentIndex?.[node] ?? -1, name: text(nodes.nodeName[node]).slice(0, 100),
        type: nodes.nodeType?.[node], attributes: filtered };
      if (shadowRoots.has(node)) row.shadowRoot = shadowRoots.get(node);
      if (layoutRow !== undefined) {
        row.bounds = layout.bounds?.[layoutRow] ?? null;
        row.paintOrder = layout.paintOrders?.[layoutRow] ?? null;
        row.styles = (layout.styles?.[layoutRow] || []).map(index => {
          const value = text(index);
          return /url\s*\(/i.test(value) ? "[URL omitted]" : value.slice(0, 120);
        });
      }
      rows.push(row);
    }
    if (truncated) break;
  }
  const sourceFingerprint = await sha256Text(JSON.stringify([identity.documentKey, properties, frames, rows, truncated]));
  if (expected && expected !== sourceFingerprint) {
    throw codedError("dom_structure_snapshot_stale", "The structure changed; start a new snapshot at offset zero.");
  }
  const page = [];
  let bytes = 0;
  let next = offset;
  while (next < rows.length && page.length < maxItems) {
    const row = rows[next];
    const size = new TextEncoder().encode(JSON.stringify(row)).byteLength + 1;
    if (bytes + size > maxBytes) {
      if (!page.length) throw codedError("dom_structure_budget_too_small", "Increase max_bytes to return this node.");
      break;
    }
    page.push(row);
    bytes += size;
    next++;
  }
  const nextArguments = next < rows.length ? {
    tab_id: tabId, view: "structure", properties, offset: next,
    max_items: maxItems, max_bytes: maxBytes, expected_fingerprint: sourceFingerprint,
  } : null;
  return { tabId, origin, frames, properties, nodes: page, nodeCount: rows.length, offset,
    source_fingerprint: sourceFingerprint, next_arguments: nextArguments, truncated };
}

async function captureCdpDomSnapshotSession(tabId, sessionId = "") {
  const send = (method, params = {}, timeout = 6000) => sessionId
    ? debuggerSessionCommandWithTimeout(tabId, sessionId, method, params, timeout)
    : debuggerCommandWithTimeout(tabId, method, params, timeout, `cdp_v3_${method.replace(/[^a-z0-9]+/gi, "_").toLowerCase()}_timeout`);
  const response = await send("DOMSnapshot.captureSnapshot", {
    computedStyles: [], includePaintOrder: true, includeDOMRects: true,
    includeBlendedBackgroundColors: false, includeTextColorOpacities: false,
  }, 8000);
  const strings = Array.isArray(response?.strings) ? response.strings : [];
  const byBackend = new Map();
  const textParts = [];
  let nodeCount = 0;
  let layoutCount = 0;
  for (const document of Array.isArray(response?.documents) ? response.documents : []) {
    const nodes = document?.nodes || {};
    const layout = document?.layout || {};
    const frameId = cdpSnapshotString(strings, document?.frameId);
    const layoutByNodeIndex = new Map();
    for (let i = 0; i < (layout?.nodeIndex?.length || 0); i += 1) {
      const nodeIndex = Number(layout.nodeIndex[i]);
      const bounds = Array.isArray(layout?.bounds?.[i]) ? layout.bounds[i].map(Number) : [];
      const text = cdpSnapshotString(strings, layout?.text?.[i]);
      if (text && textParts.length < 12000) textParts.push(String(text).replace(/\s+/g, " ").trim());
      if (Number.isInteger(nodeIndex) && bounds.length >= 4) {
        layoutByNodeIndex.set(nodeIndex, { boundingBox: { x: bounds[0], y: bounds[1], pageX: bounds[0], pageY: bounds[1], width: bounds[2], height: bounds[3] }, layoutText: text });
        layoutCount += 1;
      }
    }
    const backend = Array.isArray(nodes?.backendNodeId) ? nodes.backendNodeId : [];
    for (let i = 0; i < backend.length; i += 1) {
      const backendDOMNodeId = Number(backend[i] || 0);
      if (!backendDOMNodeId) continue;
      const attrs = cdpSnapshotAttributes(nodes?.attributes?.[i] || [], strings);
      const layoutRow = layoutByNodeIndex.get(i) || {};
      const tag = cdpSnapshotString(strings, nodes?.nodeName?.[i]).toLowerCase();
      const nodeValue = cdpSnapshotString(strings, nodes?.nodeValue?.[i]);
      const row = {
        backendDOMNodeId,
        frameId,
        tag,
        attributes: attrs,
        inputType: String(attrs.type || "").toLowerCase(),
        fieldName: String(attrs.name || attrs.id || ""),
        href: String(attrs.href || ""),
        role: String(attrs.role || "").toLowerCase(),
        ariaLabel: String(attrs["aria-label"] || attrs.title || ""),
        text: String(layoutRow.layoutText || nodeValue || "").replace(/\s+/g, " ").trim().slice(0, 1000),
        boundingBox: layoutRow.boundingBox || null,
        cdpSessionId: String(sessionId || ""),
      };
      byBackend.set(`${String(sessionId || "root")}:${backendDOMNodeId}`, row);
      nodeCount += 1;
    }
  }
  return { byBackend, nodeCount, layoutCount, documentCount: Array.isArray(response?.documents) ? response.documents.length : 0, textParts };
}

async function captureCdpDomSnapshotDeep(tabId) {
  await attachDebuggerIfNeeded(tabId);
  await ensureFrameAutoAttach(tabId).catch(() => {});
  const combined = new Map();
  let nodeCount = 0, layoutCount = 0, documentCount = 0;
  const textParts = [];
  const root = await captureCdpDomSnapshotSession(tabId, "");
  for (const [key, value] of root.byBackend) combined.set(key, value);
  nodeCount += root.nodeCount; layoutCount += root.layoutCount; documentCount += root.documentCount; textParts.push(...(root.textParts || []));
  for (const [sessionId] of [...(cdpChildSessionsByTab.get(Number(tabId)) || new Map()).entries()].slice(0, 32)) {
    const child = await captureCdpDomSnapshotSession(tabId, sessionId).catch(() => ({ byBackend: new Map(), nodeCount: 0, layoutCount: 0, documentCount: 0, textParts: [] }));
    for (const [key, value] of child.byBackend) combined.set(key, value);
    nodeCount += child.nodeCount; layoutCount += child.layoutCount; documentCount += child.documentCount; textParts.push(...(child.textParts || []));
  }
  return { byBackend: combined, nodeCount, layoutCount, documentCount, pageText: textParts.filter(Boolean).join(" ").replace(/\s+/g, " ").trim().slice(0, 120000) };
}

function cdpInteractiveTag(tag = "", type = "", role = "") {
  const t = String(tag || "").toLowerCase(), ty = String(type || "").toLowerCase(), r = String(role || "").toLowerCase();
  if (["a", "button", "select", "textarea", "summary"].includes(t)) return true;
  if (t === "input" && ty !== "hidden") return true;
  return ["button", "link", "menuitem", "tab", "checkbox", "radio", "switch", "option", "textbox", "searchbox", "combobox", "spinbutton", "treeitem"].includes(r);
}

async function persistCdpDescriptors(tabId, identity, descriptors = []) {
  const existing = await loadCdpTabRegistry(tabId);
  const same = existing && String(existing.documentKey || "") === String(identity.documentKey || "");
  const refs = same && existing?.refs && typeof existing.refs === "object" ? { ...existing.refs } : {};
  for (const descriptor of descriptors) {
    if (!descriptor?.targetRef) continue;
    const key = String(descriptor.targetRef);
    refs[key] = normalizePersistentDescriptor({ ...descriptor, exposedAt: descriptor.exposedAt || refs[key]?.exposedAt || 0 });
  }
  return saveCdpTabRegistry(tabId, { ...(same ? existing : {}), ...identity, refs, capturedAt: Date.now() });
}

async function retainExposedCdpDescriptors(tabId, captured, refs = []) {
  const visibleRefs = new Set(refs.filter(Boolean).map(String));
  if (!visibleRefs.size) return;
  const exposedAt = Date.now();
  const descriptors = captured.candidates.filter(row => visibleRefs.has(row.targetRef)).map(row => ({ ...row, exposedAt }));
  await persistCdpDescriptors(tabId, captured.identity, descriptors);
}

async function collectCdpFirstCandidates(tabId, { persist = true } = {}) {
  const id = Number(tabId || 0);
  const identity = await currentCdpDocumentIdentity(id);
  await ensureFrameAutoAttach(id).catch(() => {});
  const [domSnapshot, dimensions] = await Promise.all([
    captureCdpDomSnapshotDeep(id),
    pageDimensions(id),
  ]);
  const candidates = [];
  const seen = new Set();
  const appendAx = async (nodes, sessionId = "", targetId = "") => {
    for (const node of nodes || []) {
      if (node?.ignored || !node?.backendDOMNodeId) continue;
      const backendDOMNodeId = Number(node.backendDOMNodeId || 0);
      const dom = domSnapshot.byBackend.get(`${String(sessionId || "root")}:${backendDOMNodeId}`) || null;
      const base = axDescriptor(node, sessionId);
      const frameId = String(node?.frameId || dom?.frameId || "");
      const frameKey = frameId || targetId || (sessionId ? `session-${sessionId.slice(0, 12)}` : "root");
      const targetRef = makeCdpElementRef({ tabId: id, documentEpoch: identity.documentEpoch, frameKey, backendDOMNodeId });
      if (!targetRef) continue;
      const tag = String(dom?.tag || "").toLowerCase();
      const inputType = String(dom?.inputType || "").toLowerCase();
      const role = String(base.role || dom?.role || "").toLowerCase();
      if (["rootwebarea", "webarea"].includes(role) || tag === "#document") continue;
      const boundingBox = dom?.boundingBox || null;
      const inViewport = boundingBox ? (
        boundingBox.x + boundingBox.width > 0 && boundingBox.y + boundingBox.height > 0
        && boundingBox.x < Number(dimensions.viewportWidth || Infinity)
        && boundingBox.y < Number(dimensions.viewportHeight || Infinity)
      ) : true;
      const descriptor = {
        ...base,
        targetRef,
        tabId: id,
        targetId: String(targetId || identity.targetId || ""),
        documentEpoch: identity.documentEpoch,
        documentKey: identity.documentKey,
        frameId,
        frameKey,
        backendDOMNodeId,
        cdpSessionId: String(sessionId || ""),
        tag,
        inputType,
        fieldName: String(dom?.fieldName || ""),
        href: String(dom?.href || ""),
        attributes: dom?.attributes || {},
        text: String(base.text || dom?.text || ""),
        accessibleName: String(base.accessibleName || dom?.ariaLabel || dom?.text || ""),
        label: String(base.label || dom?.ariaLabel || ""),
        boundingBox,
        hitPoint: boundingBox ? centerOfBox(boundingBox) : null,
        inViewport,
        source: "cdp_first_ax_dom_snapshot",
        capturedAt: Date.now(),
      };
      if (!descriptor.clickable && !descriptor.focusable && !descriptor.contentEditable && !cdpInteractiveTag(tag, inputType, role)) continue;
      candidates.push(descriptor);
      seen.add(`${String(sessionId || "root")}:${backendDOMNodeId}`);
    }
  };
  const observationDiagnostics = [];
  let rootNodes = [];
  try { rootNodes = await cdpAxNodes(id, "", ""); }
  catch (error) { observationDiagnostics.push({ domain: "Accessibility", method: "getFullAXTree", code: String(error?.code || "cdp_ax_unavailable"), message: String(error?.message || error), fallback: "DOMSnapshot", targetId: identity.targetId, tabId: id }); }
  await appendAx(rootNodes, "", identity.targetId);
  for (const [sessionId, meta] of [...(cdpChildSessionsByTab.get(id) || new Map()).entries()].slice(0, 32)) {
    await initializeChildCdpSession(id, sessionId).catch(() => {});
    const nodes = await cdpAxNodes(id, sessionId, "");
    await appendAx(nodes, sessionId, String(meta?.targetId || ""));
  }
  // DOMSnapshot fills the small gap where a custom interactive node is omitted
  // from AX. These candidates are lower-information but still carry stable CDP
  // backend identity and are never preferred over an AX descriptor for the same node.
  for (const [key, dom] of domSnapshot.byBackend.entries()) {
    if (seen.has(key)) continue;
    const role = String(dom?.role || "").toLowerCase();
    if (!cdpInteractiveTag(dom?.tag, dom?.inputType, role)) continue;
    const [sessionKey] = String(key).split(":");
    const sessionId = sessionKey === "root" ? "" : sessionKey;
    const frameKey = String(dom?.frameId || (sessionId ? `session-${sessionId.slice(0, 12)}` : "root"));
    const targetRef = makeCdpElementRef({ tabId: id, documentEpoch: identity.documentEpoch, frameKey, backendDOMNodeId: dom.backendDOMNodeId });
    if (!targetRef) continue;
    const box = dom?.boundingBox || null;
    candidates.push({
      targetRef, tabId: id, targetId: identity.targetId, documentEpoch: identity.documentEpoch, documentKey: identity.documentKey,
      frameId: String(dom?.frameId || ""), frameKey, cdpSessionId: sessionId, backendDOMNodeId: Number(dom.backendDOMNodeId || 0),
      role, accessibleName: String(dom?.ariaLabel || dom?.text || ""), text: String(dom?.text || dom?.ariaLabel || ""), label: String(dom?.ariaLabel || ""), context: "",
      tag: String(dom?.tag || ""), inputType: String(dom?.inputType || ""), fieldName: String(dom?.fieldName || ""), href: String(dom?.href || ""), attributes: dom?.attributes || {},
      clickable: ["a", "button", "summary"].includes(String(dom?.tag || "")) || ["button", "link", "menuitem", "tab", "treeitem", "option", "checkbox", "radio", "switch"].includes(role),
      focusable: cdpInteractiveTag(dom?.tag, dom?.inputType, role), contentEditable: ["textbox", "searchbox", "combobox", "spinbutton"].includes(role), disabled: false, ariaHidden: false,
      boundingBox: box, hitPoint: box ? centerOfBox(box) : null, inViewport: box ? (box.x + box.width > 0 && box.y + box.height > 0 && box.x < Number(dimensions.viewportWidth || Infinity) && box.y < Number(dimensions.viewportHeight || Infinity)) : true,
      source: "cdp_first_dom_snapshot", capturedAt: Date.now(),
    });
  }
  const afterIdentity = await currentCdpDocumentIdentity(id);
  if (afterIdentity.documentKey !== identity.documentKey) throw codedError("snapshot_changed", "Document changed while collecting CDP descriptors.");
  if (persist) await persistCdpDescriptors(id, identity, candidates);
  return { identity, candidates, observationDiagnostics, pageText: String(domSnapshot.pageText || ""), domSnapshot: { nodeCount: domSnapshot.nodeCount, layoutCount: domSnapshot.layoutCount, documentCount: domSnapshot.documentCount } };
}

async function mergeCdpFirstSnapshot(tabId, result = {}, args = {}) {
  const captured = await collectCdpFirstCandidates(tabId, { persist: true });
  const { sourceText, sourceKey, ...metadata } = result;
  // Capture timestamps are telemetry, not changes to the observed document.
  const stableCandidates = captured.candidates.map(({ capturedAt, reboundAt, exposedAt, expiresAt, ...descriptor }) => descriptor);
  const snapshot = globalThis.__RPSUITE_OBSERVATION_BUDGET_V1__.pagePayload(
    String(sourceText || captured.pageText || ""), "text", stableCandidates, args, {
      ...metadata, url: String(result.url || captured.identity.url || ""),
      partial: captured.observationDiagnostics.length > 0,
      observationCoverage: { dom: captured.domSnapshot.nodeCount > 0, accessibility: captured.observationDiagnostics.length === 0 },
      observationDiagnostics: captured.observationDiagnostics,
      snapshot_revision: Number(captured.identity.documentEpoch),
      interactionMap: { version: "4.1.0-cdp-only", generation: Number(captured.identity.documentEpoch),
        totalCount: captured.candidates.length, primaryIdentity: "cdp_backend_node_plus_semantic_fingerprint",
        strategyOrder: ["cdp_ref", "backend_node", "ax_semantic_rebind", "dom_snapshot", "visual_coordinates"] },
      cdpEngine: { version: CDP_FIRST_ENGINE_VERSION, sourceOfTruth: "chrome_debugger_cdp",
        documentEpoch: captured.identity.documentEpoch, documentKey: captured.identity.documentKey,
        registryPersistent: true, serviceWorkerRestartSafe: true, domSnapshot: captured.domSnapshot },
    });
  await retainExposedCdpDescriptors(tabId, captured, (snapshot.interactive || []).map(row => row.targetRef));
  const owner = await assertOwnedTab(tabId);
  const scope = JSON.stringify({ nonce: owner.ownershipNonce, document: captured.identity.documentKey,
    selector: args.selector, frameId: args.frameId, maxChars: args.maxChars, maxBytes: args.maxBytes,
    maxItems: args.maxItems, offset: args.offset, interactiveOffset: args.interactiveOffset });
  return semanticObservationLedger.observe(Number(tabId), scope, snapshot, args);
}

async function lookupCdpDescriptor(tabId, targetRef) {
  const registry = await loadCdpTabRegistry(tabId);
  const descriptor = registry?.refs?.[String(targetRef || "")] || null;
  return descriptor ? { registry, descriptor } : null;
}

async function cdpBoxForDescriptor(tabId, descriptor = {}, { scrollIntoView = false } = {}) {
  const backendDOMNodeId = Number(descriptor?.backendDOMNodeId || 0);
  if (!backendDOMNodeId) return null;
  const sessionId = String(descriptor?.cdpSessionId || "");
  const send = (method, params = {}, timeout = 4000) => sessionId
    ? debuggerSessionCommandWithTimeout(tabId, sessionId, method, params, timeout)
    : debuggerCommandWithTimeout(tabId, method, params, timeout, `cdp_v3_${method.replace(/[^a-z0-9]+/gi, "_").toLowerCase()}_timeout`);
  if (scrollIntoView) await send("DOM.scrollIntoViewIfNeeded", { backendNodeId: backendDOMNodeId }, 4000).catch(() => {});
  const model = await send("DOM.getBoxModel", { backendNodeId: backendDOMNodeId }, 4000).catch(() => null);
  const boundingBox = quadBox(model?.model || {});
  if (!boundingBox || boundingBox.width <= 0 || boundingBox.height <= 0) return null;
  return { ...descriptor, boundingBox, hitPoint: centerOfBox(boundingBox), source: String(descriptor.source || "cdp_first") };
}

async function resolveCdpElementRef(tabId, targetRef, args = {}) {
  const id = Number(tabId || 0);
  const parsed = parseCdpElementRef(targetRef);
  if (!parsed || parsed.tabId !== id) return { ok: false, matched: false, error: "semantic_target_stale", requiresRegrounding: true, target_ref: String(targetRef || ""), message: "CDP element ref non appartiene alla tab corrente." };
  const identity = await currentCdpDocumentIdentity(id);
  if (Number(parsed.documentEpoch) !== Number(identity.documentEpoch)) {
    return { ok: false, matched: false, error: "semantic_target_stale", requiresRegrounding: true, target_ref: targetRef, message: "CDP element ref appartiene a un documento precedente; acquisire un nuovo snapshot." };
  }
  const stored = await lookupCdpDescriptor(id, targetRef);
  if (!stored?.descriptor || String(stored.registry?.documentKey || "") !== String(identity.documentKey || "")) {
    return { ok: false, matched: false, error: "semantic_target_stale", requiresRegrounding: true, target_ref: targetRef, message: "Descriptor CDP persistente non disponibile per il documento corrente." };
  }
  const direct = await cdpBoxForDescriptor(id, stored.descriptor).catch(() => null);
  if (direct) {
    const sessionId = String(stored.descriptor.cdpSessionId || "");
    const send = (method, params) => sessionId
      ? debuggerSessionCommandWithTimeout(id, sessionId, method, params, 4000)
      : debuggerCommandWithTimeout(id, method, params, 4000, "cdp_identity_readback_timeout");
    const params = { backendNodeId: Number(stored.descriptor.backendDOMNodeId) };
    const [dom, ax] = await Promise.all([send("DOM.describeNode", params),
      send("Accessibility.getPartialAXTree", { backendNodeId: params.backendNodeId, fetchRelatives: false })]);
    const node = dom?.node || {};
    const attrs = Object.fromEntries(Array.from({length: Math.floor((node.attributes || []).length / 2)}, (_,i) => [node.attributes[i*2],node.attributes[i*2+1]]));
    const axNode = (ax?.nodes || []).find(n => Number(n.backendDOMNodeId) === params.backendNodeId);
    const live = { ...axDescriptor(axNode || {}, sessionId), tag: String(node.localName || node.nodeName || "").toLowerCase(),
      inputType: attrs.type || "", fieldName: attrs.name || attrs.id || "", href: attrs.href || "", attributes: attrs };
    if (!sameLiveTargetIdentity(stored.descriptor, live)) {
      return { ok: false, matched: false, error: "semantic_target_stale", requiresRegrounding: true,
        target_ref: targetRef, message: "Lo stesso nodo CDP ha cambiato identità semantica: acquisire un nuovo snapshot." };
    }
    return { ok: true, matched: true, element: { ...direct, disabled: live.disabled, targetRef }, match: { strategy: "cdp_persistent_backend_node", score: 2000, identityReadback: true }, runtimePath: "cdp_first_persistent_ref" };
  }

  const fresh = await collectCdpFirstCandidates(id, { persist: false }).catch(() => ({ candidates: [] }));
  const query = {
    role: stored.descriptor.role || args.role || "",
    name: stored.descriptor.accessibleName || args.name || "",
    text: stored.descriptor.text || args.text || "",
    label: stored.descriptor.label || args.label || "",
    intendedAction: args.intendedAction || "click",
  };
  const ranked = rankSemanticTargets(fresh.candidates || [], query, { limit: 4 });
  const chosen = chooseUniqueRebindCandidate(stored.descriptor, ranked);
  if (!chosen.ok) {
    return { ok: false, matched: false, error: chosen.reason === "rebind_ambiguous" ? "semantic_target_ambiguous" : "semantic_target_stale", requiresRegrounding: true, target_ref: targetRef, message: `CDP re-grounding rifiutato: ${chosen.reason}.`, match: { strategy: "cdp_semantic_rebind", reason: chosen.reason } };
  }
  const rebound = normalizePersistentDescriptor({ ...stored.descriptor, ...chosen.target, targetRef, tabId: id, targetId: identity.targetId, documentEpoch: identity.documentEpoch, documentKey: identity.documentKey, reboundAt: Date.now(), source: "cdp_first_semantic_rebound" });
  const registry = await loadCdpTabRegistry(id);
  const refs = { ...(registry?.refs || {}), [targetRef]: rebound };
  await saveCdpTabRegistry(id, { ...(registry || {}), ...identity, refs });
  const boxed = await cdpBoxForDescriptor(id, rebound).catch(() => null);
  if (!boxed) return { ok: false, matched: false, error: "semantic_target_stale", requiresRegrounding: true, target_ref: targetRef, message: "Elemento riassociato semanticamente ma non più renderizzato." };
  return { ok: true, matched: true, element: { ...boxed, targetRef }, match: { strategy: "cdp_semantic_rebind", score: chosen.score, semanticStrength: chosen.semanticStrength, reason: chosen.reason }, runtimePath: "cdp_first_semantic_rebind" };
}

async function ensureCdpElementActionable(tabId, located = {}) {
  const element = located?.element || null;
  if (!element) return { ok: false, actionable: false, reason: "cdp_element_missing" };
  let refreshed = await cdpBoxForDescriptor(tabId, element, { scrollIntoView: true }).catch(() => null);
  if (!refreshed) return { ok: false, actionable: false, element, reason: "cdp_element_box_unavailable" };
  const stability = await callCdpDomPrimitive(tabId, "stability", {}, refreshed);
  if (!stability.stable) return { ok: false, actionable: false, element: refreshed,
    hit: { stableSamples: stability.samples, observedFrames: stability.observedFrames, stabilityReason: stability.reason, stabilityClock: stability.clock },
    reason: stability.reason === "target_detached" ? "semantic_target_stale" : "cdp_target_not_stable" };
  refreshed = await cdpBoxForDescriptor(tabId, refreshed).catch(() => null);
  if (!refreshed) return { ok: false, actionable: false, element, reason: "cdp_element_detached" };
  const hit = await validateCdpElementHitPoint(tabId, refreshed, refreshed.hitPoint || centerOfBox(refreshed.boundingBox));
  hit.stableSamples = stability.samples;
  hit.observedFrames = stability.observedFrames;
  hit.stabilityClock = stability.clock;
  hit.stabilityReason = stability.reason;
  return { ok: Boolean(hit?.verified), actionable: Boolean(hit?.verified) && !Boolean(refreshed.disabled), element: refreshed, hit, reason: hit?.reason || (refreshed.disabled ? "disabled" : "actionable") };
}

function aggregateRuntimeDomVersion(tabId) {
  let fingerprint = 0;
  for (const [frameId, entry] of activeRuntimeFramesForTab(tabId)) {
    fingerprint = (fingerprint + ((Number(frameId) + 1) * 2654435761) + Number(entry?.domVersion || 0) * 1315423911) >>> 0;
  }
  return fingerprint;
}

async function dispatchWithObservedPageEffect(tabId, dispatch, timeoutMs = 2500, effectElement = null) {
  const id = Number(tabId || 0);
  const timeout = Math.max(250, Math.min(5000, Number(timeoutMs || 2500)));
  const beforeUrl = String((await chrome.tabs.get(id)).url || '');
  const before = await callCdpDomPrimitive(id, 'effect_state', { excludedElementIds: [CURSOR_ELEMENT_ID] }, effectElement).catch(() => null);
  let popup = null;
  const onCreated = tab => { if (Number(tab.openerTabId || 0) === id) popup = tab; };
  chrome.tabs.onCreated.addListener(onCreated);
  try {
    const dispatched = await dispatch();
    const deadline = Date.now() + timeout;
    do {
      if (popup) return { dispatched, effectEvidence: { observed: true, strength: 'observed_ui_state', kind: 'owned_popup', tabId: id, popupTabId: Number(popup.id), url: String(popup.url || '') } };
      const afterUrl = String((await chrome.tabs.get(id).catch(() => ({}))).url || '');
      if (afterUrl && afterUrl !== beforeUrl) return { dispatched, effectEvidence: { observed: true, strength: 'observed_ui_state', kind: 'url_readback', tabId: id, urlBefore: beforeUrl, urlAfter: afterUrl } };
      const after = await callCdpDomPrimitive(id, 'effect_state', { excludedElementIds: [CURSOR_ELEMENT_ID] }, effectElement).catch(() => null);
      if (before?.complete && after?.complete && before.url === after.url && before.fingerprint !== after.fingerprint) {
        return { dispatched, effectEvidence: { observed: true, strength: 'observed_ui_state', kind: 'cdp_dom_readback', tabId: id, fingerprintBefore: before.fingerprint, fingerprintAfter: after.fingerprint } };
      }
      if (Date.now() < deadline) await sleep(120);
    } while (Date.now() < deadline);
    return { dispatched, effectEvidence: { observed: false, strength: 'transport_or_ui_dispatch', kind: 'effect_not_observed', tabId: id, urlBefore: beforeUrl } };
  } finally {
    chrome.tabs.onCreated.removeListener(onCreated);
  }
}

async function snapshotAcrossRuntimeFrames(tabId, args, timeoutMs) {
  return runDomAction(tabId, "page_snapshot", { ...args, timeoutMs });
}

async function locateAcrossRuntimeFrames(tabId, action, args, timeoutMs) {
  return runDomAction(tabId, action, { ...args, timeoutMs });
}

/**
 * Close an Agent-owned tab as one durable, verified mutation.
 *
 * The intent is persisted before chrome.tabs.remove(). This is deliberately
 * stronger than unregistering first: tabs.onRemoved can then distinguish an
 * expected close from the operator closing a controlled tab, even if Chrome
 * suspends and recreates the MV3 worker between the request and the event.
 * Ownership is preserved whenever Chrome reports a failure and the tab still
 * exists; an ambiguous transport error is accepted only after absence is read
 * back from Chrome.
 */
async function closeOwnedAgentTab(state, tabId, reason = "close_tab") {
  const id = Number(tabId || 0);
  const record = await assertOwnedTab(id);
  if (record.adoptedExternal === true) {
    throw codedError("agent_tab_close_requires_created_tab", "La chiusura è riservata alle schede create dal Browser Agent.", {
      tabId: id, preDispatch: true, executed: false, mutated: false,
    });
  }

  // Stop CDP/runtime resources while the target still exists. A debugger
  // detach caused by closing the target must never race the close receipt.
  await cleanupTaskRuntime({ tabId: id }, { force: true });

  const active = state && typeof state === "object" ? state : await getActiveTask().catch(() => null);
  if (active?.taskId) {
    active.intentionalTabClose = {
      tabId: id,
      taskId: String(active.taskId),
      reason: String(reason || "close_tab"),
      requestedAt: Date.now(),
    };
    await saveActiveTask(active);
  }
  intentionalTabCloses.add(id);

  let removeError = null;
  try {
    await promiseWithTimeout(
      chrome.tabs.remove(id),
      5_000,
      () => codedError("AGENT_TAB_CLOSE_TIMEOUT", "Chiusura scheda Agent oltre 5000 ms.", { tabId: id }),
    );
  } catch (error) {
    removeError = error;
  }

  const stillOpen = await chrome.tabs.get(id).catch(() => null);
  if (stillOpen) {
    intentionalTabCloses.delete(id);
    if (active?.intentionalTabClose?.tabId === id) {
      delete active.intentionalTabClose;
      await saveActiveTask(active).catch(() => {});
    }
    // The tab still exists, therefore no close effect occurred and the
    // original registry record remains authoritative for an explicit retry.
    if (removeError) throw removeError;
    throw codedError("AGENT_TAB_CLOSE_UNVERIFIED", "Chrome non ha confermato la chiusura della scheda Agent.", { tabId: id });
  }

  // The global onRemoved listener performs the same cleanup. These operations
  // are intentionally idempotent so either callback ordering is correct.
  await unregisterOwnedTab(id);
  await clearTabAffinityForTab(id).catch(() => {});
  return {
    tabId: id,
    closed: true,
    verifiedAbsent: true,
    ownershipReleased: true,
    transportRecovered: Boolean(removeError),
    previousOwnershipNonce: String(record?.ownershipNonce || ""),
  };
}

function waitForUrlEvent(tabId, expectedUrl, timeoutMs = 30000) {
  const id = Number(tabId || 0);
  const timeout = Math.max(250, Math.min(120000, Number(timeoutMs || 30000)));
  return new Promise((resolve, reject) => {
    let done = false;
    const finish = (error, tab) => {
      if (done) return;
      done = true;
      clearTimeout(timer);
      chrome.tabs.onUpdated.removeListener(onUpdated);
      chrome.tabs.onRemoved.removeListener(onRemoved);
      if (error) reject(error); else resolve({ tabId: id, url: String(tab?.url || "") });
    };
    const onUpdated = (updatedId, changeInfo, tab) => {
      if (Number(updatedId) !== id) return;
      const url = String(changeInfo.url || tab?.url || "");
      if (url && urlMatches(url, expectedUrl || "")) finish(null, { ...tab, url });
    };
    const onRemoved = (removedId) => {
      if (Number(removedId) === id) finish(codedError("tab_removed", "Scheda rimossa durante wait_url."));
    };
    const timer = setTimeout(() => finish(codedError("wait_url_timeout", `URL non raggiunto: ${expectedUrl}`)), timeout);
    chrome.tabs.onUpdated.addListener(onUpdated);
    chrome.tabs.onRemoved.addListener(onRemoved);
    chrome.tabs.get(id).then((tab) => {
      if (urlMatches(tab?.url || "", expectedUrl || "")) finish(null, tab);
    }).catch((error) => finish(error));
  });
}

async function waitForCdpSelector(tabId, step = {}) {
  if (step.condition !== undefined) return waitForOwnedSelectorCondition(tabId, step);
  const deadline = Date.now() + Math.max(250, Math.min(60000, Number(step.timeoutMs || 30000)));
  do {
    const located = await locateViaCdp(tabId, cdpDomArgs(step, "locate"));
    if (located?.ok && located?.matched) return { tabId, ...located, runtimePath: "cdp_only" };
    if (located?.error && located.error !== "element_not_found") throw codedError(located.error, located.message || "CDP target invalid");
    await sleep(Math.min(100, Math.max(0, deadline - Date.now())));
  } while (Date.now() < deadline);
  throw codedError("element_not_found", "Elemento non trovato entro il timeout CDP.");
}

async function waitForOwnedSelectorCondition(tabId, step) {
  const { selector, condition, expectedText } = step;
  const cleanedText = typeof expectedText === "string" && expectedText.length <= 512
    ? expectedText.replace(/\s+/gu, " ").trim() : "";
  if (!["hidden", "text"].includes(condition) || typeof selector !== "string" || !selector.trim() || selector.length > 4096
    || (step.selectorType && !["auto", "css"].includes(step.selectorType))
    || step.targetRef || step.coordinates || step.role || step.label || step.name || step.text || step.xpath
    || (condition === "text" ? !cleanedText : expectedText !== undefined)) {
    throw codedError("browser_wait_invalid_condition", "Choose an exact CSS selector and expected text only for a text wait.");
  }
  await ensureHostPermissionForTab(tabId);
  const identity = await currentCdpDocumentIdentity(tabId);
  const deadlineAt = Date.now() + Math.max(250, Math.min(60000, step.timeoutMs || 30000));
  let observedPresence;
  do {
    throwIfTaskAborted();
    if ((await currentCdpDocumentIdentity(tabId)).documentKey !== identity.documentKey) {
      throw codedError("browser_wait_document_changed", "The controlled document changed during the wait.");
    }
    const observation = await callCdpDomPrimitive(tabId, "selector_condition", { selector, condition, expectedText: cleanedText });
    if (observation.matched && observedPresence === observation.presence && Date.now() < deadlineAt
      && (await currentCdpDocumentIdentity(tabId)).documentKey === identity.documentKey && Date.now() < deadlineAt) {
      return { tabId, condition, matched: true, presence: observation.presence,
        verificationStrength: "stable_dom_condition", applicationAccepted: true };
    }
    observedPresence = observation.matched ? observation.presence : undefined;
    await abortableSleep(Math.min(100, Math.max(0, deadlineAt - Date.now())),taskAbortController?.signal);
  } while (Date.now() < deadlineAt);
  throw codedError("browser_wait_condition_timeout", "The requested selector condition did not settle before timeout.");
}

async function waitForSpaReady(tabId, timeoutMs = 30000, selector = "") {
  const deadline = Date.now() + Math.max(250, Math.min(60000, Number(timeoutMs || 30000)));
  do {
    const state = await callCdpDomPrimitive(tabId, "ready");
    if (state.ready) {
      if (selector) await waitForCdpSelector(tabId, { selector, timeoutMs: Math.max(250, deadline - Date.now()) });
      return { ...state, ready: true, strategy: "cdp_document_ready" };
    }
    await sleep(100);
  } while (Date.now() < deadline);
  throw codedError("page_ready_timeout", "Documento non pronto entro il timeout CDP.");
}

async function executeJavascriptSource(tabId, sourceInput, timeoutMs = 30000, observationArgs = {}) {
  await assertOwnedTab(tabId);
  if (observationArgs.resultRef || observationArgs.result_ref) {
    return javascriptObservationStore.read(String(observationArgs.resultRef || observationArgs.result_ref), tabId, observationArgs);
  }
  const source = String(sourceInput || "");
  if (!source.trim()) throw codedError("javascript_source_required", "JavaScript source mancante.");
  if (source.length > 262_144) throw codedError("javascript_source_too_large", "JavaScript source oltre 256 KiB.", { bytes: source.length });
  await attachDebuggerIfNeeded(tabId);
  // Runtime.evaluate is deliberately not exposed through raw CDP. This typed
  // executor fixes the method and the safe return options, preserving a fast
  // direct-JS primitive without opening an arbitrary CDP command surface.
  const response = await debuggerCommandWithTimeout(
    tabId,
    "Runtime.evaluate",
    { expression: source, awaitPromise: true, returnByValue: true, userGesture: true, silent: false },
    Math.max(250, Math.min(120000, Number(timeoutMs || 30000))),
    "javascript_exec_timeout",
  );
  if (response?.exceptionDetails) {
    const text = String(response.exceptionDetails?.exception?.description || response.exceptionDetails?.text || "JavaScript execution failed");
    throw codedError("javascript_exec_failed", text.slice(0, 4000), { lineNumber: response.exceptionDetails?.lineNumber ?? null, columnNumber: response.exceptionDetails?.columnNumber ?? null });
  }
  const remote = response?.result || {};
  const value = Object.prototype.hasOwnProperty.call(remote, "value") ? remote.value : (remote.unserializableValue ?? null);
  let serialized = "";
  try { serialized = JSON.stringify(value); } catch { serialized = String(value ?? ""); }
  if (globalThis.__RPSUITE_OBSERVATION_BUDGET_V1__.bytes(value) > 20000) {
    const ref = javascriptObservationStore.put(serialized, tabId, { type: remote.type || typeof value, subtype: remote.subtype || '' });
    return javascriptObservationStore.read(ref, tabId, observationArgs);
  }
  return { tabId, ok: true, complete: true, type: remote.type || typeof value, subtype: remote.subtype || "", value, bytes: new TextEncoder().encode(serialized).byteLength };
}

function stateExecutionMode(state) {
  if (state?.arguments?.visual_strict === true || state?.arguments?.visualStrict === true) return VISUAL_STRICT_MODE;
  return String(state?.arguments?.execution_mode || state?.arguments?.executionMode || state?.arguments?.mode || "").trim().toLowerCase();
}

function visualMissionId(state) {
  return String(state?.arguments?.mission_id || state?.arguments?.missionId || state?.taskId || "").trim();
}

async function ensureVisualSessionLease(state, tabId) {
  if (stateExecutionMode(state) !== VISUAL_STRICT_MODE) return null;
  const id = Number(tabId || 0);
  const ownership = await assertOwnedTab(id);
  if (ownership.adoptedExternal) throw codedError("VISUAL_STRICT_BLOCKED", "visual_strict richiede una scheda creata nella finestra dedicata del Browser Agent.", { tabId: id, reason: "adopted_user_tab_forbidden" });
  const agentWindowId = Number(await ensureAgentWindow());
  if (Number(ownership.windowId || 0) !== agentWindowId) throw codedError("VISUAL_STRICT_BLOCKED", "La scheda visual_strict non appartiene alla finestra dedicata del Browser Agent.", { tabId: id, windowId: ownership.windowId, agentWindowId });
  const tab = await chrome.tabs.get(id);
  const origin = (() => { try { return new URL(String(tab?.url || ownership.url || "")).origin; } catch { return ""; } })();
  if (!origin) throw codedError("VISUAL_STRICT_BLOCKED", "Origine visuale non determinabile.", { tabId: id });
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.VISUAL_SESSION))?.[STORAGE_KEYS.VISUAL_SESSION] || null;
  const expected = {
    missionId: visualMissionId(state),
    laneId: String(state?.arguments?._prstudio_lane_id || ""),
    origin,
    windowId: agentWindowId,
    tabId: id,
    mode: VISUAL_STRICT_MODE,
  };
  if (stored) {
    const validation = validateVisualSessionLease(stored, expected);
    if (validation.ok) return stored;
    if (!['lease_expired', 'lease_missing'].includes(String(validation.reason || ''))) {
      throw codedError("VISUAL_STRICT_BLOCKED", `Visual Session Lease non valida: ${validation.reason}.`, validation);
    }
  }
  const lease = createVisualSessionLease({
    ...expected,
    readOnly: state?.arguments?.read_only === true || state?.arguments?.readOnly === true,
    ttlMs: Math.max(30_000, Math.min(15 * 60_000, Number(state?.arguments?.visual_lease_ttl_ms || 5 * 60_000))),
  });
  await chrome.storage.local.set({ [STORAGE_KEYS.VISUAL_SESSION]: lease });
  await appendLog("visual_session.lease_acquired", { id: lease.id, missionId: lease.missionId, laneId: lease.laneId, origin: lease.origin, windowId: lease.windowId, tabId: lease.tabId, expiresAt: lease.expiresAt, readOnly: lease.readOnly }).catch(() => {});
  return lease;
}

function visualSessionReceipt(lease) {
  if (!lease) return null;
  return {
    mode: VISUAL_STRICT_MODE,
    leaseId: String(lease.id || ""),
    missionId: String(lease.missionId || ""),
    laneId: String(lease.laneId || ""),
    origin: String(lease.origin || ""),
    windowId: Number(lease.windowId || 0),
    tabId: Number(lease.tabId || 0),
    expiresAt: Number(lease.expiresAt || 0),
    ttlRemainingMs: Math.max(0, Number(lease.expiresAt || 0) - Date.now()),
    readOnly: lease.readOnly !== false,
  };
}

async function releaseVisualSessionLease(taskId = "") {
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.VISUAL_SESSION))?.[STORAGE_KEYS.VISUAL_SESSION] || null;
  if (!stored) return false;
  if (taskId && String(stored.missionId || "") !== String(taskId) && String(stored.id || "").indexOf(String(taskId)) === -1) return false;
  await chrome.storage.local.remove(STORAGE_KEYS.VISUAL_SESSION);
  return true;
}

async function executeStep(state, step, internal = null) {
  const guardArgs = state?.arguments || {};
  if (guardArgs.dry_run === true || ["inspect", "probe"].includes(String(guardArgs.mode || "").toLowerCase()) || step.dry_run === true) return { tabId: Number(step.tabId || state?.tabId || 0), status: "preflight", simulation: true, executed: false, mutated: false, verified: false, plan: { type: step.type, tabId: Number(step.tabId || state?.tabId || 0) } };
  const safeReads = new Set(["agent_status", "list_tabs", "wait_load", "wait_url", "wait_selector", "extract_text", "dom_snapshot", "page_snapshot", "computed_styles", "accessibility_snapshot", "screenshot", "screenshot_element", "network_report", "console_report", "page_errors", "headers", "accessibility_scan", "verify_url", "observation_bundle", "find_elements"]);
  const localStatusRead = step.type === "local_studio" && step.operation === "status"
    && (step.payload == null || (typeof step.payload === "object" && !Array.isArray(step.payload) && Object.keys(step.payload).length === 0));
  const localPageRead = step.type === "local_studio" && STUDIO_PAGE_OPERATIONS.has(step.operation);
  const currentPageBaseline = step.type === "contract_action" && step.action === "playwright_baseline_audit"
    && String(step.args?.journey_mode || "").trim() !== "home_to_checkout"
    && step.args?.discover_journey !== true && step.args?.probe_wishlist !== true;
  if ((guardArgs.read_only === true || guardArgs.readOnly === true) && !safeReads.has(step.type) && !localStatusRead && !localPageRead && !currentPageBaseline) throw codedError("read_only_intent_cannot_escalate_to_mutation", "La richiesta read-only non può eseguire questo passo browser.", { tabId: Number(step.tabId || state?.tabId || 0), executed: false, mutated: false, stepType: step.type });
  const executionMode = stateExecutionMode(state);
  if (executionMode === VISUAL_STRICT_MODE) assertVisualStrictOperation(step?.type);
  switch (step.type) {
    case "agent_status": {
      const config = await getActiveRemoteConfig();
      return { capabilities: capabilities(config?.serverCapabilities || null), agentWindowId: await getAgentWindowId(), tabs: await listOwnedTabs(), tabAffinity: await getTabAffinity() };
    }
    case "adopt_tabs":
      return adoptUserTabs(state, step);
    case "release_lane_tabs":
      return releaseLaneTabs(step.laneId || state?.arguments?._prstudio_lane_id || "");
    case "local_studio":
      return executeRemoteBrowserStudio(state, step);
    case "ensure_page":
      return ensureOwnedPage(state, step);
    case "open_tab": {
      return createOwnedAgentTab(state, step.url, {
        taskId: state?.taskId || "",
        laneId: String(state?.arguments?._prstudio_lane_id || ""),
        expectedOrigin: step.expectedOrigin || "",
        expectedFinalUrl: step.expectedFinalUrl || "",
        guest: state.arguments?._rp_guest === true,
        waitUntil: step.waitUntil || "interactive",
        timeoutMs: Number(step.timeoutMs || 45000),
        navigationDeadlineAt: step.navigationDeadlineAt,
        reason: "open_tab",
      });
    }
    case "close_tab": {
      const tabId = await resolveTabId(state, step);
      return closeOwnedAgentTab(state, tabId, "close_tab");
    }
    case "list_tabs": {
      // Bringing a tab to the front is listed with the tabs rather than given a
      // tool of its own, the way the reference groups it. It matters more than
      // it looks: a tab that is not in the foreground has no compositor
      // surface, so this is the direct answer when a capture needs one.
      if (step.activate) {
        const target = await resolveTabId(state, step);
        const {windowId}=await assertOwnedTab(target);
        const liveWin=await revealOwnedTab(target,windowId);
        return { tabId: target, activated: true, windowId, windowState: liveWin.state, windowFocused: liveWin.focused, verified: true, applicationAccepted: true, effectVerified: true, verificationStrength: "application_readback" };
      }
      const laneId = String(state?.arguments?._prstudio_lane_id || "");
      const all = await listOwnedTabs();
      const tabs = laneId ? all.filter((tab) => String(tab?.laneId || "") === laneId) : all;
      return { tabs, count: tabs.length, laneId: laneId || null, isolated: Boolean(laneId) };
    }
    case "navigate": {
      const url = validateNavigationUrl(step.url);
      const page = await ensureOwnedPage(state, {
        ...step,
        url,
        expectedOrigin: step.expectedOrigin || new URL(url).origin,
        waitUntil: step.waitUntil || "interactive",
      });
      return { ...page, background: true, originSafe: true };
    }
    case "reload": {
      const tabId = await resolveTabId(state, step);
      return reloadOrStopOwnedTab(tabId, step);
    }
    case "profile_history":
    case "profile_bookmarks":
    case "profile_downloads":
      return executeBrowserProfileStep(step);
    case "history": {
      const tabId = await resolveTabId(state, step);
      await attachDebugger(tabId);
      const history = await cdp(tabId, "Page.getNavigationHistory", {});
      const delta = step.direction === "back" ? -1 : 1;
      const target = history.entries?.[Number(history.currentIndex) + delta];
      if (!target) throw codedError("history_entry_missing", `Nessuna navigazione ${step.direction} disponibile.`);
      const expectedUrl = validateNavigationUrl(target.url);
      let loaded = null;
      let actual = null;
      const requestedTimeout = Number(step.timeoutMs || step.timeout_ms || 15000);
      const deadline = Date.now() + (Number.isFinite(requestedTimeout) ? Math.max(250, Math.min(45000, requestedTimeout)) : 15000);
      try {
        await cdp(tabId, "Page.navigateToHistoryEntry", { entryId: target.id });
      } catch { /* Chrome may have already dispatched the navigation. */ }
      while (Date.now() < deadline) {
        throwIfTaskAborted();
        actual = await chrome.tabs.get(tabId).catch(() => null);
        if (!actual) break;
        // History navigation can swap renderer targets. Wait for the committed
        // URL before querying CDP, and retry only the observation.
        if (!actual.pendingUrl && urlMatches(String(actual.url || ""), expectedUrl)) {
          const position = await promiseWithTimeout(
            cdp(tabId, "Page.getNavigationHistory", {}), Math.max(1, deadline - Date.now()),
            () => codedError("CDP_TIMEOUT", "History readback exceeded the navigation deadline."),
          ).catch(() => null);
          throwIfTaskAborted();
          const current = position?.entries?.[Number(position.currentIndex)];
          if (current?.id === target.id) {
            const confirmed = await chrome.tabs.get(tabId).catch(() => null);
            if (confirmed && !confirmed.pendingUrl && urlMatches(String(confirmed.url || ""), expectedUrl)) loaded = confirmed;
            break;
          }
        }
        await abortableSleep(Math.min(100, Math.max(0, deadline - Date.now())), taskAbortController?.signal);
      }
      if (!loaded) {
        throwIfTaskAborted();
        actual = await chrome.tabs.get(tabId).catch(() => null);
        throw codedError("navigation_effect_unverified", "History entry was not confirmed. Read the current tab before retrying.", {
          tabId, requestedUrl: expectedUrl, actualUrl: String(actual?.url || ""), expectedHistoryEntryId: target.id,
          readback_required_before_retry: true, do_not_repeat_mutation: true,
          next_action: { action: "page_snapshot", arguments: { tab_id: tabId } },
        });
      }
      await updateOwnedTab(tabId, { url: loaded.url, title: loaded.title || "", expectedOrigin: new URL(loaded.url).origin, taskId: state.taskId });
      return { tabId, direction: step.direction, url: loaded.url, title: loaded.title || "", navigationVerified: true, historyEntryId: target.id };
    }
    case "wait_load": {
      const tabId = await resolveTabId(state, step);
      const requestedState = String(step.state || "complete").toLowerCase();
      if (["networkidle", "network_idle"].includes(requestedState)) {
        if (executionMode === VISUAL_STRICT_MODE) throw codedError("VISUAL_STRICT_BLOCKED", "Network observation requires the normal browser lane.");
        if (step.selector) throw codedError("network_idle_selector_conflict", "Wait for a selector in a separate browser step.");
        return waitForObservedNetworkIdle(tabId, step);
      }
      const effectiveState = ["interactive", "domcontentloaded"].includes(requestedState) ? "interactive" : requestedState;
      await waitForTab(tabId, effectiveState, step.timeoutMs || 30000);
      const tab = await chrome.tabs.get(tabId);
      const host = (() => { try { return new URL(tab.url || "").hostname; } catch { return ""; } })();
      const visualStrict = executionMode === VISUAL_STRICT_MODE;
      const spaStrategy = !visualStrict && (["interactive", "domcontentloaded"].includes(requestedState) || /(^|\.)search\.google\.com$/.test(host));
      let readiness = null;
      if (spaStrategy) readiness = await waitForSpaReady(tabId, step.timeoutMs || 30000, step.selector || "");
      if (visualStrict) await ensureVisualSessionLease(state, tabId);
      return { tabId, state: effectiveState, requestedState, effectiveState, strategy: visualStrict ? "visual_strict_tab_load_state" : spaStrategy ? "dom_ready_selector_readiness" : "tab_load_state", readiness };
    }
    case "wait_url": {
      const tabId = await resolveTabId(state, step);
      return waitForUrlEvent(tabId, step.url || "", step.timeoutMs || 30000);
    }
    case "verify_url": {
      const tabId = await resolveTabId(state, step);
      const ownership = await assertOwnedTab(tabId);
      const tab = await chrome.tabs.get(tabId);
      const evidence = compareUrlEvidence(tab.url || "", step.url || "");
      const result = {
        tabId,
        url: String(tab.url || ""),
        title: String(tab.title || ""),
        matched: evidence.matched,
        expectedUrl: evidence.expected,
        normalizedActual: evidence.normalizedActual,
        normalizedExpected: evidence.normalizedExpected,
        matchStrategy: evidence.matchStrategy,
        evidence: {
          observedAt: new Date().toISOString(),
          ownedTab: true,
          ownershipType: ownership.adoptedExternal ? "explicitly_adopted" : "agent_created",
          ...evidence,
        },
      };
      if (!evidence.matched) {
        return { ...result, verified: false, degraded: true, blocking: false, reason: "url_effect_unverified" };
      }
      return { ...result, verified: true, degraded: false, blocking: false };
    }
    case "wait_selector": {
      const tabId = await resolveTabId(state, step);
      if (step.condition !== undefined && executionMode === VISUAL_STRICT_MODE) {
        throw codedError("VISUAL_STRICT_BLOCKED", "DOM conditions require the normal browser lane.");
      }
      return waitForCdpSelector(tabId, step);
    }
    case "click":
    case "tap":
    case "hover":
    case "fill":
    case "type_text":
    case "press": {
      const tabId = await resolveTabId(state, step);
      return runNativeElementAction(tabId, step.type, step);
    }
    case "focus": {
      const tabId = await resolveTabId(state, step);
      const focused = await focusViaCdp(tabId, step).catch(() => null);
      if (focused?.executed) return focused;
      return runDomAction(tabId, step.type, step);
    }
    case "blur":
    case "select":
    case "select_text":
    case "check":
    case "extract_text":
    case "dom_snapshot":
    case "page_snapshot":
    case "computed_styles": {
      const tabId = await resolveTabId(state, step);
      if (step.type === "dom_snapshot" && step.view === "structure") return observeDomStructure(tabId, step);
      if (step.type === "computed_styles" && step.view === "node") return runDomAction(tabId, "inspect_node", step);
      if (step.type === "computed_styles" && ["matched", "listeners", "fonts"].includes(step.view)) {
        return inspectLiveDomNode(tabId, step);
      }
      let result = await runDomAction(tabId, step.type, step);
      if (["extract_text", "page_snapshot"].includes(step.type) && result?.observation?.mode !== "diff") {
        const currentUrl = String(result?.url || (await chrome.tabs.get(tabId)).url || "");
        const sparse = String(result?.text || "").trim().length < 800;
        if (sparse || /(^|\.)instagram\.com|(^|\.)facebook\.com|(^|\.)linkedin\.com/i.test((() => { try { return new URL(currentUrl).hostname; } catch { return ""; } })())) {
          result = { ...result, publicFallback: await extractPublicPageFallback(tabId).catch(() => null) };
        }
      }
      return result;
    }
    case "native_input": {
      const tabId = await resolveTabId(state, step);
      if (executionMode === VISUAL_STRICT_MODE) await ensureVisualSessionLease(state, tabId);
      let nativeEvents = Array.isArray(step.events) ? step.events : [];
      if (step.mode === "pointer_sequence") {
        const coordinateEvents = nativeEvents.filter((event) => Number.isFinite(Number(event?.x)) && Number.isFinite(Number(event?.y)));
        if (coordinateEvents.length) {
          const visual = await validateVisualCoordinateInput(tabId, step, coordinateEvents);
          if (!visual.ok) return { tabId, mode: step.mode, executed: false, degraded: false, blocking: true, ...visual };
          let coordinateIndex = 0;
          nativeEvents = nativeEvents.map((event) => (
            Number.isFinite(Number(event?.x)) && Number.isFinite(Number(event?.y))
              ? visual.points[coordinateIndex++]
              : event
          ));
        }
      }
      const commands = step.mode === "pointer_sequence" ? pointerSequence(nativeEvents)
        : step.mode === "keyboard_sequence" ? keyboardSequence(nativeEvents)
        : (() => { throw codedError("native_input_mode_invalid", `Modalità input nativo non valida: ${step.mode}`); })();
      return withOwnedTabForeground(tabId, async () => (
        { tabId, mode: step.mode, ...(await dispatchNativeCommands(tabId, commands)) }
      ), `native_input:${String(step.mode || "unknown")}`);
    }
    case "scroll": {
      const tabId = await resolveTabId(state, step);
      const visualStrict = executionMode === VISUAL_STRICT_MODE;
      if (step.mode !== "container" && (step.scrollLeft !== undefined || step.scrollTop !== undefined)) {
        throw codedError("container_scroll_invalid", "Container offsets require mode=container.", { preDispatch: true, executed: false });
      }
      if (step.mode === "container") {
        if (visualStrict) throw codedError("VISUAL_STRICT_BLOCKED", "Container scrolling requires the page DOM.");
        const { selector, scrollLeft: left, scrollTop: top } = step;
        const valid = value => value === undefined || (Number.isFinite(value) && Math.abs(value) <= 10_000_000);
        if (typeof selector !== "string" || !selector.trim() || selector.length > 4096 || step.targetRef || step.coordinates
          || step.role || step.label || step.name || step.text || step.xpath || (step.selectorType && !["css", "auto"].includes(step.selectorType))
          || (left === undefined && top === undefined) || !valid(left) || !valid(top)) {
          throw codedError("container_scroll_invalid", "Supply one exact CSS selector and at least one finite container offset.", { preDispatch: true, executed: false });
        }
        await ensureHostPermissionForTab(tabId);
        const identity = await currentCdpDocumentIdentity(tabId);
        const result = await callCdpDomPrimitive(tabId, "scroll_container", { selector, left, top });
        const sameDocument = (await currentCdpDocumentIdentity(tabId).catch(() => null))?.documentKey === identity.documentKey;
        const verified = sameDocument && result.viewportUnchanged && result.offsetsMatched;
        return { tabId, ...result, sameDocument, verified, effectVerified: verified,
          verificationStrength: "container_offset_readback" };
      }
      if (visualStrict) {
        await ensureVisualSessionLease(state, tabId);
        if (step.targetRef || step.target_ref || step.selector || step.role || step.name || step.label) {
          throw codedError("VISUAL_STRICT_BLOCKED", "visual_strict non consente target DOM/AX per lo scroll; usare wheel/coordinate.", { tabId });
        }
      }
      return withOwnedTabForeground(tabId, async () => {
        // A reference means "put this element where I can see it", which is a
        // different request from "move the page by this much". Resolve geometry
        // only after foreground activation so hit-testing and compositor state
        // describe the exact surface that receives the native input.
        if (step.targetRef || step.target_ref || step.selector || step.role || step.name || step.label) {
          await attachDebugger(tabId);
          const located = await locateViaAccessibilityCdp(tabId, cdpDomArgs(step, "scroll"));
          if (located?.element) {
            return { tabId, scrolledIntoView: true, element: located.element, point: located.point || null };
          }
          return { tabId, scrolledIntoView: false, reason: "target_not_located" };
        }
        if (step.progressive || step.to === "bottom") return progressiveScrollForeground(tabId, { restore: false, visualStrict });
        const dimensions = await pageDimensions(tabId, { visualStrict });
        const commands = pointerSequence([{ type: "wheel", x: Math.round(dimensions.viewportWidth / 2), y: Math.round(dimensions.viewportHeight / 2), deltaX: Number(step.x || 0), deltaY: Number(step.y || 0) }]);
        return { tabId, scroll: { x: Number(step.x || 0), y: Number(step.y || 0) }, ...(await dispatchNativeCommands(tabId, commands)) };
      }, "native_scroll");
    }
    case "accessibility_snapshot": {
      const tabId = await resolveTabId(state, step);
      const snapshot = await deepAccessibilitySnapshot(tabId);
      if (!snapshot.nodes.length) throw codedError('accessibility_snapshot_unavailable', 'Nessun albero AX leggibile: non equivale a controlli assenti.');
      const { nodes, ...metadata } = snapshot;
      const page = globalThis.__RPSUITE_OBSERVATION_BUDGET_V1__.pagePayload('', 'text', nodes, step, { tabId, ...metadata });
      page.nodes = page.interactive || []; delete page.interactive;
      globalThis.__RPSUITE_OBSERVATION_BUDGET_V1__.measure(page);
      return page;
    }
    case "find_elements": {
      // Ask what matches, instead of being handed one silent guess. The refs
      // returned here are the same targetRef the click path resolves, so the
      // model reads the candidates, picks, and acts on that exact element.
      const tabId = await resolveTabId(state, step);
      await attachDebugger(tabId);
      return { tabId, ...(await findElementCandidates(tabId, step)) };
    }
    case "screenshot": {
      const tabId = await resolveTabId(state, step);
      const visualStrict = executionMode === VISUAL_STRICT_MODE;
      const visualLease = visualStrict ? await ensureVisualSessionLease(state, tabId) : null;
      const deadlineAt = Date.now() + SCREENSHOT_STEP_TIMEOUT_MS;
      const captureDeadlineAt = Math.min(deadlineAt - SCREENSHOT_UPLOAD_TIMEOUT_MS, Date.now() + SCREENSHOT_CAPTURE_TIMEOUT_MS);
      const annotate = step.annotate === true;
      const comparison = screenshotComparisonOptions(step.comparison);
      if (annotate && visualStrict) throw codedError("VISUAL_STRICT_BLOCKED", "DOM-backed screenshot annotations require the normal browser lane.");
      if (annotate && (step.fullPage || step.lazyLoad || step.region)) {
        throw codedError("screenshot_annotation_viewport_only", "Interactive annotation requires a viewport screenshot.");
      }
      if (comparison?.error) throw codedError(comparison.error, "Invalid screenshot comparison parameters.");
      let comparisonBinding = null;
      let baseline = null;
      if (comparison) {
        if (annotate || step.fullPage || step.lazyLoad || step.region || step.scale || !["auto", "png"].includes(step.format || "auto")) {
          throw codedError("screenshot_comparison_viewport_only", "Pixel comparison requires an unannotated, unscaled PNG viewport.");
        }
        const owner = String(state?.arguments?._mcp_owner_hash || "");
        if (!/^[a-f0-9]{64}$/.test(owner)) {
          throw codedError("screenshot_comparison_owner_required", "Pixel comparison requires an authenticated connector job.");
        }
        const target = await assertTargetBinding(tabId, step, state);
        const frame = await chrome.webNavigation.getFrame({ tabId, frameId: 0 }).catch(() => null);
        if (!target.record.ownershipNonce || !frame?.documentId || frame.url !== target.url) {
          throw codedError("screenshot_comparison_document_unavailable", "The tab has no stable main document.");
        }
        const scope = JSON.stringify([owner, tabId, target.record.ownershipNonce, target.origin]);
        comparisonBinding = { scope, documentId: frame.documentId, url: frame.url };
        if (comparison.mode === "compare") {
          const found = await readScreenshotComparison(comparison.reference, scope);
          if (!found.available) throw codedError(found.code, "The screenshot comparison reference is unavailable.");
          baseline = found.row;
        }
      }
      const marks = annotate ? await gatherScreenshotTargets(tabId, step.maxMarks, captureDeadlineAt) : null;
      // Measure the live emulation immediately before capture. Chromium can
      // settle or restore its surface metrics after the frame is captured.
      // captureScreenshot separately requires the exact bitmap dimensions.
      const viewport = step.expectedViewport ? await verifiedViewportEvidence(tabId, step.expectedViewport, { failClosed: true, settleRetries: 3 }) : null;
      const image = await captureScreenshot(tabId, Boolean(step.fullPage), Boolean(step.lazyLoad), { region: step.region || null, scale: Number(step.scale || 0) || 0, format: annotate || comparison ? "png" : step.format, quality: step.quality, maxPixels: step.maxPixels || step.max_pixels, exactViewport: Boolean(comparison || step.exactViewport || step.expectedViewport), expectedViewport: step.expectedViewport || null, deadlineAt: captureDeadlineAt, visualStrict });
      const coordinateContext = await registerVisualCaptureContext(tabId, image);
      let pixelComparison = null;
      if (comparison) {
        const frame = await chrome.webNavigation.getFrame({ tabId, frameId: 0 }).catch(() => null);
        if (frame?.documentId !== comparisonBinding.documentId || frame.url !== comparisonBinding.url) {
          releaseScreenshotBuffer(image);
          throw codedError("screenshot_comparison_document_changed", "The tab navigated during pixel capture.");
        }
        pixelComparison = await screenshotComparison(image, coordinateContext, comparison, comparisonBinding.scope, baseline);
      }
      const annotations = marks ? await annotateViewportScreenshot(tabId, image, coordinateContext, marks) : null;
      return {
        tabId, artifact: await storeScreenshotArtifact(image, state, null, { deadlineAt }), width: image.width, height: image.height,
        requestedWidth: image.requestedWidth, requestedHeight: image.requestedHeight, fullPage: Boolean(step.fullPage),
        fullPageComplete: image.fullPageComplete, truncatedForSafety: image.truncatedForSafety, format: image.format,
        captureMode: image.captureMode, downgradeLevel: image.downgradeLevel, scroll: image.scroll || null,
        capture_id: coordinateContext.captureId, coordinate_space: "screenshot_pixel", coordinateContext,
        viewport, viewportVerified: viewport ? viewport.matched : undefined,
        ...(annotations ? { annotations } : {}),
        ...(pixelComparison ? { pixelComparison } : {}),
        visualSession: visualSessionReceipt(visualLease)
      };
    }
    case "screenshot_element": {
      const tabId = await resolveTabId(state, step);
      const deadlineAt = Date.now() + SCREENSHOT_STEP_TIMEOUT_MS;
      const located = await runDomAction(tabId, "locate", step);
      const captureDeadlineAt = Math.min(deadlineAt - SCREENSHOT_UPLOAD_TIMEOUT_MS, Date.now() + SCREENSHOT_CAPTURE_TIMEOUT_MS);
      const image = await captureElementScreenshot(tabId, located.element?.boundingBox, { deadlineAt: captureDeadlineAt });
      const coordinateContext = await registerVisualCaptureContext(tabId, image);
      return { tabId, element: located.element, artifact: await storeScreenshotArtifact(image, state, null, { deadlineAt }), width: image.width, height: image.height, capture_id: coordinateContext.captureId, coordinate_space: "screenshot_pixel", coordinateContext };
    }
    case "pdf": {
      const tabId = await resolveTabId(state, step);
      return printBrowserPdf(tabId, step, state);
    }
    case "network_report": {
      const tabId = await resolveTabId(state, step);
      if (step.view === "connections") return observeNetworkConnections(tabId, step.sampleMs);
      if (step.view === "resources") return observeBrowserResources(tabId, step);
      await attachDebugger(tabId);
      return { tabId, events: networkBuffers.get(tabId) || [] };
    }
    case "console_report": {
      const tabId = await resolveTabId(state, step);
      await attachDebugger(tabId);
      return { tabId, events: consoleBuffers.get(tabId) || [] };
    }
    case "page_errors": {
      const tabId = await resolveTabId(state, step);
      await attachDebugger(tabId);
      const events = (consoleBuffers.get(tabId) || []).filter((item) => ["Runtime.exceptionThrown", "Log.entryAdded"].includes(item.method));
      return { tabId, events, count: events.length };
    }
    case "headers": {
      const tabId = await resolveTabId(state, step);
      await attachDebugger(tabId);
      const events = (networkBuffers.get(tabId) || []).filter((item) => item.method === "Network.responseReceived");
      const latest = events.at(-1)?.params?.response || null;
      return { tabId, response: latest ? { url: latest.url || "", status: latest.status, mimeType: latest.mimeType || "", headers: latest.headers || {} } : null };
    }
    case "cdp": {
      const tabId = await resolveTabId(state, step);
      return { tabId, result: await cdp(tabId, step.method, step.params || {}, "raw") };
    }
    case "emulation": {
      const tabId = await resolveTabId(state, step);
      return { tabId, ...(await applyEmulation(tabId, step.command, step.value)) };
    }
    case "service_workers": {
      const tabId = await resolveTabId(state, step);
      const tab = await chrome.tabs.get(tabId);
      const ownedOrigin = new URL(tab.url || "").origin;
      const rows = await chrome.scripting.executeScript({
        target: { tabId, allFrames: false },
        func: async () => {
          if (!("serviceWorker" in navigator)) return { available: false, controller: null, registrations: [] };
          const registrations = await navigator.serviceWorker.getRegistrations();
          const worker = (value) => value ? { scriptURL: value.scriptURL || "", state: value.state || "" } : null;
          return {
            available: true,
            controller: worker(navigator.serviceWorker.controller),
            registrations: registrations.slice(0, 100).map((registration) => ({
              scope: registration.scope || "", updateViaCache: registration.updateViaCache || "",
              installing: worker(registration.installing), waiting: worker(registration.waiting), active: worker(registration.active),
            })),
          };
        },
      });
      return { tabId, origin: ownedOrigin, ...(rows?.[0]?.result || { available: false, registrations: [] }) };
    }
    case "accessibility_scan": {
      const tabId = await resolveTabId(state, step);
      return runDomAction(tabId, "accessibility_scan", step);
    }
    case "core_web_vitals": {
      const tabId = await resolveTabId(state, step);
      if (step.view === "runtime") return observePerformanceRuntime(tabId, step.sampleMs);
      if (step.view === "memory") return observeHeapUsage(tabId, step.sampleMs);
      const rows = await chrome.scripting.executeScript({
        target: { tabId, frameIds: [0] },
        world: "MAIN",
        func: () => {
          const runtime = globalThis.__PRSTUDIO_WEB_VITALS__;
          if (!runtime || typeof runtime.snapshot !== "function") {
            return {
              source: "performance_observer_runtime_unavailable",
              metrics: { LCP: null, CLS: null, INP: null },
              supported: { lcp: false, cls: false, inp: false, softNavigation: false },
            };
          }
          return runtime.snapshot();
        },
      });
      const vitals = rows?.[0]?.result || null;
      return {
        tabId,
        provider: "web_vitals_6_0_1_semantics",
        provenance: "GoogleChrome/web-vitals v6.0.1 algorithm-compatible MAIN-world PerformanceObserver collector",
        ...(vitals || { source: "collector_no_result", metrics: { LCP: null, CLS: null, INP: null } }),
      };
    }
    case "capture_baseline": {
      const tabId = await resolveTabId(state, step);
      const expectedViewport = step.expectedViewport || null;
      const viewport = expectedViewport ? await verifiedViewportEvidence(tabId, expectedViewport, { failClosed: true }) : null;
      const deadlineAt = Date.now() + SCREENSHOT_STEP_TIMEOUT_MS;
      const image = await captureScreenshot(tabId, step.fullPage !== false, step.lazyLoad === true, {
        exactViewport: Boolean(expectedViewport || step.exactViewport), expectedViewport, visualStrict: true,
        deadlineAt: Math.min(deadlineAt - SCREENSHOT_UPLOAD_TIMEOUT_MS, Date.now() + SCREENSHOT_CAPTURE_TIMEOUT_MS),
      });
      let hash = "";
      let artifact = null;
      try {
        hash = await sha256Text(image.dataUrl);
        artifact = await storeScreenshotArtifact(image, state, null, { deadlineAt });
      } finally {
        releaseScreenshotBuffer(image);
      }
      const name = step.name || "default";
      const tab = await chrome.tabs.get(tabId);
      const baselines = await getBaselines();
      baselines[name] = { hash, tabId, url: tab.url, at: Date.now(), artifactId: artifact?.artifact_id || "", viewport: viewport?.actual || null };
      await chrome.storage.local.set({ [STORAGE_KEYS.BASELINES]: baselines });
      return { tabId, baseline: name, hash, artifact, viewport, viewportVerified: viewport ? viewport.matched : undefined, url: tab.url };
    }
    case "compare_baseline":
    case "visual_assert":
    case "verify_pixel": {
      const tabId = await resolveTabId(state, step);
      const image = await captureScreenshot(tabId, true, true);
      let hash;
      try { hash = await sha256Text(image.dataUrl); }
      finally { releaseScreenshotBuffer(image); }
      const baselines = await getBaselines();
      const base = baselines[step.name || "default"] || null;
      return { tabId, baseline: step.name || "default", currentHash: hash, baselineHash: base?.hash || "", equal: Boolean(base && base.hash === hash) };
    }
    case "verify_dom": {
      const tabId = await resolveTabId(state, step);
      const snapshot = await runDomAction(tabId, "page_snapshot", { ...step, includeInteractive: true });
      const expectedText = String(step.expected?.text || step.expected?.contains || "");
      return { tabId, matched: expectedText ? snapshot.text.includes(expectedText) : true, snapshot };
    }
    case "dialog": {
      const tabId = await resolveTabId(state, step);
      await attachDebugger(tabId);
      await cdp(tabId, "Page.handleJavaScriptDialog", { accept: Boolean(step.accept), promptText: step.promptText || undefined });
      return { tabId, accepted: Boolean(step.accept) };
    }
    case "ocr": {
      const tabId = await resolveTabId(state, step);
      const image = await captureScreenshot(tabId, false, false);
      try {
        const artifact = await storeScreenshotArtifact(image, state, null, { releaseData: false });
        const ocr = await runOcr(image, step.language || "ita+eng");
        return { tabId, artifact, ocr };
      } finally {
        releaseScreenshotBuffer(image);
      }
    }
    case "perception_frame": {
      const tabId = await resolveTabId(state, step);
      return capturePerceptionFrame(tabId, state, { viewerOnly: Boolean(step.viewerOnly || step.viewer_only), maxPixels: step.maxPixels || step.max_pixels });
    }
    case "javascript_exec": {
      const tabId = await resolveTabId(state, step);
      return executeJavascriptSource(tabId, step.expression ?? step.script ?? step.source ?? step.code ?? step.function ?? "", step.timeoutMs || step.timeout || 30000, step);
    }
    case "webmcp_discover": {
      const tabId = await resolveTabId(state, step);
      return { tabId, ...(await discoverWebMcpTools(tabId)) };
    }
    case "webmcp_invoke": {
      const tabId = await resolveTabId(state, step);
      return { tabId, ...(await invokeWebMcpTool(tabId, step.toolName || step.tool_name, step.input || {}, { toolRef: step.toolRef || step.tool_ref || "", frameId: step.frameId ?? step.frame_id })) };
    }
    case "design_audit": {
      const tabId = await resolveTabId(state, step);
      return captureDesignAudit(tabId);
    }
    case "motion_audit": {
      const tabId = await resolveTabId(state, step);
      return captureMotionAudit(tabId);
    }
    case "observation_bundle": {
      const tabId = await resolveTabId(state, step);
      const observation = await captureObservationBundle(tabId, { ...step, includeScreenshot: step.includeScreenshot !== false }, state);
      if (step.zeroContext) {
        throw codedError(
          "orchestrator_structure_required",
          "Zero-context objective interpretation is disabled. ChatGPT/model must select the exact browser operation and arguments before execution."
        );
      }
      return observation;
    }
    case "social_snapshot": {
      const tabId = await resolveTabId(state, step);
      return captureSocialSnapshot(tabId, step, state);
    }
    case "autonomous_agent_disabled": {
      throw codedError(
        "browser_autonomous_agent_disabled",
        "Autonomous browser planning is disabled. ChatGPT/model is the sole semantic orchestrator; the Browser Extension executes exact structured actions only."
      );
    }
    case "search_console":
      return executeSearchConsoleStep(state, step);
    case "contract_action":
      return executeKnownContractAction(state, step, internal);
    case "wait":
      await sleep(Number(step.ms || 1000));
      return { waitedMs: Number(step.ms || 1000) };
    default:
      throw codedError("contract_executor_missing", `Passaggio ${step.type} non presente nel runtime Browser Agent 1.0.0.`);
  }
}

function cdpDomArgs(step = {}, action = "") {
  return {
    targetRef: step.targetRef || step.target_ref || "",
    selector: step.selector || "",
    selectorType: step.selectorType || "auto",
    text: step.text || "",
    role: step.role || "",
    name: step.name || "",
    label: step.label || "",
    xpath: step.xpath || "",
    coordinates: step.coordinates || null,
    captureId: step.captureId || step.capture_id || "",
    coordinateSpace: step.coordinateSpace || step.coordinate_space || "",
    coordinateContextValidated: step.coordinateContextValidated === true || step._coordinateContextValidated === true,
    value: step.value ?? step.checked ?? "",
    key: step.key || "",
    append: Boolean(step.append),
    clickCount: Number(step.clickCount || 1),
    x: Number(step.x || 0),
    y: Number(step.y || 0),
    to: step.to || "",
    properties: Array.isArray(step.properties) ? step.properties : [],
    includeInteractive: Boolean(step.includeInteractive),
    maxChars: Number(step.maxChars || step.max_chars || 0),
    maxBytes: Number(step.maxBytes || step.max_bytes || 64000),
    maxItems: Number(step.maxItems || step.max_items || 60),
    offset: Number(step.offset || 0),
    interactiveOffset: Number(step.interactiveOffset || step.interactive_offset || 0),
    expectedFingerprint: String(step.expectedFingerprint || step.expected_fingerprint || ""),
    observationMode: String(step.observationMode || step.observation_mode || "full"),
    baseGeneration: String(step.baseGeneration || step.base_generation || ""),
    frameId: Number(step.frameId ?? step.frame_id ?? 0),
    keyDelayMs: Number(step.keyDelayMs ?? 0),
    intendedAction: step.intendedAction || action,
    targetRefRebindAllowed: step.targetRefRebindAllowed === true || step._targetRefRebindAllowed === true,
    expectedTag: String(step.expectedTag || step.expected_tag || ""),
    expectedInputType: String(step.expectedInputType || step.expected_input_type || ""),
    expectedFieldName: String(step.expectedFieldName || step.expected_field_name || ""),
  };
}

function axProp(node, name) {
  const item = (node?.properties || []).find((prop) => String(prop?.name || "") === String(name || ""));
  return item?.value?.value;
}

function quadBox(model = {}) {
  const quad = model?.border || model?.content || model?.padding || [];
  if (!Array.isArray(quad) || quad.length < 8) return null;
  const xs = [quad[0], quad[2], quad[4], quad[6]].map(Number);
  const ys = [quad[1], quad[3], quad[5], quad[7]].map(Number);
  if (![...xs, ...ys].every(Number.isFinite)) return null;
  const left = Math.min(...xs), right = Math.max(...xs), top = Math.min(...ys), bottom = Math.max(...ys);
  return { x: left, y: top, pageX: left, pageY: top, width: Math.max(0, right - left), height: Math.max(0, bottom - top) };
}

function axDescriptor(node, sessionId = "") {
  const role = String(node?.role?.value || "").toLowerCase();
  const name = String(node?.name?.value || "").replace(/\s+/g, " ").trim();
  const value = String(node?.value?.value ?? "").replace(/\s+/g, " ").trim();
  const disabled = Boolean(axProp(node, "disabled"));
  const focusable = Boolean(axProp(node, "focusable"));
  const editable = Boolean(axProp(node, "editable")) || ["textbox", "searchbox", "combobox", "spinbutton"].includes(role);
  const clickable = ["button", "link", "menuitem", "tab", "checkbox", "radio", "switch", "option"].includes(role) || Boolean(axProp(node, "hasPopup"));
  return {
    targetRef: `ax_${String(sessionId || "root")}_${String(node?.nodeId || node?.backendDOMNodeId || "")}`,
    role,
    accessibleName: name,
    text: name || value,
    label: name,
    context: String(node?.description?.value || ""),
    clickable,
    focusable,
    contentEditable: editable,
    disabled,
    ariaHidden: Boolean(axProp(node, "hidden")),
    pointerEventsNone: false,
    inViewport: true,
    occluded: undefined,
    inDialog: Boolean(axProp(node, "modal")),
    centerDistance: 0.5,
    selector: "",
    frameId: String(node?.frameId || ""),
    backendDOMNodeId: Number(node?.backendDOMNodeId || 0),
    cdpSessionId: String(sessionId || ""),
    source: "cdp_accessibility",
  };
}

async function cdpAxNodes(tabId, sessionId = "", frameId = "") {
  const params = frameId ? { frameId: String(frameId) } : {};
  try {
    const response = sessionId
      ? await debuggerSessionCommandWithTimeout(tabId, sessionId, "Accessibility.getFullAXTree", params, 5000)
      : await debuggerCommandWithTimeout(tabId, "Accessibility.getFullAXTree", params, 5000, "ax_tree_timeout");
    return Array.isArray(response?.nodes) ? response.nodes : [];
  } catch (error) { if (sessionId) return []; throw error; }
}

async function deepAccessibilitySnapshot(tabId) {
  const id = Number(tabId || 0);
  await attachDebugger(id);
  await ensureFrameAutoAttach(id).catch(() => {});
  const rootNodes = await cdpAxNodes(id, "", "");
  const nodes = rootNodes.map((node) => ({ ...node, cdpSessionId: "", cdpTargetType: "page" }));
  let oopifNodeCount = 0;
  let sessionCount = 0;
  for (const [sessionId, meta] of [...(cdpChildSessionsByTab.get(id) || new Map()).entries()].slice(0, 64)) {
    sessionCount += 1;
    await initializeChildCdpSession(id, sessionId).catch(() => {});
    const childNodes = await cdpAxNodes(id, sessionId, "");
    oopifNodeCount += childNodes.length;
    for (const node of childNodes) nodes.push({
      ...node,
      cdpSessionId: String(sessionId),
      cdpTargetType: String(meta?.type || "iframe"),
      cdpTargetUrl: String(meta?.url || ""),
    });
  }
  return {
    nodes, nodeCount: nodes.length, rootNodeCount: rootNodes.length, oopifNodeCount,
    cdpSessionCount: sessionCount, deep: true, source: "cdp_accessibility_multi_target",
  };
}

async function cdpTopLayerBackendNodeIds(tabId, sessionId = "") {
  try {
    const response = sessionId
      ? await debuggerSessionCommandWithTimeout(tabId, sessionId, "DOM.getTopLayerElements", {}, 3000)
      : await debuggerCommandWithTimeout(tabId, "DOM.getTopLayerElements", {}, 3000, "cdp_top_layer_timeout");
    const backendIds = new Set();
    for (const nodeId of Array.isArray(response?.nodeIds) ? response.nodeIds.slice(0, 128) : []) {
      const described = sessionId
        ? await debuggerSessionCommandWithTimeout(tabId, sessionId, "DOM.describeNode", { nodeId: Number(nodeId) }, 2000).catch(() => ({}))
        : await debuggerCommandWithTimeout(tabId, "DOM.describeNode", { nodeId: Number(nodeId) }, 2000, "cdp_top_layer_describe_timeout").catch(() => ({}));
      const backendId = Number(described?.node?.backendNodeId || 0);
      if (backendId) backendIds.add(backendId);
    }
    return backendIds;
  } catch { return new Set(); }
}

async function cdpSearchNodeIds(tabId, query, sessionId = "", limit = 20) {
  const value = String(query || "").trim();
  if (!value) return [];
  let searchId = "";
  try {
    const found = sessionId
      ? await debuggerSessionCommandWithTimeout(tabId, sessionId, "DOM.performSearch", { query: value, includeUserAgentShadowDOM: true }, 4000)
      : await debuggerCommandWithTimeout(tabId, "DOM.performSearch", { query: value, includeUserAgentShadowDOM: true }, 4000, "cdp_dom_search_timeout");
    searchId = String(found?.searchId || "");
    const count = Math.max(0, Math.min(Number(found?.resultCount || 0), Math.max(1, Number(limit || 20))));
    if (!searchId || !count) return [];
    const results = sessionId
      ? await debuggerSessionCommandWithTimeout(tabId, sessionId, "DOM.getSearchResults", { searchId, fromIndex: 0, toIndex: count }, 4000)
      : await debuggerCommandWithTimeout(tabId, "DOM.getSearchResults", { searchId, fromIndex: 0, toIndex: count }, 4000, "cdp_dom_search_results_timeout");
    return Array.isArray(results?.nodeIds) ? results.nodeIds.map(Number).filter(Boolean) : [];
  } catch { return []; }
  finally {
    if (searchId) {
      const discard = { searchId };
      if (sessionId) debuggerSessionCommandWithTimeout(tabId, sessionId, "DOM.discardSearchResults", discard, 1500).catch(() => {});
      else debuggerCommandWithTimeout(tabId, "DOM.discardSearchResults", discard, 1500, "cdp_dom_search_discard_timeout").catch(() => {});
    }
  }
}

async function locateSelectorInCdpSession(tabId, selector, sessionId = "", geometryRequired = true) {
  // The page may replace frontend DOM node IDs between read commands. Recover
  // only an invalidated-node read, once, on this exact tab/session/selector.
  // No input is replayed and no different semantic target is substituted.
  for (let attempt = 0; attempt < 2; attempt++) {
    try { return await locateSelectorInCdpSessionOnce(tabId, selector, sessionId, geometryRequired); }
    catch (error) {
      if (attempt || !/could not find node|no node with given id|node.*(?:detached|not found)|cannot find context|execution context was destroyed/i.test(String(error?.message || error))) return null;
      await sleep(75);
    }
  }
  return null;
}

async function locateSelectorInCdpSessionOnce(tabId, selector, sessionId = "", geometryRequired = true) {
  const send = (method, params = {}, timeout = 5000) => sessionId
    ? debuggerSessionCommandWithTimeout(tabId, sessionId, method, params, timeout)
    : debuggerCommandWithTimeout(tabId, method, params, timeout, `cdp_selector_${method.replace(/[^a-z0-9]+/gi, "_").toLowerCase()}_timeout`);
  try {
    // CSS lookup needs the document root, not serialization of every descendant.
    // Deep trees on large sites can exhaust CDP before querySelector is attempted.
    const doc = await send("DOM.getDocument", { depth: 1, pierce: true });
    let nodeId = 0;
    try {
      const found = await send("DOM.querySelector", { nodeId: Number(doc?.root?.nodeId || 0), selector });
      nodeId = Number(found?.nodeId || 0);
    } catch { nodeId = 0; }
    let strategy = "cdp_css";
    if (!nodeId) {
      const searched = await cdpSearchNodeIds(tabId, selector, sessionId, 20);
      nodeId = Number(searched[0] || 0);
      strategy = "cdp_dom_search_shadow";
    }
    if (!nodeId) return null;
    const described = await send("DOM.describeNode", { nodeId }).catch(() => ({}));
    const backendDOMNodeId = Number(described?.node?.backendNodeId || 0);
    if (!geometryRequired) {
      return backendDOMNodeId && described.node.nodeType === 1
        ? { nodeId, backendDOMNodeId, cdpSessionId: String(sessionId || ""), strategy } : null;
    }
    const model = await send("DOM.getBoxModel", { nodeId });
    const boundingBox = quadBox(model?.model || {});
    if (!boundingBox || boundingBox.width <= 0 || boundingBox.height <= 0) return null;
    const topLayer = await cdpTopLayerBackendNodeIds(tabId, sessionId);
    return {
      nodeId, backendDOMNodeId, boundingBox, hitPoint: centerOfBox(boundingBox),
      cdpSessionId: String(sessionId || ""), inTopLayer: backendDOMNodeId ? topLayer.has(backendDOMNodeId) : false,
      strategy,
    };
  } catch (error) { throw error; }
}

// Every addressable element on the page, across every frame, as scoreable
// descriptors each carrying a stable targetRef.
//
// Extracted from locateViaAccessibilityCdp so the resolver and the candidate
// listing share one collection. Two independent walks of the accessibility
// tree would eventually disagree about what exists, and offering the model an
// element that the click path cannot then resolve is worse than offering none.
async function collectAxCandidates(tabId, args = {}) {
  const captured = await collectCdpFirstCandidates(tabId, { persist: true });
  const candidates = Array.isArray(captured?.candidates) ? captured.candidates : [];
  const hasSemantic = Boolean(args.role || args.name || args.text || args.label || args.targetRef || args.target_ref);
  if (!hasSemantic) return candidates;
  // Do not pre-filter by fuzzy semantics here. rankSemanticTargets owns the
  // single scoring policy used by both find and click/re-grounding.
  return candidates;
}


/**
 * List the elements that match a description, instead of silently choosing one.
 *
 * WHY THIS EXISTS
 * ---------------
 * locateViaAccessibilityCdp ranks every element on the page and returns the top
 * one, and returns null when its score falls below 75. The model never sees the
 * alternatives and never sees the score. So a resolver that picked the wrong
 * element and a resolver that found nothing are indistinguishable from outside,
 * and neither is correctable: there is nothing to correct it with.
 *
 * The reference tooling works the other way round. You ask for "the add to cart
 * button for the first product", you get back the candidates with their roles
 * and accessible names, you read them, you pick, and you act on that reference.
 * On a real catalogue page that returns two dozen buttons whose names differ
 * only by product, and choosing correctly is trivial for a reader and a coin
 * flip for a scorer.
 *
 * The pieces were already here. axDescriptor emits a stable targetRef,
 * scoreTarget gives an exact targetRef match 1000 points, and
 * rankSemanticTargets already takes a limit. What was missing was any way to
 * ask.
 *
 * The 75-point floor is deliberately NOT applied. A weak match the model can
 * see and reject is strictly better than a null it cannot interpret.
 *
 * @param {number} tabId Tab to search.
 * @param {object} args query/role/name/text/label/limit.
 * @returns {Promise<object>} Candidates with refs, ordered best first.
 */
async function findElementCandidates(tabId, args = {}) {
  const phrase = String(args.query || "").trim().slice(0, 400);
  const limit = Math.max(1, Math.min(20, Number(args.limit || 20)));

  // A natural-language phrase is matched against every lexical field, because a
  // person describing "the add to cart button" may be naming the accessible
  // name, the visible text or the label, and does not know which.
  const query = {
    role: String(args.role || "").toLowerCase(),
    name: String(args.name || phrase || ""),
    text: String(args.text || phrase || ""),
    label: String(args.label || phrase || ""),
    selector: String(args.selector || ""),
    intendedAction: String(args.intended_action || args.intendedAction || "click"),
  };

  // One identity universe: CDP AX plus CDP DOMSnapshot candidates.
  const captured = await collectCdpFirstCandidates(tabId, { persist: true });
  const candidates = captured.candidates;
  const axCandidates = candidates.filter(target => target.source === "cdp_first_ax_dom_snapshot");
  const domCandidates = candidates.filter(target => target.source !== "cdp_first_ax_dom_snapshot");

  // Rank one past the limit so "there are more" is a fact rather than a guess.
  const ranked = rankSemanticTargets(candidates, query, { limit: limit + 1 });
  const truncated = ranked.length > limit;
  const shown = ranked.slice(0, limit);
  await retainExposedCdpDescriptors(tabId, captured, shown.map(row => row.target?.targetRef));

  return {
    query: phrase,
    scanned: candidates.length,
    scanned_dom: domCandidates.length,
    scanned_ax: axCandidates.length,
    returned: shown.length,
    truncated,
    sources: {
      cdp_first: axCandidates.length,
      cdp_dom_snapshot: domCandidates.length,
    },
    // Mirrors what the reference tool tells a caller: narrow the description
    // rather than paging, because the ranking is only meaningful near the top.
    guidance: truncated
      ? "More elements matched than are shown. Describe the target more specifically rather than asking for more results."
      : "",
    elements: shown.map((row) => ({
      target_ref: String(row?.target?.targetRef || ""),
      role: String(row?.target?.role || ""),
      name: String(row?.target?.accessibleName || ""),
      text: String(row?.target?.text || "").slice(0, 200),
      label: String(row?.target?.label || "").slice(0, 200),
      clickable: Boolean(row?.target?.clickable),
      editable: Boolean(row?.target?.contentEditable),
      disabled: Boolean(row?.target?.disabled),
      inViewport: row?.target?.inViewport !== false,
      boundingBox: row?.target?.boundingBox || null,
      source: String(row?.target?.source || ""),
      frame_id: Number(row?.target?.frameId || 0),
      score: Number(row?.score || 0),
    })),
  };
}

async function locateViaAccessibilityCdp(tabId, args = {}) {
  const candidates = await collectAxCandidates(tabId, args);
  if (!candidates.length) return null;
  const requestedRef = String(args.targetRef || args.target_ref || "");
  const query = { targetRef: requestedRef, role: args.role || "", name: args.name || "", text: args.text || "", label: args.label || "", intendedAction: args.intendedAction || "click" };
  const ranked = rankSemanticTargets(candidates, query, { limit: 2 });
  const best = ranked[0] || null;
  if (requestedRef && (!best?.target || String(best.target.targetRef || "") !== requestedRef)) {
    return { ok: false, matched: false, error: "semantic_target_stale", requiresRegrounding: true, target_ref: requestedRef, message: "Il targetRef AX/CDP non è più presente; acquisire nuova evidenza invece di cambiare bersaglio." };
  }
  if (!best?.target || best.score < 75) return null;
  if (semanticSelectionAmbiguous(ranked, query)) {
    return {
      ok: false,
      matched: false,
      error: "semantic_target_ambiguous",
      message: "Più target AX/CDP hanno la stessa identità semantica; acquisire nuova evidenza o specificare un target univoco.",
      match: { strategy: "cdp_accessibility", strict: true, score: Number(best.score || 0), runnerUp: Number(ranked[1]?.score || 0) },
    };
  }
  const target = { ...best.target };
  try {
    const model = target.cdpSessionId
      ? await debuggerSessionCommandWithTimeout(tabId, target.cdpSessionId, "DOM.getBoxModel", { backendNodeId: target.backendDOMNodeId }, 3000)
      : await debuggerCommandWithTimeout(tabId, "DOM.getBoxModel", { backendNodeId: target.backendDOMNodeId }, 3000, "ax_box_timeout");
    target.boundingBox = quadBox(model?.model || {});
  } catch { target.boundingBox = null; }
  if (!target.boundingBox) return null;
  return { ok: true, matched: true, element: target, match: { strategy: "cdp_accessibility", score: best.score, semanticStrength: best.semanticStrength, reasons: best.reasons } };
}

function unavailableCdpMatch(error) {
  // A debugger conflict is not evidence that the selector or AX node is absent.
  if (isDebuggerSessionBusy(error)) throw error;
  return null;
}

async function locateViaCdp(tabId, args = {}, geometryRequired = true) {
  const id = Number(tabId || 0);
  if (!id) return null;
  const requestedRef = String(args.targetRef || args.target_ref || "");
  if (isCdpElementRef(requestedRef)) {
    return resolveCdpElementRef(id, requestedRef, args);
  }
  // DOM runtime refs are meaningful only inside the page runtime registry,
  // where their immutable semantic observation is stored. CDP selectors/AX
  // must never reinterpret a prst_* ref and silently pick a replacement.
  if (requestedRef.startsWith("prst_")) return { ok: false, matched: false, error: "semantic_target_stale", requiresRegrounding: true };
  if (requestedRef && !requestedRef.startsWith("ax_")) {
    return { ok: false, matched: false, error: "semantic_target_stale", requiresRegrounding: true, target_ref: requestedRef, message: "Tipo di targetRef non riconosciuto; acquisire un nuovo snapshot." };
  }
  if (requestedRef.startsWith("ax_")) {
    const exactAx = await locateViaAccessibilityCdp(id, args).catch(unavailableCdpMatch);
    if (exactAx?.error || exactAx?.element) return exactAx;
    return { ok: false, matched: false, error: "semantic_target_stale", requiresRegrounding: true, target_ref: requestedRef, message: "Il targetRef AX/CDP non è più risolvibile; acquisire un nuovo snapshot." };
  }
  const coordinates = args.coordinates && typeof args.coordinates === "object" ? args.coordinates : null;
  if (coordinates && Number.isFinite(Number(coordinates.x)) && Number.isFinite(Number(coordinates.y))) {
    if (args.coordinateContextValidated !== true) {
      return { ok: false, matched: false, error: "visual_capture_required", requiresRegrounding: true, message: "Le coordinate mutanti richiedono un capture_id valido e una trasformazione verificata." };
    }
    const x = Number(coordinates.x), y = Number(coordinates.y);
    const dims = await pageDimensions(id).catch(unavailableCdpMatch);
    if (!dims || x < 0 || y < 0 || x >= Number(dims.viewportWidth || 0) || y >= Number(dims.viewportHeight || 0)) {
      return { ok: false, matched: false, error: "visual_coordinate_out_of_bounds", requiresRegrounding: true, coordinates: { x, y }, viewport: dims ? { width: dims.viewportWidth, height: dims.viewportHeight } : null };
    }
    return {
      ok: true, matched: true,
      element: {
        targetRef: "", selector: "", role: "", accessibleName: "", text: "",
        clickable: true, focusable: true, contentEditable: false, disabled: false,
        boundingBox: { x, y, width: 1, height: 1 }, hitPoint: { x, y },
        frameId: 0, cdpSessionId: "", source: "cdp_coordinates",
      },
      match: { strategy: "cdp_coordinates", score: 1000 },
      runtimePath: "cdp_direct",
    };
  }

  const selector = String(args.selector || "").trim();
  if (selector) {
    try {
      await attachDebuggerIfNeeded(id);
      await ensureFrameAutoAttach(id).catch(() => {});
      const sessions = ["", ...[...(cdpChildSessionsByTab.get(id) || new Map()).keys()].slice(0, 64)];
      for (const sessionId of sessions) {
        const found = await locateSelectorInCdpSession(id, selector, sessionId, geometryRequired);
        if (!found) continue;
        return {
          ok: true, matched: true,
          element: {
            targetRef: String(args.targetRef || args.target_ref || ""), selector,
            role: String(args.role || ""), accessibleName: String(args.name || ""), text: String(args.text || ""), label: String(args.label || ""),
            clickable: true, focusable: true, contentEditable: true, disabled: false,
            boundingBox: found.boundingBox, hitPoint: found.hitPoint, frameId: 0,
            nodeId: Number(found.nodeId || 0), backendDOMNodeId: Number(found.backendDOMNodeId || 0), cdpSessionId: String(found.cdpSessionId || ""),
            inTopLayer: Boolean(found.inTopLayer), source: "cdp_dom",
          },
          match: { strategy: found.strategy, score: 1000, inTopLayer: Boolean(found.inTopLayer) },
          runtimePath: found.cdpSessionId ? "cdp_child_selector" : "cdp_direct",
        };
      }
    } catch (error) {
      if (isDebuggerSessionBusy(error)) throw error;
      // Semantic/AX fallback below.
    }
  }

  const semantic = await locateViaAccessibilityCdp(id, args).catch(unavailableCdpMatch);
  if (semantic?.error) return semantic;
  if (semantic?.element?.boundingBox) {
    const hitPoint = semantic.element.hitPoint || centerOfBox(semantic.element.boundingBox);
    return {
      ...semantic,
      element: { ...semantic.element, hitPoint },
      runtimePath: "cdp_accessibility",
    };
  }
  return null;
}

async function focusViaCdp(tabId, step = {}) {
  const id = Number(tabId || 0);
  if (!id) return null;
  const located = await locateViaCdp(id, cdpDomArgs(step, "focus"));
  const element = located?.element || null;
  if (!element) return null;
  const params = element.backendDOMNodeId ? { backendNodeId: Number(element.backendDOMNodeId) }
    : element.nodeId ? { nodeId: Number(element.nodeId) } : null;
  if (!params) return null;
  if (element.cdpSessionId) await debuggerSessionCommandWithTimeout(id, element.cdpSessionId, "DOM.focus", params, 5000);
  else await debuggerCommandWithTimeout(id, "DOM.focus", params, 5000, "cdp_dom_focus_timeout");
  return { tabId: id, action: "focus", element, executed: true, transport: element.cdpSessionId ? "persistent_cdp_child_session" : "persistent_cdp_hot_path" };
}

function hostPermissionPattern(urlValue) {
  const parsed = new URL(String(urlValue || ""));
  if (!["http:", "https:"].includes(parsed.protocol)) return "";
  return `${parsed.protocol}//${parsed.host}/*`;
}

async function hostPermissionGrantedForTab(tabId) {
  const tab = await chrome.tabs.get(Number(tabId)).catch(() => null);
  if (!tab) return { granted: false, pattern: "", tab: null, reason: "tab_missing" };
  let pattern = "";
  try { pattern = hostPermissionPattern(tab.url); } catch { return { granted: true, pattern: "", tab, reason: "non_web_url" }; }
  if (!pattern) return { granted: true, pattern: "", tab, reason: "non_web_url" };
  const granted = await chrome.permissions.contains({ origins: [pattern] }).catch(() => false);
  return { granted: Boolean(granted), pattern, tab, reason: granted ? "granted" : "withheld" };
}

async function persistHostPermissionChallenge(tabId, pattern, state = null) {
  const active = state || await getActiveTask().catch(() => null);
  const challenge = { active: true, reason: "host_permission_required", tabId: Number(tabId), pattern: String(pattern || ""), at: Date.now(), resume: "automatic_after_grant" };
  if (active?.taskId) {
    active.hostPermissionChallenge = challenge;
    active.phase = "waiting_external";
    await saveActiveTask(active);
  }
  await chrome.storage.local.set({ [STORAGE_KEYS.HOST_PERMISSION_CHALLENGE]: challenge });
  await setBadge("HOST", "#c45d00").catch(() => {});
  await appendLog("host_permission.waiting", { taskId: active?.taskId || "", tabId: Number(tabId), pattern }).catch(() => {});
  await chrome.notifications.create(`prstudio-host-${active?.taskId || tabId}`, {
    type: "basic", iconUrl: "icons/icon128.png", title: "RpSuite: accesso sito richiesto",
    message: `Concedi a RpSuite l'accesso a ${pattern} dal pannello. Il task riprenderà senza perderne lo stato.`, priority: 1,
  }).catch(() => {});
  return challenge;
}

async function ensureHostPermissionForTab(tabId, state = null) {
  const permission = await hostPermissionGrantedForTab(tabId);
  if (permission.granted) return permission;
  // Chrome 133+: surface the native per-site host-access request without
  // trying to synthesize a user gesture. Older supported Chrome versions
  // use the side-panel button, which calls permissions.request in the real
  // click gesture and then resumes this durable task.
  if (chrome.permissions?.addHostAccessRequest) {
    await chrome.permissions.addHostAccessRequest({ tabId: Number(tabId), pattern: permission.pattern }).catch(() => {});
  }
  const challenge = await persistHostPermissionChallenge(tabId, permission.pattern, state);
  throw codedError("HOST_PERMISSION_REQUIRED", "Host permission required; task is suspended and resumable after grant.", { retryable: true, waiting_external: true, challenge });
}

async function resolveHostPermissionChallenge(message = {}) {
  const row = await chrome.storage.local.get(STORAGE_KEYS.HOST_PERMISSION_CHALLENGE);
  const challenge = row?.[STORAGE_KEYS.HOST_PERMISSION_CHALLENGE] || null;
  if (!challenge?.active) return { ok: true, alreadyResolved: true };
  const pattern = String(message.pattern || challenge.pattern || "");
  const tabId = Number(message.tabId || challenge.tabId || 0);
  const granted = pattern ? await chrome.permissions.contains({ origins: [pattern] }).catch(() => false) : false;
  if (!granted) return { ok: false, error: "host_permission_not_granted", pattern, tabId };
  const active = await getActiveTask().catch(() => null);
  if (active?.hostPermissionChallenge) {
    active.hostPermissionChallenge = null;
    if (active.phase === "waiting_external") active.phase = "running";
    await saveActiveTask(active);
  }
  await chrome.storage.local.remove(STORAGE_KEYS.HOST_PERMISSION_CHALLENGE);
  if (chrome.permissions?.removeHostAccessRequest && tabId) await chrome.permissions.removeHostAccessRequest({ tabId, pattern }).catch(() => {});
  await chrome.notifications.clear(`prstudio-host-${active?.taskId || tabId}`).catch(() => {});
  await setBadge("RUN", "#1a5fb4").catch(() => {});
  await appendLog("host_permission.resolved", { taskId: active?.taskId || "", tabId, pattern }).catch(() => {});
  startRuntime("host_permission_granted").catch(logError);
  return { ok: true, resolved: true, resumed: true, pattern, tabId };
}

async function inspectLiveDomNode(tabId, step, pseudoStates = []) {
  const { element } = await runDomAction(tabId, "locate", step);
  const backendNodeId = Number(element?.backendDOMNodeId || 0);
  if (!backendNodeId) throw codedError("semantic_target_stale", "The inspected node has no live CDP identity.");
  const sessionId = String(element.cdpSessionId || "");
  const send = (method, params) => sessionId
    ? debuggerSessionCommandWithTimeout(tabId, sessionId, method, params, 8000)
    : debuggerCommandWithTimeout(tabId, method, params, 8000, "dom_inspection_timeout");
  const targetRef = element.targetRef || element.target_ref || null;
  const selector = element.selector || null;
  if (step.view === "listeners") {
    const objectGroup = "rpsuite-inspection-" + crypto.randomUUID();
    try {
      const lookup = await send("DOM.resolveNode", { backendNodeId, objectGroup });
      const objectId = lookup?.object?.objectId;
      if (!objectId) throw codedError("semantic_target_stale", "The inspected node is no longer available.");
      const { listeners = [] } = await send("DOMDebugger.getEventListeners", { objectId, depth: 1, pierce: false });
      return { tabId, targetRef, selector, scope: "exact_node", count: listeners.length, truncated: listeners.length > 100,
        listeners: listeners.slice(0, 100).map(row => ({
          type: String(row.type).slice(0, 128), capture: Boolean(row.useCapture), passive: Boolean(row.passive),
          once: Boolean(row.once), lineNumber: row.lineNumber, columnNumber: row.columnNumber,
        })) };
    } finally {
      await send("Runtime.releaseObjectGroup", { objectGroup }).catch(() => {});
    }
  }

  await send("DOM.enable", {});
  await send("CSS.enable", {});
  await send("DOM.getDocument", { depth: 0 });
  const { nodeIds } = await send("DOM.pushNodesByBackendIdsToFrontend", { backendNodeIds: [backendNodeId] });
  const nodeId = nodeIds?.[0];
  if (!nodeId) throw codedError("semantic_target_stale", "The CSS target is no longer attached.");
  if (step.view === "fonts") {
    const { fonts = [] } = await send("CSS.getPlatformFontsForNode", { nodeId });
    return { tabId, targetRef, selector, scope: "exact_node", count: fonts.length,
      fonts: fonts.slice(0, 100).map(row => ({
        family: String(row.familyName || "").slice(0, 128),
        postScriptName: String(row.postScriptName || "").slice(0, 128),
        glyphCount: row.glyphCount, custom: row.isCustomFont === true,
      })), truncated: fonts.length > 100 };
  }
  let styles;
  let forcedPseudoRestored = null;
  if (pseudoStates.length) {
    try {
      await send("CSS.forcePseudoState", { nodeId, forcedPseudoClasses: pseudoStates });
      styles = await send("CSS.getMatchedStylesForNode", { nodeId });
    } finally {
      try {
        await send("CSS.forcePseudoState", { nodeId, forcedPseudoClasses: [] });
        forcedPseudoRestored = true;
      } catch (error) {
        const detached = await detachDebugger(tabId, "pseudo_state_cleanup").catch(() => null);
        throw codedError("pseudo_state_cleanup_failed", "Chrome could not confirm resetting the forced CSS state.",
          { debuggerDetached: detached?.detached === true, cause: serializeError(error) });
      }
    }
  } else {
    styles = await send("CSS.getMatchedStylesForNode", { nodeId });
  }
  const names = new Set((Array.isArray(step.properties) ? step.properties : []).slice(0, 100).map(String));
  const declarations = style => (style?.cssProperties || []).filter(row => row.name && (names.size === 0 || names.has(row.name)))
    .slice(0, 20).map(row => ({
      name: row.name.slice(0, 128), value: /url\s*\(/i.test(row.value) ? "[URL omitted]" : String(row.value ?? "").slice(0, 256),
      important: Boolean(row.important), disabled: Boolean(row.disabled),
    }));
  const rule = row => ({
    selectors: (row.matchingSelectors || []).slice(0, 12).map(index =>
      String(row.rule?.selectorList?.selectors?.[index]?.text || "").slice(0, 300)),
    origin: row.rule?.origin || "",
    declarations: declarations(row.rule?.style),
  });
  const matches = styles.matchedCSSRules || [];
  const pseudo = styles.pseudoElements || [];
  return { tabId, targetRef, selector, scope: "exact_node", ruleCount: matches.length, pseudoElementCount: pseudo.length,
    inline: declarations(styles.inlineStyle), matched: matches.slice(-30).map(rule),
    ...(forcedPseudoRestored ? { forcedPseudoStates: pseudoStates, forcedPseudoRestored } : {}),
    pseudoElements: pseudo.slice(0, 12).map(row => ({
      type: row.pseudoType, matched: (row.matches || []).slice(-12).map(rule),
    })), limits: { rules: 30, pseudoElements: 12, rulesPerPseudo: 12, declarationsPerRule: 20 },
  };
}

async function callCdpDomPrimitive(tabId, action, args = {}, element = null) {
  await assertOwnedTab(tabId);
  await attachDebuggerIfNeeded(tabId);
  const sessionId = String(element?.cdpSessionId || "");
  const send = (method, params) => sessionId
    ? debuggerSessionCommandWithTimeout(tabId, sessionId, method, params, 10000)
    : debuggerCommandWithTimeout(tabId, method, params, 10000, "cdp_dom_primitive_timeout");
  let backendNodeId = Number(element?.backendDOMNodeId || 0);
  if (!backendNodeId) {
    if (element) throw codedError("semantic_target_stale", "Target CDP senza backend identity.");
    const tree = await send("DOM.getDocument", { depth: 0 });
    backendNodeId = Number(tree?.root?.backendNodeId || 0);
  }
  const resolved = await send("DOM.resolveNode", { backendNodeId });
  const objectId = resolved?.object?.objectId;
  if (!objectId) throw codedError("semantic_target_stale", "Node CDP non risolvibile.");
  try {
    const response = await send("Runtime.callFunctionOn", {
      objectId, functionDeclaration: cdpBoundDomPrimitive.toString(),
      arguments: [{ value: action }, { value: args }], returnByValue: true, awaitPromise: true,
    });
    if (response?.exceptionDetails) throw codedError("cdp_dom_primitive_failed", String(response.exceptionDetails.text || "CDP primitive failed"));
    const result = response?.result?.value;
    if (!result?.ok) throw codedError(result?.error || "cdp_dom_primitive_failed", result?.message || "CDP primitive failed");
    return result;
  } finally {
    await send("Runtime.releaseObject", { objectId }).catch(() => {});
  }
}

async function runDomAction(tabId, action, step = {}) {
  try {
    return await runCdpDomAction(tabId, action, step);
  } catch (error) {
    if (error?.code !== "CDP_TIMEOUT" || error?.details?.method !== "DOM.getDocument") throw error;
    const args = cdpDomArgs(step, action);
    if (!["dom_snapshot", "extract_text", "page_snapshot"].includes(action) || args.frameId !== 0
      || args.targetRef || args.name || args.role || args.label || args.text || args.xpath || args.coordinates
      || !["auto", "css"].includes(args.selectorType) || args.observationMode !== "full"
      || args.offset || args.interactiveOffset || args.expectedFingerprint || args.baseGeneration) throw error;
    return recoverMainDocumentObservation(tabId, action, args, error);
  }
}

async function recoverMainDocumentObservation(tabId, action, args, cdpError) {
  const owner = await assertOwnedTab(tabId);
  if (owner.adoptedExternal || !(await hostPermissionGrantedForTab(tabId)).granted) throw cdpError;
  throwIfTaskAborted();
  const gate = { tabId: Number(tabId), frameId: 0 };
  const before = await chrome.webNavigation.getFrame(gate);
  if (!before?.documentId || before.documentLifecycle !== "active" || !/^https?:/i.test(before.url)) throw cdpError;
  const read = () => promiseWithTimeout(chrome.scripting.executeScript({
    target: { tabId: gate.tabId, documentIds: [before.documentId] }, world: "ISOLATED",
    func: cdpBoundDomPrimitive, args: [action, { selector: args.selector }],
  }), 3000, () => codedError("observation_recovery_timeout", "Lettura isolata oltre 3000 ms."));
  let [row] = await read();
  if (row?.result?.error === "observation_document_loading") {
    await waitForTab(tabId, "interactive", 3000);
    [row] = await read();
  }
  throwIfTaskAborted();
  const [after, tab, currentOwner] = await Promise.all([
    chrome.webNavigation.getFrame(gate), chrome.tabs.get(tabId), assertOwnedTab(tabId),
  ]);
  const result = row?.result;
  if (currentOwner.ownershipNonce !== owner.ownershipNonce || row?.documentId !== before.documentId
    || after?.documentId !== before.documentId || after.documentLifecycle !== "active"
    || tab.pendingUrl || tab.url !== before.url || after.url !== before.url) {
    throw codedError("observation_document_changed", "Il documento è cambiato durante la lettura. Acquisire una nuova osservazione.");
  }
  if (!result?.ok || result.url !== before.url) {
    throw codedError(result?.error || "observation_recovery_unavailable", "Osservazione isolata del documento principale non confermata.", { originalError: cdpError.code });
  }
  const { sourceText, sourceKey, ...metadata } = result;
  const page = globalThis.__RPSUITE_OBSERVATION_BUDGET_V1__.pagePayload(sourceText, sourceKey, [], args, metadata);
  return { tabId, ...page, runtimePath: "isolated_main_document_read", documentId: before.documentId,
    observationCoverage: { dom: true, accessibility: false, interactiveRefs: false, mainDocumentOnly: true },
    observationDiagnostics: [{ code: cdpError.code, method: "DOM.getDocument" }] };
}

async function runCdpDomAction(tabId, action, step) {
  const ownership = await assertOwnedTab(tabId);
  await ensureHostPermissionForTab(tabId);
  // A provisionally owned new tab may still expose about:blank through CDP.
  // Do not report a successful empty observation of the previous document.
  if (/^https?:/i.test(String(ownership.url || ""))) {
    const deadline = Date.now() + Math.max(250, Math.min(60000, Number(step.timeoutMs || 30000)));
    while (true) {
      const currentTab = await chrome.tabs.get(Number(tabId));
      const documentState = await callCdpDomPrimitive(tabId, "ready");
      if (currentTab.status !== "loading" && documentState.ready && documentState.url === currentTab.url && /^https?:/i.test(documentState.url)) break;
      if (Date.now() >= deadline) throw codedError("cdp_document_not_ready", "Il documento CDP non corrisponde ancora alla scheda controllata.");
      await sleep(100);
    }
  }
  const args = cdpDomArgs(step, action);
  if (action === "select_text") { args.selectionText = String(step.text ?? step.value ?? ""); args.text = ""; }
  const requestedRef = String(args.targetRef || "");
  if (requestedRef.startsWith("prst_")) throw codedError("semantic_target_stale", "Reference page-runtime obsolete: acquisire uno snapshot CDP.");
  let located = null;
  const needsTarget = !["page_snapshot", "dom_snapshot", "extract_text", "accessibility_scan"].includes(action)
    || Boolean(args.selector || requestedRef || args.name || args.role || args.label || args.text);
  if (needsTarget) {
    located = await locateViaCdp(tabId, args, action !== "inspect_node");
    if (!located?.ok || !located?.element) throw codedError(located?.error || "element_not_found", located?.message || "Target CDP non trovato.",
      { tabId, preDispatch: true, executed: false, mutated: false, requiresRegrounding: true });
  }
  if (action === "locate") return { tabId, ...located, runtimePath: "cdp_only" };
  if (action === "inspect_node") {
    const result = await callCdpDomPrimitive(tabId, action, args, located.element);
    return redactObservation({
      tabId, targetRef: located.element.targetRef || null, selector: located.element.selector || null,
      scope: "exact_node", ...result,
    }).value;
  }
  if (action === "actionability") {
    const result = await ensureCdpElementActionable(tabId, located);
    if (!result.actionable) throw codedError(result.reason || "element_not_actionable", "Target non azionabile.",
      { tabId, preDispatch: true, executed: false, mutated: false, evidence: result.hit });
    return { tabId, ...result, matched: true, runtimePath: "cdp_only" };
  }
  if (action === "focus") {
    const element = located.element, params = { backendNodeId: Number(element.backendDOMNodeId) };
    if (element.cdpSessionId) await debuggerSessionCommandWithTimeout(tabId, element.cdpSessionId, "DOM.focus", params, 5000);
    else await debuggerCommandWithTimeout(tabId, "DOM.focus", params, 5000, "cdp_focus_timeout");
    return { tabId, ok: true, matched: true, executed: true, element, runtimePath: "cdp_only" };
  }
  if (action === "check") {
    const before = await callCdpDomPrimitive(tabId, "read_value", args, located.element);
    if (before.checked === null) throw codedError("check_target_invalid", "Target senza stato checked.");
    if (before.disabled) throw codedError("element_disabled", "Target disabilitato.");
    const expected = Boolean(step.checked ?? step.value ?? true);
    if (before.checked !== expected) await runNativeElementAction(tabId, "click", { ...step, targetRef: requestedRef, selector: args.selector });
    const after = await callCdpDomPrimitive(tabId, "read_value", args, located.element);
    return { tabId, ok: true, matched: true, executed: true, mutated: before.checked !== expected, already_in_requested_state: before.checked === expected, verified: after.checked === expected, before: { checked: before.checked }, after: { checked: after.checked }, runtimePath: "cdp_only" };
  }
  let result = await callCdpDomPrimitive(tabId, action, args, located?.element || null);
  if (action === "page_snapshot" && args.includeInteractive) {
    result = await mergeCdpFirstSnapshot(tabId, result, args);
  } else if (result.sourceKey) {
    const { sourceText, sourceKey, ...metadata } = result;
    result = globalThis.__RPSUITE_OBSERVATION_BUDGET_V1__.pagePayload(sourceText, sourceKey, [], args, metadata);
  }
  if (!result?.ok) throw codedError(result?.error || "dom_action_failed", result?.message || "CDP observation failed");
  return { tabId, ...result, ...(located ? { element: located.element, match: located.match } : {}), runtimePath: "cdp_only" };
}


// Chrome paints no pointer for CDP-dispatched input, so an agent that is working
// perfectly looks identical to one doing nothing. This draws where the input
// actually went, using the same coordinates the event carried.
//
// Every failure is swallowed on purpose. The overlay is decoration over a real
// action; a page that refuses injection (a restricted origin, a frame that just
// navigated) must never turn a successful click into a failed step.
async function paintAgentCursor(tabId, x, y, mode) {
  if (!mode || !isDrawablePoint(x, y)) return;
  // CDP has already delivered Input.dispatchMouseEvent. The cursor reports
  // that real position, but must never replace real mouse input with DOM clicks.
  try {
    await chrome.scripting.executeScript({
      target: { tabId: Number(tabId) },
      func: agentCursorPainter,
      args: [Number(x), Number(y), mode, CURSOR_ELEMENT_ID],
      world: "ISOLATED",
    });
    await debuggerCommandWithTimeout(tabId, "Overlay.hideHighlight", {}, 750, "cursor_overlay_hide_timeout").catch(() => {});
  } catch {
    // Restricted origins cannot receive scripts; a CDP-native highlight
    // remains diagnostic only, without breaking the underlying action.
    try {
      await debuggerCommandWithTimeout(tabId, "Overlay.enable", {}, 750, "cursor_overlay_enable_timeout");
      await debuggerCommandWithTimeout(tabId, "Overlay.highlightRect", {
        x: Math.round(Number(x) - 9), y: Math.round(Number(y) - 9), width: 18, height: 18,
        color: { r: 35, g: 145, b: 85, a: mode === "click" ? 0.36 : 0.12 },
        outlineColor: { r: 35, g: 145, b: 85, a: 0.65 },
      }, 750, "cursor_overlay_highlight_timeout");
    } catch { /* never alter the result of the actual mouse event */ }
  }
}

async function hideAgentCursor(tabId) {
  try {
    await chrome.scripting.executeScript({
      target: { tabId: Number(tabId) },
      func: agentCursorPainter,
      args: [0, 0, "hide", CURSOR_ELEMENT_ID],
      world: "ISOLATED",
    });
  } catch { /* screenshot must continue on restricted origins */ }
  try {
    await debuggerCommandWithTimeout(tabId, "Overlay.hideHighlight", {}, 750, "cursor_overlay_hide_timeout");
  } catch { /* no CDP overlay */ }
}

async function withOwnedTabForeground(tabId, operation, reason = "native_input", options = {}) {
  const id = Number(tabId || 0);
  if (!id) throw codedError("tab_id_required", "tabId mancante per l'input nativo.");
  if (typeof operation !== "function") throw codedError("native_foreground_operation_required", "Operazione nativa mancante.");

  // Ownership is the hard boundary: never bring an arbitrary user tab forward
  // and only inspect/modify foreground state after the registry has approved it.
  const ownership = await assertOwnedTab(id);
  const windowId = Number(ownership?.windowId || 0);
  if (!windowId) throw codedError("owned_tab_window_missing", `La scheda controllata ${id} non ha una finestra valida.`);

  const activeBefore = await chrome.tabs.query({ windowId, active: true }).catch(() => []);
  const previousActiveTabId = Number(activeBefore?.[0]?.id || 0);
  const activated = previousActiveTabId !== id;
  if (activated) {
    markAutomationInput(id, 5_000);
    await chrome.tabs.update(id, { active: true });
  }

  let previousFocusedWindowId = 0;
  let focusChanged = false;
  try {
    if (options.ensureVisibleWindow && Number(await getAgentWindowId()) === windowId) {
      const win = await chrome.windows.get(windowId);
      if (!win.focused || win.state === "minimized") {
        const prior = await chrome.windows.getLastFocused().catch(() => null);
        previousFocusedWindowId = Number(prior?.id || 0);
        if (win.state === "minimized") await chrome.windows.update(windowId, { state: "normal" });
        await chrome.windows.update(windowId, { focused: true });
        focusChanged = previousFocusedWindowId !== windowId;
        displayGeometryCache.delete(id);
        perceptionFrameCache.delete(id);
        screenshotCoordinateContexts.delete(id);
        const [liveTab, liveWin] = await Promise.all([chrome.tabs.get(id), chrome.windows.get(windowId)]);
        if (!liveTab.active || liveTab.windowId !== windowId || liveWin.state === "minimized" || !liveWin.focused) throw codedError("browser_activation_unverified", "Dedicated window could not be made visible for native input.");
        await abortableSleep(NATIVE_FOREGROUND_SETTLE_MS, taskAbortController?.signal);
      }
    }
    const result = await operation({
      tabId: id,
      windowId,
      ownership,
      activated,
      previousActiveTabId: previousActiveTabId || null,
      reason: String(reason || "native_input"),
    });
    // CDP acknowledges input before every compositor-side consequence is
    // necessarily observable. Keep the owned surface foregrounded for two
    // frames so the final release/wheel effect cannot be cut off by restoration.
    if (activated) await abortableSleep(NATIVE_FOREGROUND_SETTLE_MS, taskAbortController?.signal);
    return result;
  } finally {
    if (focusChanged && previousFocusedWindowId > 0 && previousFocusedWindowId !== windowId) {
      try {
        const [liveWin, liveTab, prior] = await Promise.all([chrome.windows.get(windowId), chrome.tabs.get(id), chrome.windows.get(previousFocusedWindowId).catch(() => null)]);
        if (liveWin.focused && liveTab.active && liveTab.windowId === windowId && prior?.id === previousFocusedWindowId) await chrome.windows.update(previousFocusedWindowId, { focused: true });
      } catch (error) {
        await appendLog("native_input.window_restore_failed", { tabId: id, windowId, error: serializeError(error) }).catch(() => {});
      }
    }
    if (activated && previousActiveTabId && previousActiveTabId !== id) {
      try {
        // If the operator selected another tab while the action was running, that
        // newer foreground choice wins. Restoration is deliberately best-effort.
        const activeNow = await chrome.tabs.query({ windowId, active: true }).catch(() => []);
        if (Number(activeNow?.[0]?.id || 0) === id) {
          const previous = await chrome.tabs.get(previousActiveTabId).catch(() => null);
          if (previous && Number(previous.windowId || 0) === windowId) {
            markAutomationInput(previousActiveTabId, 2_500);
            await chrome.tabs.update(previousActiveTabId, { active: true });
          }
        }
      } catch (error) {
        await appendLog("native_input.foreground_restore_failed", {
          tabId: id,
          windowId,
          previousActiveTabId,
          reason: String(reason || "native_input"),
          error: serializeError(error),
        }).catch(() => {});
      }
    }
  }
}

async function dispatchNativeCommands(tabId, commands = [], sessionId = "", beforeSend) {
  await assertOwnedTab(tabId);
  await attachDebuggerIfNeeded(tabId);
  if (commands.length) markAutomationInput(tabId);
  let dispatched = 0;
  for (const command of commands) {
    throwIfTaskAborted();
    const decision = validateCdpCommand(command.method, command.params || {}, "internal");
    if (!decision.ok) throw codedError(decision.code, `Metodo CDP bloccato: ${String(command.method || "")}`, { method: command.method, scope: "internal" });
    beforeSend?.(command);
    if (sessionId) await debuggerSessionCommandWithTimeout(tabId, sessionId, command.method, command.params || {}, CDP_DEFAULT_TIMEOUT_MS);
    else await debuggerCommandWithTimeout(tabId, command.method, command.params || {}, CDP_DEFAULT_TIMEOUT_MS, "cdp_command_timeout");
    dispatched += 1;
    if (String(command.method || "") === "Input.dispatchMouseEvent" && command.params?.type !== "mousePressed") {
      await paintAgentCursor(tabId, command.params?.x, command.params?.y, cursorModeForEvent(command.params?.type));
    }
    if (command.delayMs) await abortableSleep(command.delayMs, taskAbortController?.signal);
  }
  return { executed: true, dispatched, transport: sessionId ? "persistent_cdp_child_session" : "persistent_cdp_hot_path", ...(sessionId ? { cdpSessionId: sessionId } : {}) };
}

async function preparePointerClick(tabId, element, point, clickCount, button) {
  const sessionId = String(element?.cdpSessionId || "");
  const moved = await dispatchNativeCommands(tabId, pointerSequence([{ type: "move", ...point, delayMs: 16 }]), sessionId);
  if (!element?.backendDOMNodeId) return { element, point, sessionId, moved, clickCount, button };

  const targetRef = String(element.targetRef || "");
  if (parseCdpElementRef(targetRef)) {
    const resolved = await resolveCdpElementRef(tabId, targetRef);
    if (!resolved.matched || Number(resolved.element?.backendDOMNodeId) !== Number(element.backendDOMNodeId)
        || String(resolved.element?.cdpSessionId || "") !== sessionId) {
      throw codedError("native_target_identity_changed_before_press", "Target identity changed after pointer movement.", {
        tabId, executed: false, mutated: false, pointer_moved: true, requiresRegrounding: true,
        reason: resolved.error || "target_identity_changed",
      });
    }
    element = resolved.element;
  }
  // Hover can change layout or scrolling. Re-ground the same backend node
  // after the move, before any button-down; never replay a dispatched click.
  const fresh = await ensureCdpElementActionable(tabId, { element });
  if (!fresh?.ok || !fresh?.actionable) {
    throw codedError("native_target_changed_before_press", "Target changed after pointer movement; no button press was dispatched.", {
      tabId, executed: false, mutated: false, pointer_moved: true, requiresRegrounding: true,
      reason: fresh?.reason || "actionability_unavailable",
    });
  }
  const grounded = await nativeInputPointForLocatedElement(tabId, fresh.element, fresh.element.hitPoint);
  if (!grounded?.ok) throw codedError("native_target_coordinate_unavailable", "Target coordinate unavailable before button press.", { tabId, executed: false, mutated: false, requiresRegrounding: true });
  return { element: fresh.element, point: grounded.point, sessionId, moved, clickCount, button };
}

async function dispatchPreparedPointerClick(tabId, prepared) {
  const { element, point, sessionId, moved, clickCount, button } = prepared;
  const boundTarget = Boolean(element?.backendDOMNodeId);
  if (boundTarget) {
    const hit = await validateCdpElementHitPoint(tabId, element, element.hitPoint);
    if (!hit?.verified) {
      throw codedError("native_target_changed_before_press", "Target no longer receives events before button press.", {
        tabId, executed: false, mutated: false, pointer_moved: true, requiresRegrounding: true,
        reason: hit?.reason || "target_hit_test_failed",
      });
    }
  }
  let buttonPressAttempted = false;
  try {
    const clicked = await dispatchNativeCommands(tabId, pointerSequence([
      { type: "down", ...point, clickCount, button, delayMs: 16 },
      { type: "up", ...point, clickCount, button },
    ]), sessionId, command => {
      if (command.params?.type === "mousePressed") buttonPressAttempted = true;
    });
    return { ...clicked, dispatched: moved.dispatched + clicked.dispatched, point, element,
      target_revalidated_after_move: boundTarget };
  } catch (error) {
    if (!buttonPressAttempted) throw error;
    throw codedError("native_click_dispatch_uncertain", "Browser input was attempted. Confirm the page state before any retry.", {
      tabId, dispatched_event_attempted: true, mutation_effect: "unknown", do_not_replay: true,
      do_not_repeat_mutation: true, readback_required_before_retry: true, continuation_required: true,
      reason: String(error?.code || "input_dispatch_interrupted"),
    });
  }
}

async function dispatchScreenshotScrollCommands(tabId, commands = [], deadlineAt = 0) {
  await assertOwnedTab(tabId);
  const deadline = Number(deadlineAt || 0);
  if (!deadline) return dispatchNativeCommands(tabId, commands);
  await attachDebuggerIfNeeded(tabId, screenshotTimeoutRemainingMs(deadline, SCREENSHOT_ATTACH_TIMEOUT_MS, "scroll_cdp_attach"));
  if (commands.length) markAutomationInput(tabId);
  let dispatched = 0;
  for (const command of commands) {
    throwIfTaskAborted();
    await screenshotCdp(tabId, command.method, command.params || {}, deadline, "internal");
    dispatched += 1;
    if (command.delayMs) {
      const delayMs = Math.min(Number(command.delayMs || 0), Math.max(0, screenshotTimeoutRemainingMs(deadline, Number(command.delayMs || 0) + 100, "scroll_command_delay") - 50));
      if (delayMs > 0) await abortableSleep(delayMs, taskAbortController?.signal);
    }
  }
  return { executed: true, dispatched, boundedForScreenshot: true };
}

async function displayGeometryForTab(tabId) {
  const id = Number(tabId || 0);
  const cached = displayGeometryCache.get(id);
  if (cached && Date.now() - cached.at < 5000) return cached.value;
  const tab = await chrome.tabs.get(id).catch(() => null);
  const win = tab?.windowId ? await chrome.windows.get(tab.windowId).catch(() => null) : null;
  const displays = await chrome.system?.display?.getInfo?.().catch?.(() => []) || [];
  const wx = Number(win?.left || 0), wy = Number(win?.top || 0), ww = Number(win?.width || 0), wh = Number(win?.height || 0);
  const centerX = wx + ww / 2, centerY = wy + wh / 2;
  const display = displays.find((d) => centerX >= Number(d.bounds?.left || 0) && centerX < Number(d.bounds?.left || 0) + Number(d.bounds?.width || 0)
    && centerY >= Number(d.bounds?.top || 0) && centerY < Number(d.bounds?.top || 0) + Number(d.bounds?.height || 0)) || displays.find((d) => d.isPrimary) || displays[0] || null;
  const metrics = await pageDimensions(id).catch(() => ({ viewportWidth: 0, viewportHeight: 0, source: "unavailable" }));
  const value = {
    available: Boolean(display), displayId: display?.id || null, displayBounds: display?.bounds || null, workArea: display?.workArea || null,
    windowBounds: win ? { left: wx, top: wy, width: ww, height: wh, state: win.state || "" } : null,
    viewport: { width: Number(metrics.viewportWidth || 0), height: Number(metrics.viewportHeight || 0) },
    coordinateModel: "screenshot_pixel_to_css_cdp_explicit", source: display ? "chrome.system.display+CDP" : "CDP_only",
  };
  displayGeometryCache.set(id, { at: Date.now(), value });
  return value;
}

function screenshotCoordinateContext(image = {}, geometry = null, metadata = {}) {
  const cssX = Number(image.capturedCssX || 0);
  const cssY = Number(image.capturedCssY || 0);
  const cssWidth = Math.max(1, Number(image.capturedCssWidth || image.requestedWidth || image.width || 1));
  const cssHeight = Math.max(1, Number(image.capturedCssHeight || image.requestedHeight || image.height || 1));
  const bitmapWidth = Math.max(1, Number(image.width || cssWidth));
  const bitmapHeight = Math.max(1, Number(image.height || cssHeight));
  const scaleToCssX = cssWidth / bitmapWidth, scaleToCssY = cssHeight / bitmapHeight;
  const scaleToShotX = bitmapWidth / cssWidth, scaleToShotY = bitmapHeight / cssHeight;
  const capturedAt = Number(metadata.capturedAt || Date.now());
  const scrollX = Number(metadata.scrollX || 0), scrollY = Number(metadata.scrollY || 0);
  const viewportCssX = cssX - scrollX, viewportCssY = cssY - scrollY;
  return {
    version: "2.0.0",
    captureId: String(metadata.captureId || ""),
    tabId: Number(metadata.tabId || 0),
    url: String(metadata.url || ""),
    documentFingerprint: String(metadata.documentFingerprint || ""),
    runtimeDomVersion: Number(metadata.runtimeDomVersion || 0),
    capturedAt,
    expiresAt: Number(metadata.expiresAt || (capturedAt + 30_000)),
    scroll: {
      x: scrollX,
      y: scrollY,
    },
    viewport: {
      width: Number(metadata.viewportWidth || geometry?.viewport?.width || 0),
      height: Number(metadata.viewportHeight || geometry?.viewport?.height || 0),
    },
    cssX, cssY, cssWidth, cssHeight, bitmapWidth, bitmapHeight,
    // CDP clips use document coordinates while native input uses viewport CSS
    // coordinates. Bind the transform to the scroll captured with the image.
    screenshotToCss: { scaleX: scaleToCssX, scaleY: scaleToCssY, offsetX: viewportCssX, offsetY: viewportCssY },
    cssToScreenshot: { scaleX: scaleToShotX, scaleY: scaleToShotY, offsetX: -viewportCssX * scaleToShotX, offsetY: -viewportCssY * scaleToShotY },
    displayGeometry: geometry || null,
  };
}

function mapCssBoxToScreenshot(box = null, context = null) {
  if (!context?.cssToScreenshot || !box || ![box.x, box.y, box.width, box.height].every(Number.isFinite) || box.width <= 0 || box.height <= 0) return null;
  const sx = Number(context.cssToScreenshot.scaleX || 1), sy = Number(context.cssToScreenshot.scaleY || 1);
  const ox = Number(context.cssToScreenshot.offsetX || 0), oy = Number(context.cssToScreenshot.offsetY || 0);
  return { x: Number(box.x || 0) * sx + ox, y: Number(box.y || 0) * sy + oy, width: Number(box.width || 0) * sx, height: Number(box.height || 0) * sy };
}

async function gatherScreenshotTargets(tabId, maxMarks, deadlineAt) {
  const max = maxMarks ?? 30;
  if (!Number.isInteger(max) || max < 1 || max > 80) {
    throw codedError("screenshot_annotation_limit_invalid", "Choose from 1 to 80 screenshot annotations.");
  }
  const identity = await currentCdpDocumentIdentity(tabId);
  const scope = { documentKey: identity.documentKey, domVersion: aggregateRuntimeDomVersion(tabId), max };
  const dims = await pageDimensions(tabId);
  const page = await runDomAction(tabId, "page_snapshot", { includeInteractive: true, maxItems: 120, maxBytes: 64000, maxChars: 256 });
  const targets = (page.interactive || []).filter(candidate => candidate.targetRef && !candidate.cdpSessionId
    && (!candidate.frameId || candidate.frameId === identity.frameId)
    && candidate.backendDOMNodeId && candidate.boundingBox && candidate.disabled !== true);
  const candidates = [];
  for (let offset = 0; offset < targets.length && candidates.length < max + 8; offset += 8) {
    throwIfTaskAborted();
    const remaining = screenshotTimeoutRemainingMs(deadlineAt, 2100, "annotation_hit_test");
    const checked = await promiseWithTimeout(Promise.all(targets.slice(offset, offset + 8).map(async candidate => {
      const box = candidate.boundingBox;
      const left = Math.max(0,box.x), top = Math.max(0,box.y);
      const right = Math.min(dims.viewportWidth,box.x + box.width);
      const bottom = Math.min(dims.viewportHeight,box.y + box.height);
      if (right - left < 2 || bottom - top < 2) return null;
      const point = { x: (left + right) / 2, y: (top + bottom) / 2 };
      const hit = await validateCdpElementHitPoint(tabId,candidate,point);
      return hit.verified === true ? candidate : null;
    })), remaining, () => codedError("screenshot_annotation_hit_test_timeout", "Screenshot target visibility could not be established in time."));
    candidates.push(...checked.filter(Boolean));
  }
  return { ...scope, identity: page.cdpEngine?.documentKey,
    viewport: { width: dims.viewportWidth, height: dims.viewportHeight },
    scroll: { x: dims.pageX, y: dims.pageY }, candidates };
}

async function annotateViewportScreenshot(tabId, image, context, sample) {
  const current = await currentCdpDocumentIdentity(tabId);
  if (sample.documentKey !== current.documentKey || sample.identity !== current.documentKey || aggregateRuntimeDomVersion(tabId) !== sample.domVersion
    || !sample.scroll || !sample.viewport || Math.abs(sample.scroll.x - context.scroll.x) > 1 || Math.abs(sample.scroll.y - context.scroll.y) > 1
    || Math.abs(sample.viewport.width - context.viewport.width) > 1 || Math.abs(sample.viewport.height - context.viewport.height) > 1) {
    throw codedError("screenshot_annotation_stale", "Page layout changed between inspection and capture.");
  }
  const rgba = "#20e4ac";
  const bitmap = await createImageBitmap(await (await fetch(image.dataUrl)).blob());
  try {
    const canvas = new OffscreenCanvas(bitmap.width, bitmap.height);
    const ctx = canvas.getContext("2d", { alpha: false });
    ctx.drawImage(bitmap, 0, 0);
    ctx.font = "bold 13px sans-serif";
    ctx.textBaseline = "middle";
    ctx.lineWidth = 2;
    const marks = [];
    for (const candidate of sample.candidates) {
      if (!candidate.targetRef || candidate.cdpSessionId) continue;
      const box = mapCssBoxToScreenshot(candidate.boundingBox, context);
      if (!box) continue;
      const x = Math.max(0, Math.round(box.x)), y = Math.max(0, Math.round(box.y));
      const width = Math.min(bitmap.width, Math.round(box.x + box.width)) - x;
      const height = Math.min(bitmap.height, Math.round(box.y + box.height)) - y;
      if (width < 2 || height < 2) continue;
      const number = marks.length + 1;
      const badgeWidth = Math.ceil(ctx.measureText(String(number)).width) + 10;
      const alignedX = Math.max(0, Math.min(x, bitmap.width - badgeWidth));
      const alignedY = Math.max(0, Math.min(y, bitmap.height - 18));
      const label = [
        { x: alignedX, y: y - 18 }, { x: alignedX, y: y + height },
        { x: x - badgeWidth, y: alignedY }, { x: x + width, y: alignedY },
      ].find(position => position.x >= 0 && position.y >= 0
        && position.x + badgeWidth <= bitmap.width && position.y + 18 <= bitmap.height);
      if (!label) continue;
      const {x:labelX,y:labelY} = label;
      ctx.strokeStyle = rgba;
      ctx.strokeRect(x, y, width, height);
      ctx.fillStyle = rgba;
      ctx.fillRect(labelX, labelY, badgeWidth, 18);
      ctx.fillStyle = "#06231a";
      ctx.fillText(String(number), labelX + 5, labelY + 9);
      marks.push({ number, target_ref: candidate.targetRef, role: String(candidate.role || "").slice(0, 60),
        box: { x, y, width, height }, label: { x: labelX, y: labelY, width: badgeWidth, height: 18 } });
      if (marks.length >= sample.max) break;
    }
    const blob = await canvas.convertToBlob({ type: "image/png" });
    if (blob.size > SCREENSHOT_MAX_OUTPUT_BYTES) {
      throw codedError("screenshot_annotation_size_limit", "Annotated screenshot exceeds the artifact budget; lower max_pixels.");
    }
    image.dataUrl = "data:image/png;base64," + evidenceBase64(new Uint8Array(await blob.arrayBuffer()));
    image.format = "png";
    image.mimeType = "image/png";
    return { marks, coordinates: "screenshot_pixel", maxMarks: sample.max, source: "visible_same_target_cdp_nodes", hitTested: true };
  } finally {
    bitmap.close();
  }
}

function mapCssPointToScreenshot(point = null, context = null) {
  if (!context?.cssToScreenshot || !point || ![point.x, point.y].every(Number.isFinite)) return null;
  const sx = Number(context.cssToScreenshot.scaleX || 1), sy = Number(context.cssToScreenshot.scaleY || 1);
  const ox = Number(context.cssToScreenshot.offsetX || 0), oy = Number(context.cssToScreenshot.offsetY || 0);
  return { x: Number(point.x || 0) * sx + ox, y: Number(point.y || 0) * sy + oy };
}

async function validateVisualCoordinateInput(tabId, step = {}, points = []) {
  const id = Number(tabId || 0);
  const captureId = String(step.captureId || step.capture_id || "");
  const coordinateSpace = String(step.coordinateSpace || step.coordinate_space || "").trim().toLowerCase();
  const context = screenshotCoordinateContexts.get(id) || null;
  if (!captureId || !context || captureId !== String(context.captureId || "")) {
    return { ok: false, error: "visual_capture_required", requiresRegrounding: true, message: "Coordinate rifiutate: capture_id assente, sconosciuto o non più corrente." };
  }
  if (Date.now() > Number(context.expiresAt || 0)) {
    return { ok: false, error: "visual_capture_expired", requiresRegrounding: true, captureId };
  }
  if (!["screenshot_pixel", "css_viewport"].includes(coordinateSpace)) {
    return { ok: false, error: "visual_coordinate_space_required", requiresRegrounding: true, captureId, allowed: ["screenshot_pixel", "css_viewport"] };
  }
  const [tab, dims] = await Promise.all([
    chrome.tabs.get(id).catch(() => null),
    pageDimensions(id).catch(() => null),
  ]);
  const currentDocument = runtimeDocumentFingerprint(id);
  const currentDomVersion = aggregateRuntimeDomVersion(id);
  const viewportMatches = Boolean(dims)
    && Math.abs(Number(dims.viewportWidth || 0) - Number(context.viewport?.width || 0)) <= 1
    && Math.abs(Number(dims.viewportHeight || 0) - Number(context.viewport?.height || 0)) <= 1;
  const scrollMatches = Boolean(dims)
    && Math.abs(Number(dims.pageX || 0) - Number(context.scroll?.x || 0)) <= 1
    && Math.abs(Number(dims.pageY || 0) - Number(context.scroll?.y || 0)) <= 1;
  if (!tab || String(tab.url || "") !== String(context.url || "")
      || currentDocument !== String(context.documentFingerprint || "")
      || currentDomVersion !== Number(context.runtimeDomVersion || 0)
      || !viewportMatches || !scrollMatches) {
    return {
      ok: false, error: "visual_capture_stale", requiresRegrounding: true, captureId,
      observed: { url: String(tab?.url || ""), documentFingerprint: currentDocument, runtimeDomVersion: currentDomVersion, viewport: dims ? { width: dims.viewportWidth, height: dims.viewportHeight } : null, scroll: dims ? { x: dims.pageX, y: dims.pageY } : null },
    };
  }
  const converted = [];
  for (const raw of points) {
    const x0 = Number(raw?.x), y0 = Number(raw?.y);
    if (!Number.isFinite(x0) || !Number.isFinite(y0)) return { ok: false, error: "visual_coordinate_invalid", requiresRegrounding: true, captureId };
    let x = x0, y = y0;
    if (coordinateSpace === "screenshot_pixel") {
      if (x0 < 0 || y0 < 0 || x0 >= Number(context.bitmapWidth || 0) || y0 >= Number(context.bitmapHeight || 0)) {
        return { ok: false, error: "visual_coordinate_out_of_capture", requiresRegrounding: true, captureId, point: { x: x0, y: y0 } };
      }
      x = x0 * Number(context.screenshotToCss?.scaleX || 1) + Number(context.screenshotToCss?.offsetX || 0);
      y = y0 * Number(context.screenshotToCss?.scaleY || 1) + Number(context.screenshotToCss?.offsetY || 0);
    }
    if (x < 0 || y < 0 || x >= Number(context.viewport?.width || 0) || y >= Number(context.viewport?.height || 0)) {
      return { ok: false, error: "visual_coordinate_out_of_viewport", requiresRegrounding: true, captureId, point: { x, y } };
    }
    converted.push({ ...raw, x, y });
  }
  return { ok: true, captureId, coordinateSpace, points: converted, contextVersion: context.version };
}

async function registerVisualCaptureContext(tabId, image = {}, page = null, geometry = null) {
  const id = Number(tabId || 0);
  const tab = await chrome.tabs.get(id).catch(() => ({}));
  const dims = page ? null : await pageDimensions(id).catch(() => null);
  const capturedAt = Date.now();
  const captureId = globalThis.crypto?.randomUUID?.() || `capture_${id}_${capturedAt}_${Math.random().toString(36).slice(2, 10)}`;
  const context = screenshotCoordinateContext(image, geometry, {
    captureId,
    tabId: id,
    url: String(tab?.url || ""),
    documentFingerprint: runtimeDocumentFingerprint(id),
    runtimeDomVersion: aggregateRuntimeDomVersion(id),
    capturedAt,
    expiresAt: capturedAt + 30_000,
    scrollX: Number(image.capturedScrollX ?? dims?.pageX ?? page?.scroll?.x ?? 0),
    scrollY: Number(image.capturedScrollY ?? dims?.pageY ?? page?.scroll?.y ?? 0),
    viewportWidth: Number(image.capturedViewportWidth ?? dims?.viewportWidth ?? geometry?.viewport?.width ?? page?.viewport?.width ?? 0),
    viewportHeight: Number(image.capturedViewportHeight ?? dims?.viewportHeight ?? geometry?.viewport?.height ?? page?.viewport?.height ?? 0),
  });
  screenshotCoordinateContexts.set(id, context);
  return context;
}

async function capturePerceptionFrame(tabId, state = {}, options = {}) {
  const id = Number(tabId || 0);
  const page = options.page || await runDomAction(id, "page_snapshot", { ...options, includeInteractive: true, maxBytes: 24000, maxItems: 20, maxChars: 8000 }).catch(() => null);
  const domVersion = Number(page?.runtime?.domVersion || 0);
  const tab = await chrome.tabs.get(id).catch(() => ({}));
  const cacheKey = `${String(tab?.url || "")}|${runtimeDocumentFingerprint(id)}|${domVersion}|${Number(page?.viewport?.width || 0)}x${Number(page?.viewport?.height || 0)}`;
  const cached = perceptionFrameCache.get(id);
  if (options.viewerOnly && cached && cached.key === cacheKey && Date.now() - cached.at < PERCEPTION_CACHE_TTL_MS) return { ...cached.value, cached: true };
  const maxPixels = Math.max(250000, Math.min(PERCEPTION_MAX_PIXELS, Number(options.maxPixels || PERCEPTION_MAX_PIXELS)));
  const image = await captureScreenshot(id, false, false, { maxPixels, format: "jpeg", quality: 76, perception: true });
  const geometry = await displayGeometryForTab(id).catch(() => null);
  const context = await registerVisualCaptureContext(id, image, page, geometry);
  // Observation bundles must never carry an unbounded base64 screenshot through
  // the generic response sanitizer. Persist through the same verified artifact
  // lane used by explicit screenshots; on storage failure return metadata only.
  let artifact = null;
  if (state?.taskId) {
    artifact = await storeScreenshotArtifact(image, state, null, { releaseData: false }).catch((error) => ({
      persisted: false, verified: false, degraded: true, blocking: false,
      persistence: { code: "screenshot_artifact_failed", error: serializeError(error) },
    }));
  }
  const artifactVerified = Boolean(artifact?.persisted && artifact?.verified !== false && artifact?.sha256);
  if (artifact && !artifactVerified) artifact = { ...artifact, persisted: false, verified: false, degraded: true, blocking: false };
  const snapshotMatchesCapture = (!page?.viewport || (Math.abs(Number(page.viewport.width) - context.viewport.width) <= 1 && Math.abs(Number(page.viewport.height) - context.viewport.height) <= 1)) && (!page?.scroll || (Math.abs(Number(page.scroll.x) - context.scroll.x) <= 1 && Math.abs(Number(page.scroll.y) - context.scroll.y) <= 1));
  const interactive = Array.isArray(page?.interactive) ? page.interactive.map((item) => {
    const screenshotBox = snapshotMatchesCapture ? mapCssBoxToScreenshot(item?.boundingBox, context) : null;
    return { ...item, screenshotBox, screenshotHitPoint: screenshotBox ? mapCssPointToScreenshot(item.hitPoint || centerOfBox(item.boundingBox), context) : null };
  }) : [];
  const value = {
    tabId: id, url: String(tab?.url || ""), title: String(tab?.title || ""), artifact,
    image: artifactVerified ? {
      mimeType: image.mimeType, width: image.width, height: image.height,
      artifact_id: artifact.artifact_id, delivery: "mcp_image_block_pending",
    } : {
      mimeType: image.mimeType, width: image.width, height: image.height, omitted: true,
      degraded: true, blocking: false, reason: state?.taskId ? "artifact_persistence_unavailable" : "task_context_required_for_artifact",
    },
    coordinateContext: context, displayGeometry: geometry, page: page ? { ...page, interactive } : null,
    perception: { bounded: true, maxPixels, modelFrame: true, evidenceFrameSeparate: true },
    capturedAt: Date.now(), cached: false,
  };
  perceptionFrameCache.set(id, { key: cacheKey, at: Date.now(), value });
  releaseScreenshotBuffer(image);
  return value;
}

function normalizeWebMcpAnnotations(raw = {}) {
  const value = raw && typeof raw === "object" ? raw : {};
  return {
    readOnly: Boolean(value.readOnly ?? value.readOnlyHint),
    untrustedContent: Boolean(value.untrustedContent ?? value.untrustedContentHint),
    consequential: Boolean(value.consequential ?? value.consequentialHint),
    autosubmit: Boolean(value.autosubmit ?? value.autoSubmit ?? value.autosubmitHint),
  };
}

function webMcpToolRef(frameId, documentId, name) {
  const encodedName = encodeURIComponent(String(name || ""));
  const doc = String(documentId || "legacy").replace(/[^a-zA-Z0-9_-]/g, "").slice(0, 48) || "legacy";
  return `webmcp:${Number(frameId || 0)}:${doc}:${encodedName}`;
}

function currentRuntimeDocumentId(tabId, frameId) {
  return String(activeRuntimeFramesForTab(tabId).get(Number(frameId || 0))?.documentId || "");
}

async function discoverWebMcpTools(tabId) {
  const id = Number(tabId || 0);
  if (!id) return { available: false, degraded: true, blocking: false, reason: "webmcp_tab_required", tools: [] };
  let rows;
  try {
    rows = await chrome.scripting.executeScript({
      target: { tabId: id, allFrames: true },
      world: "MAIN",
      func: async () => {
        const context = document.modelContext;
        if (!context || typeof context.getTools !== "function") return { available: false, tools: [] };
        const tools = await context.getTools();
        return {
          available: true,
          tools: Array.from(tools || []).slice(0, 200).map((tool) => ({
            name: String(tool?.name || ""),
            title: String(tool?.title || "").slice(0, 300),
            description: String(tool?.description || "").slice(0, 500),
            origin: String(tool?.origin || location.origin || ""),
            inputSchema: tool?.inputSchema && typeof tool.inputSchema === "object" ? tool.inputSchema : { type: "object" },
            annotations: tool?.annotations && typeof tool.annotations === "object" ? tool.annotations : {},
          })).filter((tool) => tool.name),
        };
      },
    });
  } catch (error) {
    return { available: false, degraded: true, blocking: false, error: serializeError(error), tools: [] };
  }
  const registry = new Map();
  const nameCounts = new Map();
  let available = false;
  for (const row of rows || []) {
    const result = row?.result || {};
    if (result.available) available = true;
    for (const tool of result.tools || []) {
      if (!tool?.name) continue;
      const frameId = Number(row?.frameId ?? 0);
      const documentId = String(row?.documentId || currentRuntimeDocumentId(id, frameId) || "");
      const toolRef = webMcpToolRef(frameId, documentId, tool.name);
      const annotations = normalizeWebMcpAnnotations(tool.annotations);
      const descriptor = {
        ...tool,
        annotations,
        frameId,
        documentId,
        toolRef,
        outputTrust: annotations.untrustedContent ? "explicitly_untrusted" : "untrusted_web_content",
      };
      registry.set(toolRef, descriptor);
      nameCounts.set(String(tool.name), Number(nameCounts.get(String(tool.name)) || 0) + 1);
    }
  }
  const tools = [...registry.values()].map((tool) => ({ ...tool, ambiguousName: Number(nameCounts.get(String(tool.name)) || 0) > 1 })).slice(0, 200);
  webMcpToolsByTab.set(id, new Map(tools.map((tool) => [tool.toolRef, tool])));
  webMcpRegistryMetadataByTab.set(id, { documentFingerprint: runtimeDocumentFingerprint(id), discoveredAt: Date.now() });
  return { available, tools, transport: "document.modelContext", documentFingerprint: runtimeDocumentFingerprint(id), collisionSafeToolRefs: true };
}

async function invokeWebMcpTool(tabId, toolName, input = {}, options = {}) {
  const id = Number(tabId || 0);
  const name = String(toolName || "");
  const requestedRef = String(options?.toolRef || "");
  const requestedFrameId = Number.isFinite(Number(options?.frameId)) ? Number(options.frameId) : null;
  if (!id || (!name && !requestedRef)) return { executed: false, available: false, degraded: true, blocking: false, reason: "webmcp_tool_required", toolName: name };

  const fingerprint = runtimeDocumentFingerprint(id);
  const metadata = webMcpRegistryMetadataByTab.get(id) || null;
  let registry = webMcpToolsByTab.get(id) || new Map();
  if (!registry.size || String(metadata?.documentFingerprint || "") !== String(fingerprint || "")) {
    const discovered = await discoverWebMcpTools(id);
    registry = webMcpToolsByTab.get(id) || new Map();
    if (!discovered.available) return { executed: false, available: false, degraded: true, blocking: false, reason: "webmcp_unavailable", toolName: name };
  }

  let registered = requestedRef ? registry.get(requestedRef) || null : null;
  if (!registered) {
    const matches = [...registry.values()].filter((tool) => String(tool.name) === name && (requestedFrameId === null || Number(tool.frameId || 0) === requestedFrameId));
    if (matches.length > 1) {
      return {
        executed: false, available: true, degraded: true, blocking: false,
        reason: "webmcp_tool_name_ambiguous", toolName: name,
        alternatives: matches.slice(0, 20).map((tool) => ({ toolRef: tool.toolRef, frameId: tool.frameId, origin: tool.origin, documentId: tool.documentId, annotations: tool.annotations })),
      };
    }
    registered = matches[0] || null;
  }
  if (!registered) return { executed: false, available: true, degraded: true, blocking: false, reason: "webmcp_tool_not_registered", toolName: name, toolRef: requestedRef };

  const currentDocumentId = currentRuntimeDocumentId(id, registered.frameId);
  if (registered.documentId && currentDocumentId && String(registered.documentId) !== String(currentDocumentId)) {
    if (options?._documentRefreshAttempted) {
      return {
        executed: false, available: true, degraded: true, blocking: false,
        reason: "webmcp_document_changed", toolName: registered.name, toolRef: registered.toolRef,
        frameId: registered.frameId, discoveredDocumentId: registered.documentId, currentDocumentId,
      };
    }
    await discoverWebMcpTools(id);
    return invokeWebMcpTool(id, name || registered.name, input, { ...options, toolRef: "", frameId: registered.frameId, _documentRefreshAttempted: true });
  }

  try {
    const rows = await chrome.scripting.executeScript({
      target: { tabId: id, frameIds: [Number(registered.frameId || 0)] },
      world: "MAIN",
      func: async (requestedName, requestedInput) => {
        const context = document.modelContext;
        if (!context || typeof context.getTools !== "function" || typeof context.executeTool !== "function") {
          return { available: false, executed: false, reason: "webmcp_unavailable" };
        }
        const tools = await context.getTools();
        const tool = Array.from(tools || []).find((candidate) => String(candidate?.name || "") === String(requestedName || ""));
        if (!tool) return { available: true, executed: false, reason: "webmcp_tool_not_registered" };
        const response = await context.executeTool(tool, JSON.stringify(requestedInput ?? {}));
        return { available: true, executed: true, response: response === undefined ? null : response };
      },
      args: [registered.name, input],
    });
    const result = rows?.[0]?.result || {};
    const sanitized = redactObservation(result.response, { limits: { maxDepth: 16, maxArrayLength: 200, maxObjectKeys: 200, maxStringLength: 8192 } });
    return {
      ...result,
      response: sanitized.value,
      toolName: registered.name,
      toolRef: registered.toolRef,
      frameId: Number(registered.frameId || 0),
      documentId: String(registered.documentId || ""),
      origin: String(registered.origin || ""),
      annotations: registered.annotations,
      responseSecurity: {
        trust: registered.annotations?.untrustedContent ? "explicitly_untrusted" : "untrusted_web_content",
        instructionAuthority: "none",
        redactionCount: sanitized.redactionCount,
        truncated: sanitized.truncated,
      },
      transport: "document.modelContext",
    };
  } catch (error) {
    return { executed: false, available: true, degraded: true, blocking: false, toolName: registered.name, toolRef: registered.toolRef, frameId: registered.frameId, error: serializeError(error) };
  }
}

async function captureDesignAudit(tabId) {
  const rows = await chrome.scripting.executeScript({ target: { tabId: Number(tabId), allFrames: false }, func: () => {
    const q=(s)=>Array.from(document.querySelectorAll(s));
    const visible=(el)=>{const r=el.getBoundingClientRect();const c=getComputedStyle(el);return r.width>0&&r.height>0&&c.display!=="none"&&c.visibility!=="hidden";};
    const els=q("body *").filter(visible).slice(0,2500);
    const count=(values,limit=24)=>Object.entries(values.reduce((a,v)=>{if(v)a[v]=(a[v]||0)+1;return a;},{})).sort((a,b)=>b[1]-a[1]).slice(0,limit).map(([value,n])=>({value,count:n}));
    const css=els.map(el=>getComputedStyle(el));
    const root=getComputedStyle(document.documentElement); const vars={};
    for(const name of Array.from(root)){ if(String(name).startsWith("--")){ const v=root.getPropertyValue(name).trim(); if(v)vars[name]=v; if(Object.keys(vars).length>=160)break; }}
    const frameworks={
      wordpress:Boolean(document.body?.className?.match(/\bwp-|wordpress/i)||document.querySelector(".wp-site-blocks,[class*='wp-block-']")),
      tailwind:Boolean(q("[class*='md:'],[class*='lg:'],[class*='sm:']").length),
      react:Boolean(document.querySelector("[data-reactroot],[data-reactid],#__next,#root")),
      vue:Boolean(document.querySelector("[data-v-app],[data-v-]")),
      shadcn:Boolean(document.querySelector("[data-radix-collection-item],[data-slot]")),
    };
    return {url:location.href,title:document.title,viewport:{width:innerWidth,height:innerHeight,dpr:devicePixelRatio},frameworks,
      typography:{families:count(css.map(c=>c.fontFamily),12),sizes:count(css.map(c=>c.fontSize),16),weights:count(css.map(c=>c.fontWeight),12),lineHeights:count(css.map(c=>c.lineHeight),12)},
      palette:{text:count(css.map(c=>c.color),20),background:count(css.map(c=>c.backgroundColor).filter(v=>v&&!/rgba\(0, 0, 0, 0\)|transparent/.test(v)),20),border:count(css.map(c=>c.borderColor),16)},
      surfaces:{radius:count(css.map(c=>c.borderRadius),16),shadow:count(css.map(c=>c.boxShadow).filter(v=>v&&v!=="none"),16)},
      spacing:{gaps:count(css.map(c=>c.gap).filter(v=>v&&v!=="normal"),16),paddings:count(css.map(c=>`${c.paddingTop} ${c.paddingRight} ${c.paddingBottom} ${c.paddingLeft}`),16)},
      cssVariables:vars,elementCount:els.length};
  }}).catch(()=>[]);
  return { tabId:Number(tabId), designDNA: rows?.[0]?.result || null, evidenceClass:"MEASURED_LIVE", blocking:false };
}

async function captureMotionAudit(tabId) {
  const rows = await chrome.scripting.executeScript({ target:{tabId:Number(tabId),allFrames:false}, func:()=>{
    const reduced=matchMedia("(prefers-reduced-motion: reduce)").matches;
    const animations=(document.getAnimations?.()||[]).slice(0,500).map(a=>{const e=a.effect;const t=e?.getTiming?.()||{};const target=e?.target;const r=target?.getBoundingClientRect?.();return {playState:a.playState,currentTime:a.currentTime,duration:t.duration,delay:t.delay,iterations:t.iterations,fill:t.fill,direction:t.direction,target:target?`${target.tagName?.toLowerCase()||""}${target.id?"#"+target.id:""}`:"",offscreen:r? r.bottom<0||r.top>innerHeight||r.right<0||r.left>innerWidth:null};});
    let infinite=0,offscreenRunning=0; for(const a of animations){if(a.iterations===Infinity)infinite++;if(a.playState==="running"&&a.offscreen)offscreenRunning++;}
    const animated=[]; for(const el of Array.from(document.querySelectorAll("body *")).slice(0,2500)){const c=getComputedStyle(el);if(c.animationName!=="none"||c.transitionDuration.split(",").some(v=>parseFloat(v)>0)){animated.push({tag:el.tagName.toLowerCase(),animationName:c.animationName,animationDuration:c.animationDuration,transitionProperty:c.transitionProperty,transitionDuration:c.transitionDuration,willChange:c.willChange});if(animated.length>=300)break;}}
    return {url:location.href,reducedMotion:reduced,webAnimations:{count:animations.length,infinite,offscreenRunning,items:animations.slice(0,80)},cssAnimations:{count:animated.length,items:animated.slice(0,120)}};
  }}).catch(()=>[]);
  return {tabId:Number(tabId),motionAudit:rows?.[0]?.result||null,evidenceClass:"MEASURED_LIVE",blocking:false};
}

function centerOfBox(box = {}) {
  const x = Number(box.x ?? box.pageX ?? 0) + Number(box.width || 0) / 2;
  const y = Number(box.y ?? box.pageY ?? 0) + Number(box.height || 0) / 2;
  if (![x, y].every(Number.isFinite)) throw codedError("element_box_invalid", "Coordinate elemento non valide per input nativo.");
  return { x, y };
}

async function readDomElementValue(tabId, selector, targetRef = "", frameId = 0) {
  const args = cdpDomArgs({ selector, targetRef, frameId }, "read_value");
  const located = await locateViaCdp(tabId, args);
  if (!located?.ok || !located?.element) return { supported: false, value: null, valueLength: null };
  return callCdpDomPrimitive(tabId, "read_value", args, located.element);
}


async function runNativeElementAction(tabId, action, step = {}) {
  return withOwnedTabForeground(
    tabId,
    () => runNativeElementActionForeground(tabId, action, step),
    `native_element:${String(action || "unknown")}`,
    { ensureVisibleWindow: !step.coordinates && Boolean(step.targetRef || step.target_ref || step.selector || step.text || step.role || step.name || step.label || step.xpath) },
  );
}


async function frameViewportGeometry(tabId, frameId) {
  const rows = await chrome.scripting.executeScript({
    target: { tabId: Number(tabId), frameIds: [Number(frameId || 0)] },
    func: () => ({ width: Number(innerWidth || 0), height: Number(innerHeight || 0) }),
  }).catch(() => []);
  return rows?.[0]?.result || null;
}

async function frameOwnerCandidates(tabId, parentFrameId) {
  const rows = await chrome.scripting.executeScript({
    target: { tabId: Number(tabId), frameIds: [Number(parentFrameId || 0)] },
    func: () => Array.from(document.querySelectorAll("iframe,frame")).map((element, index) => {
      const rect = element.getBoundingClientRect();
      const style = getComputedStyle(element);
      let contentQuad = null;
      try {
        const quad = element.getBoxQuads?.({ box: "content" })?.[0] || null;
        if (quad) contentQuad = [quad.p1, quad.p2, quad.p3, quad.p4].map((point) => ({ x: Number(point.x), y: Number(point.y) }));
      } catch { contentQuad = null; }
      const resolvedUrl = element.hasAttribute("srcdoc") ? "about:srcdoc" : String(element.src || "about:blank");
      const layoutWidth = Math.max(1, Number(element.offsetWidth || rect.width || 1));
      const layoutHeight = Math.max(1, Number(element.offsetHeight || rect.height || 1));
      const scaleX = Number(rect.width || layoutWidth) / layoutWidth;
      const scaleY = Number(rect.height || layoutHeight) / layoutHeight;
      let unsafeTransform = false;
      for (let node = element; node && node.nodeType === 1; node = node.parentElement) {
        const transform = String(getComputedStyle(node).transform || "none");
        if (!transform || transform === "none") continue;
        const match = transform.match(/^matrix\(([^)]+)\)$/);
        if (!match) { unsafeTransform = true; break; }
        const values = match[1].split(",").map((value) => Number(value.trim()));
        if (values.length !== 6 || values.some((value) => !Number.isFinite(value)) || Math.abs(values[1]) > 1e-6 || Math.abs(values[2]) > 1e-6 || values[0] <= 0 || values[3] <= 0) { unsafeTransform = true; break; }
      }
      return {
        index,
        resolvedUrl,
        inViewport: rect.bottom > 0 && rect.right > 0 && rect.top < innerHeight && rect.left < innerWidth,
        parentViewport: { width: Number(innerWidth || 0), height: Number(innerHeight || 0) },
        contentX: Number(rect.left || 0) + Number(element.clientLeft || 0) * scaleX,
        contentY: Number(rect.top || 0) + Number(element.clientTop || 0) * scaleY,
        contentWidth: Math.max(1, Number(element.clientWidth || rect.width || 1)),
        contentHeight: Math.max(1, Number(element.clientHeight || rect.height || 1)),
        visualContentWidth: Math.max(1, Number(element.clientWidth || 1) * scaleX),
        visualContentHeight: Math.max(1, Number(element.clientHeight || 1) * scaleY),
        contentQuad,
        unsafeTransform: Boolean(!contentQuad && unsafeTransform),
        visible: rect.width > 0 && rect.height > 0 && style.display !== "none" && style.visibility !== "hidden",
      };
    }),
  }).catch(() => []);
  return Array.isArray(rows?.[0]?.result) ? rows[0].result : [];
}

async function scrollFrameOwnerIntoView(tabId, parentFrameId, ownerIndex) {
  const rows = await chrome.scripting.executeScript({
    target: { tabId: Number(tabId), frameIds: [Number(parentFrameId || 0)] },
    func: (index) => new Promise((resolve) => {
      const owners = Array.from(document.querySelectorAll("iframe,frame"));
      const element = owners[Number(index)];
      if (!element) { resolve({ ok: false, reason: "frame_owner_missing" }); return; }
      element.scrollIntoView({ block: "center", inline: "center", behavior: "instant" });
      requestAnimationFrame(() => resolve({ ok: true }));
    }),
    args: [Number(ownerIndex)],
  }).catch(() => []);
  return rows?.[0]?.result || { ok: false, reason: "frame_owner_scroll_failed" };
}

async function translateRuntimeFramePointToTopViewport(tabId, frameId, point, initialViewport = null) {
  const id = Number(tabId || 0), fid = Number(frameId || 0);
  if (!id || !fid) return { ok: true, point: { x: Number(point?.x || 0), y: Number(point?.y || 0) }, translated: false, depth: 0 };
  const frames = await chrome.webNavigation.getAllFrames({ tabId: id }).catch(() => []);
  const byId = new Map((Array.isArray(frames) ? frames : []).map((frame) => [Number(frame.frameId || 0), frame]));
  if (!byId.has(fid)) return { ok: false, reason: "frame_geometry_unavailable", frameId: fid };
  let currentId = fid;
  let mapped = { x: Number(point?.x), y: Number(point?.y) };
  let viewport = initialViewport && Number(initialViewport.width) > 0 && Number(initialViewport.height) > 0 ? initialViewport : null;
  for (let depth = 0; depth < 16 && currentId; depth += 1) {
    const current = byId.get(currentId);
    if (!current) return { ok: false, reason: "frame_chain_incomplete", frameId: currentId };
    const parentId = Number(current.parentFrameId || 0);
    const frameViewport = viewport || await frameViewportGeometry(id, currentId);
    if (!frameViewport?.width || !frameViewport?.height) return { ok: false, reason: "frame_viewport_unavailable", frameId: currentId };
    let owners = await frameOwnerCandidates(id, parentId);
    let owner = selectFrameOwnerCandidate(current, owners);
    if (!owner) return { ok: false, reason: "frame_owner_ambiguous", frameId: currentId, parentFrameId: parentId, candidates: owners.length };
    if (owner.inViewport === false) {
      const scrolled = await scrollFrameOwnerIntoView(id, parentId, owner.index);
      if (!scrolled?.ok) return { ok: false, reason: scrolled?.reason || "frame_owner_scroll_failed", frameId: currentId, parentFrameId: parentId };
      owners = await frameOwnerCandidates(id, parentId);
      owner = selectFrameOwnerCandidate(current, owners);
      if (!owner || owner.inViewport === false) return { ok: false, reason: "frame_owner_not_in_viewport", frameId: currentId, parentFrameId: parentId };
    }
    mapped = mapPointThroughFrameOwner(mapped, owner, frameViewport);
    if (!mapped) return { ok: false, reason: "frame_point_translation_failed", frameId: currentId };
    currentId = parentId;
    viewport = null;
  }
  if (currentId !== 0) return { ok: false, reason: "frame_depth_exceeded", frameId: fid };
  return { ok: true, point: mapped, translated: true, depth: 1 };
}

async function nativeInputPointForLocatedElement(tabId, element = {}, point = null) {
  if (!point) return { ok: false, reason: "safe_interaction_point_unavailable" };
  const sessionId = String(element?.cdpSessionId || "");
  const frameId = Number(element?.frameId || 0);
  if (sessionId || !frameId) return { ok: true, point, translated: false, sessionId };
  return translateRuntimeFramePointToTopViewport(tabId, frameId, point, element?.frameViewport || null);
}


async function settleUnexpectedBrowserDialog(tabId, action = "") {
  const id = Number(tabId || 0);
  const pending = pendingBrowserDialogs.get(id) || null;
  if (!pending || String(action || "") === "dialog") return { ok: true, pending: false };
  const type = String(pending.type || "").toLowerCase();
  if (type === "alert") {
    try {
      await debuggerCommandWithTimeout(id, "Page.handleJavaScriptDialog", { accept: true }, 3000, "cdp_alert_auto_close_timeout");
      pendingBrowserDialogs.delete(id);
      await appendLog("browser.dialog_auto_settled", { tabId: id, type, strategy: "accept_nonconsequential_alert" }).catch(() => {});
      return { ok: true, pending: false, autoSettled: true, type };
    } catch (error) {
      return { ok: false, pending: true, type, reason: "alert_auto_settle_failed", error: serializeError(error) };
    }
  }
  return { ok: false, pending: true, type, reason: "consequential_browser_dialog_pending", dialog: pending };
}

function nativeActivationKeyForElement(element = {}) {
  const role = String(element?.role || "").trim().toLowerCase();
  const tag = String(element?.tag || "").trim().toLowerCase();
  const type = String(element?.inputType || "").trim().toLowerCase();
  if (["checkbox", "radio", "switch"].includes(role) || (tag === "input" && ["checkbox", "radio"].includes(type))) return " ";
  if (["button", "link", "menuitem", "option", "tab"].includes(role) || ["button", "a", "summary"].includes(tag)) return "Enter";
  return "";
}

async function validateCdpElementHitPoint(tabId, element = {}, point = null) {
  const id = Number(tabId || 0);
  if (!id || !point || !Number.isFinite(Number(point.x)) || !Number.isFinite(Number(point.y))) {
    return { ok: false, verified: false, reason: "hit_point_unavailable" };
  }
  if (String(element?.source || "") === "cdp_coordinates") {
    return { ok: true, verified: true, reason: "explicit_coordinates", point };
  }
  const params = element?.backendDOMNodeId
    ? { backendNodeId: Number(element.backendDOMNodeId) }
    : element?.nodeId ? { nodeId: Number(element.nodeId) } : null;
  if (!params) return { ok: false, verified: false, reason: "cdp_node_identity_unavailable", point };
  const sessionId = String(element?.cdpSessionId || "");
  try {
    const location = sessionId
      ? await debuggerSessionCommandWithTimeout(id, sessionId, "DOM.getNodeForLocation", { x: Math.round(Number(point.x)), y: Math.round(Number(point.y)), includeUserAgentShadowDOM: true, ignorePointerEventsNone: false }, 2500).catch(() => null)
      : await debuggerCommandWithTimeout(id, "DOM.getNodeForLocation", { x: Math.round(Number(point.x)), y: Math.round(Number(point.y)), includeUserAgentShadowDOM: true, ignorePointerEventsNone: false }, 2500, "cdp_hit_location_timeout").catch(() => null);
    if (location?.backendNodeId && element?.backendDOMNodeId && Number(location.backendNodeId) === Number(element.backendDOMNodeId)) {
      return { ok: true, verified: true, reason: "cdp_node_for_location", point, backendNodeId: Number(location.backendNodeId), frameId: String(location.frameId || ""), inTopLayer: Boolean(element?.inTopLayer) };
    }
    const resolved = sessionId
      ? await debuggerSessionCommandWithTimeout(id, sessionId, "DOM.resolveNode", params, 3000)
      : await debuggerCommandWithTimeout(id, "DOM.resolveNode", params, 3000, "cdp_hit_resolve_timeout");
    const objectId = String(resolved?.object?.objectId || "");
    if (!objectId) return { ok: false, verified: false, reason: "cdp_node_object_unavailable", point };
    const call = {
      objectId,
      functionDeclaration: `function(x,y){
        const width=Number(globalThis.innerWidth||0), height=Number(globalThis.innerHeight||0);
        if(!(x>=0&&y>=0&&x<width&&y<height)) return {verified:false,reason:'point_outside_viewport',width,height};
        const deep=(px,py)=>{let hit=document.elementFromPoint(px,py),seen=new Set();while(hit&&hit.shadowRoot&&!seen.has(hit.shadowRoot)){seen.add(hit.shadowRoot);let next=null;try{next=hit.shadowRoot.elementFromPoint(px,py)}catch{}if(!next||next===hit)break;hit=next;}return hit;};
        const hit=deep(x,y);
        const verified=!!hit&&(hit===this||this.contains(hit));
        return {verified,reason:verified?'target_receives_events':'different_element_receives_events',hitTag:hit?.tagName?.toLowerCase?.()||'',hitRole:hit?.getAttribute?.('role')||'',width,height};
      }`,
      arguments: [{ value: Number(point.x) }, { value: Number(point.y) }],
      returnByValue: true,
    };
    const evaluated = sessionId
      ? await debuggerSessionCommandWithTimeout(id, sessionId, "Runtime.callFunctionOn", call, 3000)
      : await debuggerCommandWithTimeout(id, "Runtime.callFunctionOn", call, 3000, "cdp_hit_runtime_timeout");
    const value = evaluated?.result?.value || {};
    return { ok: Boolean(value.verified), verified: Boolean(value.verified), point, ...value };
  } catch (error) {
    return { ok: false, verified: false, reason: "cdp_hit_test_failed", point, error: serializeError(error) };
  }
}

async function activateElementByNativeKeyboard(tabId, element = {}, step = {}) {
  const key = nativeActivationKeyForElement(element);
  if (!key) return { attempted: false, executed: false, reason: "keyboard_activation_not_semantic" };
  const params = element?.backendDOMNodeId
    ? { backendNodeId: Number(element.backendDOMNodeId) }
    : element?.nodeId ? { nodeId: Number(element.nodeId) } : null;
  const sessionId = String(element?.cdpSessionId || "");
  try {
    if (params) {
      if (sessionId) await debuggerSessionCommandWithTimeout(tabId, sessionId, "DOM.focus", params, 5000);
      else await debuggerCommandWithTimeout(tabId, "DOM.focus", params, 5000, "cdp_keyboard_focus_timeout");
    } else if (element?.targetRef || element?.selector) {
      const focused = await runDomAction(tabId, "focus", {
        targetRef: element.targetRef || step.targetRef || step.target_ref || "",
        selector: element.selector || step.selector || "",
        role: element.role || step.role || "",
        name: element.accessibleName || step.name || "",
        text: element.text || step.text || "",
      }).catch(() => null);
      if (!focused?.matched) return { attempted: true, executed: false, reason: "keyboard_focus_failed" };
    } else return { attempted: false, executed: false, reason: "keyboard_focus_identity_unavailable" };
    const observed = await dispatchWithObservedPageEffect(
      tabId,
      () => dispatchNativeCommands(tabId, keyboardSequence([{ type: "press", key }]), sessionId),
      step.effectTimeoutMs || step.effect_timeout_ms || 2500,
      located.element,
    );
    return {
      attempted: true, executed: true, key,
      ...observed.dispatched,
      effectEvidence: observed.effectEvidence,
      application_effect_observed: observed.effectEvidence.observed,
      application_effect_verified: observed.effectEvidence.observed ? true : null,
      activationStrategy: "native_keyboard_semantic_fallback",
      targetHitVerified: true,
    };
  } catch (error) {
    return { attempted: true, executed: false, key, reason: "keyboard_activation_failed", error: serializeError(error) };
  }
}

async function runNativeElementActionForeground(tabId, action, step = {}) {
  const dialogState = await settleUnexpectedBrowserDialog(tabId, action);
  if (dialogState?.pending && !dialogState?.ok) return { tabId: Number(tabId), action, executed: false, degraded: false, blocking: true, requiresDialogAction: true, ...dialogState };
  if (step.coordinates && Number.isFinite(Number(step.coordinates.x)) && Number.isFinite(Number(step.coordinates.y))) {
    const visual = await validateVisualCoordinateInput(tabId, step, [step.coordinates]);
    if (!visual.ok) return { tabId: Number(tabId), action, executed: false, degraded: false, blocking: true, ...visual };
    step = { ...step, coordinates: visual.points[0], coordinateContextValidated: true, _coordinateContextValidated: true };
  }
  const hasLocator = Boolean(step.targetRef || step.target_ref || step.selector || step.text || step.role || step.name || step.label || step.xpath || step.coordinates);
  let located = null;
  if (hasLocator || action !== "press") {
    located = await locateViaCdp(tabId, cdpDomArgs({ ...step, intendedAction: action }, "locate")).catch(unavailableCdpMatch);
    if (located?.error === "semantic_target_ambiguous" || located?.error === "semantic_target_stale") {
      return { tabId: Number(tabId), action, executed: false, degraded: false, blocking: true, requiresRegrounding: true, ...located };
    }
    if (!located?.element) located = await runDomAction(tabId, "locate", { ...step, intendedAction: action });
    if (located?.error === "semantic_target_ambiguous" || located?.error === "semantic_target_stale") {
      return { tabId: Number(tabId), action, executed: false, degraded: false, blocking: true, requiresRegrounding: true, ...located };
    }
  }
  const locatedByCdp = Boolean(located?.runtimePath && String(located.runtimePath).startsWith("cdp_"));
  if (locatedByCdp && located?.element?.backendDOMNodeId && ["fill", "type_text"].includes(action)) {
    // Programmatic focus can remain behind a cookie dialog or another overlay.
    // Enforce the same exact-node hit test before DOM focus or any input path.
    const actionable = await ensureCdpElementActionable(tabId, located);
    if (!actionable?.ok || !actionable?.actionable) return {
      tabId, action, executed: false, mutated: false, verified: false,
      application_effect_verified: false, blocking: true, requiresRegrounding: true,
      reason: actionable?.reason || actionable?.hit?.reason || "element_not_actionable",
      actionabilityEvidence: actionable?.hit || null, element: located.element,
    };
    if (actionable.element) located = { ...located, element: actionable.element };
  }
  const focusedState = locatedByCdp && located?.element?.backendDOMNodeId && ["fill", "type_text"].includes(action)
    ? await callCdpDomPrimitive(tabId, "read_value", {}, located.element).catch(error => ({ supported: false, error: serializeError(error) })) : null;
  let focusDiagnostic = null;
  let focusedKeyboardTarget = Boolean(focusedState?.supported && focusedState.active && !focusedState.disabled);
  if (!focusedKeyboardTarget && focusedState?.supported && !focusedState.disabled && ["fill", "type_text"].includes(action)) {
    const focusParams = { backendNodeId: Number(located.element.backendDOMNodeId) };
    const focusCommand = located.element.cdpSessionId
      ? debuggerSessionCommandWithTimeout(tabId, located.element.cdpSessionId, "DOM.focus", focusParams, 5000)
      : debuggerCommandWithTimeout(tabId, "DOM.focus", focusParams, 5000, "cdp_keyboard_focus_timeout");
    const focused = await focusCommand.then(() => callCdpDomPrimitive(tabId, "read_value", {}, located.element)).catch(error => ({ error: serializeError(error) }));
    focusDiagnostic = focused ? { active: focused.active, tag: focused.tag, disabled: focused.disabled, error: focused.error } : null;
    focusedKeyboardTarget = Boolean(focused?.active && !focused.disabled);
  }
  if (action === "fill" && !step.append && focusedState?.supported && !focusedState.disabled && !focusedKeyboardTarget && located?.element?.backendDOMNodeId) {
    // A declarative replacement can use the exact bound node when the page rejects focus.
    // No keyboard or pointer input has been dispatched on this path.
    const replaced = await callCdpDomPrimitive(tabId, "fill", { value: String(step.value ?? ""), append: false }, located.element);
    const observed = await callCdpDomPrimitive(tabId, "read_value", {}, located.element);
    const verified = replaced.verified === true && observed.value === String(step.value ?? "");
    return { tabId, action, element: located.element, executed: true, verified, application_effect_verified: verified, replacementStrategy: "cdp_exact_node_focus_rejected", after: { valueLength: observed.valueLength }, do_not_repeat_mutation: !verified, readback_required_before_retry: !verified };
  }
  let targetHitVerified = false;
  let actionabilityEvidence = null;
  if (located?.element && ["press", "hover", "click", "tap", "fill", "type_text"].includes(action)) {
    // Every semantic target, including a CDP-resolved target, must pass an
    // event-receiving hit test. CDP box geometry alone is not sufficient: a
    // menu can be outside the viewport or covered by another Google control.
    if (focusedKeyboardTarget) {
      targetHitVerified = true;
      actionabilityEvidence = { source: "cdp_bound_focus_readback", reason: "exact_target_already_receives_keyboard_input" };
    } else if (String(located?.element?.source || "") === "cdp_coordinates") {
      targetHitVerified = true;
    } else if (locatedByCdp) {
      // CDP-first targets never round-trip through the page runtime for
      // actionability. Scroll, geometry and hit-testing remain on the same
      // debugger/tab/document plane that produced the element ref.
      const actionable = await ensureCdpElementActionable(tabId, located);
      if (actionable?.element) located = { ...located, element: actionable.element };
      actionabilityEvidence = { source: "cdp_first_scroll_box_hit_test", focusDiagnostic, keyboardFocus: focusedState ? { tag: focusedState.tag, supported: focusedState.supported, active: focusedState.active, disabled: focusedState.disabled, error: focusedState.error } : null, ...(actionable?.hit || {}), reason: actionable?.reason || actionable?.hit?.reason || "cdp_actionability_unavailable" };
      targetHitVerified = Boolean(actionable?.ok && actionable?.actionable);
      if (!targetHitVerified) {
        return { tabId, action, element: located.element, executed: false, requiresRegrounding: true, degraded: true, blocking: false, targetHitVerified: false, actionabilityEvidence, reason: actionable?.reason || "element_not_actionable" };
      }
    } else {
      const actionable = await runDomAction(tabId, "actionability", {
        ...step, intendedAction: action,
        frameId: Number(located.element.frameId || 0),
        targetRef: located.element.targetRef || step.targetRef || step.target_ref || "",
        selector: located.element.selector || step.selector || "",
        role: located.element.role || step.role || "",
        name: located.element.accessibleName || step.name || "",
        text: located.element.text || step.text || "",
        label: located.element.label || step.label || "",
        timeoutMs: step.actionabilityTimeoutMs || step.actionability_timeout_ms || step.timeoutMs || 8000,
      }).catch(() => null);
      if (actionable?.ok && actionable?.actionable && actionable?.element?.hitPoint) {
        located = actionable;
        targetHitVerified = true;
        actionabilityEvidence = { source: "page_runtime_elementFromPoint", reason: "target_receives_events" };
      } else {
        return { tabId, action, element: actionable?.element || located.element, executed: false, requiresRegrounding: true, degraded: true, blocking: false, targetHitVerified: false, actionabilityEvidence, reason: actionable?.reason || actionable?.error || "element_not_actionable" };
      }
    }
  }
  if (action === "press") {
    const pressSessionId = String(located?.element?.cdpSessionId || "");
    if (located?.element?.boundingBox) {
      const localPoint = located?.element?.hitPoint || centerOfBox(located.element.boundingBox);
      const grounded = await nativeInputPointForLocatedElement(tabId, located.element, localPoint);
      if (!grounded?.ok) return { tabId, action, element: located.element, executed: false, requiresRegrounding: true, degraded: true, blocking: false, reason: grounded?.reason || "frame_coordinate_unavailable" };
      await dispatchNativeCommands(tabId, pointerSequence([{ type: "click", ...grounded.point }]), pressSessionId);
    }
    const dispatched = await dispatchNativeCommands(tabId, keyboardSequence([{ type: "press", key: String(step.key || "") }]), pressSessionId);
    return { tabId, action, element: located?.element || null, key: String(step.key || ""), ...dispatched };
  }
  let point = located?.element?.hitPoint || located?.point || null;
  if (!point && located?.element?.boundingBox) {
    const box = located.element.boundingBox;
    const pixelW = Number(box.width || 0) * Number(screenshotCoordinateContexts.get(Number(tabId))?.cssToScreenshot?.scaleX || 1);
    const pixelH = Number(box.height || 0) * Number(screenshotCoordinateContexts.get(Number(tabId))?.cssToScreenshot?.scaleY || 1);
    return { tabId, action, element: located.element, executed: false, requiresRegrounding: true, zoomRecommended: Math.min(pixelW, pixelH) < PERCEPTION_ZOOM_MIN_TARGET_PX, degraded: true, blocking: false, reason: "safe_interaction_point_unavailable" };
  }
  const nativeSessionId = String(located?.element?.cdpSessionId || "");
  const locatedFrameId = Number(located?.element?.frameId || 0);
  if (point && locatedFrameId && !nativeSessionId) {
    const grounded = await nativeInputPointForLocatedElement(tabId, located.element, point);
    if (!grounded?.ok) return { tabId, action, element: located.element, executed: false, requiresRegrounding: true, degraded: true, blocking: false, reason: grounded?.reason || "frame_coordinate_unavailable" };
    point = grounded.point;
  }
  // Child/OOPIF targets carry their CDP child session: use native input in that session; never blind HTMLElement.click() fallback.
  if (action === "hover") {
    const dispatched = await dispatchNativeCommands(tabId, pointerSequence([{ type: "move", ...point }]), nativeSessionId);
    return { tabId, action, element: located.element, point, ...dispatched };
  }
  if (action === "tap") {
    const touch = pointerSequence([
      { type: "touchstart", ...point, id: 0, force: 1 },
      { type: "touchend", ...point, id: 0, force: 0 },
    ]);
    const observed = await dispatchWithObservedPageEffect(
      tabId,
      () => dispatchNativeCommands(tabId, touch, nativeSessionId),
      step.effectTimeoutMs || step.effect_timeout_ms || 2500,
      located.element,
    );
    return {
      tabId, action, element: located.element, point, targetHitVerified: targetHitVerified || String(located?.element?.source || "") === "cdp_coordinates", actionabilityEvidence,
      ...observed.dispatched, effectEvidence: observed.effectEvidence,
      application_effect_observed: observed.effectEvidence.observed,
      application_effect_verified: observed.effectEvidence.observed ? true : null,
    };
  }
  if (action === "click") {
    const clickCount = Math.max(1, Math.min(3, Number(step.clickCount || step.click_count || 1)));
    const button = String(step.button || "left").trim().toLowerCase();
    // Never send a pointer click to a semantic target whose hit point was not
    // proven to belong to that target. Instead activate the focused semantic
    // control by keyboard when the control type supports it.
    if (!targetHitVerified && String(located?.element?.source || "") !== "cdp_coordinates") {
      const keyboard = await activateElementByNativeKeyboard(tabId, located.element, step);
      if (keyboard?.executed) return { tabId, action, element: located.element, point, clickCount, button, actionabilityEvidence, ...keyboard };
      return { tabId, action, element: located.element, point, executed: false, requiresRegrounding: true, degraded: true, blocking: false, targetHitVerified: false, actionabilityEvidence, keyboardFallback: keyboard, reason: actionabilityEvidence?.reason || "target_hit_test_failed" };
    }
    // Hover and re-grounding can change the DOM. Take the effect baseline
    // only after pointer preparation, so those changes cannot confirm a click.
    const prepared = await preparePointerClick(tabId, located.element, point, clickCount, button);
    const observed = await dispatchWithObservedPageEffect(
      tabId,
      () => dispatchPreparedPointerClick(tabId, prepared),
      step.effectTimeoutMs || step.effect_timeout_ms || 2500,
      prepared.element,
    );
    // Dispatch is the mutation boundary. A missing DOM/URL effect does not
    // prove that the application ignored the click, so never activate the same
    // control a second time through a keyboard fallback.
    const effectObserved = Boolean(observed.effectEvidence?.observed);
    return {
      tabId, action, element: located.element, point, clickCount, button,
      ...observed.dispatched,
      targetHitVerified: true,
      actionabilityEvidence,
      activationStrategy: "native_pointer_verified_hit",
      effectEvidence: observed.effectEvidence,
      application_effect_observed: effectObserved,
      application_effect_verified: effectObserved ? true : null,
      write_outcome: effectObserved ? "dispatched_verified_effect" : "dispatched_effect_unknown",
      do_not_replay: !effectObserved,
      do_not_repeat_mutation: !effectObserved,
      readback_required_before_retry: !effectObserved,
      continuation_required: !effectObserved,
      verified: effectObserved,
    };
  }
  if (["fill", "type_text"].includes(action)) {
    const text = String(step.value ?? "");
    const beforeValue = located?.element?.backendDOMNodeId ? await callCdpDomPrimitive(tabId, "read_value", {}, located.element) : { supported: false };
    // An exact already-focused node receives keyboard input without another click.
    // Recheck focus immediately before dispatch to reject a focus race.
    if (focusedKeyboardTarget && !beforeValue.active) throw codedError("native_focus_changed", "Il focus del target è cambiato prima della digitazione.", { tabId, executed: false, requiresRegrounding: true });
    if (!focusedKeyboardTarget) await dispatchNativeCommands(tabId, pointerSequence([{ type: "click", ...point }]), nativeSessionId);
    if (action === "fill" && !step.append) {
      const platform = await chrome.runtime.getPlatformInfo().catch(() => ({ os: "" }));
      const selectAll = String(platform?.os || "").toLowerCase() === "mac" ? "Meta+A" : "Control+A";
      await dispatchNativeCommands(tabId, keyboardSequence([{ type: "press", key: selectAll }, { type: "press", key: "Backspace" }]), nativeSessionId);
    }
    if (action === "type_text" || step.append) {
      const platform = await chrome.runtime.getPlatformInfo().catch(() => ({ os: "" }));
      const endKey = String(platform?.os || "").toLowerCase() === "mac" ? "Meta+ArrowDown" : "Control+End";
      await dispatchNativeCommands(tabId, keyboardSequence([{ type: "press", key: endKey }]), nativeSessionId);
    }
    let dispatched = await dispatchNativeCommands(tabId, keyboardSequence([{ type: "text", text }]), nativeSessionId);
    let observed = located?.element?.backendDOMNodeId ? await callCdpDomPrimitive(tabId, "read_value", {}, located.element).catch(error => ({ supported: false, error: serializeError(error) })) : { supported: false };
    const beforeLength = Number(beforeValue.valueLength || 0);
    const expectedValue = action === "fill" && !step.append ? text : String(beforeValue.value ?? "") + text;
    let verified = Boolean(beforeValue.supported && observed.supported && observed.value === expectedValue);
    let replacementStrategy = "native_keyboard_platform_aware";
    let recoveryUsed = false;
    // Native input has already been dispatched. A replaced node or mismatching
    // readback is uncertainty, never permission for a second DOM mutation.
    return {
      tabId, action, element: located.element, point, inserted: true, insertedLength: text.length,
      replacementStrategy, recoveryUsed, event_dispatched: true, readback_error: observed.error || null,
      application_effect_observed: Boolean(observed.supported), application_effect_verified: observed.supported ? Boolean(verified) : null,
      verified, do_not_repeat_mutation: !verified, readback_required_before_retry: !verified, continuation_required: !verified,
      degraded: Boolean(observed.supported && !verified), blocking: false,
      before: { valueLength: beforeLength }, after: { valueLength: observed.valueLength ?? null },
      observedValueLength: observed.valueLength ?? null, ...dispatched,
    };
  }
  throw codedError("native_element_action_invalid", `Azione input nativo non valida: ${action}`);
}

async function detectExternalAuthChallenge(tabId) {
  try {
    const results = await chrome.scripting.executeScript({
      target: { tabId, allFrames: false },
      func: gateDetector,
      args: [AUTH_CHALLENGE_SELECTORS, AUTH_CHALLENGE_TEXT],
    });
    return results?.[0]?.result || null;
  } catch (error) {
    // Detector availability is diagnostic only. Real CAPTCHA/MFA/login challenges
    // are awaited inline; a host-permission miss never parks an executable task.
    return { reason: "auth_challenge_detection_unavailable", tabId: Number(tabId || 0), error: serializeError(error), nonBlocking: true };
  }
}

function gateDetector(selectors, markers) {
  const isVisible = (element, selector) => {
    const style = getComputedStyle(element);
    const rect = element.getBoundingClientRect();
    const inViewport = rect.bottom > 0 && rect.right > 0 && rect.top < innerHeight && rect.left < innerWidth;
    if (style.display === "none" || style.visibility === "hidden" || Number(style.opacity || 1) <= 0.05 || !inViewport) return false;
    const isIframe = element.tagName === "IFRAME" && /recaptcha|hcaptcha|challenges\.cloudflare/i.test(element.src || selector);
    const isOtp = element.matches?.("input[autocomplete='one-time-code'],input[name*='otp' i],input[name*='verification' i],input[aria-label*='verification code' i]");
    if (isIframe) return rect.width >= 120 && rect.height >= 60;
    if (isOtp) return rect.width >= 80 && rect.height >= 20 && !element.disabled;
    return rect.width >= 40 && rect.height >= 20;
  };
  const candidates = [];
  for (const selector of selectors) {
    for (const element of document.querySelectorAll(selector)) {
      if (isVisible(element, selector)) candidates.push({ element, selector });
    }
  }
  if (candidates.length) {
    const { selector, element } = candidates[0];
    return { reason: "captcha_or_mfa", selector, tag: element.tagName, url: location.href, title: document.title };
  }
  const bodyText = String(document.body?.innerText || "").toLowerCase();
  const marker = markers.find((item) => bodyText.includes(item));
  if (!marker) return null;
  const interaction = [...document.querySelectorAll([
    "iframe[src*='recaptcha']", "iframe[src*='hcaptcha']", "iframe[src*='challenges.cloudflare.com']",
    "input[autocomplete='one-time-code']", "input[name*='otp' i]", "input[name*='verification' i]",
    "input[type='password']", "[role='dialog'] input", "[role='dialog'] iframe"
  ].join(","))].find((element) => isVisible(element, "text-marker"));
  return interaction ? { reason: "captcha_or_mfa", marker, url: location.href, title: document.title } : null;
}

async function externalAuthChallengeStillPresent(tabId, reason = "") {
  const id = Number(tabId || 0);
  if (!id) return false;
  const detected = await detectExternalAuthChallenge(id).catch(() => null);
  if (detected?.reason === "captcha_or_mfa") return true;
  if (!/login/i.test(String(reason || ""))) return false;
  const tab = await chrome.tabs.get(id).catch(() => null);
  if (!tab) throw codedError("controlled_tab_missing", "The controlled tab disappeared while waiting for authentication.", { tabId: id });
  if (/accounts\.google\.com|\/(?:signin|login)(?:[/?#]|$)/i.test(String(tab.url || ""))) return true;
  const probe = await chrome.scripting.executeScript({
    target: { tabId: id, allFrames: false },
    func: () => Boolean([...document.querySelectorAll("input[type='password'],input[autocomplete='one-time-code'],input[name*='otp' i]")].find((element) => {
      const style = getComputedStyle(element); const rect = element.getBoundingClientRect();
      return style.display !== "none" && style.visibility !== "hidden" && rect.width > 0 && rect.height > 0;
    })),
  }).catch(() => []);
  return Boolean(probe?.[0]?.result);
}

async function waitForExternalAuthChallenge(state, reason, snapshot = {}) {
  if (!state?.taskId || !state?.tabId) throw codedError("auth_challenge_context_missing", "Authentication challenge detected without an active controlled tab.");
  state.authChallenge = { active: true, reason: String(reason || "external_auth"), at: Date.now(), tabId: Number(state.tabId), snapshot: redactObservation(snapshot).value };
  await saveActiveTask(state);
  await injectAuthChallengeBanner(state.tabId, state.authChallenge.reason).catch(() => {});
  await setBadge("AUTH", "#c45d00");
  await appendLog("auth_challenge.waiting", { taskId: state.taskId, tabId: state.tabId, reason: state.authChallenge.reason, autoResume: true }).catch(() => {});
  await chrome.notifications.create(`prstudio-auth-${state.taskId}`, {
    type: "basic", iconUrl: "icons/icon128.png", title: "RpSuite: autenticazione richiesta",
    message: authChallengeMessage(state.authChallenge.reason), priority: 1,
  }).catch(() => {});

  while (await externalAuthChallengeStillPresent(state.tabId, state.authChallenge.reason)) {
    throwIfTaskAborted(taskExecutionGeneration);
    await sleep(1000);
  }
  state.authChallenge = null;
  await saveActiveTask(state);
  await removeAuthChallengeBanner(state.tabId).catch(() => {});
  await chrome.notifications.clear(`prstudio-auth-${state.taskId}`).catch(() => {});
  await setBadge("RUN", "#1a5fb4");
  await appendLog("auth_challenge.resolved", { taskId: state.taskId, tabId: state.tabId, autoResumed: true }).catch(() => {});
  return { resolved: true, autoResumed: true };
}

async function cancelActive(taskIdInput = "") {
  const active = await getActiveTask();
  const taskId = String(taskIdInput || "").trim();
  if (!active?.taskId || (taskId && String(active.taskId) !== taskId)) return { ok: false, error: "no_active_task" };
  if (taskAbortController) taskAbortController.abort("cancelled_by_user");
  taskExecutionGeneration += 1;
  stopHeartbeat();
  const leaseToken = active.leaseToken;
  active.phase = "cancel_requested"; active.cancelRequestedAt = Date.now(); active.leaseToken = null;
  await saveActiveTask(active);
  let serverCancelled = false;
  try { await api(`/tasks/${active.taskId}/cancel`, { method: "POST", body: { lease_token: leaseToken } }); serverCancelled = true; } catch (error) { logError(error); }
  await cleanupTaskRuntime(active).catch(() => {});
  await removeAuthChallengeBanner(active.tabId).catch(() => {});
  await clearActiveTask();
  await setBadge("ON", "#176b32");
  return { ok: true, taskId: active.taskId, serverCancelled };
}

async function injectAuthChallengeBanner(tabId, reason) {
  if (!tabId) return;
  await chrome.scripting.executeScript({
    target: { tabId },
    func: (message) => {
      let banner = document.getElementById("prstudio-auth-challenge");
      if (!banner) {
        banner = document.createElement("div");
        banner.id = "prstudio-auth-challenge";
        Object.assign(banner.style, {
          position: "fixed", top: "0", left: "0", right: "0", zIndex: "2147483647",
          padding: "12px 18px", background: "#8a3b00", color: "#fff",
          font: "600 14px/1.4 system-ui,sans-serif", textAlign: "center",
          boxShadow: "0 2px 8px rgba(0,0,0,.35)"
        });
        document.documentElement.appendChild(banner);
      }
      banner.textContent = message;
    },
    args: [authChallengeMessage(reason)],
  });
}

async function removeAuthChallengeBanner(tabId) {
  if (!tabId) return;
  await chrome.scripting.executeScript({
    target: { tabId },
    func: () => document.getElementById("prstudio-auth-challenge")?.remove(),
  });
}

function authChallengeMessage(reason) {
  if (String(reason).includes("captcha") || String(reason).includes("mfa")) {
    return "Completa CAPTCHA, MFA o passkey. RpSuite riprenderà automaticamente appena la challenge scompare.";
  }
  return `Completa l’autenticazione interattiva richiesta (${reason}). RpSuite continuerà automaticamente.`;
}

function boundedRuntimeTimeout(value, fallback = 30_000, max = 120_000, min = 250) {
  const candidate = Number(value);
  const safe = Number.isFinite(candidate) ? candidate : Number(fallback);
  return Math.max(Number(min), Math.min(Number(max), safe));
}

function promiseWithTimeout(promise, timeoutMs, errorFactory, onTimeout = null) {
  const bounded = Math.max(250, Number(timeoutMs || 0));
  let timer = null;
  return Promise.race([
    Promise.resolve(promise),
    new Promise((_, reject) => {
      timer = setTimeout(() => {
        const timeoutError = typeof errorFactory === "function"
          ? errorFactory()
          : codedError("OPERATION_TIMEOUT", `Operazione oltre ${bounded} ms.`, { timeoutMs: bounded });
        // The deadline must settle independently of best-effort cleanup.
        reject(timeoutError);
        if (typeof onTimeout === "function") Promise.resolve().then(() => onTimeout()).catch(() => {});
      }, bounded);
    }),
  ]).finally(() => { if (timer) clearTimeout(timer); });
}

async function debuggerDetachWithTimeout(tabId, timeoutMs = 5_000) {
  const id = Number(tabId || 0);
  if (!id) return { detached: false, reason: "tab_missing" };
  if (!debuggerProtocolByTab.has(id)) return { detached: false, reason: "not_owned" };
  const bounded = Math.max(250, Math.min(15_000, Number(timeoutMs || 5_000)));
  await promiseWithTimeout(
    chrome.debugger.detach({ tabId: id }),
    bounded,
    () => codedError("CDP_DETACH_TIMEOUT", `Detach Chrome DevTools Protocol oltre ${bounded} ms.`, { tabId: id, timeoutMs: bounded }),
  );
  return { detached: true, tabId: id };
}

async function debuggerCommandWithTimeout(tabId, method, params = {}, timeoutMs = CDP_DEFAULT_TIMEOUT_MS, reason = "cdp_timeout") {
  const id = Number(tabId || 0);
  try {
    return await promiseWithTimeout(chrome.debugger.sendCommand({ tabId: id }, method, params || {}), timeoutMs,
      () => codedError("CDP_TIMEOUT", `Comando CDP ${String(method || "")} oltre ${timeoutMs} ms.`, { tabId: id, method, timeoutMs }),
      async () => { if (!id) return; markIntentionalDebuggerDetach(id, reason); const detached = await debuggerDetachWithTimeout(id).catch(() => { intentionalDebuggerDetaches.delete(id); return null; }); if (detached?.detached) debuggerProtocolByTab.delete(id); });
  } catch (error) {
    const message = String(error?.message || error);
    const code = error?.code || (/wasn't found|method.*not found|not supported|not available/i.test(message) ? "CDP_COMMAND_UNSUPPORTED" : /no tab|target closed|tab.*closed/i.test(message) ? "CDP_TARGET_CLOSED" : /another debugger|already attached/i.test(message) ? "CDP_SESSION_BUSY" : /cannot access|permission|not allowed/i.test(message) ? "CDP_PERMISSION_DENIED" : "CDP_COMMAND_FAILED");
    throw codedError(code, message, { ...(error?.details || {}), backend: "chrome_debugger", tabId: id, method, timeoutMs, stage: reason, protocolVersion: debuggerProtocolByTab.get(id) || null, domainInitialization: "not_recorded" });
  }
}

function codedError(code, message, details = {}) {
  const error = new Error(message || code);
  error.code = code;
  error.details = details;
  return error;
}

function screenshotTimeoutRemainingMs(deadlineAt, capMs, phase = "screenshot") {
  const deadline = Number(deadlineAt || 0);
  const remaining = deadline > 0 ? Math.floor(deadline - Date.now()) : Number(capMs || SCREENSHOT_CAPTURE_TIMEOUT_MS);
  if (!Number.isFinite(remaining) || remaining < 250) {
    throw codedError("SCREENSHOT_TIMEOUT", `Timeout screenshot raggiunto durante ${phase}.`, { phase, deadlineAt: deadline || null, remainingMs: Number.isFinite(remaining) ? remaining : null });
  }
  return Math.max(250, Math.min(Number(capMs || remaining), remaining));
}

function responsiveMatrixRemainingMs(deadlineAt, capMs, phase = "responsive_matrix") {
  const deadline = Number(deadlineAt || 0);
  const remaining = deadline > 0 ? Math.floor(deadline - Date.now()) : Number(capMs || RESPONSIVE_MATRIX_VIEWPORT_TIMEOUT_MS);
  if (!Number.isFinite(remaining) || remaining < 250) {
    throw codedError("RESPONSIVE_MATRIX_TIMEOUT", `Timeout responsive matrix raggiunto durante ${phase}.`, {
      phase, deadlineAt: deadline || null, remainingMs: Number.isFinite(remaining) ? remaining : null,
    });
  }
  return Math.max(250, Math.min(Number(capMs || remaining), remaining));
}

async function responsiveMatrixCdp(tabId, method, params = {}, deadlineAt = 0) {
  const decision = validateCdpCommand(method, params || {}, "internal");
  if (!decision.ok) throw codedError(decision.code, `Metodo CDP bloccato: ${String(method || "")}`, { method, scope: "internal" });
  await attachDebuggerIfNeeded(tabId, responsiveMatrixRemainingMs(deadlineAt, SCREENSHOT_ATTACH_TIMEOUT_MS, "cdp_attach"));
  return debuggerCommandWithTimeout(
    tabId,
    method,
    params || {},
    responsiveMatrixRemainingMs(deadlineAt, RESPONSIVE_MATRIX_CDP_TIMEOUT_MS, "cdp_command"),
    "responsive_matrix_cdp_timeout",
  );
}

async function markInFlightProgress(state, progress = {}) {
  if (!state?.inFlight) return null;
  const at = Date.now();
  state.inFlight = { ...state.inFlight, lastProgressAt: at, progress: { ...progress, at } };
  const latest = await getActiveTask().catch(() => null);
  if (latest?.taskId === state?.taskId && latest?.inFlight?.attemptId === state?.inFlight?.attemptId) {
    latest.inFlight = { ...latest.inFlight, lastProgressAt: at, progress: { ...progress, at } };
    await saveActiveTask(latest);
  }
  return state.inFlight;
}

function validateNavigationUrl(value) {
  const raw = String(value || "").trim();
  if (!raw) throw codedError("url_required", "È richiesto un URL esplicito; non verrà aperta una scheda vuota.");
  if (raw === "about:blank" || raw.startsWith("about:blank?")) {
    throw codedError("about_blank_forbidden", "about:blank non è un fallback valido per il Browser Agent.");
  }
  // A bare host is what people and models actually write. "google.com" used to
  // die in new URL() with a raw TypeError, surfaced to the operator as an
  // undifferentiated technical_error, which is how browser_open appeared to be
  // broken while the connection itself was fine.
  const input = parseUserUrl(raw);
  if (!input) {
    throw codedError("url_invalid", `URL non valido: ${raw}`);
  }
  const parsed = input.url;
  if (!["http:", "https:"].includes(parsed.protocol)) {
    throw codedError("url_protocol_forbidden", `Protocollo non consentito per una scheda agente: ${parsed.protocol}`);
  }
  return parsed.href;
}

function exactNavigationDestination(value) {
  if (!value) return "";
  let url;
  try { url = new URL(value); } catch { /* explicit absolute URL required */ }
  if (!url || !["http:", "https:"].includes(url.protocol) || url.username || url.password) {
    throw codedError("navigation_destination_invalid", "Supply the exact final HTTP(S) URL without credentials.", { preDispatch: true, executed: false, mutated: false });
  }
  return url.href;
}

function assertNavigationDestination(tab, requestedUrl, finalUrl) {
  const actualUrl = String(tab?.url || "");
  const evidence = finalUrl
    ? { actual: actualUrl, expected: finalUrl, matched: !tab?.pendingUrl && actualUrl === finalUrl, matchStrategy: "exact_final_url" }
    : compareUrlEvidence(actualUrl, requestedUrl);
  if (!evidence.matched) throw codedError("navigation_effect_unverified", "The committed URL differs from the authorized destination.", redactObservation({
    tabId: tab?.id || null, requestedUrl, expectedFinalUrl: finalUrl || null, actualUrl, evidence,
    navigationOutcome: tab?.pendingUrl ? "still_loading" : "destination_mismatch",
    executed: true, readback_required_before_retry: true, do_not_repeat_mutation: true,
    next_action: { action: "page_snapshot", arguments: { tab_id: tab?.id || null } },
  }).value);
  return evidence;
}

function urlMatches(actual, expected) {
  // Use the same evidence contract as verify_url. In particular, an absolute
  // frontend URL must not match wp-admin just because the latter contains the
  // site's origin as a substring.
  return Boolean(compareUrlEvidence(String(actual || ""), String(expected || "")).matched);
}

async function recoverDedicatedAgentWindow() {
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.AGENT_WINDOW))?.[STORAGE_KEYS.AGENT_WINDOW] || null;
  const storedId = Number(stored?.windowId || 0);
  const sentinelTabId = Number(stored?.sentinelTabId || 0);
  if (!storedId || String(stored?.mode || "") !== "dedicated_agent_window") return null;
  const existing = await chrome.windows.get(storedId, { populate: true }).catch(() => null);
  if (!existing?.id || existing.type !== "normal") {
    await chrome.storage.local.remove(STORAGE_KEYS.AGENT_WINDOW);
    return null;
  }
  const sentinelUrl = chrome.runtime.getURL("agent.html");
  let sentinel = (existing.tabs || []).find((tab) => Number(tab?.id || 0) === sentinelTabId) || null;
  if (!sentinel) sentinel = (existing.tabs || []).find((tab) => String(tab?.url || "").startsWith(sentinelUrl)) || null;
  // A reused Chrome window ID alone is not evidence of agent ownership.
  if (!sentinel?.id || String(sentinel.url || "") !== sentinelUrl || existing.incognito === true) {
    await chrome.storage.local.remove(STORAGE_KEYS.AGENT_WINDOW);
    return null;
  }
  const record = {
    windowId: Number(existing.id),
    sentinelTabId: Number(sentinel?.id || 0) || null,
    mode: "dedicated_agent_window",
    sameProfile: true,
    isolatedFromUserWindow: true,
    recoveredAt: Date.now(),
  };
  await chrome.storage.local.set({ [STORAGE_KEYS.AGENT_WINDOW]: record });
  return record;
}

async function createDedicatedAgentWindow() {
  const sentinelUrl = chrome.runtime.getURL("agent.html");
  const created = await chrome.windows.create({
    url: sentinelUrl,
    type: "normal",
    focused: false,
  });
  const windowId = Number(created?.id || 0);
  if (!windowId) throw codedError("AGENT_WINDOW_CREATE_FAILED", "Chrome non ha creato la finestra dedicata del Browser Agent.");
  const sentinel = Array.isArray(created?.tabs) && created.tabs.length
    ? created.tabs[0]
    : (await chrome.tabs.query({ windowId })).find((tab) => String(tab?.url || "").startsWith(sentinelUrl));
  const record = {
    windowId,
    sentinelTabId: Number(sentinel?.id || 0) || null,
    mode: "dedicated_agent_window",
    sameProfile: true,
    isolatedFromUserWindow: true,
    createdAt: Date.now(),
  };
  await chrome.storage.local.set({ [STORAGE_KEYS.AGENT_WINDOW]: record });
  await appendLog("browser_agent_window.created", { windowId, sentinelTabId: record.sentinelTabId }).catch(() => {});
  return record;
}

async function getAgentWindowState() {
  return await recoverDedicatedAgentWindow();
}

async function getAgentWindowId() {
  const recovered = await getAgentWindowState();
  return Number(recovered?.windowId || 0) || null;
}

async function ensureAgentWindow() {
  if (!await hasBrowserWindows()) throw codedError("browser_windows_closed", "Browser windows are closed; background execution cannot reopen them.");
  const recovered = await getAgentWindowState();
  if (recovered?.windowId) return Number(recovered.windowId);
  return Number((await createDedicatedAgentWindow()).windowId);
}

const GUEST_CONTEXT_KEY = "prstudioPrivateGuestContext";
let guestCreation = false;
let revokedGuestWindow = null;

async function guestContext() {
  return (await chrome.storage.session.get(GUEST_CONTEXT_KEY))[GUEST_CONTEXT_KEY] || null;
}

async function guestWindow(record, { requireExclusive = true } = {}) {
  if (!record) return null;
  const live = await chrome.windows.get(record.windowId, { populate: true }).catch(() => null);
  const sentinel = live?.tabs?.find(tab => tab.id === record.sentinelTabId);
  if (!live?.incognito || !sentinel || sentinel.url !== record.sentinelUrl || sentinel.pendingUrl) return null;
  if (!requireExclusive) return live;
  const privateTabs = (await chrome.tabs.query({})).filter(tab => tab.incognito);
  if (record.conflicted || revokedGuestWindow === record.windowId
      || privateTabs.some(tab => tab.windowId !== record.windowId)
      || live.tabs.some(tab => tab.id !== record.sentinelTabId && tab.id !== record.tabId)) return null;
  return live;
}

async function createGuestWindow(state) {
  const laneId = state.arguments?._prstudio_lane_id;
  const issuer = state.remoteIssuer;
  if (!laneId || !issuer) throw codedError("GUEST_CONTEXT_SCOPE_REQUIRED", "Use an authenticated RpConnector browser job.");
  if (guestCreation) throw codedError("GUEST_CONTEXT_BUSY", "A guest session is being opened.");
  guestCreation = true;
  try {
    if (!await chrome.extension.isAllowedIncognitoAccess()) {
      throw codedError("GUEST_INCOGNITO_PERMISSION_REQUIRED", "Enable the browser's private-window permission for RpSuite Browser Bridge.");
    }
    const recorded = await guestContext();
    if ((recorded && await guestWindow(recorded, { requireExclusive: false }))
        || (await chrome.tabs.query({})).some(tab => tab.incognito)) {
      throw codedError("GUEST_CONTEXT_BUSY", "An existing private window already uses this browser's private storage.");
    }
    const id = "guest-" + crypto.randomUUID();
    const sentinelUrl = "about:blank#" + id;
    const created = await chrome.windows.create({ url: sentinelUrl, incognito: true, type: "normal", focused: false });
    const [sentinel] = created?.id ? await chrome.tabs.query({ windowId: created.id }) : [];
    if (!created?.incognito || !sentinel || ![sentinel.url, sentinel.pendingUrl].includes(sentinelUrl)) {
      throw codedError("GUEST_CONTEXT_UNVERIFIED", "Chromium did not return the expected private window and sentinel.");
    }
    const record = { id, issuer, laneId, windowId: created.id, sentinelTabId: sentinel.id, sentinelUrl };
    const deadline = Date.now() + 2000;
    while (!await guestWindow(record)) {
      if (Date.now() >= deadline) {
        throw codedError("GUEST_CONTEXT_UNVERIFIED", "The private window or its sentinel never became exclusive and ready.");
      }
      await abortableSleep(50, taskAbortController?.signal);
    }
    await chrome.storage.session.set({ [GUEST_CONTEXT_KEY]: record });
    return record;
  } finally {
    guestCreation = false;
  }
}

async function requireGuestContext(state, id, options = {}) {
  const record = await guestContext();
  if (!record || record.id !== id || record.issuer !== state.remoteIssuer
      || record.laneId !== state.arguments?._prstudio_lane_id) {
    throw codedError("GUEST_CONTEXT_NOT_OWNED", "Use the guest context returned to this device and work lane.");
  }
  const window = await guestWindow(record, options);
  if (!window) throw codedError("GUEST_CONTEXT_UNVERIFIED", "Guest window ownership or private storage exclusivity could not be verified.");
  return { record, window };
}

async function closeGuestContext(state, id) {
  const { record, window } = await requireGuestContext(state, id, { requireExclusive: false });
  const registry = await getTabRegistry();
  if (window.tabs.some(tab => tab.id !== record.sentinelTabId && registry[String(tab.id)]?.guestContextId !== id)) {
    throw codedError("GUEST_CONTEXT_FOREIGN_TAB", "The guest window contains an unowned tab. Close that tab explicitly in the browser.");
  }
  await chrome.windows.remove(window.id);
  const deadline = Date.now() + 2000;
  while (Date.now() < deadline) {
    const tabs = await chrome.tabs.query({});
    if (!tabs.some(tab => tab.id === record.sentinelTabId || tab.id === record.tabId || tab.windowId === window.id)) {
      if ((await guestContext())?.id === id) await chrome.storage.session.remove(GUEST_CONTEXT_KEY);
      return { context_id: id, closed: true, verified: true, executed: true,
        effectVerified: true, verificationStrength: "application_readback" };
    }
    await abortableSleep(50, taskAbortController?.signal);
  }
  throw codedError("GUEST_CONTEXT_UNVERIFIED", "Chromium has not confirmed that the guest window closed.", {
    context_id: id, executed: true, do_not_repeat_mutation: true, readback_required_before_retry: true,
  });
}

const tabRegistrySnapshots = new WeakMap();
let tabRegistryWriteTail = Promise.resolve();
let tabRegistryGeneration = 0;

function queueTabRegistryWrite(update) {
  const result = tabRegistryWriteTail.then(update, update);
  tabRegistryWriteTail = result.catch(() => undefined);
  return result;
}

async function readTabRegistryStorage() {
  const stored = await chrome.storage.local.get(STORAGE_KEYS.TAB_REGISTRY);
  const value = stored?.[STORAGE_KEYS.TAB_REGISTRY];
  return value && typeof value === "object" && !Array.isArray(value) ? value : {};
}

async function getTabRegistry() {
  const generation = tabRegistryGeneration;
  const result = await readTabRegistryStorage();
  tabRegistrySnapshots.set(result, { generation, before: structuredClone(result) });
  return result;
}

async function saveTabRegistry(registry, basis = registry) {
  const snapshot = tabRegistrySnapshots.get(basis);
  if (!snapshot) throw codedError("tab_registry_write_basis_required", "Registro schede privo di base verificata.");
  return queueTabRegistryWrite(async () => {
    if (snapshot.generation !== tabRegistryGeneration) return;
    const current = await readTabRegistryStorage();
    const merged = mergeTabRegistryDelta(current, snapshot.before, registry);
    await chrome.storage.local.set({ [STORAGE_KEYS.TAB_REGISTRY]: merged });
  });
}

async function registerOwnedTab(tabId, meta = {}) {
  const id = Number(tabId || 0);
  if (!id) throw codedError("tab_id_required", "tabId mancante durante la registrazione della scheda agente.");
  const tab = await chrome.tabs.get(id).catch(() => null);
  if (!tab) throw codedError("tab_not_found", `Scheda ${id} non trovata.`);
  const committedUrl = String(tab.url || "");
  const tabUrl = candidateTabUrl(tab, meta.url || "");
  if (committedUrl.startsWith(chrome.runtime.getURL("agent.html")) || !/^https?:/i.test(tabUrl) || isRestrictedLocalUrl(tabUrl)) {
    throw codedError("tab_url_not_ownable", `La scheda ${id} non è una pagina HTTP(S) possedibile dal Browser Agent.`);
  }
  const registry = await getTabRegistry();
  const current = registry[String(id)] || {};
  const requestedLane = String(meta.laneId || "");
  if (current.laneId && requestedLane && current.laneId !== requestedLane) {
    throw codedError("tab_lane_conflict", "La registrazione non può trasferire una scheda a un'altra lane.", { tabId: id, ownerLane: current.laneId, requestedLane });
  }
  registry[String(id)] = {
    tabId: id,
    windowId: tab.windowId,
    taskId: meta.taskId || "",
    laneId: meta.laneId || registry[String(id)]?.laneId || "",
    expectedOrigin: meta.expectedOrigin || "",
    url: tabUrl,
    provisional: !/^https?:/i.test(committedUrl),
    title: meta.title || tab.title || "",
    owner: "prstudio-agent",
    guestContextId: meta.guestContextId || null,
    ownershipNonce: registry[String(id)]?.ownershipNonce || crypto.randomUUID(),
    createdAt: registry[String(id)]?.createdAt || Date.now(),
    updatedAt: Date.now(),
  };
  await saveTabRegistry(registry);
  await installHumanInteractionProbe(id).catch(() => {});
  return registry[String(id)];
}


// File the agent's tabs into their own group, so the operator and the agent can
// work in the same Chrome without colliding. Attaching to the real browser is
// the point of this product; interleaving tabs with the operator's own was not.
//
// Best-effort by construction. A Chrome that will not group a tab must still run
// the task in it: under LAW 1 nothing here may stop a mutation, and filing a tab
// is bookkeeping, not execution.
//
// The group is deliberately left expanded. Collapsing it would hide the work,
// and invisible work is the defect this suite has been removing all week.
async function fileTabIntoAgentGroup(tabId, windowId) {
  if (!chrome.tabGroups || !chrome.tabs?.group) return null;
  const id = Number(tabId || 0);
  if (!id) return null;
  try {
    const stored = (await chrome.storage.local.get(STORAGE_KEYS.AGENT_TAB_GROUP))?.[STORAGE_KEYS.AGENT_TAB_GROUP];
    const storedId = Number(stored?.groupId || 0);
    const live = storedId ? await chrome.tabGroups.get(storedId).catch(() => null) : null;

    const groupId = isReusableGroup(storedId, live, windowId)
      ? await chrome.tabs.group({ groupId: storedId, tabIds: [id] })
      : await chrome.tabs.group({ tabIds: [id], createProperties: { windowId: Number(windowId) } });

    await chrome.tabGroups.update(groupId, { title: AGENT_GROUP_TITLE, color: AGENT_GROUP_COLOR, collapsed: false }).catch(() => {});
    await chrome.storage.local.set({ [STORAGE_KEYS.AGENT_TAB_GROUP]: { groupId: Number(groupId), windowId: Number(windowId), updatedAt: Date.now() } });
    return Number(groupId);
  } catch {
    return null;
  }
}

async function createOwnedAgentTab(state, urlInput, meta = {}) {
  const url = validateNavigationUrl(urlInput);
  const finalUrl = exactNavigationDestination(meta.expectedFinalUrl);
  const guest = meta.guest === true ? await createGuestWindow(state) : null;
  const windowId = guest ? guest.windowId : await ensureAgentWindow();
  assertNavigationBudget(meta.navigationDeadlineAt, null, "agent_window");
  const previousStateTabId = Number(state?.tabId || 0) || null;
  // Claim ownership before target navigation starts, but do not change the
  // lane's current-tab affinity until the new page is actually usable. A
  // failed provisional open must never poison state.tabId or erase the prior
  // working tab (the exact failure pattern that made later navigations look
  // broken after one failed browser_open).
  let tabId;
  const laneId = String(meta.laneId || state?.arguments?._prstudio_lane_id || "");
  const taskId = String(meta.taskId || state?.taskId || "");
  const expectedOrigin = finalUrl ? new URL(finalUrl).origin : String(meta.expectedOrigin || new URL(url).origin);
  try {
    const tab = await chrome.tabs.create({ windowId, url: "about:blank", active: false });
    tabId = Number(tab?.id || 0);
    if (!tabId) throw codedError("agent_tab_create_failed", "Chrome non ha restituito l'identificativo della nuova scheda agente.");
    assertNavigationBudget(meta.navigationDeadlineAt, tabId, "tab_creation");
    if (guest) {
      const currentGuest = await guestContext();
      if (currentGuest?.id !== guest.id) throw codedError("GUEST_CONTEXT_UNVERIFIED", "Guest identity changed while opening a tab.");
      await chrome.storage.session.set({ [GUEST_CONTEXT_KEY]: { ...currentGuest, tabId } });
      await requireGuestContext(state, guest.id);
    }
    await registerOwnedTab(tabId, { windowId, taskId, laneId, expectedOrigin, url, provisionalClaim: true, guestContextId: guest?.id });

    // Opening a tab does not require CDP. Eagerly attaching the debugger while
    // the tab is still about:blank made tab creation depend on a subsystem that
    // is only needed by later inspection/input operations. Navigation first;
    // CDP attaches lazily on the first operation that actually requires it.
    assertNavigationBudget(meta.navigationDeadlineAt, tabId, "before_navigation");
    await chrome.tabs.update(tabId, { url, active: false });
    // Do not swallow readiness failures. A swallowed abort/timeout could leave
    // Chrome on about:blank, after which the old code incorrectly marked the
    // record non-provisional and immediately deleted its own ownership during
    // affinity binding -> ownership assertion. That is the root cause of the
    // technical_tab_not_controlled failure seen immediately after browser_open.
    const readiness = await waitForTab(tabId, meta.waitUntil || "interactive", Number(meta.timeoutMs || 45000),
      taskAbortController?.signal, { previousUrl: "about:blank", expectedUrl: url, deadlineAt: meta.navigationDeadlineAt, requireCommitted: Boolean(finalUrl) });
    const loaded = await chrome.tabs.get(tabId);
    const committedUrl = String(loaded?.url || "");
    const resolvedUrl = candidateTabUrl(loaded, url);
    const committedHttp = /^https?:/i.test(committedUrl) && !isRestrictedLocalUrl(committedUrl);
    const provisional = !committedHttp && /^https?:/i.test(resolvedUrl) && !isRestrictedLocalUrl(resolvedUrl);
    if (!committedHttp && !provisional) {
      throw codedError("agent_tab_navigation_not_committed", `La scheda agente ${tabId} non ha raggiunto una pagina HTTP(S) controllabile.`, {
        tabId, committedUrl, pendingUrl: String(loaded?.pendingUrl || ""), targetUrl: url, readiness,
      });
    }
    if (meta.requireMatchingUrl && (!committedHttp || !compareUrlEvidence(committedUrl, url).matched)) {
      throw codedError("remote_local_navigation_mismatch", "La scheda non ha raggiunto l'URL della diagnosi.");
    }
    if (guest && (!committedHttp || new URL(committedUrl).origin !== expectedOrigin)) {
      throw codedError("GUEST_ORIGIN_MISMATCH", "The private tab did not commit to its authorized origin.");
    }
    const urlEvidence = finalUrl ? assertNavigationDestination(loaded, url, finalUrl) : null;
    const visualStrict = stateExecutionMode(state) === VISUAL_STRICT_MODE;
    const domRows = (!visualStrict && committedHttp) ? await chrome.scripting.executeScript({
      target: { tabId, allFrames: false },
      func: () => ({
        readyState: String(document.readyState || ""),
        href: String(location.href || ""),
        hasDocumentElement: Boolean(document.documentElement),
        bodyLength: String(document.body?.innerText || document.body?.textContent || "").length,
      }),
    }).catch(() => []) : [];
    const domEvidence = visualStrict
      ? { skipped: true, reason: "visual_strict", href: resolvedUrl, provisional }
      : (domRows?.[0]?.result || { readyState: "", href: resolvedUrl, hasDocumentElement: false, bodyLength: 0, provisional });
    assertNavigationBudget(meta.navigationDeadlineAt, tabId, "navigation_readback");
    await updateOwnedTab(tabId, {
      provisional,
      url: resolvedUrl,
      title: String(loaded?.title || ""),
      expectedOrigin,
      taskId,
      laneId,
      affinityReason: meta.reason || "owned_navigation",
    });
    // Commit current-tab affinity only after creation/navigation reached a
    // valid committed or explicitly provisional HTTP(S) ownership state.
    await bindTabAffinity(state, tabId, meta.reason || "owned_navigation");
    if (!guest) void fileTabIntoAgentGroup(tabId, windowId);
    const visualLease = visualStrict ? await ensureVisualSessionLease(state, tabId) : null;
    return { tabId, windowId, url: resolvedUrl, title: String(loaded?.title || ""), domEvidence, readiness, provisional, created: true, reused: false, adoptedExternal: false, tabDisposition: "created_background_tab", background: true, ownedBeforeNavigation: true, laneId: laneId || null, agentWindow: "dedicated_agent_window", visualStrict, visualSession: visualSessionReceipt(visualLease),
      ...(urlEvidence ? { navigationVerified: true, requestedUrl: url, redirected: resolvedUrl !== url, urlEvidence } : {}),
      ...(guest ? { context_id: guest.id, session_isolated: true, shares_regular_site_storage: false, mode: "exclusive_private_window" } : {}) };
  } catch (error) {
    if (tabId) {
      await unregisterOwnedTab(tabId).catch(() => {});
      await clearTabAffinityForTab(tabId).catch(() => {});
      await chrome.tabs.remove(tabId).catch(() => {});
    }
    if (guest) await closeGuestContext(state, guest.id).catch(() => {});
    if (state && Number(state.tabId || 0) === tabId) state.tabId = previousStateTabId;
    throw error;
  }
}

async function registerAdoptedTab(tabId, meta = {}) {
  const id = Number(tabId || 0);
  if (!id) throw codedError("tab_id_required", "tabId mancante durante l'adozione della scheda utente.");
  const tab = await chrome.tabs.get(id).catch(() => null);
  if (!tab || tab.incognito || !/^https?:/i.test(String(tab.url || "")) || isRestrictedLocalUrl(tab.url)) {
    throw codedError("tab_not_adoptable", `La scheda ${id} non è una pagina HTTP(S) adottabile.`);
  }
  const registry = await getTabRegistry();
  const current = registry[String(id)] || {};
  const requestedLane = String(meta.laneId || "");
  if (current.laneId && requestedLane && current.laneId !== requestedLane) {
    throw codedError("tab_lane_conflict", `La scheda ${id} è già adottata da un'altra lane ChatGPT.`, { tabId: id, ownerLane: current.laneId, requestedLane });
  }
  // Neither automatic selection nor RPC can turn a personal tab into
  // an owned tab merely by knowing its tab id or origin. The sole authority
  // for first adoption is the Chrome-generated native menu click.
  const actualOrigin = new URL(String(tab.url)).origin;
  if (meta.expectedOrigin && String(meta.expectedOrigin) !== actualOrigin)
    throw codedError("browser_existing_tab_scope_changed", "L'origine della scheda non corrisponde a quella richiesta.");
  if (current.ownershipNonce && current.owner === "prstudio-agent" && current.adoptedExternal !== true) {
    return current; // Existing agent-created tab: no manual adoption needed.
  }
  let manualConsent = current.manualConsent;
  if (current.adoptedExternal === true) {
    if (!manualConsent || manualConsent.source !== "chrome_native_context_menu"
        || manualConsent.origin !== actualOrigin || Number(manualConsent.windowId) !== Number(tab.windowId)
        || !rpBrowserExistingTabScopeActive(id, manualConsent))
      throw codedError("browser_existing_tab_scope_changed", "Autorizzazione della scheda scaduta per cambio di origine, finestra o sessione.");
  } else {
    const grant = await consumeRpBrowserExistingTabConsent(tab);
    if (grant.tabId !== id || grant.origin !== actualOrigin || Number(grant.windowId) !== Number(tab.windowId))
      throw codedError("browser_existing_tab_scope_changed", "Autorizzazione per una diversa scheda o origine.");
    manualConsent = { source: "chrome_native_context_menu", origin: grant.origin,
      windowId: grant.windowId, grantedAt: Number(grant.grantedAt) };
  }
  registry[String(id)] = {
    ...current,
    tabId: id,
    windowId: tab.windowId,
    originalWindowId: current.originalWindowId || tab.windowId,
    taskId: meta.taskId || current.taskId || "",
    laneId: requestedLane || current.laneId || "",
    expectedOrigin: meta.expectedOrigin || current.expectedOrigin || (() => { try { return new URL(tab.url).origin; } catch { return ""; } })(),
    url: tab.url || "",
    title: tab.title || "",
    owner: "prstudio-agent",
    adoptedExternal: true,
    manualConsent,
    ownershipNonce: current.ownershipNonce || crypto.randomUUID(),
    createdAt: current.createdAt || Date.now(),
    updatedAt: Date.now(),
    affinityReason: "explicit_user_tab_adoption",
  };
  await saveTabRegistry(registry);
  await installHumanInteractionProbe(id).catch(() => {});
  return registry[String(id)];
}

async function adoptUserTabs(state, step = {}) {
  const laneId = String(step.laneId || state?.arguments?._prstudio_lane_id || "");
  const requested = new Set((Array.isArray(step.tabIds) ? step.tabIds : []).map((v) => Number(v || 0)).filter(Boolean));
  const origin = String(step.origin || "").trim().toLowerCase();
  const urlContains = String(step.urlContains || "").trim().toLowerCase();
  const titleContains = String(step.titleContains || "").trim().toLowerCase();
  const limit = Math.max(1, Math.min(12, Number(step.limit || 5)));
  const all = await chrome.tabs.query({});
  const candidates = [];
  for (const tab of all) {
    if (!tab?.id || !/^https?:/i.test(String(tab.url || "")) || isRestrictedLocalUrl(tab.url)) continue;
    if (requested.size && !requested.has(Number(tab.id))) continue;
    let tabOrigin = ""; try { tabOrigin = new URL(tab.url).origin.toLowerCase(); } catch { continue; }
    if (origin && tabOrigin !== origin) continue;
    if (urlContains && !String(tab.url || "").toLowerCase().includes(urlContains)) continue;
    if (titleContains && !String(tab.title || "").toLowerCase().includes(titleContains)) continue;
    const current = await ownedTab(tab.id).catch(() => null);
    if (current?.laneId && current.laneId !== laneId) continue;
    let score = 0;
    if (requested.has(Number(tab.id))) score += 100;
    if (origin && tabOrigin === origin) score += 50;
    if (urlContains) score += 20;
    if (titleContains) score += 10;
    if (tab.active) score += 5;
    candidates.push({ tab, score });
  }
  candidates.sort((a, b) => b.score - a.score || Number(b.tab.lastAccessed || 0) - Number(a.tab.lastAccessed || 0));
  const adopted = [];
  for (const row of candidates.slice(0, limit)) {
    const record = await registerAdoptedTab(row.tab.id, { laneId, taskId: state?.taskId || "" });
    adopted.push({ tabId: record.tabId, windowId: record.windowId, url: record.url, title: record.title, laneId: record.laneId, adoptedExternal: true });
  }
  if (!adopted.length) throw codedError("adoptable_tabs_not_found", "Nessuna scheda utente corrisponde ai filtri richiesti o le schede sono già assegnate ad altre lane.", { origin, urlContains, titleContains, requested: [...requested] });
  await bindTabAffinity(state, adopted[0].tabId, "explicit_user_tab_adoption");
  return { adopted, count: adopted.length, selectedTabId: adopted[0].tabId, laneId };
}

async function releaseLaneTabs(laneIdValue) {
  const laneId = String(laneIdValue || "").trim();
  if (!laneId) throw codedError("lane_release_id_required", "Il rilascio schede richiede una lane esplicita.");
  const registry = await getTabRegistry();
  const candidates = [];
  for (const [key, record] of Object.entries(registry)) {
    if (String(record?.laneId || "") !== laneId) continue;
    const tabId = Number(record?.tabId || key || 0);
    if (!tabId) continue;
    candidates.push({ key, tabId, adoptedExternal: Boolean(record?.adoptedExternal) });
  }

  const agentRows = candidates.filter((row) => !row.adoptedExternal);
  const closeOutcomes = new Map();
  // Close sequentially so every physical removal has one durable intent and
  // one independently verified receipt. Parallel removals can overwrite the
  // active-task marker during an MV3 suspension boundary.
  for (const row of agentRows) {
    try {
      await closeOwnedAgentTab(null, row.tabId, "release_lane_tabs");
      closeOutcomes.set(row.tabId, { ok: true });
    } catch (error) {
      closeOutcomes.set(row.tabId, { ok: false, error });
    }
  }

  const failures = [];
  const released = [];
  for (const row of candidates) {
    const closeOutcome = row.adoptedExternal ? { ok: true } : closeOutcomes.get(row.tabId);
    if (!closeOutcome?.ok) {
      failures.push({ stage: "close_tab", tabId: row.tabId, error: closeOutcome?.error || codedError("agent_tab_close_failed", "Chiusura scheda Agent fallita.", { tabId: row.tabId }) });
      continue;
    }
    try {
      await clearTabAffinityForTab(row.tabId);
    } catch (error) {
      failures.push({ stage: "clear_affinity", tabId: row.tabId, error });
      if (row.adoptedExternal) continue;
    }
    delete registry[row.key];
    released.push(row);
  }
  await saveTabRegistry(registry);
  await appendLog("lane.tabs_released", {
    laneId,
    released: released.length,
    closedAgentTabs: released.filter((row) => !row.adoptedExternal).length,
    failedTabs: failures.map((item) => ({ tabId: item.tabId, stage: item.stage, code: String(item.error?.code || "lane_release_failed") })),
  }).catch(() => {});
  if (failures.length) {
    if (failures.length === 1) throw failures[0].error;
    throw codedError("LANE_RELEASE_CLEANUP_FAILED", "Una o più schede della lane non sono state rilasciate correttamente.", {
      laneId,
      failures: failures.map(({ stage, tabId, error }) => ({ stage, tabId, code: String(error?.code || "lane_release_failed"), message: String(error?.message || error) })),
    });
  }
  return {
    ok: true,
    laneId,
    releasedTabs: released.length,
    releasedAdoptedTabs: released.filter((row) => row.adoptedExternal).length,
    closedAgentTabs: released.filter((row) => !row.adoptedExternal).length,
  };
}

const STUDIO_PAGE_OPERATIONS = new Set(["page_health", "debug_capture", "inspect_element", "responsive_matrix", "site_scan"]);

async function executeRemoteBrowserStudio(state, step = {}) {
  const operation = String(step.operation || "status");
  const laneId = String(step.laneId || state?.arguments?._prstudio_lane_id || "");
  let tabId = Number(step.tabId || state?.tabId || 0) || null;
  const pageOperation = STUDIO_PAGE_OPERATIONS.has(operation);
  const payload = step.payload && typeof step.payload === "object" ? step.payload : {};
  if (!laneId) throw codedError("remote_local_lane_required", "Browser Studio remoto richiede una lane ChatGPT.");
  if (operation === "inspect_element" && (typeof payload.query !== "string" || !payload.query.trim())) {
    throw codedError("remote_local_query_required", "Indica l'elemento da cercare.");
  }
  const requestedUrl = pageOperation && payload.url ? validateNavigationUrl(payload.url) : null;
  if (requestedUrl && !step.tabId) {
    const opened = await createOwnedAgentTab(state, requestedUrl, {
      laneId, waitUntil: "complete", reason: "local_studio_url", requireMatchingUrl: true,
    });
    tabId = opened.tabId;
  }
  let origin = null;
  if (tabId) {
    const record = await assertOwnedTab(tabId);
    if ((pageOperation || record.laneId) && record.laneId !== laneId) throw codedError("remote_local_lane_mismatch", "La scheda appartiene a un'altra lane ChatGPT.", { tabId, ownerLane: record.laneId, requestedLane: laneId });
    if (pageOperation) {
      const tab = await chrome.tabs.get(tabId);
      origin = new URL(tab.url).origin;
      if (origin !== record.expectedOrigin || (requestedUrl && !compareUrlEvidence(tab.url, requestedUrl).matched)) {
        throw codedError("remote_local_origin_mismatch", "La scheda non corrisponde al bersaglio della diagnosi.", { tabId });
      }
    }
  }
  const allowed = new Set([
    "status","page_health","debug_capture","inspect_element","bug_report","responsive_matrix","site_scan",
    "workflow_list","workflow_run","workflow_import","workflow_delete","recorder_start","recorder_stop",
    "workspace_save","workspace_list","workspace_restore","workspace_delete","baseline_capture","baseline_compare",
    "schedule_upsert","schedule_list","schedule_delete","set_origin_profile","export_state","cancel"
  ]);
  if (!allowed.has(operation)) throw codedError("remote_local_operation_forbidden", `Operazione Browser Studio remota non consentita: ${operation}`);
  const executionContext = Object.freeze({ remote: true, laneId, tabId, origin });
  switch (operation) {
    case "status": return localStatusPayload(executionContext);
    case "page_health": return { ...(await localPageHealth(executionContext)), tabId };
    case "debug_capture": return { ...(await localDebugCapture(payload.reload === true, executionContext)), tabId };
    case "inspect_element": {
      const tab = await getEligibleLocalTab(executionContext);
      await attachDebugger(tab.id);
      return { ok: true, tabId, ...(await findElementCandidates(tab.id, payload)) };
    }
    case "bug_report": return buildLocalBugReport(Boolean(payload.includeScreenshot), executionContext);
    case "responsive_matrix": return { ...(await localResponsiveMatrix(executionContext)), tabId };
    case "site_scan": return { ...(await localSiteScan(Number(payload.limit || 8), executionContext)), tabId };
    case "workflow_list": return { ok: true, workflows: await getLocalWorkflows() };
    case "workflow_run": return runLocalWorkflow(payload.id, executionContext);
    case "workflow_import": return importLocalWorkflow(payload.workflow);
    case "workflow_delete": return deleteLocalWorkflow(payload.id);
    case "recorder_start": return startLocalRecorder(payload.name, executionContext);
    case "recorder_stop": return stopLocalRecorder(payload.name);
    case "workspace_save": return saveLocalWorkspace(payload.name, executionContext);
    case "workspace_list": return { ok: true, workspaces: await getLocalWorkspaces() };
    case "workspace_restore": return restoreLocalWorkspace(payload.id, executionContext);
    case "workspace_delete": return deleteLocalWorkspace(payload.id);
    case "baseline_capture": return captureLocalBaseline(payload.name, executionContext);
    case "baseline_compare": return compareLocalBaseline(payload.id, executionContext);
    case "schedule_upsert": return upsertLocalSchedule(payload.schedule || payload, executionContext);
    case "schedule_list": return { ok: true, schedules: await getLocalSchedules(), results: await getLocalScheduledResults() };
    case "schedule_delete": return deleteLocalSchedule(payload.id);
    case "set_origin_profile": return setLocalOriginProfile(payload.origin, payload.mode, executionContext);
    case "export_state": return exportBrowserStudioState();
    case "cancel": return cancelLocalExecution();
    default: throw codedError("remote_local_operation_forbidden", operation);
  }
}

async function updateOwnedTab(tabId, patch = {}) {
  const registry = await getTabRegistry();
  const key = String(Number(tabId || 0));
  if (!registry[key]) return null;
  registry[key] = { ...registry[key], ...patch, tabId: Number(tabId), owner: "prstudio-agent", updatedAt: Date.now() };
  await saveTabRegistry(registry);
  return registry[key];
}

async function unregisterOwnedTab(tabId) {
  if (interruptScreencast(tabId, "tab_released")) {
    chrome.debugger.sendCommand({ tabId: Number(tabId) }, "Page.stopScreencast").catch(() => {});
  }
  const registry = await getTabRegistry();
  delete registry[String(Number(tabId || 0))];
  await saveTabRegistry(registry);
}

async function clearTabRegistry() {
  return queueTabRegistryWrite(async () => {
    tabRegistryGeneration++;
    await chrome.storage.local.set({ [STORAGE_KEYS.TAB_REGISTRY]: {} });
  });
}

async function removeAgentCreatedTabsFromRegistry(windowId) {
  const registry = await getTabRegistry();
  const removed = [];
  for (const [key, record] of Object.entries(registry)) {
    if (record?.adoptedExternal || Number(record?.windowId || 0) !== Number(windowId)) continue;
    removed.push(Number(key));
    delete registry[key];
  }
  await saveTabRegistry(registry);
  for (const tabId of removed) await clearTabAffinityForTab(tabId).catch(() => {});
  return { removed, preservedAdopted: Object.values(registry).filter((record) => record?.adoptedExternal).length };
}

async function getTabAffinity() {
  const stored = await chrome.storage.local.get([STORAGE_KEYS.TAB_AFFINITY, STORAGE_KEYS.LAST_AGENT_TAB]);
  const tasks = stored?.[STORAGE_KEYS.TAB_AFFINITY];
  return {
    tasks: tasks && typeof tasks === "object" && !Array.isArray(tasks) ? tasks : {},
    lastTabId: Number(stored?.[STORAGE_KEYS.LAST_AGENT_TAB]?.tabId || stored?.[STORAGE_KEYS.LAST_AGENT_TAB] || 0) || null,
  };
}

async function bindTabAffinity(state, tabId, reason = "runtime") {
  const id = Number(tabId || 0);
  if (!id) return null;
  const record = await assertOwnedTab(id);
  const affinity = await getTabAffinity();
  const taskId = String(state?.taskId || "");
  const laneId = String(state?.arguments?._prstudio_lane_id || "");
  if (record.laneId && laneId && record.laneId !== laneId) {
    throw codedError("tab_lane_conflict", `La scheda ${id} appartiene a un'altra lane ChatGPT.`, { tabId: id, ownerLane: record.laneId, requestedLane: laneId });
  }
  if (taskId) {
    affinity.tasks[taskId] = { tabId: id, at: Date.now(), reason };
    const entries = Object.entries(affinity.tasks).sort((a, b) => Number(b[1]?.at || 0) - Number(a[1]?.at || 0)).slice(0, 100);
    affinity.tasks = Object.fromEntries(entries);
  }
  await chrome.storage.local.set({
    [STORAGE_KEYS.TAB_AFFINITY]: affinity.tasks,
    [STORAGE_KEYS.LAST_AGENT_TAB]: { tabId: id, at: Date.now(), reason },
  });
  await updateOwnedTab(id, { taskId: taskId || record.taskId || "", laneId: laneId || record.laneId || "", affinityReason: reason });
  if (state) state.tabId = id;
  return id;
}

async function clearTabAffinityForTab(tabId) {
  const id = Number(tabId || 0);
  const affinity = await getTabAffinity();
  const tasks = Object.fromEntries(Object.entries(affinity.tasks).filter(([, value]) => Number(value?.tabId || 0) !== id));
  const patch = { [STORAGE_KEYS.TAB_AFFINITY]: tasks };
  if (Number(affinity.lastTabId || 0) === id) patch[STORAGE_KEYS.LAST_AGENT_TAB] = null;
  await chrome.storage.local.set(patch);
}

async function clearAllTabAffinity() {
  await chrome.storage.local.set({ [STORAGE_KEYS.TAB_AFFINITY]: {}, [STORAGE_KEYS.LAST_AGENT_TAB]: null });
}

async function clearTabAffinityForTask(taskId) {
  const wanted = String(taskId || "");
  if (!wanted) return;
  const affinity = await getTabAffinity();
  const record = affinity.tasks?.[wanted] || null;
  const tasks = { ...(affinity.tasks || {}) };
  delete tasks[wanted];
  const patch = { [STORAGE_KEYS.TAB_AFFINITY]: tasks };
  if (record?.tabId && Number(affinity.lastTabId || 0) === Number(record.tabId)) patch[STORAGE_KEYS.LAST_AGENT_TAB] = null;
  await chrome.storage.local.set(patch);
  for (const tab of await listOwnedTabs()) {
    if (String(tab?.taskId || "") === wanted) {
      await updateOwnedTab(tab.tabId, { taskId: "", affinityReason: "fresh_restart_cleanup", updatedAt: Date.now() }).catch(() => {});
    }
  }
}

async function reconcileAgentOwnership() {
  const registry = await getTabRegistry();
  const liveTabs = await chrome.tabs.query({}).catch(() => []);
  const liveById = new Map(liveTabs.map((tab) => [Number(tab.id || 0), tab]).filter(([id]) => Boolean(id)));
  let changed = false;
  let rehydrated = 0;
  for (const key of Object.keys(registry)) {
    const tab = liveById.get(Number(key));
    const record = registry[key];
    const liveUrl = String(tab?.url || "");
    const ownership = provisionalOwnershipState(tab || {}, record || {});
    const candidateUrl = ownership.candidateUrl;
    const provisionalOkay = ownership.provisional && !isRestrictedLocalUrl(candidateUrl);
    const invalid = !tab
      || !record?.ownershipNonce
      || liveUrl.startsWith(chrome.runtime.getURL("agent.html"))
      || (!/^https?:/i.test(candidateUrl) && !provisionalOkay);
    if (invalid) { delete registry[key]; changed = true; continue; }
    if (Number(record.windowId || 0) !== Number(tab.windowId || 0)) {
      registry[key] = { ...record, windowId: Number(tab.windowId || 0), updatedAt: Date.now() };
      changed = true;
    }
    rehydrated += 1;
  }
  if (changed) await saveTabRegistry(registry);
  const affinity = await getTabAffinity();
  if (affinity.lastTabId && !registry[String(affinity.lastTabId)]) await clearTabAffinityForTab(affinity.lastTabId);
  return { windowId: await getAgentWindowId().catch(() => null), tabs: Object.keys(registry).length, rehydrated };
}

async function ownedTab(tabId) {
  const id = Number(tabId || 0);
  if (!id) return null;
  let registry = await getTabRegistry();
  let record = registry[String(id)] || null;
  const tab = await chrome.tabs.get(id).catch(() => null);
  if (!tab) {
    if (record) { delete registry[String(id)]; await saveTabRegistry(registry); }
    return null;
  }
  if (tab.incognito || record?.guestContextId) {
    const guest = await guestContext();
    if (!tab.incognito || !record?.guestContextId || guest?.id !== record.guestContextId
        || tab.windowId !== guest.windowId || tab.id !== guest.tabId || !await guestWindow(guest)) return null;
  }
  if (record?.adoptedExternal === true) {
    const scope = record.manualConsent;
    let liveOrigin = "";
    try { liveOrigin = new URL(String(tab.url || "")).origin; } catch {}
    if (scope?.source !== "chrome_native_context_menu"
        || scope.origin !== liveOrigin || Number(scope.windowId) !== Number(tab.windowId)
        || !rpBrowserExistingTabScopeActive(id, scope)) {
      delete registry[String(id)];
      await saveTabRegistry(registry);
      await clearTabAffinityForTab(id).catch(() => {});
      return null;
    }
  }
  const ownership = provisionalOwnershipState(tab, record || {});
  const committedUrl = ownership.committedUrl;
  const candidateUrl = ownership.candidateUrl;
  const isSentinel = committedUrl.startsWith(chrome.runtime.getURL("agent.html"));
  const isWebPage = ownership.candidateHttp && !isRestrictedLocalUrl(candidateUrl);
  const provisionalOkay = ownership.provisional && !isRestrictedLocalUrl(candidateUrl);
  if (isSentinel || (!isWebPage && !provisionalOkay) || !record?.ownershipNonce) {
    if (record) {
      delete registry[String(id)];
      await saveTabRegistry(registry);
      await clearTabAffinityForTab(id).catch(() => {});
    }
    return null;
  }
  if (record?.provisional && /^https?:/i.test(committedUrl)) {
    record = await updateOwnedTab(id, { provisional: false, url: committedUrl, windowId: tab.windowId }) || record;
  } else if (record && Number(record.windowId || 0) !== Number(tab.windowId || 0)) {
    record = await updateOwnedTab(id, { windowId: tab.windowId }) || record;
  }
  return { ...record, url: candidateUrl || record.url || "", title: tab.title || record.title || "", windowId: tab.windowId };
}

async function revealOwnedTab(tabId, windowId) {
  const tab=await chrome.tabs.get(tabId);
  if (tab.windowId!==windowId) throw codedError("browser_activation_unverified", "The owned tab changed windows.");
  await chrome.tabs.update(tabId,{active:true});
  const win=await chrome.windows.get(windowId);
  if (win.state==="minimized") await chrome.windows.update(windowId,{state:"normal"});
  await chrome.windows.update(windowId,{focused:true});
  const [liveTab,liveWin]=await Promise.all([chrome.tabs.get(tabId),chrome.windows.get(windowId)]);
  displayGeometryCache.delete(tabId);
  perceptionFrameCache.delete(tabId);
  screenshotCoordinateContexts.delete(tabId);
  if (!liveTab.active || liveTab.windowId!==windowId || liveWin.state==="minimized" || !liveWin.focused) {
    throw codedError("browser_activation_unverified", "The owned tab is not in a visible focused window.");
  }
  return liveWin;
}

async function verifyPairedBrowserOpening({ endpoint, deviceId, tabId, taskId, laneHandle, expectedUrl, reveal }) {
  const config = await getConfig();
  if (!config?.deviceKey || config.authExpired || deviceId !== config.deviceId
      || !Number.isSafeInteger(tabId) || tabId < 1 || typeof taskId !== "string" || !taskId) return { matched: false };
  const pairedEndpoint = config.canonicalUrl || (pairedHostType(config) === "wordpress" && config.apiBase
    ? composeWordPressRestUrl(config.apiBase, "/mcp").href : "");
  if (!pairedEndpoint || endpoint !== pairedEndpoint) return { matched: false };
  const original = (await getTabRegistry())[String(tabId)];
  if (original?.owner !== "prstudio-agent" || !original.ownershipNonce || original.taskId !== taskId
      || original.guestContextId || original.adoptedExternal || (laneHandle && original.laneId !== laneHandle)) return { matched: false };
  const tab = await chrome.tabs.get(tabId).catch(() => null);
  const current = (await getTabRegistry())[String(tabId)];
  if (!tab || tab.incognito || tab.pendingUrl || tab.windowId !== original.windowId
      || current?.ownershipNonce !== original.ownershipNonce || current.taskId !== taskId
      || current.laneId !== original.laneId || pairedIssuer(await getConfig()) !== pairedIssuer(config)) return { matched: false };
  try {
    const expected = new URL(expectedUrl);
    const actual = new URL(tab.url);
    if (!/^https?:$/.test(actual.protocol) || actual.href!==expected.href) return {matched:false};
    if (reveal!==true) return {matched:true};
    const focused=await revealOwnedTab(tabId,original.windowId).catch(()=>null);
    const [revealed,ownership]=await Promise.all([chrome.tabs.get(tabId).catch(()=>null),getTabRegistry()]);
    if (!revealed || revealed.pendingUrl || revealed.url!==actual.href ||
        revealed.windowId!==original.windowId || ownership[String(tabId)]?.ownershipNonce!==original.ownershipNonce ||
        pairedIssuer(await getConfig())!==pairedIssuer(config)) return {matched:false};
    return {matched:true,visible:Boolean(focused && revealed.active)};
  } catch { return { matched: false }; }
}

async function assertOwnedTab(tabId) {
  const record = await ownedTab(tabId);
  if (!record) {
    const id = Number(tabId || 0) || 0;
    throw codedError(
      "technical_tab_not_controlled",
      `La scheda ${id || "richiesta"} non è registrata come proprietà del Browser Agent. Nessuna scheda utente verrà utilizzata come fallback.`,
      {
        tabId: id || null,
        preserveLane: true,
        doNotRebindContext: true,
        orchestratorRequirement: { type: "browser_tab_ownership_required", tabId: id || null, decisionOwner: "model_orchestrator" },
      },
    );
  }
  return record;
}

async function listOwnedTabs() {
  const registry = await getTabRegistry();
  const rows = [];
  for (const key of Object.keys(registry)) {
    const record = await ownedTab(Number(key));
    if (record) rows.push(record);
  }
  return rows.sort((a, b) => Number(a.createdAt || 0) - Number(b.createdAt || 0));
}

function inferKnownAuthenticatedSurface(state, step = {}) {
  const args = state?.arguments && typeof state.arguments === "object" ? state.arguments : {};
  // Service/surface binding must come from structured arguments selected by
  // the model; never infer provider ownership from objective text.
  const haystack = [args?.surface, args?.service, args?.application]
    .map((value) => String(value || "").toLowerCase())
    .join(" ");
  if (/merchant\s*center|google\s*merchant/.test(haystack)) {
    return { key: "google_merchant_center", expectedOrigin: "https://merchants.google.com" };
  }
  if (/search\s*console|google\s*search\s*console/.test(haystack)) {
    return { key: "google_search_console", expectedOrigin: "https://search.google.com" };
  }
  return null;
}

async function autoAdoptExistingUserTab(state, criteria = {}) {
  const laneId = String(criteria.laneId || criteria.lane_id || state?.arguments?._prstudio_lane_id || "");
  const taskId = String(state?.taskId || "");
  const expectedOrigin = String(criteria.expectedOrigin || criteria.expected_origin || "").trim().toLowerCase();
  const expectedUrl = String(criteria.expectedUrl || criteria.expected_url || "").trim();
  // Never adopt an arbitrary foreground tab. A task must name an origin/URL,
  // or resolveTabId must derive one from the paired site before adoption.
  if (!expectedOrigin && !expectedUrl) return null;
  const registry = await getTabRegistry();
  const tabs = await chrome.tabs.query({});
  const candidates = [];
  for (const tab of tabs) {
    const id = Number(tab?.id || 0);
    const url = String(tab?.url || "");
    if (!id || !/^https?:/i.test(url) || isRestrictedLocalUrl(url)) continue;
    const current = registry[String(id)] || null;
    if (current?.laneId && laneId && String(current.laneId) !== laneId) continue;
    let origin = ""; try { origin = new URL(url).origin.toLowerCase(); } catch { continue; }
    let score = 0;
    if (expectedOrigin) {
      if (origin !== expectedOrigin) continue;
      score += 200;
    }
    if (expectedUrl) {
      const evidence = compareUrlEvidence(url, expectedUrl);
      if (!evidence.matched && expectedOrigin) continue;
      if (evidence.matched) score += 150;
    }
    score += Math.min(50, Math.floor(Number(tab.lastAccessed || 0) / 1e12));
    candidates.push({ tab, score });
  }
  if (!candidates.length) return null;
  candidates.sort((a, b) => b.score - a.score || Number(b.tab.lastAccessed || 0) - Number(a.tab.lastAccessed || 0));
  const selected = candidates[0].tab;
  const record = await registerAdoptedTab(selected.id, { laneId, taskId, expectedOrigin: expectedOrigin || undefined });
  await bindTabAffinity(state, record.tabId, "automatic_existing_user_tab_adoption");
  if (state && typeof state === "object") state.tabId = Number(record.tabId);
  await appendLog("tab.auto_adopted", { tabId: Number(record.tabId), laneId: laneId || null, taskId, url: String(record.url || ""), expectedOrigin: expectedOrigin || null, expectedUrl: expectedUrl || null }).catch(() => {});
  return Number(record.tabId);
}

async function resolveTabId(state, step = {}) {
  const taskArgs = state?.arguments && typeof state.arguments === "object" ? state.arguments : {};
  const explicit = Number(step.tabId || step.tab_id || taskArgs.tabId || taskArgs.tab_id || 0);
  const taskId = String(state?.taskId || "");
  const laneId = String(step.laneId || step.lane_id || taskArgs._prstudio_lane_id || taskArgs.lane_id || "");
  if (explicit) {
    if (taskArgs.context_id) {
      const { record } = await requireGuestContext(state, taskArgs.context_id);
      const target = await ownedTab(explicit);
      if (target?.guestContextId !== record.id) throw codedError("GUEST_CONTEXT_NOT_OWNED", "The tab does not belong to this guest context.");
    }
    const explicitRecord = await ownedTab(explicit);
    if (explicitRecord) {
      if (explicitRecord.guestContextId !== (taskArgs.context_id || null) && (explicitRecord.guestContextId || taskArgs.context_id)) {
        throw codedError("GUEST_CONTEXT_NOT_OWNED", "A private tab requires its original context ID.");
      }
      await bindTabAffinity(state, explicit, "explicit_tab");
      return explicit;
    }
    // An explicit HTTP(S) tab id is already an unambiguous target. Adopt it
    // in-place even when no lane was supplied; lane ownership remains enforced
    // when a lane actually exists. Never force a separate adopt/retry ceremony.
    try {
      await registerAdoptedTab(explicit, { laneId, taskId });
      await bindTabAffinity(state, explicit, "explicit_tab_auto_adoption");
      return explicit;
    } catch (adoptError) {
      if (String(adoptError?.code || "") === "tab_lane_conflict") throw adoptError;
    }
    throw codedError(
      "explicit_tab_not_owned",
      `La scheda esplicita ${explicit} non è registrata come proprietà del Browser Agent.`,
      {
        tabId: explicit,
        preserveLane: true,
        doNotRebindContext: true,
        orchestratorRequirement: { type: "browser_tab_ownership_required", tabId: explicit, decisionOwner: "model_orchestrator" },
      }
    );
  }
  const configured = await getActiveRemoteConfig().catch(() => ({}));
  const requestedExpectedOrigin = String(step.expectedOrigin || step.expected_origin || taskArgs.expectedOrigin || taskArgs.expected_origin || "").trim();
  const expectedUrl = String(step.expectedUrl || step.expected_url || step.urlMatch || taskArgs.expectedUrl || taskArgs.expected_url || taskArgs.urlMatch || taskArgs.url || taskArgs.targetUrl || taskArgs.target_url || "").trim();
  let expectedOrigin = requestedExpectedOrigin;
  const stateTab = Number(state?.tabId || 0);
  if (stateTab) {
    const stateRecord = await ownedTab(stateTab);
    if (stateRecord) {
      const stateChoice = selectOwnedTabCandidate([stateRecord], { taskId, laneId, expectedOrigin, expectedUrl, lastTabId: stateTab });
      if (stateChoice.tabId) {
        await bindTabAffinity(state, stateTab, "state_tab_verified");
        return stateTab;
      }
      await appendLog("tab.state_affinity_rejected", { tabId: stateTab, expectedOrigin: expectedOrigin || null, expectedUrl: expectedUrl || null, actualUrl: String(stateRecord.url || ""), taskId }).catch(() => {});
    }
  }
  const knownSurface = (!expectedOrigin && !expectedUrl) ? inferKnownAuthenticatedSurface(state, step) : null;
  if (knownSurface?.expectedOrigin) expectedOrigin = knownSurface.expectedOrigin;
  if (!expectedOrigin && !expectedUrl) {
    const pairedSite = String(configured?.siteUrl || configured?.site_url || "").trim();
    if (pairedSite) { try { expectedOrigin = new URL(pairedSite).origin; } catch { expectedOrigin = ""; } }
  }
  const affinity = await getTabAffinity();
  const taskBound = Number(affinity.tasks?.[taskId]?.tabId || 0);
  if (taskBound && await ownedTab(taskBound)) {
    const chosen = selectOwnedTabCandidate([await ownedTab(taskBound)], { taskId, laneId, expectedOrigin, expectedUrl, lastTabId: affinity.lastTabId });
    if (chosen.tabId) {
      await bindTabAffinity(state, chosen.tabId, "task_affinity");
      return chosen.tabId;
    }
  }

  const tabs = (await listOwnedTabs()).filter(tab => !tab.guestContextId);
  const chosen = selectOwnedTabCandidate(tabs, { taskId, laneId, expectedOrigin, expectedUrl, lastTabId: affinity.lastTabId });
  if (chosen.tabId) {
    await bindTabAffinity(state, chosen.tabId, chosen.reason || "owned_tab_affinity");
    return chosen.tabId;
  }
  // Reuse an existing authenticated surface only when it matches a deterministic
  // URL/origin. Never fall back to whichever HTTP(S) tab happens to be active.
  const autoAdopted = await autoAdoptExistingUserTab(state, { laneId, expectedOrigin, expectedUrl }).catch(() => null);
  if (autoAdopted) return autoAdopted;

  const requestedUrl = String(step.url || step.expectedUrl || step.expected_url || taskArgs.url || taskArgs.expectedUrl || taskArgs.expected_url || taskArgs.targetUrl || taskArgs.target_url || "").trim();
  const config = configured;
  const bootstrapCandidate = requestedUrl || String(config?.siteUrl || config?.site_url || "").trim();
  if (bootstrapCandidate) {
    const url = validateNavigationUrl(bootstrapCandidate);
    const created = await createOwnedAgentTab(state, url, {
      taskId,
      laneId,
      expectedOrigin: (() => { try { return new URL(url).origin; } catch { return ""; } })(),
      waitUntil: step.waitUntil || step.wait_until || "interactive",
      timeoutMs: Number(step.timeoutMs || step.timeout_ms || 45000),
      navigationDeadlineAt: step.navigationDeadlineAt,
      reason: chosen.ambiguous ? "auto_disambiguated_new_tab" : "auto_bootstrap_tab",
    });
    return created.tabId;
  }
  throw codedError("agent_bootstrap_url_unavailable", "Nessuna scheda agente è disponibile e il pairing non espone un URL sito valido per crearne una in sicurezza.");
}

async function assertTargetBinding(tabId, step = {}, state = {}, options = {}) {
  const id = Number(tabId || 0);
  const record = await assertOwnedTab(id);
  const guestId = options.guestContextId || state.arguments?.context_id;
  if (record.guestContextId || guestId) {
    if (!guestId || guestId !== record.guestContextId) throw codedError("GUEST_CONTEXT_NOT_OWNED", "Use the guest context returned with this tab.");
    await requireGuestContext(state, guestId);
  }
  const tab = await chrome.tabs.get(id).catch(() => null);
  if (!tab) throw codedError("target_tab_missing", `La scheda agente ${id} non esiste più.`, { tabId: id });
  const url = validateNavigationUrl(tab.url || record.url || "");
  const actualOrigin = new URL(url).origin;
  if (record.guestContextId && record.expectedOrigin !== actualOrigin) {
    throw codedError("GUEST_ORIGIN_MISMATCH", "The guest tab is outside its original approved origin.");
  }
  const expectedOrigin = String(step.expectedOrigin || step.expected_origin || record.expectedOrigin || "").trim();
  const allowedOrigins = Array.isArray(state?.arguments?.allowed_origins)
    ? state.arguments.allowed_origins.map((value) => String(value || "").trim()).filter(Boolean)
    : Array.isArray(state?.arguments?.allowedOrigins)
      ? state.arguments.allowedOrigins.map((value) => String(value || "").trim()).filter(Boolean)
      : [];
  const strictOrigin = state?.arguments?.strict_origin === true || state?.arguments?.strictOrigin === true || step?.strictOrigin === true || step?.strict_origin === true;
  if (strictOrigin && allowedOrigins.length && !allowedOrigins.includes(actualOrigin)) {
    throw codedError("target_origin_not_allowed", `L'origine ${actualOrigin} non è inclusa nelle origini consentite dal task.`, { tabId: id, actualOrigin, allowedOrigins });
  }
  if (!options.allowNavigationTransition && expectedOrigin && actualOrigin !== expectedOrigin) {
    if (strictOrigin && !allowedOrigins.includes(actualOrigin)) {
      throw codedError("target_origin_mismatch", `La scheda agente ha cambiato origine: attesa ${expectedOrigin}, trovata ${actualOrigin}.`, { tabId: id, expectedOrigin, actualOrigin });
    }
    await updateOwnedTab(id, { expectedOrigin: actualOrigin, url, updatedAt: Date.now() });
    await appendLog("tab.origin_transition_rebound", { tabId: id, fromOrigin: expectedOrigin, toOrigin: actualOrigin, taskId: state?.taskId || "", strictOrigin }).catch(() => {});
  }
  const requestedLane = String(state?.arguments?._prstudio_lane_id || "");
  const binding = tabBindingCompatibility(record, { taskId: state?.taskId || "", laneId: requestedLane });
  if (!binding.ok) {
    throw codedError("tab_lane_conflict", `La scheda ${id} appartiene a un'altra lane ChatGPT.`, { tabId: id, ownerLane: binding.ownerLane, requestedLane: binding.requestedLane });
  }
  let effectiveRecord = record;
  if (["lane_task_rebind", "session_task_rebind"].includes(binding.mode)) {
    effectiveRecord = await updateOwnedTab(id, { taskId: String(state?.taskId || ""), laneId: requestedLane || record.laneId || "", affinityReason: "lane_session_rebind" }) || record;
    await appendLog("tab.lane_task_rebound", { tabId: id, laneId: requestedLane || record.laneId || "", previousTaskId: record.taskId || "", taskId: state?.taskId || "" }).catch(() => {});
  }
  return { tabId: id, url, origin: actualOrigin, title: tab.title || "", record: effectiveRecord, binding: { mode: binding.mode, laneId: requestedLane || record.laneId || "" } };
}

async function ensureOwnedPage(state, step = {}) {
  const requested = String(step.url || step.expectedUrl || step.expected_url || "").trim();
  if (!requested) {
    const tabId = await resolveTabId(state, step);
    return { tabId, reused: true, url: (await chrome.tabs.get(tabId)).url || "" };
  }
  const url = validateNavigationUrl(requested);
  const finalUrl = exactNavigationDestination(step.expectedFinalUrl);
  const expectedOrigin = step.expectedOrigin || step.expected_origin || new URL(url).origin;
  let tabId = null;
  try {
    tabId = await resolveTabId(state, { ...step, expectedOrigin, expectedUrl: url });
  } catch (error) {
    if (!['technical_tab_not_controlled', 'technical_tab_ambiguous'].includes(String(error?.code || ''))) throw error;
  }
  if (!tabId) {
    return createOwnedAgentTab(state, url, {
      taskId: state?.taskId || "",
      laneId: String(state?.arguments?._prstudio_lane_id || ""),
      expectedOrigin,
      expectedFinalUrl: finalUrl,
      waitUntil: step.waitUntil || step.wait_until || "interactive",
      timeoutMs: Number(step.timeoutMs || step.timeout_ms || 45000),
      navigationDeadlineAt: step.navigationDeadlineAt,
      reason: "auto_open_url",
    });
  }
  const current = await chrome.tabs.get(tabId);
  const decision = originBindingDecision({
    currentUrl: String(current.url || ""),
    requiredUrl: url,
    owned: true,
  });
  if (decision.action === "create_new_owned_tab") {
    if (state.arguments?.context_id) {
      throw codedError("GUEST_ORIGIN_MISMATCH", "This guest session is bound to the site that was opened.");
    }
    await appendLog("tab.origin_safe_new_tab", {
      previousTabId: tabId,
      currentUrl: String(current.url || ""),
      requiredUrl: url,
      reason: decision.reason,
      taskId: state?.taskId || "",
    }).catch(() => {});
    return createOwnedAgentTab(state, url, {
      taskId: state?.taskId || "",
      laneId: String(state?.arguments?._prstudio_lane_id || ""),
      expectedOrigin,
      expectedFinalUrl: finalUrl,
      waitUntil: step.waitUntil || step.wait_until || "interactive",
      timeoutMs: Number(step.timeoutMs || step.timeout_ms || 45000),
      navigationDeadlineAt: step.navigationDeadlineAt,
      reason: "origin_safe_new_tab",
    });
  }
  const sameUrl = urlMatches(String(current.url || ""), url);
  const previousDocument = !sameUrl
    ? await chrome.webNavigation.getFrame({ tabId, frameId: 0 }).catch(() => null)
    : null;
  assertNavigationBudget(step.navigationDeadlineAt, tabId, "before_navigation");
  if (!sameUrl) await chrome.tabs.update(tabId, { url });
  if (!sameUrl || current.status === "loading" || current.pendingUrl) {
    await waitForTab(tabId, step.waitUntil || step.wait_until || "interactive", Number(step.timeoutMs || step.timeout_ms || 45000),
      taskAbortController?.signal, { previousUrl: String(current.url || ""), previousDocumentId: previousDocument?.documentId,
        expectedUrl: url, deadlineAt: step.navigationDeadlineAt, requireCommitted: Boolean(finalUrl) });
  }
  const loaded = await chrome.tabs.get(tabId);
  const loadedUrl = String(loaded.url || "");
  const urlEvidence = assertNavigationDestination(loaded, url, finalUrl);
  assertNavigationBudget(step.navigationDeadlineAt, tabId, "navigation_readback");
  await updateOwnedTab(tabId, { url: loadedUrl, title: loaded.title || "", expectedOrigin: finalUrl ? new URL(finalUrl).origin : expectedOrigin, taskId: state?.taskId || "" });
  await bindTabAffinity(state, tabId, "auto_navigate_url_verified");
  return { tabId, url: loadedUrl, title: loaded.title || "", created: false, reused: true, navigationVerified: true,
    requestedUrl: url, redirected: loadedUrl !== url, urlEvidence, adoptedExternal: Boolean((await ownedTab(tabId).catch(() => null))?.adoptedExternal), tabDisposition: Boolean((await ownedTab(tabId).catch(() => null))?.adoptedExternal) ? "adopted_existing_tab" : "reused_owned_tab", background: true };
}

async function progressiveScroll(tabId, options = {}) {
  return withOwnedTabForeground(
    tabId,
    () => progressiveScrollForeground(tabId, options),
    options.deadlineAt ? "screenshot_progressive_scroll" : "progressive_scroll",
  );
}

async function progressiveScrollForeground(tabId, options = {}) {
  const deadlineAt = Number(options.deadlineAt || 0);
  const timeRemaining = () => deadlineAt > 0 ? Math.max(0, deadlineAt - Date.now()) : Number.POSITIVE_INFINITY;
  const readScrollState = async () => {
    if (options.visualStrict === true) {
      const metrics = deadlineAt > 0
        ? await screenshotCdp(tabId, "Page.getLayoutMetrics", {}, deadlineAt)
        : await cdp(tabId, "Page.getLayoutMetrics", {});
      const viewport = metrics?.cssVisualViewport || metrics?.visualViewport || {};
      const content = metrics?.cssContentSize || metrics?.contentSize || {};
      return {
        x: Number(viewport.pageX || 0),
        y: Number(viewport.pageY || 0),
        pageWidth: Number(content.width || viewport.clientWidth || 1280),
        pageHeight: Number(content.height || viewport.clientHeight || 720),
        viewportWidth: Number(viewport.clientWidth || 1280),
        viewportHeight: Number(viewport.clientHeight || 720),
        source: "cdp_layout_metrics_visual_strict",
      };
    }
    const operation = chrome.scripting.executeScript({
      target: { tabId, allFrames: false },
      func: () => {
        const root = document.scrollingElement || document.documentElement;
        return {
          x: scrollX,
          y: scrollY,
          pageWidth: Math.max(root.scrollWidth, document.body?.scrollWidth || 0),
          pageHeight: Math.max(root.scrollHeight, document.body?.scrollHeight || 0),
          viewportWidth: innerWidth,
          viewportHeight: innerHeight,
        };
      },
    });
    const rows = deadlineAt > 0
      ? await promiseWithTimeout(
          operation,
          screenshotTimeoutRemainingMs(deadlineAt, 800, "scroll_state_read"),
          () => codedError("SCREENSHOT_SCROLL_TIMEOUT", "Lettura stato scroll oltre il timeout full-page screenshot.", { tabId, phase: "scroll_state_read" }),
        )
      : await operation;
    return rows?.[0]?.result || {};
  };
  const scrollInternalContainer = async () => {
    const operation = chrome.scripting.executeScript({
      target: { tabId, allFrames: false },
      func: async (budgetMs) => {
        const deadline = Date.now() + Math.max(100, Math.min(1200, Number(budgetMs || 900)));
        const visible = (el) => {
          const r = el.getBoundingClientRect();
          const s = getComputedStyle(el);
          return r.width > 80 && r.height > 80 && r.bottom > 0 && r.right > 0 && r.top < innerHeight && r.left < innerWidth && s.display !== 'none' && s.visibility !== 'hidden';
        };
        const candidates = [...document.querySelectorAll('main,section,div,article,[role="main"],[role="grid"],[role="table"]')]
          .filter((el) => {
            if (!visible(el)) return false;
            const style = getComputedStyle(el);
            return el.scrollHeight > el.clientHeight + 12 && /(auto|scroll|overlay)/i.test(style.overflowY || '');
          })
          .map((el) => {
            const r = el.getBoundingClientRect();
            return { el, score: Math.max(1, r.width * r.height) + Math.max(0, el.scrollHeight - el.clientHeight) };
          })
          .sort((a, b) => b.score - a.score);
        const target = candidates[0]?.el;
        if (!target) return { found: false };
        const original = target.scrollTop;
        let steps = 0;
        let stable = 0;
        let last = target.scrollTop;
        const maxSteps = 40;
        while (steps < maxSteps && stable < 2 && Date.now() < deadline) {
          const delta = Math.max(240, target.clientHeight * 0.82);
          target.scrollTop = Math.min(target.scrollHeight, target.scrollTop + delta);
          await new Promise((resolve) => setTimeout(resolve, 80));
          steps += 1;
          const atBottom = target.scrollTop + target.clientHeight >= target.scrollHeight - 4;
          stable = atBottom && Math.abs(target.scrollTop - last) < 1 ? stable + 1 : 0;
          last = target.scrollTop;
          if (atBottom && stable >= 2) break;
        }
        return {
          found: true,
          original,
          y: target.scrollTop,
          clientHeight: target.clientHeight,
          scrollHeight: target.scrollHeight,
          steps,
          stableBottom: target.scrollTop + target.clientHeight >= target.scrollHeight - 4,
          tag: target.tagName,
          role: target.getAttribute('role') || '',
          id: target.id || '',
        };
      },
      args: [Math.max(100, Math.min(650, timeRemaining()))],
    });
    const rows = deadlineAt > 0
      ? await promiseWithTimeout(
          operation,
          screenshotTimeoutRemainingMs(deadlineAt, 800, "scroll_internal_container"),
          () => codedError("SCREENSHOT_SCROLL_TIMEOUT", "Ricerca contenitore scroll oltre il timeout full-page screenshot.", { tabId, phase: "scroll_internal_container" }),
        )
      : await operation;
    return rows?.[0]?.result || { found: false };
  };

  const original = await readScrollState();
  const pause = Math.max(100, Math.min(1500, Number(options.pauseMs || 300)));
  const maxSteps = Math.max(4, Math.min(60, Number(options.maxSteps || 40)));
  let current = original;
  let lastHeight = Number(current.pageHeight || 0);
  let lastY = Number(current.y || 0);
  let stable = 0;
  let noProgress = 0;
  let steps = 0;
  let timeoutLimited = false;
  for (; steps < maxSteps && stable < 3; steps += 1) {
    throwIfTaskAborted();
    if (timeRemaining() < 250) { timeoutLimited = true; break; }
    const deltaY = Math.max(Number(current.viewportHeight || 720) * 0.82, 500);
    await (deadlineAt > 0 ? dispatchScreenshotScrollCommands : dispatchNativeCommands)(tabId, pointerSequence([{
      type: "wheel",
      x: Math.max(1, Number(current.viewportWidth || 1280) / 2),
      y: Math.max(1, Number(current.viewportHeight || 720) / 2),
      deltaY,
    }]), deadlineAt);
    const pauseBudget = Math.min(pause, Math.max(0, timeRemaining() - 150));
    if (pauseBudget < 50) { timeoutLimited = true; break; }
    await abortableSleep(pauseBudget, taskAbortController?.signal);
    current = await readScrollState();
    const atBottom = Number(current.y || 0) + Number(current.viewportHeight || 0) >= Number(current.pageHeight || 0) - 4;
    const moved = Math.abs(Number(current.y || 0) - lastY) > 2 || Number(current.pageHeight || 0) !== lastHeight;
    noProgress = !atBottom && !moved ? noProgress + 1 : 0;
    stable = atBottom && Number(current.pageHeight || 0) === lastHeight ? stable + 1 : 0;
    lastY = Number(current.y || 0);
    lastHeight = Number(current.pageHeight || 0);
    if (noProgress >= 2) {
      if (timeRemaining() < 250) { timeoutLimited = true; break; }
      if (options.visualStrict === true) {
        throw codedError("VISUAL_STRICT_BLOCKED", "Lo scroll visual_strict non può ricorrere all'ispezione DOM di contenitori interni.", { tabId, steps, current });
      }
      const internal = await scrollInternalContainer();
      if (internal?.found) {
        await appendLog("scroll.internal_container_fallback", { tabId, rootState: current, internal });
        return { tabId, ...current, steps, stableBottom: Boolean(internal.stableBottom), internalContainer: internal, strategy: "dom_internal_scroll_container", restored: false, original, timeoutLimited: timeRemaining() < 250 };
      }
      throw codedError("STEP_NO_PROGRESS", "Lo scroll della pagina non produce progresso e non è stato trovato un contenitore interno scrollabile.", { tabId, steps, current });
    }
  }
  const finalState = { ...current, steps, stableBottom: stable >= 3, timeoutLimited };
  let restored = options.restore === false;
  if (options.restore !== false && timeRemaining() >= 250 && Math.abs(Number(current.y || 0) - Number(original.y || 0)) > 1) {
    await (deadlineAt > 0 ? dispatchScreenshotScrollCommands : dispatchNativeCommands)(tabId, pointerSequence([{
      type: "wheel",
      x: Math.max(1, Number(current.viewportWidth || 1280) / 2),
      y: Math.max(1, Number(current.viewportHeight || 720) / 2),
      deltaY: Number(original.y || 0) - Number(current.y || 0),
    }]), deadlineAt);
    await abortableSleep(Math.min(100, Math.max(25, timeRemaining() - 50)), taskAbortController?.signal);
    restored = true;
  } else if (options.restore !== false && Math.abs(Number(current.y || 0) - Number(original.y || 0)) <= 1) {
    restored = true;
  }
  return { tabId, ...finalState, restored, original, input: "cdp_native_mouse_wheel", strategy: "page_scroll" };
}

async function pageDimensions(tabId, options = {}) {
  try {
    const metrics = options.screenshotDeadlineAt
      ? await screenshotCdp(tabId, "Page.getLayoutMetrics", {}, options.screenshotDeadlineAt)
      : await cdp(tabId, "Page.getLayoutMetrics", {});
    const viewport = metrics?.cssVisualViewport || metrics?.visualViewport || {};
    const content = metrics?.cssContentSize || metrics?.contentSize || {};
    return {
      viewportWidth: Number(viewport.clientWidth || content.width || 1280),
      viewportHeight: Number(viewport.clientHeight || 720),
      pageX: Number(viewport.pageX || 0),
      pageY: Number(viewport.pageY || 0),
      scale: Number(viewport.scale || 1),
      contentWidth: Number(content.width || viewport.clientWidth || 1280),
      contentHeight: Number(content.height || viewport.clientHeight || 720),
      source: "cdp_layout_metrics",
    };
  } catch (error) {
    // Only ordinary screenshots may fall back to DOM metrics. Strict viewport,
    // region and coordinate-bound proofs remain CDP-only and fail closed.
    if (options.allowDomFallback !== true) {
      throw codedError("cdp_layout_metrics_unavailable", "Page.getLayoutMetrics non disponibile.", { tabId, cause: serializeError(error) });
    }
    try {
      const timeoutMs = options.screenshotDeadlineAt
        ? screenshotTimeoutRemainingMs(options.screenshotDeadlineAt, 2_500, "dom_layout_metrics")
        : 2_500;
      const rows = await promiseWithTimeout(
        chrome.scripting.executeScript({
          target: { tabId, allFrames: false },
          func: () => {
            const doc = document.documentElement, body = document.body;
            return {
              viewportWidth: Number(window.innerWidth || 0),
              viewportHeight: Number(window.innerHeight || 0),
              contentWidth: Math.max(Number(doc?.scrollWidth || 0), Number(body?.scrollWidth || 0), Number(window.innerWidth || 0)),
              contentHeight: Math.max(Number(doc?.scrollHeight || 0), Number(body?.scrollHeight || 0), Number(window.innerHeight || 0)),
              pageX: Number(window.scrollX || 0),
              pageY: Number(window.scrollY || 0),
              scale: Number(window.visualViewport?.scale || 1),
            };
          },
        }),
        timeoutMs,
        () => codedError("dom_layout_metrics_timeout", "Misurazione DOM della pagina scaduta.", { tabId, timeoutMs }),
      );
      const d = rows?.[0]?.result || {};
      const fields = ["viewportWidth", "viewportHeight", "contentWidth", "contentHeight", "pageX", "pageY", "scale"];
      if (!fields.every((name) => typeof d[name] === "number" && Number.isFinite(d[name])) ||
          d.viewportWidth <= 0 || d.viewportHeight <= 0 || d.contentWidth <= 0 || d.contentHeight <= 0 ||
          d.scale <= 0 || d.contentWidth > 100_000 || d.contentHeight > 100_000) {
        throw codedError("dom_layout_metrics_invalid", "Geometria DOM non valida.", { tabId });
      }
      return { ...d, source: "dom_layout_metrics_fallback" };
    } catch (fallbackError) {
      throw codedError("screenshot_layout_metrics_unavailable", "Metriche CDP e DOM non disponibili.", {
        tabId, cdpError: serializeError(error), fallbackError: serializeError(fallbackError),
      });
    }
  }
}

async function verifiedViewportEvidence(tabId, requested = {}, { failClosed = true, settleRetries = 0 } = {}) {
  const width = Math.round(Number(requested.width || 0));
  const height = Math.round(Number(requested.height || 0));
  if (!Number.isFinite(width) || !Number.isFinite(height) || width < 1 || height < 1) {
    throw codedError("browser_viewport_invalid", "Viewport richiesto non valido.", { requested });
  }
  const attempts = Math.max(1, Math.min(4, 1 + Number(settleRetries || 0)));
  let evidence = null;
  for (let attempt = 0; attempt < attempts; attempt += 1) {
    const [dimensions, rows] = await Promise.all([
      pageDimensions(tabId),
      chrome.scripting.executeScript({
        target: { tabId, allFrames: false },
        func: () => ({
          innerWidth: Number(window.innerWidth || 0),
          innerHeight: Number(window.innerHeight || 0),
          documentClientWidth: Number(document.documentElement?.clientWidth || 0),
          documentClientHeight: Number(document.documentElement?.clientHeight || 0),
          outerWidth: Number(window.outerWidth || 0),
          outerHeight: Number(window.outerHeight || 0),
          devicePixelRatio: Number(window.devicePixelRatio || 1),
          screenWidth: Number(window.screen?.width || 0),
          screenHeight: Number(window.screen?.height || 0),
          orientation: window.screen?.orientation?.type || "",
          orientationAngle: window.screen?.orientation?.angle ?? null,
          url: String(location.href || ""),
        }),
      }).catch(() => []),
    ]);
    const dom = rows?.[0]?.result || {};
    const comparison = compareResponsiveViewportEvidence({ width, height }, dom, dimensions);
    const requestedDpr = requested.deviceScaleFactor;
    const dprMatched = requestedDpr === undefined ? null : dom.devicePixelRatio === requestedDpr;
    const requestedOrientation = requested.screenOrientation;
    const orientationMatched = requestedOrientation ? dom.orientation === requestedOrientation.type.replace(/(Primary|Secondary)$/, "-$1").toLowerCase()
      && dom.orientationAngle === requestedOrientation.angle : null;
    evidence = { ...comparison, dom, layoutMetrics: dimensions, attempts: attempt + 1, dprMatched, orientationMatched,
      matched: comparison.matched && dprMatched !== false && orientationMatched !== false };
    if (evidence.matched) return evidence;
    // Chrome may settle layout on the next render tick after CDP acknowledges
    // DeviceMetricsOverride. Retry reads only; never resend a mutating command.
    if (attempt + 1 < attempts) await abortableSleep(90, taskAbortController?.signal);
  }
  if (failClosed) {
    throw codedError("viewport_effect_unverified", "Il runtime browser non ha applicato il viewport richiesto; nessuna baseline viene dichiarata.", evidence);
  }
  return evidence;
}

async function captureVisibleTabRateLimited(tabId, timeoutMs = LOCAL_CAPTURE_TIMEOUT_MS, deadlineAt = 0) {
  const record = await assertOwnedTab(tabId);
  const now = Date.now();
  const floorMs = 650;
  const waitMs = Math.max(0, floorMs - (now - lastVisibleCaptureAt));
  if (deadlineAt && waitMs >= screenshotTimeoutRemainingMs(deadlineAt, Math.max(250, waitMs + 1), "visible_capture_rate_limit")) {
    throw codedError("SCREENSHOT_TIMEOUT", "Tempo residuo insufficiente per il limite tecnico di captureVisibleTab.", { tabId, waitMs });
  }
  if (waitMs) await sleep(waitMs);
  const tabs = await chrome.tabs.query({ windowId: record.windowId, active: true }).catch(() => []);
  const previousActive = Number(tabs?.[0]?.id || 0);
  markAutomationInput(tabId, 2_500);
  if (previousActive !== Number(tabId)) await chrome.tabs.update(tabId, { active: true });
  let captureError = null;
  try {
    const dataUrl = await promiseWithTimeout(
      chrome.tabs.captureVisibleTab(record.windowId, { format: "png" }),
      deadlineAt ? screenshotTimeoutRemainingMs(deadlineAt, timeoutMs, "visible_capture") : timeoutMs,
      () => codedError("VISIBLE_CAPTURE_TIMEOUT", `captureVisibleTab oltre ${timeoutMs} ms.`, { tabId, timeoutMs })
    );
    lastVisibleCaptureAt = Date.now();
    const data = String(dataUrl || "").replace(/^data:image\/png;base64,/, "");
    if (!data) throw codedError("screenshot_visible_empty", "captureVisibleTab non ha restituito dati immagine.");
    return { data, via: "tabs.captureVisibleTab" };
  } catch (error) {
    captureError = error;
    throw error;
  } finally {
    // captureVisibleTab requires an active tab. Restore exactly the tab that was
    // active before the capture even when it is a user-owned tab; this avoids
    // a screenshot fallback stealing the operator's active-tab state.
    if (previousActive && previousActive !== Number(tabId)) {
      try {
        await chrome.tabs.update(previousActive, { active: true });
      } catch (restoreError) {
        if (!captureError) throw restoreError;
        await appendLog("screenshot.active_tab_restore_failed", { tabId, previousActive, captureError: serializeError(captureError), restoreError: serializeError(restoreError) }).catch(() => {});
      }
    }
  }
}

async function measureCapturedImage(base64Data, format = "png") {
  // CDP and captureVisibleTab produce the encoded bytes. Read PNG's IHDR so
  // measurement also works when a worker cannot allocate a second bitmap.
  if (format === "png" && typeof base64Data === "string" && base64Data.startsWith("iVBORw0KGgo")) {
    try {
      const prefix = Uint8Array.from(atob(base64Data.slice(0, 32)), c => c.charCodeAt(0));
      const header = new DataView(prefix.buffer);
      if (header.getUint32(8) === 13 && header.getUint32(12) === 0x49484452) {
        const width = header.getUint32(16), height = header.getUint32(20);
        if (width && height) return { width, height, verified: true };
      }
    } catch { /* Fall back to the browser's decoder. */ }
  }
  if (!base64Data || typeof createImageBitmap !== "function") return { width: null, height: null, verified: false };
  let bitmap = null;
  try {
    const response = await fetch("data:image/" + format + ";base64," + base64Data);
    const blob = await response.blob();
    bitmap = await promiseWithTimeout(
      createImageBitmap(blob),
      SCREENSHOT_MEASURE_TIMEOUT_MS,
      () => codedError("SCREENSHOT_MEASURE_TIMEOUT", "Decodifica dimensioni screenshot oltre il timeout tecnico locale.", { timeoutMs: SCREENSHOT_MEASURE_TIMEOUT_MS }),
    );
    return { width: Number(bitmap.width || 0) || null, height: Number(bitmap.height || 0) || null, verified: Boolean(bitmap.width && bitmap.height) };
  } catch {
    return { width: null, height: null, verified: false };
  } finally {
    bitmap?.close?.();
  }
}

async function capturedShotEvidence(shot, details = {}) {
  const actualFormat = ["jpeg", "webp"].includes(details.actualFormat) ? details.actualFormat : "png";
  const dimensions = await measureCapturedImage(shot?.data || "", actualFormat);
  return { shot, ...details, actualFormat, actualWidth: dimensions.width, actualHeight: dimensions.height, actualDimensionsVerified: dimensions.verified };
}

function isScreenshotProtocolCompatibilityError(error) {
  const code = Number(error?.code);
  const message = String(error?.message || error || "");
  return code === -32602 || /invalid parameters?|unknown parameters?|unexpected parameters?|unsupported (?:parameter|option)|cannot deserialize|failed to deserialize/i.test(message);
}

async function captureScreenshotWithFallback(tabId, candidates = [], options = {}) {
  // The agent pointer is drawn into the page, so it would be captured with it.
  // Perception screenshots and visual baselines compare pixels; an overlay this
  // suite drew itself would read as a real change on the page.
  await hideAgentCursor(tabId);
  const deadlineAt = Number(options.deadlineAt || (Date.now() + SCREENSHOT_CAPTURE_TIMEOUT_MS));
  let lastError = null;
  let attempts = 0;
  for (let index = 0; index < candidates.length; index += 1) {
    screenshotTimeoutRemainingMs(deadlineAt, SCREENSHOT_CDP_TIMEOUT_MS, "cdp_capture");
    attempts += 1;
    try {
      const shot = await screenshotCdp(tabId, "Page.captureScreenshot", candidates[index], deadlineAt);
      if (shot?.data) {
        const evidence = await capturedShotEvidence(shot, { downgradeLevel: index, params: candidates[index], via: "cdp", actualFormat: String(candidates[index]?.format || "png") });
        if (options.expectedViewport && !captureMatchesExactViewport(evidence, options.expectedViewport)) {
          lastError = codedError("screenshot_viewport_inexact", "CDP bitmap or CSS clip differs from requested viewport.", {
            expected: options.expectedViewport, actual: { width: evidence.actualWidth, height: evidence.actualHeight },
            via: evidence.via, params: evidence.params,
          });
          await appendLog("screenshot.exact_candidate_rejected", { tabId, level: index, error: serializeError(lastError) }).catch(() => {});
          continue;
        }
        return evidence;
      }
      lastError = codedError("screenshot_empty", "Chrome DevTools Protocol non ha restituito dati immagine.");
      const alternate = candidates.findIndex((candidate, candidateIndex) => candidateIndex > index && (candidate?.fromSurface === false) !== (candidates[index]?.fromSurface === false));
      if (alternate > index && deadlineAt - Date.now() >= 500) {
        await appendLog("screenshot.capture_source_fallback", { tabId, level: index, nextLevel: alternate, error: serializeError(lastError) }).catch(() => {});
        index = alternate - 1;
        continue;
      }
      await appendLog("screenshot.protocol_fast_fallback", { tabId, level: index, error: serializeError(lastError) }).catch(() => {});
      break;
    } catch (error) {
      lastError = error;
      if (index + 1 < candidates.length && deadlineAt - Date.now() >= 500) {
        await appendLog("screenshot.protocol_downgrade", { tabId, level: index,
          compatibilityError: isScreenshotProtocolCompatibilityError(error), nextLevel: index + 1,
          error: serializeError(error) }).catch(() => {});
        continue;
      }
      await appendLog("screenshot.protocol_fast_fallback", { tabId, level: index, error: serializeError(error) }).catch(() => {});
      break;
    }
  }
  if (options.expectedViewport) {
    throw codedError("screenshot_viewport_inexact", "No exact CDP bitmap matched the requested viewport.", {
      expected: options.expectedViewport, cdp: serializeError(lastError), attempts,
    });
  }
  try {
    const visibleTimeout = screenshotTimeoutRemainingMs(deadlineAt, SCREENSHOT_VISIBLE_TIMEOUT_MS, "visible_capture");
    const shot = await captureVisibleTabRateLimited(tabId, visibleTimeout, deadlineAt);
    return capturedShotEvidence(shot, { downgradeLevel: attempts, params: {}, via: shot.via, actualFormat: "png" });
  } catch (fallbackError) {
    throw codedError("screenshot_failed", "Screenshot non disponibile né via CDP né via captureVisibleTab.", {
      cdp: serializeError(lastError),
      fallback: serializeError(fallbackError),
    });
  }
}

async function captureScreenshot(tabId, fullPage = false, lazyLoad = false, options = {}) {
  await assertOwnedTab(tabId);
  const deadlineAt = Number(options.deadlineAt || (Date.now() + SCREENSHOT_CAPTURE_TIMEOUT_MS));
  let scroll = null;
  if (fullPage && lazyLoad) {
    const scrollDeadlineAt = Math.min(deadlineAt - 2_500, Date.now() + SCREENSHOT_SCROLL_TIMEOUT_MS);
    if (scrollDeadlineAt - Date.now() >= 250) scroll = await progressiveScroll(tabId, { restore: true, maxSteps: 30, pauseMs: 160, deadlineAt: scrollDeadlineAt, visualStrict: options.visualStrict === true });
    else scroll = { skipped: true, timeoutLimited: true, restored: true, strategy: "screenshot_timeout" };
  }
  // Screenshot fast path needs an attached CDP session, not the full
  // Runtime/Network/Log observability stack initialized by attachDebugger().
  await attachDebuggerIfNeeded(tabId, screenshotTimeoutRemainingMs(deadlineAt, SCREENSHOT_ATTACH_TIMEOUT_MS, "cdp_attach"));
  const metrics = await pageDimensions(tabId, { screenshotDeadlineAt: deadlineAt, visualStrict: options.visualStrict === true, allowDomFallback: options.visualStrict !== true && options.exactViewport !== true && !options.expectedViewport && !options.region });
  const requestedWidth = Math.max(1, Math.ceil(fullPage ? metrics.contentWidth : metrics.viewportWidth));
  const requestedHeight = Math.max(1, Math.ceil(fullPage ? metrics.contentHeight : metrics.viewportHeight));
  const maxPixels = Math.max(1_000_000, Math.min(SCREENSHOT_MAX_PIXELS, Number(options.maxPixels || options.max_pixels || SCREENSHOT_MAX_PIXELS)));
  const plannedWidth = Math.min(SCREENSHOT_MAX_DIMENSION, requestedWidth);
  const maxHeightByPixels = Math.max(1, Math.floor(maxPixels / Math.max(1, plannedWidth)));
  const plannedHeight = Math.min(SCREENSHOT_MAX_DIMENSION, requestedHeight, maxHeightByPixels);
  const requestedFormat = String(options.format || "auto").toLowerCase();
  const pixels = plannedWidth * plannedHeight;
  const format = requestedFormat === "jpeg" || requestedFormat === "jpg"
    ? "jpeg"
    : ["png", "webp"].includes(requestedFormat)
      ? requestedFormat
      : (pixels >= SCREENSHOT_LARGE_PIXEL_THRESHOLD ? "jpeg" : "png");
  const quality = Math.round(Math.max(0, Math.min(100, Number(options.quality ?? 82))));
  if (format === "jpeg" && !Number.isFinite(quality)) throw codedError("screenshot_quality_invalid", "JPEG quality must be a number from 0 to 100.");
  // An explicit region is the reference "zoom": photograph this rectangle,
  // optionally magnified, instead of the whole viewport. It wins over the
  // full-page and perception clips because the caller named it.
  const requestedRegion = options.region && Number.isFinite(Number(options.region.width)) && Number.isFinite(Number(options.region.height))
    ? {
        x: Math.max(0, Number(options.region.x || 0)),
        y: Math.max(0, Number(options.region.y || 0)),
        width: Math.max(1, Number(options.region.width)),
        height: Math.max(1, Number(options.region.height)),
        scale: Math.max(0.1, Math.min(4, Number(options.scale || 1))),
      }
    : null;
  const base = { format, fromSurface: true, captureBeyondViewport: Boolean(fullPage) };
  if (format === "jpeg") base.quality = quality;
  const perception = Boolean(options.perception);
  const exactViewport = Boolean(options.exactViewport || options.exact_viewport);
  const scale = perception ? Math.min(1, PERCEPTION_MAX_DIMENSION / Math.max(plannedWidth, plannedHeight), Math.sqrt(maxPixels / Math.max(1, plannedWidth * plannedHeight))) : 1;
  if (requestedRegion) base.clip = requestedRegion;
  else if (fullPage) base.clip = { x: 0, y: 0, width: plannedWidth, height: plannedHeight, scale };
  else if (perception) base.clip = { x: Number(metrics.pageX || 0), y: Number(metrics.pageY || 0), width: plannedWidth, height: plannedHeight, scale };
  else if (exactViewport) base.clip = chooseStrictViewportClip(metrics, options.expectedViewport || options.expected_viewport || null);
  // Built by lib/screenshot-candidates.js so the chain and the test that
  // guards it cannot drift. The property that matters is that the chain ends
  // with a renderer capture: a tab created with active:false has no compositor
  // surface, and every surface variant photographs nothing at all.
  const captureTab = await chrome.tabs.get(Number(tabId)).catch(() => null);
  const preferRenderer = !exactViewport && captureTab?.active === false;
  const compatible = buildScreenshotCandidates({
    format,
    quality,
    fullPage: Boolean(fullPage),
    clip: requestedRegion || (fullPage ? { x: 0, y: 0, width: plannedWidth, height: plannedHeight, scale } : (perception ? { x: Number(metrics.pageX || 0), y: Number(metrics.pageY || 0), width: plannedWidth, height: plannedHeight, scale } : (exactViewport ? chooseStrictViewportClip(metrics, options.expectedViewport || options.expected_viewport || null) : null))),
    preferRenderer,
  });
  const captured = await captureScreenshotWithFallback(tabId, compatible, {
    deadlineAt,
    expectedViewport: exactViewport ? (options.expectedViewport || { width: Math.ceil(metrics.viewportWidth), height: Math.ceil(metrics.viewportHeight) }) : null,
  });
  const actualFormat = captured.actualFormat;
  if (requestedFormat === "webp" && actualFormat !== "webp") {
    throw codedError("screenshot_webp_unavailable", "Chrome did not produce the requested WebP screenshot.");
  }
  const capturedCssX = Number(captured.params?.clip?.x ?? metrics.pageX ?? 0);
  const capturedCssY = Number(captured.params?.clip?.y ?? metrics.pageY ?? 0);
  const capturedCssWidth = Number(captured.params?.clip?.width || metrics.viewportWidth || plannedWidth);
  const capturedCssHeight = Number(captured.params?.clip?.height || metrics.viewportHeight || plannedHeight);
  const capturedScale = Number(captured.params?.clip?.scale || 1);
  const bitmapCoversRequestedClip = captured.actualDimensionsVerified
    && (Number(captured.actualWidth || 0) >= Math.max(1, Math.floor(capturedCssWidth * capturedScale))
      && Number(captured.actualHeight || 0) >= Math.max(1, Math.floor(capturedCssHeight * capturedScale)));
  const fullPageComplete = !fullPage || (captured.via === "cdp" && Boolean(captured.params?.clip)
    && capturedCssWidth >= requestedWidth && capturedCssHeight >= requestedHeight && bitmapCoversRequestedClip);
  const regionComplete = !requestedRegion || (captured.via === "cdp" && Boolean(captured.params?.clip)
    && Math.abs(capturedCssX - requestedRegion.x) < 0.01 && Math.abs(capturedCssY - requestedRegion.y) < 0.01
    && Math.abs(capturedScale - requestedRegion.scale) < 0.01
    && capturedCssWidth >= requestedRegion.width && capturedCssHeight >= requestedRegion.height && bitmapCoversRequestedClip);
  if (requestedRegion && !regionComplete) throw codedError("screenshot_region_incomplete", "Il fallback screenshot non ha rispettato il crop richiesto; acquisizione rifiutata per evitare coordinate errate.");
  const expectedViewport = options.expectedViewport || options.expected_viewport || null;
  if (exactViewport) {
    const expectedWidth = Math.round(Number(expectedViewport?.width || metrics.viewportWidth || 0));
    const expectedHeight = Math.round(Number(expectedViewport?.height || metrics.viewportHeight || 0));
    const actualWidth = Math.round(Number(captured.actualWidth || 0));
    const actualHeight = Math.round(Number(captured.actualHeight || 0));
    const exactClip = captured.via === "cdp" && Boolean(captured.params?.clip)
      && Math.abs(Number(captured.params.clip.width || 0) - expectedWidth) <= 1
      && Math.abs(Number(captured.params.clip.height || 0) - expectedHeight) <= 1;
    const exactBitmap = Boolean(captured.actualDimensionsVerified) && Math.abs(actualWidth - expectedWidth) <= 1 && Math.abs(actualHeight - expectedHeight) <= 1;
    if (!exactClip || !exactBitmap) {
      throw codedError("screenshot_viewport_inexact", "La cattura non corrisponde esattamente al viewport richiesto; il risultato degradato viene rifiutato.", {
        expected: { width: expectedWidth, height: expectedHeight }, actual: { width: actualWidth, height: actualHeight },
        via: captured.via, downgradeLevel: captured.downgradeLevel, params: captured.params || {}, dimensionsVerified: Boolean(captured.actualDimensionsVerified),
      });
    }
  }
  const width = Number(captured.actualWidth || 0) || Math.ceil(capturedCssWidth);
  const height = Number(captured.actualHeight || 0) || Math.ceil(capturedCssHeight);
  return {
    tabId,
    dataUrl: `data:image/${actualFormat};base64,${captured.shot.data}`,
    mimeType: "image/" + actualFormat,
    format: actualFormat,
    quality: actualFormat === "jpeg" ? quality : null,
    width,
    height,
    requestedWidth,
    requestedHeight,
    capturedCssX,
    capturedCssY,
    capturedCssWidth,
    capturedCssHeight,
    capturedScrollX: Number(metrics.pageX || 0),
    capturedScrollY: Number(metrics.pageY || 0),
    capturedViewportWidth: Number(metrics.viewportWidth || 0),
    capturedViewportHeight: Number(metrics.viewportHeight || 0),
    bitmapCoversRequestedClip,
    actualDimensionsVerified: Boolean(captured.actualDimensionsVerified),
    fullPageRequested: Boolean(fullPage),
    fullPageComplete,
    regionRequested: Boolean(requestedRegion),
    regionComplete,
    truncatedForSafety: Boolean(fullPage && !fullPageComplete),
    maxPixels,
    scroll,
    background: true,
    focusChanged: false,
    protocolVersion: debuggerProtocolByTab.get(Number(tabId)) || DEBUGGER_PROTOCOL_CANDIDATES[0],
    captureMode: captured.via === "tabs.captureVisibleTab" ? "tabs_capture_fallback" : (captured.downgradeLevel === 0 ? "cdp_native" : "cdp_compatible_downgrade"),
    downgradeLevel: captured.downgradeLevel,
    dimensionsSource: captured.actualDimensionsVerified ? "decoded_image_bitmap" : `${metrics.source}_estimated`,
  };
}

async function captureElementScreenshot(tabId, boundingBox, options = {}) {
  await assertOwnedTab(tabId);
  const deadlineAt = Number(options.deadlineAt || (Date.now() + SCREENSHOT_CAPTURE_TIMEOUT_MS));
  const box = boundingBox || {};
  const x = Number(box.pageX ?? box.x);
  const y = Number(box.pageY ?? box.y);
  const width = Number(box.width);
  const height = Number(box.height);
  if (![x, y, width, height].every(Number.isFinite) || width <= 0 || height <= 0) {
    throw codedError("element_box_invalid", "Bounding box dell’elemento non valida.");
  }
  await attachDebuggerIfNeeded(tabId, screenshotTimeoutRemainingMs(deadlineAt, SCREENSHOT_ATTACH_TIMEOUT_MS, "cdp_attach"));
  const clip = { x, y, width, height, scale: 1 };
  const captureTab = await chrome.tabs.get(Number(tabId)).catch(() => null);
  const captured = await captureScreenshotWithFallback(tabId, buildScreenshotCandidates({
    format: "png",
    fullPage: true,
    clip,
    preferRenderer: captureTab?.active === false,
  }), { deadlineAt });
  const actualFormat = captured.actualFormat === "jpeg" ? "jpeg" : "png";
  const elementComplete = captured.via === "cdp" && Boolean(captured.params?.clip)
    && (!captured.actualDimensionsVerified || (Number(captured.actualWidth || 0) >= Math.ceil(width) && Number(captured.actualHeight || 0) >= Math.ceil(height)));
  if (!elementComplete) throw codedError("element_screenshot_incomplete", "Il fallback screenshot non ha rispettato il bounding box dell’elemento; risultato rifiutato.");
  return {
    tabId,
    dataUrl: `data:image/${actualFormat};base64,${captured.shot.data}`,
    mimeType: actualFormat === "jpeg" ? "image/jpeg" : "image/png",
    format: actualFormat,
    width: Number(captured.actualWidth || 0) || Math.ceil(elementComplete ? width : 0) || null,
    height: Number(captured.actualHeight || 0) || Math.ceil(elementComplete ? height : 0) || null,
    requestedWidth: Math.ceil(width),
    requestedHeight: Math.ceil(height),
    capturedCssX: Number(captured.params?.clip?.x || 0),
    capturedCssY: Number(captured.params?.clip?.y || 0),
    capturedCssWidth: Number(captured.params?.clip?.width || captured.actualWidth || width),
    capturedCssHeight: Number(captured.params?.clip?.height || captured.actualHeight || height),
    elementComplete,
    actualDimensionsVerified: Boolean(captured.actualDimensionsVerified),
    background: true,
    focusChanged: false,
    protocolVersion: debuggerProtocolByTab.get(Number(tabId)) || DEBUGGER_PROTOCOL_CANDIDATES[0],
    captureMode: captured.via === "tabs.captureVisibleTab" ? "tabs_capture_fallback" : (captured.downgradeLevel === 0 ? "cdp_native" : "cdp_compatible_downgrade"),
    downgradeLevel: captured.downgradeLevel,
  };
}

async function sha256Text(value) {
  const bytes = new TextEncoder().encode(String(value || ""));
  const digest = await crypto.subtle.digest("SHA-256", bytes);
  return [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, "0")).join("");
}

async function getBaselines() {
  const stored = await chrome.storage.local.get(STORAGE_KEYS.BASELINES);
  const value = stored?.[STORAGE_KEYS.BASELINES];
  return value && typeof value === "object" && !Array.isArray(value) ? value : {};
}


async function getTaskNeutralityState() {
  const stored = await chrome.storage.local.get(STORAGE_KEYS.TASK_NEUTRALITY).catch(() => ({}));
  const value = stored?.[STORAGE_KEYS.TASK_NEUTRALITY];
  return value && typeof value === "object" && !Array.isArray(value)
    ? { version: String(value.version || BROWSER_NEUTRALITY_VERSION), tabs: value.tabs && typeof value.tabs === "object" ? value.tabs : {} }
    : { version: BROWSER_NEUTRALITY_VERSION, tabs: {} };
}

async function saveTaskNeutralityState(state = {}) {
  const tabs = state?.tabs && typeof state.tabs === "object" ? state.tabs : {};
  if (!Object.keys(tabs).length) {
    await chrome.storage.local.remove(STORAGE_KEYS.TASK_NEUTRALITY).catch(() => {});
    return;
  }
  await chrome.storage.local.set({
    [STORAGE_KEYS.TASK_NEUTRALITY]: { version: BROWSER_NEUTRALITY_VERSION, tabs, updatedAt: Date.now() },
  });
}

async function captureUserAgentBaseline(tabId) {
  const probe = await cdp(tabId, "Runtime.evaluate", {
    expression: "({userAgent:navigator.userAgent,acceptLanguage:navigator.language,platform:navigator.platform})",
    returnByValue: true,
  }).catch(() => null);
  const value = probe?.result?.value || {};
  return {
    userAgent: String(value.userAgent || ""),
    acceptLanguage: String(value.acceptLanguage || ""),
    platform: String(value.platform || ""),
  };
}

async function markTaskBrowserMutation(tabId, command) {
  const key = emulationMutationKey(command);
  if (!key) return { tracked: false, command };
  const id = Number(tabId || 0);
  if (!id) return { tracked: false, command };
  const state = await getTaskNeutralityState();
  const current = state.tabs[String(id)] && typeof state.tabs[String(id)] === "object" ? state.tabs[String(id)] : {};
  let baseline = null;
  if (key === "user_agent" && !current?.user_agent?.baseline) baseline = await captureUserAgentBaseline(id);
  state.tabs[String(id)] = mergeNeutralityLedger(current, { key, at: Date.now(), baseline });
  await saveTaskNeutralityState(state);
  return { tracked: true, tabId: id, key };
}

async function neutralizeTaskBrowserState(tabId) {
  const id = Number(tabId || 0);
  if (!id) return { ok: true, reset: 0, tabId: id };
  const state = await getTaskNeutralityState();
  const ledger = state.tabs[String(id)] || {};
  if (!neutralityLedgerPending(ledger)) return { ok: true, reset: 0, tabId: id };
  const tab = await chrome.tabs.get(id).catch(() => null);
  if (!tab) {
    delete state.tabs[String(id)];
    await saveTaskNeutralityState(state);
    return { ok: true, reset: 0, tabId: id, tabMissing: true };
  }
  await attachDebuggerIfNeeded(id);
  const failures = [];
  let reset = 0;
  for (const row of neutralizationCommandsForLedger(ledger)) {
    try {
      await cdp(id, row.method, row.params || {});
      reset += 1;
    } catch (error) {
      // Older workers recorded the override before Chromium rejected it.
      if (["locale", "timezone"].includes(row.key) && error?.code === "CDP_COMMAND_FAILED"
        && /^(Locale|Timezone) override is only available to trusted clients$/.test(chromiumErrorMessage(error.message))) continue;
      failures.push({ key: row.key, method: row.method, error: serializeError(error) });
    }
  }
  if (failures.length) {
    await saveTaskNeutralityState(state);
    throw codedError("BROWSER_NEUTRALITY_RESET_FAILED", "Ripristino stato browser RpSuite incompleto.", { tabId: id, failures });
  }
  delete state.tabs[String(id)];
  await saveTaskNeutralityState(state);
  return { ok: true, reset, tabId: id };
}

async function reconcilePendingBrowserNeutrality() {
  const state = await getTaskNeutralityState();
  const tabIds = Object.keys(state.tabs || {}).map(Number).filter(Boolean);
  const results = [];
  for (const tabId of tabIds) {
    try { results.push(await neutralizeTaskBrowserState(tabId)); }
    catch (error) {
      results.push({ ok: false, tabId, error: serializeError(error) });
      await appendLog("browser.neutrality_reconcile_pending", { tabId, error: serializeError(error) }).catch(() => {});
    }
  }
  return { ok: results.every((row) => row.ok !== false), pending: results.filter((row) => row.ok === false).length, results };
}

const RENDER_MEDIA_FEATURES = {
  color_scheme: ["prefers-color-scheme", ["light", "dark", "no-preference"]],
  reduced_motion: ["prefers-reduced-motion", ["reduce", "no-preference"]],
  forced_colors: ["forced-colors", ["active", "none"]],
  contrast: ["prefers-contrast", ["more", "less", "custom", "no-preference"]],
};
const VISION_DEFICIENCIES = new Set([
  "none", "blurredVision", "reducedContrast", "achromatopsia", "deuteranopia", "protanopia", "tritanopia",
]);

function chromiumErrorMessage(value) {
  try { return JSON.parse(String(value))?.message ?? ""; }
  catch { return String(value || ""); }
}

async function applyRenderEnvironment(tabId, value) {
  if ([value.locale, value.timezone, value.timezone_id].some(option => option !== undefined)) {
    throw codedError("emulation_internationalization_unavailable", "Chromium reserves locale and time zone overrides for trusted DevTools clients.", { preDispatch: true, executed: false });
  }
  const { media, cpu_rate: rate, vision } = value;
  const features = [];
  let setMedia = media !== undefined;
  if (setMedia && !["", "screen", "print"].includes(media)) {
    throw codedError("emulation_media_invalid", "Media must be screen, print or an empty string to reset.");
  }
  for (const [parameter, [name, supported]] of Object.entries(RENDER_MEDIA_FEATURES)) {
    if (value[parameter] === undefined) continue;
    const requested = value[parameter];
    if (!supported.includes(requested)) throw codedError("emulation_feature_invalid", "Invalid media feature.", { parameter });
    setMedia = true;
    if (parameter !== "color_scheme" || requested !== "no-preference") features.push({ name, value: requested });
  }
  if (vision !== undefined && !VISION_DEFICIENCIES.has(vision)) {
    throw codedError("emulation_vision_invalid", "Unsupported Chrome vision deficiency.");
  }
  if (rate !== undefined && (!Number.isFinite(rate) || rate < 1 || rate > 20)) {
    throw codedError("emulation_cpu_rate_invalid", "CPU throttle must be a number from 1 to 20.");
  }
  if (!setMedia && vision === undefined && rate === undefined) {
    throw codedError("emulation_environment_empty", "Specify at least one environment override.");
  }

  const result = {};
  if (setMedia) {
    await markTaskBrowserMutation(tabId, "media");
    await cdp(tabId, "Emulation.setEmulatedMedia", { media: media || "", features });
    const queries = features.map(({ name, value }) => "(" + name + ": " + value + ")");
    if (media) queries.unshift(media);
    const results = queries.length ? await chrome.scripting.executeScript({
      target: { tabId },
      func: requested => requested.map(query => matchMedia(query).matches),
      args: [queries],
    }).catch(() => null) : null;
    const actual = results?.[0]?.result;
    const verified = Array.isArray(actual) && actual.length === queries.length ? actual.every(Boolean) : null;
    result.media = { media: media || "", features, queries, matches: actual ?? null, verified };
  }
  if (vision !== undefined) {
    await markTaskBrowserMutation(tabId, "vision");
    await cdp(tabId, "Emulation.setEmulatedVisionDeficiency", { type: vision });
    result.vision = { type: vision, acknowledged: true };
  }
  if (rate !== undefined) {
    await markTaskBrowserMutation(tabId, "cpu");
    await cdp(tabId, "Emulation.setCPUThrottlingRate", { rate });
    result.cpu = { rate, acknowledged: true };
  }
  return { command: "render_environment", applied: true, overrides: result, effectVerified: vision === undefined && rate === undefined ? result.media?.verified ?? null : null };
}

async function applyEmulation(tabId, command, value) {
  await assertOwnedTab(tabId);
  if (command === "locale" || command === "timezone") {
    throw codedError("emulation_internationalization_unavailable", "Chromium reserves locale and time zone overrides for trusted DevTools clients.", { preDispatch: true, executed: false });
  }
  await attachDebugger(tabId);
  if (command === "render_environment") return applyRenderEnvironment(tabId, value || {});
  if (command === "inspect_pseudo_state") {
    const allowed = new Set(["hover", "active", "focus", "focus-visible", "focus-within"]);
    const requested = Array.isArray(value?.pseudoStates) ? value.pseudoStates : [];
    if (!requested.length || requested.length > allowed.size || requested.some(state => !allowed.has(state))) {
      throw codedError("pseudo_state_invalid", "Choose supported transient pseudo-classes for the inspected node.");
    }
    const pseudoStates = [...new Set(requested)];
    return inspectLiveDomNode(tabId, { ...value, view: "matched" }, pseudoStates);
  }
  await markTaskBrowserMutation(tabId, command);
  switch (command) {
    case "geolocation":
      await cdp(tabId, "Emulation.setGeolocationOverride", value || {}); break;
    case "user_agent":
      await cdp(tabId, "Emulation.setUserAgentOverride", { userAgent: String(value || "") }); break;
    case "viewport":
    case "device": {
      const v = value || {};
      const requested = {
        width: Number(v.width || 1280), height: Number(v.height || 720),
        deviceScaleFactor: Number(v.deviceScaleFactor || v.device_scale_factor || 1), mobile: Boolean(v.mobile),
      };
      const screenOrientation = normalizeScreenOrientation(v.screenOrientation ?? v.screen_orientation);
      if (screenOrientation) requested.screenOrientation = screenOrientation;
      await cdp(tabId, "Emulation.setDeviceMetricsOverride", requested);
      const evidence = await verifiedViewportEvidence(tabId, requested, { failClosed: true, settleRetries: 3 });
      return { command, applied: true, value: requested, viewport: evidence, effectVerified: true };
    }
    case "media": {
      const v = value || {};
      const features = [];
      if (v.colorScheme || v.color_scheme) features.push({ name: "prefers-color-scheme", value: v.colorScheme || v.color_scheme });
      if (v.reducedMotion || v.reduced_motion) features.push({ name: "prefers-reduced-motion", value: v.reducedMotion || v.reduced_motion });
      await cdp(tabId, "Emulation.setEmulatedMedia", { media: v.media || "", features });
      break;
    }
    case "offline":
      await cdp(tabId, "Network.enable", {});
      await cdp(tabId, "Network.emulateNetworkConditions", { offline: Boolean(value), latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
      break;
    case "headers":
      await cdp(tabId, "Network.enable", {});
      await cdp(tabId, "Network.setExtraHTTPHeaders", { headers: value || {} });
      break;
    case "cpu":
      await cdp(tabId, "Emulation.setCPUThrottlingRate", { rate: Math.max(1, Number(value || 1)) });
      break;
    case "network": {
      const v = value || {};
      await cdp(tabId, "Network.enable", {});
      await cdp(tabId, "Network.emulateNetworkConditions", {
        offline: Boolean(v.offline), latency: Number(v.latency || 0),
        downloadThroughput: Number(v.downloadThroughput ?? v.download_throughput ?? -1),
        uploadThroughput: Number(v.uploadThroughput ?? v.upload_throughput ?? -1),
        connectionType: v.connectionType || v.connection_type || undefined,
      });
      break;
    }
    default:
      throw codedError("emulation_command_invalid", `Comando di emulazione non riconosciuto: ${command}`);
  }
  return { command, applied: true, value };
}

// Inventory metadata is separate from permission to read resource bodies.
const BROWSER_RESOURCE_CONTENT_TYPES = new Set(["Image", "Font", "Media"]);
const BROWSER_RESOURCE_BYTES = 6 * 1024 * 1024;
const BROWSER_RESOURCE_INLINE_BYTES = 32 * 1024;

async function observeBrowserResources(tabId, step) {
  const { origin } = await currentTabOrigin(tabId);
  const identity = await currentCdpDocumentIdentity(tabId);
  const resourceId = String(step.resourceId || "");
  if (resourceId && !/^[a-f0-9]{64}$/.test(resourceId)) {
    throw codedError("browser_resource_id_invalid", "Use an identifier from the current resource inventory.");
  }
  await attachDebuggerIfNeeded(tabId);
  const send = (method, params) => debuggerCommandWithTimeout(tabId, method, params, 8000, "browser_resource_read_timeout");
  const { frameTree } = await send("Page.getResourceTree", {});
  const trees = [frameTree];
  const identifiers = new Set();
  const resources = [];
  let chosen = null;
  let truncated = false;
  let framesInspected = 0;
  let resourcesInspected = 0;
  while (trees.length && !chosen) {
    if (++framesInspected > 64) {
      truncated = true;
      break;
    }
    const tree = trees.shift();
    const frame = tree?.frame;
    if (!frame?.id || originBindingDecision({ currentUrl: frame.url, requiredUrl: origin, owned: true }).action !== "reuse_owned_tab") continue;
    trees.push(...(tree.childFrames || []));
    for (const resource of tree.resources || []) {
      if (++resourcesInspected > 5000) {
        truncated = true;
        break;
      }
      if (resource.failed || resource.canceled) continue;
      const stylesheet = resource.type === "Stylesheet" && /^text\/css(?:\s*;|$)/i.test(String(resource.mimeType || ""));
      if (!stylesheet && !BROWSER_RESOURCE_CONTENT_TYPES.has(resource.type)) continue;
      if (originBindingDecision({ currentUrl: resource.url, requiredUrl: origin, owned: true }).action !== "reuse_owned_tab") continue;
      const url = new URL(resource.url);
      if (!["http:", "https:"].includes(url.protocol)) continue;
      const id = await sha256Text(JSON.stringify([identity.documentKey, frame.id, resource.type, url.href]));
      if (identifiers.has(id)) continue;
      identifiers.add(id);
      const item = { id, type: resource.type, path: url.pathname.slice(0, 500), mime: stylesheet ? "text/css" : resource.mimeType,
        ...(stylesheet ? { metadataOnly: true } : {}),
        bytes: Number.isFinite(resource.contentSize) ? resource.contentSize : null };
      if (resourceId === id) {
        chosen = { item, url: resource.url, frameId: frame.id };
        break;
      }
      if (!resourceId && resources.length < 100) resources.push(item);
      else if (!resourceId) {
        truncated = true;
        break;
      }
    }
    if (truncated) break;
  }
  let extracted = null;
  if (resourceId) {
    if (!chosen) throw codedError("browser_resource_missing", "The identified resource is no longer present in the authorized document.");
    if (!BROWSER_RESOURCE_CONTENT_TYPES.has(chosen.item.type)) {
      throw codedError("browser_resource_metadata_only", "This resource supports inventory metadata only. Select an Image, Font or Media ID to read content.");
    }
    if (chosen.item.bytes !== null && chosen.item.bytes > BROWSER_RESOURCE_BYTES) {
      throw codedError("browser_resource_too_large", "Resource exceeds the 6 MiB evidence limit.");
    }
    const result = await send("Page.getResourceContent", { frameId: chosen.frameId, url: chosen.url });
    const data = String(result.content || "");
    if (data.length > 4 * Math.ceil(BROWSER_RESOURCE_BYTES / 3)) {
      throw codedError("browser_resource_too_large", "Resource exceeds the 6 MiB evidence limit.");
    }
    const bytes = result.base64Encoded ? Uint8Array.from(atob(data), c => c.charCodeAt(0)) : new TextEncoder().encode(data);
    if (bytes.byteLength > BROWSER_RESOURCE_BYTES) throw codedError("browser_resource_too_large", "Resource exceeds the 6 MiB evidence limit.");
    const includeBytes = step.includeBytes === true && bytes.byteLength <= BROWSER_RESOURCE_INLINE_BYTES;
    extracted = { ...chosen.item, bytes: bytes.byteLength, sha256: await evidenceDigest(bytes), contentIncluded: includeBytes,
      ...(includeBytes ? { encoding: "base64", data: evidenceBase64(bytes) } : {}) };
  }
  const current = await currentCdpDocumentIdentity(tabId);
  if (identity.documentKey !== current.documentKey || (await currentTabOrigin(tabId)).origin !== origin) {
    throw codedError("browser_resource_document_changed", "The controlled document changed during resource observation.");
  }
  return extracted ? { tabId, origin, resource: extracted } : { tabId, origin, resources, truncated };
}

async function observeHeapUsage(tabId, sampleMs = 1000) {
  if (!Number.isInteger(sampleMs) || sampleMs < 250 || sampleMs > 3000) {
    throw codedError("heap_sample_invalid", "Choose a memory sample between 250 and 3000 ms.");
  }
  const identity = await currentCdpDocumentIdentity(tabId);
  if (!identity.loaderId) throw codedError("heap_document_unverified", "The controlled document has no verified loader.");
  await cdp(tabId, "Performance.enable", {});
  const samples = [];
  const started = performance.now();
  for (let index = 0; index < 5; index++) {
    if (index > 0) await abortableSleep(Math.max(0, started + (sampleMs * index / 4) - performance.now()));
    const { metrics } = await cdp(tabId, "Performance.getMetrics", {});
    const counters = readHeapUsage(metrics);
    const elapsedMs = Math.round(performance.now() - started);
    if ((await currentCdpDocumentIdentity(tabId)).documentKey !== identity.documentKey) {
      throw codedError("heap_sample_interrupted", "The controlled document changed during memory sampling.");
    }
    if (counters.jsUsedBytes === null || counters.jsTotalBytes === null) {
      throw codedError("heap_sample_unavailable", "The browser did not provide V8 heap usage counters.");
    }
    samples.push({ elapsedMs, ...counters });
  }
  return {
    tabId, provider: "chrome_cdp_performance", scope: "target_v8_and_renderer", sampleMs,
    samples, summary: summarizeHeapUsage(samples),
    sharedExecutionContextsPossible: true, retainerPathsAvailable: false,
  };
}

const PERFORMANCE_COUNT_METRICS = ["Documents", "Frames", "JSEventListeners", "Nodes", "LayoutCount", "RecalcStyleCount"];
const PERFORMANCE_DURATION_METRICS = ["LayoutDuration", "RecalcStyleDuration", "ScriptDuration", "TaskDuration"];
const PERFORMANCE_HEAP_METRICS = ["JSHeapUsedSize", "JSHeapTotalSize"];

async function observePerformanceRuntime(tabId, sampleMs = 600) {
  if (!Number.isInteger(sampleMs) || sampleMs < 250 || sampleMs > 3000) {
    throw codedError("performance_sample_invalid", "Choose a runtime sample between 250 and 3000 ms.");
  }
  const identity = await currentCdpDocumentIdentity(tabId);
  const readMetrics = async () => {
    const { metrics } = await cdp(tabId, "Performance.getMetrics", {});
    return new Map((metrics || []).filter(row => Number.isFinite(row.value)).map(row => [row.name, row.value]));
  };
  await cdp(tabId, "Performance.enable", {});
  const before = await readMetrics();
  const rows = await chrome.scripting.executeScript({
    target: { tabId, frameIds: [0] }, world: "ISOLATED",
    func: async duration => {
      const supported = PerformanceObserver.supportedEntryTypes.includes("longtask");
      const collected = [];
      const start = performance.now();
      let dropped = 0;
      const collect = entries => {
        for (const entry of entries) {
          if (entry.startTime < start) continue;
          if (collected.length < 128) collected.push({ startMs: entry.startTime - start, durationMs: entry.duration });
          else dropped++;
        }
      };
      const observer = supported ? new PerformanceObserver(list => collect(list.getEntries())) : null;
      observer?.observe({ type: "longtask" });
      try {
        await new Promise(resolve => setTimeout(resolve, duration));
        collect(observer?.takeRecords() || []);
      } finally {
        observer?.disconnect();
      }
      const navigation = performance.getEntriesByType("navigation")[0];
      return {
        elapsedMs: performance.now() - start,
        navigation: navigation ? { type: navigation.type, responseStartMs: navigation.responseStart,
          domInteractiveMs: navigation.domInteractive, domContentLoadedMs: navigation.domContentLoadedEventEnd,
          loadMs: navigation.loadEventEnd, transferBytes: navigation.transferSize } : null,
        paint: Object.fromEntries(performance.getEntriesByType("paint").slice(0, 8).map(entry => [entry.name, entry.startTime])),
        mainThread: { supported, tasks: collected, dropped, totalDurationMs: collected.reduce((sum, task) => sum + task.durationMs, 0) },
      };
    },
    args: [sampleMs],
  });
  const after = await readMetrics();
  if ((await currentCdpDocumentIdentity(tabId)).documentKey !== identity.documentKey || !rows?.[0]?.result) {
    throw codedError("performance_sample_interrupted", "The controlled document changed or the runtime sample failed.");
  }
  const observed = (names, scale = 1) => Object.fromEntries(names.map(name => [
    name, after.has(name) ? Math.round(after.get(name) * scale) : null,
  ]));
  const durationDeltasMs = Object.fromEntries(PERFORMANCE_DURATION_METRICS.map(name => [
    name, before.has(name) && after.has(name) && after.get(name) >= before.get(name)
      ? Math.round((after.get(name) - before.get(name)) * 1000) : null,
  ]));
  return { tabId, provider: "chrome_cdp_and_performance_observer", sampleMs, ...rows[0].result,
    counters: observed(PERFORMANCE_COUNT_METRICS), heapBytes: observed(PERFORMANCE_HEAP_METRICS), durationDeltasMs };
}

async function reloadOrStopOwnedTab(tabId, { action = "reload", ignoreCache = false } = {}) {
  if (!["reload", "stop"].includes(action) || (action === "stop" && ignoreCache)) {
    throw codedError("browser_reload_options_invalid", "Choose reload with optional cache bypass, or stop.", { preDispatch: true, executed: false });
  }
  const initial = await chrome.tabs.get(tabId);
  if (action === "stop") {
    if (initial.status === "complete" && !initial.pendingUrl) {
      return { tabId, action, alreadySettled: true, applicationAccepted: true, verificationStrength: "tab_load_state" };
    }
    await cdp(tabId, "Page.stopLoading", {});
    await waitForTab(tabId, "complete", 10000);
    const after = await chrome.tabs.get(tabId);
    return { tabId, action, stopped: after.status === "complete" && !after.pendingUrl,
      applicationAccepted: after.status === "complete" && !after.pendingUrl, verificationStrength: "tab_load_state" };
  }

  const before = await currentCdpDocumentIdentity(tabId);
  if (!before.loaderId || !/^https?:/i.test(before.url) || initial.pendingUrl) {
    throw codedError("browser_reload_document_unavailable", "Wait for an unambiguous active document before reloading.", { preDispatch: true, executed: false });
  }
  await cdp(tabId, "Page.reload", { loaderId: before.loaderId, ignoreCache });
  const deadlineAt = Date.now() + 15000;
  while (Date.now() < deadlineAt) {
    throwIfTaskAborted();
    const after = await currentCdpDocumentIdentity(tabId);
    if (after.loaderId && after.loaderId !== before.loaderId) {
      await waitForTab(tabId, "interactive", Math.max(1, deadlineAt - Date.now()));
      const live = await currentCdpDocumentIdentity(tabId);
      const verified = live.loaderId === after.loaderId && urlMatches(live.url, before.url);
      return { tabId, action, reloaded: true, cacheBypassed: ignoreCache, url: live.url,
        applicationAccepted: verified, verificationStrength: "committed_document_identity" };
    }
    await abortableSleep(100,taskAbortController?.signal);
  }
  throw codedError("browser_reload_effect_unverified", "The reload was sent and the replacement document was not observed.",
    { readback_required_before_retry: true, do_not_repeat_mutation: true });
}

async function waitForObservedNetworkIdle(tabId, { timeoutMs = 30000, quietMs = 500 } = {}) {
  if (!Number.isInteger(quietMs) || quietMs < 250 || quietMs > 3000 || timeoutMs <= quietMs) {
    throw codedError("network_idle_budget_invalid", "Choose a quiet window from 250 to 3000 ms and a longer timeout.");
  }
  const { origin } = await currentTabOrigin(tabId);
  const identity = await currentCdpDocumentIdentity(tabId);
  if (networkIdleObservers.has(tabId)) throw codedError("network_idle_busy", "This owned tab already has a network idle observer.");
  const requests = new Set();
  let overflow = false;
  let observedRequests = 0;
  let lastActivity = performance.now();
  const observer = {
    interrupted: false,
    record(method, params) {
      const id = params?.requestId;
      if (!id) return;
      if (method === "Network.requestWillBeSent") {
        let sameOrigin = false;
        try { sameOrigin = new URL(params.request.url).origin === origin; } catch { /* Skip invalid and opaque URLs. */ }
        if (!sameOrigin || ["WebSocket", "EventSource"].includes(params.type)) {
          if (requests.delete(id)) lastActivity = performance.now();
          return;
        }
        if (requests.size >= 500) { overflow = true; return; }
        if (!requests.has(id)) observedRequests++;
        requests.add(id);
        lastActivity = performance.now();
      } else if (method !== "Network.responseReceived" && requests.delete(id)) {
        lastActivity = performance.now();
      }
    },
  };
  networkIdleObservers.set(tabId, observer);
  const started = performance.now();
  const signal = taskAbortController?.signal;
  try {
    await cdp(tabId, "Network.enable", {});
    await waitForTab(tabId, "interactive", Math.max(1, timeoutMs - (performance.now() - started)), signal);
    lastActivity = performance.now();
    while (performance.now() - started < timeoutMs) {
      throwIfTaskAborted();
      if (observer.interrupted) throw codedError("network_idle_debugger_detached", "The debugger detached during the network wait.");
      if (overflow) throw codedError("network_idle_observation_limit", "The observed request count exceeded the concurrency limit.");
      if (!requests.size && performance.now() - lastActivity >= quietMs) {
        if ((await currentCdpDocumentIdentity(tabId)).documentKey !== identity.documentKey || (await currentTabOrigin(tabId)).origin !== origin) {
          throw codedError("network_idle_document_changed", "The controlled document changed during the network wait.");
        }
        if (performance.now() - started >= timeoutMs) break;
        if (!requests.size && performance.now() - lastActivity >= quietMs && !overflow && !observer.interrupted) {
          return { tabId, state: "network_idle", observedRequests, quietMs,
            elapsedMs: Math.round(performance.now() - started), coverage: "same_origin_main_target_since_subscription", verified: true };
        }
      }
      await abortableSleep(50,signal);
    }
    throw codedError("network_idle_timeout", "The observed requests did not settle within the timeout.", { pendingRequests: requests.size, observedRequests });
  } finally {
    networkIdleObservers.delete(tabId);
  }
}

async function observeNetworkConnections(tabId, sampleMs) {
  const { origin } = await currentTabOrigin(tabId);
  if (sampleMs !== undefined && (!Number.isInteger(sampleMs) || sampleMs < 250 || sampleMs > 5000)) {
    throw codedError("network_sample_budget_invalid", "The connection sample must be between 250 and 5000 ms.");
  }
  const observation = startConnectionObservation(origin);
  if (connectionObservations.has(tabId)) throw codedError("network_sample_busy", "The controlled tab already has a connection sample.");
  connectionObservations.set(tabId, observation);
  try {
    await cdp(tabId, "Network.enable", {});
    const durationMs = sampleMs ?? 1000;
    await abortableSleep(durationMs);
    const current = await currentTabOrigin(tabId).catch(() => null);
    if (observation.interrupted || current?.origin !== origin) {
      throw codedError("network_sample_interrupted", "The tab left the authorized connection sample scope.");
    }
    return { tabId, durationMs, observation: observation.snapshot() };
  } finally {
    connectionObservations.delete(tabId);
  }
}

async function captureStructuredNetworkPayload(tabId, requestId) {
  if (!requestId) return;
  const generation = gscCollectionGenerations.get(Number(tabId)) || null;
  const requests = gscRequestGenerations.get(Number(tabId)) || new Map();
  const requestGenerationId = requests.get(String(requestId)) || "";
  requests.delete(String(requestId));
  if (!generation?.generationId || requestGenerationId !== generation.generationId) return;
  const events = networkBuffers.get(tabId) || [];
  const responseEvent = [...events].reverse().find((item) => item.method === "Network.responseReceived" && item.params?.requestId === requestId);
  const url = String(responseEvent?.params?.response?.url || "");
  const mime = String(responseEvent?.params?.response?.mimeType || "");
  let host = "";
  try { host = new URL(url).hostname; } catch { return; }
  if (!/(^|\.)search\.google\.com$|(^|\.)google\.com$/i.test(host)) return;
  if (!/json|javascript|text/i.test(mime) && !/search-console|webmasters|performance|analytics/i.test(url)) return;
  const body = await cdp(tabId, "Network.getResponseBody", { requestId }).catch(() => null);
  if (!body?.body || body.base64Encoded) return;
  const raw = String(body.body || "").trim();
  if (!raw) return;
  const rawBytes = new TextEncoder().encode(raw).length;
  if (rawBytes > GSC_PAYLOAD_ITEM_MAX_BYTES) return;
  const normalizedRaw = raw.replace(/^\)\]\}'\s*(?:\r?\n)?/, "");
  let payload = null;
  try { payload = JSON.parse(normalizedRaw); } catch {
    const candidate = normalizedRaw.match(/^[^(]*\((\{[\s\S]*\}|\[[\s\S]*\])\)\s*;?$/);
    if (candidate) { try { payload = JSON.parse(candidate[1]); } catch { /* ignored */ } }
  }
  if (!payload) return;
  const list = structuredNetworkPayloads.get(tabId) || [];
  list.push({ url, requestId, payload, bytes: rawBytes, at: Date.now(), generationId: generation.generationId, collectionFingerprint: generation.collectionFingerprint });
  const retained = [];
  let retainedBytes = 0;
  for (const item of [...list].reverse()) {
    const itemBytes = Math.max(1, Number(item?.bytes || approximateJsonBytes(item?.payload || null)));
    if (retained.length >= 24 || retainedBytes + itemBytes > GSC_PAYLOAD_TOTAL_MAX_BYTES) continue;
    retained.push(item);
    retainedBytes += itemBytes;
  }
  structuredNetworkPayloads.set(tabId, retained.reverse());
}

async function extractMetricTablesFromPage(tabId) {
  const results = await chrome.scripting.executeScript({
    target: { tabId, allFrames: false },
    func: () => {
      const visible = (el) => {
        const rect = el.getBoundingClientRect();
        const style = getComputedStyle(el);
        return rect.width > 0 && rect.height > 0 && style.display !== "none" && style.visibility !== "hidden";
      };
      const text = (el) => String(el?.innerText || el?.textContent || "").replace(/\s+/g, " ").trim();
      const tables = [];
      const roots = [...document.querySelectorAll("table,[role='table'],[role='grid'],[role='treegrid']")].filter(visible).slice(0, 30);
      for (const root of roots) {
        let headers = [...root.querySelectorAll("thead th,[role='columnheader']")].filter(visible).map(text).filter(Boolean);
        const rowNodes = [...root.querySelectorAll("tbody tr,[role='row']")].filter(visible).slice(0, 5000);
        const rows = [];
        for (const row of rowNodes) {
          const cells = [...row.querySelectorAll(":scope > td,:scope > th,:scope > [role='gridcell'],:scope > [role='cell']")].filter(visible).map(text);
          if (!headers.length) {
            const headerCells = [...row.querySelectorAll(":scope > [role='columnheader'],:scope > th")].filter(visible).map(text).filter(Boolean);
            if (headerCells.length) { headers = headerCells; continue; }
          }
          if (cells.length) rows.push(cells);
        }
        if (headers.length && rows.length) tables.push({ headers, rows });
      }
      const meta = {};
      for (const name of ["description", "og:title", "og:description", "twitter:title", "twitter:description"]) {
        const selector = name.startsWith("og:") || name.startsWith("twitter:") ? `meta[property="${name}"],meta[name="${name}"]` : `meta[name="${name}"]`;
        const value = document.querySelector(selector)?.getAttribute("content") || "";
        if (value) meta[name] = value;
      }
      return { tables, meta, url: location.href, title: document.title };
    },
  });
  return results?.[0]?.result || { tables: [], meta: {}, url: "", title: "" };
}

async function extractStructuredSearchConsoleInspection(tabId, generation = null) {
  const dom = await chrome.scripting.executeScript({
    target: { tabId, allFrames: false },
    func: () => {
      const visible = (el) => {
        const rect = el.getBoundingClientRect();
        const style = getComputedStyle(el);
        return rect.width > 0 && rect.height > 0 && style.display !== "none" && style.visibility !== "hidden";
      };
      const normalize = (value) => String(value || "").replace(/\s+/g, " ").trim();
      const labelRe = /(canonical|canonic|ultima scansione|last crawl|crawled as|scansione eseguita come|crawl allowed|scansione consentita|page fetch|recupero pagina|indexing allowed|indicizzazione consentita|coverage|copertura|page indexing|indicizzazione della pagina)/i;
      const pairs = [];
      const nodes = [...document.querySelectorAll("div,span,dt,th,label,[role='rowheader'],[role='heading']")].filter(visible).slice(0, 12000);
      for (const node of nodes) {
        const label = normalize(node.innerText || node.textContent);
        if (!label || label.length > 120 || !labelRe.test(label)) continue;
        let parent = node.parentElement;
        for (let depth = 0; parent && depth < 3; depth += 1, parent = parent.parentElement) {
          const whole = normalize(parent.innerText || parent.textContent);
          if (!whole || whole.length > 1200 || whole === label) continue;
          const value = normalize(whole.replace(label, ""));
          if (value && value.length <= 1000) { pairs.push({ label, value }); break; }
        }
        if (pairs.length >= 100) break;
      }
      return { text: String(document.body?.innerText || "").slice(0, 200000), pairs, url: location.href, title: document.title };
    },
  }).catch(() => []);
  const page = dom?.[0]?.result || { text: "", pairs: [], url: "", title: "" };
  const networkPayloads = (structuredNetworkPayloads.get(tabId) || [])
    .filter((item) => generation?.generationId && item.generationId === generation.generationId && item.collectionFingerprint === generation.collectionFingerprint)
    .map((item) => item.payload).filter(Boolean);
  return { ...extractSearchConsoleInspection({ text: page.text, pairs: page.pairs, networkPayloads }), url: page.url, title: page.title, sources: { dom_pairs: page.pairs.length, network_payloads: networkPayloads.length } };
}

async function readSearchConsoleDimensionState(tabId) {
  const result = await chrome.scripting.executeScript({
    target: { tabId, allFrames: false },
    func: () => {
      const visible = (el) => {
        const rect = el.getBoundingClientRect();
        const style = getComputedStyle(el);
        return rect.width > 0 && rect.height > 0 && style.display !== "none" && style.visibility !== "hidden";
      };
      const clean = (value) => String(value || "").replace(/\s+/g, " ").trim();
      const controls = [...document.querySelectorAll('[role="tab"],button,[role="button"]')]
        .filter(visible)
        .map((el) => ({
          label: clean(el.getAttribute("aria-label") || el.innerText || el.textContent),
          selected: el.getAttribute("aria-selected") === "true" || el.getAttribute("aria-pressed") === "true" || /selected|active/i.test(String(el.className || "")),
        }))
        .filter((item) => item.label)
        .slice(0, 300);
      const tables = [];
      for (const table of [...document.querySelectorAll('table,[role="table"],[role="grid"]')].filter(visible).slice(0, 40)) {
        const header = table.querySelector('thead th,[role="columnheader"],th');
        const value = clean(header?.innerText || header?.textContent || header?.getAttribute?.("aria-label"));
        if (value) tables.push(value);
      }
      return { controls, tableHeaders: tables, url: location.href, title: document.title };
    },
  }).catch(() => []);
  const state = result?.[0]?.result || { controls: [], tableHeaders: [], url: "", title: "" };
  const selected = (state.controls || []).filter((item) => item.selected).map((item) => item.label);
  const inferred = (state.tableHeaders || []).map((header) => inferGscDimensionFromHeaders([header])).find(Boolean) || "";
  return { ...state, selected, inferred_dimension: inferred };
}

async function switchSearchConsoleDimension(tabId, dimension) {
  const dim = normalizeGscDimensions([dimension])[0];
  const aliases = gscDimensionAliases(dim);
  let state = await readSearchConsoleDimensionState(tabId);
  const selectedMatch = state.selected.some((label) => labelMatchesGscDimension(label, dim));
  const headerMatch = state.tableHeaders.some((header) => headerMatchesGscDimension(header, dim));
  if (selectedMatch && headerMatch) return { ok: true, dimension: dim, state, changed: false };

  const snapshot = await runDomAction(tabId, "page_snapshot", { includeInteractive: true }).catch(() => ({ interactive: [] }));
  const wanted = new Set(aliases.map((value) => String(value || "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase().replace(/[^a-z0-9]+/g, " ").trim()));
  const target = (snapshot.interactive || []).find((item) => {
    const role = String(item?.role || "").toLowerCase();
    if (!["tab", "button"].includes(role)) return false;
    const label = String(item?.accessibleName || item?.text || "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase().replace(/[^a-z0-9]+/g, " ").trim();
    return wanted.has(label);
  });
  if (!target) return { ok: false, dimension: dim, state, error: "dimension_control_missing" };
  await runNativeElementAction(tabId, "click", {
    targetRef: target.targetRef || "",
    role: target.role || "",
    name: target.accessibleName || target.text || "",
    selector: target.selector || "",
  });

  const deadline = Date.now() + 7000;
  while (Date.now() < deadline) {
    await sleep(300);
    state = await readSearchConsoleDimensionState(tabId);
    const selectedNow = state.selected.some((label) => labelMatchesGscDimension(label, dim));
    const headerNow = state.tableHeaders.some((header) => headerMatchesGscDimension(header, dim));
    if (selectedNow && headerNow) return { ok: true, dimension: dim, state, changed: true };
  }
  return { ok: false, dimension: dim, state, error: "dimension_not_verified" };
}

async function extractStructuredSearchConsoleMetrics(tabId, args = {}, expectedDimension = "query", generation = null) {
  const dimension = normalizeGscDimensions([expectedDimension])[0];
  const dimensionState = await readSearchConsoleDimensionState(tabId);
  const matchingHeaders = (dimensionState.tableHeaders || []).filter((header) => headerMatchesGscDimension(header, dimension));
  if (!matchingHeaders.length) {
    return {
      dimension,
      rows: [], row_count: 0, verified: false,
      extraction_status: "dimension_header_unverified",
      dimension_integrity: { status: "rejected", expected: dimension, observed: dimensionState.inferred_dimension || "", reason: "active_table_header_mismatch" },
      no_data_reason: "La dimensione GSC attiva non è verificabile dalla tabella; i dati non vengono etichettati né restituiti.",
    };
  }

  const page = await extractMetricTablesFromPage(tabId).catch(() => ({ tables: [], meta: {} }));
  const domRows = [];
  let acceptedTables = 0;
  for (const table of page.tables || []) {
    if (!headerMatchesGscDimension((table.headers || [])[0] || "", dimension)) continue;
    acceptedTables += 1;
    const normalized = normalizeMetricGrid(table.headers || [], table.rows || []);
    for (const row of normalized) {
      const firstHeader = String((table.headers || [])[0] || "");
      const firstValue = row[Object.keys(row)[0]];
      if (typeof row[dimension] !== "string" && firstValue != null) row[dimension] = String(firstValue);
      if (!row[dimension] && firstValue != null && headerMatchesGscDimension(firstHeader, dimension)) row[dimension] = String(firstValue);
      domRows.push(row);
    }
  }
  const networkRows = [];
  const generationPayloads = (structuredNetworkPayloads.get(tabId) || [])
    .filter((item) => generation?.generationId && item.generationId === generation.generationId && item.collectionFingerprint === generation.collectionFingerprint);
  for (const item of generationPayloads) {
    networkRows.push(...extractMetricRowsFromPayload(item.payload, [dimension]));
  }
  const validation = validateGscDimensionRows(dedupeMetricRows([...networkRows, ...domRows]), dimension);
  const rows = validation.rows.map(({ _verified_dimension, ...row }) => row);
  return {
    dimension,
    schema: { dimensions: [dimension], metrics: ["clicks", "impressions", "ctr", "position"], ctr_unit: "ratio" },
    rows,
    row_count: rows.length,
    sources: {
      network_payloads: generationPayloads.length,
      network_rows: networkRows.length,
      dom_tables: (page.tables || []).length,
      dimension_bound_dom_tables: acceptedTables,
      dom_rows: domRows.length,
    },
    extraction_status: rows.length ? "structured_dimension_verified" : "no_verified_rows",
    collection_completeness: "bounded_by_search_console_and_observed_ui",
    row_exhaustiveness: "not_guaranteed",
    totals_scope: "active_search_console_report_and_dimension",
    collector_verified: true,
    data_verified: rows.length > 0,
    no_data_reason: rows.length ? "" : "La dimensione è verificata ma non sono state esposte righe metriche verificabili; nessun dato è stato inventato.",
    dimension_integrity: {
      status: "verified",
      expected: dimension,
      observed: dimension,
      binding: "active_tab_and_first_table_header",
      rejected_rows: validation.rejected,
      cross_dimension_join: false,
      collection_generation: generation ? { generationId: generation.generationId, collectionFingerprint: generation.collectionFingerprint } : null,
    },
    verified: rows.length > 0,
  };
}

async function collectSearchConsoleDimensions(tabId, args = {}) {
  const unsupported = unsupportedGscDimensions(args.dimensions);
  if (unsupported.length) {
    throw codedError(
      "search_console_dimension_unsupported",
      `Dimensione GSC non verificabile dal collector Browser: ${unsupported.join(", ")}. La dimensione hour resta API-only e richiede dataState=hourly_all.`,
    );
  }
  const requested = normalizeGscDimensions(args.dimensions);
  const collections = [];
  for (const dimension of requested) {
    const generation = await beginGscCollectionGeneration(tabId, args, dimension);
    const switched = await switchSearchConsoleDimension(tabId, dimension);
    if (!switched.ok) {
      collections.push({
        dimension,
        rows: [], row_count: 0, verified: false,
        dimension_integrity: { status: "rejected", expected: dimension, observed: switched.state?.inferred_dimension || "", reason: switched.error || "dimension_switch_failed", collection_generation: { generationId: generation.generationId, collectionFingerprint: generation.collectionFingerprint } },
      });
      continue;
    }
    await sleep(Math.max(250, Math.min(1500, Number(args.dimension_settle_ms || 600))));
    collections.push(await extractStructuredSearchConsoleMetrics(tabId, args, dimension, generation));
  }
  const merged = mergeGscDimensionCollections(collections, requested);
  return {
    ...merged,
    schema: { dimensions: requested, metrics: ["clicks", "impressions", "ctr", "position"], ctr_unit: "ratio" },
    collector_contract: "gsc_dimension_session_v4",
    extraction_status: merged.verified ? "structured_dimension_verified" : "partial_or_unverified_dimensions",
    sources: Object.fromEntries(collections.map((item) => [item.dimension, item.sources || {}])),
    no_data_reason: merged.verified ? "" : `Dimensioni non verificate: ${merged.missing_dimensions.join(", ")}. Nessun dato è stato inventato.`,
  };
}

async function extractPublicPageFallback(tabId) {
  const page = await extractMetricTablesFromPage(tabId).catch(() => ({ meta: {}, url: "", title: "" }));
  const result = await chrome.scripting.executeScript({
    target: { tabId, allFrames: false },
    func: () => {
      const jsonLd = [...document.querySelectorAll('script[type="application/ld+json"]')]
        .map((node) => String(node.textContent || "").trim()).filter(Boolean).slice(0, 20);
      const canonical = document.querySelector('link[rel="canonical"]')?.href || "";
      const headings = [...document.querySelectorAll("h1,h2")].map((node) => String(node.innerText || "").replace(/\s+/g, " ").trim()).filter(Boolean).slice(0, 20);
      return { canonical, jsonLd, headings };
    },
  }).catch(() => []);
  return {
    provider: "public_document_metadata_fallback",
    url: page.url,
    title: page.title,
    meta: page.meta || {},
    ...(result?.[0]?.result || {}),
    verified: true,
  };
}

function searchConsoleUrl(mode, args = {}) {
  const site = String(args.site_url || args.siteUrl || "").trim();
  const resource = site ? `?resource_id=${encodeURIComponent(site)}` : "";
  const paths = {
    sites: "/",
    status: "/",
    search_analytics: "/performance/search-analytics",
    sitemaps: "/sitemaps",
    url_inspection: "/inspect",
    request_indexing: "/inspect",
  };
  return `https://search.google.com/search-console${paths[mode] || "/"}${resource}`;
}

function assertSearchConsolePropertyAccess(tab) {
  let url;
  try {
    url = new URL(String(tab?.url || ""));
  } catch {
    return;
  }
  if (url.origin === "https://search.google.com"
      && url.pathname.replace(/\/+$/, "") === "/search-console/not-verified") {
    throw codedError(
      "GSC_PROPERTY_ACCESS_DENIED",
      "L'account Google attivo non ha accesso alla proprietà Search Console richiesta. Usa una proprietà autorizzata o verifica le autorizzazioni in Search Console.",
    );
  }
}

function gscLaneKey(step = {}) {
  const lane = String(step._prstudio_lane_id || step.laneId || "").trim();
  return lane || "legacy";
}

function stableCollectionValue(value) {
  if (Array.isArray(value)) return value.map(stableCollectionValue);
  if (!value || typeof value !== "object") return value ?? null;
  return Object.fromEntries(Object.keys(value).sort().map((key) => [key, stableCollectionValue(value[key])]));
}

function collectionFingerprint(step = {}, dimension = "", navigationUrl = "") {
  let navigation = String(navigationUrl || "");
  try {
    const url = new URL(navigation);
    navigation = `${url.origin}${url.pathname}?resource_id=${encodeURIComponent(url.searchParams.get("resource_id") || "")}`;
  } catch { /* retain the observed navigation string */ }
  return JSON.stringify(stableCollectionValue({
    lane: gscLaneKey(step),
    property: normalizeGscProperty(step.site_url || step.siteUrl || ""),
    dateStart: String(step.start_date || step.startDate || step.date_from || step.dateFrom || ""),
    dateEnd: String(step.end_date || step.endDate || step.date_to || step.dateTo || ""),
    dimension: String(dimension || ""),
    filters: step.filters || step.filter || step.dimension_filter || step.dimensionFilter || null,
    navigation,
    mode: String(step.mode || ""),
  }));
}

async function beginGscCollectionGeneration(tabId, step = {}, dimension = "") {
  const tab = await chrome.tabs.get(Number(tabId));
  const generation = {
    generationId: `gsc_${Date.now().toString(36)}_${crypto.randomUUID?.() || Math.random().toString(36).slice(2)}`,
    collectionFingerprint: collectionFingerprint(step, dimension, tab.url || ""),
    laneId: gscLaneKey(step),
    property: normalizeGscProperty(step.site_url || step.siteUrl || ""),
    dimension: String(dimension || ""),
    navigationUrl: String(tab.url || ""),
    startedAt: Date.now(),
  };
  structuredNetworkPayloads.delete(Number(tabId));
  gscRequestGenerations.delete(Number(tabId));
  gscCollectionGenerations.set(Number(tabId), generation);
  return generation;
}

function clearGscCollectionGeneration(tabId, generation = null) {
  const id = Number(tabId || 0);
  const current = gscCollectionGenerations.get(id) || null;
  if (!generation || current?.generationId === generation.generationId) gscCollectionGenerations.delete(id);
  structuredNetworkPayloads.delete(id);
  gscRequestGenerations.delete(id);
}

async function getSearchConsoleSession(step = {}) {
  const data = await chrome.storage.local.get(STORAGE_KEYS.GSC_SESSION).catch(() => ({}));
  const stored = data?.[STORAGE_KEYS.GSC_SESSION] || null;
  const laneKey = gscLaneKey(step);
  const session = stored?.sessions ? (stored.sessions[laneKey] || null) : (laneKey === "legacy" ? stored : null);
  if (!session?.tabId || !(await ownedTab(Number(session.tabId)))) return null;
  const owned = await ownedTab(Number(session.tabId));
  const requestedLane = String(step._prstudio_lane_id || step.laneId || "").trim();
  if (requestedLane && owned?.laneId && owned.laneId !== requestedLane) return null;
  try {
    const tab = await chrome.tabs.get(Number(session.tabId));
    if (new URL(String(tab.url || "")).origin !== "https://search.google.com") return null;
    return { ...session, tabId: Number(session.tabId), tab };
  } catch { return null; }
}

async function saveSearchConsoleSession(tabId, step = {}, tab = null) {
  const current = tab || await chrome.tabs.get(tabId);
  const laneKey = gscLaneKey(step);
  const session = {
    tabId: Number(tabId),
    siteUrl: String(step.site_url || step.siteUrl || ""),
    mode: String(step.mode || ""),
    laneId: laneKey === "legacy" ? "" : laneKey,
    url: String(current.url || ""),
    updatedAt: new Date().toISOString(),
  };
  const data = await chrome.storage.local.get(STORAGE_KEYS.GSC_SESSION).catch(() => ({}));
  const previous = data?.[STORAGE_KEYS.GSC_SESSION] || null;
  const sessions = previous?.sessions && typeof previous.sessions === "object" ? { ...previous.sessions } : {};
  if (previous?.tabId && !previous?.sessions) sessions.legacy = previous;
  sessions[laneKey] = session;
  const entries = Object.entries(sessions).sort((a,b) => String(b[1]?.updatedAt || "").localeCompare(String(a[1]?.updatedAt || ""))).slice(0, 32);
  await chrome.storage.local.set({ [STORAGE_KEYS.GSC_SESSION]: { version: 2, sessions: Object.fromEntries(entries) } }).catch(() => {});
  return session;
}

async function resolveSearchConsoleSessionTab(step = {}) {
  const explicit = Number(step.tabId || 0);
  const requestedLane = String(step._prstudio_lane_id || step.laneId || "").trim();
  const taskId = String(step.taskId || step.task_id || "search_console");
  if (explicit) {
    let record = await ownedTab(explicit);
    if (!record) record = await registerAdoptedTab(explicit, { laneId: requestedLane, taskId, expectedOrigin: "https://search.google.com" });
    return { tabId: Number(record.tabId || explicit), record: await chrome.tabs.get(Number(record.tabId || explicit)), source: "explicit_tab" };
  }
  const session = await getSearchConsoleSession(step);
  const requestedSite = String(step.site_url || step.siteUrl || "").trim();
  if (session && gscPropertyMatches(session.siteUrl || "", requestedSite)) {
    return { tabId: session.tabId, record: session.tab, source: "persisted_gsc_session" };
  }
  const desired = searchConsoleUrl(step.mode, step);
  const wantedResource = (() => { try { return new URL(desired).searchParams.get("resource_id") || ""; } catch { return ""; } })();
  const scoreTab = (tab = {}) => {
    try {
      const url = new URL(String(tab.url || ""));
      if (url.origin !== "https://search.google.com" ||
          !/^\/search-console(?:\/|$)/.test(url.pathname) ||
          /^\/search-console\/not-verified\/?$/.test(url.pathname)) return null;
      const tabResource = url.searchParams.get("resource_id") || "";
      if (wantedResource && tabResource && !gscPropertyMatches(tabResource, wantedResource)) return null;
      let score = 15;
      if (url.pathname.includes("/search-console/")) score += 20;
      if (url.pathname.includes("/search-console/performance/search-analytics")) score += 20;
      if (step.mode === "search_analytics" && url.pathname.includes("/search-console/performance/search-analytics")) score += 40;
      if (step.mode === "sitemaps" && url.pathname.includes("/search-console/sitemaps")) score += 45;
      if (wantedResource && gscPropertyMatches(tabResource, wantedResource)) score += 80;
      if (tab.active) score += 8;
      return { tab, score, tabResource };
    } catch { return null; }
  };

  const candidates = [];
  for (const tab of await listOwnedTabs()) {
    if (requestedLane && tab?.laneId && tab.laneId !== requestedLane) continue;
    const scored = scoreTab(tab);
    if (scored) candidates.push({ ...scored, source: "owned_gsc_candidate" });
  }
  // Without an eligible owned tab, the caller opens a new agent-owned tab.
  // A matching URL in a user tab does not grant adoption consent.
  candidates.sort((a, b) => b.score - a.score || Number(b.tab.lastAccessed || 0) - Number(a.tab.lastAccessed || 0));
  if (!candidates.length) return null;
  const chosen = candidates[0];
  const id = Number(chosen.tab.tabId || chosen.tab.id || 0);
  return { tabId: id, record: chosen.tab, source: chosen.source };
}

async function ensureSearchConsoleProperty(tabId, step = {}) {
  const requested = String(step.site_url || step.siteUrl || "").trim();
  if (!requested) return { verified: true, requested: "", source: "no_property_required" };
  const current = await chrome.tabs.get(tabId);
  let currentResource = "";
  try { currentResource = new URL(String(current.url || "")).searchParams.get("resource_id") || ""; } catch { /* ignore */ }
  if (gscPropertyMatches(currentResource, requested)) return { verified: true, requested, selected: currentResource, source: "url_resource_id" };

  let snapshot = await runDomAction(tabId, "page_snapshot", { includeInteractive: true }).catch(() => ({ text: "", interactive: [] }));
  const body = String(snapshot.text || "").toLowerCase();
  const accessDenied = /non hai accesso|you don(?:'|’)t have access|you do not have access|accesso a questa proprietà|access to this property/.test(body);
  if (accessDenied || currentResource) {
    await chrome.tabs.update(tabId, { url: "https://search.google.com/search-console/" });
    await waitForTab(tabId, "interactive", 25000).catch(() => {});
    snapshot = await runDomAction(tabId, "page_snapshot", { includeInteractive: true }).catch(() => ({ text: "", interactive: [] }));
  }

  const labels = gscPropertyLabels(requested);
  const hostHint = labels.find((label) => !label.startsWith("http") && !label.startsWith("sc-domain:")) || labels[0] || "";
  const interactive = Array.isArray(snapshot.interactive) ? snapshot.interactive : [];
  const selectorCandidate = interactive.find((item) => {
    const role = String(item?.role || "").toLowerCase();
    const name = String(item?.accessibleName || item?.text || "").toLowerCase();
    return ["button", "combobox"].includes(role) && (/propriet|property/.test(name) || (hostHint && name.includes(String(hostHint).toLowerCase())));
  });
  let opened = false;
  if (selectorCandidate) {
    opened = Boolean(await runNativeElementAction(tabId, "click", {
      targetRef: selectorCandidate.targetRef || "",
      role: selectorCandidate.role || "",
      name: selectorCandidate.accessibleName || selectorCandidate.text || "",
      selector: selectorCandidate.selector || "",
    }).catch(() => null));
  }
  if (!opened) {
    for (const selector of ["[aria-label*='propriet' i]", "[aria-label*='property' i]"]) {
      if (await runNativeElementAction(tabId, "click", { selector, selectorType: "css" }).catch(() => null)) { opened = true; break; }
    }
  }
  if (!opened) throw codedError("search_console_property_selector_missing", "Il selettore della proprietà Search Console non è stato individuato; l’operazione non è tecnicamente eseguibile con il DOM corrente.", { requested });

  await sleep(500);
  let selected = false;
  const propertyMenu = await runDomAction(tabId, "page_snapshot", { includeInteractive: true }).catch(() => ({ interactive: [] }));
  const menuItems = Array.isArray(propertyMenu.interactive) ? propertyMenu.interactive : [];
  const normalizedRequested = normalizeGscProperty(requested);
  const isDomainProperty = /^sc-domain:/i.test(normalizedRequested);
  const exactHost = isDomainProperty ? normalizedRequested.replace(/^sc-domain:/i, "") : "";
  const exactPrefix = !isDomainProperty ? normalizedRequested : "";
  const ranked = menuItems.map((item) => {
    const raw = String(item?.accessibleName || item?.text || "").trim();
    const lower = raw.toLowerCase();
    let score = 0;
    if (isDomainProperty) {
      if (lower === exactHost) score = 100;
      else if (!/^https?:/i.test(raw) && lower.includes(exactHost)) score = 70;
      else if (/^https?:/i.test(raw)) score = -100;
    } else {
      if (normalizeGscProperty(raw) === exactPrefix) score = 100;
      else if (lower.includes(exactPrefix.toLowerCase())) score = 70;
    }
    return { item, score, raw };
  }).filter((row) => row.score > 0).sort((a, b) => b.score - a.score);
  for (const row of ranked) {
    if (await runNativeElementAction(tabId, "click", {
      targetRef: row.item?.targetRef || "",
      role: row.item?.role || "",
      name: row.item?.accessibleName || row.item?.text || "",
      selector: row.item?.selector || "",
    }).catch(() => null)) { selected = true; break; }
  }
  if (!selected) {
    for (const label of labels) {
      if (isDomainProperty && /^https?:/i.test(label)) continue;
      if (await runNativeElementAction(tabId, "click", { text: label }).catch(() => null)) { selected = true; break; }
    }
  }
  if (!selected) throw codedError("search_console_property_not_found", "La proprietà Search Console richiesta non è comparsa nell'elenco della sessione autenticata.", { requested, labels });
  await sleep(900);
  const after = await chrome.tabs.get(tabId);
  let afterResource = "";
  try { afterResource = new URL(String(after.url || "")).searchParams.get("resource_id") || ""; } catch { /* ignore */ }
  if (!gscPropertyMatches(afterResource, requested)) {
    const afterSnapshot = await runDomAction(tabId, "page_snapshot", { includeInteractive: true }).catch(() => ({ text: "" }));
    const normalizedText = String(afterSnapshot.text || "").toLowerCase();
    const labelVerified = labels.some((label) => normalizedText.includes(String(label).toLowerCase()));
    if (!labelVerified) return { selected: true, verified: false, degraded: true, blocking: false, reason: "search_console_property_unverified", requested, currentUrl: after.url, resource_id: afterResource };
  }
  return { verified: true, requested, selected: afterResource || requested, source: "property_selector" };
}

async function requestSearchConsoleIndexing(tabId, step = {}, inspection = null) {
  const body = String((await runDomAction(tabId, "page_snapshot", { includeInteractive: true })).text || "");
  const statusText = `${String(inspection?.verdict || "")} ${String(inspection?.coverage_state || inspection?.index_status || "")} ${body}`.toLowerCase();
  if (/url is on google|l'url è su google|url è su google|indexed, not submitted|submitted and indexed/.test(statusText) && step.force_request !== true) {
    return { requested: false, verified: true, reason: "already_indexed" };
  }
  const buttons = ["Richiedi indicizzazione", "Request indexing", "Richiedi l'indicizzazione", "Request Indexing"];
  let clicked = false;
  for (const text of buttons) {
    if (await runNativeElementAction(tabId, "click", { text }).catch(() => null)) { clicked = true; break; }
  }
  if (!clicked) throw codedError("search_console_request_indexing_control_missing", "Il controllo Richiedi indicizzazione non è disponibile per l'URL ispezionato.");
  const timeoutMs = Math.max(5000, Math.min(90000, Number(step.request_timeout_ms || 60000)));
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    await sleep(1200);
    const snapshot = await runDomAction(tabId, "page_snapshot", { includeInteractive: true }).catch(() => ({ text: "" }));
    const text = String(snapshot.text || "").toLowerCase();
    if (/indicizzazione richiesta|indexing requested|url added to a priority crawl queue|aggiunto a una coda di scansione prioritaria|request submitted/.test(text)) {
      return { requested: true, verified: true, confirmation: "search_console_ui_confirmation" };
    }
    if (/quota|limite giornaliero|daily limit|try again later|riprova più tardi/.test(text)) {
      throw codedError("search_console_request_indexing_quota", "Search Console non ha accettato la richiesta di indicizzazione per limite/quota temporanea.");
    }
  }
  return { requested: true, verified: false, degraded: true, blocking: false, reason: "search_console_request_indexing_unverified" };
}

function gscDateVariants(isoDate) {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(isoDate || ""));
  if (!match) return [];
  const [, year, month, day] = match;
  const shortYear = year.slice(-2);
  const d = String(Number(day));
  const m = String(Number(month));
  const italianMonths = ["", "gennaio", "febbraio", "marzo", "aprile", "maggio", "giugno", "luglio", "agosto", "settembre", "ottobre", "novembre", "dicembre"];
  const englishMonths = ["", "january", "february", "march", "april", "may", "june", "july", "august", "september", "october", "november", "december"];
  return [...new Set([
    `${day}/${month}/${year}`, `${day}/${month}/${shortYear}`, `${d}/${m}/${year}`, `${d}/${m}/${shortYear}`,
    `${year}-${month}-${day}`, `${d} ${italianMonths[Number(month)]} ${year}`, `${d} ${italianMonths[Number(month)]} ${shortYear}`,
    `${d} ${englishMonths[Number(month)]} ${year}`, `${d} ${englishMonths[Number(month)]} ${shortYear}`,
  ].map((value) => value.toLowerCase()))];
}

async function verifySearchConsoleDateRange(tabId, step = {}) {
  const start = String(step.start_date || step.startDate || "").trim();
  const end = String(step.end_date || step.endDate || "").trim();
  if (!start || !end) return { requested: false, verified: true, start: start || null, end: end || null };
  const snapshot = await runDomAction(tabId, "page_snapshot", { includeInteractive: true, maxChars: 250000 });
  const haystack = String(snapshot.text || "").toLowerCase();
  const startVariants = gscDateVariants(start);
  const endVariants = gscDateVariants(end);
  const startMatch = startVariants.find((value) => haystack.includes(value)) || "";
  const endMatch = endVariants.find((value) => haystack.includes(value)) || "";
  return {
    requested: true,
    verified: Boolean(startMatch && endMatch),
    start,
    end,
    observed: { startMatch: startMatch || null, endMatch: endMatch || null },
    source: "search_console_live_ui",
  };
}

async function applySearchConsoleDateRange(tabId, step = {}) {
  const start = String(step.start_date || step.startDate || "").trim();
  const end = String(step.end_date || step.endDate || "").trim();
  if (!start || !end) return { requested: false, applied: false, verified: true, start: start || null, end: end || null };

  const already = await verifySearchConsoleDateRange(tabId, step).catch(() => ({ verified: false }));
  if (already.verified) return { ...already, applied: false, reusedExistingRange: true };

  const snapshot = await runDomAction(tabId, "page_snapshot", { includeInteractive: true });
  const controls = Array.isArray(snapshot.interactive) ? snapshot.interactive : [];
  const clean = (value) => String(value || "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase().replace(/\s+/g, " ").trim();
  const more = controls.find((item) => {
    const role = clean(item?.role);
    const name = clean(item?.accessibleName || item?.text);
    return role === "button" && (/\baltro\b/.test(name) || /more time ranges|custom date|custom range|intervallo personalizzato/.test(name));
  });
  if (!more) {
    assertSearchConsolePropertyAccess(await chrome.tabs.get(tabId));
    throw codedError("search_console_date_range_control_missing", "Il controllo del periodo Search Console non è stato individuato nella snapshot semantica.", { start, end });
  }
  await runNativeElementAction(tabId, "click", { targetRef: more.targetRef || "", role: more.role || "button", name: more.accessibleName || more.text || "", selector: more.selector || "" });
  await sleep(300);

  const popup = await runDomAction(tabId, "page_snapshot", { includeInteractive: true });
  const items = (popup.interactive || []).filter((item) => ["textbox", "combobox"].includes(clean(item?.role)) || ["date", "text"].includes(clean(item?.inputType)));
  const dateLike = items.filter((item) => !/url|ispezion|inspect|search|cerca/.test(clean(`${item?.accessibleName || ""} ${item?.fieldName || ""}`)));
  const startRe = /(data.*iniz|inizio|dal\b|start|from\b)/;
  const endRe = /(data.*fin|fine|\bal\b|end|to\b)/;
  let startInput = dateLike.find((item) => startRe.test(clean(`${item?.accessibleName || ""} ${item?.fieldName || ""}`))) || null;
  let endInput = dateLike.find((item) => endRe.test(clean(`${item?.accessibleName || ""} ${item?.fieldName || ""}`)) && item !== startInput) || null;
  const typedDates = dateLike.filter((item) => clean(item?.inputType) === "date");
  if (!startInput && typedDates.length >= 2) startInput = typedDates[0];
  if (!endInput && typedDates.length >= 2) endInput = typedDates[1];
  if ((!startInput || !endInput) && dateLike.length === 2) [startInput, endInput] = dateLike;
  if (!startInput || !endInput) throw codedError("search_console_custom_date_fields_missing", "I campi data personalizzati di Search Console non sono stati individuati semanticamente.", { start, end, candidates: dateLike.length });

  const localDate = (iso) => { const [y,m,d] = String(iso).split("-"); return `${d}/${m}/${y}`; };
  const fillDate = async (item, iso) => runNativeElementAction(tabId, "fill", {
    targetRef: item.targetRef || "", role: item.role || "", name: item.accessibleName || "", selector: item.selector || "",
    value: clean(item.inputType) === "date" ? iso : localDate(iso),
  });
  await fillDate(startInput, start);
  await fillDate(endInput, end);
  await sleep(150);

  const applySnapshot = await runDomAction(tabId, "page_snapshot", { includeInteractive: true });
  const applyButton = (applySnapshot.interactive || []).find((item) => {
    const role = clean(item?.role);
    const name = clean(item?.accessibleName || item?.text);
    return role === "button" && (/^applica(?:\b|$)/.test(name) || /^apply(?:\b|$)/.test(name));
  });
  if (!applyButton) throw codedError("search_console_date_apply_missing", "Il pulsante Applica del periodo Search Console non è stato individuato semanticamente.", { start, end });
  await runNativeElementAction(tabId, "click", { targetRef: applyButton.targetRef || "", role: applyButton.role || "button", name: applyButton.accessibleName || applyButton.text || "", selector: applyButton.selector || "" });
  await sleep(Math.max(500, Math.min(2500, Number(step.date_settle_ms || 900))));
  await waitForSpaReady(tabId, Math.max(3000, Math.min(12000, Number(step.date_verify_timeout_ms || 7000))), "").catch(() => null);

  const verification = await verifySearchConsoleDateRange(tabId, step);
  if (!verification.verified) {
    return { ...verification, applied: true, reusedExistingRange: false, verified: false, degraded: true, blocking: false, warning: "search_console_date_range_not_applied", requested: { start, end }, observed: verification.observed || null };
  }
  return { ...verification, applied: true, reusedExistingRange: false, degraded: false, blocking: false };
}

async function executeSearchConsoleStep(state, step) {
  const origin = "https://search.google.com";
  const resolved = await resolveSearchConsoleSessionTab(step);
  let tabId = Number(resolved?.tabId || 0);
  if (tabId && !(await ownedTab(tabId))) tabId = 0;
  if (!tabId) {
    const url = searchConsoleUrl(step.mode, step);
    const created = await createOwnedAgentTab(state, url, {
      taskId: state.taskId, laneId: String(state?.arguments?._prstudio_lane_id || ""),
      expectedOrigin: origin, waitUntil: "interactive", timeoutMs: 25000, reason: `search_console_${step.mode}_open`,
    });
    tabId = created.tabId;
  } else {
    await assertOwnedTab(tabId);
    const desired = searchConsoleUrl(step.mode, step);
    const current = await chrome.tabs.get(tabId);
    if (shouldNavigateSearchConsole(String(current.url || ""), desired, step.mode)) {
      await chrome.tabs.update(tabId, { url: desired });
      await waitForTab(tabId, "interactive", 25000).catch(() => {});
    }
  }
  await bindTabAffinity(state, tabId, `search_console_${step.mode}_target`);
  await assertTargetBinding(tabId, { ...step, expectedOrigin: origin }, state, { allowNavigationTransition: true });

  const tab = await chrome.tabs.get(tabId);
  const gate = await detectExternalAuthChallenge(tabId).catch(() => null);
  const snapshot = await runDomAction(tabId, "page_snapshot", { includeInteractive: true }).catch(() => ({ tabId, text: "", interactive: [] }));
  const loginRequired = /accounts\.google\.com|\/signin/i.test(String(tab.url || ""))
    || /\b(sign in|accedi|verifica la tua identità|verify it(?:'|’)s you)\b/i.test(String(snapshot.text || "").slice(0, 12000));
  if (gate || loginRequired) {
    state.tabId = tabId;
    await waitForExternalAuthChallenge(state, gate?.reason || "login_required", { tabId, url: tab.url, title: tab.title, selector: gate?.selector || "", mode: step.mode });
  }
  assertSearchConsolePropertyAccess(await chrome.tabs.get(tabId));
  const propertySelection = await ensureSearchConsoleProperty(tabId, step);
  await saveSearchConsoleSession(tabId, step).catch(() => {});

  // Property selection can route the SPA back to Overview/Performance. Restore
  // the exact requested surface before collecting or verifying it.
  if (["sitemaps", "search_analytics"].includes(step.mode)) {
    const desiredSurface = searchConsoleUrl(step.mode, step);
    const activeSurface = await chrome.tabs.get(tabId);
    if (shouldNavigateSearchConsole(String(activeSurface.url || ""), desiredSurface, step.mode)) {
      await chrome.tabs.update(tabId, { url: desiredSurface });
      await waitForTab(tabId, "interactive", 25000).catch(() => {});
      await sleep(500);
    }
  }
  await assertTargetBinding(tabId, { ...step, expectedOrigin: origin }, state, { allowNavigationTransition: false });
  assertSearchConsolePropertyAccess(await chrome.tabs.get(tabId));

  let dateRange = null;
  if (step.mode === "search_analytics") dateRange = await applySearchConsoleDateRange(tabId, step);

  let structuredInspection = null;
  let inspectionGeneration = null;
  if ((["url_inspection", "request_indexing"].includes(step.mode) || step.request_indexing === true) && (step.inspection_url || step.inspectionUrl)) {
    const target = String(step.inspection_url || step.inspectionUrl);
    const inspectionStep = { ...step, filter: { ...(step.filter && typeof step.filter === "object" ? step.filter : {}), inspectionUrl: target } };
    inspectionGeneration = await beginGscCollectionGeneration(tabId, inspectionStep, "url_inspection");
    const submitInspection = async () => {
      const candidates = [
        { role: "textbox", name: "inspect" }, { role: "textbox", name: "controlla" },
        { role: "textbox", name: "ispeziona" },
        { selector: "input[placeholder*='URL' i]" }, { selector: "input[aria-label*='URL' i]" },
      ];
      for (const candidate of candidates) {
        try {
          await runNativeElementAction(tabId, "fill", { ...candidate, value: target });
          await runNativeElementAction(tabId, "press", { ...candidate, key: "Enter" });
          return true;
        } catch { /* next deterministic selector */ }
      }
      return false;
    };
    if (!(await submitInspection())) throw codedError("search_console_inspection_field_missing", "Campo Ispezione URL non individuato nella pagina Search Console.");
    const timeoutMs = Math.max(5000, Math.min(30000, Number(step.inspection_timeout_ms || 18000)));
    let deadline = Date.now() + timeoutMs;
    while (Date.now() < deadline) {
      await sleep(900);
      structuredInspection = await extractStructuredSearchConsoleInspection(tabId, inspectionGeneration);
      if (structuredInspection.data_verified) break;
    }
    if (!structuredInspection?.data_verified) {
      // One deterministic recovery only. Do not silently accept the generic
      // Introduction panel as a successful URL Inspection result.
      const desired = searchConsoleUrl("url_inspection", step);
      await chrome.tabs.update(tabId, { url: desired });
      await waitForTab(tabId, "interactive", 25000).catch(() => {});
      inspectionGeneration = await beginGscCollectionGeneration(tabId, inspectionStep, "url_inspection");
      if (await submitInspection()) {
        deadline = Date.now() + Math.min(timeoutMs, 12000);
        while (Date.now() < deadline) {
          await sleep(900);
          structuredInspection = await extractStructuredSearchConsoleInspection(tabId, inspectionGeneration);
          if (structuredInspection.data_verified) break;
        }
      }
    }
  }

  let indexingRequest = null;
  if (step.mode === "request_indexing" || step.request_indexing === true) indexingRequest = await requestSearchConsoleIndexing(tabId, step, structuredInspection);
  if (step.mode === "search_analytics") await sleep(Math.max(500, Math.min(3500, Number(step.settle_ms || 1500))));
  const finalSnapshot = await runDomAction(tabId, "page_snapshot", { includeInteractive: true });
  const currentTab = await chrome.tabs.get(tabId);
  await updateOwnedTab(tabId, { url: currentTab.url, title: currentTab.title, taskId: state.taskId, expectedOrigin: origin });
  await saveSearchConsoleSession(tabId, step, currentTab).catch(() => {});
  await bindTabAffinity(state, tabId, `search_console_${step.mode}`);
  const structuredMetrics = step.mode === "search_analytics"
    ? await collectSearchConsoleDimensions(tabId, step)
    : null;
  const completedGeneration = gscCollectionGenerations.get(Number(tabId)) || inspectionGeneration || null;
  const result = {
    tabId,
    mode: step.mode,
    provider: "prstudio_browser_agent_same_profile",
    collector: structuredMetrics ? "gsc_dimension_session_v4" : "browser_composite",
    loginManagedByUser: true,
    url: finalSnapshot.url,
    title: finalSnapshot.title,
    text: finalSnapshot.text,
    interactive: finalSnapshot.interactive,
    structuredMetrics,
    propertySelection,
    dateRange,
    structuredInspection,
    collectionGeneration: completedGeneration ? { generationId: completedGeneration.generationId, collectionFingerprint: completedGeneration.collectionFingerprint } : null,
    inspection: structuredInspection || undefined,
    indexingRequest: indexingRequest || undefined,
    rows: structuredMetrics?.rows || undefined,
    row_count: structuredMetrics?.row_count ?? undefined,
    verified: (["url_inspection", "request_indexing"].includes(step.mode) || step.request_indexing === true)
      ? Boolean(structuredInspection?.data_verified) && (!(step.mode === "request_indexing" || step.request_indexing === true) || Boolean(indexingRequest?.verified))
      : (step.mode === "search_analytics"
        ? Boolean(structuredMetrics?.dimension_integrity?.status === "verified") && Boolean(dateRange?.verified ?? true)
        : (step.mode === "sitemaps"
          ? Boolean(propertySelection?.verified ?? true) && /\/search-console\/sitemaps(?:[/?#]|$)/i.test(String(finalSnapshot.url || "")) && /sitemap/i.test(`${finalSnapshot.title || ""} ${String(finalSnapshot.text || "").slice(0, 12000)}`)
          : Boolean(propertySelection?.verified ?? true))),
  };
  clearGscCollectionGeneration(tabId, completedGeneration);
  return result;
}

function wildcardMatch(value, pattern) {
  return matchLiteralWildcard(String(value || "").toLowerCase(), String(pattern || "*").toLowerCase());
}

function cdpHeaders(headers = {}) {
  if (Array.isArray(headers)) return headers.map((item) => ({ name: String(item.name || ""), value: String(item.value || "") }));
  return Object.entries(headers || {}).map(([name, value]) => ({ name, value: String(value) }));
}

function base64Utf8(value) {
  const bytes = new TextEncoder().encode(String(value || ""));
  let binary = "";
  for (const byte of bytes) binary += String.fromCharCode(byte);
  return btoa(binary);
}

async function handlePausedRequest(tabId, params) {
  const rules = routeRules.get(tabId) || [];
  const requestUrl = String(params?.request?.url || "");
  const rule = [...rules].reverse().find((candidate) => wildcardMatch(requestUrl, candidate.pattern || "*"));
  if (!rule) {
    await cdp(tabId, "Fetch.continueRequest", { requestId: params.requestId });
    return;
  }
  if (rule.mode === "abort") {
    await cdp(tabId, "Fetch.failRequest", { requestId: params.requestId, errorReason: rule.errorReason || "BlockedByClient" });
    return;
  }
  if (rule.mode === "mock") {
    await cdp(tabId, "Fetch.fulfillRequest", {
      requestId: params.requestId,
      responseCode: Number(rule.status || 200),
      responsePhrase: rule.statusText || undefined,
      responseHeaders: cdpHeaders(rule.headers || { "content-type": "application/json" }),
      body: base64Utf8(rule.body || ""),
    });
    return;
  }
  if (rule.mode === "modify") {
    const request = params.request || {};
    await cdp(tabId, "Fetch.continueRequest", {
      requestId: params.requestId,
      url: rule.url || request.url,
      method: rule.method || request.method,
      postData: rule.postData ?? request.postData,
      headers: cdpHeaders(rule.headers || Object.fromEntries((request.headers || []).map?.((item) => [item.name, item.value]) || Object.entries(request.headers || {}))),
    });
    return;
  }
  await cdp(tabId, "Fetch.continueRequest", { requestId: params.requestId });
}

function harFromEvents(events = []) {
  const byId = new Map();
  for (const event of events) {
    const id = event?.params?.requestId;
    if (!id) continue;
    const current = byId.get(id) || { requestId: id };
    if (event.method === "Network.requestWillBeSent") {
      current.startedDateTime = new Date((event.at || Date.now())).toISOString();
      current.request = event.params.request || {};
      current.documentURL = event.params.documentURL || "";
      current.type = event.params.type || "";
    } else if (event.method === "Network.responseReceived") {
      current.response = event.params.response || {};
    } else if (event.method === "Network.loadingFinished") {
      current.encodedDataLength = event.params.encodedDataLength || 0;
      current.finished = true;
    } else if (event.method === "Network.loadingFailed") {
      current.failure = { errorText: event.params.errorText || "", canceled: Boolean(event.params.canceled), blockedReason: event.params.blockedReason || "" };
    }
    byId.set(id, current);
  }
  return [...byId.values()].slice(-1000);
}

async function fetchInOwnedPage(tabId, args = {}) {
  await assertOwnedTab(tabId);
  const url = validateNavigationUrl(args.url);
  const tab = await chrome.tabs.get(tabId);
  const tabOrigin = new URL(validateNavigationUrl(tab.url || "")).origin;
  if (new URL(url).origin !== tabOrigin) {
    throw codedError("fetch_cross_origin_forbidden", "Il fetch autenticato è limitato all'origine della scheda agente.", { tabId, tabOrigin, requestOrigin: new URL(url).origin });
  }
  const timeoutMs = boundedRuntimeTimeout(args.timeout_ms ?? args.timeout, 8_000, 10_000);
  const injection = chrome.scripting.executeScript({
    target: { tabId, allFrames: false },
    func: async (request) => {
      const timeoutMs = Math.max(250, Math.min(10_000, Number(request.timeoutMs || 8_000)));
      const controller = new AbortController();
      let timedOut = false;
      const timer = setTimeout(() => { timedOut = true; controller.abort("prstudio_page_fetch_timeout"); }, timeoutMs);
      try {
        const response = await fetch(request.url, {
          method: request.method || "GET",
          headers: request.headers || {},
          body: ["GET", "HEAD"].includes(String(request.method || "GET").toUpperCase()) ? undefined : request.body,
          credentials: "same-origin",
          cache: request.cache || "no-store",
          redirect: "error",
          signal: controller.signal,
        });
        const text = await response.text();
        return {
          ok: response.ok,
          status: response.status,
          statusText: response.statusText,
          url: response.url,
          redirected: response.redirected,
          headers: Object.fromEntries(response.headers.entries()),
          text: text.slice(0, Number(request.maxBytes || 1000000)),
          truncated: text.length > Number(request.maxBytes || 1000000),
        };
      } catch (error) {
        if (timedOut || controller.signal.aborted) return { __prstudioError: "PAGE_FETCH_TIMEOUT", timeoutMs };
        throw error;
      } finally {
        clearTimeout(timer);
      }
    },
    args: [{
      url, method: args.method || "GET", headers: args.headers || {}, body: args.body ?? args.post_data,
      credentials: "same-origin", cache: args.cache || "no-store", redirect: "error",
      maxBytes: Math.max(1, Math.min(5000000, Number(args.max_bytes || 1000000))), timeoutMs,
    }],
  });
  const results = await promiseWithTimeout(
    injection,
    timeoutMs,
    () => codedError("PAGE_FETCH_TIMEOUT", `Fetch pagina oltre ${timeoutMs} ms.`, { tabId, timeoutMs, url }),
  );
  const result = results?.[0]?.result || {};
  if (result?.__prstudioError === "PAGE_FETCH_TIMEOUT") throw codedError("PAGE_FETCH_TIMEOUT", `Fetch pagina oltre ${timeoutMs} ms.`, { tabId, timeoutMs, url });
  return { tabId, ...result };
}

async function extractLinks(tabId) {
  await assertOwnedTab(tabId);
  const results = await chrome.scripting.executeScript({
    target: { tabId },
    func: () => [...document.querySelectorAll("a[href]")].map((anchor) => ({
      url: anchor.href,
      text: String(anchor.innerText || anchor.getAttribute("aria-label") || "").replace(/\s+/g, " ").trim().slice(0, 300),
      rel: anchor.rel || "",
      target: anchor.target || "",
    })).filter((item) => /^https?:/i.test(item.url)),
  });
  const links = results?.[0]?.result || [];
  const unique = [];
  const seen = new Set();
  for (const link of links) {
    if (seen.has(link.url)) continue;
    seen.add(link.url);
    unique.push(link);
  }
  return unique;
}

function summarizePreciseJsCoverage(result = []) {
  const mergeLength = (ranges = []) => {
    const rows = ranges.filter((row) => Number(row?.count || 0) > 0 && Number(row?.endOffset || 0) > Number(row?.startOffset || 0))
      .map((row) => [Number(row.startOffset), Number(row.endOffset)]).sort((a, b) => a[0] - b[0]);
    let total = 0, start = null, end = null;
    for (const [a, b] of rows) {
      if (start === null) { start = a; end = b; continue; }
      if (a <= end) end = Math.max(end, b);
      else { total += end - start; start = a; end = b; }
    }
    if (start !== null) total += end - start;
    return total;
  };
  const scripts = [];
  let totalBytesApprox = 0, usedBytesApprox = 0;
  for (const script of Array.isArray(result) ? result : []) {
    let total = 0;
    const executed = [];
    for (const fn of Array.isArray(script?.functions) ? script.functions : []) {
      for (const range of Array.isArray(fn?.ranges) ? fn.ranges : []) {
        total = Math.max(total, Number(range?.endOffset || 0));
        if (Number(range?.count || 0) > 0) executed.push(range);
      }
    }
    if (total <= 0) continue;
    const used = Math.min(total, mergeLength(executed));
    const row = {
      url: publicUrl(script?.url || ""),
      totalBytesApprox: total,
      usedBytesApprox: used,
      unusedBytesApprox: Math.max(0, total - used),
      unusedPercent: total ? Math.round((Math.max(0, total - used) / total) * 10000) / 100 : 0,
    };
    scripts.push(row); totalBytesApprox += total; usedBytesApprox += used;
  }
  scripts.sort((a, b) => b.unusedBytesApprox - a.unusedBytesApprox);
  return {
    measurement: "cdp_profiler_precise_coverage_across_checkout_reload",
    totalBytesApprox, usedBytesApprox,
    unusedBytesApprox: Math.max(0, totalBytesApprox - usedBytesApprox),
    unusedPercent: totalBytesApprox ? Math.round(((totalBytesApprox - usedBytesApprox) / totalBytesApprox) * 10000) / 100 : 0,
    scripts: scripts.slice(0, 100), count: scripts.length,
  };
}

async function checkoutRuntimeState(tabId) {
  const rows = await chrome.scripting.executeScript({
    target: { tabId, frameIds: [0] }, world: "MAIN",
    func: () => {
      const text = String(document.body?.innerText || "").replace(/\s+/g, " ").trim();
      const visible = (el) => Boolean(el && (el.getClientRects?.().length || 0) > 0 && getComputedStyle(el).visibility !== "hidden");
      const selectors = ["form.checkout", ".woocommerce-checkout", "#order_review", ".wc-block-checkout"];
      const checkoutMarkers = selectors.filter((selector) => document.querySelector(selector));
      const rows = [...document.querySelectorAll(".woocommerce-checkout-review-order-table .cart_item, .wc-block-components-order-summary-item, form.checkout .cart_item")];
      const paymentInputs = [...document.querySelectorAll('input[name="payment_method"]')];
      const paymentGateways = paymentInputs.map((input) => ({
        id: String(input.value || input.id || ""), checked: Boolean(input.checked), visible: visible(input),
        label: String(document.querySelector(`label[for="${CSS.escape(input.id || "")}"]`)?.textContent || "").replace(/\s+/g, " ").trim().slice(0, 200),
      })).filter((item) => item.id);
      const placeOrder = document.querySelector("#place_order, button[name=woocommerce_checkout_place_order], .wc-block-components-checkout-place-order-button");
      const cookies = Object.fromEntries(String(document.cookie || "").split(/;\s*/).filter(Boolean).map((part) => {
        const at = part.indexOf("="); return at < 0 ? [part, ""] : [part.slice(0, at), decodeURIComponent(part.slice(at + 1))];
      }));
      const rawCount = cookies.woocommerce_items_in_cart;
      const cookieItemCount = rawCount === undefined || rawCount === "" || !Number.isFinite(Number(rawCount)) ? null : Number(rawCount);
      const emptySignals = [".cart-empty", ".wc-block-cart__empty-cart__title", ".woocommerce-info"].map((selector) => document.querySelector(selector))
        .filter(Boolean).map((el) => String(el.textContent || "").replace(/\s+/g, " ").trim()).filter((value) => /cart.*empty|carrello.*vuoto|no products|nessun prodotto/i.test(value));
      const params = globalThis.wc_checkout_params || null;
      return {
        url: location.href, title: document.title, readyState: document.readyState,
        checkoutMarkers, renderedCheckout: checkoutMarkers.length > 0 && !emptySignals.length,
        domItemCount: rows.length, cookieItemCount,
        paymentGateways, placeOrderPresent: visible(placeOrder),
        emptySignals: emptySignals.slice(0, 10),
        wcCheckoutRuntime: Boolean(params), wcAjaxUrl: String(params?.wc_ajax_url || ""), jqueryAvailable: Boolean(globalThis.jQuery),
        bodyExcerpt: text.slice(0, 2000),
      };
    },
  });
  const state = rows?.[0]?.result || {};
  const cookieCount = state.cookieItemCount;
  state.sessionMismatch = cookieCount !== null && ((cookieCount === 0 && Number(state.domItemCount || 0) > 0) || (cookieCount > 0 && Number(state.domItemCount || 0) === 0));
  state.staleSessionDetected = Boolean(state.sessionMismatch);
  state.sessionConsistent = !state.sessionMismatch;
  return state;
}

async function checkoutCoreWebVitals(tabId) {
  await chrome.scripting.executeScript({ target: { tabId, frameIds: [0] }, world: "MAIN", files: ["lib/web-vitals-runtime.js"] }).catch(() => null);
  await abortableSleep(250);
  const rows = await chrome.scripting.executeScript({
    target: { tabId, frameIds: [0] }, world: "MAIN",
    func: () => globalThis.__PRSTUDIO_WEB_VITALS__?.snapshot?.() || { source: "collector_unavailable", metrics: { LCP: null, CLS: null, INP: null } },
  });
  return rows?.[0]?.result || { source: "collector_no_result", metrics: { LCP: null, CLS: null, INP: null } };
}

async function triggerCheckoutAjaxUpdate(tabId) {
  const startedAt = Date.now();
  const rows = await chrome.scripting.executeScript({
    target: { tabId, frameIds: [0] }, world: "MAIN",
    func: () => {
      if (!globalThis.jQuery || !globalThis.wc_checkout_params) return { attempted: false, reason: "woocommerce_checkout_runtime_unavailable" };
      globalThis.jQuery(document.body).trigger("update_checkout");
      return { attempted: true };
    },
  });
  const trigger = rows?.[0]?.result || { attempted: false, reason: "script_no_result" };
  if (!trigger.attempted) return { ...trigger, ajaxUpdateObserved: false, response: null };
  const deadline = Date.now() + 8000;
  while (Date.now() < deadline) {
    const event = (networkBuffers.get(tabId) || []).find((item) => Number(item?.at || 0) >= startedAt && item.method === "Network.responseReceived" && /(?:wc-ajax=|\/wc-ajax\/).*update_order_review/i.test(String(item.params?.response?.url || "")));
    if (event) {
      const response = event.params?.response || {};
      return { attempted: true, ajaxUpdateObserved: Number(response.status || 0) >= 200 && Number(response.status || 0) < 400, response: { url: publicUrl(response.url || ""), status: Number(response.status || 0), mimeType: response.mimeType || "" } };
    }
    await abortableSleep(100);
  }
  return { attempted: true, ajaxUpdateObserved: false, response: null, reason: "update_order_review_response_not_observed" };
}

async function runCheckoutAudit(tabId, action, args = {}) {
  await assertOwnedTab(tabId);
  await ensureHostPermissionForTab(tabId);
  const before = await checkoutRuntimeState(tabId);
  await attachDebugger(tabId);
  networkBuffers.set(tabId, []);
  await cdp(tabId, "Network.enable", {}).catch(() => {});
  await cdp(tabId, "Performance.enable", {}).catch(() => {});
  let coverageStarted = false;
  let coverageRaw = [];
  try {
    await cdp(tabId, "Profiler.enable", {});
    await cdp(tabId, "Profiler.startPreciseCoverage", { callCount: true, detailed: true });
    coverageStarted = true;
    await chrome.tabs.reload(tabId, { bypassCache: false });
    await waitForTab(tabId, "complete", boundedRuntimeTimeout(args.timeout, 45_000, 120_000));
    await abortableSleep(1200);
    coverageRaw = (await cdp(tabId, "Profiler.takePreciseCoverage", {}).catch(() => ({ result: [] }))).result || [];
  } finally {
    if (coverageStarted) await cdp(tabId, "Profiler.stopPreciseCoverage", {}).catch(() => {});
    await cdp(tabId, "Profiler.disable", {}).catch(() => {});
  }

  const after = await checkoutRuntimeState(tabId);
  const ajax = args.verify_ajax === false ? { attempted: false, ajaxUpdateObserved: null, skipped: true } : await triggerCheckoutAjaxUpdate(tabId);
  const coreWebVitals = await checkoutCoreWebVitals(tabId);
  const performanceMetrics = await cdp(tabId, "Performance.getMetrics", {}).catch(() => ({ metrics: [] }));
  const metricMap = Object.fromEntries((performanceMetrics.metrics || []).map((item) => [item.name, Number(item.value || 0)]));
  const events = networkBuffers.get(tabId) || [];
  const finished = new Map(events.filter((item) => item.method === "Network.loadingFinished").map((item) => [String(item.params?.requestId || ""), Number(item.params?.encodedDataLength || 0)]));
  const responses = events.filter((item) => item.method === "Network.responseReceived");
  let pageHost = ""; try { pageHost = new URL(after.url || "").hostname; } catch { /* ignored */ }
  const responseRows = responses.map((item) => {
    const response = item.params?.response || {}; const url = String(response.url || ""); let host = ""; try { host = new URL(url).hostname; } catch { /* ignored */ }
    return { requestId: String(item.params?.requestId || ""), url: publicUrl(url), host, status: Number(response.status || 0), mimeType: String(response.mimeType || ""), bytes: finished.get(String(item.params?.requestId || "")) || 0 };
  });
  const jsResponses = responseRows.filter((row) => /javascript|ecmascript/i.test(row.mimeType) || /\.m?js(?:$|\?)/i.test(row.url));
  const networkSummary = {
    requestCount: responseRows.length,
    transferredBytes: responseRows.reduce((sum, row) => sum + row.bytes, 0),
    javascriptRequestCount: jsResponses.length,
    javascriptTransferredBytes: jsResponses.reduce((sum, row) => sum + row.bytes, 0),
    httpErrors: responseRows.filter((row) => row.status >= 400).slice(0, 100),
    thirdPartyRequestCount: responseRows.filter((row) => pageHost && row.host && row.host !== pageHost && !row.host.endsWith(`.${pageHost}`)).length,
  };
  const jsCoverage = summarizePreciseJsCoverage(coverageRaw);
  const mainThread = {
    taskDurationMs: Math.round(Number(metricMap.TaskDuration || 0) * 1000),
    scriptDurationMs: Math.round(Number(metricMap.ScriptDuration || 0) * 1000),
    layoutDurationMs: Math.round(Number(metricMap.LayoutDuration || 0) * 1000),
    recalcStyleDurationMs: Math.round(Number(metricMap.RecalcStyleDuration || 0) * 1000),
    source: "cdp.Performance.getMetrics",
  };
  const beforeIds = new Set((before.paymentGateways || []).map((item) => item.id));
  const afterIds = new Set((after.paymentGateways || []).map((item) => item.id));
  const missingGateways = [...beforeIds].filter((id) => !afterIds.has(id));
  const gatewayRegressionDetected = beforeIds.size > 0 && missingGateways.length > 0;
  const urlLooksCheckout = /(?:\/checkout(?:\/|$)|order-pay|order-received)/i.test(String(after.url || ""));
  const redirectedToCart = /\/cart(?:\/|$)/i.test(String(after.url || "")) && !urlLooksCheckout;
  const paymentUiReady = Boolean((after.paymentGateways || []).length && after.placeOrderPresent);
  const ajaxRequired = args.verify_ajax !== false;
  const ajaxPassed = !ajaxRequired || ajax.ajaxUpdateObserved === true;
  const assertions = [
    { name: "checkout_rendered", passed: Boolean(after.renderedCheckout && urlLooksCheckout && !redirectedToCart), actual: { url: after.url, markers: after.checkoutMarkers, emptySignals: after.emptySignals } },
    { name: "session_current", passed: Boolean(after.sessionConsistent && !after.staleSessionDetected), actual: { domItemCount: after.domItemCount, cookieItemCount: after.cookieItemCount, staleSessionDetected: after.staleSessionDetected } },
    { name: "payment_gateways", passed: paymentUiReady && !gatewayRegressionDetected, actual: { paymentGateways: after.paymentGateways, placeOrderPresent: after.placeOrderPresent, missingGateways } },
    { name: "ajax_update_order_review", passed: ajaxPassed, actual: ajax },
  ];
  if (args.expected_url) assertions.push({ name: "url", passed: urlMatches(after.url, args.expected_url), expected: args.expected_url, actual: after.url });
  return {
    tabId, action, provider: "prstudio_browser_agent_same_profile", url: after.url, title: after.title,
    assertions, passed: assertions.every((item) => item.passed),
    checkoutState: after, preReloadCheckoutState: before,
    staleSessionDetected: Boolean(after.staleSessionDetected), sessionConsistent: Boolean(after.sessionConsistent),
    paymentGateways: after.paymentGateways || [], gatewayRegressionDetected, missingGateways,
    ajaxUpdateObserved: ajax.ajaxUpdateObserved, ajaxVerification: ajax,
    networkSummary, jsCoverage, coreWebVitals, mainThread,
    evidenceMode: "reload_network_cdp_dom_session_reconciliation",
  };
}

async function runSmokeAudit(tabId, action, args = {}) {
  if (action === "playwright_checkout_smoke_test") return runCheckoutAudit(tabId, action, args);
  const snapshot = await runDomAction(tabId, "page_snapshot", { includeInteractive: true });
  const links = await extractLinks(tabId);
  const forms = snapshot.interactive.filter((item) => ["textbox", "combobox", "button"].includes(item.role));
  const assertions = [];
  if (args.expected_url) assertions.push({ name: "url", passed: urlMatches(snapshot.url, args.expected_url), expected: args.expected_url, actual: snapshot.url });
  if (args.expected_text) assertions.push({ name: "text", passed: snapshot.text.includes(String(args.expected_text)), expected: args.expected_text });
  if (!assertions.length) assertions.push({ name: "page_loaded", passed: Boolean(snapshot.url && snapshot.title !== undefined && snapshot.page?.height > 0) });
  return {
    tabId, action, provider: "prstudio_browser_agent_same_profile", url: snapshot.url, title: snapshot.title,
    assertions, passed: assertions.every((item) => item.passed), interactiveCount: snapshot.interactive.length,
    formControlCount: forms.length, linkCount: links.length,
  };
}

const robotsCache = new Map();

async function boundedRobotsBody(response) {
  const reader = response.body?.getReader();
  if (!reader) return '';
  const decoder = new TextDecoder();
  const maxBytes = 512 * 1024;
  let remaining = maxBytes;
  let output = '';
  while (remaining > 0) {
    const { done, value } = await reader.read();
    if (done) return output + decoder.decode();
    const chunk = value.subarray(0, remaining);
    output += decoder.decode(chunk, { stream: true });
    remaining -= chunk.length;
  }
  await reader.cancel();
  const lastLine = Math.max(output.lastIndexOf('\n'), output.lastIndexOf('\r'));
  return lastLine < 0 ? '' : output.slice(0, lastLine);
}

async function robotsDecisionForUrl(url, requestedTimeoutMs = 5_000) {
  let parsed;
  try { parsed = new URL(url); } catch { return { allowed: false, reason: 'robots_invalid_url', source: 'invalid_url' }; }
  const key = parsed.origin;
  let rules = robotsCache.get(key);
  const cacheTtlMs = rules?.unreachable ? 60_000 : 300_000;
  if (!rules || Date.now() - Number(rules.at || 0) > cacheTtlMs) {
    const timeoutMs = boundedRuntimeTimeout(requestedTimeoutMs, 5_000, 10_000);
    const controller = new AbortController();
    const robotsUrl = new URL('/robots.txt', parsed.origin).href;
    try {
      const response = await promiseWithTimeout(
        fetch(robotsUrl, { cache: 'no-store', credentials: 'omit', redirect: 'follow', signal: controller.signal }),
        timeoutMs,
        () => codedError('ROBOTS_FETCH_TIMEOUT', `Fetch robots.txt oltre ${timeoutMs} ms.`, { robotsUrl, timeoutMs }),
        () => controller.abort('prstudio_robots_fetch_timeout'),
      );
      if (response.status === 401 || response.status === 403 || response.status === 429 || response.status >= 500) {
        rules = { at: Date.now(), unreachable: true, status: response.status };
      } else if (response.status >= 400 && response.status <= 499) {
        // RFC 9309 §2.3.1.3: unavailable (4xx) may be treated as no restrictions.
        rules = { entries: [], at: Date.now(), unavailable: true, status: response.status };
      } else if (!response.ok) {
        rules = { at: Date.now(), unreachable: true, status: response.status };
      } else {
        const text = await promiseWithTimeout(
          boundedRobotsBody(response),
          timeoutMs,
          () => codedError('ROBOTS_BODY_TIMEOUT', `Lettura robots.txt oltre ${timeoutMs} ms.`, { robotsUrl, timeoutMs }),
          () => controller.abort('prstudio_robots_body_timeout'),
        );
        rules = { entries: parseRobotsRules(text), at: Date.now(), status: response.status };
      }
    } catch (error) {
      rules = { at: Date.now(), unreachable: true, error: serializeError(error) };
    }
    if (!robotsCache.has(key) && robotsCache.size >= 128) robotsCache.delete(robotsCache.keys().next().value);
    robotsCache.set(key, rules);
  }
  if (rules.unreachable) return { allowed: false, reason: 'robots_unreachable', source: 'robots', status: rules.status || null };
  const allowed = robotsPathAllowed(rules.entries || [], parsed.pathname + parsed.search);
  return { allowed, reason: allowed ? '' : 'robots_disallow', source: 'robots', status: rules.status || null };
}

async function robotsAllowsUrl(url, requestedTimeoutMs = 5_000) {
  return Boolean((await robotsDecisionForUrl(url, requestedTimeoutMs)).allowed);
}

// A failed observation is checkpointable only after this worker proves cleanup.
// This marker cannot arrive from task arguments or untrusted page content.
const CRAWL_CLEAN_OBSERVATION_FAILURE = Symbol("crawl-clean-observation-failure");

async function crawlWorkerPage(state, url, depth) {
  if (publicCrawlUrl(url) !== url) return { url: null, depth, accessible: false, degraded: true, reason: 'crawl_url_excluded', links: [] };
  const startedAt = performance.now();
  const windowId = await ensureAgentWindow();
  const tab = await chrome.tabs.create({ windowId, url, active: false });
  const tabId = Number(tab.id || 0);
  if (!tabId) throw codedError('crawler_tab_create_failed', `Impossibile creare il worker crawler per ${url}.`);
  let registered = false;
  try {
    const requestedOrigin = new URL(url).origin;
    await registerOwnedTab(tabId, { windowId, taskId: state?.taskId || '', expectedOrigin: requestedOrigin, url });
    registered = true;
    await waitForTab(tabId, 'complete', 45000);
    const loadedUrl = (await chrome.tabs.get(tabId)).url;
    if (!loadedUrl || new URL(loadedUrl).origin !== requestedOrigin) {
      return { url, depth, accessible: false, degraded: true, reason: 'cross_origin_redirect', links: [] };
    }
    if (!publicCrawlUrl(loadedUrl)) {
      return { url, depth, accessible: false, degraded: true, reason: 'crawl_redirect_excluded', links: [] };
    }
    if (loadedUrl !== url) {
      const robots = await robotsDecisionForUrl(loadedUrl);
      if (!robots.allowed) return { url, depth, accessible: false, degraded: true, reason: robots.reason, robots, links: [] };
    }
    const gate = await detectExternalAuthChallenge(tabId);
    if (gate) return { url, depth, accessible: false, degraded: true, reason: gate.reason || 'auth_challenge', links: [] };
    const [snapshot, links, metadata] = await Promise.all([
      runDomAction(tabId, 'page_snapshot', { includeInteractive: false }),
      extractLinks(tabId),
      extractPublicPageFallback(tabId).catch(() => null),
    ]);
    const finalUrl = String(snapshot?.url || '');
    if (!finalUrl || finalUrl !== loadedUrl || (await chrome.tabs.get(tabId)).url !== loadedUrl) {
      return { url, depth, accessible: false, degraded: true, reason: 'document_changed_during_crawl', links: [] };
    }
    return {
      url: finalUrl,
      requested_url: url,
      depth,
      title: snapshot.title || metadata?.title || '',
      text_length: String(snapshot.text || '').length,
      metadata,
      links,
      accessible: true,
      duration_ms: Math.round(performance.now() - startedAt),
    };
  } catch (error) {
    // Never replay the failed URL. Only a typed read/navigation timeout on
    // our registered tab may be recorded and carried to the next batch.
    // The finally block overrides this return if cleanup cannot be proved.
    if (!registered || !["AGENT_TAB_NAVIGATION_TIMEOUT", "PAGE_RUNTIME_ERROR"].includes(String(error?.code || ""))) throw error;
    return { url, depth, accessible: false, error: serializeError(error), links: [],
      [CRAWL_CLEAN_OBSERVATION_FAILURE]: true };
  } finally {
    const cleanupFailures = [];
    try {
      await promiseWithTimeout(chrome.tabs.remove(tabId), 5_000,
        () => codedError('CRAWLER_TAB_CLOSE_TIMEOUT', `Timeout nella chiusura del worker crawler ${tabId}.`));
      const remaining = await promiseWithTimeout(chrome.tabs.query({ windowId }), 5_000);
      if (!Array.isArray(remaining) || remaining.some(row => row.id === tabId)) {
        throw codedError("CRAWLER_TAB_CLOSE_UNVERIFIED", "Crawler tab absence was not independently verified.");
      }
    } catch (error) { cleanupFailures.push({ stage: 'tab_close', error }); }
    try { await unregisterOwnedTab(tabId); }
    catch (error) { cleanupFailures.push({ stage: "ownership_unregister", error }); }
    try { await clearTabAffinityForTab(tabId); }
    catch (error) { cleanupFailures.push({ stage: "affinity_clear", error }); }
    if (cleanupFailures.length === 1) throw cleanupFailures[0].error;
    if (cleanupFailures.length > 1) {
      throw codedError("CRAWLER_TAB_CLEANUP_FAILED", `Cleanup metadata del worker crawler ${tabId} non completato.`, {
        cleanup: cleanupFailures.map(({ stage, error }) => ({ stage, error: serializeError(error) })),
      });
    }
  }
}

async function downloadCrawlReport(bytes) {
  const chunkSize = 512 * 1024;
  if (bytes.length > 16 * chunkSize) return { complete: false, error: 'crawl_export_size_limit' };
  const directory = `RpSuite-Crawl/${crypto.randomUUID()}`;
  const filenames = [];
  const deadline = Date.now() + 20000;
  try {
    for (let offset = 0; offset < bytes.length; offset += chunkSize) {
      const chunk = bytes.subarray(offset, offset + chunkSize);
      const part = String(filenames.length + 1).padStart(3, '0');
      const filename = `${directory}/${bytes.length <= chunkSize ? 'report.json' : `report.json.part-${part}`}`;
      let binary = '';
      for (let index = 0; index < chunk.length; index += 8192) {
        binary += String.fromCharCode(...chunk.subarray(index, index + 8192));
      }
      const id = await chrome.downloads.download({ url: `data:application/octet-stream;base64,${btoa(binary)}`, filename, saveAs: false, conflictAction: 'uniquify' });
      while (true) {
        const [download] = await chrome.downloads.search({ id });
        if (download?.state === 'complete') {
          if (download.fileSize !== chunk.length) throw new Error('crawl_export_size_mismatch');
          const savedPath = String(download.filename || '').replace(/\\/g, '/');
          if (!savedPath.endsWith(`/${filename}`)) throw new Error('crawl_export_path_mismatch');
          filenames.push(download.filename);
          break;
        }
        if (download?.state === 'interrupted') throw new Error('crawl_export_interrupted');
        if (Date.now() >= deadline) throw new Error('crawl_export_timeout');
        await sleep(100);
      }
    }
    const sha256 = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes)), byte => byte.toString(16).padStart(2, '0')).join('');
    return { complete: true, filenames, bytes: bytes.length, sha256, format: 'json_utf8', concatenate_in_order: filenames.length > 1 };
  } catch (error) {
    return { complete: false, filenames, error: serializeError(error) };
  }
}

async function deliverCrawlReport(report, exportRequested) {
  const bytes = new TextEncoder().encode(JSON.stringify(report));
  const exported = exportRequested ? await downloadCrawlReport(bytes) : null;
  if (bytes.length <= 48000) return { ...report, inline_complete: true, export: exported };
  return {
    action: report.action,
    provider: report.provider,
    seed_url: report.seed_url,
    origin: report.origin,
    options: report.options,
    inventory_source: report.inventory_source,
    inventory_count: report.inventory_count,
    inventory_complete: report.inventory_complete,
    page_count: report.page_count,
    visited_count: report.visited_count,
    resumed_from_page_count: report.resumed_from_page_count,
    successful_count: report.successful_count,
    discovered_count: report.discovered_count,
    discovered_truncated: report.discovered_truncated,
    edge_count: report.edge_count,
    edges_truncated: report.edges_truncated,
    orphan_count: report.orphan_count,
    error_count: report.errors.length,
    partial: report.partial,
    crawl_scope_policy: report.crawl_scope_policy,
    scope_excluded_link_count: report.scope_excluded_link_count,
    pages: report.pages.slice(0, 8).map(page => ({ url: String(page.url).slice(0, 1024), depth: page.depth, error: page.error?.code, accessible: page.accessible, reason: page.reason })),
    report_bytes: bytes.length,
    inline_complete: false,
    export: exported,
    bounded: true,
    verified: report.verified,
  };
}

// Only a leased rendered crawl can resume. A checkpoint exists exclusively
// between fully cleaned-up batches, never while opening a tab or exporting.
// Keep same-origin checkpoints in trusted local storage so a full browser
// restart can recover one cleaned boundary after validating the server lease.
const CRAWL_BOUNDARY = 'rpsuite_crawl_boundary_v1';
const CRAWL_BOUNDARY_BYTES = 2 * 1024 * 1024;

async function confirmCrawlResumeLease(state, task) {
  const config = await getConfig();
  if (!matchesPairedIssuer(config, state) || !crawlLeaseIdentityMatches(state, task, config?.deviceId)) return false;
  const resident = state.remoteHostType === "rpconnector";
  const expiry = String(task.lease_expires_gmt || "");
  const validDate = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(expiry);
  const deadline = validDate ? Date.parse(expiry.replace(' ', 'T') + 'Z') : NaN;
  // For the resident issuer the server clock is authoritative. A locally
  // skewed clock must not reject an otherwise valid lease.
  if (!validDate || (!resident && !(deadline > Date.now()))) return false;
  const lease = await apiWithConfig(config, `/tasks/${state.taskId}/heartbeat`, {
    method: 'POST', body: { lease_token: state.leaseToken, require_unexpired: true }, timeoutMs: 10_000,
  }).catch((error) => {
    if ([403, 404, 409].includes(Number(error?.status))) return null;
    throw error;
  });
  return lease?.ok === true && lease.checked_unexpired === true &&
    (!resident || crawlLeaseIdentityMatches(state, lease, config.deviceId));
}

async function removeCrawlBoundary() {
  await chrome.storage.local.remove(CRAWL_BOUNDARY);
  if (chrome.storage.session) await chrome.storage.session.remove(CRAWL_BOUNDARY);
}

async function pruneCrawlBoundary() {
  const [stored, active] = await Promise.all([chrome.storage.local.get(CRAWL_BOUNDARY), getActiveTask()]);
  const row = stored[CRAWL_BOUNDARY];
  if (row && (!(row.expires > Date.now()) || !active?.taskId)) await chrome.storage.local.remove(CRAWL_BOUNDARY);
}

async function crawlBoundaryOwner(state) {
  if (state?.phase !== 'in_flight' || !state.taskId || !state.leaseToken
      || state.inFlight?.type !== 'contract_action' || state.inFlight.action !== 'playwright_link_crawl'
      || !state.inFlight.digest || !state.inFlight.attemptId) return null;
  return sha256Text(JSON.stringify([state.taskId, state.leaseToken, state.remoteHostType,
    state.jobUuid, state.objectiveId, state.idempotencyKey, state.stepIndex, state.inFlight.digest]));
}

async function readCrawlBoundary(state) {
  const owner = await crawlBoundaryOwner(state);
  if (!owner) return null;
  const row = (await chrome.storage.local.get(CRAWL_BOUNDARY))[CRAWL_BOUNDARY] ||
    (await chrome.storage.session.get(CRAWL_BOUNDARY))[CRAWL_BOUNDARY];
  if (!row || row.owner !== owner || row.expires <= Date.now()
      || (row.attempt !== state.inFlight.attemptId && row.attempt !== state.crawlResumeAttempt)) return null;
  return row;
}

async function runAutonomousLinkCrawler(state, seedUrl, args = {}, internal = null) {
  const generation = taskExecutionGeneration;
  const checkCancellation = () => { if (state?.leaseToken) throwIfTaskAborted(generation); };
  const seed = publicCrawlUrl(validateNavigationUrl(seedUrl));
  if (!seed) throw codedError('crawl_url_excluded', 'La scansione pubblica non ammette URL amministrativi, autenticati o di azione.');
  const nested = args?.browser && typeof args.browser === 'object' && !Array.isArray(args.browser) ? args.browser : {};
  const crawlerArgs = { ...nested, ...args };
  const inventoryFromSitemap = Boolean(crawlerArgs.inventory_from_sitemap || crawlerArgs.inventoryFromSitemap || crawlerArgs.definitive_kpi || crawlerArgs.definitiveKpi);
  if (inventoryFromSitemap && !crawlerArgs.max_pages && !crawlerArgs.maxPages && !crawlerArgs.limit) crawlerArgs.max_pages = 1500;
  if (inventoryFromSitemap && crawlerArgs.max_depth === undefined && crawlerArgs.maxDepth === undefined) crawlerArgs.max_depth = 0;
  const options = boundedCrawlerOptions(crawlerArgs);
  const seedOrigin = new URL(seed).origin;
  const owner = options.maxPages > 1 ? await crawlBoundaryOwner(state) : null;
  const saved = state?.crawlResumeAttempt ? await readCrawlBoundary(state) : null;
  if (state?.crawlResumeAttempt && (!saved || saved.seed !== seed || saved.scopeVersion !== PUBLIC_CRAWL_SCOPE_VERSION)) {
    throw codedError('crawl_resume_unavailable', 'La ripresa richiede lo stesso checkpoint e la stessa pagina iniziale.');
  }
  const inventory = new Set(saved?.inventory);
  let sitemapEvidence = saved?.sitemapEvidence || null;
  let inventorySource = saved?.inventorySource || 'link_discovery';
  if (inventoryFromSitemap && !saved) {
    const candidates = [];
    if (crawlerArgs.sitemap_url || crawlerArgs.sitemapUrl) {
      const candidate = validateNavigationUrl(crawlerArgs.sitemap_url || crawlerArgs.sitemapUrl);
      if (new URL(candidate).origin !== seedOrigin) throw codedError('sitemap_origin_mismatch', 'La sitemap di inventario deve appartenere alla stessa origine della pagina iniziale.');
      candidates.push(candidate);
    }
    else {
      for (const pathname of ['/sitemap_index.xml', '/wp-sitemap.xml', '/sitemap.xml']) candidates.push(new URL(pathname, seedOrigin).href);
    }
    for (const candidate of candidates) {
      try {
        const evidence = await runAutonomousSitemapCrawler(candidate, { max_urls: options.maxPages, max_sitemaps: crawlerArgs.max_sitemaps || 100 });
        sitemapEvidence = evidence;
        if (Number(evidence?.count || 0) > 0) break;
      } catch (error) {
        sitemapEvidence = { action: 'playwright_sitemap_crawl', seed_url: candidate, count: 0, urls: [], errors: [{ url: candidate, error: serializeError(error) }], verified: false };
      }
    }
    const sitemapUrls = sitemapEvidence?.urls || [];
    const allowedSitemapUrls = [];
    let sitemapScopeExcluded = 0;
    for (const raw of sitemapUrls) {
      const target = publicCrawlUrl(raw);
      if (!target || new URL(target).origin !== seedOrigin) { sitemapScopeExcluded++; continue; }
      allowedSitemapUrls.push(target);
      if (inventory.size < options.maxPages) inventory.add(target);
    }
    if (sitemapEvidence && sitemapScopeExcluded) {
      sitemapEvidence = { ...sitemapEvidence, urls: allowedSitemapUrls, count: allowedSitemapUrls.length,
        complete: false, partial: true, scope_excluded: sitemapScopeExcluded };
    }
    if (inventory.size) inventorySource = 'same_origin_sitemap';
  }
  if (!inventory.size) inventory.add(seed);
  const queue = saved?.queue || [...inventory].map((url) => ({ url, depth: 0 }));
  const visited = new Set(saved?.visited);
  const queued = new Set([...visited, ...queue.map(item => item.url)]);
  const pages = saved?.pages || [];
  const resumedPages = internal?.sliced ? (internal.resumedPages ??= pages.length) : pages.length;
  const errors = saved?.errors || [];
  const discovered = new Set(saved?.discovered);
  const edges = saved?.edges || [];
  const edgeKeys = new Set(edges.map(edge => `${edge.source}\n${edge.target}`));
  const edgeLimit = Math.min(50000, Math.max(10000, options.maxPages * 100));
  let edgesTruncated = saved?.edgesTruncated || false;
  let discoveredTruncated = saved?.discoveredTruncated || false;
  let scopeExcludedLinks = saved?.scopeExcludedLinks || 0;
  let currentConcurrency = saved?.currentConcurrency || options.concurrency;
  const concurrencyHistory = saved?.concurrencyHistory || [{ at: Date.now(), concurrency: currentConcurrency, reason: 'initial' }];
  let checkpointEnabled = Boolean(owner);

  while (queue.length && visited.size < options.maxPages) {
    checkCancellation();
    if (checkpointEnabled) {
      // Fail before dispatch if Chrome cannot invalidate the replay marker.
      await removeCrawlBoundary();
      delete state.crawlResumeAttempt;
    }
    checkCancellation();
    const batch = [];
    while (queue.length && batch.length < currentConcurrency && visited.size < options.maxPages) {
      const item = queue.shift();
      if (!item || visited.has(item.url)) continue;
      if (publicCrawlUrl(item.url) !== item.url || (!options.allowCrossOrigin && new URL(item.url).origin !== seedOrigin)) {
        scopeExcludedLinks++;
        continue;
      }
      visited.add(item.url);
      batch.push(item);
    }
    if (!batch.length) break;
    const results = await Promise.all(batch.map(async (item) => {
      const robots = await robotsDecisionForUrl(item.url, crawlerArgs.robots_timeout_ms ?? crawlerArgs.timeout_ms ?? crawlerArgs.timeout ?? 5_000);
      if (!robots.allowed) return { ...item, accessible: false, degraded: true, reason: robots.reason || 'robots_disallow', robots, links: [] };
      checkCancellation();
      try { return await crawlWorkerPage(state, item.url, item.depth); }
      catch (error) { return { ...item, error: serializeError(error), links: [] }; }
    }));
    const hardErrors = results.filter((page) => page?.error && page?.reason !== 'robots_disallow').length;
    // A verified-clean read failure remains in the visited/error inventory;
    // uncertain tab creation, ownership or cleanup still forbids a checkpoint.
    if (results.some(page => page?.error && !page[CRAWL_CLEAN_OBSERVATION_FAILURE]
        && page.reason !== 'robots_disallow')) checkpointEnabled = false;
    checkCancellation();
    const durations = results.map((page) => Number(page?.duration_ms || 0)).filter((value) => value > 0);
    const avgDuration = durations.length ? durations.reduce((sum, value) => sum + value, 0) / durations.length : 0;
    const errorRate = results.length ? hardErrors / results.length : 0;
    const previousConcurrency = currentConcurrency;
    if (errorRate >= 0.15 || avgDuration >= 5000) currentConcurrency = Math.max(1, currentConcurrency - 1);
    else if (errorRate === 0 && avgDuration > 0 && avgDuration < 1200 && currentConcurrency < options.concurrency) currentConcurrency += 1;
    if (currentConcurrency !== previousConcurrency) concurrencyHistory.push({ at: Date.now(), concurrency: currentConcurrency, reason: errorRate >= 0.15 ? 'error_backpressure' : (avgDuration >= 5000 ? 'latency_backpressure' : 'recovery'), error_rate: Number(errorRate.toFixed(3)), avg_duration_ms: Math.round(avgDuration) });
    for (const page of results) {
      const links = Array.isArray(page.links) ? page.links : [];
      const compact = { ...page, links: undefined, link_count: links.length };
      delete compact[CRAWL_CLEAN_OBSERVATION_FAILURE];
      pages.push(compact);
      if (page.error) errors.push({ url: page.url, error: page.error });
      if (page.accessible === false || page.error) continue;
      for (const link of links) {
        const target = publicCrawlUrl(link.url, page.url || seed);
        if (!target) { scopeExcludedLinks++; continue; }
        if (!options.allowCrossOrigin && new URL(target).origin !== seedOrigin) continue;
        if (discovered.size < edgeLimit) discovered.add(target);
        else if (!discovered.has(target)) discoveredTruncated = true;
        const source = String(page.url || page.requested_url || seed);
        const edgeKey = `${source}\n${target}`;
        if (!edgeKeys.has(edgeKey)) {
          if (edges.length < edgeLimit) {
            edgeKeys.add(edgeKey);
            edges.push({ source, target, kind: 'rendered_dom' });
          } else {
            edgesTruncated = true;
          }
        }
        if (Number(page.depth || 0) < options.maxDepth && !queued.has(target) && !visited.has(target) && queued.size < options.maxPages * 20) {
          queued.add(target);
          queue.push({ url: target, depth: Number(page.depth || 0) + 1 });
        }
      }
    }
    if (queue.length && visited.size < options.maxPages) {
      if (checkpointEnabled) {
        const checkpoint = { owner, attempt: state.inFlight.attemptId, expires: Date.now() + 30 * 60_000,
          seed, scopeVersion: PUBLIC_CRAWL_SCOPE_VERSION, scopeExcludedLinks,
          inventory: [...inventory], inventorySource, sitemapEvidence, queue, visited: [...visited],
          pages, errors, discovered: [...discovered], edges, edgesTruncated, discoveredTruncated, currentConcurrency, concurrencyHistory };
        const encoded = JSON.stringify(checkpoint);
        if (encoded.length <= CRAWL_BOUNDARY_BYTES && new TextEncoder().encode(encoded).length <= CRAWL_BOUNDARY_BYTES) {
          const storage = options.allowCrossOrigin ? chrome.storage.session : chrome.storage.local;
          try { await storage.set({ [CRAWL_BOUNDARY]: checkpoint }); }
          catch {
            await removeCrawlBoundary();
            checkpointEnabled = false;
          }
        } else checkpointEnabled = false;
      }
      if (options.delayMs) await abortableSleep(options.delayMs);
      checkCancellation();
      if (internal?.sliced) {
        const boundary = checkpointEnabled ? await readCrawlBoundary(state) : null;
        if (!boundary || boundary.pages.length !== pages.length)
          throw codedError("crawl_checkpoint_unavailable", "Cannot persist a complete crawl boundary; no unsafe retry.", { completedPages: pages.length, pendingPages: queue.length });
        return { [CRAWL_SLICE]: true, completedPages: pages.length };
      }
    }
  }

  const inbound = new Map([...inventory].map((url) => [url, 0]));
  for (const edge of edges) {
    if (inbound.has(edge.target) && edge.source !== edge.target) inbound.set(edge.target, Number(inbound.get(edge.target) || 0) + 1);
  }
  const homeUrl = new URL('/', seedOrigin).href;
  const nodes = [...inventory].map((url) => ({ url, inbound_links: Number(inbound.get(url) || 0) }));
  const orphanUrls = nodes.filter((node) => node.url !== homeUrl && node.inbound_links === 0).map((node) => node.url);
  const successfulCount = pages.filter((page) => page.accessible === true && !page.error).length;
  const partial = successfulCount < pages.length || queue.length > 0 || edgesTruncated || discoveredTruncated
      || (inventoryFromSitemap && sitemapEvidence?.complete !== true);

  const report = {
    action: 'playwright_link_crawl',
    module: 'autonomous_crawler_v2_rendered_graph',
    provider: 'prstudio_browser_agent_same_profile',
    seed_url: seed,
    origin: seedOrigin,
    options: { ...options, adaptive_concurrency: true, final_concurrency: currentConcurrency },
    concurrency_history: concurrencyHistory,
    inventory_source: inventorySource,
    inventory_count: inventory.size,
    inventory_complete: inventorySource === 'same_origin_sitemap' && sitemapEvidence?.complete === true
      && pages.filter(page => page.accessible === true && inventory.has(page.requested_url || page.url)).length === inventory.size,
    sitemap: sitemapEvidence,
    pages,
    page_count: pages.length,
    visited_count: visited.size,
    resumed_from_page_count: resumedPages,
    successful_count: successfulCount,
    partial,
    crawl_scope_policy: PUBLIC_CRAWL_SCOPE_VERSION,
    scope_excluded_link_count: scopeExcludedLinks,
    discovered_links: [...discovered],
    discovered_count: discovered.size,
    discovered_truncated: discoveredTruncated,
    edges,
    edge_count: edgeKeys.size,
    edge_limit: edgeLimit,
    edges_truncated: edgesTruncated,
    graph_semantics: 'post_hydration_rendered_dom',
    nodes,
    orphan_urls: orphanUrls,
    orphan_count: orphanUrls.length,
    kpi_runtime_links_included: true,
    errors,
    bounded: true,
    verified: successfulCount > 0 && errors.length === 0 && !partial,
  };
  return deliverCrawlReport(report, crawlerArgs.export_json === true);
}

async function parseSitemapResponse(response, maxBytes) {
  const parser = createXmlParser(true, { xmlns: true, strictEntities: true });
  const invalid = () => { throw codedError('sitemap_invalid_document', 'La struttura XML della sitemap non è valida.'); };
  const locations = [];
  let depth = 0, namespace, root, entry = false, location = null, capturing = false, missing = 0;
  parser.onerror = invalid;
  parser.ondoctype = invalid;
  parser.onopentag = node => {
    depth++;
    if (depth > 128) invalid();
    if (depth === 1) {
      if (root || !['urlset', 'sitemapindex'].includes(node.local)
          || !['', 'http://www.sitemaps.org/schemas/sitemap/0.9'].includes(node.uri)) invalid();
      namespace = node.uri;
      root = node.local;
    } else if (depth === 2) {
      entry = node.uri === namespace && node.local === (root === 'urlset' ? 'url' : 'sitemap');
      if (!entry && node.uri === namespace) invalid();
      location = null;
    } else if (depth === 3 && entry && node.uri === namespace && node.local === 'loc') {
      if (location !== null) invalid();
      capturing = true;
      location = '';
    } else if (capturing) invalid();
  };
  parser.ontext = parser.oncdata = text => {
    if (capturing) {
      location += text;
      if (location.length > 4096) invalid();
    }
  };
  parser.onclosetag = () => {
    if (depth === 3) capturing = false;
    if (depth === 2 && entry) {
      if (location?.trim()) locations.push(location.trim());
      else missing++;
      entry = false;
    }
    depth--;
  };
  const declared = Number(response.headers.get('content-length') || 0);
  const tooLarge = () => codedError('public_document_too_large', 'Sitemap beyond the allowed decoded byte budget.', { maxBytes });
  if (declared > maxBytes) throw tooLarge();
  const reader = response.body?.getReader();
  if (!reader) invalid();
  const text = new TextDecoder('utf-8', { fatal: true });
  let bytes = 0;
  try {
    while (true) {
      const { done, value } = await reader.read();
      if (done) break;
      bytes += value.byteLength;
      if (bytes > maxBytes) throw tooLarge();
      parser.write(text.decode(value, { stream: true }));
    }
    parser.write(text.decode()).close();
  } catch (error) {
    await reader.cancel().catch(() => {});
    throw error;
  } finally {
    reader.releaseLock();
  }
  if (!root) invalid();
  return { isIndex: root === 'sitemapindex', locations, missing, bytes };
}

async function readBoundedPublicText(response, maxBytes = 4 * 1024 * 1024) {
  const declared = Number(response.headers?.get?.('content-length') || 0);
  if (declared > maxBytes) throw codedError('public_document_too_large', `Documento pubblico oltre ${maxBytes} byte.`, { declared, maxBytes });
  if (!response.body?.getReader) {
    const text = await response.text();
    const bytes = new TextEncoder().encode(text).byteLength;
    if (bytes > maxBytes) throw codedError('public_document_too_large', `Documento pubblico oltre ${maxBytes} byte.`, { bytes, maxBytes });
    return text;
  }
  const reader = response.body.getReader();
  const chunks = [];
  let total = 0;
  try {
    while (true) {
      const { done, value } = await reader.read();
      if (done) break;
      total += value?.byteLength || 0;
      if (total > maxBytes) {
        await reader.cancel('prstudio_public_document_limit').catch(() => {});
        throw codedError('public_document_too_large', `Documento pubblico oltre ${maxBytes} byte.`, { bytes: total, maxBytes });
      }
      chunks.push(value);
    }
  } finally {
    reader.releaseLock?.();
  }
  const merged = new Uint8Array(total);
  let offset = 0;
  for (const chunk of chunks) { merged.set(chunk, offset); offset += chunk.byteLength; }
  return new TextDecoder('utf-8', { fatal: false }).decode(merged);
}

async function runAutonomousSitemapCrawler(seedUrl, args = {}) {
  const seed = validateNavigationUrl(seedUrl);
  const input = new URL(seed);
  if (input.username || input.password) throw codedError('sitemap_url_invalid', 'Use a sitemap URL without credentials.');
  const seedOrigin = input.origin;
  const limit = (input, fallback, maximum) => {
    const value = Number(input ?? fallback);
    return Number.isFinite(value) ? Math.max(1, Math.min(maximum, Math.trunc(value))) : fallback;
  };
  const maxSitemaps = limit(args.max_sitemaps, 25, 100);
  const paged = args.page_size !== undefined;
  const maxUrls = paged ? 50000 : limit(args.limit ?? args.max_urls, 5000, 10000);
  const maxDocumentBytes = (paged ? 50 : 4) * 1024 * 1024;
  const fetchTimeoutMs = boundedRuntimeTimeout(args.fetch_timeout_ms ?? args.timeout_ms ?? args.timeout, 8_000, 10_000);
  const crawlDeadline = Date.now() + 45_000;
  const queue = [seed];
  const queued = new Set(queue);
  const visited = new Set();
  const urls = new Set();
  const documents = [];
  const errors = [];
  let urlsTruncated = false;
  let sitemapsTruncated = false;
  let invalidLocations = 0;
  let outOfScope = 0;
  while (queue.length && visited.size < maxSitemaps && urls.size < maxUrls) {
    const remaining = crawlDeadline - Date.now();
    if (remaining < 250) break;
    const sitemapUrl = queue.shift();
    if (!sitemapUrl || visited.has(sitemapUrl)) continue;
    visited.add(sitemapUrl);
    try {
      const parsedSitemap = new URL(sitemapUrl);
      if (parsedSitemap.origin !== seedOrigin) throw codedError('sitemap_origin_mismatch', 'Sitemap fuori dall’origine iniziale.', { sitemapUrl, seedOrigin });
      const controller = new AbortController();
      const networkOperation = (async () => {
        const response = await fetch(parsedSitemap.href, { credentials: 'omit', cache: 'no-store', redirect: paged ? 'error' : 'follow', signal: controller.signal });
        const responseUrl = new URL(response.url || parsedSitemap.href);
        if (responseUrl.origin !== seedOrigin) throw codedError('sitemap_redirect_origin_mismatch', 'Redirect sitemap fuori origine bloccato.', { sitemapUrl, responseUrl: responseUrl.href, seedOrigin });
        if (!response.ok) throw codedError('sitemap_http_status', `La sitemap ha risposto con HTTP ${response.status}.`, { status: response.status });
        const parsed = await parseSitemapResponse(response, maxDocumentBytes);
        return { response, responseUrl, parsed };
      })();
      const budget = Math.min(remaining, fetchTimeoutMs);
      const { response, responseUrl, parsed } = await promiseWithTimeout(
        networkOperation,
        budget,
        () => codedError('SITEMAP_FETCH_TIMEOUT', `Fetch sitemap oltre ${budget} ms.`, { sitemapUrl, timeoutMs: budget }),
        () => controller.abort('prstudio_sitemap_fetch_timeout'),
      );
      const { isIndex, locations: locs, missing, bytes } = parsed;
      invalidLocations += missing;
      documents.push({ url: responseUrl.href, status: response.status, type: isIndex ? 'index' : 'urlset', loc_count: locs.length, bytes });
      for (const loc of locs) {
        let resolved;
        try { resolved = new URL(loc, responseUrl.href); } catch { invalidLocations++; continue; }
        if (!['http:', 'https:'].includes(resolved.protocol) || resolved.username || resolved.password) { invalidLocations++; continue; }
        if (resolved.origin !== seedOrigin) { outOfScope++; continue; }
        resolved.hash = '';
        if (isIndex) {
          if (!queued.has(resolved.href)) {
            if (queued.size >= maxSitemaps) sitemapsTruncated = true;
            else { queued.add(resolved.href); queue.push(resolved.href); }
          }
        } else {
          if (urls.size < maxUrls) urls.add(resolved.href);
          else if (!urls.has(resolved.href)) urlsTruncated = true;
        }
      }
    } catch (error) {
      errors.push({ url: sitemapUrl, error: serializeError(error) });
    }
  }
  const partial = errors.length > 0 || urlsTruncated || sitemapsTruncated || queue.length > 0 || invalidLocations > 0 || outOfScope > 0;
  const report = {
    action: 'playwright_sitemap_crawl',
    module: 'autonomous_sitemap_crawler_v2',
    seed_url: seed,
    documents,
    sitemap_count: documents.length,
    urls: [...urls],
    count: urls.size,
    errors,
    urls_truncated: urlsTruncated,
    invalid_locations: invalidLocations,
    out_of_scope_locations: outOfScope,
    sitemaps_truncated: sitemapsTruncated,
    pending_sitemaps: queue.length,
    partial,
    complete: !partial && documents.length > 0,
    bounded: true,
    verified: documents.length > 0 && !partial,
    credentials_sent: false,
    same_origin_only: true,
    max_document_bytes: maxDocumentBytes,
  };
  if (!paged) return report;
  return pageSitemapInventory(report, args, maxSitemaps);
}

async function pageSitemapInventory(report, args, maxSitemaps) {
  const { urls, documents, errors, ...summary } = report;
  const offset = args.offset ?? 0;
  const size = args.page_size;
  const expected = args.expected_fingerprint;
  if (!Number.isSafeInteger(offset) || offset < 0 || !Number.isSafeInteger(size) || size < 1 || size > 100
      || ((offset > 0 || expected != null) && (typeof expected !== 'string' || !/^[a-f0-9]{64}$/.test(expected)))) {
    throw codedError('sitemap_page_invalid', 'Supply the offset and fingerprint from the previous page.');
  }
  const inventory = [...urls].sort();
  const fingerprint = await sha256Text(JSON.stringify([summary.seed_url, summary.partial, inventory, documents,
    errors.map(row => [row.url, row.error.code])]));
  if (expected && expected !== fingerprint) throw codedError('sitemap_snapshot_changed', 'The sitemap changed between pages. Restart at offset zero.');
  if (offset > inventory.length) throw codedError('sitemap_offset_out_of_range', 'The offset is outside the sitemap inventory.');
  const page = [];
  const encoder = new TextEncoder();
  let bytes = 0;
  for (const url of inventory.slice(offset, offset + size)) {
    bytes += encoder.encode(JSON.stringify(url)).byteLength + 1;
    if (bytes > 20_000 && page.length) break;
    page.push(url);
  }
  const next = offset + page.length;
  const has_more = next < inventory.length;
  return { ...summary, verified: summary.complete, inventory_complete: summary.complete, fingerprint, offset,
    count: page.length, total: inventory.length, urls: page, has_more,
    error_count: errors.length, errors: errors.slice(0, 3).map(row => ({ url: row.url, code: row.error.code })),
    next_arguments: has_more ? { url: summary.seed_url, page_size: size, offset: next, expected_fingerprint: fingerprint,
      max_sitemaps: maxSitemaps } : null,
  };
}

async function getRuntimeSessions() {
  const stored = await chrome.storage.local.get(STORAGE_KEYS.RUNTIME_SESSIONS).catch(() => ({}));
  const value = stored?.[STORAGE_KEYS.RUNTIME_SESSIONS];
  return value && typeof value === "object" && !Array.isArray(value) ? value : {};
}

async function saveRuntimeSessions(sessions) {
  await chrome.storage.local.set({ [STORAGE_KEYS.RUNTIME_SESSIONS]: sessions || {} });
}

async function pruneRuntimeSessions() {
  const sessions = await getRuntimeSessions();
  const now = Date.now();
  let changed = false;

  for (const [id, session] of Object.entries(sessions)) {
    const tabId = Number(session?.tabId || 0);
    if (!tabId) { delete sessions[id]; changed = true; continue; }
    const expiresAt = Number(session?.expiresAt || 0);
    const timeElapsed = Boolean(expiresAt > 0 && now >= expiresAt);
    if (Boolean(session?.timeElapsed) !== timeElapsed) {
      sessions[id] = { ...session, timeElapsed, ageObservedAt: now };
      changed = true;
    }
  }

  if (changed) await saveRuntimeSessions(sessions);
  return sessions;
}

async function openRuntimeSession(tabId, type, meta = {}) {
  const sessions = await pruneRuntimeSessions();
  const id = String(meta.sessionId || `rt_${String(type || "session")}_${crypto.randomUUID()}`);
  const now = Date.now();
  // One active session of each type per tab; renew/replace only that type.
  for (const [key, row] of Object.entries(sessions)) {
    if (Number(row?.tabId || 0) === Number(tabId) && String(row?.type || "") === String(type || "")) delete sessions[key];
  }
  sessions[id] = { id, tabId: Number(tabId), type: String(type || ""), startedAt: now, expiresAt: now + RUNTIME_SESSION_TTL_MS, interruptedByWorkerRestart: false, ...meta };
  await saveRuntimeSessions(sessions);
  return sessions[id];
}

async function findRuntimeSession(tabId, type, requestedId = "") {
  const sessions = await pruneRuntimeSessions();
  const wanted = String(requestedId || "");
  return Object.values(sessions).find((row) => Number(row?.tabId || 0) === Number(tabId)
    && String(row?.type || "") === String(type || "") && (!wanted || String(row.id) === wanted)) || null;
}

async function closeRuntimeSession(tabId, type, requestedId = "") {
  const sessions = await getRuntimeSessions();
  const wanted = String(requestedId || "");
  let closed = null;
  for (const [id, row] of Object.entries(sessions)) {
    if (Number(row?.tabId || 0) !== Number(tabId) || String(row?.type || "") !== String(type || "") || (wanted && String(id) !== wanted)) continue;
    closed = row; delete sessions[id];
  }
  await saveRuntimeSessions(sessions);
  return closed;
}

async function runtimeSessionTypesForTab(tabId) {
  const sessions = await pruneRuntimeSessions();
  return new Set(Object.values(sessions).filter((row) => Number(row?.tabId || 0) === Number(tabId)
    && !row.interruptedByWorkerRestart && !row.interruptedByTabReplacement).map((row) => String(row.type || "")));
}

async function forceCloseRuntimeSessions(tabId) {
  const id = Number(tabId || 0);
  if (!id) return { closed: 0, detached: false };
  const sessions = await getRuntimeSessions();
  const matching = Object.entries(sessions).filter(([, row]) => Number(row?.tabId || 0) === id);
  if (!matching.length) return { closed: 0, detached: false };

  const ownedAttachment = debuggerProtocolByTab.has(id);
  let attached = false;
  if (ownedAttachment) {
    try {
      attached = await debuggerAttached(id);
    } catch (error) {
      const now = Date.now();
      for (const [key, row] of matching) sessions[key] = {
        ...row, forceCleanupPending: true, cleanupLastAttemptAt: now, cleanupError: serializeError(error),
      };
      await saveRuntimeSessions(sessions);
      throw error;
    }
  }

  const stopFailures = [];
  if (attached && ownedAttachment) {
    const types = new Set(matching.map(([, row]) => String(row?.type || "")));
    const commands = [];
    if (types.has("trace")) commands.push(["Tracing.end", {}]);
    if (types.has("video")) commands.push(["Page.stopScreencast", {}]);
    if (types.has("js_coverage")) commands.push(["Profiler.stopPreciseCoverage", {}], ["Profiler.disable", {}]);
    if (types.has("css_coverage")) commands.push(["CSS.stopRuleUsageTracking", {}], ["CSS.disable", {}], ["DOM.disable", {}]);
    if (types.has("route")) commands.push(["Fetch.disable", {}]);
    const settled = await Promise.allSettled(commands.map(([method, params]) =>
      debuggerCommandWithTimeout(id, method, params, 5_000, "force_session_cleanup")
    ));
    settled.forEach((result, index) => {
      if (result.status === "rejected") stopFailures.push({ method: commands[index][0], error: serializeError(result.reason) });
    });
    try {
      await detachDebugger(id, "force_session_cleanup");
    } catch (error) {
      const now = Date.now();
      for (const [key, row] of matching) sessions[key] = {
        ...row, forceCleanupPending: true, cleanupLastAttemptAt: now, cleanupError: serializeError(error), stopFailures,
      };
      await saveRuntimeSessions(sessions);
      throw error;
    }
  }

  for (const [key] of matching) delete sessions[key];
  await saveRuntimeSessions(sessions);
  if (stopFailures.length) await appendLog("runtime_sessions.force_stop_degraded", { tabId: id, failures: stopFailures }).catch(() => {});
  return { closed: matching.length, detached: Boolean(attached && ownedAttachment), stopFailures };
}

async function reconcileRuntimeSessionsAfterRestart() {
  const sessions = await pruneRuntimeSessions();
  const rows = Object.values(sessions);
  if (!rows.length) return { ok: true, sessions: 0 };
  const now = Date.now();
  for (const row of rows) {
    row.interruptedByWorkerRestart = true;
    row.interruptedAt = Number(row.interruptedAt || 0) || now;
  }
  await saveRuntimeSessions(Object.fromEntries(rows.map((row) => [row.id, row])));

  const cleanupFailures = [];
  for (const tabId of [...new Set(rows.map((row) => Number(row.tabId || 0)).filter(Boolean))]) {
    try {
      if (debuggerProtocolByTab.has(tabId) && await debuggerAttached(tabId)) await detachDebugger(tabId, "service_worker_restart_session_reconcile");
      for (const row of rows) if (Number(row.tabId || 0) === tabId) {
        row.cleanupPending = false;
        delete row.cleanupLastErrorCode;
      }
    } catch (error) {
      cleanupFailures.push({ tabId, error });
      for (const row of rows) if (Number(row.tabId || 0) === tabId) {
        row.cleanupPending = true;
        row.cleanupLastAttemptAt = Date.now();
        row.cleanupLastErrorCode = String(error?.code || "runtime_session_cleanup_failed");
      }
    }
  }
  await saveRuntimeSessions(Object.fromEntries(rows.map((row) => [row.id, row])));
  await appendLog("runtime_sessions.interrupted_by_worker_restart", {
    count: rows.length, cleanupPendingTabs: cleanupFailures.map((item) => item.tabId),
  }).catch(() => {});
  if (cleanupFailures.length) {
    if (cleanupFailures.length === 1) throw cleanupFailures[0].error;
    throw codedError("RUNTIME_SESSION_RESTART_CLEANUP_FAILED", "Una o più sessioni CDP interrotte non sono state sganciate dopo il riavvio del service worker.", {
      failures: cleanupFailures.map(({ tabId, error }) => ({ tabId, code: String(error?.code || "runtime_session_cleanup_failed"), message: String(error?.message || error) })),
    });
  }
  return { ok: true, sessions: rows.length, interrupted: true, cleanupPendingTabs: [] };
}

async function assertRuntimeSessionUsable(tabId, type, requestedId = "") {
  const session = await findRuntimeSession(tabId, type, requestedId);
  if (!session) throw codedError("runtime_session_missing", `Sessione ${type} non trovata o scaduta.`, { tabId, type });
  if (session.interruptedByWorkerRestart || session.interruptedByTabReplacement) {
    await closeRuntimeSession(tabId, type, requestedId);
    const reason = session.interruptedByTabReplacement ? "tab_replaced" : "service_worker_restart";
    throw codedError("runtime_session_interrupted", `La sessione ${type} è stata interrotta (${reason}) e non può essere dichiarata completa.`, { tabId, type, sessionId: session.id, interruptedAt: session.interruptedAt || null, reason });
  }
  return session;
}

const SENSITIVE_CDP_METHODS = new Set([
  "Runtime.evaluate",
  "Page.addScriptToEvaluateOnNewDocument",
  "Storage.getCookies",
  "Network.setCookies",
  "Network.deleteCookies",

]);

async function sensitiveCdp(tabId, method, params = {}) {
  // Deliberately separate from cdp(...): raw/internal generic CDP stays denylisted.
  // This path is reachable only from a contract_action marked risk=identity and
  // Contract action allowlisting and authentication remain technical controls.
  const candidate = String(method || "");
  if (!SENSITIVE_CDP_METHODS.has(candidate)) throw codedError("sensitive_cdp_method_forbidden", `Metodo CDP sensibile non allowlisted: ${candidate}`);
  const serialized = JSON.stringify(params || {});
  if (serialized.length > 512_000) throw codedError("sensitive_cdp_params_too_large", "Parametri CDP sensibili oltre il limite.");
  await attachDebuggerIfNeeded(tabId);
  return debuggerCommandWithTimeout(tabId, candidate, params || {}, CDP_DEFAULT_TIMEOUT_MS, "sensitive_cdp_timeout");
}

async function currentTabOrigin(tabId) {
  const tab = await chrome.tabs.get(tabId);
  const url = new URL(String(tab?.url || ""));
  if (!["http:", "https:"].includes(url.protocol)) throw codedError("browser_origin_required", "L'azione richiede una pagina HTTP/HTTPS Agent-owned.");
  return { tab, origin: url.origin, url: url.href };
}

function cookieMatchesOrigin(cookie, originUrl) {
  try {
    const url = new URL(originUrl);
    const domain = String(cookie?.domain || "").replace(/^\./, "").toLowerCase();
    const host = url.hostname.toLowerCase();
    return Boolean(domain) && (host === domain || host.endsWith(`.${domain}`));
  } catch { return false; }
}

async function saveSensitiveBrowserState(state) {
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.SENSITIVE_STATES))[STORAGE_KEYS.SENSITIVE_STATES] || {};
  const id = `state-${crypto.randomUUID()}`;
  const next = { ...stored, [id]: { ...state, createdAt: Date.now() } };
  const ordered = Object.entries(next).sort((a, b) => Number(b[1]?.createdAt || 0) - Number(a[1]?.createdAt || 0)).slice(0, 20);
  await chrome.storage.local.set({ [STORAGE_KEYS.SENSITIVE_STATES]: Object.fromEntries(ordered) });
  return id;
}

async function loadSensitiveBrowserState(id) {
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.SENSITIVE_STATES))[STORAGE_KEYS.SENSITIVE_STATES] || {};
  return stored[String(id || "")] || null;
}

async function collectBrowserStorageState(tabId) {
  const { origin, url } = await currentTabOrigin(tabId);
  const cookieResult = await sensitiveCdp(tabId, "Storage.getCookies", {});
  const cookies = (cookieResult.cookies || []).filter((cookie) => cookieMatchesOrigin(cookie, url)).slice(0, 200);
  const storageResult = await chrome.scripting.executeScript({
    target: { tabId },
    func: () => ({
      localStorage: Object.fromEntries(Array.from({ length: localStorage.length }, (_, i) => localStorage.key(i)).filter(Boolean).map((key) => [key, localStorage.getItem(key)])),
      sessionStorage: Object.fromEntries(Array.from({ length: sessionStorage.length }, (_, i) => sessionStorage.key(i)).filter(Boolean).map((key) => [key, sessionStorage.getItem(key)])),
    }),
  });
  return { origin, url, cookies, storage: storageResult?.[0]?.result || { localStorage: {}, sessionStorage: {} } };
}

async function applyBrowserStorageState(tabId, supplied) {
  const { origin } = await currentTabOrigin(tabId);
  const state = supplied || {};
  if (state.origin && String(state.origin) !== origin) throw codedError("storage_state_origin_mismatch", "Lo storage state appartiene a un origin differente.", { expected: origin, supplied: state.origin });
  const cookies = Array.isArray(state.cookies) ? state.cookies.slice(0, 200) : [];
  if (cookies.length) {
    const safeCookies = cookies.filter((cookie) => cookie && typeof cookie === "object" && cookie.name && cookie.domain && cookieMatchesOrigin(cookie, origin));
    if (safeCookies.length !== cookies.length) throw codedError("storage_state_cookie_origin_mismatch", "Uno o più cookie non appartengono all'origin corrente.");
    await sensitiveCdp(tabId, "Network.setCookies", { cookies: safeCookies });
  }
  const localValues = state.storage?.localStorage && typeof state.storage.localStorage === "object" ? state.storage.localStorage : {};
  const sessionValues = state.storage?.sessionStorage && typeof state.storage.sessionStorage === "object" ? state.storage.sessionStorage : {};
  if (JSON.stringify({ localValues, sessionValues }).length > 512_000) throw codedError("storage_state_too_large", "Storage state oltre il limite.");
  await chrome.scripting.executeScript({
    target: { tabId },
    func: (localMap, sessionMap) => {
      for (const [key, value] of Object.entries(localMap)) localStorage.setItem(key, String(value ?? ""));
      for (const [key, value] of Object.entries(sessionMap)) sessionStorage.setItem(key, String(value ?? ""));
      return { localStorageKeys: Object.keys(localMap).length, sessionStorageKeys: Object.keys(sessionMap).length };
    },
    args: [localValues, sessionValues],
  });
  return collectBrowserStorageState(tabId);
}

const PERMISSION_CONTENT_SETTING_MAP = Object.freeze({
  geolocation: "location",
  location: "location",
  notifications: "notifications",
  camera: "camera",
  microphone: "microphone",
  "clipboard-read": "clipboard",
  "clipboard-write": "clipboard",
  "clipboard-sanitized-write": "clipboard",
  clipboard: "clipboard",
  "automatic-downloads": "automaticDownloads",
  automaticdownloads: "automaticDownloads",
  popups: "popups",
});

function contentSettingPatternForOrigin(origin) {
  let parsed;
  try { parsed = new URL(String(origin || "")); } catch { throw codedError("permission_origin_invalid", "Origin HTTP/HTTPS valido obbligatorio per i permessi Chrome."); }
  if (!["http:", "https:"].includes(parsed.protocol)) throw codedError("permission_origin_unsupported", "I permessi contentSettings sono applicati solo a origin HTTP/HTTPS.", { origin: String(origin || "") });
  return `${parsed.protocol}//${parsed.host}/*`;
}

async function setExtensionManagedPermissions(origin, permissions = []) {
  const requested = [...new Set((permissions || []).map((name) => String(name || "").trim().toLowerCase()).filter(Boolean))];
  const unsupported = requested.filter((name) => !PERMISSION_CONTENT_SETTING_MAP[name]);
  if (unsupported.length) throw codedError("permission_type_unsupported_by_chrome_extension_api", `Permessi non rappresentabili tramite chrome.contentSettings: ${unsupported.join(", ")}`, { unsupported, supported: Object.keys(PERMISSION_CONTENT_SETTING_MAP) });
  const pattern = contentSettingPatternForOrigin(origin);
  const settingNames = [...new Set(requested.map((name) => PERMISSION_CONTENT_SETTING_MAP[name]))];
  for (const settingName of settingNames) {
    const setting = chrome.contentSettings?.[settingName];
    if (!setting?.set) throw codedError("content_setting_api_unavailable", `chrome.contentSettings.${settingName} non disponibile.`, { settingName });
    await setting.set({ primaryPattern: pattern, setting: "allow", scope: "regular" });
  }
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.PERMISSION_SETTINGS).catch(() => ({})))?.[STORAGE_KEYS.PERMISSION_SETTINGS] || {};
  const touched = [...new Set([...(stored.settingNames || []), ...settingNames])].slice(0, 32);
  await chrome.storage.local.set({ [STORAGE_KEYS.PERMISSION_SETTINGS]: { settingNames: touched, updatedAt: Date.now() } });
  return { origin: String(origin), pattern, permissions: requested, settingNames, verified: true, transport: "chrome.contentSettings" };
}

async function clearExtensionManagedPermissions() {
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.PERMISSION_SETTINGS).catch(() => ({})))?.[STORAGE_KEYS.PERMISSION_SETTINGS] || {};
  const settingNames = [...new Set((stored.settingNames || []).map(String).filter(Boolean))];
  for (const settingName of settingNames) {
    const setting = chrome.contentSettings?.[settingName];
    if (setting?.clear) await setting.clear({ scope: "regular" });
  }
  await chrome.storage.local.remove(STORAGE_KEYS.PERMISSION_SETTINGS);
  return { settingNames, reset: true, verified: true, scope: "extension_managed_rules", transport: "chrome.contentSettings" };
}

const DOWNLOAD_LEDGER_MAX = 200;
const DOWNLOAD_ARM_MAX = 100;
const DOWNLOAD_ARM_TTL_MS = 120_000;

async function persistDownloadLedgerPatch(downloadId, patch = {}) {
  const id = Number(downloadId || 0);
  if (!id) return;
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.DOWNLOAD_LEDGER).catch(() => ({})))?.[STORAGE_KEYS.DOWNLOAD_LEDGER];
  const ledger = Array.isArray(stored) ? stored : [];
  const existingIndex = ledger.findIndex((row) => Number(row?.id || 0) === id);
  const previous = existingIndex >= 0 ? ledger[existingIndex] : { id };
  const row = { ...previous, ...patch, id, updatedAt: Date.now() };
  if (existingIndex >= 0) ledger.splice(existingIndex, 1);
  ledger.push(row);
  await chrome.storage.local.set({ [STORAGE_KEYS.DOWNLOAD_LEDGER]: ledger.slice(-DOWNLOAD_LEDGER_MAX) });
  const tabId = Number(row.tabId || 0);
  if (tabId) pushBuffer(downloadBuffers, tabId, { method: "chrome.downloads", params: row, at: Date.now() }, 500);
}

async function loadDownloadArms() {
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.DOWNLOAD_ARMS).catch(() => ({})))?.[STORAGE_KEYS.DOWNLOAD_ARMS];
  const rows = stored && typeof stored === "object" && !Array.isArray(stored) ? stored : {};
  const now = Date.now();
  const pruned = Object.fromEntries(Object.entries(rows).filter(([, arm]) => Number(arm?.expiresAt || 0) > now && arm?.status !== "completed"));
  if (Object.keys(pruned).length !== Object.keys(rows).length) {
    await chrome.storage.local.set({ [STORAGE_KEYS.DOWNLOAD_ARMS]: pruned });
  }
  return pruned;
}

async function saveDownloadArms(arms) {
  const ordered = Object.entries(arms || {})
    .sort((a, b) => Number(b[1]?.armedAt || 0) - Number(a[1]?.armedAt || 0))
    .slice(0, DOWNLOAD_ARM_MAX);
  await chrome.storage.local.set({ [STORAGE_KEYS.DOWNLOAD_ARMS]: Object.fromEntries(ordered) });
}

async function armDownload(tabId, taskId = "", origin = "") {
  const id = Number(tabId || 0);
  if (!id) throw codedError("download_arm_tab_required", "Impossibile armare il download senza una scheda valida.");
  const now = Date.now();
  const arms = await loadDownloadArms();
  const activeForTab = Object.values(arms).filter((arm) => Number(arm?.tabId || 0) === id && ["armed", "started_cdp", "started"].includes(String(arm?.status || "")) && Number(arm?.expiresAt || 0) > now);
  if (activeForTab.length) {
    throw codedError("download_arm_already_active", "Esiste già un download armato per questa scheda; completarlo o lasciarlo scadere prima di armarne un altro.", { tabId: id, activeTokens: activeForTab.map((arm) => String(arm?.token || "")).filter(Boolean) });
  }
  // Page.downloadWillBegin is emitted on the exact debug target that initiated
  // the download. Arm that signal before the mutating click; origin alone is
  // not sufficient because two tabs can share the same portal origin.
  await attachDebugger(id);
  await cdp(id, "Page.enable", {});
  const token = `dlarm-${globalThis.crypto?.randomUUID?.() || `${id}-${now}-${Math.random().toString(36).slice(2)}`}`;
  arms[token] = {
    token, tabId: id, taskId: String(taskId || ""), origin: String(origin || ""),
    armedAt: now, expiresAt: now + DOWNLOAD_ARM_TTL_MS, status: "armed", downloadId: 0,
    correlation: "cdp_page_downloadWillBegin",
  };
  await saveDownloadArms(arms);
  return arms[token];
}

async function associateCdpDownloadWithArm(tabId, params = {}) {
  const arms = await loadDownloadArms();
  const selected = selectArmForCdpDownload(arms, tabId, params, Date.now());
  if (!selected.arm) return selected;
  const arm = { ...selected.arm };
  arm.status = "started_cdp";
  arm.cdpGuid = String(params?.guid || "");
  arm.cdpUrl = String(params?.url || "");
  arm.suggestedFilename = String(params?.suggestedFilename || "");
  arm.willBeginAt = Date.now();
  arm.startedAt = arm.willBeginAt;
  arms[arm.token] = arm;
  await saveDownloadArms(arms);
  return { arm, ambiguous: false, candidateCount: 1 };
}

async function updateCdpDownloadProgress(tabId, params = {}) {
  const id = Number(tabId || 0);
  const guid = String(params?.guid || "");
  if (!id || !guid) return { arm: null, ambiguous: false, candidateCount: 0 };
  const arms = await loadDownloadArms();
  const candidates = Object.values(arms).filter((arm) => (
    Number(arm?.tabId || 0) === id
    && String(arm?.cdpGuid || "") === guid
    && ["started_cdp", "started", "completed_cdp", "canceled_cdp"].includes(String(arm?.status || ""))
  ));
  if (candidates.length !== 1) return { arm: null, ambiguous: candidates.length > 1, candidateCount: candidates.length };
  const arm = { ...candidates[0] };
  const state = String(params?.state || "").toLowerCase();
  arm.cdpReceivedBytes = Number(params?.receivedBytes || 0);
  arm.cdpTotalBytes = Number(params?.totalBytes || 0);
  arm.cdpProgressAt = Date.now();
  if (state === "completed") {
    arm.status = "completed_cdp";
    arm.cdpCompletedAt = arm.cdpProgressAt;
  } else if (state === "canceled") {
    arm.status = "canceled_cdp";
    arm.cdpCanceledAt = arm.cdpProgressAt;
  }
  arms[arm.token] = arm;
  await saveDownloadArms(arms);
  return { arm, ambiguous: false, candidateCount: 1, state };
}

chrome.downloads.onCreated.addListener((item) => {
  // Observational ledger only. chrome.downloads.DownloadItem does not expose
  // the initiating tab, so it is not authoritative for task/tab attribution.
  // Exact ownership is carried by Page.downloadWillBegin/Page.downloadProgress
  // on the attached tab and its CDP GUID.
  persistDownloadLedgerPatch(item?.id, {
    tabId: 0, taskId: "", downloadToken: "", cdpGuid: "", cdpUrl: "",
    correlation: "unattributed_global_download",
    armAmbiguous: false, armCandidateCount: 0,
    createdAt: Date.parse(String(item?.startTime || "")) || Date.now(),
    url: String(item?.url || ""), finalUrl: String(item?.finalUrl || ""), referrer: String(item?.referrer || ""),
    filename: String(item?.filename || ""), state: String(item?.state || "in_progress"),
  }).catch(logError);
});

chrome.downloads.onChanged.addListener((delta) => {
  persistDownloadLedgerPatch(delta?.id, {
    ...(delta?.state?.current ? { state: String(delta.state.current) } : {}),
    ...(delta?.filename?.current ? { filename: String(delta.filename.current) } : {}),
    ...(delta?.url?.current ? { url: String(delta.url.current) } : {}),
    ...(delta?.finalUrl?.current ? { finalUrl: String(delta.finalUrl.current) } : {}),
    ...(delta?.endTime?.current ? { endTime: String(delta.endTime.current), completedAt: Date.parse(String(delta.endTime.current)) || Date.now() } : {}),
    ...(delta?.error?.current ? { error: String(delta.error.current) } : {}),
  }).catch(logError);
});

async function downloadForArm(tabId, token) {
  const wanted = String(token || "");
  if (!wanted) return null;
  const arms = await loadDownloadArms();
  const arm = arms[wanted] || null;
  if (!arm || Number(arm.tabId || 0) !== Number(tabId || 0)) return null;
  const stored = (await chrome.storage.local.get(STORAGE_KEYS.DOWNLOAD_LEDGER).catch(() => ({})))?.[STORAGE_KEYS.DOWNLOAD_LEDGER];
  const ledger = Array.isArray(stored) ? stored : [];
  const row = ledger
    .filter((item) => String(item?.downloadToken || "") === wanted && Number(item?.tabId || 0) === Number(tabId || 0))
    .sort((a, b) => Number(b.updatedAt || 0) - Number(a.updatedAt || 0))[0] || null;
  // A global DownloadItem has no initiating tab ID. Only the exact CDP
  // GUID or a previously bound ledger record can establish completion here.
  if (!row && String(arm.status || "") === "started_cdp") {
    return { id: Number(arm.downloadId || 0), state: "in_progress", downloadToken: wanted, tabId: Number(arm.tabId || 0), taskId: String(arm.taskId || ""), cdpGuid: String(arm.cdpGuid || ""), filename: String(arm.suggestedFilename || ""), cdpOnly: true };
  }
  if (!row && String(arm.status || "") === "canceled_cdp") {
    return { id: Number(arm.downloadId || 0), state: "interrupted", error: "cdp_download_canceled", downloadToken: wanted, tabId: Number(arm.tabId || 0), taskId: String(arm.taskId || ""), cdpGuid: String(arm.cdpGuid || ""), cdpOnly: true };
  }
  if (!row && String(arm.status || "") === "completed_cdp") {
    return { id: Number(arm.downloadId || 0), state: "complete", filename: String(arm.suggestedFilename || ""), downloadToken: wanted, tabId: Number(arm.tabId || 0), taskId: String(arm.taskId || ""), cdpGuid: String(arm.cdpGuid || ""), cdpOnly: true };
  }
  return row;
}

async function verifyCompletedDownload(row = {}) {
  const id = Number(row?.id || 0);
  if (!id || String(row?.state || "") !== "complete") return { ok: false, reason: "download_not_complete" };
  const current = (await chrome.downloads.search({ id }).catch(() => []))?.[0] || null;
  if (!current || String(current.state || "") !== "complete") return { ok: false, reason: "download_api_not_complete" };
  if (current.exists === false) return { ok: false, reason: "download_file_missing" };
  if (!String(current.filename || row.filename || "").trim()) return { ok: false, reason: "download_filename_missing" };
  return {
    ok: true,
    item: { ...row, ...current, downloadToken: row.downloadToken || "" },
    filePresent: current.exists === true ? true : null,
    contentReadbackVerified: false,
  };
}


async function waitForVisualStability(tabId, options = {}) {
  const timeoutMs = Math.max(800, Math.min(8000, Number(options.timeoutMs || options.timeout_ms || 3500)));
  const sampleMs = Math.max(80, Math.min(500, Number(options.sampleMs || options.sample_ms || 160)));
  const requiredStable = Math.max(2, Math.min(6, Number(options.stableSamples || options.stable_samples || 3)));
  const startedAt = Date.now();
  await waitForTab(tabId, "interactive", Math.min(timeoutMs, 5000)).catch(() => null);
  await chrome.scripting.executeScript({
    target: { tabId, allFrames: false },
    func: async () => {
      try { if (document.fonts?.ready) await Promise.race([document.fonts.ready, new Promise((r) => setTimeout(r, 1800))]); } catch {}
      return true;
    },
  }).catch(() => []);
  let previous = "";
  let stable = 0;
  let last = null;
  const samples = [];
  while (Date.now() - startedAt < timeoutMs) {
    const rows = await chrome.scripting.executeScript({
      target: { tabId, allFrames: false },
      func: () => {
        const de = document.documentElement;
        const body = document.body;
        const pendingStyles = [...document.querySelectorAll('link[rel~="stylesheet"]')].filter((link) => !link.sheet).length;
        const styleSheets = document.styleSheets?.length || 0;
        const rect = body?.getBoundingClientRect?.() || { width: 0, height: 0 };
        const main = document.querySelector('main,[role="main"],#main,.site-main');
        const mr = main?.getBoundingClientRect?.() || null;
        const value = {
          readyState: document.readyState,
          fonts: document.fonts?.status || "unknown",
          pendingStyles,
          styleSheets,
          width: Math.round(innerWidth), height: Math.round(innerHeight),
          scrollWidth: Math.round(de?.scrollWidth || 0), scrollHeight: Math.round(de?.scrollHeight || 0),
          bodyWidth: Math.round(rect.width || 0), bodyHeight: Math.round(rect.height || 0),
          mainTop: mr ? Math.round(mr.top) : null, mainHeight: mr ? Math.round(mr.height) : null,
        };
        value.signature = JSON.stringify(value);
        return value;
      },
    }).catch(() => []);
    last = rows?.[0]?.result || null;
    if (last) {
      samples.push({ at: Date.now(), ...last });
      if (last.signature === previous && last.pendingStyles === 0 && ["loaded", "unknown"].includes(last.fonts)) stable += 1;
      else stable = 1;
      previous = last.signature;
      if (stable >= requiredStable) break;
    }
    await sleep(sampleMs);
  }
  return { stable: stable >= requiredStable, stableSamples: stable, elapsedMs: Date.now() - startedAt, last, samples: samples.slice(-8) };
}

async function sampleTransientVisualState(tabId, durationMs = 1200) {
  const end = Date.now() + Math.max(300, Math.min(2500, Number(durationMs || 1200)));
  const samples = [];
  while (Date.now() < end) {
    const rows = await chrome.scripting.executeScript({
      target: { tabId, allFrames: false },
      func: () => {
        const main = document.querySelector('main,[role="main"],#main,.site-main');
        const header = document.querySelector('header,.site-header,#masthead');
        const r = (el) => { const x = el?.getBoundingClientRect?.(); return x ? [Math.round(x.left),Math.round(x.top),Math.round(x.width),Math.round(x.height)] : null; };
        return {
          at: performance.now(), readyState: document.readyState, fonts: document.fonts?.status || "unknown",
          pendingStyles: [...document.querySelectorAll('link[rel~="stylesheet"]')].filter((link) => !link.sheet).length,
          styleSheets: document.styleSheets?.length || 0,
          viewport: [innerWidth, innerHeight], body: [document.documentElement.scrollWidth, document.documentElement.scrollHeight],
          header: r(header), main: r(main),
        };
      },
    }).catch(() => []);
    if (rows?.[0]?.result) samples.push(rows[0].result);
    await sleep(125);
  }
  const signatures = samples.map((row) => JSON.stringify({ pendingStyles: row.pendingStyles, styleSheets: row.styleSheets, body: row.body, header: row.header, main: row.main }));
  return { samples, changed: new Set(signatures).size > 1, uniqueStates: new Set(signatures).size };
}

async function collectVisualDefects(tabId) {
  const rows = await chrome.scripting.executeScript({
    target: { tabId, allFrames: false },
    func: () => {
      const visible = (el) => { const cs=getComputedStyle(el); const r=el.getBoundingClientRect(); return cs.display!=="none" && cs.visibility!=="hidden" && Number(cs.opacity||1)>0 && r.width>1 && r.height>1; };
      const label = (el) => String(el?.getAttribute?.('aria-label') || el?.getAttribute?.('title') || el?.innerText || el?.className || el?.tagName || '').trim().slice(0,160);
      const selector = (el) => {
        if (!el) return ""; if (el.id) return `#${CSS.escape(el.id)}`;
        const cls=[...el.classList||[]].slice(0,3).map((x)=>`.${CSS.escape(x)}`).join(''); return `${el.tagName?.toLowerCase()||''}${cls}`;
      };
      const issues=[];
      const vw=innerWidth;
      for (const el of [...document.querySelectorAll('body *')].slice(0,5000)) {
        if (!visible(el)) continue;
        const r=el.getBoundingClientRect();
        if ((r.right > vw + 2 || r.left < -2) && r.width < vw * 3) {
          issues.push({type:'horizontal_overflow',selector:selector(el),label:label(el),rect:{left:Math.round(r.left),right:Math.round(r.right),width:Math.round(r.width)}});
          if (issues.length>=20) break;
        }
      }
      for (const img of [...document.images].slice(0,1000)) if (img.complete && img.naturalWidth===0) issues.push({type:'broken_image',selector:selector(img),src:String(img.currentSrc||img.src||'').slice(0,240)});
      const closeCandidates=[...document.querySelectorAll('button,[role="button"],a')].filter((el)=>visible(el) && /(?:close|chiudi|dismiss|×|✕|wishlist)/i.test(label(el))).slice(0,80);
      for (const el of closeCandidates) {
        const r=el.getBoundingClientRect(); const x=Math.max(0,Math.min(innerWidth-1,r.left+r.width/2)); const y=Math.max(0,Math.min(innerHeight-1,r.top+r.height/2));
        const top=document.elementFromPoint(x,y); if (top && top!==el && !el.contains(top)) {
          issues.push({type:'control_occluded',selector:selector(el),label:label(el),occludedBy:selector(top),occluderLabel:label(top),point:{x:Math.round(x),y:Math.round(y)},zIndex:getComputedStyle(el).zIndex,occluderZIndex:getComputedStyle(top).zIndex});
        }
      }
      return { url:location.href, title:document.title, viewport:{width:innerWidth,height:innerHeight}, horizontalOverflow:document.documentElement.scrollWidth>innerWidth+2, issues:issues.slice(0,60), issueCount:issues.length };
    },
  }).catch(() => []);
  return rows?.[0]?.result || { issues: [], issueCount: 0 };
}

async function discoverVisualJourneyUrls(tabId, baseUrl) {
  const base = new URL(String(baseUrl));
  const rows = await chrome.scripting.executeScript({
    target: { tabId, allFrames: false },
    func: (origin) => [...document.querySelectorAll('a[href]')].slice(0,3000).map((a)=>({href:a.href,text:String(a.innerText||a.getAttribute('aria-label')||'').trim().slice(0,120)})).filter((x)=>{try{return new URL(x.href).origin===origin}catch{return false}}),
    args: [base.origin],
  }).catch(() => []);
  const links = rows?.[0]?.result || [];
  const pick=(rx)=>links.find((x)=>rx.test(`${x.href} ${x.text}`))?.href || '';
  const candidates = [
    {kind:'home',url:base.href},
    {kind:'cocktail',url:pick(/cocktail/i)},
    {kind:'product',url:pick(/\/(?:prodotto|product)\//i)},
    {kind:'cart',url:pick(/\/(?:carrello|cart)(?:\/|\?|$)/i)},
    {kind:'checkout',url:pick(/\/(?:checkout|cassa)(?:\/|\?|$)/i)},
  ];
  const seen=new Set();
  return candidates.filter((row)=>{if(!row.url)return false; try{const u=new URL(row.url); if(u.origin!==base.origin)return false; u.hash=''; row.url=u.href; if(seen.has(row.url))return false;seen.add(row.url);return true}catch{return false}}).slice(0,6);
}

async function probeWishlistSidebar(tabId) {
  const opened = await chrome.scripting.executeScript({
    target: { tabId, allFrames: false },
    func: () => {
      const visible=(el)=>{const r=el.getBoundingClientRect(),s=getComputedStyle(el);return r.width>2&&r.height>2&&s.display!=="none"&&s.visibility!=="hidden"};
      const nodes=[...document.querySelectorAll('button,[role="button"],a')];
      const candidate=nodes.find((el)=>{
        if(!visible(el)) return false;
        if(el.closest('.product,.products,li.product,[data-product-id]')) return false;
        const t=`${el.getAttribute('aria-label')||''} ${el.getAttribute('title')||''} ${el.className||''} ${el.id||''}`;
        return /wishlist/i.test(t) && /(?:open|toggle|sidebar|drawer|header|wishlist)/i.test(t);
      });
      if(!candidate) return {attempted:false,reason:'safe_header_wishlist_toggle_not_found'};
      candidate.click();
      return {attempted:true,control:String(candidate.getAttribute('aria-label')||candidate.getAttribute('title')||candidate.className||'').slice(0,160)};
    },
  }).catch(() => []);
  const openResult=opened?.[0]?.result || {attempted:false};
  if(!openResult.attempted) return openResult;
  await sleep(300);
  const after = await collectVisualDefects(tabId);
  const closeOcclusions=(after.issues||[]).filter((x)=>x.type==='control_occluded' && /close|chiudi|×|✕/i.test(String(x.label||'')));
  const cleanupRows = await chrome.scripting.executeScript({
    target: { tabId, allFrames: false },
    func: () => {
      const visible=(el)=>{const r=el.getBoundingClientRect(),s=getComputedStyle(el);return r.width>2&&r.height>2&&s.display!=="none"&&s.visibility!=="hidden"};
      const candidates=[...document.querySelectorAll('button,[role="button"],a')].filter((el)=>visible(el) && /(?:close|chiudi|dismiss|×|✕)/i.test(`${el.getAttribute('aria-label')||''} ${el.getAttribute('title')||''} ${el.innerText||''} ${el.className||''}`));
      const close=candidates.find((el)=>el.closest('[class*="wishlist" i],[id*="wishlist" i],[class*="drawer" i],[class*="sidebar" i],[role="dialog"]')) || candidates[0];
      if(!close) return false; close.click(); return true;
    },
  }).catch(() => []);
  return {...openResult, closeOcclusions, issueCount:Number(after.issueCount||0), cleanupAttempted:Boolean(cleanupRows?.[0]?.result)};
}

async function captureVerifiedResponsiveScreenshot(tabId, expectedViewport, options = {}) {
  try {
    const image = await captureScreenshot(tabId, false, false, { exactViewport: true, expectedViewport, visualStrict: true, deadlineAt: options.deadlineAt || Date.now() + SCREENSHOT_CAPTURE_TIMEOUT_MS });
    return { image, exact: true, degraded: false, exactError: null };
  } catch (error) {
    const code=String(error?.code || error?.details?.code || '');
    if (code !== 'screenshot_viewport_inexact') throw error;
    // This action produces QA evidence, not a best-effort decorative screenshot.
    // A screenshot that does not match the requested viewport cannot be claimed
    // as verified, even if CSS layout metrics happen to match.
    throw codedError('RESPONSIVE_SCREENSHOT_VIEWPORT_INEXACT',
      'Screenshot non corrispondente al viewport richiesto: evidenza non utilizzabile.',
      { tabId, expectedViewport, cause: serializeError(error) });
  }
}

async function executeKnownContractAction(state, step, internal = null) {
  const action = String(step.action || "");
  const args = step.args || {};
  const gscModes = {
    search_console_status: "status",
    search_console_sites: "sites",
    search_console_search_analytics: "search_analytics",
    search_console_sitemaps: "sitemaps",
    search_console_url_inspection: "url_inspection",
    search_console_request_indexing: "request_indexing",
  };
  if (gscModes[action]) {
    return executeSearchConsoleStep(state, { type: "search_console", mode: gscModes[action], ...args });
  }
  if (!hasRuntimeContractAction(action)) {
    throw codedError("contract_executor_not_registered", `Azione avanzata non registrata nel Browser Agent 1.0.0: ${action}`, { action, executorProtocolVersion: EXECUTOR_PROTOCOL_VERSION });
  }
  let requestedTab = Number(args.tab_id || args.tabId || state.tabId || 0);

  if (isSensitiveRuntimeContractAction(action)) {
    const tabId = requestedTab || await resolveTabId(state, { type: "contract_action", action, tabId: requestedTab, args });
    await ensureHostPermissionForTab(tabId, state);
    await assertTargetBinding(tabId, { type: "contract_action", action, tabId }, state, { allowNavigationTransition: false });
    const { origin, url } = await currentTabOrigin(tabId);
    if (action === "playwright_evaluate") {
      const expression = String(args.expression ?? args.script ?? args.source ?? args.code ?? args.function ?? "");
      if (!expression.trim()) throw codedError("evaluate_expression_required", "expression/script/source/code/function obbligatorio.");
      if (expression.length > 65_536) throw codedError("evaluate_expression_too_large", "Expression oltre 64 KiB.");
      const result = await sensitiveCdp(tabId, "Runtime.evaluate", { expression, awaitPromise: true, returnByValue: true, userGesture: true });
      if (result.exceptionDetails) throw codedError("evaluate_runtime_exception", result.exceptionDetails.text || "Runtime.evaluate ha generato un'eccezione.", { exceptionDetails: result.exceptionDetails });
      return { tabId, action, origin, value: result.result?.value, type: result.result?.type || null, verified: true };
    }
    if (action === "playwright_add_init_script") {
      const source = String(args.script ?? args.source ?? "");
      if (!source.trim()) throw codedError("init_script_required", "script/source obbligatorio.");
      if (source.length > 65_536) throw codedError("init_script_too_large", "Init script oltre 64 KiB.");
      const result = await sensitiveCdp(tabId, "Page.addScriptToEvaluateOnNewDocument", { source });
      return { tabId, action, origin, identifier: result.identifier || "", verified: Boolean(result.identifier) };
    }
    if (action === "playwright_get_cookies") {
      const cookies = ((await sensitiveCdp(tabId, "Storage.getCookies", {})).cookies || []).filter((cookie) => cookieMatchesOrigin(cookie, url)).slice(0, 200);
      return { tabId, action, origin, cookies, count: cookies.length, verified: true };
    }
    if (action === "playwright_set_cookies") {
      const cookies = Array.isArray(args.cookies) ? args.cookies.slice(0, 200) : [];
      if (!cookies.length) throw codedError("cookies_required", "cookies[] obbligatorio.");
      if (cookies.some((cookie) => !cookie?.name || !cookie?.domain || !cookieMatchesOrigin(cookie, url))) throw codedError("cookie_origin_mismatch", "Tutti i cookie devono appartenere all'origin corrente.");
      await sensitiveCdp(tabId, "Network.setCookies", { cookies });
      const after = ((await sensitiveCdp(tabId, "Storage.getCookies", {})).cookies || []).filter((cookie) => cookieMatchesOrigin(cookie, url));
      const wanted = new Set(cookies.map((cookie) => `${cookie.name}|${String(cookie.domain).replace(/^\./, "")}|${cookie.path || "/"}`));
      const seen = new Set(after.map((cookie) => `${cookie.name}|${String(cookie.domain).replace(/^\./, "")}|${cookie.path || "/"}`));
      const verified = [...wanted].every((key) => seen.has(key));
      return { tabId, action, origin, requested: cookies.length, presentAfter: after.length, verified };
    }
    if (action === "playwright_clear_cookies") {
      // Never allow a tab-scoped task to erase the whole browser profile.
      if (args.all === true) {
        throw codedError("cookie_profile_scope_forbidden", "I task di una scheda possono cancellare soltanto cookie del proprio origin.");
      }      const current = ((await sensitiveCdp(tabId, "Storage.getCookies", {})).cookies || []).filter((cookie) => cookieMatchesOrigin(cookie, url));
      for (const cookie of current.slice(0, 200)) await sensitiveCdp(tabId, "Network.deleteCookies", { name: cookie.name, domain: cookie.domain, path: cookie.path || "/" });
      const remaining = ((await sensitiveCdp(tabId, "Storage.getCookies", {})).cookies || []).filter((cookie) => cookieMatchesOrigin(cookie, url));
      return { tabId, action, origin, deleted: current.length, remaining: remaining.length, verified: remaining.length === 0 };
    }
    if (action === "playwright_get_storage_state") {
      const browserState = await collectBrowserStorageState(tabId);
      const stateId = await saveSensitiveBrowserState(browserState);
      return { tabId, action, origin, stateId, cookies: browserState.cookies, storage: browserState.storage, cookieCount: browserState.cookies.length, localStorageKeys: Object.keys(browserState.storage.localStorage || {}).length, sessionStorageKeys: Object.keys(browserState.storage.sessionStorage || {}).length, verified: true };
    }
    if (action === "playwright_set_storage_state" || action === "playwright_login_with_storage_state") {
      const stateId = String(args.state_id || args.stateId || "");
      const supplied = stateId ? await loadSensitiveBrowserState(stateId) : (args.state || args.storage_state || null);
      if (!supplied) throw codedError("storage_state_required", "state_id oppure state/storage_state obbligatorio.");
      const after = await applyBrowserStorageState(tabId, supplied);
      if (action === "playwright_login_with_storage_state") {
        await chrome.tabs.reload(tabId);
        await waitForTab(tabId, "complete", boundedRuntimeTimeout(args.timeout, 45_000, 120_000));
      }
      return { tabId, action, origin, stateId: stateId || null, cookieCount: after.cookies.length, localStorageKeys: Object.keys(after.storage.localStorage || {}).length, sessionStorageKeys: Object.keys(after.storage.sessionStorage || {}).length, verified: true };
    }
    if (action === "playwright_clear_storage") {
      await chrome.scripting.executeScript({ target: { tabId }, func: () => { localStorage.clear(); sessionStorage.clear(); return true; } });
      if (args.cookies === true) {
        const current = ((await sensitiveCdp(tabId, "Storage.getCookies", {})).cookies || []).filter((cookie) => cookieMatchesOrigin(cookie, url));
        for (const cookie of current.slice(0, 200)) await sensitiveCdp(tabId, "Network.deleteCookies", { name: cookie.name, domain: cookie.domain, path: cookie.path || "/" });
      }
      const after = await collectBrowserStorageState(tabId);
      const verified = Object.keys(after.storage.localStorage || {}).length === 0 && Object.keys(after.storage.sessionStorage || {}).length === 0 && (args.cookies !== true || after.cookies.length === 0);
      return { tabId, action, origin, clearedCookies: args.cookies === true, verified };
    }
    if (action === "playwright_set_permissions") {
      const permissions = Array.isArray(args.permissions) ? args.permissions.map(String).filter(Boolean).slice(0, 50) : [];
      if (!permissions.length) throw codedError("permissions_required", "permissions[] obbligatorio.");
      return { tabId, action, ...(await setExtensionManagedPermissions(String(args.origin || origin), permissions)) };
    }
    if (action === "playwright_clear_permissions") {
      return { tabId, action, ...(await clearExtensionManagedPermissions()) };
    }
  }

  const contextActions = new Set([
    "playwright_launch_chromium", "playwright_launch_chrome", "playwright_connect_browser", "playwright_connect_over_cdp",
    "playwright_close_browser", "playwright_new_context", "playwright_close_context", "playwright_list_contexts",
  ]);
  if (contextActions.has(action)) {
    const requestedContext = String(args.context_id || args.contextId || args.browser_context_id || "");
    const requestedIsolation = args.isolated === true || args.incognito === true || args.guest === true ||
      args.require_isolation === true || args.requireIsolatedContext === true ||
      /^(?:guest|incognito|isolated|browser_context|private)$/.test(String(args.mode || args.context_mode || "").toLowerCase());
    // Native MV3 window isolation does not isolate cookies or storage.
    // Never claim a Playwright BrowserContext or accept a foreign context ID.
    if (requestedIsolation || (requestedContext && !/^shared-window-\d+$/.test(requestedContext))) {
      if (action === "playwright_close_context" && requestedContext.startsWith("guest-")) return closeGuestContext(state, requestedContext);
      throw codedError("BROWSER_CONTEXT_ISOLATION_UNAVAILABLE",
        "This executor supports shared-profile windows only; use a separately provisioned isolated browser executor for a real guest session.",
        { executed: false, mutated: false, session_isolated: false, no_fallback: true });
    }
    const currentWindow = await getAgentWindowState();
    const contextId = currentWindow ? "shared-window-" + currentWindow.windowId : null;
    if (requestedContext && requestedContext !== contextId)
      throw codedError("browser_context_not_found", "The requested context is not the current owned window.", { executed: false, mutated: false });
    if (action === "playwright_list_contexts") {
      return { action, contexts: currentWindow ? [{ context_id: contextId, windowId: currentWindow.windowId, session_isolated: false, same_profile: true }] : [],
        session_isolated: false, supports_independent_contexts: false, executed: true };
    }
    if (action === "playwright_new_context" && args.allow_shared_profile !== true) {
      throw codedError("BROWSER_CONTEXT_ISOLATION_UNAVAILABLE",
        "new_context cannot create an independent storage partition. Explicitly allow_shared_profile only when shared cookies are intended.",
        { executed: false, mutated: false, session_isolated: false, no_fallback: true });
    }
    if (["playwright_close_browser", "playwright_close_context"].includes(action)) {
      const owned = await listOwnedTabs();
      const agentTabs = owned.filter((row) => !row.adoptedExternal && currentWindow && Number(row.windowId) === Number(currentWindow.windowId));
      const cleanupFailures = [];
      for (const row of agentTabs) {
        const tabId = Number(row.tabId || 0);
        try { await forceCloseRuntimeSessions(tabId); }
        catch (error) { cleanupFailures.push({ stage: "runtime_sessions", tabId, error: serializeError(error) }); }
      }
      const agentWindowId = currentWindow?.windowId || null;
      if (!cleanupFailures.length && agentWindowId) {
        try { await chrome.windows.remove(Number(agentWindowId)); }
        catch (error) { cleanupFailures.push({ stage: "agent_window_remove", windowId: Number(agentWindowId), error: serializeError(error) }); }
      }
      if (cleanupFailures.length) {
        const first = cleanupFailures[0]?.error || {};
        throw codedError(
          cleanupFailures.length === 1 && first?.code ? String(first.code) : "BROWSER_CONTEXT_CLEANUP_FAILED",
          `Chiusura browser/context non completata: ${String(first?.message || first?.code || "errore sconosciuto")}`,
          { action, agentWindowId, agentTabs: agentTabs.map((row) => Number(row.tabId || 0)), failures: cleanupFailures },
        );
      }
      for (const row of agentTabs) {
        const tabId = Number(row.tabId || 0);
        await unregisterOwnedTab(tabId).catch(() => {});
        await clearTabAffinityForTab(tabId).catch(() => {});
      }
      await chrome.storage.local.remove([STORAGE_KEYS.AGENT_WINDOW, STORAGE_KEYS.VISUAL_SESSION]);
      return { action, mode: "dedicated_agent_window", closedAgentWindow: Boolean(agentWindowId), closedAgentTabs: agentTabs.length, closedUserTabs: false, adoptedUserTabsPreserved: true, executed: true };
    }
    const hostWindowId = await ensureAgentWindow();
    return {
      action, mode: "dedicated_agent_window", context_id: "shared-window-" + hostWindowId,
      session_isolated: false, same_profile: true, supports_independent_contexts: false,
      hostWindowId, agentWindowId: hostWindowId, tabs: (await listOwnedTabs()).filter(row => Number(row.windowId) === hostWindowId), executorProtocolVersion: EXECUTOR_PROTOCOL_VERSION,
      semanticMapping: { browser: "Chrome personale nello stesso profilo con finestra Browser Agent dedicata", context: "stesso profilo Chrome, finestra Browser Agent dedicata, isolamento per lane e registro delle schede" }, executed: true,
    };
  }

  if (action === "playwright_link_crawl") {
    let seedUrl = String(args.url || "").trim();
    if (!seedUrl) {
      if (!requestedTab) requestedTab = await resolveTabId(state, args);
      seedUrl = String((await chrome.tabs.get(requestedTab)).url || "");
    }
    return runAutonomousLinkCrawler(state, seedUrl, args, internal);
  }
  if (action === "playwright_sitemap_crawl") {
    let sitemapUrl = String(args.url || args.sitemap_url || "").trim();
    if (!sitemapUrl) {
      if (!requestedTab) requestedTab = await resolveTabId(state, args);
      sitemapUrl = new URL("/sitemap.xml", String((await chrome.tabs.get(requestedTab)).url || "")).href;
    }
    return runAutonomousSitemapCrawler(sitemapUrl, args);
  }

  if (!requestedTab) requestedTab = await resolveTabId(state, args);
  const tabId = requestedTab;
  const targetOwnership = await assertOwnedTab(tabId);
  await bindTabAffinity(state, tabId, "contract_action");
  await assertTargetBinding(tabId, { ...args, type: "contract_action", action }, state, { allowNavigationTransition: false });

  if (action === "fetch") return { action, ...(await fetchInOwnedPage(tabId, args)) };
  if (action === "create_visual_baseline") {
    // Keep viewport + capture + artifact persistence in one executor.  This
    // prevents a later screenshot task from losing emulation state or falling
    // back to the physical Chrome window.
    const sizes = (Array.isArray(args.viewports) ? args.viewports : []).filter((item) => item && Number(item.width) > 0 && Number(item.height) > 0).slice(0, 24);
    const matrix = sizes.length ? sizes : [null];
    const name = String(args.name || "default");
    const results = [];
    let emulated = false;
    let operationError = null;
    let restoreError = null;
    try {
      for (let index = 0; index < matrix.length; index += 1) {
        const size = matrix[index];
        let viewport = null;
        if (size) {
          await applyEmulation(tabId, "viewport", { width: Number(size.width), height: Number(size.height), deviceScaleFactor: Number(size.deviceScaleFactor || size.device_scale_factor || 1), mobile: Boolean(size.mobile) });
          emulated = true;
          await abortableSleep(75, taskAbortController?.signal);
          viewport = await verifiedViewportEvidence(tabId, { width: Number(size.width), height: Number(size.height) }, { failClosed: true });
        }
        const deadlineAt = Date.now() + SCREENSHOT_STEP_TIMEOUT_MS;
        const image = await captureScreenshot(tabId, args.full_page !== false, args.lazy_load !== false, {
          exactViewport: Boolean(size), expectedViewport: size ? { width: Number(size.width), height: Number(size.height) } : null, visualStrict: true,
          deadlineAt: Math.min(deadlineAt - SCREENSHOT_UPLOAD_TIMEOUT_MS, Date.now() + SCREENSHOT_CAPTURE_TIMEOUT_MS),
        });
        let hash = "";
        let artifact = null;
        try {
          hash = await sha256Text(image.dataUrl);
          artifact = await storeScreenshotArtifact(image, state, null, { deadlineAt });
        } finally { releaseScreenshotBuffer(image); }
        const label = String(size?.label || size?.name || (size ? `${size.width}x${size.height}` : "current"));
        results.push({ label, viewport, hash, artifact, width: image.width, height: image.height, captureMode: image.captureMode, fullPageComplete: image.fullPageComplete });
        await markInFlightProgress(state, { action, completedViewports: results.length, totalViewports: matrix.length, viewport: label });
      }
    } catch (error) { operationError = error; }
    finally {
      if (emulated) { try { await cdp(tabId, "Emulation.clearDeviceMetricsOverride", {}); } catch (error) { restoreError = error; } }
    }
    if (operationError && restoreError) throw codedError("VISUAL_BASELINE_OPERATION_AND_CLEANUP_FAILED", "Baseline visuale e ripristino viewport sono falliti.", { operation: serializeError(operationError), cleanup: serializeError(restoreError) });
    if (restoreError) throw restoreError;
    if (operationError) throw operationError;
    const tab = await chrome.tabs.get(tabId);
    const baselines = await getBaselines();
    for (const row of results) {
      const baselineKey = results.length > 1 ? `${name}__${row.label}` : name;
      baselines[baselineKey] = { hash: row.hash, tabId, url: tab.url, at: Date.now(), artifactId: row.artifact?.artifact_id || "", viewport: row.viewport?.actual || null };
      row.baseline = baselineKey;
    }
    await chrome.storage.local.set({ [STORAGE_KEYS.BASELINES]: baselines });
    return { tabId, action, name, captured: true, results, count: results.length, viewportRestored: emulated, url: tab.url };
  }
  if (action === "visual_diff") {
    const image = await captureScreenshot(tabId, true, true);
    let currentHash;
    try { currentHash = await sha256Text(image.dataUrl); }
    finally { releaseScreenshotBuffer(image); }
    const name = String(args.name || "default");
    const baseline = (await getBaselines())[name] || null;
    return { tabId, action, name, currentHash, baselineHash: baseline?.hash || "", equal: Boolean(baseline && baseline.hash === currentHash), method: "exact_png_sha256" };
  }
  if (action === "html_diff") {
    const current = await runDomAction(tabId, "dom_snapshot", {});
    const currentHash = await sha256Text(current.html || "");
    return { tabId, action, currentHash, expectedHash: String(args.expected_hash || ""), equal: Boolean(args.expected_hash && args.expected_hash === currentHash), htmlLength: current.html?.length || 0 };
  }

  if (["playwright_wait_for_response", "playwright_wait_for_request"].includes(action)) {
    const pattern = String(args.url || args.pattern || "*");
    const deadline = Date.now() + boundedRuntimeTimeout(args.timeout, 30_000, 120_000);
    const wantedMethod = action.endsWith("response") ? "Network.responseReceived" : "Network.requestWillBeSent";
    await attachDebugger(tabId);
    await cdp(tabId, "Network.enable", {});
    const startedAt = Date.now();
    while (Date.now() < deadline) {
      const events = networkBuffers.get(tabId) || [];
      const match = findFreshBufferedEvent(events, {
        method: wantedMethod, startedAt,
        match: (item) => wildcardMatch(item.params?.response?.url || item.params?.request?.url || "", pattern),
      });
      if (match) return { tabId, action, event: match, startedAt, waitedMs: Date.now() - startedAt };
      await abortableSleep(Math.min(100, Math.max(1, deadline - Date.now())));
    }
    throw codedError("network_wait_timeout", `Nessun evento di rete corrisponde a ${pattern}.`);
  }

  if (action === "playwright_drag_and_drop") {
    return withOwnedTabForeground(tabId, async () => {
      const source = await runDomAction(tabId, "locate", { selector: args.source || args.source_selector, text: args.source_text || "" });
      const target = await runDomAction(tabId, "locate", { selector: args.target || args.target_selector, text: args.target_text || "" });
      const sourceState = await ensureCdpElementActionable(tabId, source);
      const targetState = await ensureCdpElementActionable(tabId, target);
      if (!sourceState.actionable || !targetState.actionable) throw codedError("drag_target_not_actionable", "Origine o destinazione non azionabile.", { executed: false, requiresRegrounding: true });
      // Recheck source after scrolling the target, before sending any button press.
      const sourceHit = await validateCdpElementHitPoint(tabId, sourceState.element, sourceState.element.hitPoint || centerOfBox(sourceState.element.boundingBox));
      if (!sourceHit.verified) throw codedError("drag_target_not_actionable", "Origine non più raggiungibile dopo lo scroll.", { executed: false, requiresRegrounding: true });
      const fromBinding = await nativeInputPointForLocatedElement(tabId, sourceState.element, sourceState.element.hitPoint || centerOfBox(sourceState.element.boundingBox));
      const toBinding = await nativeInputPointForLocatedElement(tabId, targetState.element, targetState.element.hitPoint || centerOfBox(targetState.element.boundingBox));
      if (!fromBinding.ok || !toBinding.ok || fromBinding.sessionId !== toBinding.sessionId) throw codedError("drag_session_conflict", "Origine e destinazione richiedono lo stesso contesto CDP.", { executed: false, requiresRegrounding: true });
      const from = fromBinding.point, to = toBinding.point;
      const uncertainty = { tabId, action, source: sourceState.element, target: targetState.element, from, to, status: "execution_result_unverified", application_effect_verified: null, verified: false, do_not_repeat_mutation: true, readback_required_before_retry: true };
      try {
        const dispatched = await dispatchNativeCommands(tabId, dragSequence(from, to, { steps: args.steps, stepDelayMs: args.step_delay_ms }), fromBinding.sessionId || "");
        // Native event delivery does not prove the site accepted a drop.
        return { ...dispatched, ...uncertainty, executed: true, event_dispatched: true };
      } catch (error) {
        throw codedError("drag_dispatch_uncertain", String(error.message || error), { ...uncertainty, executed: null });
      }
    }, "native_drag_and_drop");
  }

  if (["playwright_set_input_files", "playwright_upload_file"].includes(action)) {
    const located = await runDomAction(tabId, "locate", { ...args, selector: args.selector || (args.targetRef || args.target_ref ? "" : "input[type=file]") });
    const files = Array.isArray(args.files) ? args.files : [args.file || args.path].filter(Boolean);
    if (!files.length || files.some(file => typeof file !== "string" || !file.trim() || file.includes("\0"))) throw codedError("file_required", "Indicare percorsi file espliciti e validi.");
    const element = located.element;
    const before = await callCdpDomPrimitive(tabId, "file_state", {}, element);
    if (before.disabled || (!before.multiple && files.length > 1)) throw codedError("file_input_contract_conflict", "Input disabilitato o selezione multipla non supportata.");
    const backendNodeId = Number(element.backendDOMNodeId || 0);
    if (!backendNodeId) throw codedError("semantic_target_stale", "Input file senza identità CDP.");
    const uncertainty = { tabId, action, element, executed: null, event_dispatched: null, application_effect_verified: null, verified: false, do_not_repeat_mutation: true, readback_required_before_retry: true, verification_scope: "file_input_selection_only" };
    try {
      // Preserve the exact node and its CDP session; never reselect in the root.
      if (element.cdpSessionId) await debuggerSessionCommandWithTimeout(tabId, element.cdpSessionId, "DOM.setFileInputFiles", { backendNodeId, files }, 10000);
      else await debuggerCommandWithTimeout(tabId, "DOM.setFileInputFiles", { backendNodeId, files }, 10000, "cdp_upload_timeout");
    } catch (error) {
      throw codedError("upload_dispatch_uncertain", String(error.message || error), uncertainty);
    }
    const after = await callCdpDomPrimitive(tabId, "file_state", {}, element).catch(() => null);
    const expected = files.map(file => file.replaceAll("\\", "/").split("/").at(-1));
    const verified = Boolean(after && after.files.length === expected.length && after.files.every((file, i) => file.name === expected[i]));
    return { ...uncertainty, executed: true, event_dispatched: true, fileCount: files.length, selectedFiles: after?.files || null, application_effect_verified: verified ? true : null, verified, status: verified ? "completed" : "execution_result_unverified", do_not_repeat_mutation: !verified, readback_required_before_retry: !verified };
  }

  if (action === "playwright_set_content") {
    const html = String(args.html ?? args.content ?? "");
    await chrome.scripting.executeScript({ target: { tabId }, func: (value) => { document.open(); document.write(value); document.close(); }, args: [html] });
    return {
      tabId, action, bytes: new TextEncoder().encode(html).length, executed: true,
      isolatedAgentTab: !Boolean(targetOwnership?.adoptedExternal),
      ownershipType: targetOwnership?.adoptedExternal ? "explicitly_adopted" : "agent_created",
    };
  }

  if (action === "playwright_start_trace") {
    traceBuffers.set(tabId, []);
    await attachDebugger(tabId);
    await cdp(tabId, "Tracing.start", { categories: String(args.categories || "devtools.timeline,v8.execute,blink.user_timing"), transferMode: "ReportEvents" });
    const session = await openRuntimeSession(tabId, "trace");
    return { tabId, action, tracing: true, sessionId: session.id, expiresAt: session.expiresAt };
  }
  if (["playwright_stop_trace", "playwright_export_trace"].includes(action)) {
    const session = await assertRuntimeSessionUsable(tabId, "trace", args.session_id || args.sessionId || "");
    await attachDebugger(tabId);
    let tracingComplete = null;
    if (action === "playwright_stop_trace") {
      const startedAt = Date.now();
      await cdp(tabId, "Tracing.end", {});
      const deadline = Date.now() + boundedRuntimeTimeout(args.timeout || args.settle_ms, 3000, 10_000);
      while (Date.now() < deadline) {
        tracingComplete = findFreshBufferedEvent(cdpEventBuffers.get(tabId) || [], { method: "Tracing.tracingComplete", startedAt });
        if (tracingComplete) break;
        await abortableSleep(Math.min(50, Math.max(1, deadline - Date.now())));
      }
      if (!tracingComplete) throw codedError("trace_stop_timeout", "Tracing.end non ha prodotto Tracing.tracingComplete entro il timeout.");
    } else if (Number(args.settle_ms || 0) > 0) {
      await abortableSleep(boundedRuntimeTimeout(args.settle_ms, 500, 10_000, 0));
    }
    const events = traceBuffers.get(tabId) || [];
    const payload = traceEvidence(events);
    let traceArtifact;
    try { traceArtifact = await storeBrowserEvidence(payload, "application/json", state); }
    finally { if (action === "playwright_stop_trace") { traceBuffers.delete(tabId); await closeRuntimeSession(tabId, "trace", session.id); } }
    return { tabId, action, sessionId: session.id, eventCount: events.length, traceCompleteObserved: action === "playwright_stop_trace" ? Boolean(tracingComplete) : null, sha256: await evidenceDigest(payload), bytes: payload.length, contentOmitted: !traceArtifact.persisted, redactedTimingOnly: true, traceArtifact, verified: traceArtifact.verified };
  }

  if (action === "playwright_start_video") {
    const { origin } = await currentTabOrigin(tabId);
    if (await findRuntimeSession(tabId, "video") || screencastScopes.has(tabId)) throw codedError("video_session_already_active", "Stop the existing recording first.");
    const scope = { origin, frameCount: 0 };
    screencastScopes.set(tabId, scope);
    screencastBuffers.set(tabId, []);
    try {
      await attachDebugger(tabId);
      if (scope.interrupted || (await currentTabOrigin(tabId)).origin !== origin) {
        throw codedError("video_capture_interrupted", "The tab changed origin before recording started.");
      }
      await cdp(tabId, "Page.startScreencast", { format: "png", maxWidth:1280, maxHeight:720, everyNthFrame: Math.max(1, Math.min(60, Math.trunc(Number(args.every_nth_frame)||1))) });
      if (scope.interrupted) throw codedError("video_capture_interrupted", "Recording scope was lost during startup.");
      const session = await openRuntimeSession(tabId, "video");
      return { tabId, action, recording: true, mode: "cdp_screencast_webm", sessionId: session.id, expiresAt: session.expiresAt, maxRetainedFrames:60, maxBytes:6291456, audio:false };
    } catch (error) { screencastBuffers.delete(tabId); screencastScopes.delete(tabId); await chrome.debugger.sendCommand({ tabId }, "Page.stopScreencast").catch(() => {}); throw error; }
  }
  if (action === "playwright_stop_video") {
    const session = await assertRuntimeSessionUsable(tabId, "video", args.session_id || args.sessionId || "");
    const scope = screencastScopes.get(tabId);
    const checkScope = async () => {
      const current = await currentTabOrigin(tabId).catch(() => null);
      if (!scope || scope.interrupted || current?.origin !== scope.origin) {
        throw codedError("video_capture_interrupted", "Recording scope was lost.", { reason: scope?.interrupted || "recording_scope_missing_or_changed" });
      }
    };
    try {
      await checkScope();
      await cdp(tabId, "Page.stopScreencast", {});
      await checkScope();
    } catch (error) {
      screencastBuffers.delete(tabId);
      screencastScopes.delete(tabId);
      await closeRuntimeSession(tabId, "video", session.id);
      throw error;
    }
    const frames = screencastBuffers.get(tabId) || [];
    const capturedFrameCount = scope.frameCount;
    const droppedFrameCount = Math.max(0,capturedFrameCount-frames.length);
    let recordingArtifact = null, video = null, lastFrameArtifact = null;
    const frameHashes = [];
    try {
      for (const frame of frames.slice(-30)) frameHashes.push(await sha256Text(frame.data || ""));
      const last = frames.at(-1);
      if (last?.data) {
        const {width,height,verified} = await measureCapturedImage(last.data);
        await checkScope();
        if (verified) lastFrameArtifact = await storeScreenshotArtifact({tabId,dataUrl:"data:image/png;base64,"+last.data,width,height,captureMode:"cdp_screencast_frame"},state,null);
        else lastFrameArtifact = {persisted:false,verified:false,code:"screencast_frame_dimensions"};
      }
      video = await encodeScreencastWebm(frames);
      await checkScope();
      recordingArtifact = await storeBrowserEvidence(video.bytes, "video/webm", state);
      return { tabId, action, sessionId:session.id, recording:false, mode:"cdp_screencast_webm", frameCount:video.frameCount, capturedFrameCount, droppedFrameCount, durationMs:video.durationMs, width:video.width, height:video.height, audio:false, videoContainerProduced:true, recordingArtifact, lastFrameArtifact, frameHashes, verified:recordingArtifact.verified && droppedFrameCount===0, degraded:!recordingArtifact.verified || droppedFrameCount>0, completeRecording:droppedFrameCount===0 && recordingArtifact.verified };
    } catch(error) {
      return {tabId,action,sessionId:session.id,recording:false,mode:"cdp_screencast_webm",frameCount:frames.length,capturedFrameCount,droppedFrameCount,videoContainerProduced:Boolean(video),recordingArtifact,lastFrameArtifact,frameHashes,verified:false,degraded:true,error:serializeError(error)};
    } finally { screencastBuffers.delete(tabId); screencastScopes.delete(tabId); await closeRuntimeSession(tabId,"video",session.id); }
  }

  if (action === "playwright_start_har") {
    networkBuffers.set(tabId, []);
    await attachDebugger(tabId);
    await cdp(tabId, "Network.enable", {});
    const session = await openRuntimeSession(tabId, "har");
    return { tabId, action, recording: true, format: "har-compatible-event-log", sessionId: session.id, expiresAt: session.expiresAt };
  }
  if (action === "playwright_stop_har") {
    const session = await assertRuntimeSessionUsable(tabId, "har", args.session_id || args.sessionId || "");
    const entries = harFromEvents(networkBuffers.get(tabId) || []);
    const payload = JSON.stringify({ log: { version: "1.2", creator: { name: "RpSuite", version: EXECUTOR_PROTOCOL_VERSION }, entries } });
    await closeRuntimeSession(tabId, "har", session.id);
    return { tabId, action, sessionId: session.id, recording: false, entryCount: entries.length, sha256: await sha256Text(payload), bytes: new TextEncoder().encode(payload).length, entries: entries.slice(-100) };
  }

  if (["playwright_route", "playwright_mock_response", "playwright_modify_response", "playwright_abort_request", "playwright_continue_request", "playwright_replay_har", "playwright_unroute"].includes(action)) {
    await attachDebugger(tabId);
    if (action === "playwright_unroute") {
      await cdp(tabId, "Fetch.disable", {});
      routeRules.delete(tabId);
      const session = await closeRuntimeSession(tabId, "route", args.session_id || args.sessionId || "");
      return { tabId, action, sessionId: session?.id || null, rules: 0 };
    }
    if (args.request_id) {
      const method = action === "playwright_abort_request" ? "Fetch.failRequest" : "Fetch.continueRequest";
      const params = action === "playwright_abort_request"
        ? { requestId: args.request_id, errorReason: args.error_reason || "BlockedByClient" }
        : { requestId: args.request_id };
      await cdp(tabId, method, params);
      return { tabId, action, requestId: args.request_id, executed: true };
    }
    let rules = routeRules.get(tabId) || [];
    if (action === "playwright_replay_har") {
      const entries = args.entries || args.har?.log?.entries || [];
      for (const entry of entries) {
        const url = entry.request?.url;
        if (!url) continue;
        rules.push({ pattern: url, mode: "mock", status: entry.response?.status || 200, headers: entry.response?.headers || {}, body: entry.response?.content?.text || "" });
      }
    } else {
      const mode = action === "playwright_abort_request" ? "abort"
        : action === "playwright_mock_response" ? "mock"
        : action === "playwright_modify_response" ? "modify" : "continue";
      rules.push({
        pattern: args.url || args.pattern || "*", mode,
        status: args.status || args.status_code, statusText: args.status_text,
        headers: args.headers || {}, body: args.body || "", method: args.method, url: args.new_url,
        postData: args.post_data, errorReason: args.error_reason,
      });
    }
    routeRules.set(tabId, rules.slice(-200));
    await cdp(tabId, "Fetch.enable", { patterns: [{ urlPattern: "*", requestStage: "Request" }] });
    const session = await openRuntimeSession(tabId, "route");
    return { tabId, action, sessionId: session.id, expiresAt: session.expiresAt, rules: routeRules.get(tabId).length, executed: true };
  }

  if (action === "playwright_download_wait") {
    const currentTab = await chrome.tabs.get(tabId).catch(() => null);
    let origin = "";
    try { origin = new URL(String(currentTab?.url || "")).origin; } catch { /* non-web tab */ }
    const mode = String(args.mode || args.phase || "").trim().toLowerCase();
    if (mode === "arm") {
      const arm = await queueDownloadArmWrite(() => armDownload(tabId, state?.taskId || "", origin));
      return {
        tabId, action, armed: true, download_token: arm.token, downloadToken: arm.token,
        armedAt: arm.armedAt, expiresAt: arm.expiresAt, origin: arm.origin,
        transport: "cdp_page_download_events", verified: true,
      };
    }
    const token = String(args.download_token || args.downloadToken || "");
    if (!token) throw codedError("download_arm_required", "Armare playwright_download_wait prima dell'azione e riusare il download_token per l'attesa.");
    const arms = await loadDownloadArms();
    const arm = arms[token] || null;
    if (!arm || Number(arm.tabId || 0) !== Number(tabId)) {
      throw codedError("download_arm_invalid", "download_token assente, scaduto o appartenente a un'altra scheda.", { tabId, token });
    }
    const deadline = Date.now() + boundedRuntimeTimeout(args.timeout, 30_000, 120_000);
    const waitedFrom = Date.now();
    let sawStarted = false;
    while (Date.now() < deadline) {
      const candidate = await downloadForArm(tabId, token);
      if (candidate) {
        sawStarted = true;
        if (String(candidate.state || "") === "interrupted") {
          throw codedError("download_interrupted", "Il download correlato è stato interrotto.", { tabId, token, downloadId: candidate.id, error: candidate.error || "" });
        }
        if (String(candidate.state || "") === "complete") {
          const verification = await verifyCompletedDownload(candidate);
          if (!verification.ok && candidate.cdpOnly === true) {
            return {
              tabId, action, download: candidate, completed: true, started: true,
              download_token: token, armedAt: arm.armedAt, waitedMs: Date.now() - waitedFrom,
              file_present: null, completion_verified: true, content_readback_verified: false,
              transport: "cdp_page_downloadProgress", verified: false, terminal: true,
              status: "download_completed_cdp_only", verification_scope: "download_completion",
              content_readback_available: false, do_not_repeat_mutation: true, readback_required_before_retry: true,
            };
          }
          if (!verification.ok) {
            throw codedError("download_completion_unverified", "Chrome segnala il download ma il file completato non è verificabile.", { tabId, token, downloadId: candidate.id, reason: verification.reason });
          }
          await queueDownloadArmWrite(async () => {
            const freshArms = await loadDownloadArms();
            if (freshArms[token]) {
              freshArms[token] = { ...freshArms[token], status: "completed", completedAt: Date.now(), downloadId: Number(candidate.id || 0) };
              await saveDownloadArms(freshArms);
            }
          });
          return {
            tabId, action, download: verification.item, completed: true, started: true,
            download_token: token, armedAt: arm.armedAt, waitedMs: Date.now() - waitedFrom,
            file_present: verification.filePresent, completion_verified: true, content_readback_verified: false,
            transport: "chrome.downloads", verified: false, terminal: true,
            status: "download_completed_browser_metadata", verification_scope: "download_completion",
            content_readback_available: false, do_not_repeat_mutation: true, readback_required_before_retry: true,
          };
        }
      }
      await abortableSleep(Math.min(100, Math.max(1, deadline - Date.now())));
    }
    throw codedError("download_wait_timeout", sawStarted
      ? "Il download correlato è iniziato ma non è arrivato a completamento entro il timeout."
      : "Nessun download correlato al token armato è iniziato entro il timeout.", { tabId, token, sawStarted });
  }

  if (action === "playwright_start_js_coverage") {
    await attachDebugger(tabId);
    await cdp(tabId, "Profiler.enable", {});
    await cdp(tabId, "Profiler.startPreciseCoverage", { callCount: true, detailed: true });
    const session = await openRuntimeSession(tabId, "js_coverage");
    return { tabId, action, started: true, sessionId: session.id, expiresAt: session.expiresAt };
  }
  if (action === "playwright_stop_js_coverage") {
    const session = await assertRuntimeSessionUsable(tabId, "js_coverage", args.session_id || args.sessionId || "");
    const coverage = await cdp(tabId, "Profiler.takePreciseCoverage", {});
    // stopPreciseCoverage is the semantically important call: CDP documents
    // that it releases execution counters and permits optimized code again.
    // Only after it succeeds may the durable runtime session be closed.
    await cdp(tabId, "Profiler.stopPreciseCoverage", {});
    const domainCleanup = await cdp(tabId, "Profiler.disable", {}).then(() => true).catch(() => false);
    await closeRuntimeSession(tabId, "js_coverage", session.id);
    return { tabId, action, sessionId: session.id, scripts: coverage.result || [], count: coverage.result?.length || 0, profilerDisabled: domainCleanup };
  }
  if (action === "playwright_start_css_coverage") {
    await attachDebugger(tabId);
    await cdp(tabId, "DOM.enable", {});
    await cdp(tabId, "CSS.enable", {});
    await cdp(tabId, "CSS.startRuleUsageTracking", {});
    const session = await openRuntimeSession(tabId, "css_coverage");
    return { tabId, action, started: true, sessionId: session.id, expiresAt: session.expiresAt };
  }
  if (action === "playwright_stop_css_coverage") {
    const session = await assertRuntimeSessionUsable(tabId, "css_coverage", args.session_id || args.sessionId || "");
    const coverage = await cdp(tabId, "CSS.stopRuleUsageTracking", {});
    const cssDisabled = await cdp(tabId, "CSS.disable", {}).then(() => true).catch(() => false);
    const domDisabled = await cdp(tabId, "DOM.disable", {}).then(() => true).catch(() => false);
    await closeRuntimeSession(tabId, "css_coverage", session.id);
    return { tabId, action, sessionId: session.id, rules: coverage.ruleUsage || [], count: coverage.ruleUsage?.length || 0, cssDisabled, domDisabled };
  }

  if (action === "playwright_cdp_subscribe") {
    await attachDebugger(tabId);
    for (const domain of (args.domains || ["Network", "Runtime", "Log"])) await cdp(tabId, `${domain}.enable`, {}).catch(() => {});
    const methods = Array.isArray(args.methods) ? args.methods : [];
    const events = [
      ...(cdpEventBuffers.get(tabId) || []),
      ...(networkBuffers.get(tabId) || []),
      ...(consoleBuffers.get(tabId) || []),
      ...(downloadBuffers.get(tabId) || []),
    ].filter((event) => !methods.length || methods.includes(event.method))
      .sort((a, b) => Number(a?.at || 0) - Number(b?.at || 0));
    return { tabId, action, subscribed: true, methods, events: events.slice(-500) };
  }

  if (["playwright_generate_test", "playwright_run_test", "playwright_run_test_suite", "playwright_form_smoke_test", "playwright_checkout_smoke_test", "playwright_search_smoke_test", "playwright_navigation_smoke_test"].includes(action)) {
    return runSmokeAudit(tabId, action, args);
  }

  if (action === "playwright_baseline_audit") {
    await attachDebugger(tabId);
    const requestedUrl = String(args.url || args.expected_url || args.expectedUrl || "").trim();
    const journeyMode = String(args.journey_mode || "").trim();
    const journeyEnabled = journeyMode === "home_to_checkout" || args.discover_journey === true;
    if (journeyEnabled && requestedUrl) {
      await chrome.tabs.update(tabId, { url: requestedUrl, active: false });
      await waitForTab(tabId, "interactive", boundedRuntimeTimeout(args.navigation_timeout_ms, 45000, 120000));
    }
    const tab = await chrome.tabs.get(tabId).catch(() => null);
    let actualUrl = String(tab?.url || "");
    if (requestedUrl && !journeyEnabled) {
      const comparison = compareUrlEvidence(actualUrl, requestedUrl);
      if (!comparison.matched) throw codedError("baseline_navigation_unverified", "La baseline non è sulla pagina richiesta; il task viene chiuso senza usare la scheda sbagliata.", comparison);
    }
    await Promise.all([
      cdp(tabId, "Page.enable", {}).catch(() => null), cdp(tabId, "Runtime.enable", {}).catch(() => null),
      cdp(tabId, "Network.enable", {}).catch(() => null), cdp(tabId, "Performance.enable", {}).catch(() => null),
    ]);
    const sizes = (Array.isArray(args.viewports) ? args.viewports : []).filter((item) => item && Number(item.width) > 0 && Number(item.height) > 0).slice(0, 12);
    const matrix = sizes.length ? sizes : [null];
    let pagePlan = journeyEnabled
      ? await discoverVisualJourneyUrls(tabId, requestedUrl || actualUrl)
      : [{ kind: "current", url: actualUrl }];
    if (journeyEnabled) {
      const explicit = [{kind:"cart",url:String(args.cart_url||"")},{kind:"checkout",url:String(args.checkout_url||"")}].filter((row)=>row.url);
      const seen=new Set(pagePlan.map((row)=>row.url));
      for (const row of explicit) { try { const u=new URL(row.url); if (u.origin===new URL(requestedUrl||actualUrl).origin && !seen.has(u.href)) { pagePlan.push({kind:row.kind,url:u.href}); seen.add(u.href); } } catch {} }
      const rank={home:0,cocktail:1,product:2,cart:3,checkout:4}; pagePlan=pagePlan.sort((a,b)=>(rank[a.kind]??9)-(rank[b.kind]??9)).slice(0,6);
    }
    const results = [];
    const pageSummaries = [];
    let emulated = false, operationError = null, restoreError = null;
    const originalUrl = actualUrl;
    try {
      for (let pageIndex = 0; pageIndex < pagePlan.length; pageIndex += 1) {
        const page = pagePlan[pageIndex];
        if (page.url && String((await chrome.tabs.get(tabId).catch(()=>null))?.url || "") !== String(page.url)) {
          await chrome.tabs.update(tabId, { url: page.url, active: false });
          await waitForTab(tabId, "interactive", boundedRuntimeTimeout(args.navigation_timeout_ms, 45000, 120000));
        }
        const current = await chrome.tabs.get(tabId).catch(() => null);
        const currentUrl = String(current?.url || page.url || "");
        const transient = (args.probe_transient_css === true && (page.kind === "cocktail" || /cocktail/i.test(currentUrl)))
          ? await sampleTransientVisualState(tabId, 1250).catch((error)=>({ error: serializeError(error), changed:false, samples:[] }))
          : null;
        const stabilityBeforeMatrix = args.visual_stability === false ? null : await waitForVisualStability(tabId, { timeoutMs: 4000 }).catch((error)=>({stable:false,error:serializeError(error)}));
        const wishlistProbe = args.probe_wishlist === true && pageIndex === 0 ? await probeWishlistSidebar(tabId).catch((error)=>({attempted:true,error:serializeError(error)})) : null;
        const pageDefects = [];
        for (let index = 0; index < matrix.length; index += 1) {
          const size = matrix[index];
          let viewport = null;
          if (size) {
            const applied = await applyEmulation(tabId, "viewport", { width:Number(size.width), height:Number(size.height), deviceScaleFactor:Number(size.deviceScaleFactor || size.device_scale_factor || 1), mobile:Boolean(size.mobile) });
            viewport = applied.viewport; emulated = true;
            await waitForVisualStability(tabId, { timeoutMs: 3000 }).catch(() => null);
            viewport = await verifiedViewportEvidence(tabId, { width:Number(size.width), height:Number(size.height) }, { failClosed:true });
          } else {
            const dims = await pageDimensions(tabId); viewport = await verifiedViewportEvidence(tabId, { width:dims.viewportWidth, height:dims.viewportHeight }, { failClosed:false });
          }
          const [perfRows, cdpMetrics, snapshot, accessibility, defects] = await Promise.all([
            chrome.scripting.executeScript({ target:{tabId,allFrames:false}, func:()=>{const nav=performance.getEntriesByType("navigation")[0];const paints=performance.getEntriesByType("paint").map((e)=>({name:e.name,startTime:e.startTime,duration:e.duration}));const resources=performance.getEntriesByType("resource").slice(0,500).map((e)=>({name:e.name,initiatorType:e.initiatorType,duration:e.duration,transferSize:Number(e.transferSize||0),encodedBodySize:Number(e.encodedBodySize||0)}));return{url:String(location.href),title:document.title,navigation:nav?{duration:nav.duration,domContentLoadedEventEnd:nav.domContentLoadedEventEnd,loadEventEnd:nav.loadEventEnd,responseStart:nav.responseStart,responseEnd:nav.responseEnd,type:nav.type}:null,paints,resourceSummary:resources.reduce((a,r)=>{a.count++;a.transferSize+=r.transferSize;a.encodedBodySize+=r.encodedBodySize;return a},{count:0,transferSize:0,encodedBodySize:0})}} }).catch(()=>[]),
            cdp(tabId,"Performance.getMetrics",{}).catch(()=>({metrics:[]})), runDomAction(tabId,"page_snapshot",{includeInteractive:true}).catch(()=>null), runDomAction(tabId,"accessibility_scan",{}).catch(()=>null), collectVisualDefects(tabId).catch(()=>({issues:[],issueCount:0})),
          ]);
          const expectedViewport = size ? { width:Number(size.width), height:Number(size.height) } : null;
          const captured = size
            ? await captureVerifiedResponsiveScreenshot(tabId, expectedViewport, { deadlineAt: Date.now() + SCREENSHOT_CAPTURE_TIMEOUT_MS })
            : { image: await captureScreenshot(tabId,false,false,{visualStrict:true,deadlineAt:Date.now()+SCREENSHOT_CAPTURE_TIMEOUT_MS}), exact:true, degraded:false };
          let artifact = null;
          try {
            artifact = await storeScreenshotArtifact(captured.image, state, null, { deadlineAt: Date.now() + SCREENSHOT_UPLOAD_TIMEOUT_MS });
          } finally { releaseScreenshotBuffer(captured.image); }
          const perf=perfRows?.[0]?.result||{};
          const row={ pageKind:page.kind, label:size?.label||size?.name||(size?`${size.width}x${size.height}`:"current"), viewport, artifact, url:String(perf.url||currentUrl), title:String(perf.title||current?.title||""), screenshot:{width:captured.image.width,height:captured.image.height,exact:Boolean(captured.exact),degraded:Boolean(captured.degraded),exactError:captured.exactError||null}, performanceEntries:{navigation:perf.navigation||null,paints:perf.paints||[],resourceSummary:perf.resourceSummary||null}, cdpMetrics:Object.fromEntries((cdpMetrics.metrics||[]).map((item)=>[item.name,item.value])), page:snapshot?{url:snapshot.url,title:snapshot.title,width:snapshot.page?.width,height:snapshot.page?.height}:null, accessibilityIssues:accessibility?.issues||[], visualDefects:defects?.issues||[], visualDefectCount:Number(defects?.issueCount||0), readOnly:true };
          results.push(row); pageDefects.push(...(defects?.issues||[]));
          await markInFlightProgress(state,{action,page:page.kind,completedCaptures:results.length,totalCaptures:pagePlan.length*matrix.length,viewport:row.label});
        }
        pageSummaries.push({kind:page.kind,url:currentUrl,stability:stabilityBeforeMatrix,transient,wishlistProbe,issueCount:pageDefects.length,issues:pageDefects.slice(0,80)});
      }
    } catch (error) { operationError=error; }
    finally {
      if (emulated) { try { await cdp(tabId,"Emulation.clearDeviceMetricsOverride",{}); } catch (error) { restoreError=error; } }
      if (journeyEnabled && originalUrl && args.restore_original_url === true) { try { await chrome.tabs.update(tabId,{url:originalUrl,active:false}); await waitForTab(tabId,"interactive",30000); } catch {} }
    }
    if (operationError && restoreError) throw codedError("BASELINE_OPERATION_AND_CLEANUP_FAILED","Baseline e ripristino viewport sono falliti.",{operation:serializeError(operationError),cleanup:serializeError(restoreError)});
    if (restoreError) throw restoreError; if (operationError) throw operationError;
    const verified = results.length > 0 && results.every((row) => row.viewport?.matched === true
      && row.screenshot.exact && !row.screenshot.degraded && row.artifact?.verified === true);
    return { tabId, action, readOnly:true, journeyMode:journeyEnabled?journeyMode:null, pagePlan, pageSummaries, profilerUsed:false, semanticFallbackUsed:false, requestedUrl, actualUrl:results?.[0]?.url||actualUrl, results, count:results.length, viewportRestored:emulated, verified, degraded:!verified, modelVisibleCallBudget:Number(args.model_visible_call_budget||3), batching:{singleBrowserTask:true,pages:pagePlan.length,viewports:matrix.length,captures:results.length} };
  }

  if (action === "playwright_lighthouse_audit") {
    await attachDebugger(tabId);
    await cdp(tabId, "Performance.enable", {});
    const [metrics, snapshot, issues] = await Promise.all([
      cdp(tabId, "Performance.getMetrics", {}),
      runDomAction(tabId, "page_snapshot", { includeInteractive: true }),
      runDomAction(tabId, "accessibility_scan", {}),
    ]);
    return {
      tabId, action, provider: "devtools_quality_audit", lighthouseBinaryUsed: false,
      metrics: Object.fromEntries((metrics.metrics || []).map((item) => [item.name, item.value])),
      accessibilityIssues: issues.issues || [], page: { url: snapshot.url, title: snapshot.title, width: snapshot.page?.width, height: snapshot.page?.height },
    };
  }

  if (action === "playwright_responsive_matrix") {
    const sizes = normalizeResponsiveMatrixViewports(args);
    const requestedBudget = Number(args.timeout_ms || args.timeout || 0);
    const defaultBudget = Math.max(10_000, Math.min(RESPONSIVE_MATRIX_MAX_TIMEOUT_MS, sizes.length * RESPONSIVE_MATRIX_VIEWPORT_TIMEOUT_MS));
    const matrixBudgetMs = requestedBudget > 0
      ? Math.max(5_000, Math.min(RESPONSIVE_MATRIX_MAX_TIMEOUT_MS, requestedBudget))
      : defaultBudget;
    const matrixDeadlineAt = Date.now() + matrixBudgetMs;
    const results = [];
    let matrixError = null;
    let restoreError = null;
    try {
      for (let index = 0; index < sizes.length; index += 1) {
        const size = sizes[index];
        const viewportDeadlineAt = Math.min(matrixDeadlineAt, Date.now() + RESPONSIVE_MATRIX_VIEWPORT_TIMEOUT_MS);
        const appliedViewport = await applyEmulation(tabId, "viewport", size);
        const settleMs = Math.min(150, Math.max(0, responsiveMatrixRemainingMs(viewportDeadlineAt, 250, "viewport_settle") - 75));
        if (settleMs > 0) await abortableSleep(settleMs, taskAbortController?.signal);
        await waitForVisualStability(tabId, { timeoutMs: Math.min(2500, Math.max(800, viewportDeadlineAt - Date.now() - 800)) }).catch(() => null);
        const captureDeadlineAt = Math.min(viewportDeadlineAt, Date.now() + SCREENSHOT_CAPTURE_TIMEOUT_MS);
        const expectedViewport = { width: Number(size.width), height: Number(size.height) };
        const viewport = await verifiedViewportEvidence(tabId, size, { failClosed: true });
        const captured = await captureVerifiedResponsiveScreenshot(tabId, expectedViewport, { deadlineAt: captureDeadlineAt });
        const image = captured.image;
        let artifact = null;
        let sha256 = "";
        try {
          sha256 = await sha256Text(image.dataUrl);
          artifact = await storeScreenshotArtifact(image, state, null, { deadlineAt: Math.min(viewportDeadlineAt, Date.now() + SCREENSHOT_UPLOAD_TIMEOUT_MS) });
          results.push({ name: size.name || `${size.width}x${size.height}`, width: Number(size.width), height: Number(size.height), viewport, effectVerified: Boolean(appliedViewport?.effectVerified && viewport.matched), screenshot: { width: image.width, height: image.height, captureMode: image.captureMode, fullPageComplete: image.fullPageComplete, exact: Boolean(captured.exact), degraded: Boolean(captured.degraded), exactError: captured.exactError || null }, artifact, sha256 });
        } finally { releaseScreenshotBuffer(image); }
        await markInFlightProgress(state, {
          action,
          completedViewports: results.length,
          totalViewports: sizes.length,
          viewport: size.name || `${size.width}x${size.height}`,
        });
      }
    } catch (error) {
      matrixError = error;
    } finally {
      try {
        const cleanupDeadlineAt = Date.now() + RESPONSIVE_MATRIX_RESTORE_TIMEOUT_MS;
        await responsiveMatrixCdp(tabId, "Emulation.clearDeviceMetricsOverride", {}, cleanupDeadlineAt);
      } catch (error) {
        restoreError = error;
        await appendLog("responsive_matrix.viewport_restore_failed", { tabId, matrixError: serializeError(matrixError), restoreError: serializeError(restoreError) }).catch(() => {});
      }
    }
    if (matrixError && restoreError) {
      throw codedError("RESPONSIVE_MATRIX_OPERATION_AND_CLEANUP_FAILED", "Responsive matrix e ripristino viewport sono falliti; nessun successo viene dichiarato.", {
        operation: serializeError(matrixError), cleanup: serializeError(restoreError), completedViewports: results.length, totalViewports: sizes.length,
      });
    }
    if (restoreError) throw restoreError;
    if (matrixError) throw matrixError;
    return { tabId, action, results, count: results.length, viewportRestored: true, matrixBudgetMs };
  }

  if (action === "playwright_mask_dynamic_regions") {
    const selectors = Array.isArray(args.selectors) ? args.selectors : [args.selector].filter(Boolean);
    const restore = args.restore === true;
    if (restore) {
      const restoredCount = await restoreDynamicMasks(tabId);
      const marker = await updateOwnedTab(tabId, { maskPendingRestore: false, maskRestoredAt: Date.now() });
      if (!marker) throw codedError("mask_restore_state_missing", "Impossibile aggiornare lo stato persistente del ripristino maschere.", { tabId });
      return { tabId, action, selectors, restored: true, masked: 0, restoredCount, autoRestoreAtTaskEnd: false };
    }
    const results = await chrome.scripting.executeScript({
      target: { tabId },
      func: (items) => {
        let count = 0;
        for (const selector of items) {
          for (const element of document.querySelectorAll(selector)) {
            if (!("prstudioOriginalVisibility" in element.dataset)) element.dataset.prstudioOriginalVisibility = element.style.visibility || "";
            element.style.visibility = "hidden"; count += 1;
          }
        }
        return count;
      },
      args: [selectors],
    });
    const masked = Number(results?.[0]?.result || 0);
    if (masked > 0) {
      try {
        const marker = await updateOwnedTab(tabId, { maskPendingRestore: true, maskAppliedAt: Date.now() });
        if (!marker) throw codedError("mask_restore_state_missing", "Impossibile persistere lo stato di ripristino maschere.", { tabId });
      } catch (markerError) {
        let restoreError = null;
        try { await restoreDynamicMasks(tabId); } catch (error) { restoreError = error; }
        throw codedError("mask_restore_state_persist_failed", "Maschera applicata ma stato di ripristino non persistito; è stato tentato il rollback immediato.", {
          tabId, markerError: serializeError(markerError), restoreError: serializeError(restoreError),
        });
      }
    }
    return { tabId, action, selectors, restored: false, masked, restoredCount: 0, autoRestoreAtTaskEnd: masked > 0 };
  }

  throw codedError("contract_executor_unreachable", `Azione registrata ma non raggiunta dal Browser Agent 1.0.0: ${action}`, { action, executorProtocolVersion: EXECUTOR_PROTOCOL_VERSION });
}

async function screenshotStorageStatus(force = false, timeoutMs = SCREENSHOT_PREFLIGHT_TIMEOUT_MS) {
  const now = Date.now();
  if (!force && screenshotStorageCache && now - screenshotStorageCacheAt < SCREENSHOT_STORAGE_CACHE_MS) return screenshotStorageCache;
  const status = await api("/artifact/screenshot", { method: "GET", timeoutMs: Math.min(SCREENSHOT_PREFLIGHT_TIMEOUT_MS, Math.max(250, Number(timeoutMs || SCREENSHOT_PREFLIGHT_TIMEOUT_MS))) });
  screenshotStorageCache = status && typeof status === "object" ? status : { ok: false, writable: false, reason: "invalid_storage_status" };
  screenshotStorageCacheAt = now;
  return screenshotStorageCache;
}

async function screenshotStorageProbe(timeoutMs = SCREENSHOT_PREFLIGHT_TIMEOUT_MS) {
  try {
    const storage = await screenshotStorageStatus(false, timeoutMs);
    if (!storage?.writable || storage?.headroom_ok === false) {
      return { ...(storage || {}), writable: false, verified: false, degraded: true, blocking: false, reason: storage?.reason || "screenshot_storage_unavailable" };
    }
    return { ...storage, verified: true, degraded: false, blocking: false };
  } catch (error) {
    return { writable: false, verified: false, degraded: true, blocking: false, reason: "screenshot_storage_probe_failed", technical_error: serializeError(error) };
  }
}

function screenshotPayloadBytes(dataUrl = "") {
  const comma = String(dataUrl || "").indexOf(",");
  if (comma < 0) return 0;
  const encoded = String(dataUrl).slice(comma + 1).replace(/\s+/g, "");
  return Math.max(0, Math.floor(encoded.length * 3 / 4) - (encoded.endsWith("==") ? 2 : encoded.endsWith("=") ? 1 : 0));
}

function releaseScreenshotBuffer(image) {
  if (!image || typeof image !== "object") return;
  if (typeof image.dataUrl === "string") image.dataUrl = "";
}

async function printBrowserPdf(tabId, step, state) {
  const { scale = 1, maxPages = 20, margins = {}, header = "", footer = "" } = step;
  const edges = { top: "marginTop", right: "marginRight", bottom: "marginBottom", left: "marginLeft" };
  if (!Number.isFinite(scale) || scale < 0.1 || scale > 2 || !Number.isInteger(maxPages) || maxPages < 1 || maxPages > 50
    || !margins || typeof margins !== "object" || Array.isArray(margins)
    || Object.entries(margins).some(([edge, value]) => !Object.hasOwn(edges, edge) || !Number.isFinite(value) || value < 0 || value > 2)
    || [header, footer].some(text => typeof text !== "string" || text.length > 200 || /[\u0000-\u001f\u007f]/.test(text))) {
    throw codedError("browser_pdf_options_invalid", "Choose valid PDF scale, page limit, margins and plain text labels.");
  }
  const template = text => '<span style="font-size:9px;margin:0 0.4in">' + text.replace(/[<>&]/g, char => ({
    "<": "&lt;", ">": "&gt;", "&": "&amp;",
  })[char]) + "</span>";
  await ensureHostPermissionForTab(tabId);
  const identity = await currentCdpDocumentIdentity(tabId);
  const { stream } = await cdp(tabId, "Page.printToPDF", {
    landscape: step.landscape === true, printBackground: step.printBackground !== false,
    scale, pageRanges: "1-" + maxPages, transferMode: "ReturnAsStream",
    ...Object.fromEntries(Object.entries(margins).map(([edge, value]) => [edges[edge], value])),
    ...(header || footer ? { displayHeaderFooter: true, headerTemplate: template(header), footerTemplate: template(footer) } : {}),
  });
  if (typeof stream !== "string" || !stream) throw codedError("browser_pdf_stream_unavailable", "Chromium did not return a bounded PDF stream.");
  const limit = 6 * 1024 * 1024;
  const chunks = [];
  let length = 0;
  try {
    for (let reads = 0; ; reads++) {
      if (reads > 48) throw codedError("browser_pdf_too_large", "PDF exceeds the read budget.");
      throwIfTaskAborted();
      const { data = "", base64Encoded, eof } = await cdp(tabId, "IO.read", { handle: stream, size: 128 * 1024 });
      if ((data && base64Encoded !== true) || !data && !eof || data.length > 4 * Math.ceil(128 * 1024 / 3)) {
        throw codedError("browser_pdf_stream_invalid", "Chromium returned an invalid PDF stream chunk.");
      }
      const bytes = Uint8Array.from(atob(data), char => char.charCodeAt(0));
      length += bytes.length;
      if (length > limit) throw codedError("browser_pdf_too_large", "PDF exceeds the 6 MiB evidence limit.");
      chunks.push(bytes);
      if (eof) break;
    }
  } finally {
    await cdp(tabId, "IO.close", { handle: stream }).catch(() => {});
  }
  const pdf = new Uint8Array(length);
  let offset = 0;
  for (const chunk of chunks) { pdf.set(chunk, offset); offset += chunk.length; }
  const decoder = new TextDecoder();
  if (decoder.decode(pdf.subarray(0, 5)) !== "%PDF-" || !/%%EOF\s*$/.test(decoder.decode(pdf.subarray(-128)))) {
    throw codedError("browser_pdf_stream_invalid", "Chromium did not return a complete PDF.");
  }
  if ((await currentCdpDocumentIdentity(tabId)).documentKey !== identity.documentKey) {
    throw codedError("browser_pdf_document_changed", "The controlled document changed during PDF export.");
  }
  const pdfArtifact = await storeBrowserEvidence(pdf, "application/pdf", state);
  return { tabId, available: pdfArtifact.verified, format: "pdf", maxPages,
    bytes: pdfArtifact.bytes, sha256: pdfArtifact.sha256, pdfArtifact, verified: pdfArtifact.verified };
}

async function storeBrowserEvidence(bytes, mime, state) {
  const sha256 = await evidenceDigest(bytes);
  const base = {mime_type:mime, bytes:bytes.length, sha256, persisted:false, verified:false};
  if (!state?.taskId || !state?.leaseToken) return {...base, code:"evidence_active_lease_required"};
  if (!bytes.length || bytes.length>6291456) return {...base, code:"evidence_size_limit"};
  try {
    const receipt=await api("/artifact/browser-evidence",{method:"POST",timeoutMs:SCREENSHOT_UPLOAD_TIMEOUT_MS,body:{mime_type:mime,data:evidenceBase64(bytes),sha256,task_id:state.taskId,lease_token:state.leaseToken,step_index:Number(state.stepIndex||0)}});
    if (receipt?.verified!==true || receipt?.persisted!==true || !/^[a-f0-9]{32}$/.test(String(receipt.artifact_id||"")) || receipt.sha256!==sha256 || Number(receipt.bytes)!==bytes.length || receipt.mime_type!==mime) return {...base, code:"evidence_receipt_mismatch"};
    return {...base,...receipt,persisted:true,verified:true};
  } catch(error) { return {...base,code:"evidence_upload_failed",error:serializeError(error)}; }
}

async function storeScreenshotArtifact(image, state, preflight = null, options = {}) {
  if (!image?.dataUrl) throw codedError("screenshot_data_missing", "Screenshot privo di dati.");
  const deadlineAt = Number(options.deadlineAt || 0);
  let storage;
  storage = preflight || await screenshotStorageProbe(deadlineAt ? screenshotTimeoutRemainingMs(deadlineAt, SCREENSHOT_PREFLIGHT_TIMEOUT_MS, "storage_probe") : SCREENSHOT_PREFLIGHT_TIMEOUT_MS);
  if (!storage?.writable || storage?.headroom_ok === false) {
    const result = { tabId: image.tabId, executed: true, persisted: false, verified: false, degraded: true, blocking: false, width: image.width || null, height: image.height || null, persistence: storage };
    if (options.releaseData !== false) releaseScreenshotBuffer(image);
    return result;
  }
  const bytes = screenshotPayloadBytes(image.dataUrl);
  const serverMax = Math.max(1, Number(storage?.max_artifact_bytes || SCREENSHOT_MAX_OUTPUT_BYTES));
  const safeMax = Math.min(serverMax, SCREENSHOT_MAX_OUTPUT_BYTES);
  if (bytes > safeMax) {
    const result = { tabId: image.tabId, executed: true, persisted: false, verified: false, degraded: true, blocking: false, width: image.width || null, height: image.height || null, persistence: { code: "screenshot_artifact_too_large", bytes, maxBytes: safeMax } };
    if (options.releaseData !== false) releaseScreenshotBuffer(image);
    return result;
  }
  const uploadController = new AbortController();
  const uploadTimeoutMs = deadlineAt ? screenshotTimeoutRemainingMs(deadlineAt, SCREENSHOT_UPLOAD_TIMEOUT_MS, "artifact_upload") : SCREENSHOT_UPLOAD_TIMEOUT_MS;
  let uploadTimedOut = false;
  const parentSignal = taskAbortController?.signal;
  const relayAbort = () => uploadController.abort(parentSignal?.reason || "task_aborted");
  if (parentSignal?.aborted) relayAbort();
  else parentSignal?.addEventListener?.("abort", relayAbort, { once: true });
  const uploadTimeout = setTimeout(() => { uploadTimedOut = true; uploadController.abort("screenshot_upload_timeout"); }, uploadTimeoutMs);
  try {
    const artifact = await api("/artifact/screenshot", {
      method: "POST",
      signal: uploadController.signal,
      timeoutMs: uploadTimeoutMs,
      body: {
        image: image.dataUrl,
        task_id: state?.taskId || "",
        lease_token: state?.leaseToken || "",
        step_index: Number(state?.stepIndex || 0),
        capture_mode: image.captureMode || "",
        full_page: Boolean(image.fullPageRequested),
        full_page_complete: Boolean(image.fullPageComplete),
      },
    });
    screenshotStorageCacheAt = 0; // refresh capacity after the write on the next capture.
    const encoded = String(image.dataUrl || "").split(",")[1] || "";
    const payload = Uint8Array.from(atob(encoded), character => character.charCodeAt(0));
    const digest = Array.from(new Uint8Array(await crypto.subtle.digest("SHA-256", payload)), byte => byte.toString(16).padStart(2, "0")).join("");
    const receiptMatches = artifact?.persisted !== false && artifact?.verified !== false && /^[a-f0-9]{32}$/i.test(String(artifact?.artifact_id || "")) && String(artifact?.sha256 || "").toLowerCase() === digest && Number(artifact?.bytes) === payload.byteLength && Number(artifact?.width) === Number(image.width) && Number(artifact?.height) === Number(image.height);
    if (!receiptMatches) return { tabId: image.tabId, executed: true, persisted: false, verified: false, degraded: true, blocking: false, width: image.width || null, height: image.height || null, persistence: { code: "screenshot_artifact_receipt_mismatch" } };
    return { ...artifact, tabId: image.tabId, width: image.width || null, height: image.height || null, persisted: true, verified: true };
  } catch (error) {
    screenshotStorageCacheAt = 0;
    return {
      tabId: image.tabId, executed: true, persisted: false, verified: false, degraded: true, blocking: false,
      width: image.width || null, height: image.height || null,
      persistence: { code: uploadTimedOut ? "screenshot_upload_timeout" : String(error?.code || "screenshot_upload_failed"), timeoutMs: uploadTimeoutMs, error: serializeError(error) },
    };
  } finally {
    clearTimeout(uploadTimeout);
    parentSignal?.removeEventListener?.("abort", relayAbort);
    if (options.releaseData !== false) releaseScreenshotBuffer(image);
  }
}

async function runOcr(image, language) {
  try {
    const server = await api("/ocr", { method: "POST", body: { image: image.dataUrl, language } });
    if (server?.text !== undefined || server?.status === "completed") {
      return { available: true, optical: true, provider: "server_tesseract", ...server };
    }
  } catch (error) {
    await appendLog("ocr.server.unavailable", serializeError(error));
  }

  const native = await browserNativeOcr(image.tabId, image.dataUrl);
  if (native?.available) return { optical: true, ...native };

  const pageText = await browserPageText(image.tabId);
  if (pageText?.available) {
    return {
      optical: false,
      provider: "browser_page_text",
      notice: "Testo estratto da DOM e accessibilità della pagina; non è riconoscimento ottico dei pixel.",
      ...pageText,
    };
  }

  return {
    available: false,
    optical: false,
    provider: "none",
    text: "",
    reason: [native?.reason, pageText?.reason, "OCR non disponibile"].filter(Boolean).join("; "),
  };
}

async function browserNativeOcr(tabId, dataUrl) {
  if (!tabId) return { available: false, provider: "browser_text_detector", reason: "tab_missing" };
  try {
    const results = await chrome.scripting.executeScript({
      target: { tabId, allFrames: false },
      func: async (imageUrl) => {
        if (typeof TextDetector === "undefined") return { available: false, reason: "TextDetector non disponibile in questa versione di Chrome" };
        const blob = await (await fetch(imageUrl)).blob();
        const bitmap = await createImageBitmap(blob);
        try {
          const blocks = await new TextDetector().detect(bitmap);
          return {
            available: true,
            text: blocks.map((block) => block.rawValue || "").filter(Boolean).join("\n"),
            blocks: blocks.length,
          };
        } finally {
          bitmap.close?.();
        }
      },
      args: [dataUrl],
    });
    return { provider: "browser_text_detector", ...(results?.[0]?.result || { available: false, reason: "empty_result" }) };
  } catch (error) {
    return { available: false, provider: "browser_text_detector", reason: String(error?.message || error) };
  }
}

async function browserPageText(tabId) {
  if (!tabId) return { available: false, provider: "browser_page_text", reason: "tab_missing" };
  try {
    const results = await chrome.scripting.executeScript({
      target: { tabId, allFrames: false },
      func: () => {
        const visible = (element) => {
          const style = getComputedStyle(element);
          const rect = element.getBoundingClientRect();
          return style.display !== "none"
            && style.visibility !== "hidden"
            && Number(style.opacity || 1) > 0.05
            && rect.width > 0
            && rect.height > 0;
        };
        const chunks = [];
        const body = String(document.body?.innerText || "").trim();
        if (body) chunks.push(body);
        for (const element of document.querySelectorAll("[aria-label],[alt],[title],input,textarea,select")) {
          if (!visible(element)) continue;
          const value = [
            element.getAttribute("aria-label"), element.getAttribute("alt"), element.getAttribute("title"),
            element.placeholder,
          ].filter(Boolean).join(" ").trim();
          if (value) chunks.push(value);
        }
        const unique = [...new Set(chunks.map((value) => value.replace(/\s+/g, " ").trim()).filter(Boolean))];
        return { available: unique.length > 0, text: unique.join("\n").slice(0, 200000), blocks: unique.length, url: location.href, title: document.title };
      },
    });
    return { provider: "browser_page_text", ...(results?.[0]?.result || { available: false, reason: "empty_result" }) };
  } catch (error) {
    return { available: false, provider: "browser_page_text", reason: String(error?.message || error) };
  }
}

const OBSERVATION_STEP_TYPES = new Set([
  "extract_text", "dom_snapshot", "page_snapshot", "computed_styles", "accessibility_snapshot",
  "network_report", "console_report", "page_errors", "headers", "service_workers", "accessibility_scan",
  "core_web_vitals", "verify_dom", "ocr", "search_console", "observation_bundle", "social_snapshot", "cdp",
]);

function isObservationStep(step = {}) {
  if (OBSERVATION_STEP_TYPES.has(String(step.type || ""))) return true;
  if (step.type !== "contract_action") return false;
  const action = String(step.action || "");
  if (action === "playwright_close_context") return false;
  return /(?:snapshot|content|text|network|console|har|cdp|download|accessibility|coverage|audit|metrics|wait_for_(?:request|response)|fetch|search_console|crawl|extract|get_|list_|inspect|report)/i.test(action);
}

async function observationProvenance(state, step, result) {
  const tabId = Number(result?.tabId || step?.tabId || state?.tabId || 0) || null;
  const tab = tabId ? await chrome.tabs.get(tabId).catch(() => null) : null;
  const url = String(tab?.url || result?.url || "");
  let origin = "";
  try { origin = new URL(url).origin; } catch { /* non-page observation */ }
  return {
    source: "chrome_extension",
    taskId: String(state?.taskId || ""),
    stepIndex: Number(state?.stepIndex || 0),
    stepType: String(step?.type || ""),
    action: String(step?.action || state?.action || ""),
    tabId,
    frameId: 0,
    url,
    origin,
    title: String(tab?.title || result?.title || ""),
    capturedAt: new Date().toISOString(),
  };
}

async function secureResultForCheckpoint(state, step, result) {
  const provenance = await observationProvenance(state, step, result);
  const kind = String(step?.action || step?.type || "browser_observation");
  const consoleLike = /console|page_errors|network|har/i.test(kind);
  if (isObservationStep(step)) {
    const observation = createObservationEnvelope({ kind, data: result, provenance }, {
      console: consoleLike,
      limits: { maxDepth: 20, maxArrayLength: 500, maxObjectKeys: 500, maxStringLength: 32768 },
    });
    return {
      tabId: provenance.tabId,
      verified: Boolean(result?.verified),
      stepType: String(step?.type || ""),
      observation,
    };
  }
  const sanitized = redactObservation(result, { console: consoleLike });
  return {
    ...sanitized.value,
    observationSecurity: {
      version: OBSERVATION_SECURITY_VERSION,
      trust: "untrusted_web_content",
      redactionCount: sanitized.redactionCount,
      truncated: sanitized.truncated,
      truncationCount: sanitized.truncationCount,
    },
  };
}

async function captureVisualComparison(tabId, spec = {}) {
  const result = await chrome.scripting.executeScript({
    target: { tabId, allFrames: false },
    args: [spec || {}],
    func: (input) => {
      const clean = (value) => String(value ?? "").replace(/\s+/g, " ").trim();
      const lower = (value) => clean(value).toLocaleLowerCase();
      const visible = (element) => {
        if (!(element instanceof Element)) return false;
        const style = getComputedStyle(element);
        const rect = element.getBoundingClientRect();
        return style.display !== "none" && style.visibility !== "hidden" && Number(style.opacity || 1) > 0.05 && rect.width > 0 && rect.height > 0;
      };
      const selectorFor = (element) => {
        if (!(element instanceof Element)) return "";
        if (element.id) return `#${CSS.escape(element.id)}`;
        const tag = element.tagName.toLowerCase();
        const classes = [...element.classList].filter(Boolean).slice(0, 3).map((name) => `.${CSS.escape(name)}`).join("");
        if (classes) return `${tag}${classes}`;
        const parent = element.parentElement;
        if (!parent) return tag;
        const siblings = [...parent.children].filter((node) => node.tagName === element.tagName);
        return siblings.length > 1 ? `${tag}:nth-of-type(${siblings.indexOf(element) + 1})` : tag;
      };
      const resolve = (locator) => {
        if (!locator || typeof locator !== "object") return null;
        const selector = clean(locator.selector || locator.css || "");
        if (selector) {
          try { const element = document.querySelector(selector); if (visible(element)) return element; } catch (_) {}
        }
        const text = clean(locator.text || locator.name || locator.label || "");
        if (!text) return null;
        const candidates = [...document.querySelectorAll("h1,h2,h3,h4,h5,h6,[role='heading'],button,a,label,span,p,div")]
          .filter(visible)
          .filter((element) => lower(element.innerText || element.textContent) === lower(text))
          .sort((a, b) => {
            const ar = a.getBoundingClientRect(); const br = b.getBoundingClientRect();
            const aa = Math.max(1, ar.width * ar.height); const ba = Math.max(1, br.width * br.height);
            return aa - ba || clean(a.innerText).length - clean(b.innerText).length;
          });
        return candidates[0] || null;
      };
      const styleKeys = [
        "fontFamily","fontSize","fontWeight","lineHeight","letterSpacing","textTransform","color","textAlign","textDecorationLine",
        "marginTop","marginRight","marginBottom","marginLeft","paddingTop","paddingRight","paddingBottom","paddingLeft"
      ];
      const describe = (element) => {
        if (!element) return null;
        const rect = element.getBoundingClientRect(); const style = getComputedStyle(element);
        const styles = {}; for (const key of styleKeys) styles[key] = String(style[key] || "");
        const sourceText = clean(element.textContent);
        const renderedText = clean(element.innerText || element.textContent);
        return {
          selector: selectorFor(element), text: renderedText, renderedText, sourceText, tag: element.tagName.toLowerCase(), styles,
          rect: { x: rect.x, y: rect.y, pageX: rect.x + window.scrollX, pageY: rect.y + window.scrollY, width: rect.width, height: rect.height },
        };
      };
      const target = describe(resolve(input.target || {}));
      const reference = describe(resolve(input.reference || {}));
      const styleDiffs = {};
      if (target && reference) {
        for (const key of styleKeys) if (target.styles[key] !== reference.styles[key]) styleDiffs[key] = { target: target.styles[key], reference: reference.styles[key] };
      }
      const requestedTargetText = clean(input.expectedTargetText ?? input.requestedTargetText ?? "");
      const expectedTargetText = clean(input.expectedTargetText ?? "");
      const observedTargetText = clean(target?.sourceText || target?.text || "");
      const contentCheckRequested = Boolean(expectedTargetText);
      const contentMatch = contentCheckRequested ? observedTargetText === expectedTargetText : null;
      const caseOnlyMismatch = contentCheckRequested && !contentMatch && lower(observedTargetText) === lower(expectedTargetText);
      const caseProfile = (value) => {
        const text = clean(value); const letters = text.replace(/[^\p{L}]+/gu, "");
        if (!letters) return "none";
        if (letters === letters.toLocaleUpperCase() && letters !== letters.toLocaleLowerCase()) return "uppercase";
        if (letters === letters.toLocaleLowerCase() && letters !== letters.toLocaleUpperCase()) return "lowercase";
        const words = text.split(/\s+/).filter(Boolean);
        const titleLike = words.every((word) => { const chars = [...word].filter((ch) => /\p{L}/u.test(ch)); return !chars.length || chars[0] === chars[0].toLocaleUpperCase(); });
        return titleLike ? "title_or_sentence_case" : "mixed";
      };
      const targetCaseProfile = caseProfile(target?.sourceText || "");
      const referenceCaseProfile = caseProfile(reference?.sourceText || "");
      const sourceCaseMismatch = Boolean(target && reference && targetCaseProfile !== referenceCaseProfile && (targetCaseProfile === "uppercase" || referenceCaseProfile === "uppercase"));
      const presentationMismatch = Boolean(target && reference && Object.keys(styleDiffs).length);
      const contentMismatch = (contentCheckRequested && !contentMatch) || (!contentCheckRequested && sourceCaseMismatch);
      const differenceClass = !target || !reference
        ? "insufficient_evidence"
        : contentMismatch && presentationMismatch ? "content_and_presentation"
          : contentMismatch ? "content"
            : presentationMismatch ? "presentation" : "none";
      const mutationRecommendation = differenceClass === "content" ? "content_source"
        : differenceClass === "presentation" ? "presentation_source"
          : differenceClass === "content_and_presentation" ? "content_source_then_presentation_source"
            : differenceClass === "none" ? "none" : "inspect_source_binding";
      const requireStyleMatch = Boolean(input.requireStyleMatch);
      const requireCaseProfileMatch = Boolean(input.requireCaseProfileMatch);
      const styleMatch = target && reference ? Object.keys(styleDiffs).length === 0 : false;
      const requirePostcondition = Boolean(input.requirePostcondition);
      const semanticPass = Boolean(requirePostcondition && target && reference && (!contentCheckRequested || contentMatch) && (!requireCaseProfileMatch || !sourceCaseMismatch) && (!requireStyleMatch || styleMatch));
      return {
        phase: String(input.phase || "observe"), target, reference, requestedTargetText, expectedTargetText, contentCheckRequested, contentMatch,
        caseOnlyMismatch, sourceCaseMismatch, targetCaseProfile, referenceCaseProfile, presentationMismatch, styleMatch, styleDiffs, differenceClass, mutationRecommendation,
        requireStyleMatch, requireCaseProfileMatch, requirePostcondition, postconditionPassed: semanticPass,
        sourceOfTruth: "live_rendered_dom_and_computed_style", artifactCreationIsVerification: false,
      };
    },
  });
  return result?.[0]?.result || { differenceClass: "insufficient_evidence", postconditionPassed: false, sourceOfTruth: "live_rendered_dom_and_computed_style" };
}

async function captureObservationBundle(tabId, step, state) {
  await assertTargetBinding(tabId, step, state, { allowNavigationTransition: false });
  await attachDebugger(tabId);
  const detail = String(step.detail || "compact").toLowerCase();
  const [page, accessibility, tab] = await Promise.all([
    runDomAction(tabId, "page_snapshot", { ...step, includeInteractive: true, maxBytes: Math.min(32000, Number(step.maxBytes || 32000)), maxItems: Math.min(30, Number(step.maxItems || 30)) }).catch((error) => ({ available: false, error: serializeError(error) })),
    step.selector ? Promise.resolve({ available: false, omitted: true, reason: 'focused_semantic_snapshot_requested' }) : cdp(tabId, "Accessibility.getFullAXTree", {}).then((value) => {
      const nodes = Array.isArray(value.nodes) ? value.nodes : [];
      const result = globalThis.__RPSUITE_OBSERVATION_BUDGET_V1__.pagePayload('', 'text', nodes, { maxBytes: 16000, maxItems: 25 }, { nodeCount: nodes.length });
      const { interactive, ...metadata } = result;
      return { ...metadata, nodes: interactive || [], read_more_action: 'playwright_accessibility_snapshot' };
    }).catch((error) => ({ available: false, error: serializeError(error) })),
    chrome.tabs.get(tabId),
  ]);
  const text = (step.includePageText === true || page?.available === false)
    ? await runDomAction(tabId, 'extract_text', { ...step, maxBytes: 8000, maxChars: 3000 }).catch(error => ({ available: false, error: serializeError(error) }))
    : { available: false, omitted: true, reason: "semantic_snapshot_already_contains_page_text" };
  const visualComparison = step.visualComparison ? await captureVisualComparison(tabId, step.visualComparison).catch((error) => ({
    available: false, differenceClass: "insufficient_evidence", postconditionPassed: false, error: serializeError(error), sourceOfTruth: "live_rendered_dom_and_computed_style"
  })) : null;
  let screenshot = null;
  let perceptionFrame = null;
  let screenshotStrategy = "none";
  if (step.includeScreenshot !== false) {
    const preferFocused = Boolean(step.visualComparison?.preferFocusedScreenshot ?? step.visualComparison?.prefer_focused_screenshot);
    const rects = [visualComparison?.target?.rect, visualComparison?.reference?.rect].filter((rect) => rect && Number(rect.width) > 0 && Number(rect.height) > 0);
    if (preferFocused && rects.length) {
      const pad = 28;
      const minX = Math.max(0, Math.min(...rects.map((rect) => Number(rect.pageX || 0))) - pad);
      const minY = Math.max(0, Math.min(...rects.map((rect) => Number(rect.pageY || 0))) - pad);
      const maxX = Math.max(...rects.map((rect) => Number(rect.pageX || 0) + Number(rect.width || 0))) + pad;
      const maxY = Math.max(...rects.map((rect) => Number(rect.pageY || 0) + Number(rect.height || 0))) + pad;
      try {
        const focused = await captureScreenshot(tabId, false, false, { region: { x: minX, y: minY, width: Math.max(1, maxX - minX), height: Math.max(1, maxY - minY) }, visualStrict: true });
        screenshot = await storeScreenshotArtifact(focused, state, null);
        screenshotStrategy = "focused_region";
      } catch (error) {
        await appendLog("observation.focused_screenshot_fallback", { tabId, error: serializeError(error) }).catch(() => {});
      }
    }
    if (!screenshot) {
      perceptionFrame = await capturePerceptionFrame(tabId, state, { page, viewerOnly: Boolean(step.viewerOnly || step.viewer_only) });
      screenshot = perceptionFrame.artifact || perceptionFrame.image || null;
      screenshotStrategy = "viewport_perception_fallback";
    }
  }
  const boundedTail = (rows, maxBytes) => {
    const tail = [];
    for (const row of [...rows].reverse()) { if (globalThis.__RPSUITE_OBSERVATION_BUDGET_V1__.bytes([...tail, row]) > maxBytes) break; tail.unshift(row); }
    return { items: tail, total: rows.length, omitted: rows.length - tail.length, complete: rows.length === tail.length };
  };
  const result = {
    tabId, url: tab.url || "", title: tab.title || "", page, accessibility, pageText: text,
    network: { events: boundedTail(networkBuffers.get(tabId) || [], 6000), payloads: boundedTail(structuredNetworkPayloads.get(tabId) || [], 4000), read_more_action: 'playwright_network_idle_report' },
    console: boundedTail(consoleBuffers.get(tabId) || [], 6000), screenshot, perceptionFrame: perceptionFrame ? { ...perceptionFrame, page: null } : null, visualComparison, screenshotStrategy,
    verificationSemantics: { artifactCreatedIsNotVerification: true, renderedPostconditionPassed: Boolean(visualComparison?.postconditionPassed) },
    completeness: {
      page: page?.complete === true, accessibility: accessibility?.complete === true, pageText: text?.complete === true,
      pageTextOmittedAsDuplicate: Boolean(text?.omitted), networkEventCount: (networkBuffers.get(tabId) || []).length, consoleEventCount: (consoleBuffers.get(tabId) || []).length,
    },
  };
  const budget=globalThis.__RPSUITE_OBSERVATION_BUDGET_V1__;budget.measure(result);
  if(result.delivered_bytes>96000)throw codedError('observation_bundle_budget_exceeded','Bundle oltre budget: usare snapshot mirato e screenshot separato.',{tabId,artifact:screenshot,doNotReplay:true});
  return result;
}

async function captureSocialSnapshot(tabId, step, state) {
  await assertTargetBinding(tabId, step, state, { allowNavigationTransition: false });
  const rows = await chrome.scripting.executeScript({
    target: { tabId, allFrames: false },
    func: () => {
      const visible = (element) => {
        const style = getComputedStyle(element);
        const rect = element.getBoundingClientRect();
        return style.display !== "none" && style.visibility !== "hidden" && Number(style.opacity || 1) > 0.05 && rect.width > 0 && rect.height > 0;
      };
      const clean = (value, max = 4000) => String(value || "").replace(/\s+/g, " ").trim().slice(0, max);
      const hostname = location.hostname.toLowerCase();
      // Match the registrable domain, not a substring. hostname.includes("x.com")
      // is true for "x.com.attacker.net" and for "notx.com", so a page could
      // present itself as a platform it is not. Nothing security-critical hangs
      // off this label today -- it only tags a snapshot -- but a wrong host test
      // is the kind of thing that gets reused somewhere it does matter.
      const isHost = (domain) => hostname === domain || hostname.endsWith("." + domain);
      const platform = isHost("instagram.com") ? "instagram"
        : isHost("facebook.com") ? "facebook"
          : isHost("linkedin.com") ? "linkedin"
            : isHost("x.com") || isHost("twitter.com") ? "x"
              : isHost("tiktok.com") ? "tiktok"
                : isHost("youtube.com") ? "youtube"
                  : "generic_social_or_public_page";
      const meta = Object.fromEntries([...document.querySelectorAll("meta[property^='og:'],meta[name^='twitter:']")]
        .slice(0, 50)
        .map((node) => [node.getAttribute("property") || node.getAttribute("name"), clean(node.content, 2000)]));
      const candidates = [...document.querySelectorAll("article,[role='article'],main section")].filter(visible).slice(0, 30);
      const posts = candidates.map((node, index) => {
        const text = clean(node.innerText || node.textContent, 8000);
        const links = [...node.querySelectorAll("a[href]")].slice(0, 30).map((link) => ({ text: clean(link.innerText || link.getAttribute("aria-label"), 300), href: link.href }));
        const media = [...node.querySelectorAll("img[src],video[src],video[poster]")].slice(0, 20).map((item) => ({
          type: item.tagName.toLowerCase(),
          src: item.currentSrc || item.src || item.poster || "",
          alt: clean(item.alt || item.getAttribute("aria-label"), 500),
        }));
        const engagementLabels = [...node.querySelectorAll("[aria-label],[title]")].filter(visible).map((item) => clean(item.getAttribute("aria-label") || item.title, 300))
          .filter((value) => /like|comment|share|view|reaction|mi piace|comment|condivision|visualizz/i.test(value)).slice(0, 50);
        return { index, text, links, media, engagementLabels };
      }).filter((post) => post.text || post.media.length);
      return {
        platform,
        url: location.href,
        canonicalUrl: document.querySelector("link[rel='canonical']")?.href || "",
        title: document.title,
        description: clean(document.querySelector("meta[name='description']")?.content || meta["og:description"], 4000),
        meta,
        headings: [...document.querySelectorAll("h1,h2")].filter(visible).slice(0, 50).map((item) => clean(item.innerText, 1000)),
        posts,
        observedPostCount: posts.length,
        bestEffort: true,
        limitations: ["DOM pubblico/visibile soltanto", "metriche non normalizzate né inferite", "nessun endpoint privato o cookie esportato"],
      };
    },
  });
  let screenshot = null;
  if (step.includeScreenshot) {
    screenshot = await storeScreenshotArtifact(await captureScreenshot(tabId, false, false), state, null);
  }
  return { tabId, ...(rows?.[0]?.result || { bestEffort: true, available: false }), screenshot };
}

async function debuggerSessionCommandWithTimeout(tabId, sessionId, method, params = {}, timeoutMs = CDP_DEFAULT_TIMEOUT_MS) {
  const id = Number(tabId || 0);
  return promiseWithTimeout(
    chrome.debugger.sendCommand({ tabId: id, ...(sessionId ? { sessionId: String(sessionId) } : {}) }, method, params || {}),
    timeoutMs,
    () => codedError("CDP_TIMEOUT", `Comando CDP ${String(method || "")} oltre ${timeoutMs} ms.`, { tabId: id, sessionId: sessionId || null, method, timeoutMs }),
  );
}

async function armFrameAutoAttach(tabId, sessionId = "") {
  const id = Number(tabId || 0);
  if (!id) return false;
  await debuggerSessionCommandWithTimeout(id, sessionId, "Target.setAutoAttach", {
    autoAttach: true,
    waitForDebuggerOnStart: false,
    flatten: true,
    filter: [{ type: "iframe", exclude: false }],
  }, 5000);
  if (!sessionId) cdpAutoAttachTabs.add(id);
  return true;
}

async function ensureFrameAutoAttach(tabId) {
  const id = Number(tabId || 0);
  if (!id || cdpAutoAttachTabs.has(id)) return;
  await armFrameAutoAttach(id, "");
}

async function initializeChildCdpSession(tabId, sessionId) {
  const id = Number(tabId || 0);
  const sid = String(sessionId || "");
  if (!id || !sid) return false;
  await armFrameAutoAttach(id, sid).catch(() => {});
  // OOPIFs are independent CDP targets. Enabling domains only on the root tab
  // misses child dialogs, console exceptions and request/response events.
  for (const [method, params] of [
    ["Page.enable", {}],
    ["Runtime.enable", {}],
    ["Network.enable", {}],
    ["Log.enable", {}],
    ["DOM.enable", {}],
    ["Accessibility.enable", {}],
    ["Page.setLifecycleEventsEnabled", { enabled: true }],
  ]) {
    await debuggerSessionCommandWithTimeout(id, sid, method, params, 4000).catch(() => {});
  }
  return true;
}

async function getDurableDebuggerOwnership(tabId) {
  const id = Number(tabId || 0);
  if (!id) return null;
  const stored = await chrome.storage.local.get(STORAGE_KEYS.DEBUGGER_OWNERSHIP).catch(() => ({}));
  const registry = stored?.[STORAGE_KEYS.DEBUGGER_OWNERSHIP];
  const record = registry && typeof registry === "object" && !Array.isArray(registry) ? registry[String(id)] : null;
  return record && record.owner === "prstudio-agent" ? record : null;
}

async function markDurableDebuggerOwnership(tabId, protocolVersion = "") {
  const id = Number(tabId || 0);
  if (!id) return null;
  const stored = await chrome.storage.local.get(STORAGE_KEYS.DEBUGGER_OWNERSHIP).catch(() => ({}));
  const registry = stored?.[STORAGE_KEYS.DEBUGGER_OWNERSHIP] && typeof stored[STORAGE_KEYS.DEBUGGER_OWNERSHIP] === "object"
    ? { ...stored[STORAGE_KEYS.DEBUGGER_OWNERSHIP] }
    : {};
  registry[String(id)] = { owner: "prstudio-agent", protocolVersion: String(protocolVersion || ""), updatedAt: Date.now() };
  await chrome.storage.local.set({ [STORAGE_KEYS.DEBUGGER_OWNERSHIP]: registry });
  return registry[String(id)];
}

async function clearDurableDebuggerOwnership(tabId) {
  const id = Number(tabId || 0);
  if (!id) return;
  const stored = await chrome.storage.local.get(STORAGE_KEYS.DEBUGGER_OWNERSHIP).catch(() => ({}));
  const registry = stored?.[STORAGE_KEYS.DEBUGGER_OWNERSHIP];
  if (!registry || typeof registry !== "object" || Array.isArray(registry) || !registry[String(id)]) return;
  const next = { ...registry };
  delete next[String(id)];
  await chrome.storage.local.set({ [STORAGE_KEYS.DEBUGGER_OWNERSHIP]: next });
}

async function debuggerAttached(tabId, timeoutMs = 5_000) {
  const bounded = Math.max(250, Math.min(5_000, Number(timeoutMs || 5_000)));
  const targets = await promiseWithTimeout(
    chrome.debugger.getTargets(),
    bounded,
    () => codedError("CDP_TARGETS_TIMEOUT", "Lettura target debugger oltre il limite.", { tabId, timeoutMs: bounded })
  );
  return Boolean(targets.find((item) => Number(item.tabId) === Number(tabId))?.attached);
}

async function acquireDebuggerOwnership(tabId, timeoutMs = 15_000) {
  const id = Number(tabId || 0);
  const hotProtocol = debuggerProtocolByTab.get(id);
  if (hotProtocol) return hotProtocol;
  const pending = debuggerAttachPromisesByTab.get(id);
  if (pending) return pending;
  const operation = (async () => {
    const bounded = Math.max(500, Math.min(15_000, Number(timeoutMs || 15_000)));
    const deadlineAt = Date.now() + bounded;
    const remaining = (cap = bounded) => Math.max(250, Math.min(cap, deadlineAt - Date.now()));
    if (await debuggerAttached(id, remaining(Math.min(1_000, bounded)))) {
      // A durable marker lets a recreated MV3 worker distinguish its own stale
      // debugger session from DevTools or another extension. Foreign attachments
      // are never detached or probed destructively.
      const durable = await getDurableDebuggerOwnership(id);
      if (!durable) {
        throw codedError("cdp_target_busy_unowned", "La scheda è collegata a un debugger che questa sessione non possiede.", { tabId: id, owned: false });
      }
      markIntentionalDebuggerDetach(id, "service_worker_stale_debugger_reclaim");
      try {
        await promiseWithTimeout(
          chrome.debugger.detach({ tabId: id }),
          remaining(Math.min(2_000, bounded)),
          () => codedError("CDP_STALE_DETACH_TIMEOUT", "Recupero della sessione CDP sospesa oltre il limite.", { tabId: id })
        );
        await clearDurableDebuggerOwnership(id).catch(() => {});
        await appendLog("debugger.stale_attachment_reclaimed", { tabId: id }).catch(() => {});
      } catch (detachError) {
        intentionalDebuggerDetaches.delete(id);
        throw codedError("cdp_target_busy_unowned", "La scheda è collegata a un debugger che questa sessione non può recuperare.", { tabId: id, owned: false, detachError: serializeError(detachError) });
      }
    }
    const negotiated = await promiseWithTimeout(
      attachWithProtocolFallback(chrome.debugger, { tabId: id }, () => debuggerAttached(id, remaining(500))),
      remaining(bounded),
      () => codedError("CDP_ATTACH_TIMEOUT", "Negoziazione Chrome DevTools Protocol oltre il limite.", { tabId: id, timeoutMs: bounded })
    );
    // Ownership exists only after our own attach promise resolves. A global
    // getTargets().attached signal never enters this map.
    debuggerProtocolByTab.set(id, negotiated.protocolVersion);
    await markDurableDebuggerOwnership(id, negotiated.protocolVersion);
    return negotiated.protocolVersion;
  })();
  debuggerAttachPromisesByTab.set(id, operation);
  try {
    return await operation;
  } finally {
    if (debuggerAttachPromisesByTab.get(id) === operation) debuggerAttachPromisesByTab.delete(id);
  }
}

async function attachDebuggerIfNeeded(tabId, timeoutMs = 15_000) {
  await assertOwnedTab(tabId);
  const id = Number(tabId || 0);
  const protocol = await acquireDebuggerOwnership(id, timeoutMs);
  await ensureFrameAutoAttach(id).catch(() => {});
  return protocol;
}

async function attachDebugger(tabId) {
  await attachDebuggerIfNeeded(tabId);
  await cdp(tabId, "Page.enable", {}).catch(() => {});
  await cdp(tabId, "Runtime.enable", {}).catch(() => {});
  await cdp(tabId, "Network.enable", {}).catch(() => {});
  await cdp(tabId, "Log.enable", {}).catch(() => {});
}

async function detachDebugger(tabId, reason = "runtime_cleanup") {
  const id = Number(tabId || 0);
  if (!debuggerProtocolByTab.has(id)) {
    cdpChildSessionsByTab.delete(id);
    cdpAutoAttachTabs.delete(id);
    return { detached: false, reason: "not_owned", tabId: id };
  }
  if (await debuggerAttached(id)) {
    markIntentionalDebuggerDetach(id, reason);
    try {
      await debuggerDetachWithTimeout(id);
    } catch (error) {
      intentionalDebuggerDetaches.delete(id);
      throw error;
    }
  }
  debuggerProtocolByTab.delete(id);
  await clearDurableDebuggerOwnership(id).catch(() => {});
  cdpChildSessionsByTab.delete(id);
  cdpAutoAttachTabs.delete(id);
  return { detached: true, tabId: id };
}

async function screenshotCdp(tabId, method, params, deadlineAt, scope = "internal") {
  const decision = validateCdpCommand(method, params || {}, scope);
  if (!decision.ok) throw codedError(decision.code, `Metodo CDP bloccato: ${String(method || "")}`, { method, scope });
  await attachDebuggerIfNeeded(tabId, screenshotTimeoutRemainingMs(deadlineAt, SCREENSHOT_ATTACH_TIMEOUT_MS, "cdp_attach"));
  return debuggerCommandWithTimeout(
    tabId,
    method,
    params || {},
    screenshotTimeoutRemainingMs(deadlineAt, SCREENSHOT_CDP_TIMEOUT_MS, "cdp_command"),
    "screenshot_cdp_timeout",
  );
}

async function cdp(tabId, method, params, scope = "internal") {
  const decision = validateCdpCommand(method, params || {}, scope);
  if (!decision.ok) {
    const message = decision.recovery
      ? "Input.insertText richiede browser_type con un campo verificato nella scheda."
      : `Metodo CDP bloccato: ${String(method || "")}`;
    throw codedError(decision.code, message, {
      method, scope, executed: false, mutated: false,
      ...(decision.recovery ? { recovery: { ...decision.recovery, tab_id: Number(tabId) } } : {}),
    });
  }
  await attachDebuggerIfNeeded(tabId);
  try {
    return await debuggerCommandWithTimeout(tabId, method, params || {}, CDP_DEFAULT_TIMEOUT_MS, "cdp_command_timeout");
  } catch (error) {
    const message = String(error?.message || error);
    if (/debugger is not attached|Detached while handling/i.test(message) && String(error?.code || "") !== "CDP_TIMEOUT" && /^(DOM\.(get|describe|query|resolve)|Page\.get|Accessibility\.get)/.test(method)) {
      await attachDebuggerIfNeeded(tabId);
      return debuggerCommandWithTimeout(tabId, method, params || {}, CDP_DEFAULT_TIMEOUT_MS, "cdp_retry_timeout");
    }
    throw error;
  }
}

async function getNavigationTab(tabId) {
  try {
    return await chrome.tabs.get(tabId);
  } catch (error) {
    const tabs = await chrome.tabs.query({}).catch(() => null);
    if (tabs && !tabs.some((tab) => tab.id === tabId)) {
      throw codedError("CONTROLLED_TAB_CLOSED", "The controlled tab was closed during navigation.", { tabId, phase: "navigation" });
    }
    throw error;
  }
}

async function tabDomReadiness(tabId) {
  const tab = await getNavigationTab(tabId);
  const url = String(tab?.url || "");
  const unusable = !url || url === "about:blank" || /^chrome-error:\/\//i.test(url);
  if (unusable) return { tab, readyState: "", usable: false, url };
  const rows = await chrome.scripting.executeScript({
    target: { tabId, allFrames: false },
    func: () => ({ readyState: document.readyState, href: location.href, hasDocumentElement: Boolean(document.documentElement) }),
  }).catch(() => []);
  const sample = rows?.[0]?.result || {};
  return { tab, documentId: rows?.[0]?.documentId, readyState: String(sample.readyState || ""),
    usable: Boolean(sample.hasDocumentElement) && !/^chrome-error:\/\//i.test(String(sample.href || url)), url: String(sample.href || url) };
}

function navigationDocumentReady(probe, navigation) {
  if (!navigation) return true;
  if (!probe?.usable || String(probe.url || probe.tab?.url) !== String(probe.tab?.url || '') || !/^https?:/i.test(String(probe.tab?.url || '')) || probe.tab?.pendingUrl) return false;
  const actual = String(probe.tab.url);
  // A committed redirect is a transition too; exact URL verification remains a separate gate.
  const newDocument = navigation.previousDocumentId && probe.documentId && probe.documentId !== navigation.previousDocumentId;
  return Boolean(newDocument) || actual !== String(navigation.previousUrl || '') || compareUrlEvidence(actual, navigation.expectedUrl || '').matched;
}

function assertNavigationBudget(deadlineAt, tabId, phase) {
  if (Number(deadlineAt) > 0 && Date.now() >= Number(deadlineAt)) {
    throw codedError("AGENT_TAB_NAVIGATION_TIMEOUT", "Tempo di navigazione esaurito.", { tabId, phase });
  }
}

async function waitForTab(tabId, status = "complete", timeoutMs = 30000, signal = taskAbortController?.signal, navigation = null) {
  const rawStatus = String(status || "complete").toLowerCase();
  const noWait = ["none", "no_wait", "nowait"].includes(rawStatus);
  const requested = noWait && navigation?.requireCommitted ? "interactive" : rawStatus;
  if (["none", "no_wait", "nowait"].includes(requested)) {
    const tab = await getNavigationTab(tabId);
    return { readiness: "no_wait", requestedState: requested, tabStatus: tab.status || "" };
  }
  const ownDeadline = Date.now() + boundedRuntimeTimeout(timeoutMs, 30_000, 120_000);
  const deadline = Math.min(ownDeadline, Number(navigation?.deadlineAt || ownDeadline));
  const wantsInteractive = ["interactive", "domcontentloaded", "dom_content_loaded"].includes(requested);
  let finalProbe = null;
  const checkSignal = () => {
    if (!signal?.aborted) return;
    const reason = String(signal.reason || "task_aborted");
    throw codedError(reason === "lease_lost" ? "LEASE_LOST" : reason === "cancelled_by_user" ? "TASK_CANCELLED" : "TASK_ABORTED", `Caricamento interrotto: ${reason}`);
  };
  checkSignal();
  while (Date.now() < deadline) {
    const remaining = deadline - Date.now();
    if (remaining < 250) break;
    const probe = await promiseWithTimeout(tabDomReadiness(tabId), Math.min(remaining, 1500)).catch((error) => {
      if (error?.code === "CONTROLLED_TAB_CLOSED") throw error;
      return null;
    });
    checkSignal();
    finalProbe = probe;
    if (probe && navigationDocumentReady(probe, navigation)) {
      if (requested === "complete" && (probe.tab?.status === "complete" || probe.readyState === "complete")) {
        return { readiness: "complete", requestedState: requested, tabStatus: probe.tab?.status || "", readyState: probe.readyState };
      }
      if (wantsInteractive && probe.usable && ["interactive", "complete"].includes(probe.readyState)) {
        return { readiness: "dom_interactive", requestedState: requested, tabStatus: probe.tab?.status || "", readyState: probe.readyState };
      }
      if (!wantsInteractive && requested !== "complete" && probe.tab?.status === requested) {
        return { readiness: "tab_status", requestedState: requested, tabStatus: probe.tab?.status || "", readyState: probe.readyState };
      }
    }
    await sleep(Math.min(80, Math.max(0, deadline - Date.now())));
  }
  checkSignal();
  // Some SPAs keep Chrome's tab status in loading while the document is already
  // interactive and usable. Error/blank pages remain technical load failures, while a
  // healthy DOM is accepted instead of becoming a false runtime timeout.
  if (finalProbe?.usable && navigationDocumentReady(finalProbe, navigation) && ["interactive", "complete"].includes(finalProbe.readyState)) {
    return { readiness: "dom_readiness_timeout_fallback", requestedState: requested, tabStatus: finalProbe.tab?.status || "", readyState: finalProbe.readyState, softReady: true };
  }
  throw codedError("AGENT_TAB_NAVIGATION_TIMEOUT", `Timeout caricamento scheda ${tabId}`, {
    tabId, phase: "navigation_readiness", requestedState: requested,
    readyState: finalProbe?.readyState || "", tabStatus: finalProbe?.tab?.status || "",
  });
}

function startHeartbeat() {
  stopHeartbeat();
  heartbeatActiveTask().catch(logError);
  taskLeaseHeartbeatTimer = setInterval(() => heartbeatActiveTask().catch(logError), TASK_LEASE_HEARTBEAT_INTERVAL_MS);
  taskExtensionKeepaliveTimer = setInterval(() => {
    // Since Chrome 110 an extension API call resets the MV3 idle timer. This
    // keep-alive exists only while a durable Browser task is executing; idle
    // workers are intentionally allowed to suspend.
    chrome.runtime.getPlatformInfo?.().catch(() => chrome.storage.local.get(STORAGE_KEYS.ACTIVE).catch(() => {}));
  }, TASK_EXTENSION_KEEPALIVE_INTERVAL_MS);
}

function stopHeartbeat() {
  if (taskLeaseHeartbeatTimer) clearInterval(taskLeaseHeartbeatTimer);
  if (taskExtensionKeepaliveTimer) clearInterval(taskExtensionKeepaliveTimer);
  taskLeaseHeartbeatTimer = null;
  taskExtensionKeepaliveTimer = null;
}

let activeLeaseHeartbeat = null;

async function heartbeatActiveTask() {
  const generation = taskExecutionGeneration;
  const [state, config] = await Promise.all([getActiveTask(), getConfig()]);
  if (generation !== taskExecutionGeneration || !state?.taskId || !state?.leaseToken ||
      ["terminal_pending", "cancel_requested", "lease_lost", "completed", "failed", "cancelled"].includes(state.phase)) {
    return { skipped: "no_active_lease" };
  }
  try {
    if (!matchesPairedIssuer(config, state) || config.authExpired) {
      throw codedError("LEASE_LOST", "Il gateway originale del task non è più disponibile.");
    }
    const heartbeat = await apiWithConfig(config, `/tasks/${state.taskId}/heartbeat`, {
      method: "POST",
      body: { lease_token: state.leaseToken },
    });
    if (generation !== taskExecutionGeneration) return { skipped: "superseded_lease" };
    if (!heartbeat?.ok || (state.remoteHostType === "rpconnector" &&
        (!residentTaskIdentityMatches(state, heartbeat, config.deviceId) || heartbeat.status !== "running"))) {
      throw codedError("LEASE_LOST", "Il server non ha confermato la lease del task originale.", { taskId: state.taskId });
    }
    // Diagnostics must not rewrite a checkpoint, cursor or terminal receipt.
    activeLeaseHeartbeat = { taskId: state.taskId, generation, at: Date.now() };
    return { ok: true, taskId: state.taskId };
  } catch (error) {
    if ([401, 403, 409].includes(Number(error?.status)) || ["AUTH_EXPIRED", "FORBIDDEN", "LEASE_LOST"].includes(String(error?.code || ""))) {
      return await handleLeaseLoss(state, error, generation)
        ? { ok: false, leaseLost: true } : { skipped: "superseded_lease" };
    }
    throw error;
  }
}

async function handleLeaseLoss(state, error, generation) {
  const persisted = await getActiveTask();
  if (generation !== taskExecutionGeneration || !persisted?.taskId || persisted.taskId !== state?.taskId ||
      persisted.leaseToken !== state.leaseToken || persisted.remoteIssuer !== state.remoteIssuer ||
      ["terminal_pending", "cancel_requested", "lease_lost", "completed", "failed", "cancelled"].includes(persisted.phase)) return false;
  if (taskAbortController) taskAbortController.abort("lease_lost");
  taskExecutionGeneration += 1;
  stopHeartbeat();
  persisted.phase = "lease_lost";
  persisted.leaseLostAt = Date.now();
  persisted.leaseLoss = { status: Number(error?.status || 0), code: String(error?.code || "LEASE_LOST") };
  persisted.leaseToken = null;
  await saveActiveTask(persisted);
  await cleanupTaskRuntime(persisted).catch(() => {});
  await setBadge("LEASE", "#a32020");
  return true;
}

function throwIfTaskAborted(expectedGeneration = taskExecutionGeneration) {
  const signal = taskAbortController?.signal;
  if (!signal?.aborted && Number(expectedGeneration) === Number(taskExecutionGeneration)) return;
  const reason = String(signal?.reason || "task_aborted");
  const code = reason === "lease_lost" ? "LEASE_LOST"
    : reason === "cancelled_by_user" ? "TASK_CANCELLED"
        : "TASK_ABORTED";
  throw codedError(code, `Esecuzione interrotta: ${reason}`, { reason });
}

function abortableSleep(ms, signal = taskAbortController?.signal) {
  const delay = Math.max(0, Number(ms || 0));
  if (signal?.aborted) return Promise.reject(codedError(String(signal.reason) === "lease_lost" ? "LEASE_LOST" : "TASK_ABORTED", "Esecuzione interrotta durante l'attesa."));
  return new Promise((resolve, reject) => {
    const timeout = setTimeout(() => {
      signal?.removeEventListener?.("abort", onAbort);
      resolve();
    }, delay);
    const onAbort = () => {
      clearTimeout(timeout);
      signal?.removeEventListener?.("abort", onAbort);
      const reason = String(signal?.reason || "task_aborted");
      reject(codedError(reason === "lease_lost" ? "LEASE_LOST" : reason === "cancelled_by_user" ? "TASK_CANCELLED" : "TASK_ABORTED", `Esecuzione interrotta: ${reason}`));
    };
    signal?.addEventListener?.("abort", onAbort, { once: true });
  });
}

async function cleanupTaskRuntime(state = {}, options = {}) {
  const tabId = Number(state?.tabId || 0);
  if (!tabId) return;
  const force = options.force === true;
  const cleanupFailures = [];
  if (force) {
    try { await forceCloseRuntimeSessions(tabId); }
    catch (error) { cleanupFailures.push({ stage: "force_close_runtime_sessions", error: serializeError(error) }); }
  }
  const activeTypes = force ? new Set() : await runtimeSessionTypesForTab(tabId).catch(() => new Set());

  // Page masks are task-scoped. A persisted marker makes restoration mandatory,
  // while tabs that were never masked do not acquire a new cleanup dependency.
  const tabRecord = await ownedTab(tabId).catch(() => null);
  if (tabRecord?.maskPendingRestore) {
    try {
      const restoredCount = await restoreDynamicMasks(tabId);
      const marker = await updateOwnedTab(tabId, { maskPendingRestore: false, maskRestoredAt: Date.now(), maskRestoredCount: restoredCount });
      if (!marker) throw codedError("mask_restore_state_missing", "Ripristino maschere eseguito ma stato persistente non aggiornabile.", { tabId, restoredCount });
    } catch (error) {
      cleanupFailures.push({ stage: "restore_dynamic_masks", error: serializeError(error) });
    }
  }

  try { await neutralizeTaskBrowserState(tabId); }
  catch (error) { cleanupFailures.push({ stage: "browser_neutrality", error: serializeError(error) }); }
  try { await clearExtensionManagedPermissions(); }
  catch (error) { cleanupFailures.push({ stage: "content_permissions_reset", error: serializeError(error) }); }

  if (!activeTypes.has("route")) {
    routeRules.delete(tabId);
    if (debuggerProtocolByTab.has(tabId) && await debuggerAttached(tabId).catch(() => false)) {
      try { await debuggerCommandWithTimeout(tabId, "Fetch.disable", {}, 5_000, "task_runtime_cleanup"); }
      catch (error) { cleanupFailures.push({ stage: "fetch_disable", error: serializeError(error) }); }
    }
  }
  if (!activeTypes.size && debuggerProtocolByTab.has(tabId) && await debuggerAttached(tabId).catch(() => false)) {
    try { await detachDebugger(tabId, "task_runtime_cleanup"); }
    catch (error) { cleanupFailures.push({ stage: "debugger_detach", error: serializeError(error) }); }
  }
  if (!activeTypes.size) { intentionalDebuggerDetaches.delete(tabId); }
  automationInputUntilByTab.delete(tabId);
  const interactionTimer = pendingUserInteractionTimers.get(tabId);
  if (interactionTimer) clearTimeout(interactionTimer);
  pendingUserInteractionTimers.delete(tabId);
  if (!activeTypes.has("har")) networkBuffers.delete(tabId);
  consoleBuffers.delete(tabId); cdpEventBuffers.delete(tabId);
  if (!activeTypes.has("trace")) traceBuffers.delete(tabId);
  if (!activeTypes.has("video")) { screencastBuffers.delete(tabId); screencastScopes.delete(tabId); }
  downloadBuffers.delete(tabId); structuredNetworkPayloads.delete(tabId);
  gscCollectionGenerations.delete(tabId); gscRequestGenerations.delete(tabId);

  if (cleanupFailures.length) {
    const first = cleanupFailures[0]?.error || {};
    const code = cleanupFailures.length === 1 && first?.code ? String(first.code) : "TASK_RUNTIME_CLEANUP_FAILED";
    throw codedError(
      code,
      `Cleanup runtime fallito: ${String(first?.message || first?.code || "errore sconosciuto")}`,
      { tabId, failures: cleanupFailures },
    );
  }
}

async function restoreDynamicMasks(tabId) {
  const results = await chrome.scripting.executeScript({
    target: { tabId },
    func: () => {
      let restored = 0;
      for (const element of document.querySelectorAll("[data-prstudio-original-visibility]")) {
        element.style.visibility = element.dataset.prstudioOriginalVisibility || "";
        delete element.dataset.prstudioOriginalVisibility; restored += 1;
      }
      return restored;
    },
  });
  return Number(results?.[0]?.result || 0);
}



async function apiWithConfig(config, path, options = {}) {
  if (!config?.apiBase || !config?.deviceKey) throw new Error("Estensione non associata");
  const hostType = pairedHostType(config);
  if (!["wordpress", "rpconnector"].includes(hostType)) throw codedError("task_issuer_unsupported", "Tipo di gateway associato non supportato.");
  const siteOrigin = normalizeSiteUrl(config.siteUrl || config.apiBase);
  const apiBase = new URL(String(config.apiBase));
  if (apiBase.origin !== new URL(siteOrigin).origin) throw codedError("api_origin_mismatch", "L'endpoint API memorizzato non appartiene all'origine associata.");
  normalizeSiteUrl(apiBase.origin);
  if (hostType === "rpconnector" && config.canonicalUrl !== apiBase.href) {
    throw codedError("api_endpoint_mismatch", "Il gateway non corrisponde all’endpoint associato.");
  }
  const requestUrl = hostType === "rpconnector" ? composeStandaloneGatewayUrl(apiBase.href, path)
    : composeWordPressRestUrl(apiBase.href, path);
  if (requestUrl.origin !== apiBase.origin) throw codedError("api_request_origin_mismatch", "La richiesta API tentava di uscire dall'origine associata.");
  const timeoutMs = Math.max(1_000, Math.min(120_000, Number(options.timeoutMs || API_DEFAULT_TIMEOUT_MS)));
  const controller = new AbortController();
  let timedOut = false;
  const parentSignal = options.signal;
  const onParentAbort = () => controller.abort(parentSignal?.reason || "parent_aborted");
  if (parentSignal?.aborted) onParentAbort();
  else parentSignal?.addEventListener?.("abort", onParentAbort, { once: true });
  const timer = setTimeout(() => { timedOut = true; controller.abort("api_timeout"); }, timeoutMs);
  const method = String(options.method || "GET").toUpperCase();
  const bodyText = options.body === undefined ? "" : JSON.stringify(options.body);
  const authHeaders = { "X-PRStudio-Device-Key": String(config.deviceKey || "") };
  let response;
  try {
    response = await fetch(requestUrl.href, {
      method,
      headers: { ...authHeaders, "Content-Type": "application/json", ...(options.headers || {}) },
      body: options.body === undefined ? undefined : bodyText,
      signal: controller.signal, cache: "no-store", credentials: "omit", redirect: "error",
    });
  } catch (error) {
    if (timedOut) throw codedError("API_TIMEOUT", `Richiesta API oltre ${timeoutMs} ms.`, { path: String(path || ""), timeoutMs });
    throw error;
  } finally {
    clearTimeout(timer);
    parentSignal?.removeEventListener?.("abort", onParentAbort);
  }
  if (response.redirected || new URL(response.url || requestUrl.href).origin !== apiBase.origin) throw codedError("api_redirect_forbidden", "Redirect o cambio origine rifiutato dall'API Browser Agent.");
  const data = await promiseWithTimeout(
    response.json().catch(() => ({})),
    Math.min(15_000, timeoutMs),
    () => {
      controller.abort("api_body_timeout");
      return codedError("API_BODY_TIMEOUT", "Corpo risposta API oltre il limite.", { path: String(path || ""), timeoutMs: Math.min(15_000, timeoutMs) });
    }
  );
  if (!response.ok) {
    const error = new Error(data?.message || `HTTP ${response.status}`);
    error.status = response.status;
    const retryAfter = Number(response.headers.get("Retry-After") || 0);
    error.retryAfterMs = retryAfter > 0 ? retryAfter * 1000 : 0;
    if (response.status === 401) { error.code = "AUTH_EXPIRED"; await markAuthExpiredForConfig(config, error.message); }
    else if (response.status === 403) { error.code = "FORBIDDEN"; }
    else if (response.status === 429) { error.code = "RATE_LIMITED"; }
    throw error;
  }
  return data;
}

async function api(path, options = {}) {
  return apiWithConfig(await getActiveRemoteConfig(), path, options);
}

async function manualCleanupRuntime() {
  requestPollingStop("manual_cleanup");
  try { taskAbortController?.abort("manual_cleanup"); } catch {}
  taskAbortController = null;
  taskExecutionGeneration += 1;
  localExecutionGeneration += 1;
  await cleanupExtensionStorageHistory({ force: true });
  const transientKeys = [
    STORAGE_KEYS.ACTIVE, STORAGE_KEYS.LOGS, STORAGE_KEYS.LOG_QUEUE,
    STORAGE_KEYS.LOCAL_ACTIVE, STORAGE_KEYS.LOCAL_RECORDER,
    STORAGE_KEYS.LOCAL_INSPECTOR, STORAGE_KEYS.LOCAL_FLIGHT,
    STORAGE_KEYS.RUNTIME_SESSIONS, STORAGE_KEYS.SENSITIVE_STATES
  ].filter(Boolean);
  await removeCrawlBoundary();
  await chrome.storage.local.remove(transientKeys);
  networkBuffers.clear(); consoleBuffers.clear(); cdpEventBuffers.clear();
  traceBuffers.clear(); screencastBuffers.clear(); screencastScopes.clear(); downloadBuffers.clear();
  structuredNetworkPayloads.clear(); routeRules.clear();
  await setBadge("OK", "#176b32").catch(() => {});
  startRuntime("manual_cleanup_completed").catch(logError);
  return { ok:true, cleared:{ actions:true, logs:true, loops:true }, preserved:{ pairing:true, workflows:true, schedules:true, workspaces:true, baselines:true, originProfiles:true } };
}

async function statusPayload() {
  const [stored, active, logs, agentWindowId, tabs, pollRecoveryRow] = await Promise.all([
    getConfig(), getActiveTask(), getLogs(), getAgentWindowId(), listOwnedTabs(), chrome.storage.local.get(STORAGE_KEYS.POLL_RECOVERY).catch(() => ({}))
  ]);
  const config = stored?.deviceKey ? stored : null;
  const hostType = pairedHostType(config);
  const wordpress = hostType === "wordpress" ? config : null;
  const completeRegistryStatus = globalThis.__RPSUITE_COMPLETE_RUNTIME_REGISTRY__?.status
    ? await globalThis.__RPSUITE_COMPLETE_RUNTIME_REGISTRY__.status().catch((error) => ({ loaded:false, inventory_complete:false, degraded:true, error:String(error?.message||error) }))
    : { loaded:false, inventory_complete:false, degraded:true, error:'registry_reader_unavailable' };
  const safeActive = redactObservation(active, { console: true, limits: { maxStringLength: 8192, maxArrayLength: 100, maxObjectKeys: 100 } }).value;
  const safeTabs = redactObservation(tabs, { limits: { maxStringLength: 4096, maxArrayLength: 100, maxObjectKeys: 100 } }).value;
  const now = Date.now();
  const lastHeartbeatSuccessAt = Math.max(Number(pollRuntimeLiveness.lastHeartbeatSuccessAt || 0), Number(config?.lastDeviceHeartbeatAt || 0));
  const activeTaskHealthy = Boolean(active?.taskId && !["cancel_requested", "lease_lost", "completed", "failed", "cancelled"].includes(String(active.phase || "")));
  const liveness = assessPollLiveness({
    paired: Boolean(config?.deviceKey),
    authExpired: Boolean(config?.authExpired),
    pollLoopRunning,
    activeTaskHealthy,
    lastPollProgressAt: pollRuntimeLiveness.lastPollProgressAt,
    lastHeartbeatAttemptAt: pollRuntimeLiveness.lastHeartbeatAttemptAt,
    lastHeartbeatSuccessAt,
    lastRecoveryAt: pollRecoveryRow?.[STORAGE_KEYS.POLL_RECOVERY]?.at || 0,
  }, now);
  return {
    paired: Boolean(config?.deviceKey),
    wordpressPaired: Boolean(wordpress?.deviceKey),
    activeRemoteHost: active?.remoteHostType || (config ? hostType : null),
    rpConnectorPaired: Boolean(config && hostType === "rpconnector"),
    wordpressDeviceId: wordpress?.deviceId || null,
    controlPlane: { mode: hostType === "rpconnector" ? "standalone_rpconnector" : "wordpress_root_identity",
      taskIssuer: config ? hostType : null, executionPlane: "browser_extension", registry: completeRegistryStatus },
    browserEngines: {
      resident_cdp: {
        available: true,
        lane: "chrome_debugger_cdp",
        fallback: false,
        policy: "authoritative_resident_executor",
      },
      browserExecutor: { semanticPlanning: false, semanticDecisionOwner: "chatgpt_model", technicalSupervisor: "durable_exact_operation_supervisor", legacyAutonomousAgent: "disabled" },
    },
    authExpired: Boolean(config?.authExpired),
    lastAuthError: config?.lastAuthError || null,
    deviceId: config?.deviceId || null,
    serverCapabilities: config?.serverCapabilities || null,
    localStudioVersion: BROWSER_STUDIO_VERSION,
    localStandaloneMode: true,
    siteUrl: hostType === "rpconnector" ? config?.canonicalUrl || null : config?.siteUrl || null,
    mcpEndpoint: config?.canonicalUrl || (config?.apiBase && hostType==="wordpress" ?
      composeWordPressRestUrl(config.apiBase,"/mcp").href : null),
    active: safeActive,
    pollLoopRunning,
    connectionState: liveness.connectionState,
    connectionReason: liveness.reason,
    pollStale: liveness.pollStale,
    lastPollProgressAt: pollRuntimeLiveness.lastPollProgressAt || null,
    lastDeviceHeartbeatAttemptAt: pollRuntimeLiveness.lastHeartbeatAttemptAt || null,
    lastDeviceHeartbeatAt: lastHeartbeatSuccessAt || null,
    lastDeviceHeartbeatErrorAt: pollRuntimeLiveness.lastHeartbeatErrorAt || null,
    lastDeviceHeartbeatError: pollRuntimeLiveness.lastHeartbeatError || config?.lastDeviceHeartbeatError || "",
    pollRecoveryAt: pollRecoveryRow?.[STORAGE_KEYS.POLL_RECOVERY]?.at || null,
    pollLivenessVersion: POLL_LIVENESS_VERSION,
    runtimeMode: "mv3_event_driven_wake",
    mv3WakeVersion: MV3_WAKE_VERSION,
    wordpressPushRegistered: Boolean(wordpress?.webPush?.subscription_registered),
    wordpressPushEndpoint: wordpress?.pushSubscriptionEndpoint || null,
    suiteVersion: SUITE_VERSION,
    executorProtocolVersion: EXECUTOR_PROTOCOL_VERSION,
    protocolVersion: EXECUTOR_PROTOCOL_VERSION,
    observationSecurityVersion: OBSERVATION_SECURITY_VERSION,
    observationTrust: "untrusted_web_content",
    taskPhase: active?.phase || null,
    heartbeatAt: activeLeaseHeartbeat?.taskId === active?.taskId &&
      activeLeaseHeartbeat?.generation === taskExecutionGeneration ? activeLeaseHeartbeat.at : active?.lastHeartbeatAt || null,
    authChallenge: safeActive?.authChallenge || null,
    hostPermissionChallenge: safeActive?.hostPermissionChallenge || null,
    agentWindowId,
    hostWindowId: agentWindowId,
    windowMode: "dedicated_agent_window",
    ownedTabs: safeTabs,
    logs: logs.slice(-20),
  };
}

async function markAuthExpiredForConfig(config, message) {
  if (config && pairedIssuer(await getConfig()) !== pairedIssuer(config)) return;
  requestPollingStop("auth_expired");
  if (config) {
    const next = { ...config, authExpired: true, lastAuthError: String(message || "Chiave dispositivo non valida") };
    const key = STORAGE_KEYS.CONFIG;
    await chrome.storage.local.set({ [key]: next });
  }
  await setBadge("KEY", "#a32020");
}

async function markAuthExpired(message) {
  return markAuthExpiredForConfig(await getActiveRemoteConfig(), message);
}

async function getConfig() {
  return (await chrome.storage.local.get(STORAGE_KEYS.CONFIG))[STORAGE_KEYS.CONFIG] || null;
}
function pairedHostType(config) {
  return String(config?.hostType || "wordpress");
}

function pairedIssuer(config) {
  return config?.deviceKey ? JSON.stringify([pairedHostType(config), config.apiBase, config.deviceId]) : "";
}

function matchesPairedIssuer(config, state) {
  const hostType = pairedHostType(config);
  const issuer = pairedIssuer(config);
  if (!issuer || (state?.remoteHostType || "wordpress") !== hostType) return false;
  return state?.remoteIssuer ? state.remoteIssuer === issuer : hostType === "wordpress";
}

function bindTaskIssuer(task, config) {
  return { ...task, remote_host_type: pairedHostType(config), remote_issuer: pairedIssuer(config) };
}

async function getControlPlaneConfig() {
  return await getConfig();
}
async function getActiveRemoteConfig() {
  const stored = await chrome.storage.local.get([STORAGE_KEYS.CONFIG, STORAGE_KEYS.ACTIVE]);
  const config = stored[STORAGE_KEYS.CONFIG] || null;
  const active = stored[STORAGE_KEYS.ACTIVE] || null;
  // Do not reassign the lease of an interrupted task from a different issuer.
  if (active?.taskId && !matchesPairedIssuer(config, active)) return null;
  return config?.deviceKey && ["wordpress", "rpconnector"].includes(pairedHostType(config)) ? config : null;
}

async function getOrderedRemoteConfigs(options = {}) {
  const config = await getControlPlaneConfig();
  if (options.connectorIssuer && pairedIssuer(config) !== options.connectorIssuer) return [];
  if (options.wordpressOnly && pairedHostType(config) !== "wordpress") return [];
  return config?.deviceKey && !config?.authExpired ? [config] : [];
}
async function queueTerminalDelivery(state, kind, payload = {}, { closeActiveTab = false } = {}) {
  const taskId = String(state?.taskId || state?.task_id || state?.task_uuid || "");
  const leaseToken = String(state?.leaseToken || state?.lease_token || "");
  const terminalKind = String(kind || "");
  if (!taskId || !leaseToken || !["complete", "fail"].includes(terminalKind)) {
    throw codedError("TERMINAL_DELIVERY_INVALID", "Terminal delivery requires task id, lease and complete/fail kind.", { taskId, kind: terminalKind });
  }
  return withTerminalOutboxStorage(async () => {
  const row = await chrome.storage.local.get(STORAGE_KEYS.TERMINAL_OUTBOX);
  const current = Array.isArray(row?.[STORAGE_KEYS.TERMINAL_OUTBOX]) ? row[STORAGE_KEYS.TERMINAL_OUTBOX] : [];
  const originHostType = String(state?.remoteHostType || state?.remote_host_type || "wordpress");
  const remoteIssuer = String(state?.remoteIssuer || "");
  const entry = {
    deliveryId: remoteIssuer ? JSON.stringify([remoteIssuer, taskId]) : `${originHostType}:${taskId}`,
    taskId,
    leaseToken,
    kind: terminalKind,
    payload: payload && typeof payload === "object" ? payload : {},
    remoteHostType: originHostType,
    remoteIssuer: remoteIssuer || null,
    queuedAt: Date.now(),
    attempts: 0,
  };
  // Terminal state belongs to the task issuer. If the issuer is unavailable,
  // retain the receipt durably and retry it; never create a second task ledger.
  const existing = current.find((item) => String(item?.deliveryId || `${item?.remoteHostType || ""}:${item?.taskId || ""}`) === entry.deliveryId);
  // First durable terminal receipt wins; do not overwrite it with a later
  // transport failure or discard older unacknowledged receipts on overflow.
  if (!existing && current.length >= 100) throw codedError("TERMINAL_OUTBOX_CAPACITY", "Pending receipts must be reconciled before accepting another terminal receipt.");
  const patch = { [STORAGE_KEYS.TERMINAL_OUTBOX]: existing ? current : [...current, entry] };
  if (closeActiveTab) patch[STORAGE_KEYS.ACTIVE] = { ...state, phase: "terminal_pending", closedTabReceiptQueued: true };
  await chrome.storage.local.set(patch);
  return existing || entry;
  });
}

async function deliverTerminalEntry(entry) {
  const originHostType = String(entry?.remoteHostType || "wordpress");
  const config = await getConfig();
  const kind = String(entry?.kind || "");
  const body = kind === "complete"
    ? { lease_token: String(entry.leaseToken || ""), result: entry.payload || {} }
    : { lease_token: String(entry.leaseToken || ""), error: entry.payload || {} };
  if (!config?.apiBase || config?.authExpired || !matchesPairedIssuer(config, entry)) {
    throw codedError("TERMINAL_CONTROL_PLANE_UNAVAILABLE", "The task issuer is unavailable; terminal receipt remains in the durable outbox.", { originHostType });
  }
  const response = await apiWithConfig(config, `/tasks/${String(entry.taskId || "")}/${kind}`, { method: "POST", body, timeoutMs: 10_000 });
  const acknowledgement = terminalReceiptAcknowledgement(entry, response);
  if (!acknowledgement) throw codedError("TERMINAL_RECEIPT_ACK_INVALID", "The issuer did not acknowledge the original terminal receipt.");
  return acknowledgement;
}

async function flushTerminalOutbox({ onlyTaskId = "", onlyDeliveryId = "" } = {}) {
  if (terminalOutboxFlushRunning) return { ok: true, busy: true, deliveredTaskIds: [], pending: null };
  terminalOutboxFlushRunning = true;
  try {
    const row = await chrome.storage.local.get(STORAGE_KEYS.TERMINAL_OUTBOX);
    const snapshot = Array.isArray(row?.[STORAGE_KEYS.TERMINAL_OUTBOX]) ? row[STORAGE_KEYS.TERMINAL_OUTBOX] : [];
    if (!snapshot.length) return { ok: true, deliveredTaskIds: [], pending: 0 };
    const snapshotIds = new Set(snapshot.map((item) => String(item?.deliveryId || `${item?.remoteHostType || ""}:${item?.taskId || ""}`)));
    const retained = [];
    const deliveredTaskIds = [];
    const lateTaskIds = [];
    for (const entry of snapshot) {
      const entryDeliveryId = String(entry?.deliveryId || `${entry?.remoteHostType || ""}:${entry?.taskId || ""}`);
      if (onlyDeliveryId && entryDeliveryId !== String(onlyDeliveryId)) { retained.push(entry); continue; }
      if (!onlyDeliveryId && onlyTaskId && String(entry?.taskId || "") !== String(onlyTaskId)) { retained.push(entry); continue; }
      try {
        const acknowledgement = await deliverTerminalEntry(entry);
        deliveredTaskIds.push(String(entry.taskId || ""));
        if (acknowledgement === "late") lateTaskIds.push(String(entry.taskId || ""));
        await appendLog("terminal.delivery_ack", { taskId: entry.taskId, kind: entry.kind, hostType: entry.remoteHostType, acknowledgement }).catch(() => {});
      } catch (error) {
        retained.push({ ...entry, attempts: Number(entry?.attempts || 0) + 1, lastAttemptAt: Date.now(), lastError: serializeError(error) });
        await appendLog("terminal.delivery_deferred", { taskId: entry?.taskId || "", kind: entry?.kind || "", hostType: entry?.remoteHostType || "", error: serializeError(error) }).catch(() => {});
      }
    }
    return await withTerminalOutboxStorage(async () => {
      const latestRow = await chrome.storage.local.get(STORAGE_KEYS.TERMINAL_OUTBOX);
      const latest = Array.isArray(latestRow?.[STORAGE_KEYS.TERMINAL_OUTBOX]) ? latestRow[STORAGE_KEYS.TERMINAL_OUTBOX] : [];
      const appendedDuringFlush = latest.filter((item) => !snapshotIds.has(String(item?.deliveryId || `${item?.remoteHostType || ""}:${item?.taskId || ""}`)));
      const next = [...retained, ...appendedDuringFlush];
      if (next.length) await chrome.storage.local.set({ [STORAGE_KEYS.TERMINAL_OUTBOX]: next });
      else await chrome.storage.local.remove(STORAGE_KEYS.TERMINAL_OUTBOX);
      return { ok: next.length === 0, deliveredTaskIds, lateTaskIds, pending: next.length };
    });
  } finally {
    terminalOutboxFlushRunning = false;
  }
}

async function getActiveTask() {
  return (await chrome.storage.local.get(STORAGE_KEYS.ACTIVE))[STORAGE_KEYS.ACTIVE] || null;
}
async function saveActiveTask(state) {
  await chrome.storage.local.set({ [STORAGE_KEYS.ACTIVE]: state });
}
async function clearActiveTask() {
  await removeCrawlBoundary();
  await chrome.storage.local.remove(STORAGE_KEYS.ACTIVE);
}

async function getLogs() {
  return (await chrome.storage.local.get(STORAGE_KEYS.LOGS))[STORAGE_KEYS.LOGS] || [];
}
async function appendLog(type, payload) {
  const safePayload = redactObservation(payload, { console: true, limits: { maxStringLength: 8192, maxArrayLength: 100, maxObjectKeys: 100 } });
  const entry = { eventId: (globalThis.crypto?.randomUUID?.() || `evt-${Date.now()}-${Math.random().toString(16).slice(2)}`), type: String(type || 'extension.event').slice(0, 191), payload: safePayload.value, redactionCount: safePayload.redactionCount, truncated: safePayload.truncated, at: Date.now() };
  const stored = await chrome.storage.local.get([STORAGE_KEYS.LOGS, STORAGE_KEYS.LOG_QUEUE]);
  const logs = Array.isArray(stored?.[STORAGE_KEYS.LOGS]) ? stored[STORAGE_KEYS.LOGS] : [];
  const queue = Array.isArray(stored?.[STORAGE_KEYS.LOG_QUEUE]) ? stored[STORAGE_KEYS.LOG_QUEUE] : [];
  logs.push(entry);
  queue.push(entry);
  await chrome.storage.local.set({
    [STORAGE_KEYS.LOGS]: logs.slice(-200),
    [STORAGE_KEYS.LOG_QUEUE]: queue.slice(-500),
  });
  scheduleRemoteLogFlush();
}

function scheduleRemoteLogFlush() {
  if (remoteLogFlushTimer) return;
  remoteLogFlushTimer = setTimeout(() => {
    remoteLogFlushTimer = null;
    flushRemoteLogs().catch(() => {});
  }, 1500);
}

async function flushRemoteLogs() {
  if (remoteLogFlushRunning) return;
  remoteLogFlushRunning = true;
  try {
    const config = await getActiveRemoteConfig().catch(() => null);
    if (!config?.apiBase || !config?.deviceKey || config?.authExpired) return;
    const stored = await chrome.storage.local.get(STORAGE_KEYS.LOG_QUEUE);
    const queue = Array.isArray(stored?.[STORAGE_KEYS.LOG_QUEUE]) ? stored[STORAGE_KEYS.LOG_QUEUE] : [];
    if (!queue.length) return;
    const batch = queue.slice(0, 50);
    try {
      await api('/logs', { method: 'POST', body: { events: batch } });
    } catch { return; }
    const latest = await chrome.storage.local.get(STORAGE_KEYS.LOG_QUEUE);
    const current = Array.isArray(latest?.[STORAGE_KEYS.LOG_QUEUE]) ? latest[STORAGE_KEYS.LOG_QUEUE] : [];
    await chrome.storage.local.set({ [STORAGE_KEYS.LOG_QUEUE]: current.slice(batch.length) });
    if (current.length > batch.length) scheduleRemoteLogFlush();
  } finally {
    remoteLogFlushRunning = false;
  }
}
async function setBadge(text, color) {
  await chrome.action.setBadgeText({ text: String(text).slice(0, 5) }).catch(() => {});
  await chrome.action.setBadgeBackgroundColor({ color }).catch(() => {});
}
function approximateJsonBytes(value) {
  try { return new TextEncoder().encode(JSON.stringify(value)).length; } catch { return 1024; }
}
function trimArrayByApproxBytes(values, maxItems, maxBytes, sizeOf = approximateJsonBytes) {
  const source = Array.isArray(values) ? values : [];
  const retained = [];
  let total = 0;
  for (const item of [...source].reverse()) {
    const size = Math.max(1, Number(sizeOf(item) || 1));
    if (retained.length >= Math.max(1, Number(maxItems || 1)) || total + size > Math.max(1, Number(maxBytes || 1))) continue;
    retained.push(item);
    total += size;
  }
  return retained.reverse();
}
function pushBuffer(map, key, value, limit = 1000, maxBytes = EVENT_BUFFER_MAX_BYTES) {
  const values = map.get(key) || [];
  let stateMap = bufferSizeState.get(map);
  if (!stateMap) { stateMap = new Map(); bufferSizeState.set(map, stateMap); }
  let state = stateMap.get(key);
  if (!state || state.count !== values.length) {
    const sizes = values.map(approximateJsonBytes);
    state = { sizes, total: sizes.reduce((sum, size) => sum + size, 0), count: values.length };
  }
  const size = approximateJsonBytes(value);
  values.push(value);
  state.sizes.push(size);
  state.total += size;
  const maxItems = Math.max(1, Number(limit || 1000));
  const byteBudget = Math.max(64_000, Number(maxBytes || EVENT_BUFFER_MAX_BYTES));
  while (values.length > maxItems || state.total > byteBudget) {
    values.shift();
    state.total -= Number(state.sizes.shift() || 0);
  }
  state.count = values.length;
  stateMap.set(key, state);
  map.set(key, values);
}
function normalizeSiteUrl(value) {
  // Same reason as validateNavigationUrl: "miosito.it" is what a person types.
  // It used to throw a bare TypeError, and the side panel showed the operator
  // "Errore: Invalid URL" for a missing "https://".
  const input = parseUserUrl(value);
  if (!input) {
    throw codedError("site_url_invalid", `Indirizzo del sito non valido: ${describeUrlInput(value, null)}. Esempio: miosito.it oppure https://miosito.it`);
  }
  const url = input.url;
  if (url.username || url.password) throw codedError("site_credentials_forbidden", "L'URL di pairing non può contenere credenziali.");
  const loopback = ["localhost", "127.0.0.1", "[::1]", "::1"].includes(String(url.hostname || "").toLowerCase());
  if (url.protocol !== "https:" && !(url.protocol === "http:" && loopback)) {
    throw codedError("pairing_https_required", "Il pairing richiede HTTPS; HTTP è consentito solo su localhost.");
  }
  return url.origin;
}
function serializeError(error) {
  const base = {
    name: error?.name || "Error",
    code: error?.code || "runtime_error",
    message: String(error?.message || error),
    details: error?.details || null,
    stack: String(error?.stack || "").slice(0, 4000),
  };
  const normalized = normalizeBrowserFailure(base);
  return {
    ...base,
    canonicalCode: normalized.code,
    ...(normalized.timeoutStage ? { timeoutStage: normalized.timeoutStage } : {}),
    failureClass: normalized.failureClass,
    httpStatus: normalized.httpStatus,
    retryable: normalized.retryable,
    userActionRequired: normalized.userActionRequired,
  };
}

function serializeTerminalBrowserError(error) {
  const serialized = serializeError(error);
  const normalized = normalizeBrowserFailure(serialized);
  return {
    ...serialized,
    code: normalized.code,
    legacyCode: serialized.code !== normalized.code ? serialized.code : null,
    ...(typeof serialized.details?.executed === "boolean" ? { executed: serialized.details.executed } : {}),
    ...(typeof serialized.details?.mutated === "boolean" ? { mutated: serialized.details.mutated } : {}),
  };
}
function logError(error) {
  appendLog("runtime.error", serializeError(error)).catch(() => {});
}
function sleep(ms) {
  return abortableSleep(ms, taskAbortController?.signal);
}

// MV3 evaluates this module again after an idle termination. onStartup is only a
// browser-profile startup event, so wake reconciliation must also run on every
// service-worker incarnation. The routines are idempotent and storage-backed.
queueMicrotask(() => {
  startRuntime("service_worker_incarnation").catch(logError);
});

// Test surface: pure/runtime primitives only. It is inert in Chrome and does not expose data to web pages.
export const __test = Object.freeze({
  capabilities,
  localDebugCapture,
  localResponsiveMatrix,
  localSiteScan,
  localDebuggerAttach,
  recoverSavedTask,
  runLocalScheduledCheck,
  crawlWorkerPage,
  validateNavigationUrl,
  urlMatches,
  stepRequiresOwnedTab,
  ensureAgentWindow,
  getAgentWindowId,
  ensureVisualSessionLease,
  releaseVisualSessionLease,
  stateExecutionMode,
  registerOwnedTab,
  updateOwnedTab,
  unregisterOwnedTab,
  clearTabRegistry,
  releaseLaneTabs,
  closeOwnedAgentTab,
  ownedTab,
  assertOwnedTab,
  listOwnedTabs,
  resolveTabId,
  withOwnedTabForeground,
  runNativeElementAction,
  progressiveScroll,
  captureScreenshot,
  captureElementScreenshot,
  promiseWithTimeout,
  startPolling,
  recoverStalledPolling,
  ensureWorkerRuntimeReady,
  cleanupExtensionStorageHistory,
  startRuntime,
  attachDebuggerIfNeeded,
  stopPolling,
  debuggerDetachWithTimeout,
  runtimeSessionTypesForTab,
  reconcileRuntimeSessionsAfterRestart,
  pruneRuntimeSessions,
  boundedRuntimeTimeout,
  cleanupTaskRuntime,
  neutralizeTaskBrowserState,
  reconcilePendingBrowserNeutrality,
  markTaskBrowserMutation,
  getActiveTask,
  waitForExternalAuthChallenge,
  executeKnownContractAction,
  runtimeFramesForTab,
  activeRuntimeFramesForTab,
  runtimeDocumentFingerprint,
  invalidateTabPerceptionState,
  aggregateRuntimeDomVersion,
  dispatchWithObservedPageEffect,
  verifyStepResult,
  snapshotAcrossRuntimeFrames,
  locateAcrossRuntimeFrames,
  armFrameAutoAttach,
  locateViaAccessibilityCdp,
  cdpTopLayerBackendNodeIds,
  cdpSearchNodeIds,
  locateSelectorInCdpSession,
  validateCdpElementHitPoint,
  settleUnexpectedBrowserDialog,
  quadBox,
  codedError,
});
