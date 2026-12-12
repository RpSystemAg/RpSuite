import test from 'node:test';
import assert from 'node:assert/strict';
import { createVisualSessionLease,validateVisualSessionLease } from '../lib/visual-session-lease.js';
import { actionToSteps,compileBrowserCommand } from '../lib/protocol.js';

test('navigation screenshot aliases requiring a viewport must always set exactViewport',()=>{
 const input={tab_id:13,viewport:{width:390,height:844}};
 for(const action of ['screenshot','playwright_screenshot_page','playwright_capture_baseline']) {
  const steps=actionToSteps(action,input);
  assert.equal(steps.length,2,action);
  assert.equal(steps[0].command,'viewport',action);
  assert.equal(steps[1].exactViewport,true,action);
  assert.deepEqual(steps[1].expectedViewport,{width:390,height:844},action);
 }
});

test('visual_strict lease refuses non-HTTP origins, opaque origins and malformed origins',()=>{
 for(const origin of ['about:blank','chrome://settings','file:///etc/passwd','null','not a URL','data:text/html,hello','javascript:alert(1)']){
  assert.throws(()=>createVisualSessionLease({missionId:'test',origin,windowId:7,tabId:9,now:10000}),{code:'VISUAL_STRICT_BLOCKED'});
 }
 for (const origin of ['https://example.test/path','http://localhost:8000/checkout']) {
  const lease=createVisualSessionLease({missionId:'test',origin,windowId:7,tabId:9,now:10000,ttlMs:6000});
  assert.equal(validateVisualSessionLease(lease,{missionId:'test',origin,windowId:7,tabId:9,now:12000}).ok,true);
 }
});

test('multi-step routing must remain sequential and identity-stable',()=>{
 const compiled=compileBrowserCommand({commands:[
  {domain:'browser',operation:'navigate',args:{url:'https://example.test/home'}},
  {domain:'browser',operation:'viewport',args:{viewport:{width:390,height:844}}},
  {domain:'browser',operation:'screenshot',args:{viewport:{width:390,height:844}}},
 ]});
 assert.equal(compiled.action,'playwright_flow');
 assert.equal(compiled.dag.nodes.length,3);
 assert.deepEqual(compiled.dag.nodes.map(x=>x.depends_on),[[],['n0'],['n1']]);
 assert.equal(compiled.arguments.steps.at(-1).exactViewport,true);
 assert.equal(compiled.dag.parallelizable_waves,0);
});
