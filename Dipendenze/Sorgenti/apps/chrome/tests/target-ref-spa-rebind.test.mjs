import fs from 'node:fs';
import assert from 'node:assert/strict';

const worker = fs.readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');
const runtime = fs.readFileSync(new URL('../page-runtime.js', import.meta.url), 'utf8');

// Resident execution uses persistent CDP identity; page-runtime remains isolated legacy code.
assert.ok(worker.includes('resolveCdpElementRef(id, requestedRef, args)'));
assert.ok(worker.includes('chooseUniqueRebindCandidate(stored.descriptor, ranked)'));
assert.ok(worker.includes('saveCdpTabRegistry(id, { ...(registry || {}), ...identity, refs })'));
const resident = worker.slice(worker.indexOf('async function runCdpDomAction('), worker.indexOf('// Chrome paints'));
assert.ok(!resident.includes('pageRuntimeRequest'));
assert.ok(!resident.includes('executeScript'));
assert.ok(resident.includes('semantic_target_stale'));
const dispatch = worker.slice(worker.indexOf('async function runDomAction('), worker.indexOf('async function recoverMainDocumentObservation('));
assert.ok(dispatch.includes('args.targetRef'), 'the isolated read must never consume a persistent CDP reference');

// MV3 suspension between snapshot and click must not destroy the page-runtime
// authority needed to recover a same-document targetRef.
assert.ok(!runtime.includes('registry.targets.delete(ref); registry.observed?.delete(ref);'), 'disconnected SPA nodes still delete their immutable targetRef descriptor');
assert.ok(runtime.includes('now - Number(observed.observedAt || 0) > 5 * 60 * 1000'), 'page-runtime descriptor retention is not bounded by age');
assert.ok(runtime.includes('registry.observed.size - 2048'), 'page-runtime descriptor retention is not bounded by size');
assert.ok(runtime.includes('requestedRef.startsWith(`prst_${registry.token}_e`)'), 'page runtime cannot authenticate a targetRef against its own document token');
assert.ok(runtime.includes('args.targetRefRebindAllowed || belongsToCurrentRegistry'), 'rebind still depends solely on volatile MV3 service-worker memory');
assert.ok(runtime.includes('candidates = allInteractive().filter(visible)'), 'same-document semantic fallback is missing when the exact SPA CSS path changes');

// The page runtime may rebind only a uniquely matching live element and must
// preserve the original targetRef after semantic verification.
assert.ok(runtime.includes('target_ref_rebound_from_snapshot'), 'SPA target rebind path missing');
assert.ok(runtime.includes('if (candidates.length === 1)'), 'targetRef rebind is not uniqueness-gated');
assert.ok(runtime.includes('registry.targets.set(requestedRef, target)'), 'original targetRef is not rebound to the verified replacement node');
assert.ok(runtime.includes('registry.refs.set(target, requestedRef)'), 'replacement node is not bound back to the original ref');
assert.ok(runtime.includes('< 0.9'), 'semantic rebind threshold is too weak or missing');
assert.ok(runtime.includes('non può essere riassociato in modo univoco'), 'ambiguous/missing rebind does not fail closed');

console.log('target-ref-spa-rebind: ok');
