export function composeWordPressRestUrl(apiBase, endpoint) {
  const base = new URL(String(apiBase));
  const relative = String(endpoint || "");
  const path = new URL(relative, base.origin);
  if (path.origin !== base.origin) throw new Error("api_request_origin_mismatch");
  if (!base.searchParams.has("rest_route")) return new URL(base.href.replace(/\/$/u, "") + relative);
  const url = new URL(base.href);
  const root = String(url.searchParams.get("rest_route") || "").replace(/\/$/u, "");
  url.searchParams.set("rest_route", root + "/" + path.pathname.replace(/^\//u, ""));
  path.searchParams.forEach((value, key) => url.searchParams.append(key, value));
  return url;
}

export function isStandaloneGatewayUrl(url) {
  return url.pathname.endsWith("/index.php") && !url.searchParams.has("rest_route");
}

export function composeStandaloneGatewayUrl(apiBase, endpoint) {
  const url = new URL(String(apiBase));
  const loopback = ["localhost", "127.0.0.1", "[::1]"].includes(url.hostname);
  if (!isStandaloneGatewayUrl(url) || url.username || url.password || url.search || url.hash
    || (url.protocol !== "https:" && !(loopback && url.protocol === "http:"))) {
    throw new Error("standalone_gateway_endpoint_invalid");
  }
  if (endpoint === "pair") {
    url.searchParams.set("browser", "pair");
    return url;
  }
  const request = String(endpoint || "");
  const [route, query = ""] = request.split(/\?(.*)/s, 2);
  if (!/^\/[A-Za-z0-9_-]+(?:\/[A-Za-z0-9_-]+)*$/.test(route) || request.includes("#")) {
    throw new Error("standalone_gateway_route_invalid");
  }
  url.searchParams.set("browser", route);
  const params = new URLSearchParams(query);
  if (params.has("browser")) throw new Error("standalone_gateway_route_reserved");
  params.forEach((value, key) => url.searchParams.append(key, value));
  return url;
}

// WordPress rotates a device only after proving ownership with the old key.
// Limit that proof to the exact REST pairing route of the stored connection.
export function wordpressPairingProof(config, pairingEndpoint) {
  if (!config || (config.hostType ?? "wordpress")!=="wordpress" || !config.deviceId || !config.deviceKey) return null;
  try {
    const expected=composeWordPressRestUrl(config.apiBase,"/pair");
    const actual=new URL(pairingEndpoint);
    if (expected.href!==actual.href) return null;
    return {deviceId:config.deviceId,headers:{"X-PRStudio-Device-Key":config.deviceKey}};
  } catch {
    return null;
  }
}
