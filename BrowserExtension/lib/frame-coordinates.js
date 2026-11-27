function finite(value, fallback = 0) {
  const number = Number(value);
  return Number.isFinite(number) ? number : fallback;
}

export function normalizeFrameUrl(value) {
  const raw = String(value || "").trim();
  if (!raw) return "about:blank";
  try {
    const url = new URL(raw);
    url.hash = "";
    return url.href;
  } catch {
    return raw;
  }
}

export function selectFrameOwnerCandidate(frame = {}, candidates = []) {
  const rows = (Array.isArray(candidates) ? candidates : []).filter((row) => row && row.visible !== false);
  if (!rows.length) return null;
  const wanted = normalizeFrameUrl(frame.url || "");
  const exact = rows.filter((row) => normalizeFrameUrl(row.resolvedUrl || row.src || "") === wanted);
  if (exact.length === 1) return exact[0];
  if (rows.length === 1) return rows[0];
  return null;
}

export function mapPointThroughFrameOwner(point = {}, owner = {}, viewport = {}) {
  // DOM/CDP captures can return null coordinates while the page is loading.
  // Reject missing input rather than throwing or coercing null to (0,0).
  if (!point || typeof point !== "object" || point.x == null || point.y == null ||
      !owner || typeof owner !== "object" ||
      !viewport || typeof viewport !== "object") return null;
  const x = finite(point.x, NaN), y = finite(point.y, NaN);
  const width = Math.max(1, finite(viewport.width, owner.contentWidth || 1));
  const height = Math.max(1, finite(viewport.height, owner.contentHeight || 1));
  if (!Number.isFinite(x) || !Number.isFinite(y) || owner.unsafeTransform === true) return null;
  const quad = Array.isArray(owner.contentQuad) ? owner.contentQuad : [];
  if (quad.length === 4 && quad.every((p) => Number.isFinite(Number(p?.x)) && Number.isFinite(Number(p?.y)))) {
    const u = x / width, v = y / height;
    const p1 = quad[0], p2 = quad[1], p4 = quad[3];
    return {
      x: finite(p1.x) + u * (finite(p2.x) - finite(p1.x)) + v * (finite(p4.x) - finite(p1.x)),
      y: finite(p1.y) + u * (finite(p2.y) - finite(p1.y)) + v * (finite(p4.y) - finite(p1.y)),
    };
  }
  const visualWidth = Math.max(1, finite(owner.visualContentWidth, owner.contentWidth || width));
  const visualHeight = Math.max(1, finite(owner.visualContentHeight, owner.contentHeight || height));
  return {
    x: finite(owner.contentX) + (x / width) * visualWidth,
    y: finite(owner.contentY) + (y / height) * visualHeight,
  };
}
