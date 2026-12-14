/**
 * RpSuite 2.0.0 runtime resilience primitives.
 * Pure functions only: testable without Chrome and reusable by the service worker.
 */

function safeUrl(value) {
  try { return new URL(String(value || "")); } catch { return null; }
}

export function urlAffinityScore(tab = {}, options = {}) {
  const tabUrl = safeUrl(tab.url);
  const expectedOrigin = safeUrl(options.expectedOrigin || options.expected_origin);
  const expectedUrl = String(options.expectedUrl || options.expected_url || "").trim();
  const taskId = String(options.taskId || "");
  const laneId = String(options.laneId || options.lane_id || "");
  const lastTabId = Number(options.lastTabId || 0);
  let score = 0;

  if (laneId) {
    if (tab.laneId && String(tab.laneId) !== laneId) return Number.NEGATIVE_INFINITY;
    if (String(tab.laneId || "") === laneId) score += 240;
  }
  if (lastTabId && Number(tab.tabId) === lastTabId) score += 120;
  if (taskId && tab.taskId && String(tab.taskId) === taskId) score += 90;
  if (expectedOrigin) {
    if (!tabUrl || tabUrl.origin !== expectedOrigin.origin) return Number.NEGATIVE_INFINITY;
    score += 70;
  }
  if (expectedUrl) {
    const actual = String(tab.url || "");
    const expectedParsed = safeUrl(expectedUrl);
    if (expectedParsed && tabUrl) {
      // A target URL is a target, not an origin hint. Reusing wp-admin merely
      // because it shares the frontend origin caused screenshots/audits to run
      // against the wrong page while being reported as accepted.
      const normalize = (url) => {
        const copy = new URL(url.href);
        copy.hash = "";
        if ((copy.protocol === "https:" && copy.port === "443") || (copy.protocol === "http:" && copy.port === "80")) copy.port = "";
        return copy.href;
      };
      if (normalize(tabUrl) !== normalize(expectedParsed)) return Number.NEGATIVE_INFINITY;
      score += 90;
    } else if (actual === expectedUrl) score += 90;
    else return Number.NEGATIVE_INFINITY;
  }
  score += Math.min(20, Math.max(0, Math.floor(Number(tab.updatedAt || 0) / 1000) % 20));
  return score;
}

export function selectOwnedTabCandidate(tabs = [], options = {}) {
  const rows = Array.isArray(tabs) ? tabs.filter((tab) => Number(tab?.tabId || 0) > 0) : [];
  if (!rows.length) return { tabId: null, reason: "none", ambiguous: false };

  const expectedOrigin = String(options.expectedOrigin || options.expected_origin || "").trim();
  const expectedUrl = String(options.expectedUrl || options.expected_url || "").trim();
  const laneId = String(options.laneId || options.lane_id || "").trim();
  const lastTabId = Number(options.lastTabId || 0);
  const hasHint = Boolean(expectedOrigin || expectedUrl || lastTabId || options.taskId || laneId);

  if (!hasHint && rows.length === 1) {
    return { tabId: Number(rows[0].tabId), reason: "sole_owned_tab", ambiguous: false };
  }

  const ranked = rows
    .map((tab) => ({ tab, score: urlAffinityScore(tab, options) }))
    .filter((item) => Number.isFinite(item.score))
    .sort((a, b) => b.score - a.score || Number(b.tab.updatedAt || 0) - Number(a.tab.updatedAt || 0));
  if (!ranked.length) return { tabId: null, reason: "no_match", ambiguous: false };

  if (ranked.length > 1 && ranked[0].score === ranked[1].score && ranked[0].score < 100) {
    return { tabId: null, reason: "ambiguous", ambiguous: true, tabIds: ranked.map((item) => Number(item.tab.tabId)) };
  }
  if (!hasHint && ranked.length > 1) {
    return { tabId: null, reason: "ambiguous", ambiguous: true, tabIds: ranked.map((item) => Number(item.tab.tabId)) };
  }
  return { tabId: Number(ranked[0].tab.tabId), reason: "affinity", ambiguous: false, score: ranked[0].score };
}

function normalizedHeader(value) {
  return String(value || "")
    .normalize("NFD").replace(/[\u0300-\u036f]/g, "")
    .toLowerCase().replace(/[^a-z0-9%]+/g, " ").trim();
}

function metricKey(label) {
  const h = normalizedHeader(label);
  if (/^(click|clicks|clic|clics|clic totali|total clicks)$/.test(h) || h.includes("click")) return "clicks";
  if (h.includes("impression")) return "impressions";
  if (h === "ctr" || h.includes("ctr medio") || h.includes("average ctr")) return "ctr";
  if (h.includes("position") || h.includes("posizione")) return "position";
  if (h === "query" || h.includes("query di ricerca") || h.includes("search query") || h.includes("queries")) return "query";
  if (h === "page" || h === "pagina" || h.includes("pages") || h.includes("pagine")) return "page";
  if (h.includes("country") || h.includes("paese")) return "country";
  if (h.includes("device") || h.includes("dispositivo")) return "device";
  if (h === "date" || h.includes("data")) return "date";
  return "";
}

export function parseMetricNumber(value, kind = "") {
  if (typeof value === "number" && Number.isFinite(value)) return value;
  const raw = String(value ?? "").trim();
  if (!raw) return null;
  const percent = raw.includes("%");
  let clean = raw.replace(/\s/g, "").replace(/%/g, "");
  if (["clicks", "impressions"].includes(kind) && /^[-+]?\d{1,3}([.,]\d{3})+$/.test(clean)) {
    const integer = Number(clean.replace(/[.,]/g, ""));
    return Number.isFinite(integer) ? integer : null;
  }
  const comma = clean.lastIndexOf(",");
  const dot = clean.lastIndexOf(".");
  if (comma > dot) clean = clean.replace(/\./g, "").replace(",", ".");
  else if (dot > comma && comma >= 0) clean = clean.replace(/,/g, "");
  else if (comma >= 0) clean = clean.replace(",", ".");
  clean = clean.replace(/[^0-9+\-.eE]/g, "");
  const n = Number(clean);
  if (!Number.isFinite(n)) return null;
  if (kind === "ctr" && percent) return n / 100;
  return n;
}

export function normalizeMetricGrid(headers = [], rows = []) {
  const keys = headers.map(metricKey);
  const normalized = [];
  for (const row of rows || []) {
    const cells = Array.isArray(row) ? row : [];
    const item = {};
    cells.forEach((value, index) => {
      const key = keys[index];
      if (!key) return;
      if (["clicks", "impressions", "ctr", "position"].includes(key)) item[key] = parseMetricNumber(value, key);
      else item[key] = String(value ?? "").trim();
    });
    const metricCount = ["clicks", "impressions", "ctr", "position"].filter((key) => item[key] !== undefined && item[key] !== null).length;
    if (metricCount >= 2 || (metricCount >= 1 && (item.query || item.page))) normalized.push(item);
  }
  return normalized;
}

function normalizeApiRow(row, dimensions = []) {
  if (!row || typeof row !== "object" || Array.isArray(row)) return null;
  const out = {};
  const directMap = {
    clicks: "clicks", click: "clicks", impressions: "impressions", impression: "impressions",
    ctr: "ctr", position: "position", averagePosition: "position", average_position: "position",
    query: "query", page: "page", country: "country", device: "device", date: "date",
  };
  for (const [key, value] of Object.entries(row)) {
    const mapped = directMap[key] || metricKey(key);
    if (!mapped) continue;
    if (["clicks", "impressions", "ctr", "position"].includes(mapped)) out[mapped] = parseMetricNumber(value, mapped);
    else if (value !== null && value !== undefined) out[mapped] = String(value);
  }
  const keys = Array.isArray(row.keys) ? row.keys : Array.isArray(row.dimensions) ? row.dimensions : null;
  if (keys) {
    const dims = Array.isArray(dimensions) && dimensions.length ? dimensions : keys.length === 2 ? ["query", "page"] : keys.length === 1 ? ["query"] : [];
    keys.forEach((value, index) => {
      const key = metricKey(dims[index] || "") || String(dims[index] || "").trim();
      if (key) out[key] = String(value ?? "");
    });
  }
  const metricCount = ["clicks", "impressions", "ctr", "position"].filter((key) => out[key] !== undefined && out[key] !== null).length;
  return metricCount >= 2 || (metricCount >= 1 && (out.query || out.page)) ? out : null;
}

export function extractMetricRowsFromPayload(payload, dimensions = [], options = {}) {
  const maxNodes = Math.max(100, Math.min(50000, Number(options.maxNodes || 12000)));
  const rows = [];
  const queue = [payload];
  const seen = new Set();
  let nodes = 0;
  while (queue.length && nodes < maxNodes) {
    const value = queue.shift();
    nodes += 1;
    if (!value || typeof value !== "object") continue;
    if (seen.has(value)) continue;
    seen.add(value);
    if (Array.isArray(value)) {
      for (const item of value.slice(0, 5000)) queue.push(item);
      continue;
    }
    const row = normalizeApiRow(value, dimensions);
    if (row) rows.push(row);
    for (const child of Object.values(value)) {
      if (child && typeof child === "object") queue.push(child);
    }
  }
  return dedupeMetricRows(rows);
}

export function dedupeMetricRows(rows = []) {
  const out = [];
  const seen = new Set();
  for (const row of rows || []) {
    if (!row || typeof row !== "object") continue;
    const key = JSON.stringify([
      row.query || "", row.page || "", row.country || "", row.device || "", row.date || "",
      row.clicks ?? null, row.impressions ?? null, row.ctr ?? null, row.position ?? null,
    ]);
    if (seen.has(key)) continue;
    seen.add(key);
    const item = { ...row };
    if (typeof item.ctr === "number") item.ctr_percent = item.ctr * 100;
    out.push(item);
  }
  return out;
}

// Public audits must not follow administrative, authentication or known action
// links discovered in an authenticated browser. This is a conservative filter,
// not a claim that arbitrary application GET routes are side-effect-free.
export const PUBLIC_CRAWL_SCOPE_VERSION = "public-link-safety-v1";
export function publicCrawlUrl(raw, base) {
  try {
    const url = new URL(String(raw || ""), base);
    if (!["http:", "https:"].includes(url.protocol) || url.username || url.password) return null;
    const decode = value => {
      let result = String(value);
      for (let i = 0; i < 4 && /%[0-9a-f]{2}/i.test(result); i++) result = decodeURIComponent(result);
      if (/%[0-9a-f]{2}/i.test(result) || /[\u0000-\u001f\u007f]/u.test(result)) throw new Error("unsafe_encoded_url");
      return result.toLowerCase();
    };
    const pathname = decode(url.pathname).replace(/\\/g, "/");
    if (/[?#]/.test(pathname)) return null;
    if (/(?:^|\/)(?:wp-admin|wp-json|wp-login\.php|wp-cron\.php|xmlrpc\.php|wp-signup\.php|wp-activate\.php|checkout|cart|carrello|my-account|mio-account|order-pay|order-received|logout|customer-logout)(?:\/|$)/i.test(pathname)) return null;
    for (const key of url.searchParams.keys()) {
      if (/^(?:_wpnonce|_ajax_nonce|nonce|action|add-to-cart|remove_item|undo_item|wc-ajax|wc-api|rest_route|preview|customize_changeset_uuid|redirect_to|token|access_token|session|session_id|password|secret|auth|key|logout)$/i.test(decode(key))) return null;
    }
    url.hash = "";
    return url.href;
  } catch { return null; }
}

export function boundedCrawlerOptions(args = {}) {
  const nested = args?.browser && typeof args.browser === 'object' && !Array.isArray(args.browser) ? args.browser : {};
  const input = { ...nested, ...args };
  const limit = (value, fallback, min, max) => {
    const number = typeof value === 'number' || (typeof value === 'string' && value.trim()) ? Number(value) : fallback;
    return Number.isFinite(number) ? Math.max(min, Math.min(max, Math.trunc(number))) : fallback;
  };
  return {
    maxPages: limit(input.max_pages ?? input.maxPages ?? input.limit, 25, 1, 1500),
    maxDepth: limit(input.max_depth ?? input.maxDepth, 2, 0, 5),
    concurrency: limit(input.concurrency, 1, 1, 4),
    delayMs: limit(input.delay_ms ?? input.delayMs, 750, 100, 10000),
    allowCrossOrigin: (input.allow_cross_origin ?? input.allowCrossOrigin) === true,
  };
}

function normalizeRobotsPath(path) {
  return path.replace(/%[0-9a-f]{2}|[^\x00-\x7f]/giu, token => {
    if (!token.startsWith('%')) return encodeURIComponent(token);
    const decoded = String.fromCharCode(Number.parseInt(token.slice(1), 16));
    return /[a-z0-9._~-]/i.test(decoded) ? decoded : token.toUpperCase();
  });
}

export function parseRobotsRules(text, product = 'rpsuite') {
  const groups = [];
  let group = { agents: [], rules: [], hasRules: false };
  for (const line of String(text || '').split(/\r\n|[\r\n]/)) {
    const directive = line.replace(/#.*$/, '').match(/^\s*([\w-]+)\s*:\s*(.*?)\s*$/);
    if (!directive) continue;
    const field = directive[1].toLowerCase();
    const value = directive[2];
    if (field === 'user-agent') {
      if (group.hasRules) { groups.push(group); group = { agents: [], rules: [], hasRules: false }; }
      if (value) group.agents.push(value.toLowerCase());
    } else if (group.agents.length && (field === 'allow' || field === 'disallow')) {
      group.hasRules = true;
      if (!value.startsWith('/')) continue;
      const normalized = normalizeRobotsPath(value);
      const anchored = normalized.endsWith('$');
      const pattern = anchored ? normalized.slice(0, -1) : normalized;
      const length = pattern.replace(/\*/g, '').replace(/%[0-9a-f]{2}/gi, 'x').length;
      group.rules.push({ allow: field === 'allow', pattern, anchored, length });
    }
  }
  groups.push(group);
  const productGroups = groups.filter(row => row.agents.includes(product.toLowerCase()));
  return (productGroups.length ? productGroups : groups.filter(row => row.agents.includes('*'))).flatMap(row => row.rules);
}

function matchesRobotsPath(path, { pattern, anchored }) {
  const [prefix, ...segments] = pattern.split('*');
  if (!segments.length) return anchored ? path === prefix : path.startsWith(prefix);
  if (!path.startsWith(prefix)) return false;
  let cursor = prefix.length;
  let end = path.length;
  if (anchored) {
    const suffix = segments.pop();
    if (!path.endsWith(suffix)) return false;
    end -= suffix.length;
  }
  for (const segment of segments) {
    const index = path.indexOf(segment, cursor);
    if (index < 0 || index + segment.length > end) return false;
    cursor = index + segment.length;
  }
  return cursor <= end;
}

export function robotsPathAllowed(rules, path) {
  const normalized = normalizeRobotsPath(path);
  let selected = null;
  for (const rule of rules) {
    const preferred = !selected || rule.length > selected.length || (rule.length === selected.length && rule.allow);
    if (preferred && matchesRobotsPath(normalized, rule)) selected = rule;
  }
  return selected?.allow ?? true;
}

function inspectionField(label) {
  const h = normalizedHeader(label);
  if (!h) return "";
  if ((h.includes("google") && h.includes("canonical")) || (h.includes("google") && h.includes("canonic"))) return "google_selected_canonical";
  if ((h.includes("user") || h.includes("utente")) && (h.includes("canonical") || h.includes("canonic"))) return "user_declared_canonical";
  if (h.includes("last crawl") || h.includes("ultima scansione")) return "last_crawl";
  if (h.includes("crawled as") || h.includes("scansione eseguita come")) return "crawled_as";
  if (h.includes("crawl allowed") || h.includes("scansione consentita") || h.includes("robots txt")) return "crawl_allowed";
  if (h.includes("page fetch") || h.includes("recupero pagina") || h.includes("fetch pagina")) return "page_fetch";
  if (h.includes("indexing allowed") || h.includes("indicizzazione consentita")) return "indexing_allowed";
  if (h.includes("coverage") || h.includes("copertura")) return "coverage";
  if (h.includes("page indexing") || h.includes("indicizzazione della pagina") || h.includes("indicizzazione pagina")) return "index_status";
  return "";
}

function cleanInspectionValue(value) {
  return String(value ?? "").replace(/\s+/g, " ").trim().slice(0, 1000);
}

function assignInspectionField(out, sources, field, value, source) {
  const clean = cleanInspectionValue(value);
  if (!field || !clean || clean.length > 1000) return;
  if (out[field] === undefined || out[field] === "") {
    out[field] = clean;
    sources[field] = source;
  }
}

function scanInspectionPayload(payload, out, sources, maxNodes = 12000) {
  const queue = [payload];
  const seen = new Set();
  let nodes = 0;
  while (queue.length && nodes < maxNodes) {
    const value = queue.shift();
    nodes += 1;
    if (!value || typeof value !== "object" || seen.has(value)) continue;
    seen.add(value);
    if (Array.isArray(value)) {
      for (const child of value.slice(0, 3000)) queue.push(child);
      continue;
    }
    for (const [key, child] of Object.entries(value)) {
      const k = normalizedHeader(key);
      let field = inspectionField(key);
      if (!field && k.includes("canonical")) {
        if (k.includes("google")) field = "google_selected_canonical";
        else if (k.includes("user") || k.includes("declared")) field = "user_declared_canonical";
      }
      if (!field && (k === "verdict" || k.includes("index status") || k.includes("indexing state"))) field = "index_status";
      if (!field && k.includes("coverage state")) field = "coverage";
      if (field && ["string", "number", "boolean"].includes(typeof child)) assignInspectionField(out, sources, field, child, `network:${key}`);
      if (child && typeof child === "object") queue.push(child);
    }
  }
}

/**
 * Normalize Search Console URL Inspection evidence from live DOM/network data.
 * No field is synthesized: data_verified is true only when recognized evidence exists.
 */
export function extractSearchConsoleInspection(input = {}) {
  const out = {};
  const sources = {};
  const pairs = Array.isArray(input.pairs) ? input.pairs : [];
  for (const pair of pairs) {
    if (!pair || typeof pair !== "object") continue;
    assignInspectionField(out, sources, inspectionField(pair.label), pair.value, "dom_pair");
  }

  const text = String(input.text || "");
  const lines = text.split(/\r?\n/).map((line) => line.replace(/\s+/g, " ").trim()).filter(Boolean).slice(0, 8000);
  for (let i = 0; i < lines.length; i += 1) {
    const line = lines[i];
    const direct = line.match(/^(.{2,90}?)(?:\s*[:–—]\s+)(.{1,1000})$/);
    if (direct) assignInspectionField(out, sources, inspectionField(direct[1]), direct[2], "dom_text");
    const field = inspectionField(line);
    if (field && i + 1 < lines.length && !inspectionField(lines[i + 1])) assignInspectionField(out, sources, field, lines[i + 1], "dom_text_next_line");
  }
  const statusSignals = [
    [/\bURL is on Google\b/i, "URL is on Google"],
    [/\bURL is not on Google\b/i, "URL is not on Google"],
    [/\bL['’]URL è su Google\b/i, "L’URL è su Google"],
    [/\bL['’]URL non è su Google\b/i, "L’URL non è su Google"],
  ];
  for (const [pattern, value] of statusSignals) if (pattern.test(text)) assignInspectionField(out, sources, "index_status", value, "dom_status_banner");

  for (const payload of Array.isArray(input.networkPayloads) ? input.networkPayloads : []) scanInspectionPayload(payload, out, sources);

  const verifiedFields = Object.keys(out);
  return {
    ...out,
    verified_fields: verifiedFields,
    field_sources: sources,
    extraction_status: verifiedFields.length ? "structured" : "no_verified_inspection_fields",
    data_verified: verifiedFields.length > 0,
    verified: verifiedFields.length > 0,
    no_data_reason: verifiedFields.length ? "" : "Search Console non ha esposto campi di Ispezione URL verificabili nella pagina o nei payload live.",
  };
}
