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
