import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

function fixture() {
  const source=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
  const from=source.indexOf('async function registerAdoptedTab(tabId, meta = {}) {');
  const to=source.indexOf('\nasync function adoptUserTabs(',from);
  const closeFrom=source.indexOf('async function closeOwnedAgentTab(');
  const closeTo=source.indexOf('\nasync function ',closeFrom+1);
  assert.ok(from>=0 && to>from, 'must test the real M11 service worker source');
  assert.ok(closeFrom>=0 && closeTo>closeFrom, 'must test the real close path');
  const registry={};
  const live=new Map([[17,{id:17,windowId:2,url:'https://fixture.test/orders',title:'Personal'}]]);
  let grants=0, writes=0, removals=0, cleanups=0;
  const grantFn=async id=>{
    grants++;
    if(!allowGrant)throw Error('browser_existing_tab_consent_required');
    allowGrant=false;
    return {tabId:id.id,windowId:2,origin:'https://fixture.test',grantedAt:12345};
  };
  let allowGrant=false;
  const sandbox={
    console,Date,URL,crypto,
    chrome:{tabs:{get:async id=>live.get(id)||null,remove:async id=>{removals++;live.delete(id);}}},
    getTabRegistry:async()=>({...registry}),
    saveTabRegistry:async rows=>{writes++;for(const k of Object.keys(registry))delete registry[k];Object.assign(registry,rows);},
    installHumanInteractionProbe:async()=>{},
    codedError:(code,message,details)=>Object.assign(Error(message),{code,details}),
    assertOwnedTab:async id=>registry[id],
    cleanupTaskRuntime:async()=>{cleanups++;},
    getActiveTask:async()=>null,
    intentionalTabCloses:new Set(),
    promiseWithTimeout:async result=>result,
    unregisterOwnedTab:async id=>{delete registry[id];},
    clearTabAffinityForTab:async()=>{},
    isRestrictedLocalUrl:()=>false,
    consumeRpBrowserExistingTabConsent:grantFn,
    // The real bridge checks that native Chrome consent remains bound to the
    // exact tab and origin. Mirror that contract in this isolated SW fixture.
    rpBrowserExistingTabScopeActive:(id,consent)=>{
      const current=live.get(Number(id));
      return grants>0 && !!current && consent?.source==='chrome_native_context_menu'
        && consent?.origin===new URL(current.url).origin
        && Number(consent?.windowId)===Number(current.windowId);
    },
  };
  vm.createContext(sandbox);
  vm.runInContext(source.slice(from,to)+'\n'+source.slice(closeFrom,closeTo)
    +'\n;globalThis.adopt=registerAdoptedTab;globalThis.close=(id)=>closeOwnedAgentTab(null,id)',sandbox);
  return {adopt:sandbox.adopt,close:sandbox.close,registry,live,consent:()=>{allowGrant=true;},
    get writes(){return writes;},get grants(){return grants;},get removals(){return removals;},get cleanups(){return cleanups;}};
}

test('M11 P0: resident bridge must not auto-claim a personal tab without Chrome consent',async()=>{
  const f=fixture();
  await assert.rejects(f.adopt(17,{laneId:'lane-A'}),/browser_existing_tab_consent_required/);
  assert.equal(f.writes,0,'denial must precede storage mutation');
  assert.equal(Object.keys(f.registry).length,0);
});

test('M11 P0: consent is one-use, scoped to origin/window and persists provenance',async()=>{
  const f=fixture();
  f.consent();
  const record=await f.adopt(17,{laneId:'lane-A'});
  assert.equal(record.tabId,17);
  assert.equal(record.adoptedExternal,true);
  assert.equal(record.manualConsent.source,'chrome_native_context_menu');
  assert.equal(record.manualConsent.origin,'https://fixture.test');
  assert.equal(record.manualConsent.windowId,2);
  assert.equal(f.grants,1);
  const repeat=await f.adopt(17,{laneId:'lane-A'});
  assert.equal(repeat.manualConsent.origin,'https://fixture.test');
  assert.equal(f.grants,1,'same valid owner should not require duplicate grant');
  f.live.get(17).url='https://other.test/orders';
  await assert.rejects(f.adopt(17,{laneId:'lane-A'}),error=>error.code==='browser_existing_tab_scope_changed');
  assert.equal(f.registry[17].manualConsent.origin,'https://fixture.test');
});

test('M11 P0: mismatch of lane cannot steal consented tab',async()=>{
  const f=fixture();
  f.consent();
  await f.adopt(17,{laneId:'lane-A'});
  await assert.rejects(f.adopt(17,{laneId:'lane-B'}),error=>error.code==='tab_lane_conflict');
  assert.equal(f.registry[17].laneId,'lane-A');
});

test('closing a tab rejects a personal tab that the user authorized for automation',async()=>{
  const f=fixture();
  f.consent();
  await f.adopt(17,{laneId:'lane-A'});
  await assert.rejects(f.close(17),error=>error.code==='agent_tab_close_requires_created_tab' && error.details.executed===false);
  assert.equal(f.removals,0);
  assert.equal(f.cleanups,0);
  assert.equal(f.live.has(17),true);
  assert.equal(f.registry[17].laneId,'lane-A');
});

test('closing an Agent-created tab removes it and verifies its absence',async()=>{
  const f=fixture();
  f.registry[17]={tabId:17,ownershipNonce:'fixture-agent-owned',adoptedExternal:false};
  const result=await f.close(17);
  assert.equal(result.verifiedAbsent,true);
  assert.equal(f.removals,1);
  assert.equal(f.live.has(17),false);
  assert.equal(f.registry[17],undefined);
});
