function localError(code, message) {
  const error = new Error(message);
  error.code = code;
  return error;
}

export function normalizeLocalCorePort(value) {
  const raw = String(value ?? '').trim();
  if (!/^\d{1,5}$/u.test(raw)) throw localError('local_core_port_invalid', 'Porta Local Core non valida.');
  const port = Number(raw);
  if (!Number.isInteger(port) || port < 1 || port > 65535) throw localError('local_core_port_invalid', 'Porta Local Core non valida.');
  return port;
}

export function localCoreOrigin(value) {
  return `http://127.0.0.1:${normalizeLocalCorePort(value)}`;
}

export function localCoreApiBase(value) {
  return `${localCoreOrigin(value)}/prstudio-unified/v1`;
}

export function validateLocalCorePairResponse(data, port) {
  if (!data || typeof data !== 'object' || Array.isArray(data)) throw localError('local_core_pair_response_invalid', 'Risposta pairing Local Core non valida.');
  const expectedOrigin = localCoreOrigin(port);
  const deviceKey = String(data.device_key || '');
  const deviceId = String(data.device_id || '');
  if (!deviceKey || deviceKey.length > 8192 || !deviceId || deviceId.length > 191) throw localError('local_core_pair_credentials_invalid', 'Credenziali Local Core non valide.');
  let api;
  try { api = new URL(String(data.api_base || '')); } catch { throw localError('local_core_pair_response_invalid', 'api_base Local Core non valido.'); }
  if (api.username || api.password || api.origin !== expectedOrigin || api.hostname !== '127.0.0.1') {
    throw localError('local_core_origin_mismatch', 'L’API Local Core deve restare sull’origine loopback associata.');
  }
  return {
    apiBase: api.href.replace(/\/$/u, ''),
    deviceKey,
    deviceId,
    component: String(data.component || 'local_core'),
    serverCapabilities: data.server_capabilities || null,
    nativeMessaging: data.native_messaging && typeof data.native_messaging === 'object' ? data.native_messaging : null,
    protocolVersion: String(data.browser_executor_protocol || data.protocol_version || ''),
    sessionToken: String(data.session_token || ''),
    sessionExpiresAt: Number(data.session_expires_at || 0) * 1000,
    signedRequestsRequired: Boolean(data.server_capabilities?.signedRequests),
  };
}

function peerForExecutionLane(lane) {
  const value = String(lane || '');
  if (value.startsWith('local_') || value === 'local_core_native') return 'local_core';
  if (value.startsWith('wordpress_')) return 'wordpress';
  return '';
}

export function chooseRemoteHost({ wordpress = null, localCore = null, preference = 'auto', executionChain = [], authorityPeer = '' } = {}) {
  const wpReady = wordpress && wordpress.deviceKey && wordpress.apiBase && !wordpress.authExpired ? wordpress : null;
  const localReady = localCore && localCore.deviceKey && localCore.apiBase && !localCore.authExpired ? localCore : null;
  if (preference === 'local_core') return localReady || wpReady || null;
  if (preference === 'wordpress') return wpReady || localReady || null;
  // Federated mode has no implicit master. When a declared execution chain is
  // available, select the first healthy peer represented by that chain.
  for (const lane of Array.isArray(executionChain) ? executionChain : []) {
    const peer = peerForExecutionLane(lane);
    if (peer === 'local_core' && localReady) return localReady;
    if (peer === 'wordpress' && wpReady) return wpReady;
  }
  if (authorityPeer === 'local_core' && localReady) return localReady;
  if (authorityPeer === 'wordpress' && wpReady) return wpReady;
  // Auto mode is Local-Core-first. WordPress remains a fully supported peer
  // and explicit preference='wordpress' is always respected, but when both are
  // healthy the local execution plane is the deterministic first choice.
  return localReady || wpReady || null;
}
