export const BROWSER_NEUTRALITY_VERSION = "2.0.0";

const EMULATION_KEY = Object.freeze({
  geolocation: "geolocation",
  locale: "locale",
  timezone: "timezone",
  user_agent: "user_agent",
  viewport: "device_metrics",
  device: "device_metrics",
  media: "media",
  vision: "vision_deficiency",
  offline: "network_conditions",
  network: "network_conditions",
  headers: "extra_headers",
  cpu: "cpu_throttling",
});

export function emulationMutationKey(command = "") {
  return EMULATION_KEY[String(command || "").trim().toLowerCase()] || "";
}

export function mergeNeutralityLedger(current = {}, mutation = {}) {
  const key = String(mutation?.key || "");
  if (!key) return current && typeof current === "object" ? { ...current } : {};
  const next = current && typeof current === "object" ? { ...current } : {};
  const previous = next[key] && typeof next[key] === "object" ? next[key] : {};
  next[key] = {
    ...previous,
    key,
    firstAt: Number(previous.firstAt || mutation.at || Date.now()),
    lastAt: Number(mutation.at || Date.now()),
    ...(previous.baseline ? { baseline: previous.baseline } : mutation.baseline ? { baseline: mutation.baseline } : {}),
  };
  return next;
}

export function neutralizationCommandsForLedger(ledger = {}) {
  const rows = [];
  const has = (key) => Boolean(ledger?.[key]);
  if (has("geolocation")) rows.push({ key: "geolocation", method: "Emulation.clearGeolocationOverride", params: {} });
  if (has("locale")) rows.push({ key: "locale", method: "Emulation.setLocaleOverride", params: { locale: "" } });
  if (has("timezone")) rows.push({ key: "timezone", method: "Emulation.setTimezoneOverride", params: { timezoneId: "" } });
  if (has("user_agent")) {
    const baseline = ledger.user_agent?.baseline || {};
    rows.push({
      key: "user_agent",
      method: "Emulation.setUserAgentOverride",
      params: {
        userAgent: String(baseline.userAgent || ""),
        ...(baseline.acceptLanguage ? { acceptLanguage: String(baseline.acceptLanguage) } : {}),
        ...(baseline.platform ? { platform: String(baseline.platform) } : {}),
      },
    });
  }
  if (has("device_metrics")) rows.push({ key: "device_metrics", method: "Emulation.clearDeviceMetricsOverride", params: {} });
  if (has("media")) rows.push({ key: "media", method: "Emulation.setEmulatedMedia", params: { media: "", features: [] } });
  if (has("vision_deficiency")) rows.push({ key: "vision_deficiency", method: "Emulation.setEmulatedVisionDeficiency", params: { type: "none" } });
  if (has("network_conditions")) rows.push({
    key: "network_conditions",
    method: "Network.emulateNetworkConditions",
    params: { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 },
  });
  if (has("extra_headers")) rows.push({ key: "extra_headers", method: "Network.setExtraHTTPHeaders", params: { headers: {} } });
  if (has("cpu_throttling")) rows.push({ key: "cpu_throttling", method: "Emulation.setCPUThrottlingRate", params: { rate: 1 } });
  return rows;
}

export function neutralityLedgerPending(ledger = {}) {
  return Object.keys(ledger && typeof ledger === "object" ? ledger : {}).length > 0;
}
