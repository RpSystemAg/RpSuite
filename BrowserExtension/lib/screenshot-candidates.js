/**
 * Ordered Page.captureScreenshot candidates. Surface capture is preferred for
 * active tabs; renderer capture is always retained as a bounded fallback.
 */
export function buildScreenshotCandidates({ format = "png", quality = 82, fullPage = false, clip = null, preferRenderer = false } = {}) {
  const imageFormat = ["jpeg", "webp"].includes(format) ? format : "png";
  const withQuality = imageFormat === "jpeg" ? { quality } : {};
  const surface = [];
  const add = (list, candidate) => {
    const key = JSON.stringify(candidate);
    if (!list.some((entry) => JSON.stringify(entry) === key)) list.push(candidate);
  };

  const requested = { format: imageFormat, ...withQuality, fromSurface: true, captureBeyondViewport: Boolean(fullPage) };
  if (clip) requested.clip = { ...clip };
  add(surface, requested);

  if (clip && !fullPage) add(surface, { format: imageFormat, ...withQuality, fromSurface: true, captureBeyondViewport: true, clip: { ...clip, scale: 1 } });
  if (clip) add(surface, { format: imageFormat, ...withQuality, fromSurface: true, clip: { ...clip, scale: 1 } });
  add(surface, { format: imageFormat, ...withQuality, fromSurface: true });
  add(surface, { format: "png", fromSurface: true });

  // Renderer capture is a fallback for compositor/surface failures. Chromium
  // can ignore clip when fromSurface=false; never attach clip here. Callers can
  // then identify this result as a degraded viewport capture instead of
  // mislabelling it as an exact element/region screenshot.
  const renderer = { format: "png", fromSurface: false };

  const ordered = preferRenderer ? [renderer, ...surface] : [...surface, renderer];
  const unique = [];
  for (const candidate of ordered) add(unique, candidate);
  return unique;
}

// A visual-layout viewport may exclude the physical scrollbar, even though
// CSS window.innerWidth includes it. Once independent DOM/CDP evidence has
// verified the requested CSS viewport, capture its *requested* dimensions.
// An inexact CDP bitmap still fails closed in captureMatchesExactViewport.
export function chooseStrictViewportClip(metrics = {}, requested = null) {
  const rawWidth = requested?.width ?? metrics?.viewportWidth;
  const rawHeight = requested?.height ?? metrics?.viewportHeight;
  const width = Number(rawWidth);
  const height = Number(rawHeight);
  const x = Number(metrics?.pageX ?? 0);
  const y = Number(metrics?.pageY ?? 0);
  if (![width,height,x,y].every(Number.isFinite)
      || !Number.isInteger(width) || !Number.isInteger(height)
      || width < 1 || height < 1 || width > 7680 || height > 7680) {
    throw new RangeError("strict_viewport_clip_invalid");
  }
  return { x, y, width, height, scale: 1 };
}

export function canCaptureBackgroundTab(chain = []) {
  return (Array.isArray(chain) ? chain : []).some((entry) => entry && entry.fromSurface === false);
}

export function captureMatchesExactViewport(captured, expected = {}) {
  if (captured?.via !== "cdp" || !captured.actualDimensionsVerified || !captured.params?.clip) return false;
  const width = Math.round(Number(expected.width));
  const height = Math.round(Number(expected.height));
  if (!Number.isFinite(width) || !Number.isFinite(height) || width < 1 || height < 1) return false;
  const clip = captured.params.clip;
  return Number(clip.width) === width && Number(clip.height) === height
    && Number(captured.actualWidth) === width && Number(captured.actualHeight) === height;
}
