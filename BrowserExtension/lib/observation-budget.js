// Shared by the service worker, persistent page runtime and legacy injector.
// Producer limits are below both the MCP JSON budget and the redaction string
// cap. Never present a truncated observation as a complete snapshot.
(() => {
  if (globalThis.__RPSUITE_OBSERVATION_BUDGET_V1__) return;
  const encoder = new TextEncoder();
  const bytes = (value) => encoder.encode(JSON.stringify(value)).byteLength;
  const measure = (value) => {
    value.delivered_bytes = 0;
    for (let i = 0; i < 4; i += 1) {
      const actual = bytes(value);
      if (actual === value.delivered_bytes) break;
      value.delivered_bytes = actual;
    }
    return value;
  };
  const fingerprint = (value) => {
    const text = String(value || ''); let a = 2166136261, b = 2246822519;
    for (let i = 0; i < text.length; i += 1) {
      const c = text.charCodeAt(i); a = Math.imul(a ^ c, 16777619); b = Math.imul(b ^ c, 3266489917);
    }
    return `${text.length}:${(a >>> 0).toString(16)}:${(b >>> 0).toString(16)}`;
  };
  const number = (value, fallback, min, max) => {
    const n = Number(value); return Number.isFinite(n) ? Math.max(min, Math.min(max, Math.floor(n))) : fallback;
  };
  const safeEnd = (source, start, end) => {
    if (end > start && end < source.length && /[\uD800-\uDBFF]/.test(source[end - 1]) && /[\uDC00-\uDFFF]/.test(source[end])) return end - 1;
    return end;
  };
  function pagePayload(sourceInput, key, itemsInput = [], args = {}, metadata = {}) {
    const source = String(sourceInput || '');
    const items = Array.isArray(itemsInput) ? itemsInput : [];
    const maxBytes = number((args.maxBytes ?? args.max_bytes) || 64000, 64000, 4096, 96000);
    const sourceFingerprint = fingerprint(source + '\u0000' + String(metadata.snapshot_revision || '') + '\u0000' + JSON.stringify(items));
    const expected = String(args.expectedFingerprint ?? args.expected_fingerprint ?? '');
    if (expected && expected !== sourceFingerprint) return { ok: false, error: 'snapshot_changed', message: 'La sorgente è cambiata fra le pagine: rileggere il target, non unire snapshot diversi.', source_fingerprint: sourceFingerprint };
    let offset = number(args.offset, 0, 0, source.length);
    if (offset > 0 && /[\uDC00-\uDFFF]/.test(source[offset]) && /[\uD800-\uDBFF]/.test(source[offset - 1])) offset -= 1;
    const itemOffset = number(args.interactiveOffset ?? args.interactive_offset, 0, 0, items.length);
    const maxItems = number((args.maxItems ?? args.max_items) || 60, 60, 1, 100);
    const maxChars = number((args.maxChars ?? args.max_chars) || 24000, 24000, 32, 24000);
    const result = { ...metadata, ok: true, [key]: '', interactive: [], source_fingerprint: sourceFingerprint,
      fingerprint_algorithm: 'noncryptographic_fnv1a32x2_consistency_only', offset_unit: 'utf16_code_units',
      offset, total_chars: source.length, interactive_offset: itemOffset, total_interactive: items.length,
      complete: false, truncated: false, max_bytes: maxBytes, next_offset: null, next_interactive_offset: null };
    // Reserve at least half the payload for descriptors and metadata.
    const textBudget = Math.min(24000, Math.max(128, Math.floor((maxBytes - bytes(result) - 2048) / 2)));
    let lo = offset, hi = Math.min(source.length, offset + maxChars);
    while (lo < hi) {
      const mid = Math.ceil((lo + hi) / 2);
      if (bytes(source.slice(offset, mid)) <= textBudget) lo = mid; else hi = mid - 1;
    }
    const end = safeEnd(source, offset, lo);
    result[key] = source.slice(offset, end);
    let i = itemOffset;
    for (; i < items.length && i - itemOffset < maxItems; i += 1) {
      result.interactive.push(items[i]);
      if (bytes(result) > maxBytes - 2048) { result.interactive.pop(); break; }
    }
    if (i === itemOffset && i < items.length && !result.interactive.length) return { ok: false, error: 'snapshot_item_too_large', message: 'Descrittore oltre budget: usare un selector più mirato.', max_bytes: maxBytes };
    result.next_offset = end < source.length ? end : null;
    result.next_interactive_offset = i < items.length ? i : null;
    result.complete = result.next_offset === null && result.next_interactive_offset === null;
    result.has_more = !result.complete;
    result.next_arguments = result.complete ? null : { selector: String(args.selector || ''), offset: end,
      interactive_offset: i, expected_fingerprint: sourceFingerprint, max_bytes: maxBytes, max_items: maxItems,
      max_chars: maxChars, frame_id: Number(args.frameId ?? args.frame_id ?? 0), includeInteractive: Boolean(args.includeInteractive) };
    measure(result);
    if (result.delivered_bytes > maxBytes || (end === offset && offset < source.length)) return { ok: false, error: 'snapshot_budget_too_small', max_bytes: maxBytes };
    return result;
  }
  globalThis.__RPSUITE_OBSERVATION_BUDGET_V1__ = Object.freeze({ pagePayload, bytes, measure, fingerprint, maxBytes: 96000 });
})();
