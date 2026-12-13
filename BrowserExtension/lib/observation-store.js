// Ephemeral readback for large JS results. Reading a page never re-executes JS.
// A worker restart/TTL expiry is explicit; callers must not replay mutations.
export function createObservationStore({ now = () => Date.now(), ttlMs = 300000, maxBytes = 8388608, maxEntries = 4 } = {}) {
  const entries = new Map();
  const prune = () => { for (const [id, row] of entries) if (now() >= row.expiresAt) entries.delete(id); };
  return {
    put(source, tabId, metadata = {}) {
      prune();
      const size = new TextEncoder().encode(source).byteLength;
      if (size > maxBytes) throw Object.assign(new Error('Risultato oltre il limite del readback temporaneo; produrre dati mirati.'), { code: 'javascript_result_too_large', details: { bytes: size, maxBytes, deliveryAttempted: true, doNotReplay: true } });
      let total = [...entries.values()].reduce((sum, row) => sum + row.bytes, 0);
      while (entries.size && (entries.size >= maxEntries || total + size > maxBytes)) {
        const oldest = entries.keys().next().value; total -= entries.get(oldest).bytes; entries.delete(oldest);
      }
      const id = `js_${crypto.randomUUID()}`;
      entries.set(id, { source, tabId: Number(tabId), metadata, bytes: size, expiresAt: now() + ttlMs });
      return id;
    },
    read(id, tabId, args = {}) {
      prune(); const row = entries.get(id);
      if (!row || row.tabId !== Number(tabId)) return { ok: false, error: 'javascript_result_unavailable', do_not_replay: true, message: 'Readback scaduto, worker riavviato o tab errato. Non rieseguire uno script mutante.' };
      const page = globalThis.__RPSUITE_OBSERVATION_BUDGET_V1__.pagePayload(row.source, 'json', [], args, { tabId: row.tabId, ...row.metadata, result_ref: id, result_encoding: 'json', expires_at: row.expiresAt });
      if (page.next_arguments) page.next_arguments.result_ref = id;
      globalThis.__RPSUITE_OBSERVATION_BUDGET_V1__.measure(page);
      return page;
    },
  };
}
