import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {
  authorizeBridgeCdpCommand as auth,
  authorizeBridgeTabCreation as tab,
  bridgeChildSessionEvent as child
} from '../lib/bridge-cdp-policy.js';

const source=fs.readFileSync(new URL('../lib/bridge-cdp-policy.js',import.meta.url),'utf8');
const slice=source.slice(0,source.indexOf('const BLOCKED_METHODS'));
assert.ok(slice.length>1000,'CDP policy introspection section changed');
const sb={};
vm.runInNewContext(slice+
 '\n globalThis.reflect={methods:CDP_METHOD_PARAMETERS,struct:CDP_STRUCTURED_FIELDS,scalar:CDP_SCALAR_FIELDS};',sb);
const {methods,struct,scalar}=sb.reflect;
const ids=Object.keys(methods);
const fields=ids.flatMap(method=>methods[method].map(key=>({method,key})));
const root={ownedTab:true,attachedTab:true,knownChildSessionIds:['child-1']};
const attachedChild={...root,sessionId:'child-1'};
const manual={...root,manualExistingTab:true};
const childManual={...attachedChild,manualExistingTab:true};
const defaultParams=method=>method==='Page.navigate'?{url:'https://example.test/'}:
 method==='Page.createIsolatedWorld'?{frameId:'frame-1'}:{};
const valid=method=>auth(method,defaultParams(method),root);
const forbidden=['Page.crash','Page.setWebLifecycleState','Page.setBypassCSP',
 'Runtime.terminateExecution','DOM.setFileInputFiles','Page.setDownloadBehavior',
 'Page.getNavigationHistory','Page.navigateToHistoryEntry','Network.setCookie',
 'Network.setCookies','Network.getCookies','Network.getAllCookies',
 'Network.deleteCookies','Network.clearBrowserCookies','Network.clearBrowserCache'];
const malformed=[
 null,false,123,'x',[],[1],Object.create(null)
];
test('R22 exact 113 method / 304 field classified inventory, no untyped fields, no dangerous global method',()=>{
 assert.equal(ids.length,113);
 assert.equal(fields.length,304);
 assert.equal(new Set(ids).size,113);
 for(const {method,key} of fields)assert.ok(Object.hasOwn(struct[method]||{},key) || Object.hasOwn(scalar,key),method+'.'+key);
 for(const name of forbidden)assert.equal(ids.includes(name),false,name);
});
test('R22 all 113 enumerated CDP commands admitted ONLY in owned, attached root tab scope',()=>{
 for(const method of ids) assert.equal(valid(method).ok,true,method);
});
test('R22 all 113 method contexts denied when tab not owned, including attached fake child',()=>{
 for(const method of ids)for(const ctx of [
  {...root,ownedTab:false},{...attachedChild,ownedTab:false},
  {...manual,ownedTab:false},{...childManual,ownedTab:false}
 ])assert.equal(auth(method,defaultParams(method),ctx).code,'bridge_cdp_tab_not_owned',method);
});
test('R22 all 113 method contexts denied when root or existing tab lacks debugger attach',()=>{
 for(const method of ids)for(const ctx of [
  {...root,attachedTab:false},{...attachedChild,attachedTab:false},
  {...manual,attachedTab:false},{...childManual,attachedTab:false}
 ])assert.equal(auth(method,defaultParams(method),ctx).code,'bridge_cdp_tab_not_attached',method);
});
test('R22 all 113 method contexts denied for forged/stale/unknown child CDP session',()=>{
 for(const method of ids)for(const ctx of [
  {...root,sessionId:'stale'},
  {...root,sessionId:'foreign'},
  {...manual,sessionId:'stale'}
 ])assert.equal(auth(method,defaultParams(method),ctx).code,'bridge_cdp_session_not_owned',method);
});
test('R22 all 113 CDP commands accepted on an explicitly known, owned+attached child scope',()=>{
 for(const method of ids)assert.equal(auth(method,defaultParams(method),attachedChild).ok,true,method);
});
test('R22 all 113 methods fail closed for unknown fields on root, child and manually adopted scopes',()=>{
 for(const method of ids)for(const ctx of [root,attachedChild,manual,childManual]){
  const x=auth(method,{...defaultParams(method),__forged_extra:'unsafe'},ctx);
  assert.equal(x.code,'bridge_cdp_parameter_unclassified',method);
 }
});
test('R22 every one of 304 fields rejects incompatible scalar or complex value on all four allowed contexts',()=>{
 for(const {method,key} of fields){
  const kind=scalar[key];
  const invalid=kind==='boolean'?123:kind==='string'?false:
      Object.hasOwn(struct[method]||{},key)?123:'not-a-number';
  for(const ctx of [root,attachedChild,manual,childManual]){
    const p={...defaultParams(method),[key]:invalid};
    assert.equal(auth(method,p,ctx).ok,false,'typed param allowed '+method+'.'+key);
  }
 }
});
test('R22 browser-wide methods and dangerous profile APIs rejected regardless of child/root/manual',()=>{
 for(const method of [...forbidden,'Browser.setDownloadBehavior','Target.createTarget','Target.closeTarget','Page.terminateExecution','Storage.clearDataForOrigin'])for(const ctx of [root,attachedChild,manual,childManual]){
  assert.equal(auth(method,{},ctx).ok,false,method);
 }
});
test('R22 metadata-only Browser.getVersion root and child scopes, forbidden unknown params',()=>{
 for(const ctx of [root,attachedChild]){
  assert.equal(auth('Browser.getVersion',{},ctx).ok,true);
  assert.equal(auth('Browser.getVersion',{secret:'x'},ctx).code,'bridge_cdp_browser_version_params_forbidden');
 }
});
test('R22 autoattach narrowed to child target types, no unsolicited debugger start',()=>{
 for(const ctx of [root,attachedChild,manual]){
  assert.equal(auth('Target.setAutoAttach',{autoAttach:true,flatten:true,waitForDebuggerOnStart:false,
    filter:[{type:'iframe'},{type:'worker'}]},ctx).ok,true);
  assert.equal(auth('Target.setAutoAttach',{autoAttach:false,flatten:true},ctx).ok,true);
  for(const bad of [
    {autoAttach:true,flatten:false,filter:[{type:'iframe'}]},
    {autoAttach:true,flatten:true,waitForDebuggerOnStart:true,filter:[{type:'iframe'}]},
    {autoAttach:true,flatten:true},
    {autoAttach:true,flatten:true,filter:[{type:'page'}]},
    {autoAttach:true,flatten:true,filter:[{type:'iframe',exclude:true}]},
    {autoAttach:true,flatten:true,filter:[{type:'worker'},{type:'worker'}]},
    {autoAttach:true,flatten:true,filter:[{type:'worker',unexpected:true}]},
    {autoAttach:true,flatten:true,filter:'worker'},
  ]) assert.equal(auth('Target.setAutoAttach',bad,ctx).ok,false,JSON.stringify(bad));
 }
});
test('R22 Target.getTargetInfo scoped to owned root only and forbidden target IDs',()=>{
 for(const ctx of [root,manual])assert.equal(auth('Target.getTargetInfo',{},ctx).ok,true);
 for(const ctx of [attachedChild,childManual])assert.equal(auth('Target.getTargetInfo',{},ctx).code,'bridge_cdp_target_info_root_only');
 for(const ctx of [root,attachedChild,manual]) assert.equal(auth('Target.getTargetInfo',{targetId:'other'},ctx).ok,false);
});
test('R22 manual tab navigation cannot forge frame/referrer; universal isolated world denied',()=>{
 for(const ctx of [manual,childManual]){
   assert.equal(auth('Page.navigate',{url:'https://example.test/a'},ctx).ok,true);
   for(const param of [
      {url:'https://example.test/a',frameId:'other'},
      {url:'https://example.test/a',referrer:'https://other.test/'},
      {url:'javascript:alert(1)'},{url:'file:///C:/private'},{url:'https://user:pass@example.test'}
   ])assert.equal(auth('Page.navigate',param,ctx).ok,false);
   assert.equal(auth('Page.createIsolatedWorld',{frameId:'a',grantUniveralAccess:true},ctx).code,
    'bridge_cdp_adopted_tab_universal_access_forbidden');
   assert.equal(auth('Page.createIsolatedWorld',{frameId:'a',grantUniveralAccess:false},ctx).ok,true);
 }
 assert.equal(auth('Page.createIsolatedWorld',{frameId:'a',grantUniveralAccess:true},root).ok,true);
});
test('R22 runtime context ID identity never conflicting and undefined child ID does not create privilege',()=>{
 for(const ctx of [root,attachedChild,manual]){
  assert.equal(auth('Runtime.evaluate',{expression:'1',contextId:1,uniqueContextId:'conflict'},ctx).ok,false);
  assert.equal(auth('Runtime.evaluate',{expression:'1',contextId:0},ctx).ok,false);
  assert.equal(auth('Runtime.evaluate',{expression:'1',uniqueContextId:''},ctx).ok,false);
  assert.equal(auth('Runtime.evaluate',{expression:'1',contextId:1},ctx).ok,true);
 }
});
test('R22 tab creation only URL-scoped, typed and fail-closed',()=>{
 for(const good of [{url:'https://example.test'}, {url:'http://example.test'}, {url:'about:blank'},{}])
  assert.equal(tab(good).ok,true);
 for(const invalid of [{url:'chrome://extensions'},{url:'file:///C:/secret'},
  {url:'https://user:pass@example.test/'},{url:'javascript:alert(1)'},
  {url:'https://example.test',openerTabId:10},{windowId:-1},
  {index:-1},{active:'no'},{pinned:1}])assert.equal(tab(invalid).ok,false);
});
test('R22 child attach notifications accept only iframe/worker; target page does not add session',()=>{
 for(const type of ['iframe','worker','service_worker','shared_worker'])
  assert.equal(child('Target.attachedToTarget',{sessionId:'a',targetInfo:{type}}).add,'a');
 assert.equal(child('Target.attachedToTarget',{sessionId:'a',targetInfo:{type:'page'}}).ignore,true);
 assert.equal(child('Target.detachedFromTarget',{sessionId:'a'}).remove,'a');
});
