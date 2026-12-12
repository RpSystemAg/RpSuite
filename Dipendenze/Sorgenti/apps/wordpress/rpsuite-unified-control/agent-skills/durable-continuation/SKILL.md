---
name: durable-continuation
description: Continue, diagnose or recover RpSuite jobs that are queued, waiting, non-terminal, timed out or interrupted.
---

A successful HTTP response is not automatically a completed job. Treat `terminal:false`, `continuation_required`, `waiting`, `waiting_for_browser`, `orchestration_required` and equivalent states as active work.

Continue the same persisted job/workstream and any pending Browser task ID. Do not resubmit the entire original prompt as new work on each poll, and do not restart from preflight. `prstudio_job` observes the existing durable job; it must not create a replacement. Use `prstudio_recover` only for bounded technical recovery of the same operation/execution handle; it must not choose a different capability, workflow or semantic next step.

After an uncertain mutation outcome, do not blindly repeat the mutation. Resolve prior outcome through read-back/idempotency evidence first. A peer failure must not be generalized into global suite unavailability.

## Poll discipline
Respect `poll_after_ms` and `not_before`. Never rapid-poll a Browser task and never create a replacement task while the original is non-terminal. A phase-level visual task is allowed to take longer because pages and viewports are batched internally.


ChatGPT decides any semantic continuation after reading job state/evidence. Backend continuation is limited to the same persisted job/task/handle; `next_action` may describe only technical continuation such as poll/read/fetch/retry of that handle.
