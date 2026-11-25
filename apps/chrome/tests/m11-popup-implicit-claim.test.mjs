import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

test('M11: a page-created popup must not become an owned tab merely from openerTabId', async()=>{
  const source=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
  const from=source.indexOf('async function inheritOwnedPopup(tab) {');
  const to=source.indexOf('\nchrome.tabs.onCreated.addListener',from);
  assert.ok(from>0 && to>from);
  let registrations=0,updates=0,logWrites=0;
  const sandbox={
    URL,
    ownedTab:async id=>id===11 ? {tabId:11,laneId:'owner-A',taskId:'task-A'} : null,
    registerOwnedTab:async id=>{registrations++;return {tabId:id};},
    updateOwnedTab:async()=>{updates++;},
    appendLog:async()=>{logWrites++;},
    isRestrictedLocalUrl:()=>false,
  };
  vm.createContext(sandbox);
  vm.runInContext(source.slice(from,to)+'\n;globalThis.evaluatePopup=inheritOwnedPopup;',sandbox);
  const result=await sandbox.evaluatePopup({
    id:99,openerTabId:11,windowId:1,url:'https://fixture.test/scripted-popup'
  });
  assert.equal(result,null);
  assert.equal(registrations,0,'opener id does not establish trusted creation provenance');
  assert.equal(updates,0);
  assert.equal(logWrites,0);
});
