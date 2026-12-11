# Independent supervision checkpoint — SV-20261211-01

Date: 2026-12-11 (CET). Status: **BLOCKED / incomplete**. Technical source work only; no live deployment. This checkpoint complements [QA reliability](qa-reliability.md) and the existing QA Factory/ledger. It does not change any obligation to PASS.

## Identity and evidence

- Delivery branch observed: `997e0a5058a6ae22d3a30f604fea426d1dfb52e3` (`RpConnectorSystem`, experimental rebuilt.58).
- Exact source parent: `e3a9c4b0e23e479cb2737a3288d9bf78d66f2f60`. Installed Windows version observed: `3.1.0.83-rebuilt.57`; its release source reference is `fe96df072bf31083b2733f7db4157f9ce244fa37`. The affected PHP file is the same blob (`2ed40b2cb54e8c277e51e5ec4f730845b5cc8156`) in both source revisions. This is not a full live source attestation.
- Independent read-only size/SHA-256 check: 1,123/1,123 installed manifest entries, 170,265,242 bytes, no mismatch or missing file. Installed manifest SHA-256 `a93d5920490e1fae02ada2446c293451e7aceeef75b4d498dd0e0120ac170a856`. Report SHA-256 `425373051c0f5f9bf96920b8cfa42526c6a3e9e6729b7585f9f755d26e017a8f`. This is comparison with the installed manifest, not proof of distribution attestation.
- Gateway reports WordPress 2.0.64, protocol 0.3.3 and 2,219 integrity entries verified; build identity reports unverified. Local agent reports healthy, browser bridge ready, WordPress pairing false. Browser pairing is independent; no assumption of Local Agent route completion. Local SQLite read-only sample had zero operations, receipts, objectives, tasks and outbox rows.
- From the 17:27:51 and 17:31:10 UTC samples: nine new browser tasks (four clicks, four observation bundles, one studio operation) reported verified, one attempt and no recovery; three detailed receipts inspected. No independent live effect oracle was established. At 17:38:29 UTC the last retained click was still 17:30:36 UTC; the window is not exhaustive.
- Prior exact-source [QA Factory run 48831333996](https://github.com/RpSystemAg/RpSuite/actions/runs/48831333996), artifact 16549960078: independently streamed 85,124 obligations (17,801 PASS, 41,064 PARTIAL, 26,259 MISSING), 2,907 file rows, 66,732 functional-plan rows (25,962 operations and 40,770 phases). The existing summary records 10,020 workflows, 270 phase destinations, 409 phase signatures, zero measurement errors, and BLOCKED. All 40,770 phases remain PARTIAL. The 14,875 catalogue contract PASS entries are not effect evidence.
- Artifact digest `dc11d826165d92e0f10da9fdf77b04842b036fc2fa6b97589f08ddad86d8f58c`; independently computed file hashes: obligations `bc13a01f176aba2904d53f5d00d90b819f3e1bec95759b7d3e23afcf9b95d819`, files `72c8700a49a463514927da4fca12c6358e600fc35f50d33be39741aef6dbc9ae`, functional plan `64f9cb04cf84e02fd8b39884eebfcda0de492e92b357d56f84b5f6586d70d96b`.
- At observation, official branch CodeQL open alert count was zero. This does not certify absence of vulnerabilities or candidate CI results.

## Defect SV-20261211-01-RETRY — reproduced and fixed in source

Root cause: `PRSTUDIO_UC_MCP_V5::flow_retryable` treated explicit false as absent, then applied status/message heuristics. An explicitly non-retryable technical error could be followed by another dispatch in a transient-only read phase, contrary to the executor contract. The observed live navigation failure is not established as an instance of this defect.

Fix: explicit boolean decisions override heuristics, conflicting or malformed flags fail closed, and missing flags retain the existing fallback. The existing pre-dispatch/write replay guard remains intact. The test invokes the real workflow execution loop against a controlled gateway fixture, counts dispatches, checks terminal failure, tests explicit and absent flags, and checks authorized retry identity.

Reproduction from this source checkout (PHP 8.1.34 CLI, isolated Windows worktree):

```text
php -l apps/wordpress/rpsuite-unified-control/includes/class-prstudio-uc-mcp-v5.php
php -l tests/integration/test-workflow-continuity.php
php tests/integration/test-workflow-continuity.php apps/wordpress/rpsuite-unified-control
git -c core.whitespace=cr-at-eol diff --check
```

RED: with the updated fixture and original implementation, 12 existing assertions PASS, new denial regression fails, process exit 255. RED log SHA-256 `dd5d54f54639f684e3b7cdb0e01a4c910e98b14e5972dab79ddd23a65141444f`.
GREEN: 25 assertions PASS, exit 0; both PHP lint checks PASS; diff whitespace check passes with CRLF allowed, matching existing source. GREEN log SHA-256 `4bf744abcdce6b3a225cea690cf14e476b9a55f0f59b051889909c2a51024d50`. Re-run after preserving original test-file line endings also passed.
Related obligations: workflow execution retry policy, terminal error propagation, idempotency, and replay guard. This proves fixture behavior, not all workflow phases or a real provider. Raw logs remain outside Git because they contain machine paths. CI for this change must be checked on the exact new source SHA.

## Unresolved observations and continuation

- SV-20261211-01-NAV: live navigation failed; normalized public error NAVIGATION_FAILED. Executor and public retry flags differ; no unauthorized replay. Original target conditions not independently preserved. Reproduce in a disposable browser with matching navigation conditions before classifying root cause.
- SV-20261211-01-CLICK: a click was completed but unverified; public result correctly degraded to execution_result_unverified. No false successful effect claim established. Replay only on fixture, with independent DOM/business effect oracle.
- SV-20261211-01-TRACE: observed public receipt with verified true but empty executor identifier. WordPress persistent observability disabled, retention bounded; direct console/network/PHP traces unavailable. Need independently correlated execution/effect records, and investigate missing executor metadata on observation bundle.
- SV-20261211-01-ENV: installed/delivery version mismatch, independent Local/WordPress routes not yet exercised end-to-end, provider OAuth refresh, scheduler recovery, installation/update/rollback and real commerce sandboxes still require evidence. No live changes, commercial test actions or official release publication authorized by this checkpoint.
- Next: verify QA Factory and QA Reliability runs for the immutable candidate reference; merge only validated new evidence under the existing ledger, never blanket promote by CI status. Reconcile concurrent source refs before any further changes. Maintain the full denominator. No active monitoring claim after session termination.

## Candidate continuation — exact-source CI and manifest reconciliation

- First technical commit `e31001d822f12244745b00ed4f37fece8dfeb651` published on `rpsuite-qa-factory-e31001d822f1`. Remote ref readback matched. [QA Reliability 48839038984](https://github.com/RpSystemAg/RpSuite/actions/runs/48839038984) succeeded. [QA Factory 48839038932](https://github.com/RpSystemAg/RpSuite/actions/runs/48839038932) failed: inputs job 150173688330 reported "Stale release manifest: apps/wordpress/rpsuite-unified-control/MANIFEST.json"; release component-packages failed and the WordPress matrix was skipped. Workflow, security, browser, catalog, resilience and other system groups succeeded. Full audit is BLOCKED with 12 measurement errors due to absent/incomplete measurements. Do not use it as acceptance evidence.
- SV-20261211-01-MANIFEST: candidate packaging failure caused by the supervisor omitting source manifest regeneration. Recomputed both source manifests using the official `tools/release.py::load_component` function. Verified that exactly one of 2,219 file records changed, namely the corrected PHP source; matching tree digest `f3c5ae7c2f5839bb039abe54b9fd98bc4f14a04f17edd8ca2f1316062071f878`. No official package modified.
- Exact component packaging with the existing release generator then succeeded in isolated Windows workspace: WordPress candidate SHA-256 `58bc71859001050101dbd1db40bab02eb3803deb673cbf1fc0bf8d7955289900`; Chrome `94ffdef2cf95cbf52fae00a512774217542fbc4f0b4deef1d476af6baea5f318`; Chrome WebStore `54ee6ad49836cb00ce1c42ff8795af7555242b65dafda53c0e4336a5e473894b`; ChatGPT connector `4817274f1ec57df4262ea7ee7081e876bca7f1d13028d0e0b6affaab2ac96680`. These are local component artifacts, not the Windows installer or official distribution.
- Adjacent tests on the candidate: workflow-continuity 25 PASS lines; gateway-continuity 2; frontend-native-idempotency 30; gateway-worker 82; admission 13; compound-routing 55. All six processes exit 0. First attempts of the last three failed on a sparse checkout with missing plugin runtime/contract resources; expanded the checkout to the full plugin without changing executable source, then all passed. Retain the initial failure logs as environment evidence, not product defects.
- Publish the manifest correction as a new immutable QA Factory tag, not a rewrite. Check exact-source QA results before any evidence promotion. Exact-source candidate CodeQL and full Windows installer/operational gates remain unproven for this candidate.
