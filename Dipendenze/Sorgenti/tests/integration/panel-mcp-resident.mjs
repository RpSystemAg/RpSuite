import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { createServer } from "node:http";
import { once } from "node:events";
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
    {operation:"browser.devices",read_only:true,args:{}},
    {operation:"media.image.read",read_only:true,args:{attachment_id:1,variant:"preview"}},
  ];
  const args=commands[round++];
  if(!args)return {choices:[{message:{content:"Letture concluse"}}]};
  return {choices:[{message:{tool_calls:[{id:"fixture_"+round,function:{name:"prstudio_command",arguments:JSON.stringify(args)}}]}}]};
 }});
assert.equal(approvals.length,0);
const devices=seen[0].structuredContent.devices;
assert.equal(devices.some(d=>d.device_id===deviceId),true);
assert.equal(seen.at(-1).isError,true);
assert.match(JSON.stringify(seen.at(-1)),wordpressOffline?/wordpress|provider|temporarily_unavailable/i:/wordpress_integration_not_configured/);
console.log("MCP panel discovered live gateway, reached owned browser identity and isolated unavailable WordPress");

const {providerConfig,listModels,requestProvider}=await import(pathToFileURL(moduleDir+"/panel-chat-api.js"));
const localRequests=[];
let serverError;
let localRound=0;
const modelServer=createServer(async (req,res)=>{
  try {
    assert.equal(req.headers.authorization,undefined);
    let response;
    if(req.method==="GET" && req.url==="/v1/models") {
      response={data:[{id:"fixture-local"}]};
    } else {
      assert.equal(req.method,"POST");
      assert.equal(req.url,"/v1/chat/completions");
      const chunks=[];
      for await(const chunk of req) chunks.push(chunk);
      const body=JSON.parse(Buffer.concat(chunks).toString("utf8"));
      assert.ok(!JSON.stringify(body).includes(token));
      localRequests.push(body);
      if(localRound++===0) {
        response={choices:[{message:{tool_calls:[{id:"local-fixture",function:{
          name:"prstudio_command",arguments:JSON.stringify({operation:"browser.devices",read_only:true,args:{}})
        }}]}}]};
      } else {
        const devices=JSON.parse(body.messages.at(-1).content).structuredContent.devices;
        assert.ok(devices.some(device=>device.device_id===deviceId));
        response={choices:[{message:{content:"Il dispositivo è associato."}}]};
      }
    }
    res.writeHead(200,{"Content-Type":"application/json"});
    res.end(JSON.stringify(response));
  } catch(error) {
    serverError=error;
    res.writeHead(500);
    res.end();
  }
});
modelServer.listen(0,"127.0.0.1");
await once(modelServer,"listening");
try {
  const local=providerConfig({provider:"ollama",endpoint:String(modelServer.address().port),model:"fixture-local"});
  assert.deepEqual(await listModels(local,AbortSignal.timeout(5000)),
    [{id:"fixture-local",label:"fixture-local"}]);
  const localHistory=[{role:"user",content:"Elenca i dispositivi"}];
  await runMcpTurn({config:local,mcp,history:localHistory,signal:AbortSignal.timeout(15000),
    approve:async proposal=>proposal.args.operation==="browser.devices",
    requestModel:(payload,signal)=>requestProvider(local,payload,signal),
  });
  assert.equal(localRequests.length,2);
  assert.equal(localHistory.at(-1).content,"Il dispositivo è associato.");
  console.log("MCP panel completed loopback HTTP model protocol with optional API key and a real gateway");
} finally {
  modelServer.closeAllConnections();
  await new Promise(resolve=>modelServer.close(resolve));
  if(serverError)throw serverError;
}
