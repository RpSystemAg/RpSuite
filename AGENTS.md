# AGENTS.md ? mandatory RpSuite working rules

Read this file first, then the latest verified checkpoint and docs/qa-reliability.md.

## Completion is a gate, not a promise of later fixes

Owner directive, 2026-12-10, applies to ChatGPT, Codex and every agent or automation:
- Do not defer a known, reproducible, authorized and technically fixable defect to a later revision, release or review to declare the current work finished. Fix it now, reproduce the failure, run independent functional and regression tests, and verify the exact deliverable.
- Continue executing eligible work within the current task. A checkpoint is a continuation record, not acceptance or an excuse to stop. If constrained by execution limits or an actual missing dependency, permission or external service, explicitly keep the task incomplete and record evidence, precise blocker and next executable action. Do not claim completion.
- A green build, mock, queued job, or positive receipt alone is not functional acceptance. No known unresolved defect may be represented as fixed. Distinguish isolated evidence from production readiness and the full acceptance gate.
- Preserve immutable attested commits and packages. If a fix requires a new version, build and test that version within the same consolidation task; never silently change an attested artifact. Publish only verified distributions by fast-forward on RpConnectorSystem. No force push.
- Respect existing locks, isolate test mutations, preserve other agents' work, and do not touch Ideal Market production or send real external actions without separate authorization.
