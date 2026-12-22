## 2.0.31

- Recover from invalid MCP proposals across provider adapters, keep job identity and verify observable effects after uncertain writes. Use the actual WordPress browser route, WooCommerce product lookup and full workflow contracts.

- Renew WordPress browser pairing with the existing device proof. Discover the configured gateway OAuth routes and show the stage that failed.

- Preserve complete gateway tool manuals and capability descriptions even when their repeated response envelope exceeds the normal result limit.

- Keep the entire MCP instruction snapshot, tool annotations, and original skill texts available across provider protocols and reasoning fallbacks.

- Offer an explicit session-only approval opt-out, disabled by default, while preserving the gateway safety checks.

- Use the paginated gateway tool catalog and the RpConnector skills. Preserve job handles, surface gateway errors and check navigation and product titles through a separate read.

- Show the requested reasoning level and the accepted API parameter or prompt guidance.
- Reuse the public OAuth client registration for the gateway and callback. Keep access tokens in memory.

- Page through visit and bookmark lists with offset and next_offset. Require a new visit ID, the requested bookmark parent, and a matching non-interrupted download for positive readback.
- Report the current bridge connection on every capability read, including automatic reconnects and former native transport disconnects before the socket close event.

## 2.0.25

- Resume pending RpConnector work in a new normal ChatGPT chat through the browser composer and the existing app connection.
- Check the source checkpoint and next chat delivery. Keep uncertain submissions and writes from being replayed automatically.

## 2.0.9

- Negotiate and confirm the former external bridge identity before sending browser commands. Show compatibility mode when the host predates this confirmation.
- Scope receipts and tab bindings to the active connection so delayed messages from a replaced connection cannot affect the replacement.
- Limit manifest host access and page runtime injection to HTTP(S). Protect pairing storage on service worker wake.
- Revalidate the snapshot target after the pointer moves and before the button press. Start effect observation after hover. Require readback when the press may have been delivered and Chrome interrupts the gesture.
- Verify the destination entry and URL before declaring browser history navigation complete.

## 2.0.7 (R82 corrective packaging)

- Aligns installed unpacked extension release metadata with the R80 former external transport refresh.
- Browser agent business logic remains byte-identical to 2.0.6; this release requires runtime reload and bridge E2E validation.

## 2026-10-03 — Session 04 targetRef MV3/SPA rebind follow-up

- Preserve immutable targetRef observations when SPA re-renders disconnect their DOM nodes.
- Allow same-document page runtime to authenticate/rebind its own `prst_*` token without relying on volatile MV3 service-worker memory.
- Add bounded semantic fallback when the original CSS path changes; still require a unique semantic match.
- Correct runtime executor metadata so heartbeat reports the actual installed build/source digest.

## SESSION-04 targetRef SPA rebind hotfix — 2026-10-02

- A `prst_*` target now survives benign SPA node replacement on the same URL/document: the immutable snapshot descriptor is retained across `domVersion` changes instead of being discarded wholesale.
- If the original DOM node disappears, the page runtime may rebind the same targetRef only when the cached exact selector resolves to exactly one visible candidate whose role/name/text/label/tag/type/name semantics still match the snapshot at strict thresholds.
- Zero or multiple candidates, document/URL changes, or semantic mismatches fail closed and require a fresh snapshot; no alternate target is guessed.
- Added `target-ref-spa-rebind.test.mjs` reproducing the Merchant Center failure `DOM action locate fallita` after a fresh same-tab snapshot.
- Product/extension version remains `2.0.0`.

## SESSION-04 targetRef / deterministic tab binding hotfix — 2026-10-02

- `prst_*`/other `targetRef` interactions remain in the Browser Extension resident lane that owns the semantic target registry; they are no longer offloaded across the Playwright boundary as if the ref were a Playwright locator.
- `targetRef` now requires the exact snapshot `tab_id`. Missing binding fails pre-dispatch with `executed=false` / `mutated=false`; no active-tab inference or alternate target is allowed.
- An explicitly supplied live tab may be safely adopted/rebound to the current task/lane before execution, preserving the same Chrome surface without navigation or focus substitution.
- Native selector/role/text interactions still use the official Playwright lane.
- Added `target-ref-official-binding.test.mjs` covering lane selection, exact-tab requirement and resident execution path.
- Product/extension version remains `2.0.0`.

## SESSION-04 Browser resilience hotfix — 2026-10-02

- `browser_find` now merges Accessibility/CDP candidates with the same DOM-runtime interactive universe used by `browser_snapshot`, preserving reusable `prst_*` target references when an interactive element is absent or flattened in the accessibility tree.
- Explicit SPA post-condition verification now performs resilient readback without replay: URL verification falls back to final tab URL after watcher/runtime errors, and element checks use the resilient DOM action path.
- A readback transport/runtime failure is represented as an unknown observation (`accepted=null`) rather than a false application result; definitive element absence still remains a real mismatch when presence was required.
- Unknown mutation effects continue to forbid automatic replay and require readback before retry, preserving fail-closed semantics.
- Added dedicated Browser resilience regression tests while retaining all prior new-page, GSC budget, bridge and official mutation verification tests.
- Product/extension version remains `2.0.0`; this is a compatibility hotfix inside RpSuite 3.1.0.


## SESSION-04 — new-page postcondition / exact router hotfix (2026-10-02)

- `playwright_new_page` now treats concrete created-owned-DOM evidence as authoritative application readback even when an older peer reports `effectVerified=false` only because it did not perform its own postcondition check.
- The extension recovers a newly-created tab id from the same lane ownership registry when the protocol receipt omits `tab_id`; no second page is opened and no mutation is replayed.
- Durable Supervisor reconciliation remains fail-closed when no concrete creation evidence exists.
# 2.0.0 + bridge/GSC hotfix — 2026-10-02

- Added `rpsuite.executeAction` to the protocol-v2 bridge and delegated it to the resident exact-action runtime, fixing former workstation executor direct browser calls such as `playwright_list_pages`.
- Serialized direct resident bridge actions without adding a replay queue.
- Increased only the Search Console composite deadline from the generic 60 s guard to a bounded 120 s default / 150 s maximum.
- Reduced Search Console navigation waits to 25 s so property selection and one deterministic URL-inspection recovery remain inside the composite budget.
- WordPress Search Console browser dispatch now supplies a 120 s internal browser timeout without widening the public MCP schema.
- Existing fail-closed mutation verification and Durable Supervisor no-replay guarantees remain unchanged.

# RP Browser Bridge 3.1.0 — 2026-10-02 postcondition/readback hotfix

- Fixed false `OFFICIAL_PLAYWRIGHT_POSTCONDITION_UNVERIFIED` failures after successful Playwright mutations.
- Official Playwright mutations now capture a browser-side baseline before dispatch and perform bounded resident readback afterwards. Fill/type/check/select/focus/blur are verified against the exact target state; click/tap/press are verified by URL/document/DOM/target-state changes, with focused form controls accepted as concrete activation evidence.
- Legacy former workstation executor receipts that expose `application_effect_verified=false` merely because provider-side verification was not performed no longer override stronger browser-side readback. Explicit observed provider rejection still fails closed.
- The protocol-v2 compatibility bridge now supports the upstream tab/window read methods used by Playwright (`chrome.tabs.query/get`, `chrome.windows.get/getCurrent/getAll`) and safe owned-tab `chrome.tabs.update`, plus tab update/activation events. This removes `unknown_browser_bridge_method` failures during page/session enumeration.
- Durable Supervisor semantics remain fail-closed: transport success alone is never treated as application success, uncertain mutations are never replayed, and `/playwright/verify` still receives the exact operation id plus application readback.
- Added regression tests for mutation readback classification and bridge method coverage.

# RP Browser Bridge 3.1.0 — 2026-09-29

- Browser execution is based on the RP Playwright protocol-v2 bridge supervised by the former workstation executor.
- The legacy autonomous BrowserKing planner/runtime and options UI were removed. Legacy agent-prompt action names now fail closed with `browser_autonomous_agent_disabled`.
- former native transport is the zero-configuration control/auth plane; authenticated loopback WebSocket is the browser data plane.
- Explicit Chrome/Edge requests fail closed when the real-profile extension bridge is unavailable.

## RpSuite Browser 2.0.0 build 2026-09-23 — Batched visual QA

- Extended `playwright_baseline_audit` into a bounded same-origin visual journey when `journey_mode=home_to_checkout`.
- Batches pages × viewports inside one Browser task and emits one aggregated result.
- Waits for document/font/style/layout stability before stable captures.
- Adds transient-layout sampling and bounded Wishlist close-control occlusion diagnostics.
- Responsive captures now keep verified viewport evidence when Chrome falls back to a non-exact bitmap, marking the screenshot degraded rather than failing the whole matrix.

# RpSuite Browser 2.0.0 — 2026-09-18

- Aligns deterministic command routing, viewport/readback verification, baseline sequencing, federated task identity and telemetry replay protection with the RpSuite 2.0.0 contract.
- Keeps resident Chrome Debugger/CDP as the live signed-in browser authority; official Playwright remains an optional former workstation executor provider selected only for declared compatible actions.
- Preserves the existing extension installation, pairing storage and wire protocol while regenerating 2.0.0 self-knowledge metadata from current sources.

# RpSuite Browser 1.5.7 — 2026-09-09

- Documentation/GitHub parity pass — 2026-09-10: active claims, upstream provenance and public connector metadata reconciled with the runtime; no bundled Playwright runtime is claimed.

- Normal `prstudio_command` browser execution no longer requires the optional BrowserKing provider/API key and never performs normal capability discovery.
- Existing signed-in HTTP(S) tabs are automatically adopted; Chrome Debugger/CDP native input is the resident write backend.
- Added/connected click, tap, hover, focus, blur, fill, type, press, select, check/uncheck, upload, drag, dialog, evaluate and raw CDP paths.
- Fixed pre-dispatch origin/actionability retry behavior, false `executed:false` verification, AX fallback `args` ReferenceError, direct CDP locator/focus, and operation+facet routing.
- Mutating objectives cannot complete successfully after read-only observations alone.

# RpSuite Browser 1.5.6 — 2026-09-09

- Runtime liveness/watchdog timers are observational only and cannot abort, detach, reload, reject or terminalize valid tasks.
- Visual/runtime session age no longer revokes active browser work.
- Technical per-operation I/O/CDP timeouts remain bounded and recoverable.

## R10.1 Audited Single Execution Plane — 2026-09-08

- Adds deterministic audited routes for category/tag assignment, exact named-plugin update, filesystem writes and browser navigation.
- Replaces alphabetical semantic ties with operation+entity-aware fallback ranking.
- Keeps `prstudio_command` as the only normal model-facing execution tool; discovery remains internal/diagnostic.
- Preserves the R10 Single Execution Plane architecture while improving routing precision.

## R10 Single Execution Plane — 2026-09-08
- One model-facing prstudio_command Command IR; prepared routing/DAG/resident macro execution.


## 1.2.0 Hotfix R4 — 2026-09-05

- Blocca il claim globale se esiste un task attivo, conserva i wake concomitanti, continua il drain oltre il budget e riconcilia gli alarm esistenti.
- Liveness non classifica come standby un heartbeat remoto chiaramente scaduto.
# Changelog

## 2026-09-29 — RP Browser Bridge 3.1.0

- Browser execution is based on the RP Playwright protocol-v2 bridge supervised by the former workstation executor.
- The legacy autonomous BrowserKing planner/runtime and options UI were removed. Legacy agent-prompt action names now fail closed with `browser_autonomous_agent_disabled`.
- former native transport is the zero-configuration control/auth plane; authenticated loopback WebSocket is the browser data plane.
- Explicit Chrome/Edge requests fail closed when the real-profile extension bridge is unavailable.

## 1.2.0 — 2026-09-05 MV3 event-driven wake hotfix R3

- Removed recent-heartbeat/continuous-polling as a prerequisite for Browser Agent dispatch: an active paired device remains addressable while its Manifest V3 service worker is sleeping.
- Added silent Web Push wake (historically available from Chrome 121); RpSuite 1.5.6 as a whole requires Chrome 125+ because child debugger-session routing is part of the current runtime; the push carries no task payload and only wakes the worker, which then claims the already-persisted task through the authenticated queue API.
- `startRuntime()` is event-driven and performs a bounded queue drain; the legacy idle long-poll routine is no longer invoked. `chrome.alarms` remains a recovery/fallback wake source, not proof of liveness.
- Added task-scoped lease heartbeat every 10 seconds and an Extension API keep-alive every 25 seconds only while a task is executing; both stop when the task settles.
- Durable task state records the remote host that leased it, preventing a WordPress wake from checkpointing a task to former workstation executor when both pairings exist.
- Push subscriptions use server-generated P-256 VAPID credentials, accept only Chrome/FCM endpoints, self-repair after invalidation, and never expose the private key to the extension.
- Historical note: silent extension Push (`userVisibleOnly:false`) was available from Chrome 121 in this 1.2.0 hotfix. Current RpSuite 1.5.6 minimum Chrome is 125 because the runtime also uses child debugger-session routing.

## 1.2.0 — 2026-09-04 Browser liveness + resident batch hotfix

- Added a separate polling-liveness watchdog: a loop that still claims `pollLoopRunning=true` but stops progressing is detected independently from task-step recovery and triggers one bounded MV3 worker reload when no healthy active task owns recovery.
- Added a five-minute hard-recovery cooldown to prevent reload loops and exposed heartbeat/poll freshness in the Side Panel status payload.
- Reconciles reconnect, task-heartbeat and device-heartbeat alarms on every MV3 service-worker incarnation without resetting alarms that already exist.
- The Side Panel no longer equates the in-memory `pollLoopRunning` flag with a healthy connection; stale heartbeat/poll state is shown as degraded/reconnecting.
- `browser_batch` is now a first-class direct alias of the resident `playwright_flow` executor, including former workstation executor direct browser enqueue paths.
- Repetitive form/media work is explicitly routed as one resident deterministic batch per item with one final checkpoint/readback instead of model round-trips between known field fills.

## 1.0.0

- Added bounded exponential reconnect backoff for document-start page-runtime ports, preventing every frame from retrying at a fixed 100 ms cadence while the MV3 worker is unavailable. DOM invalidation messages are coalesced to one per dirty epoch and synchronized at the next runtime request, so animation-heavy pages no longer keep the worker alive with redundant per-mutation traffic.
- Side Panel status refreshes are now visibility-aware and single-flight; slow requests cannot accumulate overlapping refreshes, and existing disabled control state is preserved across guarded actions.
- Replaced the Core Web Vitals Performance.getMetrics surrogate with a document_start PerformanceObserver collector following web-vitals 6.0.1 metric semantics for LCP, CLS and INP.
- Added BFCache and browser-supported soft-navigation metric segmentation.
- Renamed the legacy Lighthouse-compatible audit provider to devtools_quality_audit; it does not claim to execute Lighthouse.
- Browser interaction/execution architecture otherwise remains unchanged.

## 16.0.0

### Control-plane latency compatibility hotfix (same 16.0.0 build)
- The Agent keeps the 20-second idle long-poll hold to avoid reintroducing database churn; the Control plane now closes the lost-wakeup race that could turn that hold into user-visible dispatch latency.
- No Browser runtime, persistent CDP, targetRef, multi-frame or flow execution behavior is removed.


### Pre-mutation / recovery hotfix (same 16.0.0 build)
- Canonical step hashing now handles JavaScript `undefined` deterministically
  (object fields omitted, array entries normalized to `null`).
- Restart recovery is fail-closed for uncertain mutating steps while verified
  read-only work can resume safely.
- Search Console collection now binds verification to the exact requested surface
  and data contract instead of treating transport completion as data verification.
- Browser Studio mutating restart state remains `failed_nonreplayable` until explicitly
  acknowledged; install, pairing and account/API requirements are unchanged.

### Long-poll dispatch
- The idle poll loop against `/tasks/next` is replaced by a held request
  (`?wait=20`). The 15.x loop polled every 100–750 ms and each poll cost the
  control plane a device UPDATE plus a claim transaction — several write queries
  per poll, several polls per second, from a browser doing nothing.
- The agent detects support from the `wait_supported` field. Against a 15.x
  control plane it stops asking and uses the original cadence, so the extension
  works on either version.
- When the server declines a hold because too many are open, the agent backs off
  from requesting one for a minute rather than hammering a refused feature.
- When the server honoured the hold the agent does not sleep again on top of it,
  so dispatch latency stays low instead of compounding.
- Pairing, `prstudioConfig`, wire protocol 3.0.0 and every existing workflow,
  schedule, workspace and visual baseline are untouched.

## 15.0.0

### Suite 15 convergence
- Added one-time Suite 15 cleanup for obsolete ephemeral sessions, queues, takeover/recorder state and stale tab affinity while preserving `prstudioConfig`, pairing, user workflows, schedules, workspaces, profiles and visual baselines.
- Added build identity (`componentVersion`, suite version, timestamp, build ID and capability SHA-256) to the existing capability/heartbeat contract without changing pairing or protocol 3.0.0.
- Added end-to-end opaque correlation IDs to Browser checkpoints, completion/failure evidence and bounded logs.
- Fixed `verify_url`, the retry/debugger-detach takeover race, expired takeover reconciliation, adopted-tab Sentinel cleanup, remote-vs-scheduled lane races and Browser Studio context leakage between concurrent side-panel calls.
- Screenshot acquisition now performs preflight, applies a bounded API timeout, reports fallback completeness/dimensions truthfully and releases large buffers after persistence.
- GSC evidence is generation-bound so stale network/DOM payloads cannot be mixed into a current result.
- The Side Panel now shows all active takeovers and uses plain-language status/actions instead of a single technical takeover view.

### Stabilization hardening (same 16.0.0 build)
- Fixed Side Panel ES-module bootstrap: removed a duplicate top-level `downloadJson()` declaration that caused Chrome to reject the whole module and left every UI control inert. Added module-context parsing and deterministic Side Panel handler/pairing tests.
- Fixed legacy gateway source TypeError, WooCommerce setting single-item writes/readback, native AdTribes feed scheduling, Browser Agent takeover queue parking, and mandatory anti-regression gates.

### Remote queue self-healing (same 16.0.0 build)
- Added bounded two-attempt recovery for retry-safe Browser steps. After two technical failures with no accepted checkpoint, the Agent can clean task runtime/tab affinity and request one server-side fresh restart from step zero.
- Fresh restart is limited to one automatic cycle and is rejected once a completed checkpoint exists, so completed mutations are never replayed automatically.
- Added step watchdogs for scroll/native input, heartbeat `ok:false` lease-loss handling, and internal scroll-container fallback for applications that do not scroll the document root.
- Native pointer aliases (`pointerDown`, `pointerUp`, `pointerMove`, `tap`, mouse variants) are normalized before exact CDP dispatch, preventing pre-dispatch `pointer_event_invalid` failures.

### Browser Studio hardening (same 16.0.0 build)
- Added zero-account/no-API-key Standalone Mode, semantic recorder/workflows, inspector, page health/debug, responsive matrix, bounded site scan, visual+semantic baselines, local diagnostic reports, workspaces, scheduler, command palette, flight recorder and fail-closed local recovery.
- Local and remote lanes share ownership/emergency-stop policy without sharing tabs. Active local executions yield remote task acquisition; active remote work blocks local mutation starts.
- Extension capabilities are advertised through the existing pairing/heartbeat contract; WordPress and the existing `browser_status` MCP output can discover them, while the existing lane-bound connector can invoke only the explicitly allowlisted Browser Studio operations; page-bound calls still require an owned/adopted tab and local recovery acknowledgement remains non-remote.
- No Chrome permission, install folder, pairing route, endpoint, tool count or executor protocol was added/changed; Suite 15 runtime storage was extended only with versioned ephemeral session state.
- Bounded all remote API/CDP/body reads, extended watchdog coverage to screenshots/baselines/observation, and serialized poll stop/start so a stale MV3 loop cannot overlap a replacement loop.
- Canonicalized legacy numeric device aliases to UUIDs, redacted internal DB identifiers/device token hashes, and normalized legacy lane credentials to the authenticated public lane handle before persistence.
- Made human takeover durable local-first and detector-fail-closed, inherited popup ownership from owned opener tabs, and kept cross-origin transitions fail-closed unless explicitly allowlisted.
- Made Browser Studio baselines exact-tab, byte-bounded and hash/semantic-first; observation, CDP, GSC, trace and screencast buffers now have explicit memory budgets and no duplicate Network/Console storage.
- Converted trace/video/HAR/route/coverage start-stop operations to explicit expiring runtime sessions and made close-context/browser perform real owned-Agent cleanup while preserving adopted user tabs.
- Scheduled local checks now hold the shared execution lane for the full run and create an ephemeral non-Agent worker window when no normal user window exists.
- Search Console request-indexing is classified as a critical mutation; read-only Search Console operations remain non-critical.


- Added exact raw/internal CDP validation and removed custom-step policy bypasses.
- Added centralized untrusted-observation envelopes with recursive secret redaction, provenance and truncation metadata.
- Hardened pairing with HTTPS/loopback policy, timeout, redirect rejection, omitted credentials, same-origin API binding and protocol intersection.
- Made tab ownership explicit and persistent, excluded the sentinel, and rejected unknown explicit tab IDs.
- Persisted in-flight step/attempt/result digests; mutating crash recovery now requires human takeover and never auto-replays.
- Added real cancellation/lease-loss aborts, task alarm heartbeat, native CDP pointer/drag/wheel/touch/keyboard sequences, observation bundles and social snapshots.
- Added coherent side-panel takeover, emergency stop and runtime status while preserving unpacked install, pairing endpoint, `prstudioConfig` and executor protocol `3.0.0`.

## 5.0.0
- Promoted Browser Agent to a first-class/primary executor for live UI and human-visible work.
- Preserved the 2.0 extension folder, Manifest V3 permissions, pairing endpoint, `prstudioConfig`, reload and owned-window/tab isolation contracts.
- Decoupled product version 5.0.0 from stable executor wire protocol 3.0.0 so ordinary extension upgrades do not require re-pairing.
- Negotiates Chrome DevTools Protocol 1.3 first with controlled 0.1 compatibility fallback.
- Covers navigation, tabs, DOM/accessibility, click/fill/type/press/select/check/tap/drag/scroll, screenshots/PDF, network/console/errors, responsive/performance diagnostics, trace/HAR and bounded crawlers.
- Maps 119 Browser catalog actions to real executors; 11 cookie/session-secret, arbitrary-JS or global-permission actions remain intentional security guards.
- Added persistent owned GSC session, in-page dimension switching, active-dimension/header verification and no fabricated cross-dimension join.
- Retained service-worker recovery, tab ownership, pacing, circuit breaker, lease/deadline/step budgets and bounded retries.

## 1.0.0 — 2026-08-19 hardening (arXiv week 13-19 August)

- Trap-page policy: page content is untrusted input; page-derived actions without an auth challenge are contained to read-only observation (MobileWorldSafety; Law 4).
- Horizon stability: dense evidence digests, single-step fallback on page mutation, deterministic replay (Wuying-Browser-Agent).
- Both policies are wired into the resident mission loop (trap_page.contained / horizon.fallback log events) and fully unit-tested.
# Hotfix 2026-09-26 (versione prodotto 2.0.0)

- Fallback click con un click predefinito se `clickCount` manca.
- Playwright ufficiale: tab binding obbligatorio per azioni su pagina; navigazione ed evaluate incerti non vengono ripetuti automaticamente su CDP.
- Screenshot automatici da almeno 2 MP in JPEG per ridurre i rifiuti dovuti al limite artefatti di 6 MiB.
- Stato storico 26 settembre; per la build corrente vedere `../CURRENT-STATUS-2026-09-28.md`.
## 2026-09-28 — hotfix sorgente 2.0.0

- Osservazioni DOM/testo/AX mirate e paginabili, readback JavaScript effimero senza riesecuzione, nessuna anteprima troncata presentata come completa.
- Task/screenshot leggibili per TTL; BrowserKing dichiara key necessaria e assenza di pixel nel modello, blocca mutazioni in richieste read-only e richiede postcondizione per attestare una modifica.
- former workstation executor associato preferito in auto; Playwright richiede disponibilità effettiva e tab binding; invio mutante incerto resta terminale senza replay.

## Session 04 — Browser Engine v3 CDP-first (2026-10-03)

- Promoted `chrome.debugger` / CDP to the primary browser perception and interaction plane.
- Snapshot grounding now joins `DOMSnapshot.captureSnapshot()` + Accessibility tree + layout geometry and exposes persistent `cdp_*` element references.
- Element identity is bound to exact `tabId`, Chrome target, root frame/loader document epoch and `backendDOMNodeId`, with semantic fingerprint fallback.
- MV3 service-worker restarts no longer erase critical element identity: the bounded registry is persisted in `chrome.storage.local` and expires by TTL/tab lifecycle.
- SPA node replacement re-grounding is fail-closed: direct backend-node resolution first, then a unique structurally-compatible AX/DOM semantic match only.
- Normal element interaction stays on the same CDP plane: scroll, box model, hit-test and `Input.dispatchMouseEvent`; page-runtime `prst_*` remains compatibility fallback only.
- Browser snapshots can be produced from CDP DOMSnapshot+AX even when the content/page runtime is unavailable.
- Browser `find` now prefers CDP identities and uses DOM-runtime candidates only as fallback.
- No active-tab inference and no blind mutation replay were introduced; stale/cross-document/ambiguous refs fail closed.
- Added `tests/cdp-first-engine.test.mjs` covering persistent refs, document-scoped identity, unique re-grounding, TTL/bounds, CDP snapshot/input wiring and MV3 persistence.

