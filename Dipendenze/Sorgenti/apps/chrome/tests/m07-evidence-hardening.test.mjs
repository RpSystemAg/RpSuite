import test from 'node:test';
import assert from 'node:assert/strict';
import { classifyStepEvidence } from '../lib/effect-verification.js';
import { validateCdpCommand } from '../lib/policy.js';

test('M07: only genuine boolean outcome, never coerced web/bridge value', () => {
  for (const key of ['applicationAccepted','effectVerified','application_effect_verified']) {
    for (const value of ['true','false',1,0, '1', '0', [], {value:true}, 'TRUE']) {
      const out = classifyStepEvidence({type:'cdp'}, {[key]:value}, {});
      assert.equal(out.applicationAccepted, null, key+' coercion '+String(value));
    }
    for (const value of [true,false]) {
      const out = classifyStepEvidence({type:'cdp'}, {[key]:value}, {});
      assert.equal(out.applicationAccepted, value, key+' boolean');
    }
  }
});

test('M07: an unverified CDP mutation stays unknown even with transport receipt', () => {
  const out=classifyStepEvidence({type:'cdp', method:'Input.dispatchMouseEvent'},
    {executed:true,ok:true,verified:true,transport:'chrome_debugger'}, {});
  assert.equal(out.applicationAccepted,null);
  assert.equal(out.verificationStrength,'transport_or_ui_dispatch');
});

test('M07: cross-origin navigation history is not exposed through raw diagnostic CDP', () => {
  assert.equal(validateCdpCommand('Page.getNavigationHistory',{},'raw').ok,false);
  assert.equal(validateCdpCommand('Page.getNavigationHistory',{},'internal').ok,true);
  assert.equal(validateCdpCommand('Page.getFrameTree',{},'raw').ok,true);
  assert.equal(validateCdpCommand('Runtime.evaluate',{},'raw').ok,false);
});
