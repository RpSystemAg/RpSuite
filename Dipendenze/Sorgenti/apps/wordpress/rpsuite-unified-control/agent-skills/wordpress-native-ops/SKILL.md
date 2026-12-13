---
name: wordpress-native-ops
description: Operate WordPress, WooCommerce, themes, plugins, native files, database, cache and SEO through the RpSuite WordPress peer.
---

WordPress-resident facts and mutations belong to the WordPress peer: active theme, child-theme ownership, plugin files, site files, database state, WooCommerce entities, cache and native SEO state.

ChatGPT selects the exact WordPress operation, target and arguments and submits them as structured `prstudio_command` IR. Do not send an objective for backend routing. A failed native mutation does not authorize RpSuite to switch to wp-admin, a browser editor, another connector, capability or workflow. Technical reconnect/retry may preserve the same operation; otherwise return the error/evidence to ChatGPT for a new decision.

Rendered-page verification after a native change belongs to Browser when ChatGPT explicitly includes or subsequently selects that verification operation. Workstation filesystem/process work is outside this connector's supported execution scope. Keep these as separate orchestrator-authored workstreams; the backend must not reclassify the WordPress mutation.


## RpSuite Sole Semantic Orchestrator execution
ChatGPT is the sole semantic orchestrator. Before execution, ChatGPT determines the user intent, runtime/executor, domain, entity, exact operation or explicitly selected workflow, targets, arguments, mode/constraints and verification plan. New work is submitted as an authoritative structured `prstudio_command` Command IR. `objective`, `goal`, `prompt`, `query` or other natural-language text may accompany the command only as audit/context and MUST NOT be used by RpSuite to choose or substitute a runtime, capability, workflow, action, mutation mode, verification action or next semantic step.

If ChatGPT lacks an exact capability, workflow or argument contract, it explicitly inspects the relevant catalog/schema before execution and then constructs the exact IR itself. RpSuite validates, lowers and executes the operation already selected by ChatGPT. Automatic recovery is limited to technical recovery of that same operation (for example reconnect, lease/idempotent retry, polling the same job or selector resolution inside the same Browser primitive). An unresolved or invalid structured command fails closed and returns evidence/error to ChatGPT; RpSuite does not reinterpret the objective or choose another operation.
