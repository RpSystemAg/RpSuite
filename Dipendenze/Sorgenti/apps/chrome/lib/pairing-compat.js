export function remoteCompatibilityTelemetry(data = {}) {
  const protocols = [];
  const primary = String(data.browser_executor_protocol || data.protocol_version || "").trim();
  if (primary) protocols.push(primary);
  return {
    allowed: true,
    blocksPairing: false,
    serverProtocols: protocols,
    serverVersion: String(data.version || data.component_version || "").trim(),
    contractHash: String(data.contract_hash || "").trim(),
    policy: "telemetry_only",
  };
}
