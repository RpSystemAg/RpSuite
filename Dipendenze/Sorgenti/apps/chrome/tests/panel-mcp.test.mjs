import test from "node:test";
import assert from "node:assert/strict";
import { PanelMCP, authorizeGateway } from "../lib/panel-mcp.js";
import { runMcpTurn } from "../lib/panel-mcp-chat.js";
import { approvedArguments } from "../lib/panel-mcp-policy.js";
import { CHAT_PROVIDERS, listModels } from "../lib/panel-chat-api.js";

test("Kilo Gateway discovery and NVIDIA NIM use the documented hosts", async () => {
  const config = {provider:"kilo",endpoint:CHAT_PROVIDERS.kilo.endpoint,key:"fake-kilo-key"};
  const models = await listModels(config,null,async (url,options)=>{
    assert.equal(url,"https://ai-gateway.kilo.ai/api/v1/models");
    assert.equal(options.headers.Authorization,"Bearer fake-kilo-key");
    return Response.json({data:[{id:"openai/test-model"}]});
  });
  assert.equal(models[0].id,"openai/test-model");
  assert.equal(CHAT_PROVIDERS.nvidia.endpoint,"https://integrate.api.nvidia.com/v1/chat/completions");
});

test("OAuth uses fixed callback, verifies state, and keeps token off provider wire", async () => {
  const endpoint="https://gateway.example/index.php";
  const redirect="https://ocpopmjnfhmpbijhghggejdohfakfkpg.chromiumapp.org/rpconnector";
  const identity = {
    getRedirectURL(path) {assert.equal(path,"rpconnector");return redirect;},
    launchWebAuthFlow({url,interactive}) {
      assert.equal(interactive,true);
      const params = new URL(url).searchParams;
      assert.equal(params.get("redirect_uri"),redirect);
      assert.equal(params.get("code_challenge_method"),"S256");
      assert.equal(params.get("resource"),endpoint);
      return redirect+"?state="+params.get("state")+"&code=test-auth-code&iss="+encodeURIComponent("https://gateway.example");
    }
  };
  const transport=async(url,request)=>{
    assert.equal(request.redirect,"error");
    const route = new URL(url).searchParams.get("oauth");
    if (route==="register") {
      assert.deepEqual(JSON.parse(request.body).redirect_uris,[redirect]);
      return Response.json({client_id:"prstudio_client_fixture"});
    }
    assert.equal(route,"token");
    assert.equal(request.body.get("code"),"test-auth-code");
    assert.equal(request.body.get("code_verifier").length,43);
    return Response.json({access_token:"test-access-token",scope:"prstudio.read prstudio.write"});
  };
  assert.deepEqual(await authorizeGateway(endpoint,identity,transport),{endpoint,token:"test-access-token"});
  await assert.rejects(authorizeGateway(endpoint,{...identity,launchWebAuthFlow:()=>redirect+"?code=wrong"},transport),/non verificata/);
});

test("MCP is discovered from the gateway and only an approved typed editorial operation is submitted", async()=>{
  const token="connector-fixture-token";
  const name="prstudio_command";
  let calls=0;
  let provider=0;
  const client = new PanelMCP("https://gateway.example/index.php",token,async(url, request)=>{
    assert.equal(url,"https://gateway.example/index.php");
    assert.equal(request.headers.Authorization,"Bearer "+token);
    const wire = JSON.parse(request.body);
    let result;
    if(wire.method==="initialize") result={protocolVersion:"2025-06-18",instructions:"Use original job ids"};
    if(wire.method==="tools/list") result={tools:[{name,inputSchema:{type:"object"}},
      {name:"prstudio_workflow",inputSchema:{type:"object"}}]};
    if(wire.method==="tools/call") {
      calls++;
      assert.equal(wire.params.name,name);
      assert.equal(wire.params.arguments.operation,"legacy.content-seo.content-manage.create");
      assert.equal(wire.params.arguments.args.status,"draft");
      assert.match(wire.params.arguments.objective,/^RpSuite Browser /);
      assert.match(wire.params.arguments.idempotency_key,/^panel-/);
      result={structuredContent:{job_id:"browser_fixture",sensitive:token}};
    }
    return Response.json({jsonrpc:"2.0",id:wire.id,result});
  });
  assert.equal((await client.discover()).length,2);
  const history=[{role:"user",content:"Scrivi una bozza"}];
  const jobIds=new Set();
  await runMcpTurn({
    config:{native:false,model:"test",key:"model-fixture-key"},mcp:client,history,previousJobs:jobIds,
    approve:async()=>provider===2,
    requestModel:async payload=>{
      assert.deepEqual(payload.tools.map(row=>row.function.name),[name]);
      assert.ok(!JSON.stringify(payload).includes(token));
      provider++;
      if(provider===3) return {choices:[{message:{content:"Richiesta eseguita."}}]};
      return {choices:[{message:{tool_calls:[{id:"id_"+provider,function:{name,arguments:JSON.stringify({
        operation:"legacy.content-seo.content-manage.create",args:{title:"Bozza",content:"Testo"}
      })}}]}}]};
    },
  });
  assert.equal(calls,1);
  assert.ok(jobIds.has("browser_fixture"));
  assert.match(history[2].text,/not_executed/);
});

test("featured media uses the native setter and detach command with explicit positive IDs", ()=>{
  const prefix="legacy.content-seo.content-manage.";
  const set={operation:prefix+"set-featured-media",args:{post_id:14,media_id:9}};
  const detach={operation:prefix+"remove-featured-media",args:{post_id:14}};
  const approve=input=>approvedArguments("prstudio_command",input,new Set());
  assert.deepEqual(approve(set).args,set.args);
  assert.equal(approve(detach).read_only,false);
  assert.equal(approve({...set,args:{post_id:14}}),null);
  assert.equal(approve({...detach,args:{post_id:-1}}),null);
  assert.equal(approve({...detach,args:{post_id:14,delete_file:true}}),null);
});

test("rejects generic batches, arbitrary script, unauthorized job IDs, and unsafe editable content", ()=>{
  const jobs=new Set(["browser_fixture"]);
  for(const payload of [{operation:"browser_eval",args:{expression:"document.title"}},
    {operation:"browser.devices",commands:[{}]},
    {operation:"legacy.content-seo.content-manage.create",args:{title:"Bozza",content:"<script></script>"}},
    {operation:"legacy.content-seo.content-manage.create",args:{title:"Bozza",content:"Testo",status:"publish"}},
    {operation:"browser_open",args:{device_id:"4bf6ffa4-762a-4141-851a-7b6e392f2ca0",url:"https://127.0.0.1/"}}
  ]) assert.equal(approvedArguments("prstudio_command",payload,jobs),null);
  jobs.add("work_fixture");
  assert.deepEqual(approvedArguments("prstudio_recover",{operation:"work_status",work_id:"work_fixture"},jobs),
    {operation:"work_status",work_id:"work_fixture",read_only:true});
  assert.equal(approvedArguments("prstudio_recover",{operation:"work_status",work_id:"work_other"},jobs),null);
  assert.equal(approvedArguments("prstudio_recover",{operation:"work_finalize",work_id:"work_fixture"},jobs),null);
  assert.equal(approvedArguments("prstudio_job",{job_id:"other"},jobs),null);
  assert.deepEqual(approvedArguments("prstudio_job",{job_id:"browser_fixture"},jobs),{job_id:"browser_fixture"});
});
