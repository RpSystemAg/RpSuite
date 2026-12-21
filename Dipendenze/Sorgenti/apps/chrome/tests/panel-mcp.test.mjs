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
    if(wire.method==="tools/list") result={tools:[{name,inputSchema:{type:"object",properties:{objective:{type:"string"},idempotency_key:{type:"string"}}}},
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
      assert.deepEqual(payload.tools.map(row=>row.function.name),[name,"prstudio_workflow","rpconnector_skill"]);
      assert.ok(!JSON.stringify(payload).includes(token));
      provider++;
      if(provider===3) return {choices:[{message:{content:"Richiesta eseguita."}}]};
      return {choices:[{message:{tool_calls:[{id:"id_"+provider,function:{name,arguments:JSON.stringify({
        operation:"legacy.content-seo.content-manage.create",args:{title:"Bozza",content:"Testo",status:"draft"}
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

test("an approved command follows its original job without repeating the command", async()=>{
  const names=["prstudio_command","prstudio_job","prstudio_recover"];
  const mcp={
    tools:()=>names.map(name=>({name,originalName:name,parameters:{type:"object"},annotations:{readOnlyHint:name==="prstudio_job"}})),
    async call(name,args) {
      calls.push({name,args});
      return calls.length===1 ? {structuredContent:{
        job_id:"browser_original",status:"queued",terminal:false,poll_after_ms:1
      }} : {structuredContent:{
        job_id:"browser_original",status:"completed",terminal:true,result:{tabs:[{id:7}]}
      }};
    },
  };
  const events=[];
  const calls=[];
  const approvals=[];
  let requests=0;
  const history=[{role:"user",content:"Elenca le schede"}];
  await runMcpTurn({config:{native:false,model:"local-fixture",key:""},mcp,history,
    signal:AbortSignal.timeout(6000),
    onEvent:event=>events.push(event),
    approve:async proposal=>{approvals.push(proposal);return true;},
    requestModel:async request=>{
      if(requests++===0) return {choices:[{message:{tool_calls:[{id:"fixture",function:{
        name:"prstudio_command",arguments:JSON.stringify({operation:"browser_tabs",args:{
          device_id:"4bf6ffa4-762a-4141-851a-7b6e392f2ca0"
        }})
      }}]}}]};
      const receipt=JSON.parse(request.messages.at(-1).content).structuredContent;
      assert.deepEqual(receipt.result.tabs,[{id:7}]);
      assert.equal(receipt.terminal,true);
      return {choices:[{message:{content:"Una scheda"}}]};
    },
  });
  assert.equal(approvals.length,1);
  assert.equal(approvals[0].name,"prstudio_command");
  assert.deepEqual(calls.map(call=>call.name),["prstudio_command","prstudio_job"]);
  assert.deepEqual(calls[1].args,{job_id:"browser_original"});
  assert.equal(events.find(event=>event.kind==="job").jobId,"browser_original");
});

test("browser navigation, evidence and pagination use the existing typed RpConnector operations", ()=>{
  const device_id="4bf6ffa4-762a-4141-851a-7b6e392f2ca0";
  const target={device_id,tab_id:20};
  const command=(operation,args)=>approvedArguments("prstudio_command",{operation,args},new Set());
  assert.deepEqual(command("browser_screenshot",target).args,{...target,format:"png",full_page:false});
  assert.equal(command("browser_screenshot",{...target,full_page:true}),null);
  assert.equal(command("browser_dom",{...target,selector:"#summary",max_chars:2000}).read_only,true);
  assert.equal(command("browser_dom",{...target,max_chars:2000}),null);
  assert.equal(command("browser_scroll",{...target,selector:"#panel",scroll_top:250}).args.mode,"container");
  assert.equal(command("browser_wait",{...target,selector:"#finished",mode:"text"}),null);
  const page={device_id,url:"https://example.test/sitemap.xml",offset:100,page_size:100};
  assert.equal(command("browser_sitemap_crawl",page),null);
  assert.equal(command("browser_sitemap_crawl",{...page,expected_fingerprint:"a".repeat(64)}).read_only,true);
  assert.equal(command("browser_sitemap_crawl",{...page,url:"https://127.0.0.1/sitemap.xml"}),null);
  assert.equal(command("legacy.content-seo.content-manage.list",{post_type:"post",status:"draft",page:5,per_page:20}).read_only,true);
  const operation="legacy.media-stories.media-manage.update";
  const timestamp="2026-12-19T15:41:16+00:00";
  assert.equal(command(operation,{id:5,alt:"",expected_modified_gmt:timestamp}).args.expected_modified_gmt,timestamp);
  assert.equal(command(operation,{id:5,expected_modified_gmt:timestamp}),null);
});

test("OAuth reuses the callback-bound client and replaces an explicitly rejected client once", async()=>{
  const endpoint="https://gateway.example/index.php";
  const redirect="https://panel.chromiumapp.org/rpconnector";
  const clients=new Map();
  let registrations=0;
  let invalid=false;
  const ids=[];
  const identity={
    getRedirectURL:()=>redirect,
    launchWebAuthFlow({url}) {
      const request=new URL(url);
      const id=request.searchParams.get("client_id");
      ids.push(id);
      const response=new URL(redirect);
      response.searchParams.set("state",request.searchParams.get("state"));
      response.searchParams.set("iss",new URL(endpoint).origin);
      response.searchParams.set(invalid && id.endsWith("_1") ? "error":"code",
        invalid && id.endsWith("_1") ? "invalid_client":"fixture-code");
      return response.href;
    },
  };
  const transport=async url=>new URL(url).searchParams.get("oauth")==="register"
    ? Response.json({client_id:"prstudio_client_fixture_"+(++registrations)})
    : Response.json({access_token:"fixture-access",scope:"prstudio.read prstudio.write"});
  await authorizeGateway(endpoint,identity,transport,clients);
  await authorizeGateway(endpoint,identity,transport,clients);
  assert.equal(registrations,1);
  invalid=true;
  await authorizeGateway(endpoint,identity,transport,clients);
  assert.equal(registrations,2);
  assert.deepEqual(ids.map(id=>id.at(-1)),["1","1","1","2"]);
});
