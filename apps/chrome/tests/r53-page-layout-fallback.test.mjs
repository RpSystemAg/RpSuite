import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const src=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
const start=src.indexOf('async function pageDimensions(tabId, options = {}) {');
const end=src.indexOf('\nasync function verifiedViewportEvidence(',start);
assert.ok(start>=0&&end>start);
const chunk=src.slice(start,end);
function setup({bad=false}={}){
 let scripts=0;
 const scope={
   screenshotCdp:async()=>{throw Object.assign(new Error('CDP unavailable'),{code:'CDP_COMMAND_UNSUPPORTED'})},
   cdp:async()=>{throw new Error('CDP unavailable')},
   codedError:(code,message,details)=>Object.assign(new Error(message),{code,details}),
   serializeError:e=>({message:e.message,code:e.code}),
   screenshotTimeoutRemainingMs:(d,max)=>max,
   promiseWithTimeout:async p=>await p,
   chrome:{scripting:{executeScript:async args=>{
     scripts++;
     assert.equal(args.target.tabId,777);
     assert.equal(args.target.allFrames,false);
     return [{result:bad?{width:0,height:0}:{viewportWidth:1280,viewportHeight:720,contentWidth:2000,contentHeight:4500,pageX:15,pageY:22,scale:1.25}}];
   }}},
   get scripts(){return scripts},
 };
 vm.createContext(scope);
 vm.runInContext(chunk,scope);
 return scope;
}
test('ordinary screenshot falls back to bounded DOM geometry when Page.getLayoutMetrics is unavailable',async()=>{
 const ctx=setup();
 const result=await ctx.pageDimensions(777,{allowDomFallback:true,screenshotDeadlineAt:Date.now()+9000});
 assert.equal(result.viewportWidth,1280);
 assert.equal(result.viewportHeight,720);
 assert.equal(result.contentWidth,2000);
 assert.equal(result.contentHeight,4500);
 assert.equal(result.pageX,15);
 assert.equal(result.source,'dom_layout_metrics_fallback');
 assert.equal(ctx.scripts,1);
});
test('strict geometry never downgrades CDP metrics or changes active tabs',async()=>{
 const ctx=setup();
 await assert.rejects(()=>ctx.pageDimensions(777,{allowDomFallback:false,screenshotDeadlineAt:Date.now()+9000}),{code:'cdp_layout_metrics_unavailable'});
 assert.equal(ctx.scripts,0);
});
test('invalid DOM geometry fails closed',async()=>{
 const ctx=setup({bad:true});
 await assert.rejects(()=>ctx.pageDimensions(777,{allowDomFallback:true,screenshotDeadlineAt:Date.now()+9000}),/DOM|metric|layout|geometry/i);
});
