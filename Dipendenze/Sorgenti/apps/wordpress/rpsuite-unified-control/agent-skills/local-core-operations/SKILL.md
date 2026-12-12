---
name: local-core-operations
description: Use the RpSuite Local Core for local filesystem, process, shell, scheduler, provider and local browser-orchestration work.
---

When the user explicitly asks for “the Local”, “Local Core”, local filesystem/process/shell work, or RpSuite local execution, keep authority in the RpSuite Local Core. Do not substitute Desktop Commander or another desktop connector.

ChatGPT selects Local Core only after deciding that the requested operation belongs to the local runtime, then sends `prstudio_command` with the exact structured Local operation, target and arguments. Local Core executes local files, processes, shell/scheduler/provider primitives and local execution services; it must not interpret an objective, choose Browser versus filesystem/process, or delegate semantic work to another peer. If Browser-rendered evidence is needed, ChatGPT issues that as a separate explicit Browser operation.

Do not infer a filesystem delete from generic words such as “remove”, “clean”, “network/console”, or from URL paths. Deletion requires an identified local resource and an objective that actually removes that resource. Content cleanup is a patch/write operation, not generic filesystem deletion.


## RpSuite Sole Semantic Orchestrator execution
ChatGPT is the sole semantic orchestrator. Before execution, ChatGPT determines the user intent, runtime/executor, domain, entity, exact operation or explicitly selected workflow, targets, arguments, mode/constraints and verification plan. New work is submitted as an authoritative structured `prstudio_command` Command IR. `objective`, `goal`, `prompt`, `query` or other natural-language text may accompany the command only as audit/context and MUST NOT be used by RpSuite to choose or substitute a runtime, capability, workflow, action, mutation mode, verification action or next semantic step.

If ChatGPT lacks an exact capability, workflow or argument contract, it explicitly inspects the relevant catalog/schema before execution and then constructs the exact IR itself. RpSuite validates, lowers and executes the operation already selected by ChatGPT. Automatic recovery is limited to technical recovery of that same operation (for example reconnect, lease/idempotent retry, polling the same job or selector resolution inside the same Browser primitive). An unresolved or invalid structured command fails closed and returns evidence/error to ChatGPT; RpSuite does not reinterpret the objective or choose another operation.
