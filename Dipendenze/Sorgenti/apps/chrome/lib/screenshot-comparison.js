import { evidenceBase64 } from "./browser-evidence.js";

const STORAGE_KEY = "prstudioScreenshotComparisons";
const BASELINE_TTL_MS = 5 * 60_000;
const MAX_BASELINES = 6;
const MAX_SAMPLE_SIDE = 384;
const MAX_SOURCE_PIXELS = 4_000_000;
const REFERENCE = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i;
let writes = Promise.resolve();

export function screenshotComparisonOptions(value) {
  if (value == null) return null;
  const { mode, reference, threshold = 0.02 } = value;
  if (["baseline", "compare"].includes(mode) && typeof threshold === "number"
      && Number.isFinite(threshold) && threshold >= 0 && threshold <= 1
      && (mode === "baseline" ? reference === undefined : typeof reference === "string" && REFERENCE.test(reference))) {
    return { mode, reference, threshold };
  }
  return { error: "screenshot_comparison_options_invalid" };
}

function failure(code) {
  return { available: false, code };
}

function storageSession() {
  return globalThis.chrome?.storage?.session;
}

export async function readScreenshotComparison(reference, scope, now = Date.now()) {
  try {
    const storage = storageSession();
    if (!storage) return failure("screenshot_comparison_storage_unavailable");
    const rows = (await storage.get(STORAGE_KEY))[STORAGE_KEY] || {};
    const row = rows[reference];
    if (!row || row.scope !== scope || now >= row.expiresAt) {
      return failure("screenshot_comparison_reference_unavailable");
    }
    return { available: true, row };
  } catch {
    return failure("screenshot_comparison_storage_unavailable");
  }
}

async function retainSample(sample, scope, now) {
  const storage = storageSession();
  if (!storage) return failure("screenshot_comparison_storage_unavailable");
  const reference = globalThis.crypto.randomUUID();
  const expiresAt = now + BASELINE_TTL_MS;
  const result = writes.then(async () => {
    const rows = (await storage.get(STORAGE_KEY))[STORAGE_KEY] || {};
    const recent = Object.entries(rows)
      .filter(([, row]) => row.expiresAt > now)
      .slice(1 - MAX_BASELINES);
    const { pixels, ...dimensions } = sample;
    await storage.set({
      [STORAGE_KEY]: {
        ...Object.fromEntries(recent),
        [reference]: { ...dimensions, scope, expiresAt, rgba: evidenceBase64(pixels) },
      },
    });
    return { available: true, mode: "baseline", reference, expiresAt, ...dimensions };
  });
  writes = result.catch(() => {});
  return result.catch(() => failure("screenshot_comparison_storage_unavailable"));
}

async function sampleScreenshot(image, coordinateContext) {
  const { width, height, dataUrl } = image;
  if (!Number.isInteger(width) || !Number.isInteger(height) || width < 1 || height < 1
      || width * height > MAX_SOURCE_PIXELS || !dataUrl?.startsWith("data:image/png;base64,")
      || image.truncatedForSafety) return null;
  const bitmap = await createImageBitmap(await (await fetch(dataUrl)).blob());
  try {
    if (bitmap.width !== width || bitmap.height !== height) return null;
    const scale = Math.min(1, MAX_SAMPLE_SIDE / Math.max(width, height));
    const sampleWidth = Math.max(1, Math.round(width * scale));
    const sampleHeight = Math.max(1, Math.round(height * scale));
    const canvas = new OffscreenCanvas(sampleWidth, sampleHeight);
    const context = canvas.getContext("2d", { alpha: false, willReadFrequently: true });
    if (!context) return null;
    context.imageSmoothingQuality = "high";
    context.drawImage(bitmap, 0, 0, sampleWidth, sampleHeight);
    return {
      width, height, sampleWidth, sampleHeight, sampled: scale !== 1,
      viewportWidth: coordinateContext.viewport?.width ?? 0, viewportHeight: coordinateContext.viewport?.height ?? 0,
      scrollX: coordinateContext.scroll?.x ?? 0, scrollY: coordinateContext.scroll?.y ?? 0,
      pixels: context.getImageData(0, 0, sampleWidth, sampleHeight).data,
    };
  } finally {
    bitmap.close();
  }
}

export function compareScreenshotPixels(before, after, threshold) {
  const tolerance = threshold * 255;
  let changedPixels = 0;
  let maxChannelDifference = 0;
  for (let index = 0; index < after.length; index += 4) {
    const difference = Math.max(
      Math.abs(before[index] - after[index]),
      Math.abs(before[index + 1] - after[index + 1]),
      Math.abs(before[index + 2] - after[index + 2]),
    );
    if (difference > tolerance) changedPixels++;
    maxChannelDifference = Math.max(maxChannelDifference, difference);
  }
  const samplePixels = after.length / 4;
  return { threshold, changedPixels, samplePixels, changedFraction: changedPixels / samplePixels, maxChannelDifference };
}

export async function screenshotComparison(image, coordinates, options, scope, baseline = null) {
  try {
    const sample = await sampleScreenshot(image, coordinates);
    if (!sample) return failure("screenshot_comparison_viewport_unavailable");
    if (options.mode === "baseline") return retainSample(sample, scope, Date.now());
    const { pixels, ...dimensions } = sample;
    if (!baseline || Date.now() >= baseline.expiresAt) return failure("screenshot_comparison_reference_unavailable");
    if (Object.entries(dimensions).some(([key, value]) => baseline[key] !== value)) {
      return failure("screenshot_comparison_viewport_changed");
    }
    const before = atob(baseline.rgba);
    if (before.length !== pixels.length) return failure("screenshot_comparison_reference_unavailable");
    const metrics = compareScreenshotPixels(Uint8Array.from(before, (character) => character.charCodeAt(0)), pixels, options.threshold);
    return {
      available: true, mode: "compare", reference: options.reference, ...dimensions,
      method: "max_srgb_channel_delta", ...metrics, actionEffectVerified: false,
    };
  } catch {
    return failure("screenshot_comparison_decode_failed");
  }
}
