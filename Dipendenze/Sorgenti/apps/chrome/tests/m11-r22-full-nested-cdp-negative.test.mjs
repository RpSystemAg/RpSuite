import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {authorizeBridgeCdpCommand as auth} from '../lib/bridge-cdp-policy.js';
const content=fs.readFileSync(new URL('../lib/bridge-cdp-policy.js',import.meta.url),'utf8');
const ctx={};
vm.runInNewContext(content.slice(0,content.indexOf('const BLOCKED_METHODS'))+
 '\n globalThis.schema={structured:CDP_STRUCTURED_FIELDS,methods:CDP_METHOD_PARAMETERS};',ctx);
const schema=ctx.schema.structured;
const pairs=Object.entries(schema).flatMap(([method,fields])=>
 Object.entries(fields).map(([field,type])=>({method,field,type})));
const scopes=[
 {ownedTab:true,attachedTab:true,knownChildSessionIds:[]},
 {ownedTab:true,attachedTab:true,sessionId:'owned-child',knownChildSessionIds:['owned-child']},
 {ownedTab:true,attachedTab:true,manualExistingTab:true,knownChildSessionIds:[]},
 {ownedTab:true,attachedTab:true,manualExistingTab:true,sessionId:'owned-child',knownChildSessionIds:['owned-child']}
];
const base=m=>m==='Page.navigate'?{url:'https://example.test'}:
 m==='Page.createIsolatedWorld'?{frameId:'frame-one'}:{};
test('R22 all nested object/array top-level fields are exactly declared in allowed methods',()=>{
 assert.ok(pairs.length>15,'unexpected fewer nested fields');
 for(const {method,field} of pairs)
  assert.ok(Array.from(ctx.schema.methods[method]||[]).includes(field),method+'.'+field);
});
test('R22 every structured field rejects forged nested keys and invalid nested types in four allowed scopes',()=>{
 let n=0;
 for(const {method,field,type} of pairs){
  const invalid=Array.isArray(type)?[{__forged_nested_privilege__:true}]:
   typeof type==='string'?{'Bad Header Name!':'x'}:
   {__forged_nested_privilege__:true};
  for(const scope of scopes){
   const params={...base(method),[field]:invalid};
   const result=auth(method,params,scope);
   assert.equal(result.ok,false,method+'.'+field+' '+JSON.stringify(result));
   n++;
  }
 }
 assert.equal(n,pairs.length*4);
});
test('R22 structured objects cannot contain prototype-pollution properties at any declared nested field',()=>{
 const poison=JSON.parse('{"__proto__":{"admin":true},"constructor":{}}');
 for(const {method,field,type} of pairs){
  const invalid=Array.isArray(type)?[poison]:typeof type==='string'?poison:poison;
  const result=auth(method,{...base(method),[field]:invalid},scopes[0]);
  assert.equal(result.ok,false,method+'.'+field);
 }
});
test('R22 rejects nested recursive attack depths, cyclic JSON, unknown types and oversized arrays',()=>{
 const deep={};let cursor=deep;
 for(let i=0;i<19;i++){cursor.x={};cursor=cursor.x;}
 assert.equal(auth('Runtime.callFunctionOn',{arguments:[{value:deep}]},scopes[0]).ok,false);
 const cyclic={};cyclic.self=cyclic;
 assert.equal(auth('Runtime.callFunctionOn',{arguments:[{value:cyclic}]},scopes[0]).ok,false);
 assert.equal(auth('Input.dispatchKeyEvent',{commands:Array.from({length:4097},()=> 'a')},scopes[0]).ok,false);
 assert.equal(auth('Network.setExtraHTTPHeaders',{headers:{'X-Good':'value\r\nX-Bad:x'}},scopes[0]).ok,false);
});

test('Playwright encoded locator arguments have a bounded separate grammar',()=>{
 const wrap=(v,id)=>({o:[{k:'selector',v}],id});
 let v='fixture';for(let i=1;i<=12;i++)v=wrap(v,i);
 const params={functionDeclaration:'function(){}',objectId:'fixture-id',arguments:[{value:v}],returnByValue:true};
 for(const scope of scopes)assert.equal(auth('Runtime.callFunctionOn',params,scope).ok,true);
 let deep='fixture';for(let i=1;i<=35;i++)deep=wrap(deep,i);
 assert.equal(auth('Runtime.callFunctionOn',{arguments:[{value:deep}]},scopes[0]).ok,false);
 v.o[0].k='__proto__';
 assert.equal(auth('Runtime.callFunctionOn',params,scopes[0]).ok,false);
});
