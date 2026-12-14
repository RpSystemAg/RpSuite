import assert from 'node:assert/strict';
import fs from 'node:fs';import vm from 'node:vm';
const source=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
const guarded=['startRuntime','startPolling'];
for(const name of ['startRuntime','drainRemoteQueues','recoverStalledPolling','runLocalScheduledCheck','startPolling']) {
 const a=source.indexOf('async function '+name+'(');assert.ok(a>=0);
 const guard=source.indexOf('if (!await hasBrowserWindows())',a);assert.ok(guard>a);
 const b=source.indexOf('\n',guard)+1;assert.ok(b>guard);
 // No later production dependency is supplied: an incorrectly bypassed guard fails.
 const prefix=source.slice(a,b);let disconnected=false,windowChecks=0;
 const context={pairingInProgress:false,hasBrowserWindows:async()=>{windowChecks++;return false;},clearResidentTabConsents:()=>{disconnected=true}};
 vm.runInNewContext(prefix+'\n}',context);
 const result=await vm.runInNewContext(name+'()',context);
 assert.equal(result.skipped,'browser_windows_closed',name);assert.equal(result.continuationRequired,false);assert.equal(disconnected,true);assert.equal(windowChecks,1);
 if(guarded.includes(name)){
  context.pairingInProgress=true;disconnected=false;windowChecks=0;
  const paired=await vm.runInNewContext(name+'()',context);
  assert.equal(paired.skipped,'pairing_in_progress',name);assert.equal(windowChecks,0);assert.equal(disconnected,false);
 }
}
console.log('Session06 no-window wake, drain, recovery, schedule, polling and pairing gates: passed');
