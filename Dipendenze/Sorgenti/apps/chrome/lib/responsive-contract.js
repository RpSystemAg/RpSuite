/* Strict, testable responsive matrix contract shared by CDP executor and QA. */
export const RESPONSIVE_VIEWPORT_DEFAULTS = Object.freeze([
  Object.freeze({ width: 375, height: 812, name: "mobile" }),
  Object.freeze({ width: 768, height: 1024, name: "tablet" }),
  Object.freeze({ width: 1440, height: 900, name: "desktop" }),
]);

const ORIENTATION_NAMES = new Set(["portraitPrimary", "portraitSecondary", "landscapePrimary", "landscapeSecondary"]);

export function normalizeScreenOrientation(value) {
  if (value === undefined) return null;
  if (!value || typeof value !== "object" || !ORIENTATION_NAMES.has(value.type) || ![0, 90, 180, 270].includes(value.angle)) {
    throw new RangeError("responsive_matrix_invalid_screen_orientation");
  }
  return { type: value.type, angle: value.angle };
}

export function normalizeResponsiveMatrixViewports(args = {}) {
  if (!args || typeof args !== "object" || Array.isArray(args)) throw new TypeError("responsive_matrix_invalid_arguments");
  const hasArray = Object.prototype.hasOwnProperty.call(args, "viewports");
  const hasSingle = Object.prototype.hasOwnProperty.call(args, "viewport");
  const hasDimensions = Object.prototype.hasOwnProperty.call(args, "width") || Object.prototype.hasOwnProperty.call(args, "height");
  let sizes;
  if (hasArray) {
    if (!Array.isArray(args.viewports) || args.viewports.length === 0) throw new TypeError("responsive_matrix_invalid_viewports");
    sizes = args.viewports;
  } else if (hasSingle) {
    if (!args.viewport || typeof args.viewport !== "object" || Array.isArray(args.viewport)) throw new TypeError("responsive_matrix_invalid_viewport");
    sizes = [args.viewport];
  } else if (hasDimensions) {
    sizes = [args];
  } else {
    sizes = RESPONSIVE_VIEWPORT_DEFAULTS;
  }
  if (sizes.length > 12) throw new RangeError("responsive_matrix_too_many_viewports");
  return sizes.map((size, index) => {
    if (!size || typeof size !== "object" || Array.isArray(size)) throw new TypeError(`responsive_matrix_invalid_viewport_${index}`);
    // Do not coerce null/empty or silently replace 0 with a default viewport.
    const width = Number(size.width);
    const height = Number(size.height);
    const scale = Number(size.deviceScaleFactor ?? size.device_scale_factor ?? 1);
    if (!Number.isInteger(width) || !Number.isInteger(height) || width < 240 || height < 240 || width > 7680 || height > 7680) {
      throw new RangeError(`responsive_matrix_invalid_dimensions_${index}`);
    }
    if (!Number.isFinite(scale) || scale < 0.5 || scale > 4) throw new RangeError(`responsive_matrix_invalid_scale_${index}`);
    const name = String(size.name ?? size.label ?? `${width}x${height}`).trim().slice(0, 72);
    // A CSS responsive viewport is not automatically an emulated mobile device.
    // Mobile emulation is only enabled when explicitly requested.
    const screenOrientation = normalizeScreenOrientation(size.screenOrientation ?? size.screen_orientation);
    return { width, height, name: name || width + "x" + height, deviceScaleFactor: scale, mobile: size.mobile === true,
      ...(screenOrientation ? { screenOrientation } : {}) };
  });
}

export function compareResponsiveViewportEvidence(requested, dom = {}, metrics = {}) {
  const expected = { width: Math.round(Number(requested?.width)), height: Math.round(Number(requested?.height)) };
  const domWidth = Number(dom?.innerWidth || 0);
  const domHeight = Number(dom?.innerHeight || 0);
  const cdpWidth = Number(metrics?.viewportWidth || 0);
  const cdpHeight = Number(metrics?.viewportHeight || 0);
  const domAvailable = Number.isFinite(domWidth) && domWidth > 0 && Number.isFinite(domHeight) && domHeight > 0;
  const cdpAvailable = Number.isFinite(cdpWidth) && cdpWidth > 0 && Number.isFinite(cdpHeight) && cdpHeight > 0;
  const domMatched = domAvailable && Math.abs(domWidth - expected.width) <= 1 && Math.abs(domHeight - expected.height) <= 1;
  // Chrome's CSS visual/layout viewport can exclude the vertical scrollbar,
  // while window.innerWidth includes it. Accept this ONLY when the independently
  // measured documentElement.clientWidth equals the CDP viewport: a generic
  // +/- 15px allowance would conceal real viewport-emulation failures.
  const documentClientWidth = Number(dom?.documentClientWidth || 0);
  const scrollbarWidth = domWidth - documentClientWidth;
  const scrollbarVerified = domAvailable && cdpAvailable && domMatched
    && Number.isFinite(documentClientWidth) && documentClientWidth > 0
    && scrollbarWidth >= 2 && scrollbarWidth <= 32
    && Math.abs(cdpWidth - documentClientWidth) <= 1
    && Math.abs(cdpHeight - domHeight) <= 1;
  const exactCdp = cdpAvailable && Math.abs(cdpWidth - expected.width) <= 1 && Math.abs(cdpHeight - expected.height) <= 1;
  const cdpMatched = exactCdp || scrollbarVerified;
  // At least one independent measurement is required. When both exist they must
  // agree in CSS pixel meaning, accounting only for a *verified* scrollbar.
  const sourcesAgree = !domAvailable || !cdpAvailable || scrollbarVerified
    || (Math.abs(domWidth - cdpWidth) <= 1 && Math.abs(domHeight - cdpHeight) <= 1);
  const matched = (domAvailable || cdpAvailable) && (!domAvailable || domMatched) && (!cdpAvailable || cdpMatched) && sourcesAgree;
  return {
    requested: expected,
    actual: { width: Math.round(domAvailable ? domWidth : cdpWidth), height: Math.round(domAvailable ? domHeight : cdpHeight) },
    matched, domAvailable, cdpAvailable, domMatched, cdpMatched,
    sourcesAgree, scrollbarVerified, scrollbarWidth: scrollbarVerified ? scrollbarWidth : 0,
  };
}
