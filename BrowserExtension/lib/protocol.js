// RpSuite Browser commands compile to deterministic resident CDP steps. Official Playwright is an explicitly requested compatibility lane and is never selected automatically.
import { validateCdpCommand } from "./policy.js";
import { normalizeResponsiveMatrixViewports } from "./responsive-contract.js";
import { isSensitiveRuntimeContractAction } from "./runtime-capabilities.js";
import { canonicalRegistryAction } from "../generated/browser-action-canonical-map.js";

export const TASK_STATUS = Object.freeze({
  QUEUED: "queued",
  LEASED: "leased",
  RUNNING: "running",
  COMPLETED: "completed",
  FAILED: "failed",
  CANCELLED: "cancelled",
  EXPIRED: "expired",
});

export function createRuntimeState(task) {
  return {
    taskId: task.task_uuid,
    leaseToken: task.lease_token,
    jobUuid: String(task.job_uuid || ""),
    objectiveId: String(task.objective_id || task.job_uuid || task.task_uuid || ""),
    idempotencyKey: String(task.idempotency_key || ""),
    action: task.action,
    objective: String(task.objective || ""),
    arguments: task.arguments || {},
    stepIndex: Number(task.step_index || 0),
    checkpoint: task.checkpoint || { last_completed_step: -1 },
    tabId: task.checkpoint?.last_result?.tabId || null,
    startedAt: Date.now(),
    remoteHostType: String(task.remote_host_type || task.remoteHostType || "") || null,
    remoteIssuer: String(task.remote_issuer || "") || null,
  };
}

export function resumableState(saved, serverTask) {
  const serverHostType = String(serverTask.remote_host_type || serverTask.remoteHostType || "") || null;
  const serverIssuer = String(serverTask.remote_issuer || "") || null;
  // Task UUIDs are only unique within a control plane. Never merge persisted
  // execution state across different issuers merely because the UUID
  // string happens to be the same.
  const incomingJob = String(serverTask.job_uuid || "");
  const incomingObjective = String(serverTask.objective_id || incomingJob || "");
  const incomingIdempotency = String(serverTask.idempotency_key || "");
  // A reused task UUID is not enough to authorize a checkpoint from a
  // different owner, host, job, objective or idempotency scope.
  // Missing saved identity is a mismatch, not a wildcard. An old snapshot
  // must never transplant uncertain mutations into a newly claimed job.
  if (!saved || saved.taskId !== serverTask.task_uuid
    || (serverHostType && saved.remoteHostType !== serverHostType)
    || (serverIssuer && saved.remoteIssuer !== serverIssuer)
    || (incomingJob && saved.jobUuid !== incomingJob)
    || (incomingObjective && saved.objectiveId !== incomingObjective)
    || (incomingIdempotency && saved.idempotencyKey !== incomingIdempotency)) {
    return createRuntimeState(serverTask);
  }
  // An explicit server step_index=0 is authoritative. Truthiness here would
  // incorrectly resurrect a locally saved nonzero step and skip work.
  const serverStep = serverTask.step_index;
  const selectedStep = serverStep === undefined || serverStep === null ? saved.stepIndex : serverStep;
  const validStep = Number.isSafeInteger(Number(selectedStep)) && Number(selectedStep) >= 0;
  const serverResult = serverTask.checkpoint?.last_result;
  return {
    ...saved,
    leaseToken: serverTask.lease_token,
    remoteHostType: serverHostType || saved.remoteHostType || null,
    remoteIssuer: serverIssuer || saved.remoteIssuer || null,
    jobUuid: incomingJob || saved.jobUuid || "",
    objectiveId: incomingObjective || saved.objectiveId || serverTask.task_uuid || "",
    idempotencyKey: incomingIdempotency || saved.idempotencyKey || "",
    objective: String(serverTask.objective || saved.objective || ""),
    stepIndex: validStep ? Number(selectedStep) : 0,
    checkpoint: serverTask.checkpoint ?? saved.checkpoint,
    tabId: serverResult && Object.hasOwn(serverResult, "tabId") ? serverResult.tabId : saved.tabId,
  };
}

export function restoreBrowserFlowResults(checkpoint, stepCount, nextStep) {
  const receipt = checkpoint?.last_result;
  if (receipt?.flow !== true || receipt.stepCount !== stepCount || !Array.isArray(receipt.results)) return [];
  const rows = [];
  let previous = -1;
  for (const row of receipt.results) {
    if (!Number.isSafeInteger(row?.index) || row.index <= previous || row.index >= stepCount
        || !/^[a-f0-9]{64}$/.test(row.step_digest || "") || !row.result || typeof row.result !== "object" || Array.isArray(row.result)) return [];
    previous = row.index;
    if (row.index < nextStep) rows.push(row);
  }
  return rows;
}

function tabArg(args) {
  return Number(args.tab_id || args.tabId || 0) || undefined;
}

export function normalizeUrlForEvidence(value) {
  const raw = String(value || "").trim();
  if (!raw) return "";
  try {
    const url = new URL(raw);
    url.username = "";
    url.password = "";
    url.hostname = url.hostname.toLowerCase();
    if ((url.protocol === "https:" && url.port === "443") || (url.protocol === "http:" && url.port === "80")) url.port = "";
    return url.href;
  } catch {
    return raw;
  }
}

const MAX_URL_REGEX_PATTERN_LENGTH = 256;
const MAX_URL_REGEX_SUBJECT_LENGTH = 8192;
const MAX_URL_REGEX_QUANTIFIERS = 8;
const URL_REGEX_CLASSES = Object.freeze({ d: /[0-9]/, w: /[A-Za-z0-9_]/, s: /\s/ });
const URL_REGEX_ESCAPES = Object.freeze({ "0": "\0", b: "\b", f: "\f", n: "\n", r: "\r", t: "\t", v: "\v" });

function urlRegexLiteral(value, index) {
  return { literal: value, index, matches: character => character === value };
}

function urlRegexCharacter(pattern, index, end, inClass = false) {
  const first = pattern[index++];
  if (first !== "\\") return urlRegexLiteral(first, index);
  if (index >= end) return { error: "unterminated_escape_or_class" };
  const escaped = pattern[index++];
  if (/[1-9]/.test(escaped) || (escaped === "0" && /[0-9]/.test(pattern[index] || ""))) {
    return { error: "backreference_forbidden" };
  }
  if (!inClass && (escaped === "b" || escaped === "B")) return { error: "word_boundary_unsupported" };
  const characterClass = URL_REGEX_CLASSES[escaped.toLowerCase()];
  if (characterClass) {
    const negated = escaped === escaped.toUpperCase();
    return { index, matches: character => characterClass.test(character) !== negated };
  }
  const size = { x: 2, u: 4, c: 1 }[escaped] || 0;
  if (!size) return urlRegexLiteral(URL_REGEX_ESCAPES[escaped] ?? escaped, index);
  const suffix = pattern.slice(index, index + size);
  if (suffix.length !== size || index + size > end
    || !(escaped === "c" ? /^[A-Za-z]$/.test(suffix) : /^[0-9a-f]+$/i.test(suffix))) {
    return { error: "invalid_character_escape" };
  }
  const code = escaped === "c" ? suffix.charCodeAt(0) % 32 : Number.parseInt(suffix, 16);
  return urlRegexLiteral(String.fromCharCode(code), index + size);
}

function urlRegexCharacterClass(pattern, index, end) {
  const negated = pattern[index] === "^";
  if (negated) index++;
  const members = [];
  while (index < end && pattern[index] !== "]") {
    const first = urlRegexCharacter(pattern, index, end, true);
    if (first.error) return first;
    index = first.index;
    if (pattern[index] !== "-" || index + 1 >= end || pattern[index + 1] === "]") {
      members.push(first.matches);
      continue;
    }
    const last = urlRegexCharacter(pattern, index + 1, end, true);
    if (last.error) return last;
    index = last.index;
    if (first.literal === undefined || last.literal === undefined) {
      // In the non-Unicode JavaScript dialect, a dash adjacent to a class
      // escape is a literal rather than a range.
      members.push(first.matches, last.matches, character => character === "-");
      continue;
    }
    if (first.literal > last.literal) return { error: "invalid_character_range" };
    members.push(character => first.literal <= character && character <= last.literal);
  }
  if (index >= end) return { error: "unterminated_escape_or_class" };
  return { index: index + 1, matches: character => members.some(member => member(character)) !== negated };
}

function parseUserUrlRegex(patternInput) {
  const pattern = String(patternInput || "");
  if (!pattern || pattern.length > MAX_URL_REGEX_PATTERN_LENGTH) return { safe: false, reason: pattern ? "pattern_too_large" : "empty_pattern" };
  if (!pattern.startsWith("^") || !pattern.endsWith("$")) return { safe: false, reason: "full_url_anchors_required" };
  const end = pattern.length - 1;
  const atoms = [];
  let quantifiers = 0;
  let unbounded = 0;
  for (let i = 1; i < end;) {
    const ch = pattern[i];
    if (ch === "(" || ch === ")" || ch === "|") return { safe: false, reason: "group_or_alternation_forbidden" };
    if ("^$*+?{}".includes(ch)) return { safe: false, reason: "unexpected_regex_operator" };
    const atom = ch === "[" ? urlRegexCharacterClass(pattern, i + 1, end)
      : ch === "." ? { index: i + 1, matches: character => !/[\n\r\u2028\u2029]/.test(character) }
      : urlRegexCharacter(pattern, i, end);
    if (atom.error) return { safe: false, reason: atom.error };
    i = atom.index;
    let min = 1;
    let max = 1;
    const operator = pattern[i];
    if (operator === "*" || operator === "+") {
      min = operator === "*" ? 0 : 1;
      max = Infinity;
      unbounded += 1;
      if (unbounded > 1) return { safe: false, reason: "multiple_unbounded_quantifiers" };
      i++;
    } else if (operator === "?") {
      min = 0;
      i++;
    } else if (operator === "{") {
      const close = pattern.indexOf("}", i + 1);
      if (close < 0) return { safe: false, reason: "invalid_bounded_quantifier" };
      const body = pattern.slice(i + 1, close);
      const match = /^(\d{1,3})(?:,(\d{1,3}))?$/.exec(body);
      if (!match) return { safe: false, reason: "unbounded_or_invalid_brace_quantifier" };
      min = Number(match[1]);
      max = match[2] === undefined ? min : Number(match[2]);
      if (max < min || max > 128) return { safe: false, reason: "bounded_quantifier_too_large" };
      i = close + 1;
    }
    if ("*+?{".includes(operator || "$")) {
      quantifiers += 1;
      if (pattern[i] === "?") { i++; quantifiers++; }
    }
    if (quantifiers > MAX_URL_REGEX_QUANTIFIERS) return { safe: false, reason: "too_many_quantifiers" };
    atoms.push({ matches: atom.matches, min, max });
  }
  return { safe: true, reason: "safe_subset", atoms };
}

export function assessUserUrlRegex(patternInput) {
  const { safe, reason } = parseUserUrlRegex(patternInput);
  return { safe, reason };
}

export function testUserUrlRegex(actualInput, patternInput) {
  const actual = String(actualInput || "");
  if (actual.length > MAX_URL_REGEX_SUBJECT_LENGTH) return { matched: false, safe: false, reason: "subject_too_large" };
  const { safe, reason, atoms } = parseUserUrlRegex(patternInput);
  if (!safe) return { matched: false, safe, reason };
  const size = actual.length + 1;
  let reachable = new Uint8Array(size);
  reachable[0] = 1;
  for (const { matches, min, max } of atoms) {
    const prefix = new Uint16Array(size + 1);
    for (let i = 0; i < size; i++) prefix[i + 1] = prefix[i] + reachable[i];
    const next = new Uint8Array(size);
    let matchingSince = 0;
    for (let i = 0; i < size; i++) {
      if (i > 0 && !matches(actual[i - 1])) matchingSince = i;
      const first = Math.max(matchingSince, i - max);
      const last = i - min;
      if (first <= last && prefix[last + 1] !== prefix[first]) next[i] = 1;
    }
    reachable = next;
  }
  return { matched: reachable[actual.length] === 1, safe, reason };
}

export function matchLiteralWildcard(actualInput, patternInput) {
  const actual = String(actualInput || "");
  const pattern = String(patternInput || "");
  if (!pattern.includes("*")) return actual === pattern;
  const parts = pattern.split("*");
  let cursor = 0;
  if (parts[0] && !actual.startsWith(parts[0])) return false;
  cursor = parts[0].length;
  for (let i = 1; i < parts.length - 1; i += 1) {
    if (!parts[i]) continue;
    const at = actual.indexOf(parts[i], cursor);
    if (at < 0) return false;
    cursor = at + parts[i].length;
  }
  const last = parts.at(-1) || "";
  if (last) {
    const at = actual.indexOf(last, cursor);
    if (at < 0 || (!pattern.endsWith("*") && !actual.endsWith(last))) return false;
  }
  return true;
}

export function compareUrlEvidence(actualInput, expectedInput) {
  const actual = String(actualInput || "").trim();
  const expected = String(expectedInput || "").trim();
  const normalizedActual = normalizeUrlForEvidence(actual);
  const normalizedExpected = normalizeUrlForEvidence(expected);
  if (!expected) return { actual, expected, normalizedActual, normalizedExpected, matched: false, matchStrategy: "missing_expected_url" };
  if (expected.startsWith("/") && expected.endsWith("/") && expected.length > 2) {
    const regex = testUserUrlRegex(actual, expected.slice(1, -1));
    return { actual, expected, normalizedActual, normalizedExpected, matched: regex.matched, matchStrategy: regex.safe ? "regular_expression" : "unsafe_regular_expression", regexSafetyReason: regex.reason };
  }
  if (expected.includes("*")) {
    const matched = matchLiteralWildcard(actual, expected) || matchLiteralWildcard(normalizedActual, expected);
    return { actual, expected, normalizedActual, normalizedExpected, matched, matchStrategy: "anchored_wildcard" };
  }
  let expectedIsAbsolute = false;
  try { expectedIsAbsolute = ["http:", "https:"].includes(new URL(expected).protocol); } catch { /* substring contract below */ }
  const matched = expectedIsAbsolute ? normalizedActual === normalizedExpected : actual.includes(expected);
  return { actual, expected, normalizedActual, normalizedExpected, matched, matchStrategy: expectedIsAbsolute ? "normalized_exact" : "literal_substring" };
}


export function canonicalBrowserAction(action) {
  const value = canonicalRegistryAction(String(action || "").trim());
  if (!value) return value;
  if (value === "browser_batch") return "playwright_flow";
  // Viewport aliases are part of the public compatibility contract. They must
  // never fall through to a WordPress/native operation or trigger capability
  // discovery merely because the caller used a common UI verb.
  if (["resize", "set_viewport_size", "set_viewport", "viewport", "browser_viewport"].includes(value)) return "playwright_set_viewport";
  if (value === "puppeteer_screenshot") return "screenshot";
  if (value === "puppeteer_screenshot_element") return "playwright_screenshot_element";
  if (value === "puppeteer_new_page") return "playwright_new_page";
  if (value === "puppeteer_page_screenshot") return "screenshot";
  if (value.startsWith("puppeteer_")) return `playwright_${value.slice("puppeteer_".length)}`;
  return value;
}


// RpSuite Browser is an executor, not a semantic planner. Human-language parsing
// intentionally does not exist here: ChatGPT/model supplies an exact action/intent.

export function compileBrowserCommand(command = {}) {
  const input = command && typeof command === "object" && !Array.isArray(command) ? command : {};
  if (Array.isArray(input.commands) && input.commands.length) {
    const steps = [];
    const nodes = [];
    for (let index = 0; index < input.commands.length; index += 1) {
      const child = input.commands[index] || {};
      const compiled = compileBrowserCommand(child);
      const childSteps = compiled.action === "playwright_flow"
        ? (compiled.arguments.steps || [])
        : actionToSteps(compiled.action, compiled.arguments || {});
      steps.push(...childSteps);
      // Browser UI mutations are intentionally resident and sequential: each
      // DOM state may depend on the previous step, but ChatGPT is not re-entered.
      nodes.push({ id: `n${index}`, index, depends_on: index ? [`n${index - 1}`] : [], action: compiled.action });
    }
    return {
      compiled: true,
      compiler: "rpsuite-2.0.0",
      action: "playwright_flow",
      arguments: { steps: validateCustomSteps(steps) },
      dag: { nodes, waves: nodes.map((node) => [node.id]), parallelizable_waves: 0 },
      singleExecutionPlane: true,
      normalDiscoveryRoundTrips: 0,
    };
  }

  const domain = String(input.domain || "").trim().toLowerCase();
  let operation = String(input.operation || "").trim().toLowerCase().replace(/[\s-]+/g, "_");
  let facet = String(input.facet || "").trim().toLowerCase().replace(/[\s-]+/g, "_");
  if (domain === "browser" && ["resize", "set_viewport_size", "set_viewport"].includes(operation)) { operation = "viewport"; if (!facet) facet = "set"; }
  if (domain === "browser" && operation === "viewport" && !facet) facet = "set";
  let intent = String(input.intent || "").trim().toLowerCase();
  if (!intent && domain === "browser" && operation) {
    const specialized = facet ? `browser.${operation}.${facet}` : "";
    intent = specialized || `browser.${operation}`;
  }
  if (!intent && input.action) intent = String(input.action).trim().toLowerCase();
  const args = input.args && typeof input.args === "object" && !Array.isArray(input.args) ? { ...input.args } : {};
  const targets = Array.isArray(input.targets) ? input.targets : input.target !== undefined ? [input.target] : [];
  const firstTarget = targets.length ? targets[0] : undefined;
  const objective = String(input.objective || input.request || "").trim();
  if (!intent && !String(input.action || "").trim()) {
    const error = new Error("orchestrator_structure_required: browser executor requires exact action/intent or domain=browser + operation");
    error.code = "orchestrator_structure_required";
    error.objectiveContextPresent = Boolean(objective);
    throw error;
  }
  const profile = /^browser\.(history|bookmarks|downloads)\.([a-z_]+)$/.exec(intent);
  if (profile) {
    const operations = { history: ['search','visits','add','delete_url'], bookmarks: ['children','get','search','create','update','move','remove'], downloads: ['search','status','start','pause','resume','cancel'] };
    if (!operations[profile[1]].includes(profile[2])) throw new Error('profile_operation_unsupported');
    return { compiled: true, compiler: 'rpsuite-2.0.0', action: 'playwright_flow', arguments: { steps: validateCustomSteps([{ type: 'profile_' + profile[1], operation: profile[2], args }]) }, singleExecutionPlane: true };
  }
  const routes = {
    "browser.navigate": "playwright_goto",
    "browser.open": "playwright_new_page",
    "browser.reload": "playwright_reload",
    "browser.back": "playwright_go_back",
    "browser.forward": "playwright_go_forward",
    "browser.click": "playwright_click",
    "browser.right_click": "playwright_click",
    "browser.double_click": "playwright_double_click",
    "browser.tap": "playwright_tap",
    "browser.hover": "playwright_hover",
    "browser.focus": "playwright_focus",
    "browser.blur": "playwright_blur",
    "browser.fill": "playwright_fill",
    "browser.type": "playwright_type",
    "browser.press": "playwright_press",
    "browser.select": "playwright_select_option",
    "browser.select_text": "playwright_select_text",
    "browser.check": "playwright_check",
    "browser.uncheck": "playwright_uncheck",
    "browser.extract": "playwright_content",
    "browser.screenshot": "screenshot",
    "browser.screenshot_element": "playwright_screenshot_element",
    "browser.scroll": "playwright_scroll",
    "browser.wait": "playwright_wait_for_selector",
    "browser.wait_url": "playwright_wait_for_url",
    "browser.batch": "playwright_flow",
    "browser.tabs.list": "playwright_list_pages",
    "browser.tabs.create": "playwright_new_page",
    "browser.tabs.switch": "playwright_list_pages",
    "browser.tabs.close": "playwright_close_page",
    "browser.tabs.adopt": "playwright_adopt_tabs",
    "browser.find": "playwright_find_elements",
    "browser.snapshot": "playwright_locator_snapshot",
    "browser.dom.snapshot": "playwright_dom_snapshot",
    "browser.accessibility.snapshot": "playwright_accessibility_snapshot",
    "browser.observation": "playwright_observation_bundle",
    "browser.upload": "playwright_upload_file",
    "browser.pdf": "playwright_pdf",
    "browser.dialog.accept": "playwright_dialog_accept",
    "browser.dialog.dismiss": "playwright_dialog_dismiss",
    "browser.viewport.set": "playwright_set_viewport",
    "browser.resize": "playwright_set_viewport",
    "browser.set_viewport_size": "playwright_set_viewport",
    "browser.device.emulate": "playwright_emulate_device",
    "browser.render.environment": "playwright_render_environment",
    "browser.network.report": "playwright_network_idle_report",
    "browser.console.report": "playwright_console_report",
    "browser.errors.report": "playwright_page_errors",
    "browser.drag": "playwright_drag_and_drop",
    "browser.geolocation.set": "playwright_set_geolocation",
    "browser.locale.set": "playwright_set_locale",
    "browser.timezone.set": "playwright_set_timezone",
    "browser.offline.set": "playwright_set_offline",
    "browser.trace.start": "playwright_start_trace",
    "browser.trace.stop": "playwright_stop_trace",
    "browser.har.start": "playwright_start_har",
    "browser.har.stop": "playwright_stop_har",
    "browser.responsive.matrix": "playwright_responsive_matrix",
    "browser.crawl.links": "playwright_link_crawl",
    "browser.crawl.sitemap": "playwright_sitemap_crawl",
    "browser.lighthouse": "playwright_lighthouse_audit",
    "browser.baseline.audit": "playwright_baseline_audit",
    "browser.audit.baseline": "playwright_baseline_audit",
    "browser.baseline.visual": "create_visual_baseline",
    "browser.visual_baseline.create": "create_visual_baseline",
    "browser.service_workers": "playwright_service_workers",
    "browser.accessibility.scan": "playwright_accessibility_scan",
    "browser.vitals": "playwright_core_web_vitals",
    "browser.verify.url": "verify_url",
    "browser.evaluate": "playwright_evaluate",
    "browser.cdp": "playwright_cdp_send",
    "browser.pointer.sequence": "playwright_pointer_sequence",
    "browser.keyboard.sequence": "playwright_keyboard_sequence",
  };
  let action = routes[intent] || canonicalBrowserAction(input.action || intent);
  if (!action || action === "prstudio_command") throw new Error(`rpsuite_browser_ir_unsupported:${intent || "missing"}`);

  // Route-specific defaults are technical lowering of the structured operation
  // selected by ChatGPT/model; they never select a different semantic operation.
  if (intent === "browser.right_click" && !args.button) args.button = "right";
  if (intent === "browser.tabs.switch") {
    args.activate = true;
    if (firstTarget !== undefined && !args.tab_id && !args.tabId) args.tab_id = Number(firstTarget);
  }

  if (["playwright_goto", "playwright_new_page"].includes(action) && firstTarget !== undefined && !args.url) args.url = String(firstTarget);
  if (["playwright_click", "playwright_double_click", "playwright_hover", "playwright_focus", "playwright_fill", "playwright_type", "playwright_press", "playwright_select_option", "playwright_check", "playwright_uncheck", "playwright_screenshot_element", "playwright_wait_for_selector"].includes(action) && firstTarget !== undefined && !args.selector && !args.target_ref && !args.targetRef) args.selector = String(firstTarget);
  if (action === "playwright_content" && firstTarget !== undefined && !args.selector) args.selector = String(firstTarget);
  if (action === "playwright_flow") {
    const raw = Array.isArray(args.steps) ? args.steps : [];
    return { compiled: true, compiler: "rpsuite-2.0.0", action, arguments: { ...args, steps: validateCustomSteps(raw) }, singleExecutionPlane: true, normalDiscoveryRoundTrips: 0 };
  }
  return { compiled: true, compiler: "rpsuite-2.0.0", action, arguments: args, singleExecutionPlane: true, normalDiscoveryRoundTrips: 0 };
}

function selectorArgs(args) {
  return {
    tabId: tabArg(args),
    targetRef: args.target_ref || args.targetRef || "",
    selector: args.selector || "",
    selectorType: args.selector_type || args.selectorType || "auto",
    text: args.text || "",
    role: args.role || "",
    name: args.name || args.accessible_name || "",
    label: args.label || "",
    xpath: args.xpath || "",
    coordinates: args.coordinates || null,
    captureId: args.capture_id || args.captureId || "",
    coordinateSpace: args.coordinate_space || args.coordinateSpace || "",
    expectedUrl: args.expected_url || args.expectedUrl || "",
    expectedOrigin: args.expected_origin || args.expectedOrigin || "",
    postcondition: args.postcondition || args.verify || null,
  };
}

const CUSTOM_STEP_TYPES = new Set([
  "profile_history", "profile_bookmarks", "profile_downloads", "agent_status", "ensure_page", "open_tab", "close_tab", "list_tabs", "navigate", "reload", "history",
  "wait_load", "wait_url", "wait_selector", "click", "tap", "hover", "focus", "blur", "fill", "type_text", "press", "javascript_exec",
  "select", "select_text", "check", "extract_text", "dom_snapshot", "page_snapshot", "computed_styles", "scroll",
  "accessibility_snapshot", "screenshot", "screenshot_element", "pdf", "network_report", "console_report", "page_errors", "headers",
  "cdp", "emulation", "service_workers", "accessibility_scan", "core_web_vitals", "capture_baseline",
  "compare_baseline", "visual_assert", "verify_pixel", "verify_dom", "dialog", "ocr", "search_console",
  "verify_url", "contract_action", "native_input", "observation_bundle", "find_elements", "social_snapshot", "adopt_tabs", "release_lane_tabs", "local_studio", "wait",
  "perception_frame",
  "webmcp_discover",
  "webmcp_invoke",
  "design_audit",
  "motion_audit",
  "autonomous_agent_disabled",
]);


const BATCH_ACTION_TYPE_ALIASES = Object.freeze({
  playwright_new_page: "open_tab",
  playwright_goto: "navigate",
  playwright_reload: "reload",
  playwright_go_back: "history",
  playwright_go_forward: "history",
  playwright_click: "click",
  playwright_double_click: "click",
  playwright_hover: "hover",
  playwright_focus: "focus",
  playwright_blur: "blur",
  playwright_fill: "fill",
  playwright_type: "type_text",
  playwright_press: "press",
  playwright_select_option: "select",
  playwright_select_text: "select_text",
  playwright_check: "check",
  playwright_uncheck: "check",
  playwright_content: "extract_text",
  playwright_dom_snapshot: "dom_snapshot",
  playwright_locator_snapshot: "observation_bundle",
  playwright_find_elements: "find_elements",
  playwright_accessibility_snapshot: "accessibility_snapshot",
  playwright_screenshot_page: "screenshot",
  playwright_screenshot_element: "screenshot_element",
  playwright_scroll: "scroll",
  playwright_wait_for_selector: "wait_selector",
  playwright_wait_for_url: "wait_url",
  playwright_wait_for_load_state: "wait_load",
  playwright_tap: "tap",
  playwright_evaluate: "javascript_exec",
  playwright_cdp_send: "cdp",
  playwright_upload_file: "contract_action",
  playwright_set_input_files: "contract_action",
  playwright_drag_and_drop: "contract_action",
  playwright_dialog_accept: "dialog",
  playwright_dialog_dismiss: "dialog",
  playwright_pointer_sequence: "native_input",
  playwright_keyboard_sequence: "native_input",
  playwright_list_pages: "list_tabs",
});

function normalizeCustomStepInput(input = {}) {
  if (!input || typeof input !== "object" || Array.isArray(input)) return input;
  if (input.type) return { ...input };
  const requested = canonicalBrowserAction(input.action || input.operation || "");
  if (!requested) return { ...input };
  const args = input.arguments && typeof input.arguments === "object" && !Array.isArray(input.arguments)
    ? input.arguments
    : input.args && typeof input.args === "object" && !Array.isArray(input.args)
      ? input.args
      : {};
  const directType = CUSTOM_STEP_TYPES.has(requested) ? requested : BATCH_ACTION_TYPE_ALIASES[requested];
  if (!directType) return { ...input };
  const step = { ...args, ...input, type: directType };
  delete step.operation; delete step.arguments; delete step.args;
  if (requested === "playwright_double_click") step.clickCount = Number(step.clickCount || 2);
  if (requested === "playwright_go_back") step.direction = "back";
  if (requested === "playwright_go_forward") step.direction = "forward";
  if (requested === "playwright_uncheck") step.checked = false;
  if (requested === "playwright_evaluate") { step.script = String(step.expression ?? step.script ?? step.source ?? step.code ?? step.function ?? ""); step.risk = "identity"; }
  if (requested === "playwright_cdp_send") { step.method = step.method || args.method; step.params = step.params || args.params || {}; }
  if (requested === "playwright_dialog_accept") step.accept = true;
  if (requested === "playwright_dialog_dismiss") step.accept = false;
  if (requested === "playwright_pointer_sequence") { step.mode = "pointer_sequence"; step.events = step.events || step.sequence || []; }
  if (requested === "playwright_keyboard_sequence") { step.mode = "keyboard_sequence"; step.events = step.events || step.sequence || []; }
  if (["playwright_upload_file", "playwright_set_input_files", "playwright_drag_and_drop"].includes(requested)) {
    step.type = "contract_action"; step.action = requested; step.args = { ...args };
  } else {
    delete step.action;
  }
  return step;
}

function boundedTimeout(value, fallback = 30000, max = 120000) {
  const candidate = Number(value ?? fallback);
  return Math.max(0, Math.min(max, Number.isFinite(candidate) ? candidate : fallback));
}

export function validateCustomSteps(steps = []) {
  if (!Array.isArray(steps) || !steps.length) throw new Error("custom_steps_required");
  if (steps.length > 250) throw new Error("custom_steps_limit_exceeded");
  const serialized = JSON.stringify(steps);
  if (serialized.length > 1_000_000) throw new Error("custom_steps_payload_too_large");
  return steps.map((input, index) => {
    if (!input || typeof input !== "object" || Array.isArray(input)) throw new Error(`custom_step_invalid:${index}`);
    const normalized = normalizeCustomStepInput(input);
    const step = { ...normalized, tabId: normalized.tabId || normalized.tab_id };
    if (!CUSTOM_STEP_TYPES.has(String(step.type || ""))) throw new Error(`custom_step_type_forbidden:${step.type || "missing"}`);
    if (step.type === "contract_action" && isSensitiveRuntimeContractAction(step.action)) {
      step.risk = "identity"; // identity-sensitive telemetry; callers cannot downgrade the classification.
    }
    if (step.type === "cdp") {
      const decision = validateCdpCommand(step.method, step.params || {}, "raw");
      if (!decision.ok) throw new Error(`${decision.code}:${decision.method}`);
    }
    if (["wait", "wait_load", "wait_url", "wait_selector"].includes(step.type)) {
      if (step.type === "wait") step.ms = boundedTimeout(step.ms, 1000, 60000);
      else step.timeoutMs = boundedTimeout(step.timeoutMs ?? step.timeout, 30000, 120000);
    }
    if (step.url && String(step.url).length > 8192) throw new Error(`custom_step_url_too_long:${index}`);
    return step;
  });
}

function pagePreparation(args = {}) {
  const url = String(args.url || args.expected_url || args.expectedUrl || "").trim();
  if (!url || tabArg(args)) return [];
  if (args.new_tab || args.newTab) {
    return [{
      type: "open_tab",
      url,
      expectedFinalUrl: args.expected_final_url || "",
      active: true,
      waitUntil: args.wait_until || "interactive",
      timeoutMs: boundedTimeout(args.timeout_ms ?? args.timeout, 45000, 120000),
    }];
  }
  return [{
    type: "ensure_page",
    url,
    expectedOrigin: args.expected_origin || args.expectedOrigin || "",
    expectedUrl: url,
    expectedFinalUrl: args.expected_final_url || "",
    waitUntil: args.wait_until || "interactive",
    timeoutMs: boundedTimeout(args.timeout_ms ?? args.timeout, 45000, 120000),
  }];
}

function observationArgs(args = {}) {
  return { selector: args.selector || '', frameId: args.frame_id ?? args.frameId ?? 0,
    maxBytes: args.max_bytes ?? args.maxBytes ?? 64000, maxChars: args.max_chars ?? args.maxChars ?? 24000,
    maxItems: args.max_items ?? args.maxItems ?? 60, offset: args.offset ?? 0,
    interactiveOffset: args.interactive_offset ?? args.interactiveOffset ?? 0,
    expectedFingerprint: args.expected_fingerprint ?? args.expectedFingerprint ?? '',
    observationMode: args.observation_mode ?? args.observationMode ?? 'full',
    baseGeneration: args.base_generation ?? args.baseGeneration ?? '' };
}

export function actionToSteps(action, args = {}) {
  action = canonicalBrowserAction(action);
  if (action === "prstudio_command") {
    const compiled = compileBrowserCommand(args || {});
    if (compiled.action === "playwright_flow") return validateCustomSteps(compiled.arguments.steps || []);
    return actionToSteps(compiled.action, compiled.arguments || {});
  }
  // High-reasoning fast path: one model decision can hand a bounded sequence
  // to the resident Browser Agent. Execution remains local and sequential; the
  // model is re-entered only after the flow completes or genuinely needs new
  // interpretation. This reuses the existing step validator and executor.
  if (action === "playwright_flow") return validateCustomSteps(args.steps || []);
  if (["browserking_agent_prompt", "browser_agent_prompt", "agent_prompt"].includes(action)) return [{ type: "autonomous_agent_disabled", legacyAction: action }];
  if (Array.isArray(args.steps)) throw new Error("custom_steps_disabled_rpsuite_2_0_0");
  if (action.startsWith("search_console_")) {
    return [{ type: "search_console", mode: action.replace("search_console_", ""), ...args }];
  }
  if ((action === "playwright_screenshot_page" || action === "screenshot") && args.ocr) {
    return [{ type: "ocr", tabId: tabArg(args), language: args.ocr_language || "ita+eng" }];
  }

  if (action === "playwright_render_environment" || (action === "playwright_emulate_media" && args.mode === "render_environment")) {
    const tabId = tabArg(args);
    const steps = [{ type: "emulation", tabId, command: "render_environment", value: args }];
    if (args.capture === true) steps.push({ type: "screenshot", tabId, format: "png" });
    return steps;
  }
  if (action === "playwright_emulate_media" && args.mode === "inspect_pseudo_state") {
    return [{ type: "emulation", tabId: tabArg(args), command: "inspect_pseudo_state", value: {
      ...selectorArgs(args), pseudoStates: args.pseudo_states, properties: args.properties,
    } }];
  }
  const s = selectorArgs(args);
  // Other action routes must not validate viewport arguments eagerly.
  const viewportSpec = action === "playwright_set_viewport"
    ? normalizeResponsiveMatrixViewports({ viewport: (args.viewport && typeof args.viewport === "object" && !Array.isArray(args.viewport)) ? args.viewport : args })[0]
    : null;
  const direct = {
    playwright_status: [{ type: "agent_status" }],
    playwright_evaluate: [{ type: "javascript_exec", tabId: tabArg(args), ...observationArgs(args), resultRef: args.result_ref || args.resultRef || '', script: String(args.expression ?? args.script ?? args.source ?? args.code ?? args.function ?? ""), timeoutMs: boundedTimeout(args.timeout_ms ?? args.timeout, 30000, 120000), risk: "identity", postcondition: args.postcondition || args.verify || null }],
    playwright_new_page: [{ type: "open_tab", url: args.url || "about:blank", expectedOrigin: args.expected_origin || "", expectedFinalUrl: args.expected_final_url || "", waitUntil: args.wait_until || "interactive", timeoutMs: boundedTimeout(args.timeout_ms ?? args.timeoutMs ?? args.timeout, 45000, 120000) }],
    playwright_close_page: [{ type: "close_tab", tabId: tabArg(args) }],
    playwright_list_pages: [{ type: "list_tabs", tabId: tabArg(args), activate: Boolean(args.activate) }],
    playwright_adopt_tabs: [{ type: "adopt_tabs", tabIds: args.tab_ids || [], origin: args.origin || "", urlContains: args.url_contains || "", titleContains: args.title_contains || "", limit: Number(args.limit || 5), laneId: args._prstudio_lane_id || args.lane_id || "" }],
    playwright_release_lane_tabs: [{ type: "release_lane_tabs", laneId: args._prstudio_lane_id || args.lane_id || "" }],
    local_studio_run: [{ type: "local_studio", tabId: tabArg(args), operation: args.operation || "status", payload: args.payload || args, laneId: args._prstudio_lane_id || args.lane_id || "" }],
    playwright_goto: [{ type: "navigate", tabId: tabArg(args), url: args.url, expectedOrigin: args.expected_origin || "", expectedFinalUrl: args.expected_final_url || "", waitUntil: args.wait_until || "interactive", timeoutMs: boundedTimeout(args.timeout_ms ?? args.timeoutMs ?? args.timeout, 45000, 120000) }],
    playwright_reload: [{ type: "reload", tabId: tabArg(args), action: args.action ?? "reload", ignoreCache: args.ignore_cache === true }],
    playwright_go_back: [{ type: "history", direction: "back", tabId: tabArg(args) }],
    playwright_go_forward: [{ type: "history", direction: "forward", tabId: tabArg(args) }],
    playwright_wait_for_load_state: [{ type: "wait_load", tabId: tabArg(args), state: args.state || args.load_state || "complete",
      timeoutMs: boundedTimeout(args.timeout_ms ?? args.timeoutMs ?? args.timeout, 30000, 120000),
      quietMs: args.quiet_ms, selector: args.selector || args.ready_selector || "" }],
    playwright_wait_for_url: [{ type: "wait_url", tabId: tabArg(args), url: args.url || args.pattern || "", timeoutMs: boundedTimeout(args.timeout_ms ?? args.timeoutMs ?? args.timeout, 30000, 120000) }],
    playwright_wait_for_selector: [{ type: "wait_selector", ...s, condition: args.wait_condition, expectedText: args.expected_text,
      timeoutMs: boundedTimeout(args.timeout_ms ?? args.timeoutMs ?? args.timeout, 30000, 120000) }],
    // button and clickCount reach the input layer, which has always supported
    // them. Without this a right click (context menu) and a triple click
    // (select a field's whole value before replacing it) were unreachable.
    playwright_click: [{ type: "click", ...s, risk: args.risk, button: args.button || "left", clickCount: args.click_count || args.clickCount || 1 }],
    playwright_double_click: [{ type: "click", ...s, clickCount: 2, risk: args.risk }],
    playwright_hover: [{ type: "hover", ...s }],
    playwright_focus: [{ type: "focus", ...s }],
    playwright_blur: [{ type: "blur", ...s }],
    playwright_fill: [{ type: "fill", ...s, value: args.value ?? args.text ?? "" }],
    playwright_type: [{ type: "type_text", ...s, value: args.text ?? "", append: true }],
    playwright_press: [{ type: "press", ...s, key: args.key }],
    playwright_pointer_sequence: [{ type: "native_input", mode: "pointer_sequence", tabId: tabArg(args), events: args.events || args.sequence || [], captureId: args.capture_id || args.captureId || "", coordinateSpace: args.coordinate_space || args.coordinateSpace || "", postcondition: args.postcondition || args.verify || null }],
    playwright_keyboard_sequence: [{ type: "native_input", mode: "keyboard_sequence", tabId: tabArg(args), events: args.events || args.sequence || [], postcondition: args.postcondition || args.verify || null }],
    playwright_select_option: [{ type: "select", ...s, value: args.value ?? args.values ?? args.label ?? "" }],
    playwright_select_text: [{ type: "select_text", ...s, text: args.text ?? args.value ?? "" }],
    playwright_check: [{ type: "check", ...s, checked: true }],
    playwright_uncheck: [{ type: "check", ...s, checked: false }],
    playwright_scroll: [{ ...s, type: "scroll", tabId: tabArg(args), mode: args.mode, scrollLeft: args.scroll_left,
      scrollTop: args.scroll_top, x: Number(args.x || args.delta_x || 0), y: Number(args.y || args.delta_y || args.amount || 0),
      to: args.to || args.position || "", progressive: Boolean(args.progressive || args.to === "bottom") }],
    playwright_tap: [{ type: "tap", ...s, risk: args.risk }],
    playwright_content: [{ type: "extract_text", ...s, ...observationArgs(args), selector: args.selector || "body" }],
    playwright_locator_snapshot: [{ type: "page_snapshot", tabId: tabArg(args), ...observationArgs(args), includeInteractive: true }],
    playwright_dom_snapshot: [{ type: "dom_snapshot", tabId: tabArg(args), ...observationArgs(args), view: args.view, properties: args.properties }],
    playwright_accessibility_snapshot: [{ type: "accessibility_snapshot", tabId: tabArg(args), ...observationArgs(args) }],
    playwright_screenshot_page: [{ annotate: args.annotate === true, maxMarks: args.max_marks, comparison: args.comparison, region: args.region || null, scale: args.scale ? Number(args.scale) : 0, type: "screenshot", tabId: tabArg(args), fullPage: Boolean(args.full_page), lazyLoad: args.lazy_load === true, format: args.format || "auto", quality: Number(args.quality ?? 82), maxPixels: Number(args.max_pixels || args.maxPixels || 28000000), exactViewport: Boolean(args.exact_viewport || args.exactViewport || args.viewport || args.width || args.height), expectedViewport: args.viewport || ((args.width && args.height) ? { width: Number(args.width), height: Number(args.height) } : null) }],
    playwright_screenshot_element: [{ type: "screenshot_element", ...s }],
    playwright_pdf: [{ type: "pdf", tabId: tabArg(args), landscape: args.landscape === true,
      printBackground: args.print_background !== false, scale: args.scale, margins: args.margins,
      header: args.header, footer: args.footer, maxPages: args.max_pages }],
    playwright_network_idle_report: [{ type: "network_report", tabId: tabArg(args), view: args.view, sampleMs: args.sample_ms, resourceId: args.resource_id, includeBytes: args.include_bytes === true }],
    playwright_console_report: [{ type: "console_report", tabId: tabArg(args) }],
    playwright_page_errors: [{ type: "page_errors", tabId: tabArg(args) }],
    playwright_find_elements: [{ type: "find_elements", tabId: tabArg(args), query: args.query || "", role: args.role || "", name: args.name || "", text: args.text || "", label: args.label || "", limit: args.limit || 20 }],
    playwright_observation_bundle: [{ type: "observation_bundle", tabId: tabArg(args), ...observationArgs(args), expectedUrl: args.expected_url || args.expectedUrl || args.url || args.target_url || args.targetUrl || "", expectedOrigin: args.expected_origin || args.expectedOrigin || "", includeScreenshot: (args.include_screenshot ?? args.includeScreenshot) !== false, includePageText: Boolean(args.include_page_text ?? args.includePageText), detail: String(args.detail || "compact"), visualComparison: args.visual_comparison || args.visualComparison || null, viewerOnly: Boolean(args.viewer_only ?? args.viewerOnly), objective: String(args.task_objective || args.objective || ""), zeroContext: Boolean(args.zero_context ?? args.zeroContext), continuationMode: String(args.continuation_mode || args.continuationMode || "") }],
    browser_observation_bundle: [{ type: "observation_bundle", tabId: tabArg(args), ...observationArgs(args), expectedUrl: args.expected_url || args.expectedUrl || args.url || args.target_url || args.targetUrl || "", expectedOrigin: args.expected_origin || args.expectedOrigin || "", includeScreenshot: Boolean(args.include_screenshot ?? args.includeScreenshot), includePageText: Boolean(args.include_page_text ?? args.includePageText), detail: String(args.detail || "compact"), visualComparison: args.visual_comparison || args.visualComparison || null }],
    playwright_social_snapshot: [{ type: "social_snapshot", tabId: tabArg(args), includeScreenshot: Boolean(args.include_screenshot ?? args.includeScreenshot) }],
    social_snapshot: [{ type: "social_snapshot", tabId: tabArg(args), includeScreenshot: Boolean(args.include_screenshot ?? args.includeScreenshot) }],
    playwright_dialog_accept: [{ type: "dialog", tabId: tabArg(args), accept: true, promptText: args.prompt_text || "" }],
    playwright_dialog_dismiss: [{ type: "dialog", tabId: tabArg(args), accept: false }],
    playwright_set_geolocation: [{ type: "emulation", tabId: tabArg(args), command: "geolocation", value: { latitude: Number(args.latitude), longitude: Number(args.longitude), accuracy: Number(args.accuracy || 1) } }],
    playwright_set_locale: [{ type: "emulation", tabId: tabArg(args), command: "locale", value: args.locale }],
    playwright_set_timezone: [{ type: "emulation", tabId: tabArg(args), command: "timezone", value: args.timezone || args.timezone_id }],
    playwright_set_user_agent: [{ type: "emulation", tabId: tabArg(args), command: "user_agent", value: args.user_agent || args.value }],
    playwright_set_viewport: [{ type: "emulation", tabId: tabArg(args), command: "viewport", value: viewportSpec }],
    playwright_set_color_scheme: [{ type: "emulation", tabId: tabArg(args), command: "media", value: { colorScheme: args.color_scheme || args.scheme || args.value || "light" } }],
    playwright_set_reduced_motion: [{ type: "emulation", tabId: tabArg(args), command: "media", value: { reducedMotion: args.reduced_motion || args.value || "reduce" } }],
    playwright_set_offline: [{ type: "emulation", tabId: tabArg(args), command: "offline", value: Boolean(args.offline ?? args.value) }],
    playwright_set_extra_headers: [{ type: "emulation", tabId: tabArg(args), command: "headers", value: args.headers || {} }],
    playwright_emulate_media: [{ type: "emulation", tabId: tabArg(args), command: "media", value: args }],
    playwright_emulate_device: [{ type: "emulation", tabId: tabArg(args), command: "device", value: args }],
    playwright_throttle_cpu: [{ type: "emulation", tabId: tabArg(args), command: "cpu", value: Number(args.rate || 1) }],
    playwright_throttle_network: [{ type: "emulation", tabId: tabArg(args), command: "network", value: args }],
    playwright_cdp_send: [{ type: "cdp", tabId: tabArg(args), method: args.method, params: args.params || {} }],
    playwright_service_workers: [{ type: "service_workers", tabId: tabArg(args) }],
    playwright_accessibility_scan: [{ type: "accessibility_scan", tabId: tabArg(args) }],
    playwright_core_web_vitals: [{ type: "core_web_vitals", tabId: tabArg(args), view: args.view, sampleMs: args.sample_ms }],
    playwright_visual_assert: [{ type: "visual_assert", tabId: tabArg(args), expected: args.expected || args.baseline || "" }],
    playwright_capture_baseline: [{ type: "capture_baseline", tabId: tabArg(args), name: args.name || "default", fullPage: args.full_page !== false, lazyLoad: args.lazy_load === true, exactViewport: Boolean(args.exact_viewport || args.exactViewport || args.viewport || args.width || args.height), expectedViewport: args.viewport || ((args.width && args.height) ? { width: Number(args.width), height: Number(args.height) } : null) }],
    playwright_compare_baseline: [{ type: "compare_baseline", tabId: tabArg(args), name: args.name || "default" }],
    playwright_verify_dom_change: [{ type: "verify_dom", tabId: tabArg(args), expected: args.expected || args }],
    playwright_verify_pixel_change: [{ type: "verify_pixel", tabId: tabArg(args), expected: args.expected || args }],
    screenshot: [{ type: "screenshot", tabId: tabArg(args), fullPage: Boolean(args.full_page), lazyLoad: args.lazy_load === true, format: args.format || "auto", quality: Number(args.quality ?? 82), maxPixels: Number(args.max_pixels || args.maxPixels || 28000000) }],
    accessibility_tree: [{ type: "accessibility_snapshot", tabId: tabArg(args), ...observationArgs(args) }],
    dom_snapshot: [{ type: "dom_snapshot", tabId: tabArg(args), ...observationArgs(args) }],
    query_selector: [{ type: "page_snapshot", tabId: tabArg(args), ...observationArgs(args), includeInteractive: false }],
    computed_styles: [{ type: "computed_styles", ...s, properties: args.properties || [], view: args.view }],
    inspect: [{ type: "page_snapshot", tabId: tabArg(args), ...observationArgs(args), includeInteractive: true }],
    headers: [{ type: "headers", tabId: tabArg(args) }],
    network_log: [{ type: "network_report", tabId: tabArg(args) }],
    console_log: [{ type: "console_report", tabId: tabArg(args) }],
    verify_url: [{ type: "verify_url", tabId: tabArg(args), url: args.url || args.expected_url || "" }],
    verify_visual: [{ type: "page_snapshot", tabId: tabArg(args), ...observationArgs(args), includeInteractive: true }],
  };

  if (direct[action]) {
    if (action === "playwright_new_page") return direct[action];
    if (action === "playwright_goto" && !tabArg(args) && args.url) return pagePreparation(args);
    const prep = pagePreparation(args);
    const requestedViewport = args.viewport && typeof args.viewport === "object" && !Array.isArray(args.viewport) ? args.viewport : null;
    if (["playwright_screenshot_page", "screenshot", "playwright_capture_baseline"].includes(action) && requestedViewport) {
      const width = Number(requestedViewport.width || 0);
      const height = Number(requestedViewport.height || 0);
      if (!Number.isFinite(width) || !Number.isFinite(height) || width < 240 || height < 240 || width > 7680 || height > 7680) throw new Error("browser_viewport_invalid");
      const viewportStep = { type: "emulation", tabId: tabArg(args), command: "viewport", value: { width, height, deviceScaleFactor: Number(requestedViewport.deviceScaleFactor || requestedViewport.device_scale_factor || 1), mobile: Boolean(requestedViewport.mobile) }, verify: true };
      // A requested viewport is a verification contract, not a hint: aliases
      // such as `screenshot` must receive the same exact-pixel requirement as
      // playwright_screenshot_page and create_visual_baseline.
      const screenshotStep = { ...direct[action][0], exactViewport: true, expectedViewport: { width, height } };
      return [...prep, viewportStep, screenshotStep];
    }
    return prep.length ? [...prep, ...direct[action]] : direct[action];
  }
  if (action.startsWith("playwright_") || ["fetch", "create_visual_baseline", "visual_diff", "html_diff"].includes(action)) {
    if (["playwright_link_crawl", "playwright_sitemap_crawl"].includes(action)) return [{ type: "contract_action", action, args }];
    const prep = pagePreparation(args);
    return [...prep, { type: "contract_action", action, args, risk: isSensitiveRuntimeContractAction(action) ? "identity" : args.risk, postcondition: args.postcondition || args.verify || null }];
  }
  throw new Error(`browser_provider_action_unsupported:${action}`);
}
