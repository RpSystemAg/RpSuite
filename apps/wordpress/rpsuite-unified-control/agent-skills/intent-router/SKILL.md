# Intent Router

Kind: control
Suite compatibility: 2.0.0
Skill Registry: 1.0.0

## Scope
Control/acceleration behavior for **intent-router**. This is model-side guidance for ChatGPT only; it is never a backend execution router. It changes selection, evidence, risk, verification, recovery, context, or cost/latency behavior without replacing canonical workflow bodies.

## Method
Use this skill only as model-side reasoning guidance for ChatGPT. ChatGPT may use it to reason about selection, evidence, risk, verification, recovery, context or cost/latency, then ChatGPT selects the exact runtime, capability/workflow and operation and encodes them in structured IR. RpSuite must not use this skill, `objective` text, fuzzy/nearest-action matching or catalog ranking to make an execution choice. The `Hot Arsenal` is catalog-only and is not executable routing input. Explicit catalog/schema inspection is allowed before execution when ChatGPT needs contract details. Require current evidence for time-sensitive claims and preserve provenance, contradictions, unknowns, risk boundaries and negative success.

## Verification
Verify the selected operation and final state separately. ChatGPT chooses any semantic follow-up or verification action. RpSuite may continue only the same technical handle/job/task or perform technical postcondition checks already declared by the selected contract. Never treat queued/running/degraded child work as success, and never learn a reusable procedure from a failed-only or degraded trajectory.


## RpSuite Sole Semantic Orchestrator execution
ChatGPT is the sole semantic orchestrator. Before execution, ChatGPT determines the user intent, runtime/executor, domain, entity, exact operation or explicitly selected workflow, targets, arguments, mode/constraints and verification plan. New work is submitted as an authoritative structured `prstudio_command` Command IR. `objective`, `goal`, `prompt`, `query` or other natural-language text may accompany the command only as audit/context and MUST NOT be used by RpSuite to choose or substitute a runtime, capability, workflow, action, mutation mode, verification action or next semantic step.

If ChatGPT lacks an exact capability, workflow or argument contract, it explicitly inspects the relevant catalog/schema before execution and then constructs the exact IR itself. RpSuite validates, lowers and executes the operation already selected by ChatGPT. Automatic recovery is limited to technical recovery of that same operation (for example reconnect, lease/idempotent retry, polling the same job or selector resolution inside the same Browser primitive). An unresolved or invalid structured command fails closed and returns evidence/error to ChatGPT; RpSuite does not reinterpret the objective or choose another operation.

## Native WordPress context invariants

- Do not ask the user for the active theme stylesheet/slug. RpSuite resolves an omitted theme target, `active`, `current`, `tema attivo` or `tema corrente` with WordPress `get_stylesheet()`; this correctly selects a child theme when active.
- Do not use Jetpack, Desktop Commander, Remote Desktop or Browser merely to discover WordPress facts already resident in RpSuite (site URL, active theme, installed plugins, WooCommerce state, native paths).
- For native theme/file mutations, remain on the WordPress/filesystem executor. Use Browser only for rendered-page observation/verification or an external UI that has no native executor.
- If a relative theme file path such as `functions.php`, `woocommerce/...` or `assets/...` is supplied, anchor it to the resolved active stylesheet automatically.
