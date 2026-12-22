import test from "node:test";
import assert from "node:assert/strict";
import { PanelMCP, authorizeGateway, gatewayEndpoint } from "../lib/panel-mcp.js";
import { runMcpTurn } from "../lib/panel-mcp-chat.js";
import { argumentError, panelMcpTools, readOnlyTool } from "../lib/panel-mcp-policy.js";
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

const residentOAuth = endpoint => ({
  issuer:new URL(endpoint).origin, authorization_endpoint:endpoint+"?oauth=authorize",
  registration_endpoint:endpoint+"?oauth=register", token_endpoint:endpoint+"?oauth=token",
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
    if (request.method==="GET") return Response.json(residentOAuth(endpoint));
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

test("catalog keeps gateway schemas and annotations instead of a fixed whitelist",()=>{
  const tools=Array.from({length:9},(_,i)=>({name:"tool_"+i,originalName:"tool_"+i,
    description:"a".repeat(1500),parameters:{type:"object"},annotations:{readOnlyHint:true}}));
  assert.deepEqual(panelMcpTools(tools),tools);
  const projected=panelMcpTools(tools,{provider:"openai"});
  assert.deepEqual(projected.map(t=>t.name),tools.map(t=>t.name));
  assert.equal(projected[0].description.length,1024);
  assert.deepEqual(projected[0].parameters,tools[0].parameters);
  assert.deepEqual(projected[0].annotations,tools[0].annotations);
});

test("schema errors are exact and write approval is conservative",()=>{
  const schema={type:"object",properties:{id:{type:"integer",minimum:1},values:{type:"array",items:{type:"string"}}},
    additionalProperties:false,required:["id"]};
  assert.match(argumentError(schema,{}),/\$\.id/);
  assert.match(argumentError(schema,{id:-1}),/\$\.id/);
  assert.match(argumentError(schema,{id:1,extra:true}),/\$\.extra/);
  assert.match(argumentError(schema,{id:1,values:[1]}),/values/);
  assert.equal(argumentError(schema,{id:1,values:["x"]}),"");
  assert.equal(readOnlyTool({originalName:"prstudio_command",annotations:{destructiveHint:true}},{read_only:true}),true);
  assert.equal(readOnlyTool({originalName:"prstudio_command",annotations:{destructiveHint:true}},{}),false);
  assert.equal(readOnlyTool({originalName:"unknown"},{}),false);
});

test("an approved command follows its original job without repeating the command", async()=>{
  const names=["prstudio_command","prstudio_job","prstudio_recover"];
  const mcp={
    tools:()=>names.map(name=>({name,originalName:name,parameters:{type:"object"},annotations:{readOnlyHint:name==="prstudio_job"}})),
    async call(name,args) {
      calls.push({name,args});
      return calls.length===1 ? {structuredContent:{
        job_id:"browser_original",ok:true,error:[],status:"queued",terminal:false,poll_after_ms:1
      }} : {structuredContent:{
        job_id:"browser_original",ok:true,error:[],status:"completed",terminal:true,result:{tabs:[{id:7}]}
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
  assert.equal(events.find(event=>event.kind==="result").isError,false);
  assert.ok(events.some(event=>event.kind==="assistant" && event.text==="Una scheda"));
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
  const transport=async (url,request)=>request.method==="GET" ? Response.json(residentOAuth(endpoint)) :
    new URL(url).searchParams.get("oauth")==="register"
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

test("legacy WordPress OAuth uses advertised authorization and exact issuer, including site path",async()=>{
  const endpoint="https://shop.example/shop/wp-json/prstudio-unified/v1/mcp";
  const issuer="https://shop.example/shop";
  const redirect="https://panel.chromiumapp.org/rpconnector";
  const metadata={issuer,
    authorization_endpoint:issuer+"/wp-admin/admin-post.php?action=prstudio_mcp_v5_authorize",
    registration_endpoint:endpoint+"?oauth=register",token_endpoint:endpoint+"?oauth=token"};
  const requests=[];
  const identity={getRedirectURL:()=>redirect,launchWebAuthFlow({url}) {
    const auth=new URL(url);
    assert.equal(auth.pathname,"/shop/wp-admin/admin-post.php");
    assert.equal(auth.searchParams.get("action"),"prstudio_mcp_v5_authorize");
    assert.equal(auth.searchParams.get("resource"),endpoint);
    return redirect+"?state="+auth.searchParams.get("state")+"&code=fixture&iss="+encodeURIComponent(issuer);
  }};
  const fetcher=async (url,options)=>{
    requests.push(url);
    if(options.method==="GET") return Response.json(metadata);
    if(url===metadata.registration_endpoint) return Response.json({client_id:"prstudio_client_legacy"});
    assert.equal(url,metadata.token_endpoint);
    assert.equal(options.body.get("resource"),endpoint);
    return Response.json({access_token:"legacy-fixture",scope:"prstudio.read prstudio.write"});
  };
  assert.deepEqual(await authorizeGateway(endpoint,identity,fetcher),{endpoint,token:"legacy-fixture"});
  assert.deepEqual(requests,["https://shop.example/.well-known/oauth-authorization-server",metadata.registration_endpoint,metadata.token_endpoint]);
  const mismatched={...identity,launchWebAuthFlow:(args)=>identity.launchWebAuthFlow(args).replace(encodeURIComponent(issuer),encodeURIComponent(new URL(issuer).origin))};
  await assert.rejects(authorizeGateway(endpoint,mismatched,fetcher),/Callback OAuth non verificata/);
});

test("OAuth stops before sending credentials to an unbound token endpoint and reports the failing phase",async()=>{
  const endpoint="https://gateway.example/index.php";
  const identity={getRedirectURL:()=>"https://panel.chromiumapp.org/rpconnector"};
  let requests=0;
  await assert.rejects(authorizeGateway(endpoint,identity,async(_url,options)=>{
    assert.equal(options.method,"GET");
    requests++;
    return Response.json({...residentOAuth(endpoint),token_endpoint:"https://other.example/token"});
  }),/Scoperta OAuth.*Metadati OAuth/);
  assert.equal(requests,1);
  await assert.rejects(authorizeGateway(endpoint,identity,async()=>new Response("<html>",{status:404})),
    /Scoperta OAuth.*JSON non valida.*404/);
  assert.throws(()=>gatewayEndpoint("https://gateway.example/"),/solo il sito/);
  assert.equal(gatewayEndpoint("https://shop.example/?rest_route=%2Fprstudio-unified%2Fv1%2Fmcp"),
    "https://shop.example/?rest_route=%2Fprstudio-unified%2Fv1%2Fmcp");
});
