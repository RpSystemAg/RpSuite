export const DOWNLOAD_CDP_BIND_WINDOW_MS = 30_000;

function asTime(value, fallback = 0) {
  if (Number.isFinite(Number(value)) && Number(value) > 0) return Number(value);
  const parsed = Date.parse(String(value || ""));
  return Number.isFinite(parsed) ? parsed : fallback;
}

function normalizedUrl(value) {
  try {
    const url = new URL(String(value || ""));
    url.hash = "";
    return url.href;
  } catch {
    return String(value || "").trim();
  }
}

function sameUrl(a, b) {
  const aa = normalizedUrl(a), bb = normalizedUrl(b);
  return Boolean(aa && bb && aa === bb);
}

export function selectArmForCdpDownload(arms = {}, tabId, params = {}, now = Date.now()) {
  const id = Number(tabId || 0);
  const candidates = Object.values(arms || {}).filter((arm) => (
    Number(arm?.tabId || 0) === id
    && String(arm?.status || "") === "armed"
    && Number(arm?.expiresAt || 0) > now
  ));
  if (candidates.length !== 1) return { arm: null, ambiguous: candidates.length > 1, candidateCount: candidates.length };
  return { arm: candidates[0], ambiguous: false, candidateCount: 1 };
}

export function chromeDownloadMatchesStartedArm(item = {}, arm = {}, now = Date.now()) {
  // chrome.downloads has no initiating tab id. Never bind its global item while
  // the exact-tab CDP download is merely "started": a concurrent same-URL
  // download from another tab could otherwise be misattributed. Only allow
  // metadata comparison after the exact CDP GUID has reached completion.
  if (!arm || String(arm.status || "") !== "completed_cdp") return false;
  if (String(item?.state || "") !== "complete") return false;
  if (Number(arm.expiresAt || 0) <= now) return false;
  const cdpUrl = String(arm.cdpUrl || "");
  if (cdpUrl) {
    const urlMatches = [item?.url, item?.finalUrl].some((candidate) => sameUrl(candidate, cdpUrl));
    if (!urlMatches) return false;
  }
  const willBeginAt = Number(arm.willBeginAt || arm.startedAt || arm.armedAt || 0);
  const itemStartedAt = asTime(item?.startTime, now);
  if (willBeginAt && (itemStartedAt < willBeginAt - 2_000 || itemStartedAt > willBeginAt + DOWNLOAD_CDP_BIND_WINDOW_MS)) return false;
  const suggested = String(arm.suggestedFilename || "").trim().toLowerCase();
  const filename = String(item?.filename || "").trim().toLowerCase();
  if (suggested && filename) {
    const base = filename.replace(/\\/g, "/").split("/").pop();
    if (base && base !== suggested) return false;
  }
  return true;
}

export function selectStartedArmForChromeDownload(arms = {}, item = {}, now = Date.now()) {
  const candidates = Object.values(arms || {}).filter((arm) => chromeDownloadMatchesStartedArm(item, arm, now));
  if (candidates.length !== 1) return { arm: null, ambiguous: candidates.length > 1, candidateCount: candidates.length };
  return { arm: candidates[0], ambiguous: false, candidateCount: 1 };
}
