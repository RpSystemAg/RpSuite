import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {chooseStrictViewportClip, buildScreenshotCandidates, captureMatchesExactViewport} from '../lib/screenshot-candidates.js';

const production = readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
test('CDP crop uses independently verified requested viewport, not visual viewport that excludes scrollbar',()=>{
  for(const [width,height,cdpWidth] of [[375,812,360],[768,1024,753],[1440,900,1425],[390,844,390]]){
    const metrics={viewportWidth:cdpWidth,viewportHeight:height,pageX:0,pageY:0};
    const result=chooseStrictViewportClip(metrics,{width,height});
    assert.deepEqual(result,{x:0,y:0,width,height,scale:1});
    assert.equal(captureMatchesExactViewport({via:'cdp',actualDimensionsVerified:true,params:{clip:result},actualWidth:width,actualHeight:height},{width,height}),true);
    assert.equal(captureMatchesExactViewport({via:'cdp',actualDimensionsVerified:true,params:{clip:{...result,width:cdpWidth}},actualWidth:cdpWidth,actualHeight:height},{width,height}),cdpWidth===width);
  }
});
test('strict screenshot always tries exact CDP surface before renderer, including background tabs',()=>{
  const crop=chooseStrictViewportClip({viewportWidth:360,viewportHeight:812,pageX:0,pageY:0},{width:375,height:812});
  for(const active of [true,false]){
    const shots=buildScreenshotCandidates({clip:crop,preferRenderer:active===false && false});
    assert.equal(shots[0].fromSurface,true);
    assert.deepEqual(shots[0].clip,crop);
    assert.equal(shots.at(-1).fromSurface,false);
    assert.equal(captureMatchesExactViewport({via:'cdp',actualDimensionsVerified:true,params:shots.at(-1),actualWidth:375,actualHeight:812},{width:375,height:812}),false);
  }
});
test('worker exact path uses expected CSS dimensions and surface-first capture',()=>{
  assert.match(production,/chooseStrictViewportClip\(metrics,\s*options\.expectedViewport\s*\|\|\s*options\.expected_viewport\s*\|\|\s*null\)/);
  assert.match(production,/const preferRenderer = !exactViewport && captureTab\?\.active === false;/);
  assert.match(production,/captureMatchesExactViewport\(evidence, options.expectedViewport\)/);
});
