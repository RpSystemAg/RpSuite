---
name: rpsuite-continuity
description: Resume RpSuite/RpConnector job and browser task identities across polling, timeout, disconnection, recovery and different chats without duplicate mutations.
---
# RpSuite task continuity

Preserve the exact `job_id`, `task_id`, `correlation_id`, target and executor returned by RpConnector. Resume only with `next_action` or the appropriate status/job tool for the *original* handle. Poll after the provider's `poll_after_ms`; do not flood a waiting queue and do not invent a completed state. If the polling budget is exhausted, leave a concrete pending handle for continuation.

For a catalog workflow, preserve the returned workflow request_id. In a new chat with the same authorized RpSuite connection, call prstudio_recover with operation=workflow_status and args.request_id. Use workflow_resume with the returned request_id to continue; preserve the read_only value shown for an originally read-only workflow. Report the exact workflow state and the number of completed phases. If the checkpoint is unavailable, report that state and do not silently start a replacement.

Distinguish admission, dispatch, execution, terminality and independent verification. The gateway can report `ok:true,status:pending` with a Browser task still `queued`; that is pending, not successful navigation. `preflight` with `simulation:true` has performed no effect.

When `job_store_unavailable` or `gateway_job_capacity` occurs, do not clear gateway state, tokens, secrets or production receipts. Diagnose with a read-only route, preserve original job handles, identify active versus terminal jobs and require receipt integrity before any operational compaction. Do not create fresh mutations as a recovery shortcut.

Do not trust a client-supplied owner. Authenticated task identity must be established server-side and checked on readback. Never relabel a forbidden task as a missing task to bypass authorization. Legacy ownerless task readback needs an explicit migration policy, not an anonymous bypass.

Browser disconnected, WordPress available and gateway alive are independent facts. Do not infer one from another. If RpConnector is not mounted, state that limitation and preserve handles; do not silently redirect to another provider. Report terminal error details and the next safe action.

## Time-budgeted completion for simple reports

For short read-only reports, use a 3–5 minute *target*, not an endless recovery cycle. After one grounded alternate provider attempt, provide the best independently verified partial report and clear blockers, retaining handles for future continuation. This policy is not a hard system timeout and must not be represented as one. While pending, provide meaningful user-visible findings promptly; do not substitute repeated updates for a terminal report.

## App reauthentication and uncertain jobs
If the ChatGPT tool wrapper returns `UNAUTHORIZED` or explicitly requests reauthentication, the current App call cannot establish gateway health or queue state. Preserve the same App binding and any original job handle. After the account owner reauthenticates, verify read-only gateway capacity and capability discovery before resuming. Reconcile previously dispatched work via its original handle. A public anonymous 401 and healthy OAuth metadata do not establish the state of the authenticated connection.

## Product SEO skill across chats

Use prstudio_command operation=seo.product.skill with read_only=true and args={action:audit, product_id} for an explicitly identified reference product. Pass args.compact=true to obtain a short receipt when the user needs a handoff. Offer handoff.prompt before ending the chat. In a new chat with the same connection, use handoff.arguments (action=status with the exact request_id) to read the saved audit without repeating it. Call action=register with that request_id only when the user authorized registration. Read back with args={action:read} and execute the stored audit with args={action:run, product_id}. Registration changes the skill registry only. Media metadata and original file presence are not visual review. Use the actual image blocks for visual review and separate browser evidence for keyword research.

## Browser actions across gateway jobs

Invoke the required diagnostic via `prstudio_command` with `read_only:true` and the exact operation `browser.studio.page_health`, `browser.studio.debug_capture`, `browser.studio.inspect_element`, `browser.studio.responsive_matrix` or `browser.studio.site_scan`. Pass `args.url` to create a suite tab or the `args.tab_id` returned in this lane. Set `args.reload:true` to include a reload or `args.query` to identify an element. Continue the original job and reuse the returned tab ID without waiting for any panel selection.

Look for reusable procedures near the start of repeated multistep work. Search and describe the canonical resident workflow with `prstudio_workflow`, then run its ID with `prstudio_command(operation_kind="workflow")`. Use the authorized resident capability registry and the original workflow receipt; do not assume workstation filesystem, process, or custom workflow execution is available.

For a browser interaction, first bind a suite-owned tab and its lane. Use `browser_observation_bundle` with `include_screenshot:true` for rendered evidence and visible controls. If the page has a loading view, overlay or closed search control, wait for the relevant readiness signal or open the observed control, then observe again before typing. For sensitive or authenticated pages, keep operations in the existing authorized browser lane.

For paginated browser evidence, reuse the exact continuation fields returned by the resident browser operation. On a changed snapshot or target, discard incomplete pages and acquire a fresh observation. Require an actual delivered image for visual review; a path alone is not visual evidence.

Keep a stable explicit `objective` for the browser sequence. Dispatch the next interactive step only after the previous outer gateway job reaches a terminal state via `prstudio_job`. If an older receipt names `prstudio_job_get`, use the public `prstudio_job` with the original `job_id`. A terminal inner Browser task can precede completion of the outer job. Verify the action from its receipt and an independent browser read when needed.

If the gateway returns `prstudio_active_work_requires_verification`, preserve the rejected job, its task ID if present, and the reported `work_id`. Read the original job, task or work to settle its effect. If the new attempt was explicitly rejected before any browser dispatch, and the former work has finished, submit the exact authorized action once with a stable objective and a deduplication key for that logical attempt. If a task was dispatched or the outcome is uncertain, reconcile it before proceeding. Preserve other active work and its verification.

Use the returned `prstudio_recover(operation="finalize_redirect", work_id=ORIGINAL_WORK_ID)` to reconcile the Rank Math row and the public first-hop status and `Location`. If the original checkpoint lacks a captured target, reuse the `redirect_id`, `source_path`, `destination` and `http_status` from the original write receipt as `args`.

For WordPress image pixels, call `prstudio_command(operation="media.image.read", read_only=true)` with `args.attachment_id`. Use the original by default and identify a preview explicitly when the original exceeds the inline budget. For screenshot and media review require both `image_delivery.available:true` and a visible MCP image block. Read the typed failure reason when pixel delivery is incomplete.
