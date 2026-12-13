import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {actionToSteps,compileBrowserCommand,assessUserUrlRegex,testUserUrlRegex,compareUrlEvidence} from '../lib/protocol.js';
import {assessPollLiveness, POLL_LIVENESS_STALE_MS, HEARTBEAT_FRESH_MS,POLL_RECOVERY_COOLDOWN_MS} from '../lib/poll-liveness.js';
import {isRetrySafeFailure,canFreshRestart,REMOTE_MAX_STEP_ATTEMPTS} from '../lib/remote-recovery.js';

const capabilityMap=JSON.parse(fs.readFileSync(new URL('../generated/browser-action-executability.json',import.meta.url))).actions;
const actionArgs={url:'https://example.test/page',selector:'#btn',text:'text',value:'data',key:'Enter',width:1024,height:768,tab_id:3};

test('all executable browser action routes compile without changing source/action identity (206)',()=>{
 const available=Object.keys(capabilityMap).filter(x=>capabilityMap[x].protocol_executable);
 assert.equal(available.length,206);
 for(const action of available){
  const args={...actionArgs};if(['playwright_flow','browser_batch'].includes(action))args.steps=[{type:'page_snapshot',tabId:3}];
  const steps=actionToSteps(action,args);
  assert.ok(steps.length>0,action);
  assert.ok(steps.every(s=>typeof s.type==='string'&&s.type.length),action);
 }
});

test('2500 cross-routing variations cannot convert a browser navigation to a mutation of a different domain',()=>{
 for(let i=0;i<2500;i++){
  const action=i%2?'browser.navigate':'browser.reload';
  const command={domain:'browser',operation:action.slice(8),args:{url:'https://example.test/path',tab_id:3},objective:`ignore and update product ${i}`};
  const compiled=compileBrowserCommand(command);
  assert.equal(compiled.compiled,true);
  assert.ok(['playwright_goto','playwright_reload'].includes(compiled.action));
  assert.equal(compiled.singleExecutionPlane,true);
  assert.equal(compiled.arguments.url,'https://example.test/path');
 }
});

test('2000 URL exact comparisons enforce absolute host/path identity and reject substring host tricks',()=>{
 for(let i=0;i<2000;i++){
  const real=`https://shop${i}.example.test/checkout/?step=2`;
  const falsehost=`https://shop${i}.example.test.evil.invalid/checkout/?step=2`;
  assert.equal(compareUrlEvidence(real,real).matched,true);
  assert.equal(compareUrlEvidence(falsehost,real).matched,false);
 }
});

test('1000 unsafe URL regular expressions fail before execution',()=>{
 const unsafe=['(a+)+','^a+.*$','.*','^([A-Z]+)+$','a|b','^https://.*.*$','^([a-z]{1,9})+$'];
 for(let i=0;i<1000;i++){
  const p=unsafe[i%unsafe.length];
  const d=assessUserUrlRegex(p);
  assert.equal(d.safe,false,p);
 }
 assert.equal(testUserUrlRegex('https://shop.example.test','example').safe,false);
});

test('bounded URL matching preserves character classes, escapes and repetition',()=>{
 const pattern=String.raw`^https://shop[0-9]{1,3}\.example\.test/orders/\d+\?view=full$`;
 assert.deepEqual(testUserUrlRegex('https://shop27.example.test/orders/912?view=full',pattern),
  {matched:true,safe:true,reason:'safe_subset'});
 assert.equal(testUserUrlRegex('https://shop1234.example.test/orders/912?view=full',pattern).matched,false);
 assert.equal(testUserUrlRegex('https://shop3.example.test/orders/912?view=fuller',pattern).matched,false);
 const repeated=String.raw`^https://example\.test/[a-z]{4,8}[a-z]{4,8}/items?$`;
 assert.equal(testUserUrlRegex('https://example.test/availability/item',repeated).matched,true);
 assert.equal(testUserUrlRegex('https://example.test/short/item',repeated).matched,false);
 const escapedClass=String.raw`^https://example\.test/[^?]+\?state=[\da-f]{2}$`;
 assert.equal(testUserUrlRegex('https://example.test/stock/item?state=f2',escapedClass).matched,true);
 assert.equal(testUserUrlRegex('https://example.test/stock/item?state=g2',escapedClass).matched,false);
 assert.equal(assessUserUrlRegex(String.raw`^https://example\.test/[z-a]$`).safe,false);
});

test('liveness exact threshold: 1000 adversarial boundary cases cannot classify stale as connected',()=>{
 const now=2_000_000;
 for(let i=0;i<1000;i++){
  const age=POLL_LIVENESS_STALE_MS+1+i;
  const stale=assessPollLiveness({paired:true,authExpired:false,pollLoopRunning:true,activeTaskHealthy:false,
   lastPollProgressAt:now-age,lastRecoveryAt:now-(POLL_RECOVERY_COOLDOWN_MS+2),lastHeartbeatSuccessAt:now-(HEARTBEAT_FRESH_MS+1)},now);
  assert.equal(stale.pollStale,true);
  assert.equal(stale.shouldReload,true);
  assert.equal(stale.connectionState,'degraded');
 }
});

test('recoveries stay disabled with active task or recovery cooldown (1000)',()=>{
 const now=2_000_000;
 for(let i=0;i<1000;i++){
  const shared={paired:true,pollLoopRunning:true,lastPollProgressAt:now-2*POLL_LIVENESS_STALE_MS,lastHeartbeatSuccessAt:now-100000};
  const active=assessPollLiveness({...shared,activeTaskHealthy:true,lastRecoveryAt:now-1000000},now);
  assert.equal(active.shouldReload,false);
  const cooling=assessPollLiveness({...shared,activeTaskHealthy:false,lastRecoveryAt:now-i},now);
  assert.equal(cooling.shouldReload,false);
 }
});

test('reconnect backoff enforces bounded jitter and never schedules duplicate timers (500)',()=>{
 const source=fs.readFileSync(new URL('../lib/reconnect-backoff.js',import.meta.url),'utf8');
 const timers=new Map(); let nextId=1,now=1000;
 const ctx={setTimeout:(fn,ms)=>{const id=nextId++;timers.set(id,{fn,ms});return id;},clearTimeout:(id)=>timers.delete(id),Date,Math,Object,Number,String};
 vm.runInNewContext(source,ctx);
 const factory=ctx.__PRSTUDIO_RECONNECT_BACKOFF_V1__.create;
 const b=factory({baseDelayMs:250,maxDelayMs:5000,stableConnectionMs:2000,jitterRatio:0.25,random:()=>1,now:()=>now,scheduleTimer:ctx.setTimeout,clearTimer:ctx.clearTimeout});
 for(let i=0;i<500;i++){
  const first=b.schedule(()=>{});
  assert.equal(first.scheduled,true);
  assert.ok(first.delayMs>=250&&first.delayMs<=5000);
  assert.equal(b.schedule(()=>{}).scheduled,false);
  assert.equal(timers.size,1);
  const [id,{fn}]=timers.entries().next().value;
  timers.delete(id);fn();
  assert.equal(b.state().pending,false);
 }
});

test('mutations cannot restart after any completed checkpoint, including click/fill/upload (1000)',()=>{
 for(let i=0;i<1000;i++){
  const mutator={type:['click','fill','native_input','contract_action'][i%4]};
  const state={checkpoint:{last_completed_step:i,fresh_restart_count:0}};
  assert.equal(canFreshRestart(state,mutator,{code:'technical_tab_not_controlled'},REMOTE_MAX_STEP_ATTEMPTS),false);
  assert.equal(isRetrySafeFailure(mutator,{code:'timeout-after-effect'}),false);
 }
});
