import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import {authorizeAdoptedTabReplacement} from '../lib/tab-replacement-provenance.js';

const record={adoptedExternal:true,manualConsent:{
  source:'chrome_native_context_menu',origin:'https://fixture.test',windowId:7
}};
const candidate={id:21,windowId:7,url:'https://fixture.test/next'};
test('M11: tab replacement cannot transplant manual consent to a different tab ID',()=>{
  // Approval is tab-ID bound. Matching origin/window does not renew it.
  assert.equal(authorizeAdoptedTabReplacement(record,candidate).ok,false);
  assert.equal(authorizeAdoptedTabReplacement({adoptedExternal:false},candidate).ok,true);
});
test('M11: modified origin, window or legacy provenance refuses migration',()=>{
  for(const tab of [
    {...candidate,url:'https://other.test/next'},
    {...candidate,url:'https://fixture.test.evil.invalid/'},
    {...candidate,url:'file:///C:/private'},
    {...candidate,windowId:8},
    {...candidate,id:-1},
  ])assert.equal(authorizeAdoptedTabReplacement(record,tab).ok,false,JSON.stringify(tab));
  for(const invalid of [
    {...record,manualConsent:null},
    {...record,manualConsent:{origin:'https://fixture.test',windowId:7}},
    {...record,manualConsent:{source:'sender_message',origin:'https://fixture.test',windowId:7}},
  ])assert.equal(authorizeAdoptedTabReplacement(invalid,candidate).ok,false);
});
test('M11: service worker gates tab replacement before persisting migration',()=>{
  const s=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
  const start=s.indexOf('async function handleTabReplacement(');
  const end=s.indexOf('chrome.tabs.onReplaced.addListener',start);
  assert.ok(start>=0&&end>start);
  const block=s.slice(start,end);
  assert.match(block,/authorizeAdoptedTabReplacement\(previous, addedTab\)/);
  assert.ok(block.indexOf('authorizeAdoptedTabReplacement(previous, addedTab)') < block.indexOf('migrateTabReplacementState('));
});
