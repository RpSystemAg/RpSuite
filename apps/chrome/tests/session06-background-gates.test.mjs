import assert from 'node:assert/strict';
import fs from 'node:fs';import vm from 'node:vm';
const source=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
for(const name of ['startRuntime','drainRemoteQueues','recoverStalledPolling','runLocalScheduledCheck','startPolling']) {
 const a=source.indexOf('async function '+name+'(');assert.ok(a>=0);const b=source.indexOf('\n',source.indexOf('if (!await hasBrowserWindows())',a))+1;
 // Extract and execute the production guard, with every later dependency absent:
 // missing gating would therefore throw instead of producing the intended skip.
 const prefix=source.slice(a,b);let disconnected=false;
 const context={hasBrowserWindows:async()=>false,disconnectRpBrowserBridge:()=>{disconnected=true}};
 const run=vm.runInNewContext(prefix+'\n}',context);
 const result=await vm.runInNewContext(name+'()',context);
 assert.equal(result.skipped,'browser_windows_closed',name);assert.equal(result.continuationRequired,false);assert.equal(disconnected,true);
}
console.log('Session06 no-window wake, drain, recovery, schedule and legacy poll gates: passed');
