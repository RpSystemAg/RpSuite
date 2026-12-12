import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { authorizeBridgeCdpCommand, authorizeBridgeTabCreation, bridgeChildSessionEvent } from '../lib/bridge-cdp-policy.js';

const context={ownedTab:true,attachedTab:true,knownChildSessionIds:['frame-1']};
const permitted=['Page.enable','Page.captureScreenshot','Runtime.evaluate','Input.dispatchMouseEvent',
  'DOM.getDocument','DOM.querySelector','Network.enable','Fetch.continueRequest','Browser.getVersion'];
const banned=[
  'Browser.close','Browser.grantPermissions','Browser.setDownloadBehavior',
  'Target.createTarget','Target.createBrowserContext','Target.attachToTarget',
  'Target.getTargets','Storage.getCookies','Storage.setCookies','Storage.clearCookies',
  'SystemInfo.getInfo','Security.setIgnoreCertificateErrors',
  'Network.getCookies','Network.getAllCookies','Network.setCookie','Network.setCookies',
  'Network.deleteCookies','Network.clearBrowserCookies','Page.setDownloadBehavior','DOM.setFileInputFiles'
];

test('M08 bridge raw CDP denies privileged browser/profile actions, preserves tab-scoped execution',()=>{
  for(const method of banned) {
    assert.equal(authorizeBridgeCdpCommand(method,{},context).ok,false,'unsafe '+method);
  }
  for(const method of permitted) {
    assert.equal(authorizeBridgeCdpCommand(method,{},context).ok,true,'legitimate '+method);
  }
});

test('M08 bridge fails closed for unknown tab, attachment, frame session, invalid parameter',()=>{
  assert.equal(authorizeBridgeCdpCommand('Page.enable',{},{}).ok,false);
  assert.equal(authorizeBridgeCdpCommand('Page.enable',{}, {...context,attachedTab:false}).ok,false);
  assert.equal(authorizeBridgeCdpCommand('Page.enable',{}, {...context,sessionId:'other-frame'}).code,'bridge_cdp_session_not_owned');
  assert.equal(authorizeBridgeCdpCommand('Page.enable',{}, {...context,sessionId:'frame-1'}).ok,true);
  assert.equal(authorizeBridgeCdpCommand('Page.enable',[],context).ok,false);
  assert.equal(authorizeBridgeCdpCommand('Runtime.evaluate',{expression:'x'.repeat(520000)},context).ok,false);
  assert.equal(authorizeBridgeCdpCommand('Page.enable;',{},context).ok,false);
});

test('M08 autoattach is bounded to child targets of the authorized tab',()=>{
  const method='Target.setAutoAttach';
  assert.equal(authorizeBridgeCdpCommand(method,{autoAttach:true,flatten:true,waitForDebuggerOnStart:false,filter:[{type:'iframe',exclude:false}]},context).ok,true);
  for(const filter of [[{type:'page'}],[{type:'browser'}],[{type:'iframe',exclude:true}],[],[{type:'iframe'},{type:'page'}]]) {
    assert.equal(authorizeBridgeCdpCommand(method,{autoAttach:true,flatten:true,filter},context).ok,false);
  }
  assert.equal(authorizeBridgeCdpCommand(method,{autoAttach:true,flatten:false,filter:[{type:'iframe'}]},context).ok,false);
  assert.equal(bridgeChildSessionEvent('Target.attachedToTarget',{sessionId:'frame-1',targetInfo:{type:'iframe'}}).add,'frame-1');
  assert.equal(bridgeChildSessionEvent('Target.detachedFromTarget',{sessionId:'frame-1'}).remove,'frame-1');
  assert.equal(bridgeChildSessionEvent('Target.attachedToTarget',{sessionId:'other',targetInfo:{type:'page'}}).ignore,true);
});

test('M08 real bridge source enforces CDP policy before forwarding to chrome.debugger',()=>{
  const source=fs.readFileSync(new URL('../lib/rp-playwright-extension-bridge.js',import.meta.url),'utf8');
  assert.match(source,/authorizeBridgeCdpCommand\(/);
  assert.match(source,/bridgeChildSessionEvent\(/);
  assert.match(source,/if \(!decision\.ok\) throw new Error\(String\(decision\.code\)\)/);
  assert.match(source,/knownChildSessionsByTab/);
});

test('M08 bridge local fallback must not use the obsolete 18777 port',()=>{
  const source=fs.readFileSync(new URL('../lib/rp-playwright-extension-bridge.js',import.meta.url),'utf8');
  assert.doesNotMatch(source,/18777/);
  assert.match(source,/localPort: Number\(new URL\(origin\)\.port \|\| 18887\)/);
});

test('M08 tab creation and CDP navigation refuse restricted schemes before dispatch',()=>{
  const bad=['chrome://settings','file:///C:/private.txt','javascript:alert(1)','data:text/html,hi',
             'about:srcdoc','https://user:password@example.test/x','ftp://example.test'];
  for (const url of bad) {
    assert.equal(authorizeBridgeTabCreation({url}).ok,false,'unsafe tab creation '+url);
    assert.equal(authorizeBridgeCdpCommand('Page.navigate',{url},context).ok,false,'unsafe CDP navigation '+url);
  }
  for (const url of ['about:blank','https://example.test/path','http://localhost:8000/fixture']) {
    assert.equal(authorizeBridgeTabCreation({url}).ok,true,url);
    assert.equal(authorizeBridgeCdpCommand('Page.navigate',{url},context).ok,true,url);
  }
  assert.equal(authorizeBridgeCdpCommand('Page.getNavigationHistory',{},context).ok,false);
  assert.equal(authorizeBridgeCdpCommand('Page.navigateToHistoryEntry',{entryId:1},context).ok,false);
  assert.equal(authorizeBridgeTabCreation({}).ok,true);
  assert.equal(authorizeBridgeTabCreation([]).ok,false);
});
