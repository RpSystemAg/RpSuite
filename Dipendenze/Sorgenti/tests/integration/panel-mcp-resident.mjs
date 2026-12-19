import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { pathToFileURL } from "node:url";
const {endpoint,token,deviceId,wordpressOffline,moduleDir}=JSON.parse(readFileSync(0,"utf8"));
const {PanelMCP}=await import(pathToFileURL(moduleDir+"/panel-mcp.js"));
const {runMcpTurn}=await import(pathToFileURL(moduleDir+"/panel-mcp-chat.js"));
const transport=async(url,request)=>{
  assert.equal(url,"https://fixture.example/index.php");
  return fetch(endpoint,request);
};
const mcp=new PanelMCP("https://fixture.example/index.php",token,transport);
const tools=await mcp.discover(AbortSignal.timeout(10000));
assert.ok(tools.some(t=>t.originalName==="prstudio_command"));
const history=[{role:"user",content:"Elenca i browser e leggi l'immagine WordPress di prova."}];
let round=0;
const approvals=[];
const seen=[];
await runMcpTurn({config:{native:false,model:"fixture",key:"provider-test-key"},
 mcp, history, signal:AbortSignal.timeout(20000),approve:async proposal=>{ approvals.push(proposal); return true; },
 requestModel:async request=>{
  assert.ok(!JSON.stringify(request).includes(token));
  seen.push(...request.messages.filter(r=>r.role==="tool").map(r=>JSON.parse(r.content)));
  const commands=[
    {operation:"browser.devices",args:{}},
    {operation:"media.image.read",args:{attachment_id:1,variant:"preview"}},
  ];
  const args=commands[round++];
  if(!args)return {choices:[{message:{content:"Letture concluse"}}]};
  return {choices:[{message:{tool_calls:[{id:"fixture_"+round,function:{name:"prstudio_command",arguments:JSON.stringify(args)}}]}}]};
 }});
assert.equal(approvals.length,2);
const devices=seen[0].structuredContent.devices;
assert.equal(devices.some(d=>d.device_id===deviceId),true);
assert.equal(seen.at(-1).isError,true);
assert.match(JSON.stringify(seen.at(-1)),wordpressOffline?/wordpress|provider|temporarily_unavailable/i:/wordpress_integration_not_configured/);
console.log("MCP panel discovered live gateway, reached owned browser identity and isolated unavailable WordPress");
