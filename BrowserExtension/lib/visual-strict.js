export const VISUAL_STRICT_MODE = "visual_strict";

const ALLOWED = new Set([
  "agent_status",
  "ensure_page",
  "open_tab",
  "close_tab",
  "list_tabs",
  "navigate",
  "reload",
  "history",
  "verify_url",
  "native_input",
  "scroll",
  "screenshot",
  "viewport",
  "visual_baseline",
  "compare_visual_baseline",
  "wait_load",
  "wait_url",
]);

const ALIASES = new Map([
  ["browser_screenshot", "screenshot"],
  ["browser_scroll", "scroll"],
  ["browser_navigate", "navigate"],
  ["browser_reload", "reload"],
  ["browser_back", "history"],
  ["browser_forward", "history"],
  ["browser_viewport", "viewport"],
  ["create_visual_baseline", "visual_baseline"],
  ["compare_visual_baseline", "compare_visual_baseline"],
]);

export function canonicalVisualStrictOperation(operation) {
  const raw = String(operation || "").trim();
  return ALIASES.get(raw) || raw;
}

export function allowedInVisualStrict(operation) {
  return ALLOWED.has(canonicalVisualStrictOperation(operation));
}

export function assertVisualStrictOperation(operation) {
  const canonical = canonicalVisualStrictOperation(operation);
  if (allowedInVisualStrict(canonical)) return canonical;
  const error = new Error(`Operation ${String(operation || "unknown")} is forbidden in visual_strict mode.`);
  error.code = "VISUAL_STRICT_BLOCKED";
  error.details = {
    operation: String(operation || ""),
    canonicalOperation: canonical,
    mode: VISUAL_STRICT_MODE,
    domFallback: false,
  };
  throw error;
}

export function visualStrictCapabilityDescriptor() {
  return Object.freeze({
    supported: true,
    mode: VISUAL_STRICT_MODE,
    failClosed: true,
    domFallback: false,
    evaluateFallback: false,
    accessibilityFallback: false,
    pageTextFallback: false,
    allowedPrimitives: [
      "screenshot", "pointer_coordinates", "keyboard", "scroll_wheel", "navigate",
      "reload", "back", "forward", "viewport", "visual_readback", "visual_baseline",
    ],
    forbiddenInterpretationPrimitives: [
      "dom", "evaluate", "javascript", "querySelector", "html_extract",
      "accessibility_tree", "page_text", "browser_extract",
    ],
  });
}
