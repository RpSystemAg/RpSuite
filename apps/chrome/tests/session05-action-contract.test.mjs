import fs from 'node:fs';
import assert from 'node:assert/strict';
import { actionToSteps } from '../lib/protocol.js';
const map=JSON.parse(fs.readFileSync(new URL('../generated/browser-action-executability.json',import.meta.url))).actions;
const registry=JSON.parse(fs.readFileSync(new URL('../generated/rpsuite-complete-runtime-registry.json',import.meta.url)));
let count=0;
for(const [action,row] of Object.entries(map)) {
  if(!row.protocol_executable)continue;
  const args={url:'https://example.test/',selector:'#target',text:'fixture',value:'fixture',key:'Enter',width:1024,height:768,tab_id:1};
  if(['browser_batch','playwright_flow'].includes(action))args.steps=[{type:'page_snapshot',tabId:1}];
  const steps=actionToSteps(action,args);
  assert.ok(Array.isArray(steps)&&steps.length,action+' has no compiled steps');
  assert.ok(steps.every(step=>typeof step.type==='string'&&step.type),action+' has an invalid opcode');
  count++;
}
assert.equal(count,206);
assert.equal(map.rpconnector_frontend_manage_playwright_select_text.protocol_executable,true);
assert.equal(actionToSteps('playwright_select_text',{selector:'#target',text:'fixture'})[0].type,'select_text');
console.log('206 protocol-executable actions compile: passed (contract only; not 206 E2E executions)');
