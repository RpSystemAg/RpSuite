---
name: browser-agent-operations
description: Use the RpSuite Browser peer for signed-in UI, screenshots, DOM/CDP diagnostics, responsive testing and external web surfaces.
---

ChatGPT selects the Browser runtime when the task requires live rendered UI, screenshots, DOM/computed styles, CDP/network/console diagnostics, accessibility, visual regression, or an already signed-in external surface such as Search Console. Encode the exact Browser primitive and target in structured IR; the Browser peer does not interpret a natural-language objective.

Preserve target URL/origin and tab ownership. A URL path such as `/servizi/` is a web path, not a local filesystem path. Search Console or another named external provider must not be re-routed to local file search because the text contains words such as “search”.

Exact viewport work uses the dedicated viewport route and must verify the resulting inner viewport. Screenshot dimensions or `window.resizeTo` are not equivalent. Read-only site requests may still navigate, change viewport and produce screenshot/coverage/trace artifacts because those change runtime/artifact state, not persistent site state. Click/type/upload/evaluate remain potentially effectful and must follow the requested site-effect policy.


## RpSuite Sole Semantic Orchestrator execution
ChatGPT is the sole semantic orchestrator. Before execution, ChatGPT determines the user intent, runtime/executor, domain, entity, exact operation or explicitly selected workflow, targets, arguments, mode/constraints and verification plan. New work is submitted as an authoritative structured `prstudio_command` Command IR. `objective`, `goal`, `prompt`, `query` or other natural-language text may accompany the command only as audit/context and MUST NOT be used by RpSuite to choose or substitute a runtime, capability, workflow, action, mutation mode, verification action or next semantic step.

If ChatGPT lacks an exact capability, workflow or argument contract, it explicitly inspects the relevant catalog/schema before execution and then constructs the exact IR itself. RpSuite validates, lowers and executes the operation already selected by ChatGPT. Automatic recovery is limited to technical recovery of that same operation (for example reconnect, lease/idempotent retry, polling the same job or selector resolution inside the same Browser primitive). An unresolved or invalid structured command fails closed and returns evidence/error to ChatGPT; RpSuite does not reinterpret the objective or choose another operation.

## Session06 execution and completion contract

Use public `prstudio_capability_search` and `prstudio_capability_describe` for unknown IDs/schemas; `prstudio_tool_manual` supplies internal tool contracts. Select the exact operation yourself and submit structured `prstudio_command`; `objective` is audit text. A family such as `rpconnector_seo_manage` requires its exact `args.action`. Unknown subactions fail without substituting another entity or capability.

List Browser tabs with `domain=browser`, `entity=browser`, `operation=tabs`; preserve the returned `tab_id`. WordPress connected does not establish Browser online. Bind snapshot/find/input/readback to that exact tab. Pending requires the returned `next_action` for the same task/job after `poll_after_ms`/`not_before`; never resubmit the original mutation. Correct schema errors for the same operation without asking the user to translate the API. Navigation errors require actual URL, redirect/auth/network and readiness evidence. Read back any uncertain effect before retry.

SEO writes require an existing `post_id` and validated metadata. Verify Rank Math/Yoast native fields and public output, including social title/description/image, canonical and robots. The suite redirect map uses the native suite provider; it is not a claim of a Rank Math redirection-table write. Product creation is a separate exact operation requiring a nonempty explicit name. Do not route SEO or redirect data into product creation.

Tool discovery, connection status, HTTP 200, a screenshot and a pending ID are intermediate evidence. Continue authorized work to a verified terminal result. Report a concrete human-action blocker only when required by observed authentication/authorization or user-only access.
