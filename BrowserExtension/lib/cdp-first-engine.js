// RpSuite Browser Engine v3 — CDP-first identity helpers.
// Pure helpers live here so element identity/re-grounding policy can be
// regression-tested without a Chrome runtime.

export const CDP_FIRST_ENGINE_VERSION = "3.0.0";
export const CDP_REGISTRY_SCHEMA_VERSION = "rpsuite.cdp-element-registry.v1";
export const CDP_REGISTRY_MAX_TABS = 12;
export const CDP_REGISTRY_MAX_REFS_PER_TAB = 768;
export const CDP_REGISTRY_TTL_MS = 10 * 60 * 1000;

const clean = (value = "") => String(value || "").replace(/\s+/g, " ").trim();
const cleanLower = (value = "") => clean(value).toLowerCase();
const safeToken = (value = "") => clean(value).replace(/[^A-Za-z0-9_-]+/g, "_").replace(/^_+|_+$/g, "").slice(0, 48) || "root";

export function makeCdpElementRef({ tabId, documentEpoch, frameKey = "root", backendDOMNodeId } = {}) {
  const tab = Math.max(0, Number(tabId || 0));
  const epoch = Math.max(0, Number(documentEpoch || 0));
  const backend = Math.max(0, Number(backendDOMNodeId || 0));
  if (!tab || !epoch || !backend) return "";
  return `cdp_t${tab}_d${epoch}_f${safeToken(frameKey)}_b${backend}`;
}

export function parseCdpElementRef(ref = "") {
  const value = String(ref || "");
  const match = /^cdp_t(\d+)_d(\d+)_f([A-Za-z0-9_-]+)_b(\d+)$/.exec(value);
  if (!match) return null;
  return {
    ref: value,
    tabId: Number(match[1]),
    documentEpoch: Number(match[2]),
    frameKey: String(match[3]),
    backendDOMNodeId: Number(match[4]),
  };
}

export function isCdpElementRef(ref = "") {
  return Boolean(parseCdpElementRef(ref));
}

export function semanticFingerprint(descriptor = {}) {
  const attrs = descriptor.attributes && typeof descriptor.attributes === "object" ? descriptor.attributes : {};
  return [
    cleanLower(descriptor.role),
    cleanLower(descriptor.accessibleName),
    cleanLower(descriptor.text),
    cleanLower(descriptor.label),
    cleanLower(descriptor.tag),
    cleanLower(descriptor.inputType),
    cleanLower(descriptor.fieldName),
    cleanLower(descriptor.href || attrs.href),
    cleanLower(descriptor.context),
  ].join("|");
}

export function descriptorCompatible(expected = {}, candidate = {}) {
  const role = cleanLower(expected.role);
  const candidateRole = cleanLower(candidate.role);
  if (role && candidateRole && role !== candidateRole) return false;
  const tag = cleanLower(expected.tag);
  const candidateTag = cleanLower(candidate.tag);
  if (tag && candidateTag && tag !== candidateTag) return false;
  const inputType = cleanLower(expected.inputType);
  const candidateInputType = cleanLower(candidate.inputType);
  if (inputType && candidateInputType && inputType !== candidateInputType) return false;
  const href = clean(expected.href || expected.attributes?.href);
  const candidateHref = clean(candidate.href || candidate.attributes?.href);
  if (href && candidateHref && href !== candidateHref) return false;
  return true;
}

export function exactSemanticSignal(expected = {}, candidate = {}) {
  const expectedName = cleanLower(expected.accessibleName || expected.name);
  const candidateName = cleanLower(candidate.accessibleName || candidate.name);
  const expectedText = cleanLower(expected.text);
  const candidateText = cleanLower(candidate.text);
  const expectedLabel = cleanLower(expected.label);
  const candidateLabel = cleanLower(candidate.label);
  if (expectedName && candidateName && expectedName === candidateName) return true;
  if (expectedText && candidateText && expectedText === candidateText) return true;
  if (expectedLabel && candidateLabel && expectedLabel === candidateLabel) return true;
  const href = clean(expected.href || expected.attributes?.href);
  const candidateHref = clean(candidate.href || candidate.attributes?.href);
  return Boolean(href && candidateHref && href === candidateHref);
}

// Fail-closed selector for re-grounding. `ranked` uses semantic-ranking.js row
// shape ({target,score,semanticStrength}). A rebind is accepted only when the
// strongest candidate is structurally compatible, has a strong exact semantic
// signal and is not closely shadowed by a second equivalent candidate.
export function chooseUniqueRebindCandidate(expected = {}, ranked = [], { minimumScore = 170, minimumSemanticStrength = 0.82 } = {}) {
  const top = ranked?.[0] || null;
  if (!top?.target || Number(top.score || 0) < minimumScore) return { ok: false, reason: "rebind_candidate_too_weak" };
  if (!descriptorCompatible(expected, top.target)) return { ok: false, reason: "rebind_structural_mismatch" };
  const exact = exactSemanticSignal(expected, top.target);
  const strong = Number(top.semanticStrength || 0) >= minimumSemanticStrength;
  if (!exact && !strong) return { ok: false, reason: "rebind_semantic_identity_weak" };
  const runner = ranked?.[1] || null;
  if (runner?.target && descriptorCompatible(expected, runner.target)) {
    const runnerExact = exactSemanticSignal(expected, runner.target);
    const closeScore = Math.abs(Number(top.score || 0) - Number(runner.score || 0)) <= 18;
    const runnerStrong = Number(runner.semanticStrength || 0) >= minimumSemanticStrength;
    if (closeScore && (runnerExact || runnerStrong)) return { ok: false, reason: "rebind_ambiguous" };
  }
  return { ok: true, target: top.target, score: Number(top.score || 0), semanticStrength: Number(top.semanticStrength || 0), reason: exact ? "exact_semantic_rebind" : "strong_semantic_rebind" };
}

export function normalizePersistentDescriptor(descriptor = {}) {
  const box = descriptor.boundingBox && typeof descriptor.boundingBox === "object" ? descriptor.boundingBox : null;
  return {
    targetRef: String(descriptor.targetRef || ""),
    tabId: Number(descriptor.tabId || 0),
    targetId: String(descriptor.targetId || ""),
    documentEpoch: Number(descriptor.documentEpoch || 0),
    documentKey: String(descriptor.documentKey || ""),
    frameId: String(descriptor.frameId ?? ""),
    frameKey: String(descriptor.frameKey || "root"),
    cdpSessionId: String(descriptor.cdpSessionId || ""),
    backendDOMNodeId: Number(descriptor.backendDOMNodeId || 0),
    nodeId: Number(descriptor.nodeId || 0),
    role: clean(descriptor.role),
    accessibleName: clean(descriptor.accessibleName),
    text: clean(descriptor.text).slice(0, 1000),
    label: clean(descriptor.label).slice(0, 1000),
    context: clean(descriptor.context).slice(0, 1000),
    tag: cleanLower(descriptor.tag),
    inputType: cleanLower(descriptor.inputType),
    fieldName: clean(descriptor.fieldName).slice(0, 300),
    href: clean(descriptor.href).slice(0, 4000),
    selector: clean(descriptor.selector).slice(0, 4000),
    clickable: Boolean(descriptor.clickable),
    focusable: Boolean(descriptor.focusable),
    contentEditable: Boolean(descriptor.contentEditable),
    disabled: Boolean(descriptor.disabled),
    ariaHidden: Boolean(descriptor.ariaHidden),
    inViewport: descriptor.inViewport !== false,
    inTopLayer: Boolean(descriptor.inTopLayer),
    inDialog: Boolean(descriptor.inDialog),
    boundingBox: box ? {
      x: Number(box.x || 0), y: Number(box.y || 0), width: Number(box.width || 0), height: Number(box.height || 0),
      pageX: Number(box.pageX ?? box.x ?? 0), pageY: Number(box.pageY ?? box.y ?? 0),
    } : null,
    source: String(descriptor.source || "cdp_first"),
    fingerprint: semanticFingerprint(descriptor),
    capturedAt: Number(descriptor.capturedAt || Date.now()),
    exposedAt: Number(descriptor.exposedAt || 0),
    reboundAt: Number(descriptor.reboundAt || 0),
  };
}

export function pruneRegistryState(state = {}, now = Date.now()) {
  const tabs = state?.tabs && typeof state.tabs === "object" ? state.tabs : {};
  const rows = Object.entries(tabs)
    .map(([tabId, tab]) => [tabId, tab])
    .filter(([, tab]) => now - Number(tab?.updatedAt || tab?.capturedAt || 0) <= CDP_REGISTRY_TTL_MS)
    .sort((a, b) => Number(b[1]?.updatedAt || 0) - Number(a[1]?.updatedAt || 0))
    .slice(0, CDP_REGISTRY_MAX_TABS);
  const prunedTabs = {};
  for (const [tabId, tab] of rows) {
    const refs = tab?.refs && typeof tab.refs === "object" ? tab.refs : {};
    const prunedRefs = Object.fromEntries(Object.entries(refs)
      .sort((a, b) => Number(b[1]?.exposedAt || 0) - Number(a[1]?.exposedAt || 0) || Number(b[1]?.capturedAt || b[1]?.reboundAt || 0) - Number(a[1]?.capturedAt || a[1]?.reboundAt || 0))
      .slice(0, CDP_REGISTRY_MAX_REFS_PER_TAB));
    prunedTabs[tabId] = { ...tab, refs: prunedRefs };
  }
  return { schema: CDP_REGISTRY_SCHEMA_VERSION, updatedAt: now, tabs: prunedTabs };
}
