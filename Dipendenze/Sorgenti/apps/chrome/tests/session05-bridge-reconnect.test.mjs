import assert from 'node:assert/strict';
class ResidentEvent { listeners=[]; addListener(fn){this.listeners.push(fn)} fire(...args){for(const fn of this.listeners)fn(...args)} }
const clicked=new ResidentEvent(), updated=new ResidentEvent(), removed=new ResidentEvent(), detached=new ResidentEvent();
let tab={id:71,windowId:3,url:'https://example.test/a'}, nativeAttempts=0;
globalThis.chrome={runtime:{onInstalled:new ResidentEvent(),connectNative(){nativeAttempts++;throw Error('native transport forbidden')}},contextMenus:{create(){},onClicked:clicked},tabs:{get:async()=>({...tab}),onUpdated:updated,onRemoved:removed,onDetached:detached},windows:{getAll:async()=>[{id:3,type:'normal'}]}};
try {
 const resident=await import('../lib/resident-tab-consent.js');
 assert.equal((await resident.ensureRpBrowserBridge()).connected,false);
 assert.equal(nativeAttempts,0);
 assert.equal(await resident.hasBrowserWindows(),true);
 await assert.rejects(resident.consumeRpBrowserExistingTabConsent(tab),/consent_required/);
 async function grant(){clicked.fire({menuItemId:'rpsuite-authorize-existing-tab'},{...tab});await Promise.resolve();await Promise.resolve();}
 await grant();
 const consent=await resident.consumeRpBrowserExistingTabConsent(tab);
 assert.equal(resident.rpBrowserExistingTabScopeActive(tab.id,consent),true);
 await assert.rejects(resident.consumeRpBrowserExistingTabConsent(tab),/consent_required/);
 updated.fire(tab.id,{url:'https://other.test/'});
 assert.equal(resident.rpBrowserExistingTabScopeActive(tab.id,consent),false);
 await grant(); const moved=await resident.consumeRpBrowserExistingTabConsent(tab);
 detached.fire(tab.id,{oldWindowId:3});
 assert.equal(resident.rpBrowserExistingTabScopeActive(tab.id,moved),false);
 await grant(); const closed=await resident.consumeRpBrowserExistingTabConsent(tab);
 removed.fire(tab.id);
 assert.equal(resident.rpBrowserExistingTabScopeActive(tab.id,closed),false);
 assert.equal(resident.rpBridgeCreatedTabScope(tab.id),false);
 assert.equal(nativeAttempts,0);
 console.log('Resident consent: no native transport, one-time grant, navigation, move and close revocation passed');
} finally {delete globalThis.chrome}
