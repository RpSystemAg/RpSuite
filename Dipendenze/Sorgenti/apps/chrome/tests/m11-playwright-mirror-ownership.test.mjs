import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

function fixture(authorized) {
  const s=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
  const from=s.indexOf('  if (resolvedTabId && liveTab && !(await ownedTab(resolvedTabId).catch(() => null))) {');
  const to=s.indexOf('\n  let normalizedResult = {',from);
  assert.ok(from>0 && to>from,'must check real Playwright mirror dispatch source');
  let registrations=0;
  const sandbox={
    resolvedTabId:42,liveTab:{id:42,url:'https://personal.test/tab',title:'Page'},
    actionResult:{tabId:42,created:authorized},
    state:{taskId:'task',arguments:{_prstudio_lane_id:'lane'}},
    ownedTab:async()=>null,
    rpBridgeCreatedTabScope:()=>authorized,
    registerOwnedTab:async()=>{registrations++;},
    URL,
    codedError:(code,message)=>Object.assign(Error(message),{code}),
  };
  vm.createContext(sandbox);
  vm.runInContext('globalThis.run=async()=>{\n'+s.slice(from,to)+'\n};',sandbox);
  return {run:sandbox.run,get registrations(){return registrations;}};
}
test('M11: untrusted provider tab ID must not mirror into agent ownership',async()=>{
  const f=fixture(false);
  await assert.rejects(f.run(),e=>e.code==='playwright_mirror_tab_not_owned');
  assert.equal(f.registrations,0);
});
test('M11: extension-created bridge tab retains legitimate mirror to resident registry',async()=>{
  const f=fixture(true);
  await f.run();
  assert.equal(f.registrations,1);
});
