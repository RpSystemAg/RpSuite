import assert from 'node:assert/strict';
import { classifyStepEvidence } from '../lib/effect-verification.js';

const step = { type: 'open_tab', url: 'https://search.google.com/search-console/' };
const concrete = {
  applicationAccepted: false,
  effectVerified: false,
  created: true,
  ownedBeforeNavigation: true,
  url: 'https://search.google.com/search-console?resource_id=https://idealmarket1987.com/',
  domEvidence: { hasDocumentElement: true, readyState: 'interactive' },
};
const verdict = classifyStepEvidence(step, concrete, {
  actualUrl: concrete.url,
  urlMatched: true,
});
assert.equal(verdict.applicationAccepted, true, 'concrete created-tab readback must override legacy provider false');
assert.equal(verdict.verificationStrength, 'observed_ui_state');

const weak = classifyStepEvidence(step, { applicationAccepted: false, effectVerified: false, created: true }, { actualUrl: '', urlMatched: false });
assert.equal(weak.applicationAccepted, false, 'incomplete creation evidence must remain rejected');

console.log('new-page-postcondition: ok');
