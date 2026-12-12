import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {authorizeBridgeCdpCommand} from '../lib/bridge-cdp-policy.js';
const context={ownedTab:true,attachedTab:true,knownChildSessionIds:[]};
const source=fs.readFileSync(new URL('../lib/bridge-cdp-policy.js',import.meta.url),'utf8');
const slice=source.slice(0,source.indexOf('const BLOCKED_METHODS'));
assert.ok(slice.length>1000);
const sandbox={};
vm.runInNewContext(slice+'\n globalThis.reflect={method:CDP_METHOD_PARAMETERS,structured:CDP_STRUCTURED_FIELDS,scalar:CDP_SCALAR_FIELDS};',sandbox);
const methods=sandbox.reflect.method;
const structured=sandbox.reflect.structured;
const scalar=sandbox.reflect.scalar;
const ids=Object.keys(methods);
const allKeys=ids.flatMap(method=>methods[method].map(key=>[method,key]));
const validScalar=(method,key)=>{
  const kind=scalar[key];
  if(kind==='boolean')return true;
  if(kind==='string')return key==='url'?'https://example.test/resource':'x';
  if(kind==='inputType')return method==='Input.dispatchKeyEvent'?'keyDown':method==='Input.dispatchTouchEvent'?'touchStart':'mouseMoved';
  if(kind==='format')return 'png';
  if(kind==='button')return 'left';
  if(kind==='pointerType')return 'mouse';
  if(kind==='referrerPolicy')return 'noReferrer';
  if(kind==='transitionType')return 'link';
  if(kind==='transferMode')return 'ReturnAsBase64';
  if(kind==='errorReason')return 'Failed';
  if(kind==='configuration')return 'mobile';
  if(kind==='connectionType')return 'wifi';
  if(kind==='timeDomain')return 'timeTicks';
  return 1;
};
const baseline=(method)=>method==='Page.navigate'?{url:'https://example.test/'}:
  method==='Page.createIsolatedWorld'?{frameId:'FRAME-ID'}:{};
const run=(method,params)=>authorizeBridgeCdpCommand(method,params,context);

test('R14 policy enumerates exactly 113 approved methods / 304 top-level fields with no untyped scalar',()=>{
  assert.equal(ids.length,113);
  assert.equal(allKeys.length,304);
  for(const [method,key] of allKeys)
    assert.ok(Object.hasOwn(structured[method]||{},key) || Object.hasOwn(scalar,key),method+':'+key+' untyped');
});
test('R14 rejects wrong JS scalar type for all 304 declared fields before debugger dispatch',()=>{
  let tested=0;
  for(const [method,key] of allKeys){
    const kind=scalar[key];
    const base=baseline(method);
    const bad=kind==='boolean'?123:kind==='string'?'not_important':kind==='inputType'?7:
      kind==='format'?123:kind==='button'?123:kind==='pointerType'?123:
      ['referrerPolicy','transitionType','transferMode','errorReason','configuration','connectionType','timeDomain'].includes(kind)?123:
      Object.hasOwn(structured[method]||{},key)?123:'not-a-number';
    if(kind==='string')base[key]=false;
    else base[key]=bad;
    assert.equal(run(method,base).ok,false,'unsafe scalar accepted: '+method+'.'+key);
    tested++;
  }
  assert.equal(tested,304);
});
test('R14 rejects out-of-range scalar values and invalid enum tokens',()=>{
  const invalid=[
    ['Page.captureScreenshot',{quality:-1}],
    ['Page.captureScreenshot',{quality:101}],
    ['Page.captureScreenshot',{quality:50.25}],
    ['Page.captureScreenshot',{format:'bmp'}],
    ['Page.printToPDF',{scale:0}],
    ['Page.printToPDF',{scale:5}],
    ['Emulation.setGeolocationOverride',{latitude:100}],
    ['Emulation.setGeolocationOverride',{longitude:-181}],
    ['Emulation.setGeolocationOverride',{accuracy:-1}],
    ['Input.dispatchMouseEvent',{type:'mouseDoubleClicked'}],
    ['Input.dispatchKeyEvent',{type:'mousePressed'}],
    ['Input.dispatchTouchEvent',{type:'keyDown'}],
    ['Input.dispatchMouseEvent',{button:'laser'}],
    ['Input.dispatchMouseEvent',{pointerType:'finger'}],
    ['Input.dispatchMouseEvent',{force:5}],
    ['Input.dispatchMouseEvent',{tiltX:100}],
    ['Input.dispatchMouseEvent',{twist:500}],
    ['Network.emulateNetworkConditions',{packetLoss:1000}],
    ['Fetch.fulfillRequest',{responseCode:99}],
    ['Fetch.fulfillRequest',{responseCode:600}],
    ['Page.navigate',{url:'https://example.test',referrerPolicy:'forbidden'}],
    ['Page.navigate',{url:'https://example.test',transitionType:'forbidden'}],
    ['Network.emulateNetworkConditions',{connectionType:'bogus'}],
    ['Performance.enable',{timeDomain:'bogus'}],
    ['Fetch.failRequest',{errorReason:'javascript:eval'}],
    ['Runtime.evaluate',{contextId:-1,expression:'1'}],
    ['DOM.getDocument',{depth:-2}],
    ['Runtime.evaluate',{timeout:-1,expression:'1'}]
  ];
  for(const [method,params] of invalid)
    assert.equal(run(method,params).ok,false,'invalid range/enum accepted '+method+' '+JSON.stringify(params));
});
test('R14 accepted representative valid typed scalars remain available',()=>{
  const valid=[
    ['Page.captureScreenshot',{format:'png',quality:90}],
    ['Page.captureScreenshot',{format:'jpeg',quality:0}],
    ['Page.printToPDF',{scale:0.1,printBackground:true}],
    ['Page.printToPDF',{scale:2,displayHeaderFooter:false}],
    ['Emulation.setGeolocationOverride',{latitude:40.0,longitude:14.0,accuracy:10}],
    ['Input.dispatchMouseEvent',{type:'mouseMoved',x:0,y:0,button:'none',force:0}],
    ['Input.dispatchKeyEvent',{type:'keyDown',windowsVirtualKeyCode:65}],
    ['Input.dispatchTouchEvent',{type:'touchStart',modifiers:1}],
    ['Network.emulateNetworkConditions',{connectionType:'wifi',offline:false,packetLoss:0}],
    ['Fetch.fulfillRequest',{responseCode:200,responsePhrase:'OK'}],
    ['Page.navigate',{url:'https://example.test',referrerPolicy:'noReferrer',transitionType:'link'}],
    ['Performance.enable',{timeDomain:'timeTicks'}],
    ['DOM.getDocument',{depth:-1,pierce:true}],
    ['Runtime.evaluate',{expression:'1+1',timeout:1}],
    ['Page.createIsolatedWorld',{frameId:'f',grantUniveralAccess:false}]
  ];
  for(const [method,params] of valid)
    assert.equal(run(method,params).ok,true,'declared scalar rejected '+method+' '+JSON.stringify(params));
});
test('R14 disallows every non-structured declared scalar field when supplied an object',()=>{
  let checked=0;
  for(const [method,key] of allKeys){
    if(Object.hasOwn(structured[method]||{},key))continue;
    assert.equal(run(method,{...baseline(method),[key]:{unknown:'nested'}}).ok,false,method+':'+key);
    checked++;
  }
  assert.ok(checked>=270,'too few scalar fields checked: '+checked);
});
