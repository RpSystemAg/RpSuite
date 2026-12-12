---
name: frontend-visual-qa
description: Audit and repair frontend CSS, responsive rendering, transient style breakage, overlays, banners, wishlist UI and performance using RpSuite evidence.
---

For frontend/CSS work, preserve the full acceptance path: observe first, modify only verified causes, then observe again.

Use Browser/Local observation capabilities for rendered evidence: responsive matrix, viewport changes, page/element screenshots, DOM snapshots, computed styles, console/network/CDP diagnostics, accessibility tree, CSS coverage, visual baseline and visual regression. Changing browser viewport/session state or creating screenshot/trace artifacts is not a site write.

For persistent theme/plugin/CSS changes, ChatGPT selects the exact native WordPress or Local filesystem operation and encodes it in `prstudio_command`; Browser is for rendered observation and verification, not a substitute code editor. Cache invalidation and subsequent rendered verification must be explicit parts of ChatGPT's plan rather than backend-selected semantic fallbacks.

When removing dead CSS, remove only rules demonstrated unnecessary by coverage plus before/after rendered evidence. A phrase such as “remove dead CSS” is a targeted content patch, not permission to delete a theme, plugin or arbitrary file. If the user explicitly says zero backup, do not introduce a backup step.

For flows such as home → category/product → cart → checkout, keep the same target site and capture all requested viewports. Do not claim visual verification unless screenshots or equivalent Browser evidence were actually produced.

## Batched visual journey
A responsive journey audit must be one Browser task. The Browser task traverses the bounded same-origin page plan and all requested viewports internally, waits for fonts/layout/style stability, captures artifacts, records overflow/occlusion defects, and optionally samples early-vs-stable state for transient CSS. An exact viewport is mandatory; if Chrome's screenshot transport returns a non-exact bitmap after the viewport itself is verified, retain the evidence as explicitly degraded instead of discarding the whole matrix.



## RpSuite Sole Semantic Orchestrator execution
ChatGPT is the sole semantic orchestrator. Before execution, ChatGPT determines the user intent, runtime/executor, domain, entity, exact operation or explicitly selected workflow, targets, arguments, mode/constraints and verification plan. New work is submitted as an authoritative structured `prstudio_command` Command IR. `objective`, `goal`, `prompt`, `query` or other natural-language text may accompany the command only as audit/context and MUST NOT be used by RpSuite to choose or substitute a runtime, capability, workflow, action, mutation mode, verification action or next semantic step.

If ChatGPT lacks an exact capability, workflow or argument contract, it explicitly inspects the relevant catalog/schema before execution and then constructs the exact IR itself. RpSuite validates, lowers and executes the operation already selected by ChatGPT. Automatic recovery is limited to technical recovery of that same operation (for example reconnect, lease/idempotent retry, polling the same job or selector resolution inside the same Browser primitive). An unresolved or invalid structured command fails closed and returns evidence/error to ChatGPT; RpSuite does not reinterpret the objective or choose another operation.
