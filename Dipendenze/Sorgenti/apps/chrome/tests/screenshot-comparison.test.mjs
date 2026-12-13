import assert from "node:assert/strict";
import test from "node:test";
import {
  compareScreenshotPixels,
  readScreenshotComparison,
  screenshotComparison,
  screenshotComparisonOptions,
} from "../lib/screenshot-comparison.js";

test("validates comparison input and measures the configured channel tolerance", () => {
  const invalid = { error: "screenshot_comparison_options_invalid" };
  assert.deepEqual(screenshotComparisonOptions({ mode: "compare" }), invalid);
  assert.deepEqual(screenshotComparisonOptions({ mode: "baseline", threshold: -1 }), invalid);
  assert.deepEqual(screenshotComparisonOptions({ mode: "baseline", threshold: 1 }), {
    mode: "baseline", reference: undefined, threshold: 1,
  });
  const first = Uint8ClampedArray.of(0, 0, 0, 255, 0, 0, 0, 255);
  const second = Uint8ClampedArray.of(5, 0, 0, 255, 0, 20, 0, 255);
  assert.deepEqual(compareScreenshotPixels(first, second, 0.02), {
    threshold: 0.02, changedPixels: 1, samplePixels: 2, changedFraction: 0.5, maxChannelDifference: 20,
  });
});

test("reuses limited session storage and does not reveal expired or foreign references", async (t) => {
  const storage = {};
  const priorChrome = globalThis.chrome;
  const priorCreateImageBitmap = globalThis.createImageBitmap;
  const priorOffscreenCanvas = globalThis.OffscreenCanvas;
  let quotaExceeded = false;
  let decodes = 0;
  t.after(() => {
    globalThis.chrome = priorChrome;
    globalThis.createImageBitmap = priorCreateImageBitmap;
    globalThis.OffscreenCanvas = priorOffscreenCanvas;
  });
  globalThis.chrome = { storage: { session: {
    async get(key) { return { [key]: storage[key] }; },
    async set(entries) {
      if (quotaExceeded) throw new Error("quota exceeded");
      Object.assign(storage, entries);
    },
  } } };
  globalThis.createImageBitmap = async () => {
    decodes++;
    return { width: 1, height: 1, close() {} };
  };
  globalThis.OffscreenCanvas = class {
    getContext() {
      return { drawImage() {}, getImageData: () => ({ data: Uint8ClampedArray.of(0, 0, 0, 255) }) };
    }
  };
  const image = { width: 1, height: 1, dataUrl: "data:image/png;base64,AA==" };
  const options = screenshotComparisonOptions({ mode: "baseline" });
  const save = () => screenshotComparison(image, {}, options, "scope");
  const older = await save();
  const newer = await Promise.all(Array.from({ length: 6 }, save));
  const recent = newer.at(-1);
  const hidden = { available: false, code: "screenshot_comparison_reference_unavailable" };
  assert.equal(older.available, true);
  assert.equal(recent.available, true);
  assert.equal(Object.keys(storage.prstudioScreenshotComparisons).length, 6);
  assert.equal((await readScreenshotComparison(recent.reference, "scope")).available, true);
  assert.deepEqual(await readScreenshotComparison(older.reference, "scope"), hidden);
  assert.deepEqual(await readScreenshotComparison(recent.reference, "foreign-scope"), hidden);
  assert.deepEqual(await readScreenshotComparison(recent.reference, "scope", recent.expiresAt), hidden);
  const changedGeometry = await screenshotComparison(
    image, { scroll: { x: 10, y: 0 } }, { mode: "compare" }, "scope",
    (await readScreenshotComparison(recent.reference, "scope")).row,
  );
  assert.deepEqual(changedGeometry, { available: false, code: "screenshot_comparison_viewport_changed" });
  quotaExceeded = true;
  assert.deepEqual(await save(), { available: false, code: "screenshot_comparison_storage_unavailable" });
  const before = decodes;
  assert.deepEqual(await screenshotComparison({ ...image, width: 2001, height: 2000 }, {}, options, "scope"),
    { available: false, code: "screenshot_comparison_viewport_unavailable" });
  assert.equal(decodes, before);
});
