const MAX_CONNECTIONS = 80;
const MAX_PAYLOAD_CHARACTERS = 1_000_000;
const utf8 = new TextEncoder();

export function isNetworkStreamEvent(method) {
  return method.startsWith("Network.webSocket") || method === "Network.eventSourceMessageReceived";
}

function webOrigin(url) {
  try {
    const parsed = new URL(url);
    if (parsed.protocol === "ws:") parsed.protocol = "http:";
    if (parsed.protocol === "wss:") parsed.protocol = "https:";
    return parsed.origin;
  } catch {
    return "";
  }
}

function inspectTls(response) {
  const security = response.securityDetails;
  if (!security) return null;
  const text = value => String(value ?? "").slice(0, 256);
  const number = value => Number.isFinite(value) ? value : null;
  return {
    protocol: text(security.protocol),
    cipher: text(security.cipher),
    keyExchange: text(security.keyExchange),
    issuer: text(security.issuer),
    certificateSubject: text(security.subjectName),
    validFrom: number(security.validFrom),
    validTo: number(security.validTo),
    certificateTransparency: text(security.certificateTransparencyCompliance),
    hstsHeaderObserved: Object.keys(response.headers || {}).some(key => key.toLowerCase() === "strict-transport-security"),
    observedFor: text(response.securityState),
  };
}

function addFrame(row, data, textPayload) {
  row.count++;
  if (typeof data !== "string" || data.length > MAX_PAYLOAD_CHARACTERS) {
    row.unsized++;
    return;
  }
  row.bytes += textPayload ? utf8.encode(data).byteLength
    : Math.max(0, Math.floor(data.length * 3 / 4) - (data.endsWith("==") ? 2 : data.endsWith("=") ? 1 : 0));
}

export function startConnectionObservation(origin) {
  const streams = new Map();
  let tls = null;
  let truncated = false;
  const add = (requestId, row) => {
    if (!requestId) return;
    if (!streams.has(requestId) && streams.size >= MAX_CONNECTIONS) {
      streams.delete(streams.keys().next().value);
      truncated = true;
    }
    streams.set(requestId, row);
  };
  return {
    origin,
    interrupted: false,
    record(method, params = {}) {
      if (this.interrupted) return;
      const { requestId, response } = params;
      if (method === "Network.webSocketCreated" && webOrigin(params.url) === origin) {
        add(requestId, { type: "websocket", sent: {count:0, bytes:0, unsized:0}, received: {count:0, bytes:0, unsized:0}, closed: false, errors: 0 });
      } else if (method === "Network.responseReceived" && webOrigin(response?.url) === origin) {
        const observed = inspectTls(response);
        if (observed && (params.type === "Document" || !tls)) tls = observed;
        if (params.type === "EventSource") add(requestId, { type: "sse", received: {count:0, bytes:0, unsized:0} });
      }
      const row = streams.get(requestId);
      if (row?.type === "websocket") {
        if (method === "Network.webSocketFrameSent") addFrame(row.sent, response?.payloadData, response?.opcode === 1);
        if (method === "Network.webSocketFrameReceived") addFrame(row.received, response?.payloadData, response?.opcode === 1);
        if (method === "Network.webSocketClosed") row.closed = true;
        if (method === "Network.webSocketFrameError") row.errors++;
      } else if (row?.type === "sse" && method === "Network.eventSourceMessageReceived") {
        addFrame(row.received, params.data, true);
      }
    },
    snapshot() {
      return { origin, tls, streams: [...streams.values()], truncated, payloadsIncluded: false };
    },
  };
}
