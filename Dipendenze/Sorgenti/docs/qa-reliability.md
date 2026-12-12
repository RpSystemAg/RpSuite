# RpSuite QA & Reliability

Permanent QA subsystem. Develop on an isolated local worktree; publish immutable
technical source tags `rpsuite-qa-<commit-prefix>`, preserving the single public
RpConnectorSystem delivery branch and its repository rules. It extends the existing
incremental runner; it is not a production deployment.

## Mandatory completion policy

Read [AGENTS.md](../AGENTS.md) before any QA, development or publication. Known fixable defects must be corrected and independently retested within the current consolidation task, not deferred to a later review. The overall acceptance gate stays blocked until evidence is complete.

## First increment

- Rebuild the static inventory from shipped catalogs and validate shard hashes,
  counts, contract references, alias targets, workflow phases and SQLite integrity.
  Registry-only capabilities are included as overlays, not duplicated.
- Run explicitly allowlisted synthetic scenarios using the actual Local Agent
  worker and independent filesystem observations. An in-process fixture replaces
  network transport; this does NOT prove ChatGPT, public MCP, OAuth or pairing.
- Store attempts and logs in the existing receipt format. A scoped pass requires a
  valid successful receipt and scenario-specific structured oracle. A skipped
  test, missing proof or invalid digest never advances effect coverage.
- Keep the overall gate BLOCKED until all applicable acceptance evidence exists.

## Usage (PowerShell)

```powershell
python -B tools/qa_campaign.py inventory --database C:/qa/inventory.sqlite3
python -B tools/qa_campaign.py list
python -B tools/qa_campaign.py run --state C:/qa/reliability --report C:/qa/wave-001.json
python -B tools/qa_campaign.py run --state C:/qa/reliability --report C:/qa/wave-002.json
```

Choose new report/database paths; reuse state to resume. Retry terminal failures
only with `--retry-failed`, after inspecting and correcting the cause.
Use a dedicated state directory outside checkout. The coordinator lock protects
one campaign; separate release locks protect distribution. Never remove live locks.
Do not place real site data, personal paths, credentials or runtime databases in Git.

## Evidence model

| Level | Required evidence |
|---|---|
| Inventory | Source object/overlay and hash-checked catalog |
| Discovery | Actual resolver output for exact ID/alias |
| Contract/routing | Schema, owner and valid/invalid compiler cases |
| Admission | Real authorization and denied attempt |
| Execution | Identified executor and terminal receipt |
| Effect | Independent readback, not acknowledgement |
| Continuity | Replay, persistence, crash/restart where applicable |
| Acceptance | Real ChatGPT/MCP chain on authorized isolated target |

Each scenario names its actual layer and subject; a Local worker fixture does not
certify the separate Local Core executor or WordPress route. The inventory never
converts aliases or phase count into functional success. Historical external
receipts must be reconciled with exact versions and proof artifacts separately.

## Next milestones

P0: exact .48 distribution preflight, OAuth/tools/list on isolated HTTP,
compiler aliases/overlays, signed task delivery, recovery and disposable VM.
P1: real Chrome/Playwright/Studio, isolated WordPress/WooCommerce fixtures with
database oracles, owner resolution of browser shadows, skill registry.
P2: parameterized workflow and phase checks, external integration sandbox,
end-to-end acceptance and rollback. Record blocked prerequisites explicitly.
Do not execute catalog examples automatically or mutate a live store.

CI runs this increment on Linux and Windows on technical QA tags, with artifacts
retained by GitHub's configured retention; long-term local evidence remains in
the QA state. The code and CI are permanent in Git, not all CI artifacts.


## Discovery and HTTP transport

Run the actual PHP resolver against the hashed source catalog:

    python -B tools/qa_discovery.py --output C:/qa/discovery-001

One JSONL row per object and alias selection is verified independently against
the source catalog. Alternatives not selected by the same-kind policy are
reported separately, not counted as passed aliases. Overlay capabilities are
checked through the current capability registry. This does not execute tools.
The HTTP loopback OAuth fixture additionally checks all nine public wire
descriptors after refresh, including the fallback source label, pagination,
invalid cursor and anonymous denial. This does not certify the live endpoint.

## Native commerce owner fixture

The tests/integration/test-shadow-commerce-native.php fixture requires a disposable local
WordPress/WooCommerce installation with database name rpsuite_fixture.
Invoke with PHP CLI and the isolated wp-load.php path. It creates synthetic
products and an order, dispatches native MCP capabilities with synthetic auth,
checks independent effects and rejects an excessive refund. No payment or
carrier purchase is performed. This is not a public OAuth/HTTP acceptance test.

The wave2 fixture tests bundle metadata, persisted dynamic prices, effective
currency prices, loyalty, churn heuristic, cohorts, attribution and COD gateway
configuration. It restores the isolated gateway option and removes its test data.
No external provider charge or real checkout is performed.

The wave3 persistence fixture is run on the guarded synthetic WP/Woo database in
three separate PHP processes: setup, verify, cleanup. Each takes wp-load.php,
phase, and a new fixture state JSON path outside source. Always run cleanup if the
state file exists, even after failure. The scheduler check invokes the recorded
cron callback explicitly, not a real elapsed-time cron daemon. Recommendation
run is a scoped read; the static multiplexed contract stays conservative for
scheduling and registered adapters. The aggregate model and configured rates
share the existing bounded 128 KiB semantic-state storage; no order/customer
records are persisted in the model.

### Native data and HTTP effect fixtures

- `test-shadow-data-wave4.php` requires the isolated WP/Woo wp-load.php. It verifies local chargeback dossier, deterministic local search, pending privacy request, technical compliance checks, provided reputation ratings and warehouse export with independent file hash. Unconfigured external provider modes must fail without claiming success. No provider submission is tested.
- `test-shadow-http-wave5.php` requires the dedicated disposable fixture DB, a fresh state JSON path and explicit phase (`setup`, `verify`, `remove`, `cleanup`). Run `setup`; start a PHP HTTP server bound exclusively to 127.0.0.1:39474 with WordPress front controller and real request URI preserved. Read paths from the generated state file. Confirm WAF path returns 403 Forbidden and home returns 200. Request target with redirect following disabled and cookie persistence enabled; require 302 to either local variant, then repeat with same cookies and require identical destination. Request that variant twice with prstudio_ab_conversion equal to the experiment ID. Run `verify` to confirm one exposure, one conversion, and independent metrics. Run `remove` and confirm former blocked path no longer returns 403 or 5xx. Always run `cleanup` and shut down the isolated HTTP/DB services, restoring any fixture-only request URI override. Do not execute against production. A/B status is an additional native operation, not a separate shadow owner.

### Durable local business records

Run test-shadow-durable-records-wave6.php with isolated wp-load.php, phase and a new fixture state JSON path outside source. Run setup, verify, verify2 and always cleanup; each is a separate PHP process. Covers local marketplace, affiliate, influencer, vendor, support and handoff records, read-only admission, explicit-ID replay, capacity and independent DB lock refusal. Email is forbidden by fixture; provider absence is not a successful integration. The non-autoloaded collections have explicit 256-record and 128 KiB limits per section; saturation must preserve existing records. No production data is used.

### Report and real HTTP fixture

Run test-shadow-report-http-wave7.php with the isolated wp-load.php and an HTTP server bound only to 127.0.0.1:39475. Serve /a as 200 with body:

    <html><head><title>Fixture A</title><script type="application/ld+json">{"price":"12.50"}</script></head><body>Fixturemark orchard orchard rating 4.5</body></html>

Serve /b as 200 with body:

    <html><head><title>Fixture B</title><script type="application/ld+json">{"price":"27.50"}</script></head><body>orchard rating 3.5</body></html>

Serve /missing as 404. Content-Type text/html; charset=utf-8. Require all 11 assertions and 15 server requests (8 /a, 6 /b, 1 /missing), then shut down both services. The PHP fixture narrowly allows only these loopback URLs, rejects external HTTP and intercepts mail. The 404 is a verified negative measurement, not an HTTP success. The financial oracle uses two synthetic processing orders for EUR 70 and excludes a cancelled order. HTML trend extraction must preserve all three orchard tokens across title/body boundaries. Do not execute against production.


### Order contact scheduling fixture

Run test-shadow-contact-wave8.php only against the isolated WP/Woo wp-load.php, with a new fixture state JSON and phases setup, verify and always cleanup in separate PHP processes. The fixture retains one synthetic authenticated identity across phases, blocks all mail and outbound HTTP, verifies exact persisted cron timestamps, idempotent replay without mutation or duplicate events, near-future timing, and invalid/elapsed-time refusal. Delivery tracking must not claim success or record a sent note when mail transport refuses. No real email delivery is established. Cleanup removes only its own synthetic order, events and work container.


### Hosted QA Factory

Run the QA Factory workflow on an immutable rpsuite-qa-factory-<commit-prefix> tag. This is a technical QA source tag, not a distribution. It prepares the exact plugin package and checks upstream WordPress/WooCommerce content against pinned official manifests; seven independent Linux/MariaDB groups execute the permanent fixtures and merge verified logs. Failure, absent groups, mismatched hashes or missing phases fail the campaign. The global product gate remains BLOCKED until all acceptance evidence is acquired. Hosted PHP 8.3 is a distinct environment from local Windows PHP 8.5; no provider delivery, personal Chrome or Windows reboot is certified. Start with max-parallel four; do not run against production. Reuse this workflow for future QA waves, adding independent oracles rather than blanket pass labels.

### System-wide factory

The hosted QA Factory now schedules the seven WP/Woo groups and thirteen system groups on the official RpConnectorSystem branch only. The system campaign assigns every registered qa_runner case exactly once, shards Chrome suites, executes catalog discovery and workflow preflight, real Windows component tests, isolated OAuth and wire tests, actual Chromium, a PHP receipt verifier and Hypothesis-generated Local worker state transitions. Packages and all receipt logs are hashed and merged fail-closed. The campaign gate is separate from exact distribution preflight on official-branch commits. It is not complete operational acceptance: the system report lists remaining prerequisites and must never promote mocked transport or dry-run to live effect. Any known defect blocks certification, not verified incremental source publication; preserve and correct the work in the official branch.

### Exact-source distribution gate and routing

The distribution-layout preflight now requires a successful latest QA Factory run for the exact source SHA, including every matrix job and the three evidence gates. Missing, running, failed, skipped or unrelated runs block the preflight. This does not bypass the installed Windows preflight or operational acceptance. Wave9 is registered as an isolated routing group (setup, verify and cleanup in distinct PHP processes).

### Expanded runtime proofs

QA Factory additionally exercises installed WP REST metadata and lease recovery, actual process death after a durable append and before receipt delivery on Linux and Windows, real Chromium fill/click/press with owner and no-op negative cases, a mutating filesystem workflow with independently expected hashes, and a pinned disposable PostgreSQL service with independent row readback. The distribution gate requires the exact complete job inventory. Scope remains isolated; no external provider or production acceptance.

## QA Factory iteration mode

For a single-parent diagnostic change, create a technical
`rpsuite-iteration-<40-character-parent-SHA>-<12-character-head-prefix>` tag.
The planner records the exact source, base, mode, reason and selected groups in
the Actions summary. Only explicitly mapped leaf fixture paths select a subset.
Unknown or shared files (including product code), malformed identity, merge
commits, missing history and empty diffs run the full matrix instead. Add new
leaf mappings only when their fixture ownership is understood.

Iteration runs reuse the same runner jobs and artifact checkers, but never
satisfy distribution, even when all groups run in fallback mode. A release must
use the exact source's full QA Factory run on a normal build/QA Factory tag.
The distribution check requires every expected job by name, all successful.
Operational product acceptance remains separate.

### Whole-system coverage gate

The full-system audit builds a complete Git file and catalog obligation ledger. Existing hosted campaigns collect Node LCOV, coverage.py and installed-plugin Xdebug data without duplicating test execution. Reports list uncovered files, lines, functions, branches, operations, workflow phases, skills and cross-component integration boundaries. The reviewed rule registry binds independent named assertions to exact successful receipts, not broad inferred PASS. Source-only runs cannot certify an installed release or actual ChatGPT. The distribution gate verifies exact source, file hashes, full obligation inventory and rejects any missing/partial evidence. A successful scoped CI run means the audit ran successfully, not that product acceptance passed. Uninstrumented languages and actual end-to-end proofs remain visible obligations, not exclusions.

### Exhaustive contract root-boundary probes
The full catalog campaign generates validator probes for every contract from the exact-source SQLite inventory. Identical input schemas share only validator boundary executions, never executor-effect evidence. The audit reconstructs expected schema identities, member contracts and independent expected error messages; missing, duplicated or altered evidence blocks the audit. Root type, required properties, forbidden additional properties and permitted empty objects are tested as applicable. Nested constraints, real operation effects, ownership, replay and provider modes remain separate obligations; a contract-boundary PASS is not a functional PASS.

### Local filesystem security boundary
Restricted roots are re-anchored and normalized with a component delimiter; Windows device namespaces, streams, ambiguous trailing dots/spaces and reserved names are refused. Multiply linked files are denied in restricted mode. Explicit full_access enumerates local mounted volumes at startup and retains explicitly configured shares; arbitrary new UNC authorities are not implicitly granted. Desktop outputs are confined to a pinned state root. Recursive copy refuses partially blocked sources. These tests prove static confinement and actual fixture effects, not atomic protection against every concurrent OS-level namespace change; CodeQL SARIF and installed acceptance remain separate mandatory gates.

### Source browser reconnect regression and command boundary
The browser-real QA Factory group exercises the actual source Local Agent, signed loopback HTTP, actual MV3 extension bridge and Chromium using Playwright's own CDP client across two worker/browser generations. Native Messaging bootstrap alone is replaced with a controlled port fixture. It verifies exact tab selection, fill, click, foreign profile rejection, token rotation, foreign receipt rejection, and no replay after receipt verification and browser restart. The exact installed Native Host fixture is still independently required. Structured Playwright locator serialization has a separate bounded grammar rather than raising the generic nested JSON limit. Local cached Playwright connections are bound to the exact transport generation. 7-Zip subprocess reads explicitly separate the executable from arguments and disable shell interpretation; fixed switches and member validation remain in force.

## Model-based functional campaign

The full-system audit now emits an exact functional work graph, retaining every operation and phase occurrence with content hashes, declared execution chains and destination/signature groupings. The real workflow compiler emits one individually reconciled identity per phase; a successful dry-run is PARTIAL, never runtime/effect acceptance. Model grouping is a scheduling optimization, not functional equivalence. The release gate recomputes and compares the entire plan and does not waive missing or partial effects. See functional-plan.jsonl and functional-plan-summary.json in the existing full-system-coverage artifact. The next executable target models must use isolated runtime, independent effect oracles and exact obligation bindings; do not generate external side effects from catalogue examples.
