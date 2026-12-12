=== PR STUDIO Unified Control Plane ===
Contributors: prstudio
Requires at least: 6.5
Requires PHP: 8.3
Tested up to: 7.2
Stable tag: 2.0.66
License: GPLv2 or later

PR STUDIO Unified Control 2.0.0 is the WordPress/WooCommerce control plane for RpSuite. Browser tasks are leased only to the `browser_executor` pool; RP Local Agent is the durable local supervisor/execution plane and the Browser Extension is the executor for the user's real Chrome/Edge profile.
Current browser-bridge alignment (2026-09-30): work finalization remains no-blind-replay; browser mutation verification returns the same `operation_id` to the Durable Objective Supervisor; WordPress is the only terminal ledger for remote browser tasks; the legacy BrowserKing autonomous planner is disabled. Compilation of 10,020 workflows is not proof of 10,020 live executions.

== Installation ==
1. Install or update the ZIP as a normal WordPress plugin. Keep the `prstudio-unified-control` folder and `prstudio-unified-control.php` bootstrap.
2. Activation is lightweight; migrations are deferred, locked, checkpointed and fail-safe.
3. Install/update RP Local Agent and configure only the WordPress URL plus WordPress pairing code. It registers as `local_agent`.
4. Install/reload RP Browser Extension. Through Native Messaging it reuses the already-paired RP Local Agent to obtain a distinct `browser_executor` identity rooted in the same WordPress URL + pairing model; no second localhost pairing, port, API key, `.env`, Node/Python manual install or remote-debugging flag is part of the normal setup.
5. In ChatGPT web, where custom MCP servers are available for your account, connect `RpConnector` using the single HTTPS address shown in Tools > PR STUDIO > Collegamenti. It points to the bundled gateway and uses OAuth.
6. For persistent ChatGPT OAuth connectivity, allow/request `offline_access`; RpSuite advertises the scope and issues refresh tokens when it is granted. Existing registered clients and refresh grants survive a normal update.
7. Optional: Tools > PR STUDIO > "Esecuzione e manutenzione" sets WordPress-side scheduling/retention policy. Browser retry/recovery strategy remains owned by the RP Local Agent Durable Objective Supervisor.

== Execution agency ==
WordPress persists owned jobs, leases, checkpoints, Browser-task correlation and terminal state in SQL. RP Local Agent owns local durable objective state, browser operation IDs, idempotency, fencing, mutation safety, recovery and readback reconciliation. The Browser Extension does not become a second planner.

== Browser execution ==
For explicit Chrome/Edge/real-browser requests, the Browser Extension controls only deterministically owned tabs in the user's existing browser/profile through the RP Playwright compatibility bridge. Supported Playwright actions are handed once to RP Local Agent; resident/raw CDP paths remain only for explicitly retained specialized semantics. If the required real-browser bridge/profile is unavailable, execution fails closed rather than silently substituting a managed Chromium.

== Changelog ==

= 2.0.66 =
* Align recovery annotations, scopes and offline discovery with the live MCP tool definitions.

= 2.0.65 =
* Preserve work evidence across concurrent admissions and receipt failures. Reconcile selected commerce, term, order note and site identity updates by independent readback.

= 2.0.64 =
* Preserve native browser profile ownership across reconnection.

= 2.0.63 =
* Reconcile exact repeated order-contact cron events without duplicate writes; preserve future send time and reject invalid or elapsed schedules without implicit immediate mail.
* Preserve visible text boundaries in bounded HTML source analysis, preventing concatenated title/body words.
* Preserve six native business record collections across requests with explicit capacity, database locking and independent readback; restrict native read-only lifecycle operations; recover verified same-request idempotency receipts.

= 2.0.62 =
* Preserve read-only MCP admission for Browser network, console and page error reports.

= 2.0.61 =
* Retain bounded aggregate recommendation models and explicit currency rates across requests; admit only the audited native recommendation run as read-only, preserving write classification for scheduling and unknown adapters.

= 2.0.60 =
* Validate all WooCommerce order lines before persistence, support line_items and exact variations, and verify persisted quantities and totals before reporting success.

= 2.0.59 =
* Route exact isolated Local Playwright IDs and require task-bound, independently read typed fill/click/press effects. Document the browser references and text postcondition; no event alone proves a mutation.

= 2.0.58 =
* Preserve authenticated OAuth client identity, scope and real expiry for previously unknown or ambiguously cached legacy grants. Reject cross-client browser, task and image access; retain old ambiguous jobs for independent reconciliation instead of redispatch.

= 2.0.57 =
* Admit exact unambiguous Local status observations as read-only, preserving the hard backend lock and fresh unkeyed gateway identities. Preserve explicit occurrence identities and write idempotency.

= 2.0.56 =
* Separate independent browser operations from persistent WordPress work locks while preserving explicit ownership and conflict protection.
* Preserve Browser Studio executor selection and normalize isolated browser references before dispatch.
* Bound oversized health history and identify compact results explicitly.

= 2.0.55 =
* Verify native frontend CSS persistence and honor explicit mutation identities across retries.
* Reject stale literal patches and invalid PHP before mutation; invalidate active opcode cache after PHP patches.

= 2.0.54 =
* Verify task-bound Local 7z archive creation and extraction with exact member content hashes and bounded reads.

= 2.0.53 =
* Preserve complete Local watch pages and durable recovery; verify native frontend owner routing and exact capability discovery.
* Verify Local filesystem and process effects with task-bound receipts.

= 2.0.52 =
* Verify administrative dependencies in remote updater routes and report failed downloads accurately.

= 2.0.51 =
* Load the WordPress filesystem API in remote maintenance and verify the installed core version after an upgrade.

= 2.0.0 source hotfix 2026-09-28 =
* Adds no-replay paginated MCP readback, full-shard workflow validation and per-phase execution contract IDs.
* Retains terminal Browser results for readback TTL and verifies cache/public URL after work closure without restoring successful file edits.
* Bounds isolated Playwright-worker observations and refuses missing page/context bindings.


= 1.5.7 =
* Aligns the public MCP/runtime documentation with the actual 1.5.7 execution surface: 126 internal callable MCP tools, 257 resident agent skills, MCP 2026-07-28 primary plus 2025-11-25/06-18/03-26 compatibility.
* Completes deterministic Browser Command IR routing, including existing signed-in Chrome tab adoption, direct evaluate/raw-CDP paths and native input actions without normal capability discovery.
* Clarifies that Playwright behavior is semantic inspiration over the resident Chrome Debugger/CDP runtime; no Playwright runtime is bundled or required.
* Adds 10/09/2026 documentation and open-source parity gates so release metadata is checked against runtime code and reviewed upstream references.

= 1.5.6 =
* Preserves the normal plugin ZIP update/bootstrap and existing OAuth/pairing configuration.
* Strengthens zero-context prstudio_command routing while retaining the complete capability/workflow/action arsenal.
* Browser work uses the paired Chrome Debugger/CDP runtime with semantic re-resolution/actionability; no bundled Playwright runtime is claimed.
* RpSuite-owned browser overrides are reconciled/neutralized across MV3 worker restarts without clearing user site data.
* Aligns Chrome extension execution with the officially exposed chrome.debugger domains, using chrome.contentSettings for extension-managed permission rules, chrome.downloads for download state and document.modelContext for WebMCP; minimum Chrome is 125.
* Adds MCP 2025-11-25 as the preferred legacy handshake revision alongside MCP 2026-07-28 primary mode.
* Expands WordPress 7.1 Abilities integration: client-portable schemas for discovery, public-intent read-only RpSuite abilities with explicit REST opt-out, and safe delegation to canonical WordPress/WooCommerce WP_Ability execution.
* Updates ChatGPT Apps/OAuth documentation for current Scan Tools, tool-snapshot update and persistent offline_access behavior.

= 1.2.0 =
* Adds optional PR STUDIO Local Core pairing (loopback port + one-time code) without removing the existing ChatGPT or Chrome WordPress connections.
* Browser wire protocol remains 3.0.0; existing 1.1.0 Browser identity remains accepted while 1.2.0 is preferred.

= 1.1.0 =
* Reconciled Wave 10: 10,020 workflows / 40,770 phases / 179 domains.
* Adds canonical Agent Skills registry and Enterprise Intelligence policy surface.
* Requires Browser Agent 1.1.0 feature handshake for dedicated Agent Window and visual_strict missions.


= 1.0.0 =
* Added the single SQL-backed Agency Runtime with owned jobs, leases, idempotency, checkpoints, schedules, dead-letter handling and Browser correlation.
* Added Operational Twin, Social Intelligence, Opportunity Engine and changed-only Site Sentinel services.
* Expanded the bounded MCP surface to 123 typed tools backed by 1,364 capabilities; MCP 2026-07-28 is the primary stateless core with 2025 compatibility, while Tasks remains an optional client opt-in extension rather than a core dependency.
* Canonical workflow registry: 10,020 executable workflows across Waves 1â€“10, 40,770 grounded phases and 179 domains, fully discoverable/runnable through the paginated `prstudio_workflow` MCP gateway without flattening them into top-level tools.
* Removed silent OAuth read-to-write escalation; refresh tokens are issued only when `offline_access` is explicitly requested.
* Hardened Browser ownership, pre-action origin binding, CDP allowlists, redaction and restart recovery without adding a second mutation-approval chain.
* Added native pointer, drag, wheel, touch and keyboard execution for canvas-oriented sites.
* Replaced the Core Web Vitals surrogate with PerformanceObserver-based LCP/CLS/INP collection derived from Google web-vitals 6.x semantics.
* Reworked the Agency scheduler topology: Action Scheduler is primary, WP-Cron is fallback-only, duplicate recurring chains are reconciled, the legacy Agency cron is disabled by default, and fast continuations no longer execute periodic maintenance.
* Bounded one scheduled Agency batch to a 4-second total runtime budget to avoid one cron request monopolizing a PHP worker across multiple jobs.
* Kept plugin/theme/core self-update on WordPress native Upgrader primitives and their temporary backup/restore recovery path instead of adding a proprietary updater.
* Removed the Browser LIVE/MediaStream/WebRTC resource and every embedded viewer/template; browser tools now return structured results or explicitly requested artifacts only. Browser Agent upgrade remains same-folder file replacement + Chrome Reload with existing pairing preserved.
* Preserved the WordPress folder/bootstrap, Browser folder/pairing/storage, MCP URL, OAuth persistence keys and Browser wire protocol `3.0.0`.
