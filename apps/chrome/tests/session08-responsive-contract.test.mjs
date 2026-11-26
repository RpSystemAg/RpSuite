import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { actionToSteps } from '../lib/protocol.js';
import { officialActionForStep, officialArgumentsForStep } from '../lib/playwright-official-lane.js';
import {
  normalizeResponsiveMatrixViewports,
  compareResponsiveViewportEvidence,
} from '../lib/responsive-contract.js';

const source = fs.readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');

test('Playwright compatibility receives step-specific timing and valid readiness states', () => {
  const navigation = {type:'navigate', url:'https://example.com', waitUntil:'interactive', timeoutMs:4000};
  const args = officialArgumentsForStep('browser_batch', {wait_until:'load', timeout_ms:20000}, navigation);
  assert.equal(args.wait_until, 'domcontentloaded');
  assert.equal(args.timeout_ms, 4000);
  const waitRequest = {url:'https://example.com', tab_id:5, timeout_ms:3500, wait_until:'commit'};
  const [wait] = actionToSteps('playwright_wait_for_url', waitRequest);
  const waitArgs = officialArgumentsForStep('playwright_wait_for_url', waitRequest, wait);
  assert.equal(waitArgs.timeout_ms, 3500);
  assert.equal(waitArgs.wait_until, 'commit');
});

test('a batch preserves triple click instead of sending it to the double click executor', () => {
  const step = {type:'click', button:'right', clickCount:3};
  assert.equal(officialActionForStep('browser_batch', step), 'playwright_click');
  const args = officialArgumentsForStep('browser_batch', {}, step);
  assert.equal(args.click_count, 3);
  assert.equal(args.button, 'right');
});

test('normalizes one viewport (the previously silently ignored live shape)', () => {
  assert.deepEqual(normalizeResponsiveMatrixViewports({ viewport: { width: 390, height: 844 } }), [
    { width: 390, height: 844, name: '390x844', deviceScaleFactor: 1, mobile: false },
  ]);
});

test('normalizes a complete matrix with labels and explicit mobile device flag', () => {
  const sizes = normalizeResponsiveMatrixViewports({viewports:[
    {name:'phone',width:320,height:700,mobile:true,deviceScaleFactor:2},
    {label:'desktop',width:1920,height:1080},
  ]});
  assert.deepEqual(sizes.map(v=>v.name),['phone','desktop']);
  assert.equal(sizes[0].mobile,true);
  assert.equal(sizes[1].mobile,false);
});

test('rejects partial, malformed, excessive and out-of-range input rather than replacing with defaults', () => {
  for (const args of [
    {viewport:{}}, {viewport:{width:390}}, {viewport:{width:0,height:768}},
    {viewport:{width:NaN,height:840}}, {viewport:{width:360,height:Infinity}},
    {viewports:[]}, {viewports:'mobile'}, {viewports:[null]},
    {viewports:Array.from({length:13},()=>({width:400,height:800}))},
    {viewport:{width:390,height:844,deviceScaleFactor:8}},
  ]) assert.throws(()=>normalizeResponsiveMatrixViewports(args),{name:/Error/});
});

test('DOM and independent CDP measurements must both confirm viewport dimensions', () => {
  const requested={width:390,height:844};
  const matching=compareResponsiveViewportEvidence(requested,{innerWidth:390,innerHeight:844},{viewportWidth:390,viewportHeight:844});
  assert.equal(matching.matched,true);
  assert.equal(matching.sourcesAgree,true);
  const staleCdp=compareResponsiveViewportEvidence(requested,{innerWidth:390,innerHeight:844},{viewportWidth:980,viewportHeight:844});
  assert.equal(staleCdp.matched,false);
  assert.equal(staleCdp.sourcesAgree,false);
  const staleDom=compareResponsiveViewportEvidence(requested,{innerWidth:980,innerHeight:844},{viewportWidth:390,viewportHeight:844});
  assert.equal(staleDom.matched,false);
  const cdpOnly=compareResponsiveViewportEvidence(requested,{}, {viewportWidth:390,viewportHeight:844});
  assert.equal(cdpOnly.matched,true);
  const noData=compareResponsiveViewportEvidence(requested,{},{});
  assert.equal(noData.matched,false);
});

test('production worker actually wires normalized viewport and strict screenshot guard', () => {
  assert.match(source,/const sizes = normalizeResponsiveMatrixViewports\(args\);/);
  assert.match(source,/compareResponsiveViewportEvidence\(\{ width, height \}, dom, dimensions\)/);
  assert.match(source,/RESPONSIVE_SCREENSHOT_VIEWPORT_INEXACT/);
  const body=source.slice(source.indexOf('async function captureVerifiedResponsiveScreenshot('),source.indexOf('async function executeKnownContractAction('));
  assert.doesNotMatch(body,/exactViewport:\s*false/);
});

test('production viewport verification uses the fail-closed independent comparison', async()=>{
  const start=source.indexOf('async function verifiedViewportEvidence(');
  const end=source.indexOf('async function captureVisibleTabRateLimited(',start);
  assert.ok(start>0&&end>start);
  const snippet=source.slice(start,end);
  const makeCtx=(domValue,cdpValue)=>({
    pageDimensions:async()=>cdpValue,
    chrome:{scripting:{executeScript:async()=>domValue?[{result:domValue}]:[]}},
    compareResponsiveViewportEvidence,
    codedError:(code,message,details)=>Object.assign(new Error(message),{code,details}),
    Number,Math,Promise,
  });
  for(const [dom,cdp,ok] of [
    [{innerWidth:390,innerHeight:844},{viewportWidth:390,viewportHeight:844},true],
    [{innerWidth:390,innerHeight:844},{viewportWidth:900,viewportHeight:844},false],
    [null,{viewportWidth:390,viewportHeight:844},true],
  ]) {
    const ctx=makeCtx(dom,cdp);
    vm.runInNewContext(`${snippet}; globalThis.runVerifier=verifiedViewportEvidence`,ctx);
    if(ok) assert.equal((await ctx.runVerifier(1,{width:390,height:844})).matched,true);
    else await assert.rejects(ctx.runVerifier(1,{width:390,height:844}),{code:'viewport_effect_unverified'});
  }
});

test('single viewport propagates unchanged through resident CDP and official compatibility lanes', () => {
  const request={viewport:{width:390,height:844}};
  const cdp=actionToSteps('playwright_set_viewport',request);
  assert.equal(cdp.length,1);
  assert.equal(cdp[0].type,'emulation');
  assert.deepEqual([cdp[0].value.width,cdp[0].value.height],[390,844]);
  const official=officialArgumentsForStep('playwright_set_viewport',request,{type:'emulation',command:'viewport',value:{width:390,height:844}});
  assert.deepEqual([official.width,official.height],[390,844]);
  assert.equal(official.mobile,false);
  assert.throws(()=>actionToSteps('playwright_set_viewport',{width:390}));
  assert.throws(()=>officialArgumentsForStep('playwright_set_viewport',{viewport:{width:390}}, {type:'emulation',command:'viewport'}));
  // No eager viewport validation may affect normal navigation.
  assert.equal(actionToSteps('playwright_goto',{url:'https://example.com'})[0].type,'ensure_page');
});
