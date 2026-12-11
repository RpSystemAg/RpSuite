# AGENTS.md ? mandatory RpSuite working rules

Read this file first, then the latest verified checkpoint and docs/qa-reliability.md.

## Completion is a gate, not a promise of later fixes

Owner directive, 2026-12-10, applies to ChatGPT, Codex and every agent or automation:
- Do not defer a known, reproducible, authorized and technically fixable defect to a later revision, release or review to declare the current work finished. Fix it now, reproduce the failure, run independent functional and regression tests, and verify the exact deliverable.
- Continue executing eligible work within the current task. A checkpoint is a continuation record, not acceptance or an excuse to stop. If constrained by execution limits or an actual missing dependency, permission or external service, explicitly keep the task incomplete and record evidence, precise blocker and next executable action. Do not claim completion.
- A green build, mock, queued job, or positive receipt alone is not functional acceptance. No known unresolved defect may be represented as fixed. Distinguish isolated evidence from production readiness and the full acceptance gate.
- Preserve immutable attested commits and packages. If a fix requires a new version, build and test that version within the same consolidation task; never silently change an attested artifact. Publish only verified distributions by fast-forward on RpConnectorSystem. No force push.
- Respect existing locks, isolate test mutations, preserve other agents' work, and do not touch Ideal Market production or send real external actions without separate authorization.

## Whole-system coverage is mandatory
- QA Factory full runs must generate full-system-coverage from exact source inventory, measured coverage and individually bound proof obligations. Read files.jsonl, obligations.jsonl and summary.json; do not equate green registered suites with full coverage. Every component, file, catalog operation, workflow phase and integration boundary remains explicit until individually evidenced. Use parallel CI and reviewed oracle mappings; do not mark a whole family PASS from a positive receipt, a line metric, a mock or a similarly named alias. Targeted iteration runs are never release evidence. No distribution is eligible without the exact-source coverage gate and all existing installer/operational gates.

## Security is a release blocker
- Open CodeQL High/Critical findings are not cosmetic. Review each real source-to-sink path, reproduce actual confinement failures and repair them with independent negative and positive regression tests. Never dismiss or suppress alerts to manufacture a green result.
- Require a clean exact-source Candidate Local Agent CodeQL run and its SARIF artifact before any distribution promotion, in addition to the complete functional and installed-package gates. It does not replace public-branch scanning. Verify the public branch after promotion; never claim an alert closed without readback.
