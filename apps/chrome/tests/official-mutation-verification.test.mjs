import assert from 'node:assert/strict';
import { evaluateOfficialMutationReadback } from '../lib/official-mutation-verification.js';

assert.deepEqual(
  evaluateOfficialMutationReadback({ type: 'fill', value: 'https://idealmarket1987.com/b2b/' }, { target: { value: '' } }, { target: { supported: true, value: 'https://idealmarket1987.com/b2b/' } }, {}),
  { applicationAccepted: true, verificationStrength: 'dom_value_readback', reason: 'value_matches' },
);
assert.equal(
  evaluateOfficialMutationReadback({ type: 'fill', value: 'abc' }, { target: { value: '' } }, { target: { supported: true, value: 'ab' } }, {}).applicationAccepted,
  false,
);
assert.equal(
  evaluateOfficialMutationReadback({ type: 'click' }, { url: 'https://example.com/a', domVersion: 1, target: {} }, { url: 'https://example.com/a', domVersion: 2, target: {} }, {}).applicationAccepted,
  true,
);
assert.equal(
  evaluateOfficialMutationReadback({ type: 'click' }, { target: { tag: 'input', active: false } }, { target: { tag: 'input', active: true } }, {}).applicationAccepted,
  true,
);
assert.equal(
  evaluateOfficialMutationReadback({ type: 'click' }, { target: { tag: 'button', active: false }, domVersion: 1 }, { target: { tag: 'button', active: false }, domVersion: 1 }, {}).applicationAccepted,
  null,
);
assert.equal(
  evaluateOfficialMutationReadback({ type: 'check', checked: true }, { target: { checked: false } }, { target: { checked: true } }, {}).applicationAccepted,
  true,
);
assert.equal(
  evaluateOfficialMutationReadback({ type: 'select', value: 'it' }, { target: { selectedValues: ['en'] } }, { target: { selectedValues: ['it'] } }, {}).applicationAccepted,
  true,
);
assert.equal(
  evaluateOfficialMutationReadback({ type: 'fill', value: 'abc' }, { target: { value: '' } }, { target: { supported: true, value: 'abc' } }, { application_effect_verified: false }).applicationAccepted,
  true,
  'legacy provider false without observed/checked evidence must not suppress resident readback',
);
assert.equal(
  evaluateOfficialMutationReadback({ type: 'fill', value: 'abc' }, { target: { value: '' } }, { target: { supported: true, value: 'abc' } }, { application_effect_verified: false, application_effect_observed: true }).applicationAccepted,
  false,
  'explicit provider rejection with observed application effect remains authoritative',
);
console.log('official-mutation-verification: ok');
