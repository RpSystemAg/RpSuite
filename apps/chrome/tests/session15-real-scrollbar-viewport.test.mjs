import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { compareResponsiveViewportEvidence } from '../lib/responsive-contract.js';

const requested={width:390,height:844};
const cdp={viewportWidth:375,viewportHeight:844};
test('reproduced live scrollbar discrepancy is accepted only with independent DOM clientWidth proof',()=>{
  const independentlyVerified=compareResponsiveViewportEvidence(requested,{innerWidth:390,innerHeight:844,documentClientWidth:375},cdp);
  assert.equal(independentlyVerified.matched,true);
  assert.equal(independentlyVerified.scrollbarVerified,true);
  assert.equal(independentlyVerified.scrollbarWidth,15);
  for(const dom of [
    {innerWidth:390,innerHeight:844},
    {innerWidth:390,innerHeight:844,documentClientWidth:390},
    {innerWidth:390,innerHeight:844,documentClientWidth:360},
    {innerWidth:390,innerHeight:844,documentClientWidth:320},
    {innerWidth:380,innerHeight:844,documentClientWidth:375},
  ])assert.equal(compareResponsiveViewportEvidence(requested,dom,cdp).matched,false);
  assert.equal(compareResponsiveViewportEvidence(requested,{innerWidth:390,innerHeight:844,documentClientWidth:375},{viewportWidth:350,viewportHeight:844}).matched,false);
  assert.equal(compareResponsiveViewportEvidence(requested,{innerWidth:390,innerHeight:844,documentClientWidth:375},{viewportWidth:375,viewportHeight:700}).matched,false);
});
test('service worker captures independent document client width from live DOM',()=>{
  const source=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
  assert.match(source,/documentClientWidth: Number\(document\.documentElement\?\.clientWidth \|\| 0\)/);
  assert.match(source,/compareResponsiveViewportEvidence\(\{ width, height \}, dom, dimensions\)/);
});
