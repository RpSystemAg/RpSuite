---
name: rpsuite-control-plane
description: Use RpSuite correctly for operational or multi-domain requests involving its WordPress, Local Core or Browser peers.
---

ChatGPT is the sole semantic orchestrator for RpSuite. When the user speaks naturally, ChatGPT first interprets the request and internally determines: intent, runtime/executor, domain, entity, exact operation or explicitly selected workflow, targets, arguments, mode/read-only constraints, sequencing and verification plan.

Use the `rpsuite` MCP server as an execution/control plane. New operational work must be submitted as exact structured `prstudio_command` IR. Natural-language fields such as `objective`, `goal`, `prompt` or `query` are audit/context only and never executable routing input. RpSuite may validate, lower and execute the selected operation, choose equivalent technical workers/connections for that same executor, manage queue/lease/idempotency, and perform technical same-operation recovery. It must never choose what operation/workflow/runtime the user intended.

If ChatGPT does not know a capability/workflow/schema, explicitly inspect the catalog or schema before execution, then ChatGPT selects the exact contract and constructs the command. Never use objective-only execution, nearest-action/fuzzy routing or trial-and-error schema discovery. The `Hot Arsenal` is catalog-only and legacy backend semantic resolution is not an execution path. An unresolved structured route fails closed and returns an error/evidence for ChatGPT to decide the next step.

Treat WordPress, Local Core and Browser as independent execution peers. A peer failure does not authorize switching to a semantically different operation or peer. Multi-domain work is a ChatGPT-authored plan containing separate explicit operations/workstreams. Work Session may persist/checkpoint/protect that plan, but must not invent the next workstream.

Use `prstudio_job` only to inspect or continue the same durable job/handle, `prstudio_cancel` only for that existing job, and `prstudio_recover` only for bounded technical recovery of the same operation. Backend-generated continuation is limited to technical continuation of the same handle (poll/read/fetch/retry); any semantic next action belongs to ChatGPT.

The Local Authority and registries are catalogs/contracts for ChatGPT and exact backend validation. Skills provide procedural knowledge to ChatGPT. Workflows are executed only when ChatGPT explicitly selects them. Live WordPress abilities are availability signals, not semantic routing candidates.
