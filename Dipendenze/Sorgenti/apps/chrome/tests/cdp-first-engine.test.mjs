import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';
import {
  CDP_FIRST_ENGINE_VERSION,
  makeCdpElementRef,
  parseCdpElementRef,
  isCdpElementRef,
  chooseUniqueRebindCandidate,
  normalizePersistentDescriptor,
  pruneRegistryState,
} from '../lib/cdp-first-engine.js';
import { rankSemanticTargets } from '../lib/semantic-ranking.js';

const ref = makeCdpElementRef({ tabId: 155, documentEpoch: 7, frameKey: 'root', backendDOMNodeId: 9441 });
assert.equal(ref, 'cdp_t155_d7_froot_b9441');
assert.equal(isCdpElementRef(ref), true);
assert.deepEqual(parseCdpElementRef(ref), { ref, tabId: 155, documentEpoch: 7, frameKey: 'root', backendDOMNodeId: 9441 });
assert.equal(isCdpElementRef('prst_abc_e1'), false);

const expected = normalizePersistentDescriptor({
  targetRef: ref, tabId: 155, documentEpoch: 7, backendDOMNodeId: 9441,
  role: 'treeitem', accessibleName: 'Spedizione e resi', text: 'Spedizione e resi', tag: 'a', href: '/shipping', clickable: true,
});
const good = normalizePersistentDescriptor({
  targetRef: 'cdp_t155_d7_froot_b9555', tabId: 155, documentEpoch: 7, backendDOMNodeId: 9555,
  role: 'treeitem', accessibleName: 'Spedizione e resi', text: 'Spedizione e resi', tag: 'a', href: '/shipping', clickable: true,
});
const wrong = normalizePersistentDescriptor({
  targetRef: 'cdp_t155_d7_froot_b9666', tabId: 155, documentEpoch: 7, backendDOMNodeId: 9666,
  role: 'treeitem', accessibleName: 'Origini dati', text: 'Origini dati', tag: 'a', href: '/datasources', clickable: true,
});
let ranked = rankSemanticTargets([wrong, good], { role: expected.role, name: expected.accessibleName, text: expected.text, intendedAction: 'click' }, { limit: 4 });
let chosen = chooseUniqueRebindCandidate(expected, ranked);
assert.equal(chosen.ok, true);
assert.equal(chosen.target.backendDOMNodeId, 9555);

const duplicate = normalizePersistentDescriptor({ ...good, targetRef: 'cdp_t155_d7_froot_b9777', backendDOMNodeId: 9777 });
ranked = rankSemanticTargets([good, duplicate], { role: expected.role, name: expected.accessibleName, text: expected.text, intendedAction: 'click' }, { limit: 4 });
chosen = chooseUniqueRebindCandidate(expected, ranked);
assert.equal(chosen.ok, false);
assert.equal(chosen.reason, 'rebind_ambiguous');

const pruned = pruneRegistryState({ schema: 'x', tabs: {
  '155': { updatedAt: Date.now(), refs: Object.fromEntries(Array.from({length: 800}, (_,i) => [`r${i}`, {capturedAt:i}])) },
  '999': { updatedAt: 1, refs: {} },
}}, Date.now());
assert.equal(pruned.schema, 'rpsuite.cdp-element-registry.v1');
assert.ok(Object.keys(pruned.tabs['155'].refs).length <= 768);
assert.equal(pruned.tabs['999'], undefined);

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const sw = fs.readFileSync(path.join(root, 'service-worker.js'), 'utf8');
const manifest = JSON.parse(fs.readFileSync(path.join(root, 'manifest.json'), 'utf8'));
assert.equal(CDP_FIRST_ENGINE_VERSION, '3.0.0');
assert.ok(manifest.permissions.includes('debugger'));
assert.ok(!manifest.permissions.includes('nativeMessaging'));
assert.match(sw, /from "\.\/lib\/resident-tab-consent\.js";/);
assert.doesNotMatch(sw, /from "\.\/lib\/rp-playwright-extension-bridge\.js";/);
assert.match(sw, /DOMSnapshot\.captureSnapshot/);
assert.match(sw, /Accessibility\.getFullAXTree/);
assert.match(sw, /Input\.dispatchMouseEvent/);
assert.match(sw, /CDP_ELEMENT_REGISTRY/);
assert.match(sw, /chrome\.storage\.local\.set\(\{ \[STORAGE_KEYS\.CDP_ELEMENT_REGISTRY\]/);
assert.match(sw, /CDP_REGISTRY_TTL_MS/);
assert.match(sw, /async function dropCdpTabRegistry\(tabId\)/);
assert.match(sw, /await dropCdpTabRegistry\(id\)\.catch/);
assert.match(sw, /if \(isCdpElementRef\(requestedRef\)\)/);
assert.match(sw, /resolveCdpElementRef\(id, requestedRef, args\)/);
assert.match(sw, /mergeCdpFirstSnapshot\(tabId, result, args\)/);
assert.match(sw, /callCdpDomPrimitive\(tabId, action, args/);
assert.match(sw, /ensureCdpElementActionable\(tabId, located\)/);
assert.match(sw, /const candidates = captured.candidates/);
assert.match(sw, /sourceOfTruth: "chrome_debugger_cdp"/);
assert.match(sw, /Page\.frameNavigated.*DOM\.documentUpdated.*Runtime\.executionContextDestroyed/s);
assert.match(sw, /pageRuntimeRole: "explicit_compatibility_only"/);
console.log('cdp-first-engine: ok');
