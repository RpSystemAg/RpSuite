import test from 'node:test';
import assert from 'node:assert/strict';
import {normalizeResponsiveMatrixViewports,compareResponsiveViewportEvidence} from '../lib/responsive-contract.js';
import {actionToSteps} from '../lib/protocol.js';
import {officialArgumentsForStep} from '../lib/playwright-official-lane.js';
function generator(seed=20261009){return ()=>((seed=(Math.imul(seed,1664525)+1013904223)>>>0)/2**32)}
const rand=generator();
const num=(lo,hi)=>lo+Math.floor(rand()*(hi-lo+1));

test('2000 viewport dimensions preserve exact size and parity across both execution lanes',()=>{
 for(let n=0;n<2000;n++){
  const viewport={width:num(240,7680),height:num(240,7680),mobile:rand()>.5,deviceScaleFactor:0.5+Math.floor(rand()*8)*0.5};
  const normalized=normalizeResponsiveMatrixViewports({viewport})[0];
  assert.equal(normalized.width,viewport.width);
  assert.equal(normalized.height,viewport.height);
  const resident=actionToSteps('playwright_set_viewport',{viewport})[0];
  const official=officialArgumentsForStep('playwright_set_viewport',{viewport},resident);
  assert.deepEqual([resident.value.width,resident.value.height],[official.width,official.height]);
 }
});

test('2000 pairs of individually tolerated but mutually inconsistent DOM/CDP metrics fail closed',()=>{
 for(let n=0;n<2000;n++){
  const width=num(300,2000),height=num(300,1100);
  const requested={width,height};
  const conflict=compareResponsiveViewportEvidence(requested,{innerWidth:width-1,innerHeight:height},{viewportWidth:width+1,viewportHeight:height});
  assert.equal(conflict.domMatched,true);assert.equal(conflict.cdpMatched,true);
  assert.equal(conflict.sourcesAgree,false);
  assert.equal(conflict.matched,false);
 }
});

test('1000 valid responsive matrices and independent evidence agree',()=>{
 for(let n=0;n<1000;n++){
  const length=num(1,12);const input=Array.from({length},(_,i)=>({width:240+i*30,height:num(320,2200),label:`viewport-${i}`}));
  const result=normalizeResponsiveMatrixViewports({viewports:input});
  assert.equal(result.length,length);
  for(let i=0;i<length;i++){
   const p=result[i];
   assert.equal(compareResponsiveViewportEvidence(p,{innerWidth:p.width,innerHeight:p.height},{viewportWidth:p.width,viewportHeight:p.height}).matched,true);
  }
 }
});

test('4000 invalid viewport boundary/shape mutations fail closed',()=>{
 const failures=[
  {width:239,height:600},{width:600,height:239},{width:7681,height:800},{width:800,height:7681},
  {width:NaN,height:800},{width:400,height:Infinity},{width:undefined,height:700},
  {width:'x',height:400},{width:400,height:'x'},{width:401.2,height:500},
  {width:400,height:500,deviceScaleFactor:0.49},{width:400,height:500,deviceScaleFactor:4.01},
 ];
 for(let n=0;n<4000;n++)assert.throws(()=>normalizeResponsiveMatrixViewports({viewport:failures[n%failures.length]}));
});

test('CDP and DOM evidence unavailable never become a verified screenshot (1000)',()=>{
 for(let n=0;n<1000;n++){
  let one={innerWidth:0,innerHeight:0},two={viewportWidth:0,viewportHeight:0};
  const m=compareResponsiveViewportEvidence({width:num(320,1500),height:num(320,900)},one,two);
  assert.equal(m.matched,false);
 }
});
