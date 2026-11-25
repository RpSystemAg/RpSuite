# RpSuite Local-First Runtime — 2026-09-23

RpSuite no longer requires a client-side ChatGPT plugin ZIP for normal operation. The ChatGPT app connects to the stable MCP endpoint `/wp-json/prstudio-unified/v1/mcp`.

## Runtime ownership

- **WordPress peer**: MCP/OAuth/pairing, resident routing, WordPress/WooCommerce facts and mutations, durable server state.
- **Local Core**: local filesystem/process/shell/provider execution when the existing Local Core runtime owns the work. The supplied Local Core executable remains version 2.0.0 because its source project is not present in the supplied archive.
- **Browser peer**: rendered evidence, responsive matrices, screenshots, DOM/CDP diagnostics and signed-in UI.

The six former portable-plugin skills (`rpsuite-control-plane`, `durable-continuation`, `browser-agent-operations`, `frontend-visual-qa`, `local-core-operations`, `wordpress-native-ops`) are now part of the resident WordPress skill registry. They do not need to be supplied by ChatGPT.

## Visual workflow

A complex visual repair request is intentionally phase-bounded:

1. **Observe** — one Browser task batches the bounded same-origin page journey and all requested viewports.
2. **Patch** — one consolidated native WordPress/filesystem mutation containing only verified causes.
3. **Verify** — one Browser task repeats the same page/viewport evidence.

Internal page traversal, viewport changes, screenshots and checkpoints must not become separate model-visible tool calls. Pending Browser tasks preserve their task ID and expose `poll_after_ms`/`not_before`; rapid polling and duplicate task creation are forbidden by the resident policy.

## Screenshot policy

The viewport is verified from the rendered page (`innerWidth`/`innerHeight`). The Browser waits for document/font/style/layout stability before stable evidence. Exact screenshot bitmap dimensions are preferred; if Chrome must downgrade the screenshot transport while the viewport itself remains verified, the artifact is retained and explicitly marked `degraded` instead of aborting the entire responsive audit.

Transient CSS diagnostics can sample early-vs-stable layout state. Wishlist probing is limited to a safe header/drawer toggle and records occluded close controls, including the covering element and z-index evidence; cleanup is attempted after the probe.

Dead CSS must not be removed on intuition alone: use coverage/evidence plus before/after rendered verification.

## Standalone gateway pre-compactor
The generated gateway front controller loads the bundled gateway pre-compactor before the microkernel. It is fail-open, uses the gateway lock, bounds legacy state before the main parser, emits no persistent log, and scalar-guards malformed legacy status fields. Product version remains 2.0.0.
