import test from "node:test";
import assert from "node:assert/strict";
import { readFile, readdir } from "node:fs/promises";
import { CHAT_PROVIDERS, providerConfig, ProviderHttpError, requestProvider } from "../lib/panel-chat-api.js";
import { PanelMCP } from "../lib/panel-mcp.js";
import { buildMcpRequest, portableMcpHistory, runMcpTurn, verifyPendingMcpWork } from "../lib/panel-mcp-chat.js";
import { OPERATIONAL_SKILLS, SKILLS } from "../lib/rpconnector-skills.js";

const source=new URL("../../../",import.meta.url);
const gatewayCatalog=JSON.parse(await readFile(new URL("apps/wordpress/rpsuite-unified-control/standalone-gateway/public-tools.json",source),"utf8"));
const tools=Object.values(gatewayCatalog).map(({outputSchema,...tool})=>tool);
const skillFiles={};
for(const packageName of ["rpconnector","rpsuite-personal"]) {
  const parent=new URL("integrations/chatgpt/"+packageName+"/skills/",source);
  for(const name of await readdir(parent)) {
    skillFiles[name]=await readFile(new URL(name+"/SKILL.md",parent),"utf8");
  }
}
const instructions="Contratto operativo gateway integrale.\nSegui lo stesso handle, schema e azioni di verifica.\n"+ "Test con caratteri è, Ω. ".repeat(120);
const gatewayToken="fixture-gateway-credential-123456";
const modelKey="fixture-model-credential-123456";
const levels=["auto","low","medium","high","xhigh"];
const accountParams={
  compatible:"https://compatible.example/v1/chat/completions",
  azure:"fixture-resource",
  bedrock:"us-east-1",
  cloudflare:"0123456789abcdef0123456789abcdef",
  alibaba:"fixtureworkspace:cn-beijing",
};
const callsForSkills=Object.keys(skillFiles).map(name=>({name:"rpconnector_skill",args:{name}}));
const systemFrom=(config,body)=>config.native ? body.system : body.messages[0]?.content;
const definitionsFrom=(config,body)=>config.native ? body.tools.map(t=>({name:t.name,description:t.description,schema:t.input_schema})) :
  body.tools.map(t=>({name:t.function.name,description:t.function.description,schema:t.function.parameters}));

function fixtureGateway({catalog=tools,initialInstructions=instructions,endpoint="https://gateway.example/mcp",serverInfo,invoke}={}) {
  const calls=[];
  const pages=[];
  let pageOverride;
  let instructionOverride=initialInstructions;
  const mcp=new PanelMCP(endpoint,gatewayToken,async(_url,request)=>{
    assert.equal(request.headers.Authorization,"Bearer "+gatewayToken);
    const wire=JSON.parse(request.body);
    let result;
    if(wire.method==="initialize") result={protocolVersion:"2025-06-18",instructions:instructionOverride,serverInfo};
    else if(wire.method==="tools/list") {
      const cursor=wire.params.cursor;
      pages.push(cursor ?? "");
      result=pageOverride ? pageOverride(cursor) : cursor==="p2" ? {tools:catalog.slice(4)} : {tools:catalog.slice(0,4),nextCursor:"p2"};
    } else {
      assert.equal(wire.method,"tools/call");
      calls.push(wire.params);
      result=invoke ? await invoke(wire.params) : {structuredContent:{ok:true,status:"completed",terminal:true}};
    }
    return Response.json({jsonrpc:"2.0",id:wire.id,result});
  });
  return {mcp,calls,pages,setPage:value=>{pageOverride=value;},setInstructions:value=>{instructionOverride=value;}};
}

function nativeOrCompatible(config,fnCalls,final=false) {
  if(config.native) return {content:final ? [{type:"text",text:"Fixture completa"}] :
    fnCalls.map((call,i)=>({type:"tool_use",id:"fixture_"+i,name:call.name,input:call.args}))};
  return {choices:[{message:final ? {content:"Fixture completa"} : {tool_calls:
    fnCalls.map((call,i)=>({id:"fixture_"+i,type:"function",function:{name:call.name,arguments:JSON.stringify(call.args)}}))}}]};
}

function assertGatewayContract(config,body,mcp) {
  const modelTools=definitionsFrom(config,body);
  assert.equal(modelTools.length,tools.length+1);
  assert.deepEqual(modelTools.slice(0,-1).map(row=>row.name),tools.map(tool=>tool.name));
  for (const [i,tool] of tools.entries()) {
    assert.deepEqual(modelTools[i].schema,tool.inputSchema);
    const expected=["openai","azure"].includes(config.provider) ? tool.description.slice(0,1024) : tool.description;
    assert.equal(modelTools[i].description,expected);
  }
  assert.equal(modelTools.at(-1).name,"rpconnector_skill");
  assert.deepEqual(modelTools.at(-1).schema.properties.name.enum,Object.keys(SKILLS));
  const system=systemFrom(config,body);
  assert.ok(system.includes(instructions));
  assert.ok(system.includes(JSON.stringify(mcp.tools().map(tool=>({
    name:tool.name,annotations:tool.annotations,
    ...(["openai","azure"].includes(config.provider) && tool.description.length>1024 ? {full_description:tool.description}:{}),
  })))));
  for(const name of OPERATIONAL_SKILLS) assert.ok(system.includes(skillFiles[name]));
  for(const [name,body] of Object.entries(skillFiles)) {
    const description=body.match(/^description: (.+)$/m)?.[1];
    assert.ok(system.includes(JSON.stringify({name,description,included:OPERATIONAL_SKILLS.includes(name)})));
  }
  if(!config.native) assert.equal(body.messages.filter(row=>row.role==="system").length,1);
  assert.ok(!JSON.stringify(body).includes(gatewayToken));
  assert.ok(!JSON.stringify(body).includes(modelKey));
}

test("the browser-only standalone gateway keeps the resident route",async()=>{
  const {mcp}=fixtureGateway({
    endpoint:"https://gateway.example/rpsuite-gateway/index.php",
    serverInfo:{name:"RpSuite Standalone Gateway"},
    initialInstructions:"Use browser.devices for discovery and browser_tabs to check the selected device.",
  });
  await mcp.discover();
  assert.equal(mcp.browserMode,"resident");
});

test("all five shipped skills are identical to the official ChatGPT source files",()=>{
  assert.equal(Object.keys(SKILLS).length,5);
  assert.deepEqual(SKILLS,skillFiles);
});

test("incomplete or conflicting discovery cannot replace the last valid instruction and tool snapshot",async()=>{
  const {mcp,pages,setPage,setInstructions}=fixtureGateway();
  await mcp.discover();
  assert.deepEqual(pages,["","p2"]);
  const snapshot=mcp.tools();
  setInstructions("Nuove istruzioni non committate");
  setPage(()=>({tools:[tools[0]],nextCursor:"repeat"}));
  await assert.rejects(mcp.discover(),/duplicata|Paginazione/);
  assert.deepEqual(mcp.tools(),snapshot);
  assert.equal(mcp.instructions,instructions);
  setInstructions("");
  await assert.rejects(mcp.discover(),/Istruzioni operative/);
  assert.deepEqual(mcp.tools(),snapshot);
  assert.equal(mcp.instructions,instructions);
});

test("aliases preserve every gateway tool, including names reserved by the provider or local skill",async()=>{
  const catalog=["valid_tool","gateway.tool","rpconnector_skill","rpsuite_mcp_alias_0"].map(name=>({
    name,description:"Descriptor "+name,inputSchema:{type:"object"},annotations:{readOnlyHint:true},
  }));
  const {mcp,calls}=fixtureGateway({catalog});
  // The fixture only emits a second page when needed for this separate alias test.
  await mcp.discover();
  assert.equal(new Set(mcp.tools().map(t=>t.name)).size,catalog.length);
  for(const tool of mcp.tools()) {
    await mcp.call(tool.name,{nested:{exact:"value"},count:7});
  }
  assert.deepEqual(calls.map(c=>c.name),catalog.map(t=>t.name));
  assert.ok(calls.every(c=>JSON.stringify(c.arguments)===JSON.stringify({nested:{exact:"value"},count:7})));
});

test("provider description limit preserves the entire gateway text in the system contract",async()=>{
  const long={...tools[0],description:"Descrizione estesa. ".repeat(200)};
  const {mcp}=fixtureGateway({catalog:[long,...tools.slice(1)]});
  await mcp.discover();
  const cfg={provider:"openai",model:"fixture",key:""};
  const request=buildMcpRequest(cfg,mcp,[{role:"user",content:"fixture"}]);
  assert.equal(request.tools[0].function.description,long.description.slice(0,1024));
  assert.ok(request.messages[0].content.includes(JSON.stringify(long.description)));
  assert.deepEqual(request.tools[0].function.parameters,long.inputSchema);
});

for (const provider of Object.keys(CHAT_PROVIDERS)) {
  test("MCP parity for "+provider+" at all five reasoning levels",async()=>{
    for(const effort of levels) {
      const model=provider==="anthropic" ? "claude-sonnet-4-6" : "fixture/any-tool-model";
      const cfg={...providerConfig({provider,model,key:modelKey,endpoint:accountParams[provider]}),effort};
      const {mcp,calls}=fixtureGateway();
      await mcp.discover();
      const requestHistory=[{role:"user",content:"Fixture verifica contratto"}];
      const proposals=[...callsForSkills,{name:"prstudio_health",args:{}}];
      let accepted=0,attempts=0,nativeRejections=0,approvals=0;
      const signal=AbortSignal.timeout(10000);
      await runMcpTurn({
        config:cfg,mcp,history:requestHistory,signal,approve:async()=>{approvals++;return false;},
        requestModel:(payload,signal)=>requestProvider(cfg,payload,signal,async(url,request)=>{
          attempts++;
          assert.equal(url,cfg.endpoint);
          const body=JSON.parse(request.body);
          assert.equal(body.model,model);
          assertGatewayContract(cfg,body,mcp);
          // Simulate providers whose API does not accept a native effort parameter.
          if(Object.hasOwn(body,"reasoning_effort") || body.reasoning || body.thinking) {
            nativeRejections++;
            return Response.json({}, {status:422});
          }
          if(accepted++===0) return Response.json(nativeOrCompatible(cfg,proposals));
          return Response.json(nativeOrCompatible(cfg,[],true));
        }),
      });
      assert.equal(accepted,2);
      assert.equal(approvals,0);
      assert.deepEqual(calls,[{name:"prstudio_health",arguments:{}}]);
      assert.equal(attempts,accepted+nativeRejections);
      if(effort==="auto") assert.equal(nativeRejections,0);
      else assert.ok(nativeRejections>=2);
      const results=requestHistory.filter(row=>row.role==="tool");
      for(const [i,call] of callsForSkills.entries()) {
        const actual=JSON.parse(results[i].text).content[0].text;
        assert.equal(actual,skillFiles[call.args.name]);
      }
    }
  });
}

test("oversized repeated gateway manuals preserve complete operating guidance and input/output schemas",async()=>{
  const tool=tools.find(row=>row.name==="prstudio_tool_manual");
  const description={found:true,tool:"prstudio_command",guidance:"Guida operativa completa. ".repeat(3100),
    input_schema:gatewayCatalog.prstudio_command.inputSchema,output_schema:gatewayCatalog.prstudio_command.outputSchema};
  const result={structuredContent:{ok:true,status:"completed",terminal:true,
    result:{result:description},data:description},
    content:[{type:"text",text:JSON.stringify(description)}]};
  assert.ok(JSON.stringify(result).length>60000);
  const mcp={
    instructions,
    tools:()=>[{name:tool.name,originalName:tool.name,description:tool.description,parameters:tool.inputSchema,annotations:tool.annotations}],
    call:async(name,args)=>{
      assert.equal(name,"prstudio_tool_manual");
      assert.deepEqual(args,{tool:"prstudio_command"});
      return result;
    },
  };
  const history=[{role:"user",content:"Leggi il manuale completo"}];
  let round=0;
  await runMcpTurn({config:{native:false,model:"fixture",key:""},mcp,history,
    requestModel:async()=>nativeOrCompatible({native:false},[{name:"prstudio_tool_manual",args:{tool:"prstudio_command"}}],round++!==0)});
  const projected=JSON.parse(history.find(row=>row.role==="tool").text);
  assert.deepEqual(projected.structuredContent.data,description);
  assert.equal(projected.truncated,undefined);
});


function textResponse(config,text) {
  return config.native ? {content:[{type:"text",text}]} : {choices:[{message:{content:text}}]};
}

for (const provider of Object.keys(CHAT_PROVIDERS)) {
  test("MCP JSON contract for "+provider+" at all five reasoning levels",async()=>{
    for (const effort of levels) {
      const cfg={...providerConfig({provider,model:"fixture-chat",key:modelKey,endpoint:accountParams[provider]}),effort};
      const {mcp,calls}=fixtureGateway();
      await mcp.discover();
      const session={};
      const modes=[];
      let rounds=0,rejections=0;
      const signal=AbortSignal.timeout(10_000);
      const desired={rpconnector:"call",name:"prstudio_health",arguments:{}};
      await runMcpTurn({config:cfg,mcp,history:[{role:"user",content:"Verifica stato"}],session,signal,
        onEvent:event=>{if(event.kind==="tool_mode") modes.push(event.mode);},
        requestModel:(payload,signal)=>requestProvider(cfg,payload,signal,async (_,request)=>{
          const body=JSON.parse(request.body);
          if (body.tools) {
            rejections++;
            return Response.json({}, {status:422});
          }
          const system=systemFrom(cfg,body);
          const definitions=mcp.tools().map(({name,description,parameters})=>({name,description,parameters}));
          const catalog=JSON.parse(system.split("\n").find(line=>line.startsWith(JSON.stringify(definitions).slice(0,-1)+",")));
          assert.deepEqual(catalog.slice(0,-1),definitions);
          assert.ok(system.includes(instructions));
          for (const name of OPERATIONAL_SKILLS) assert.ok(system.includes(skillFiles[name]));
          assert.ok(!JSON.stringify(body).includes(gatewayToken));
          if (rounds++===0) return Response.json(textResponse(cfg,JSON.stringify(desired)));
          assert.equal(JSON.parse(body.messages.at(-1).content).result.structuredContent.ok,true);
          return Response.json(textResponse(cfg,"Stato verificato."));
        }),
      });
      assert.ok(rejections>0);
      assert.equal(rounds,2);
      assert.equal(session.textTools,true);
      assert.deepEqual(modes,["text"]);
      assert.deepEqual(calls,[{name:"prstudio_health",arguments:{}}]);
    }
  });
}

test("JSON proposals share schema checks and write confirmation",async()=>{
  const {mcp,calls}=fixtureGateway();
  await mcp.discover();
  const cfg={model:"fixture",toolMode:"text"};
  const command="prstudio_command";
  for (const args of [{read_only:"yes"},{operation:"editorial.update",domain:"content",entity:"post",args:{}}]) {
    const history=[{role:"user",content:"Aggiorna fixture"}];
    let rounds=0,approvals=0;
    await runMcpTurn({config:cfg,mcp,history,signal:AbortSignal.timeout(5000),approve:async()=>{approvals++;return false;},
      requestModel:async()=>textResponse(cfg,rounds++ ? "Comando completato." :
        JSON.stringify({rpconnector:"call",name:command,arguments:args})),
    });
    const error=JSON.parse(history.find(row=>row.role==="tool").text).error;
    assert.equal(error.code,args.operation ? "not_executed" : "invalid_arguments");
    assert.equal(approvals,args.operation ? 1 : 0);
    assert.deepEqual(calls,[]);
    assert.match(history.at(-1).content,args.operation ? /conferma/ : /argomenti/);
  }
  await assert.rejects(runMcpTurn({config:cfg,mcp,history:[{role:"user",content:"Stato"}],
    requestModel:async()=>textResponse(cfg,JSON.stringify({rpconnector:"call",name:"wrong",arguments:{}})),
  }),/Proposta MCP JSON non valida/);
  assert.deepEqual(calls,[]);
});

for (const provider of ["deepseek","nvidia"]) test(provider+" replays reasoning metadata while continuing MCP tool calls",async()=>{
  const {mcp,calls}=fixtureGateway();
  await mcp.discover();
  const cfg={model:"fixture",provider,effort:"high"};
  const history=[{role:"user",content:"Stato 1"}];
  let rounds=0;
  const requestModel=async payload=>{
    if (rounds++===0) {
      const reply=nativeOrCompatible(cfg,[{name:"prstudio_health",args:{}}]);
      reply.choices[0].message.reasoning_content="fixture-private-tool-round";
      return reply;
    }
    assert.equal(payload.messages.find(row=>row.tool_calls)?.reasoning_content,"fixture-private-tool-round");
    if (rounds===3) assert.ok(payload.messages.some(row=>row.reasoning_content==="fixture-private-final-round"));
    const reply=textResponse(cfg,"Stato del gateway.");
    reply.choices[0].message.reasoning_content="fixture-private-final-round";
    return reply;
  };
  await runMcpTurn({config:cfg,mcp,history,requestModel});
  history.push({role:"user",content:"Stato 2"});
  await runMcpTurn({config:cfg,mcp,history,requestModel});
  assert.equal(calls.length,1);
  assert.equal(rounds,3);
  assert.ok(history.filter(row=>row.role==="assistant").every(row=>!row.content.includes("fixture-private")));
});


const command=(operation,args,readOnly=true,domain="browser",entity="browser",extra={})=>({
  name:"prstudio_command",args:{domain,entity,operation,read_only:readOnly,args,...extra},
});
const describe=capability=>({name:"prstudio_capability_describe",args:{capability}});
const success=data=>({structuredContent:{ok:true,status:"completed",terminal:true,data}});
const wordpressEndpoint="https://gateway.example/wp-json/prstudio-unified/v1/mcp";

test("WordPress rejects resident routing locally, then lists actual tabs with a JSON retry",async()=>{
  const desired=command("tabs",{});
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:()=>success({tabs:[]})});
  await mcp.discover();
  assert.equal(mcp.browserMode,"wordpress");
  const cfg={model:"fixture-chat"};
  const events=[];
  let round=0;
  await runMcpTurn({config:cfg,mcp,history:[{role:"user",content:"Mostra le schede disponibili"}],
    onEvent:event=>events.push(event),
    requestModel:async body=>{
      assert.match(systemFrom(cfg,body),/Su questo gateway WordPress elenca le schede/);
      if (round++===0) return nativeOrCompatible(cfg,[command("browser.devices",{})]);
      if (round===2) {
        assert.match(JSON.stringify(body),/browser_gateway_mode_mismatch/);
        return textResponse(cfg,"Mi fermo.");
      }
      if (round===3) {
        assert.equal(body.tools,undefined);
        return textResponse(cfg,JSON.stringify({rpconnector:"call",name:desired.name,arguments:desired.args}));
      }
      return textResponse(cfg,"Schede verificate.");
    },
  });
  assert.deepEqual(calls, [{name:desired.name,arguments:desired.args}]);
  assert.ok(events.some(e=>e.kind==="tool_mode" && e.mode==="text"));
  assert.equal(events.at(-1).text,"Schede verificate.");
});

test("WordPress finds a product by title, reads an uncertain effect and never retries the write",async()=>{
  const lookup="legacy.catalog-commerce.products-manage.list";
  const update="commerce.product.update";
  const title="Prodotto sintetico Alfa";
  const changed="Prodotto Alfa • confezione 75 cl";
  const id=91;
  const config={model:"fixture-chat"};
  const productSearch=command(lookup,{search:title,per_page:20},true,"catalog_commerce","product",{operation_kind:"capability"});
  const productUpdate=command(update,{id,changes:{name:changed}},false,"commerce","product",{operation_kind:"capability"});
  const search={name:"prstudio_capability_search",args:{query:"commerce.product.search",domain:"commerce"}};
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:({name,arguments:args})=>{
    if (name===search.name) return success({items:args.query===lookup ? [{id:lookup}] : []});
    if (name==="prstudio_capability_describe") return success({id:args.capability,input_schema:{type:"object"}});
    if (args.operation===lookup) return success({items:[{id,name:title}]});
    if (args.operation==="commerce.product.read") return success({id,name:changed});
    return {isError:true,structuredContent:{ok:false,status:"failed",terminal:true,job_id:"fixture_job",
      error:{code:"execution_result_unverified",message:"Gateway verification failed."}}};
  }});
  await mcp.discover();
  const events=[];
  const phases=[[search,search],[describe(lookup),describe(update)],[productSearch],[productUpdate],[]];
  const approvals=[];
  await runMcpTurn({config,mcp,history:[{role:"user",content:"Aggiorna il titolo di "+title}],
    onEvent:event=>events.push(event),approve:async call=>{approvals.push(call);return true;},
    requestModel:async body=>{
      assert.match(systemFrom(config,body),/legacy\.catalog-commerce\.products-manage\.list/);
      const phase=phases.shift();
      return nativeOrCompatible(config,phase,phase.length===0);
    },
  });
  assert.deepEqual(calls.map(row=>row.arguments.query ?? row.arguments.capability ?? row.arguments.operation),
    ["commerce.product.search",lookup,lookup,update,lookup,update,"commerce.product.read"]);
  assert.equal(approvals.length,1);
  assert.ok(events.some(e=>e.verification?.verified && e.isError && e.jobId==="fixture_job"));
  assert.match(events.at(-1).text,/Effetto osservato.*execution_result_unverified/);
});

for (const [mode,endpoint] of [["WordPress",wordpressEndpoint],["resident","https://gateway.example/mcp"]]) {
  test(mode+" asks for a destination before approving an incomplete browser_open",async()=>{
    const {mcp,calls}=fixtureGateway({endpoint});
    await mcp.discover();
    const config={model:"fixture-browser",effort:"low"};
    const events=[];
    let round=0;
    await runMcpTurn({config,mcp,history:[{role:"user",content:"Apri una tab"}],
      onEvent:event=>events.push(event),
      approve:async()=>assert.fail("A navigation without a destination must not request approval"),
      requestModel:async()=>nativeOrCompatible(config,[command("browser_open",{},false)],round++!==0),
    });
    assert.deepEqual(calls,[]);
    assert.match(events.at(-1).text,/Quale indirizzo HTTP o HTTPS/);
    assert.ok(!events.some(event=>event.verification?.status==="readback_target_missing"));
  });
}

test("WordPress browser readback uses tabs and accepts a returned tabId without a resident device",async()=>{
  const url="https://example.test/fixture";
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:({arguments:args})=>
    success(args.operation==="browser_open" ? {tabId:77,url} : {tabs:[{tabId:77,url}]})});
  await mcp.discover();
  const cfg={model:"fixture-browser"};
  const events=[];
  let round=0;
  await runMcpTurn({config:cfg,mcp,history:[{role:"user",content:"Apri la pagina di prova"}],
    onEvent:event=>events.push(event),approve:async()=>true,
    requestModel:async()=>nativeOrCompatible(cfg,[command("browser_open",{url},false)],round++!==0),
  });
  assert.deepEqual(calls.map(row=>row.arguments.operation),["browser_open","tabs"]);
  assert.ok(events.some(e=>e.verification?.verified));
});

test("WordPress opens on the paired profile and verifies the returned tab on its original device and lane", async()=>{
  const url="https://trends.example.test/trends/";
  const device="3d7ab953-ec7e-43c0-9628-5eda09ab49c5";
  const lane="lane_"+"a".repeat(32);
  const target={device_id:device,lane_handle:lane,tab_id:77};
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:({name,arguments:args})=>{
    if (args.operation==="browser_open") {
      assert.equal(args.args.device_id,device);
      return {structuredContent:{ok:true,status:"queued",terminal:false,job_id:"opening",poll_after_ms:1}};
    }
    if (name==="prstudio_job") {
      assert.equal(args.job_id,"opening");
      return {structuredContent:{ok:true,status:"completed",terminal:true,job_id:"opening",target,data:{tabId:77,url}}};
    }
    assert.equal(args.operation,"browser_verify_url");
    assert.deepEqual(args.args,{device_id:device,lane_handle:lane,tab_id:77,url});
    assert.equal(args.read_only,true);
    return {structuredContent:{ok:true,status:"completed",terminal:true,target,data:{tabId:77,url,matched:true}}};
  }});
  await mcp.discover();
  const status={paired:true,deviceId:device,mcpEndpoint:wordpressEndpoint};
  assert.equal(mcp.pairedWordPressDevice({...status,mcpEndpoint:"https://another.example/wp-json/prstudio-unified/v1/mcp"}),undefined);
  assert.equal(mcp.pairedWordPressDevice({...status,authExpired:true}),undefined);
  const config={model:"fixture-browser",effort:"low"};
  const events=[];
  let round=0;
  await runMcpTurn({config,mcp,history:[{role:"user",content:"Apri una scheda e vai su Google Trends. Dimmi il titolo."}],
    pairedBrowserDevice:mcp.pairedWordPressDevice(status),onEvent:event=>events.push(event),
    approve:async call=>{
      assert.equal(call.args.args.device_id,device);
      return true;
    },
    requestModel:async()=>round++===0 ? nativeOrCompatible(config,[command("browser_open",{url,tab_id:14,browser_target:"chrome",
      device_id:"87eac4a9-76e2-4780-a1b0-96d84c32b40f"},false)]) :
      textResponse(config,"Titolo rilevato: Google Trends."),
  });
  assert.deepEqual(calls.map(row=>row.arguments.operation ?? row.name),["browser_open","prstudio_job","browser_verify_url"]);
  assert.ok(events.some(event=>event.jobId==="opening" && event.verification?.verified && event.verification.tab_id===77));
  assert.equal(events.at(-1).text,"Titolo rilevato: Google Trends.");
});

test("WordPress displays an independent readback failure and preserves the original opening job",async()=>{
  const url="https://example.test/fixture";
  const device="3d7ab953-ec7e-43c0-9628-5eda09ab49c5";
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:({arguments:args})=>{
    if (args.operation==="browser_open") return {structuredContent:{
      ok:true,status:"completed",terminal:true,job_id:"opening",target:{device_id:device,tab_id:77},data:{tabId:77,url},
    }};
    assert.equal(args.args.device_id,device);
    return {isError:true,structuredContent:{ok:false,status:"technical_error",terminal:true,
      error:{code:"prstudio_browser_device_unavailable",message:"Il dispositivo originale non risponde."}}};
  }});
  await mcp.discover();
  const config={model:"fixture-browser",effort:"low"};
  const events=[];
  const session={};
  await runMcpTurn({config,mcp,session,history:[{role:"user",content:"Apri la pagina di prova"}],
    onEvent:event=>events.push(event),approve:async()=>true,
    requestModel:async()=>nativeOrCompatible(config,[command("browser_open",{url},false)]),
  });
  assert.deepEqual(calls.map(row=>row.arguments.operation),["browser_open","tabs"]);
  assert.match(events.at(-1).text,/prstudio_browser_device_unavailable.*Job originale opening/);
  assert.equal(session.browserNavigation.original.structuredContent.job_id,"opening");
  assert.ok(!session.blocked);
});

test("pending browser readback leaves WooCommerce lookup, proposals, change and status independent",async()=>{
  const url="https://trends.example.test/trends/";
  const device="3d7ab953-ec7e-43c0-9628-5eda09ab49c5";
  const lane="lane_"+"b".repeat(32);
  const title="Prodotto sintetico Alfa";
  const changed="Prodotto Alfa • confezione da 75 cl";
  const lookup="legacy.catalog-commerce.products-manage.list";
  const update="commerce.product.update";
  const productRead="commerce.product.read";
  const terminal={job_id:"opening",task_id:"opening-task",status:"execution_result_unverified",terminal:true,
    ok:false,effect:{executed:true},target:{tab_id:77,device_id:device,lane_handle:lane},
    error:{code:"execution_result_unverified",message:"Gateway verification failed."}};
  let readPolls=0,writes=0,storedTitle=title;
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:({name,arguments:args})=>{
    if (name==="prstudio_capability_describe") return success({
      id:args.capability,preferred_executor:"wordpress",browser_required:false,input_schema:{type:"object"},
    });
    if (args.operation==="browser_open") return {isError:true,structuredContent:terminal};
    if (args.operation==="tabs") {
      assert.deepEqual(args.args,{device_id:device,lane_handle:lane});
      return {structuredContent:{ok:true,status:"queued",terminal:false,job_id:"read-opening",poll_after_ms:1}};
    }
    if (name==="prstudio_job") {
      assert.equal(args.job_id,"read-opening");
      if (++readPolls===1) throw Error("Read receipt temporarily unavailable");
      return {structuredContent:{ok:true,status:"completed",terminal:true,job_id:"read-opening",
        target:{device_id:device},data:{tabs:[{tabId:77,url}]}}};
    }
    if (args.operation===lookup) return success({items:[{id:91,name:storedTitle}]});
    if (args.operation===update) {
      writes++;
      storedTitle=args.args.changes.name;
      return success({id:91,name:storedTitle});
    }
    if (args.operation===productRead) return success({id:91,name:storedTitle});
    assert.fail("Unexpected operation: "+args.operation);
  }});
  await mcp.discover();
  const config={model:"fixture-chat",effort:"low"};
  const session={}, history=[], events=[], approvals=[];
  const turn=async (content,phases,answer)=>{
    history.push({role:"user",content});
    return runMcpTurn({config,mcp,history,session,onEvent:event=>events.push(event),
      approve:async call=>{approvals.push(call.args.operation);return true;},
      requestModel:async()=>phases.length ? nativeOrCompatible(config,phases.shift()) : textResponse(config,answer),
    });
  };
  await turn("Apri Google Trends",[[command("browser_open",{url},false)]],"");
  assert.match(events.at(-1).text,/Verifica dell’effetto in corso.*read-opening/);
  assert.equal(session.browserNavigation.readback.result.structuredContent.job_id,"read-opening");
  await turn("Dobbiamo cambiare il titolo di "+title,[[describe(lookup)],
    [command(lookup,{search:title},true,"catalog_commerce","product",{operation_kind:"capability"})]],"Prodotto trovato.");
  assert.equal(events.at(-1).text,"Prodotto trovato.");
  await turn("Fammi 3 proposte",[],"Tre titoli proposti.");
  assert.equal(events.at(-1).text,"Tre titoli proposti.");
  await turn("Ok va bene la prima proposta",[[describe(update)],
    [command(update,{id:91,changes:{name:changed}},false,"commerce","product",{operation_kind:"capability"})]],"Titolo aggiornato.");
  assert.equal(events.at(-1).text,"Titolo aggiornato.");
  assert.equal(writes,1);
  assert.equal(storedTitle,changed);
  assert.equal(readPolls,1);
  await turn("Cambiato?",[[describe(productRead)],
    [command(productRead,{id:91},true,"commerce","product",{operation_kind:"capability"})]],"Sì, il titolo salvato è "+changed+".");
  assert.match(events.at(-1).text,/^Sì, il titolo salvato/);
  await turn("Verifica l’apertura già eseguita",[[command("verify",{tab_id:77})]],"Scheda già aperta e verificata.");
  assert.equal(events.at(-1).text,"Scheda già aperta e verificata.");
  assert.equal(session.browserNavigation,null);
  assert.equal(readPolls,2);
  assert.deepEqual(approvals,["browser_open",update]);
  assert.equal(calls.filter(row=>row.arguments.operation==="browser_open").length,1);
  assert.equal(calls.filter(row=>row.arguments.operation==="tabs").length,1);
  assert.equal(calls.some(row=>row.arguments.operation==="verify"),false);
});

test("a committed tab observed on the paired browser verifies the uncertain opening without a second job",async()=>{
  const url="https://trends.example.test/trends/";
  const device="3d7ab953-ec7e-43c0-9628-5eda09ab49c5";
  const lane="lane_"+"a".repeat(32);
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:()=>({isError:true,structuredContent:{
    ok:false,status:"execution_result_unverified",terminal:true,job_id:"original",task_id:"task-original",
    effect:{executed:true},target:{device_id:device,tab_id:77,lane_handle:lane},
  }})});
  await mcp.discover();
  const config={model:"fixture-browser",effort:"low"};
  const events=[];
  let round=0;
  await runMcpTurn({config,mcp,history:[{role:"user",content:"Apri Google Trends"}],
    onEvent:event=>events.push(event),approve:async()=>true,
    readLocalTab:async target=>{
      assert.deepEqual(target,{deviceId:device,tabId:77,taskId:"task-original",laneHandle:lane,expectedUrl:url});
      return {matched:true};
    },
    requestModel:async()=>nativeOrCompatible(config,[command("browser_open",{url},false)],round++!==0),
  });
  assert.equal(calls.length,1);
  assert.ok(events.some(event=>event.jobId==="original" && event.verification?.source==="local_browser"
    && event.verification.verified && !event.isError));
  assert.ok(events.some(event=>event.name==="browser_open" && event.verification?.observed_url===url));
  assert.equal(events.at(-1).text,"Fixture completa");
});

test("a verified opening redirect releases the original job and continues in the same tab",async()=>{
  const root="https://trends.google.com/";
  const redirected=root+"trends/";
  const query=redirected+"explore?q=Cler%C3%AC%2CFirriato%2CBianco%20frizzante%2CVino%20bianco";
  const device="3d7ab953-ec7e-43c0-9628-5eda09ab49c5",lane="lane_"+"a".repeat(32);
  const target={device_id:device,tab_id:77,lane_handle:lane};
  let checks=0;
  let url=redirected;
  const {mcp,calls}=fixtureGateway({
    endpoint:"https://gateway.example/rpsuite-gateway/index.php",
    serverInfo:{name:"RpSuite Standalone Gateway"},
    initialInstructions:"RpConnector orchestrates the paired browser through WordPress.",
    invoke:({name,arguments:args})=>{
    if (args.operation==="browser_open") return {isError:true,structuredContent:{
      ok:false,status:"execution_result_unverified",terminal:true,job_id:"opening",task_id:"opening-task",
      effect:{executed:true},target,data:{tabId:77,url:redirected},
    }};
    if (args.operation==="tabs") {
      assert.deepEqual(args.args,{device_id:device,lane_handle:lane});
      if (++checks===1) return {structuredContent:{ok:false,status:"technical_error",terminal:true,
        error:{code:"exact_executor_unavailable"},effect:{executed:false}}};
      return {structuredContent:{ok:true,status:"running",terminal:false,job_id:"",task_id:"tabs-task",
        poll_after_ms:1,next_action:{tool:"prstudio_job",arguments:{job_id:"tabs-task"}}}};
    }
    if (name==="prstudio_job") {
      assert.equal(args.job_id,"tabs-task");
      return {structuredContent:{ok:true,status:"completed",terminal:true,job_id:"",task_id:"tabs-task",
        target,data:{tabs:[{tabId:77,url}]}}};
    }
    assert.equal(args.args.device_id,device);
    assert.equal(args.args.lane_handle,lane);
    if (args.operation==="browser_navigate") {
      url=args.args.url;
      return {structuredContent:{ok:true,status:"completed",terminal:true,job_id:"comparison",target,data:{tabId:77,url}}};
    }
    assert.equal(args.operation,"browser_dom");
    return success({visible:"Related queries\nFirriato\n+45%"});
  }});
  await mcp.discover();
  assert.equal(mcp.browserMode,"wordpress");
  const config={provider:"openrouter",model:"openrouter/free",effort:"low"};
  const session={}, history=[], events=[], approvals=[];
  const turn=async (content,phases,answer)=>{
    history.push({role:"user",content});
    return runMcpTurn({config,mcp,history,session,onEvent:event=>events.push(event),
      approve:async call=>{approvals.push(call.args.operation);return true;},
      requestModel:async()=>phases.length ? nativeOrCompatible(config,phases.shift()) : textResponse(config,answer),
    });
  };
  await turn("Apri Google Trends e cerca quattro termini",[[command("browser_open",{url:root},false)]],"");
  assert.match(events.at(-1).text,/exact_executor_unavailable/);
  await turn("Continua",[
    [command("browser.navigate",{tab_id:77,url:query},false)],
    [command("browser_dom",{tab_id:77})],
  ],"Ho letto il confronto dei quattro termini.");
  assert.equal(session.browserNavigation,null);
  assert.equal(session.browserSearchPending,false);
  assert.deepEqual(approvals,["browser_open","browser_navigate"]);
  assert.deepEqual(calls.map(row=>row.arguments.operation ?? row.name),
    ["browser_open","tabs","tabs","prstudio_job","browser_navigate","tabs","prstudio_job","browser_dom"]);
  assert.match(events.at(-1).text,/Ho letto il confronto/);
});

for (const mismatch of ["none","device","lane","tab","url"]) {
  test("oversized tabs verifies just the owned tab and rejects "+mismatch+" mismatch",async()=>{
    const url="https://example.test/ricerca";
    const device="3d7ab953-ec7e-43c0-9628-5eda09ab49c5",lane="lane_"+"a".repeat(32);
    const target={device_id:device,tab_id:77,lane_handle:lane};
    const verificationTarget={...target};
    if (mismatch==="device") verificationTarget.device_id="other-device";
    if (mismatch==="lane") verificationTarget.lane_handle="lane_"+"b".repeat(32);
    const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:({arguments:args})=>{
      if (args.operation==="browser_open") return {isError:true,structuredContent:{
        ok:false,status:"execution_result_unverified",terminal:true,job_id:"opening",task_id:"opening-task",
        effect:{executed:true},target,data:{tabId:77,url},
      }};
      if (args.operation==="tabs") return {isError:true,structuredContent:{ok:false,status:"degraded",terminal:true,
        error:{code:"result_readback_limit_exceeded"}}};
      assert.equal(args.operation,"browser_verify_url");
      assert.deepEqual(args.args,{device_id:device,lane_handle:lane,tab_id:77,url});
      assert.equal(args.read_only,true);
      return {structuredContent:{ok:true,status:"completed",terminal:true,target:verificationTarget,
        data:{tabId:mismatch==="tab" ? 78 : 77,url:mismatch==="url" ? url+"/other" : url,matched:true}}};
    }});
    await mcp.discover();
    const config={provider:"openrouter",model:"openrouter/free",effort:"low"};
    const session={},events=[];
    let rounds=0;
    await runMcpTurn({config,mcp,session,history:[{role:"user",content:"Apri la pagina"}],
      approve:async()=>true,onEvent:event=>events.push(event),
      requestModel:async()=>nativeOrCompatible(config,[command("browser_open",{url},false)],rounds++!==0)});
    assert.deepEqual(calls.map(row=>row.arguments.operation),["browser_open","tabs","browser_verify_url"]);
    assert.equal(events.find(event=>event.name==="browser_open" && event.verification)?.verification.verified,mismatch==="none");
    assert.equal(Boolean(session.verifiedBrowserTarget),mismatch==="none");
  });
}

test("resuming with a different provider retains the original write and removes model-specific reasoning",async()=>{
  const url="https://example.test/continuity";
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:({arguments:args})=>
    success(args.operation==="browser_open" ? {tabId:77,url} :
      args.operation==="tabs" ? {tabs:[{tabId:77,url}]} : {visible:"page"})
  });
  await mcp.discover();
  const first={provider:"openrouter",model:"first:free",effort:"low"};
  const second={provider:"nvidia",model:"second",effort:"low"};
  const original=command("browser_open",{url},false);
  const user={role:"user",content:"Apri la pagina e controlla il contenuto"};
  const history=[user],session={},approvals=[];
  let round=0;
  const approve=async call=>{approvals.push(call.args.operation);return true;};
  await assert.rejects(runMcpTurn({config:first,mcp,history,session,approve,
    requestModel:async()=>{
      if (round++) throw new ProviderHttpError(429,{label:"OpenRouter"});
      const reply=nativeOrCompatible(first,[original]);
      reply.choices[0].message.reasoning_content="OLD_PROVIDER_REASONING";
      reply.choices[0].message.reasoning_details=[{text:"OLD_PROVIDER_REASONING"}];
      return reply;
    }}),error=>error.status===429);
  const portable=portableMcpHistory(history);
  assert.equal(portable[0],user);
  assert.ok(history.some(row=>row.reasoningDetails?.[0]?.text==="OLD_PROVIDER_REASONING"));

  round=0;
  await runMcpTurn({config:second,mcp,history:portable,session,approve,resume:true,
    requestModel:async body=>{
      assert.doesNotMatch(JSON.stringify(body),/OLD_PROVIDER_REASONING/);
      if (round===0) {
        round++;
        assert.ok(body.messages.every(row=>row.role!=="tool" && !row.tool_calls));
        assert.match(JSON.stringify(body.messages),/rpconnector.*result/);
        return nativeOrCompatible(second,[original]);
      }
      if (round===1) {
        round++;
        assert.match(JSON.stringify(body),/panel_mutation_already_submitted/);
        return nativeOrCompatible(second,[command("browser_dom",{tab_id:77})]);
      }
      return textResponse(second,"Contenuto letto sulla scheda originale.");
    }});
  assert.deepEqual(approvals,["browser_open"]);
  assert.deepEqual(calls.map(row=>row.arguments.operation),["browser_open","tabs","browser_dom"]);
});

test("checking an original browser job runs through MCP alone and never repeats the opening",async()=>{
  const url="https://example.test/readback";
  const target={device_id:"browser-original",tab_id:77};
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:({name,arguments:args})=>{
    if (name==="prstudio_job") {
      assert.equal(args.job_id,"original");
      return {structuredContent:{ok:false,status:"execution_result_unverified",terminal:true,job_id:"original",target,
        effect:{executed:true},data:{tabId:77,url}}};
    }
    assert.equal(args.operation,"tabs");
    assert.equal(args.read_only,true);
    assert.equal(args.args.device_id,target.device_id);
    return success({tabs:[{tabId:77,url}]});
  }});
  await mcp.discover();
  const session={browserNavigation:{operation:"browser_open",tool:"prstudio_command",
    args:{args:{url}},original:{structuredContent:{ok:true,status:"running",terminal:false,job_id:"original",poll_after_ms:1}}}};
  const events=[];
  await verifyPendingMcpWork({mcp,session,onEvent:event=>events.push(event)});
  assert.equal(session.browserNavigation,null);
  assert.deepEqual(calls.map(row=>row.arguments.operation ?? row.name),["prstudio_job","tabs"]);
  assert.ok(events.some(event=>event.verification?.verified===true));
});

test("a provider 429 keeps the verified tab available for the unfinished browser search",async()=>{
  const url="https://example.test/ricerca";
  const device="3d7ab953-ec7e-43c0-9628-5eda09ab49c5",lane="lane_"+"a".repeat(32);
  const target={device_id:device,tab_id:77,lane_handle:lane};
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:({arguments:args})=>{
    if (args.operation==="browser_open") return {structuredContent:{ok:true,status:"completed",terminal:true,
      job_id:"opening",target,data:{tabId:77,url}}};
    if (args.operation==="tabs") return {structuredContent:{ok:true,status:"completed",terminal:true,
      target,data:{tabs:[{tabId:77,url}]}}};
    assert.equal(args.operation,"browser_dom");
    assert.equal(args.args.device_id,device);
    assert.equal(args.args.lane_handle,lane);
    return success({visible:"Risultati della ricerca"});
  }});
  await mcp.discover();
  const config={provider:"openrouter",model:"openrouter/free",effort:"low"};
  const session={},events=[],history=[{role:"user",content:"Apri il sito e cerca quattro articoli"}];
  let rounds=0;
  await assert.rejects(runMcpTurn({config,mcp,session,history,approve:async()=>true,onEvent:event=>events.push(event),
    requestModel:async()=>{
      if (!rounds++) return nativeOrCompatible(config,[command("browser_open",{url},false)]);
      throw new ProviderHttpError(429,{label:"OpenRouter"});
    },
  }),error=>error.status===429);
  assert.equal(session.browserSearchPending,true);
  assert.ok(events.some(event=>event.kind==="progress" &&
    event.text==="Scheda verificata all’indirizzo "+url+". Il modello non ha completato le azioni successive in questo turno."));
  history.push({role:"user",content:"Continua"});
  rounds=0;
  await runMcpTurn({config,mcp,session,history,onEvent:event=>events.push(event),
    requestModel:async body=>{
      assert.match(systemFrom(config,body),/Dati della verifica della scheda originale/);
      return rounds++ ? textResponse(config,"Ho letto i risultati.") :
        nativeOrCompatible(config,[command("browser_dom",{tab_id:77})]);
    },
  });
  assert.equal(session.browserSearchPending,false);
  assert.deepEqual(calls.map(row=>row.arguments.operation),["browser_open","tabs","browser_dom"]);
  assert.match(events.at(-1).text,/Ho letto i risultati/);
});

test("a keyword suggestion does not substitute for an explicit browser search",async()=>{
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:()=>success({})});
  await mcp.discover();
  const config={provider:"openrouter",model:"openrouter/free",effort:"low"};
  const messages=[];
  let requests=0;
  await runMcpTurn({config,mcp,history:[{role:"user",content:"Ora cerca su Google Trends 4 parole chiave pertinenti"}],
    onEvent:event=>messages.push(event),
    requestModel:async body=>{
      if (requests++) assert.match(systemFrom(config,body),/Completa la ricerca richiesta/);
      return textResponse(config,"Ecco quattro idee. Vuoi che faccia la ricerca?");
    }});
  assert.equal(requests,2);
  assert.equal(calls.length,0);
  assert.match(messages.at(-1).text,/Nessun risultato è stato letto/);
});

test("a terminal generic job no longer prevents subsequent read and skill turns",async()=>{
  const {mcp,calls}=fixtureGateway({invoke:({name})=>name==="prstudio_job" ?
    {structuredContent:{ok:true,status:"completed",job_id:"original",terminal:true}} : success({healthy:true})});
  await mcp.discover();
  const seen=[];
  const session={blocked:"Originale in corso",pending:{tool:"prstudio_command",args:{operation:"editorial.update"},
    first:{structuredContent:{ok:true,status:"waiting",job_id:"original",terminal:false,poll_after_ms:1,
      next_action:{tool:"prstudio_job_get",arguments:{job_id:"original"}}}}}};
  const cfg={model:"fixture"};
  const params={config:cfg,mcp,history:[{role:"user",content:"Riprendi"}],session,onEvent:event=>seen.push(event),
    requestModel:async()=>assert.fail("the existing job must be read first")};
  await runMcpTurn(params);
  assert.equal(session.pending,null);
  assert.match(session.blocked,/original.*terminale/);
  let round=0;
  await runMcpTurn({...params,history:[{role:"user",content:"Verifica salute e leggi una skill"}],
    requestModel:async()=>nativeOrCompatible(cfg,[{name:"prstudio_health",args:{}},callsForSkills[0]],round++!==0)});
  assert.deepEqual(calls.map(row=>row.name),["prstudio_job","prstudio_health"]);
  assert.ok(seen.some(row=>row.jobId==="original" && row.terminal));
});

test("natural conversation is not presented as an attempted MCP operation",async()=>{
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint});
  await mcp.discover();
  const cfg={model:"fixture"};
  const events=[];
  await runMcpTurn({config:cfg,mcp,history:[{role:"user",content:"Ciao"}],onEvent:event=>events.push(event),
    requestModel:async()=>textResponse(cfg,"Ciao! Come posso aiutarti?")});
  assert.deepEqual(calls,[]);
  assert.deepEqual(events,[{kind:"assistant",text:"Ciao! Come posso aiutarti?"}]);
});


test("workflow description retains the full phase plan and execution uses the typed command",async()=>{
  const workflow="fixture.workflow";
  const phases=[{id:"fixture",guidance:"Verifica effetti e permessi. ".repeat(3100)}];
  const {mcp,calls}=fixtureGateway({invoke:({name})=>name==="prstudio_workflow" ?
    success({id:workflow,phases}) : success({verified:true})});
  await mcp.discover();
  const cfg={model:"fixture-chat"};
  const approvals=[];
  let round=0;
  await runMcpTurn({config:cfg,mcp,history:[{role:"user",content:"Avvia il workflow di prova"}],
    approve:async call=>{approvals.push(call);return true;},
    requestModel:async body=>{
      if (round++===0) return nativeOrCompatible(cfg,[{name:"prstudio_workflow",args:{action:"describe",workflow_id:workflow}}]);
      if (round===2) {
        const previous=JSON.parse(body.messages.find(row=>row.role==="tool").content);
        assert.deepEqual(previous.structuredContent.data.phases,phases);
        return nativeOrCompatible(cfg,[command(workflow,{},false,"operations","workflow",{operation_kind:"workflow"})]);
      }
      return textResponse(cfg,"Workflow verificato.");
    },
  });
  assert.equal(approvals.length,1);
  assert.deepEqual(calls.map(row=>row.name),["prstudio_workflow","prstudio_command"]);
  assert.equal(calls[1].arguments.operation_kind,"workflow");
});

test("JSON compatibility repairs mixed text without executing its quoted proposal",async()=>{
  const {mcp,calls}=fixtureGateway();
  await mcp.discover();
  const cfg={model:"fixture",toolMode:"text"};
  const desired=JSON.stringify({rpconnector:"call",name:"prstudio_health",arguments:{}});
  const fence=String.fromCharCode(96).repeat(3);
  let round=0;
  await runMcpTurn({config:cfg,mcp,history:[{role:"user",content:"Verifica lo stato"}],
    requestModel:async body=>{
      switch(round++){
        case 0:
          return textResponse(cfg,"Propongo questa lettura.\n"+fence+"json\n"+desired+"\n"+fence);
        case 1:
          assert.deepEqual(calls,[]);
          assert.match(systemFrom(cfg,body),/Ripeti solo il singolo oggetto JSON completo/);
          return textResponse(cfg,desired);
        default:
          assert.doesNotMatch(systemFrom(cfg,body),/La risposta precedente/);
          return textResponse(cfg,"Stato verificato.");
      }
    },
  });
  assert.equal(round,3);
  assert.deepEqual(calls,[{name:"prstudio_health",arguments:{}}]);
});

test("an empty model reply reports the known stop reason without sending another tool",async()=>{
  const {mcp,calls}=fixtureGateway();
  await mcp.discover();
  await assert.rejects(runMcpTurn({config:{model:"fixture"},mcp,history:[{role:"user",content:"fixture"}],
    requestModel:async()=>({choices:[{finish_reason:"length",message:{content:null}}]})}),
    /Il modello non ha restituito testo o chiamate MCP utilizzabili \(length\)/);
  assert.deepEqual(calls,[]);
});

test("objective-only commands are corrected before approval or gateway execution",async()=>{
  for (const provider of ["nvidia","anthropic","openrouter","compatible"]) {
    const config={provider,native:provider==="anthropic",model:"fixture",key:"",toolMode:"native"};
    const {mcp,calls}=fixtureGateway({initialInstructions:"Use browser.devices and browser_tabs."});
    await mcp.discover();
    let rounds=0,approvals=0;
    const history=[{role:"user",content:"Elenca i dispositivi"}];
    await runMcpTurn({config,mcp,history,approve:async()=>{approvals++;return true;},
      requestModel:async request=>{
        rounds++;
        if(rounds===1) return nativeOrCompatible(config,[{name:"prstudio_command",args:{objective:"Elenca i dispositivi"}}]);
        if(rounds===2) {
          assert.equal(calls.length,0);
          assert.equal(approvals,0);
          assert.match(JSON.stringify(request.messages.at(-1)),/command_route_required/);
          return nativeOrCompatible(config,[{name:"prstudio_command",args:{operation:"browser.devices",read_only:true,args:{}}}]);
        }
        return nativeOrCompatible(config,[],true);
      }
    });
    assert.equal(rounds,3);
    assert.equal(approvals,0);
    assert.equal(calls.length,1);
    assert.equal(calls[0].arguments.operation,"browser.devices");
  }
});

test("JSON compatibility handles a complete serialized tool template and rejects mixed or inconsistent proposals",async()=>{
  const cfg={model:"fixture",toolMode:"text"};
  const tag=(name,args,declared=name)=>
    "<|message_model|>"+name+"<|content_invoke_tool_json|>"+JSON.stringify({name:declared,args})+"<|end_message|>";
  for(const first of [
    tag("prstudio_command",{operation:"browser.devices",read_only:true}),
    "Esempio: "+tag("prstudio_command",{operation:"browser.devices",read_only:true}),
    tag("prstudio_health",{},"prstudio_command"),
  ]) {
    const {mcp,calls}=fixtureGateway({initialInstructions:"Use browser.devices and browser_tabs."});
    await mcp.discover();
    let rounds=0,approvals=0;
    await runMcpTurn({config:cfg,mcp,history:[{role:"user",content:"Elenca i dispositivi"}],
      approve:async()=>{approvals++;return true;},requestModel:async body=>{
        if(rounds++===0) return textResponse(cfg,first);
        if(calls.length===0) {
          assert.match(systemFrom(cfg,body),/Ripeti solo il singolo oggetto JSON completo/);
          return textResponse(cfg,JSON.stringify({rpconnector:"call",name:"prstudio_command",
            arguments:{operation:"browser.devices",read_only:true}}));
        }
        return textResponse(cfg,"Dispositivi verificati.");
      }
    });
    assert.equal(calls.length,1);
    assert.equal(calls[0].name,"prstudio_command");
    assert.equal(calls[0].arguments.operation,"browser.devices");
    assert.equal(approvals,0);
    assert.equal(rounds,first.startsWith("<|message_model|>prstudio_command") ? 2 : 3);
  }
});

test("a model can list and read advertised resources on the original authenticated MCP connection",async()=>{
  const uri="rpsuite://resident-evidence/"+"0".repeat(32);
  const token="test-mcp-resource-token";
  const config={model:"fixture",toolMode:"native"};
  const called=[];
  const endpoint="https://gateway.example/index.php";
  const mcp=new PanelMCP(endpoint,token,async(url,request)=>{
    assert.equal(url,endpoint);
    assert.equal(request.headers.Authorization,"Bearer "+token);
    const {id,method,params}=JSON.parse(request.body);
    called.push({method,params});
    const result=method==="initialize" ? {protocolVersion:"2025-06-18",instructions:"Use gateway resources",capabilities:{resources:{}}} :
      method==="tools/list" ? {tools:[tools[0]]} :
      method==="resources/list" ? {resources:[{uri,name:"Browser evidence"}]} :
      {contents:[{uri,mimeType:"image/png",blob:"iVBORw0KGgo="},{uri,mimeType:"text/plain",text:token}]};
    return Response.json({jsonrpc:"2.0",id,result});
  });
  await mcp.discover();
  let round=0;
  await runMcpTurn({config,mcp,history:[{role:"user",content:"Leggi la prova browser"}],requestModel:async request=>{
    assert.ok(!JSON.stringify(request).includes(token));
    assert.deepEqual(request.tools.slice(-2).map(row=>row.function.name),["rpconnector_resources_list","rpconnector_resource_read"]);
    switch(round++){
      case 0:
        return nativeOrCompatible(config,[{name:"rpconnector_resources_list",args:{}}]);
      case 1:
        assert.equal(JSON.parse(request.messages.at(-1).content).resources[0].uri,uri);
        return nativeOrCompatible(config,[{name:"rpconnector_resource_read",args:{uri:"https://other.example/evidence"}}]);
      case 2:
        assert.match(request.messages.at(-1).content,/invalid_arguments/);
        return nativeOrCompatible(config,[{name:"rpconnector_resource_read",args:{uri}}]);
      default:
        assert.match(request.messages.at(-1).content[1].image_url.url,/^data:image\/png;base64,/);
        return nativeOrCompatible(config,[],true);
    }
  }});
  assert.deepEqual(called.slice(2),[{method:"resources/list",params:{}},{method:"resources/read",params:{uri}}]);
});

test("an empty stop after a successful discovery gets one model repair without replaying the tool",async()=>{
  for (const toolMode of ["native","text","auto"]) {
    const {mcp,calls}=fixtureGateway({initialInstructions:"Use browser.devices and browser_tabs."});
    await mcp.discover();
    const config={model:"fixture",toolMode};
    const discovery={name:"prstudio_command",args:{operation:"browser.devices",read_only:true}};
    const health={name:"prstudio_health",args:{}};
    const proposal=(call,text)=>text ? textResponse(config,JSON.stringify({rpconnector:"call",name:call.name,arguments:call.args})) :
      nativeOrCompatible(config,[call]);
    let round=0;
    await runMcpTurn({config,mcp,history:[{role:"user",content:"Verifica dispositivo e gateway"}],
      requestModel:async request=>{
        if(round++===0) return proposal(discovery,toolMode==="text");
        if(round===2) return {choices:[{finish_reason:"stop",message:{content:null}}]};
        if(round===3){
          assert.match(systemFrom(config,request),/Continua dai risultati già ricevuti/);
          assert.equal(calls.length,1);
          return proposal(health,!request.tools);
        }
        return textResponse(config,"Verifica terminata.");
      }
    });
    assert.equal(round,4);
    assert.deepEqual(calls.map(call=>call.name),["prstudio_command","prstudio_health"]);
  }
});

test("image rejection preserves verified browser evidence and continues without replay",async()=>{
  for (const native of [true,false]) {
    const config={model:"text-fixture",native,toolMode:"auto"};
    const png="iVBORw0KGgo=";
    const {mcp,calls}=fixtureGateway({invoke:()=>({
      structuredContent:{ok:true,status:"completed",terminal:true,image_delivery:{available:true}},
      content:[{type:"image",mimeType:"image/png",data:png}],
    })});
    await mcp.discover();
    const seen=[];
    const history=[{role:"user",content:"Acquisisci lo screenshot"}];
    const session={};
    let responses=0;
    await runMcpTurn({config,mcp,history,session,onEvent:event=>seen.push(event),requestModel:async request=>{
      switch(responses++){
        case 0:
          return nativeOrCompatible(config,[{name:"prstudio_command",args:{operation:"browser_screenshot",read_only:true,args:{tab_id:7}}}]);
        case 1:
          assert.match(JSON.stringify(request.messages),new RegExp(png));
          throw new ProviderHttpError(400);
        default:
          assert.doesNotMatch(JSON.stringify(request.messages),new RegExp(png));
          assert.match(JSON.stringify(request.messages),/image_delivery/);
          return nativeOrCompatible(config,[],true);
      }
    }});
    assert.equal(responses,3);
    assert.equal(calls.length,1);
    assert.equal(session.noImageInputs,true);
    assert.deepEqual(seen.find(event=>event.name==="browser_screenshot" && event.kind==="result").images,
      [{type:"image",mimeType:"image/png",data:png}]);
    assert.equal(seen.filter(event=>event.kind==="image_mode").length,1);
  }
});

test("resident dot-style operation feedback uses observed catalog and waits for the exact model proposal",async()=>{
  const {mcp,calls}=fixtureGateway({
    initialInstructions:"Use browser.devices and browser_tabs.",
    invoke:({arguments:args})=>({structuredContent:{
      ok:true,terminal:true,status:"completed",...(args.operation==="browser.devices"
        ? {browser_operations:["browser_dom","browser.studio.inspect_element"]} : {})
    }}),
  });
  await mcp.discover();
  const config={model:"fixture",toolMode:"native"};
  const approvals=[];
  const requested={selector:"#output"};
  let rounds=0;
  await runMcpTurn({config,mcp,history:[{role:"user",content:"Leggi il DOM del collaudo"}],
    approve:async call=>{approvals.push(call);return true;},requestModel:async request=>{
      switch(rounds++){
        case 0:
          return nativeOrCompatible(config,[command("browser.devices",{},true,"browser","browser")]);
        case 1:
          return nativeOrCompatible(config,[command("browser.dom",requested,false,"browser","browser")]);
        case 2:
          assert.equal(approvals.length,0);
          assert.equal(calls.length,1);
          assert.match(request.messages.at(-1).content,/browser_operation_id_mismatch.*browser_dom/);
          return nativeOrCompatible(config,[command("browser_dom",requested,true,"browser","browser")]);
        case 3:
          return nativeOrCompatible(config,[command("browser.studio.inspect_element",{},true,"browser","browser")]);
        default:
          return nativeOrCompatible(config,[],true);
      }
    },
  });
  assert.equal(approvals.length,0);
  assert.deepEqual(calls.map(call=>call.arguments.operation),["browser.devices","browser_dom","browser.studio.inspect_element"]);
});

test("resident browser opening binds a fresh single executor before approval and rejects ambiguity",async()=>{
  const primary="3d7ab953-ec7e-43c0-9628-5eda09ab49c5";
  const secondary="3d7ab953-ec7e-43c0-9628-5eda09ab49c6";
  const url="https://example.com/fixture";
  const config={provider:"nvidia",model:"fixture",effort:"low"};
  const online=device_id=>({device_id,online:true});
  for (const [devices,expected] of [
    [[online(primary),{device_id:secondary,online:false}],primary],
    [[online(primary),online(secondary)],null],
    [[],null],
  ]) {
    const {mcp,calls}=fixtureGateway({
      endpoint:"https://gateway.example/rpsuite-gateway/index.php",
      serverInfo:{name:"RpSuite Standalone Gateway"},
      initialInstructions:"Use browser.devices for discovery and browser_tabs to check the selected device.",
      invoke:({arguments:args})=>{
        if(args.operation==="browser.devices")return {structuredContent:{
          ok:true,status:"completed",terminal:true,devices,browser_operations:["browser_open"]}};
        assert.equal(args.operation,"browser_open");
        assert.equal(args.args.device_id,primary);
        assert.equal(args.args.url,url);
        return {structuredContent:{ok:false,status:"rejected",terminal:true,executed:false,error:{code:"fixture_no_write"}}};
      }
    });
    await mcp.discover();
    assert.equal(mcp.browserMode,"resident");
    const history=[{role:"user",content:"Apri "+url}];
    const events=[];
    const approvals=[];
    let inference=0;
    await runMcpTurn({config,mcp,history,onEvent:event=>events.push(event),
      approve:async call=>{approvals.push(call.args.args.device_id);return true;},
      requestModel:async()=>inference++===0 ? nativeOrCompatible(config,[command("browser_open",{url},false)]) :
        nativeOrCompatible(config,[],true),
    });
    assert.deepEqual(calls.map(call=>call.arguments.operation),expected ? ["browser.devices","browser_open"] : ["browser.devices"]);
    assert.deepEqual(approvals,expected ? [expected] : []);
    if (!expected) assert.ok(events.some(event=>event.kind==="assistant" && /esecutor/.test(event.text)));
  }
});

test("resident DOM verification is read-only even when the model omits the flag",async()=>{
  for (const flag of [false,undefined]) {
    const {mcp,calls}=fixtureGateway({
      endpoint:"https://gateway.example/rpsuite-gateway/index.php",
      serverInfo:{name:"RpSuite Standalone Gateway"},
      initialInstructions:"Use browser.devices for discovery and browser_tabs to check the selected device.",
      invoke:({arguments:args})=>{
        assert.equal(args.operation,"browser_dom");
        assert.equal(args.read_only,true);
        return success({visible:"prova QA 58213"});
      },
    });
    await mcp.discover();
    const config={provider:"nvidia",model:"fixture",effort:"low"};
    let count=0;
    await runMcpTurn({config,mcp,history:[{role:"user",content:"Verifica il testo"}],
      approve:async()=>assert.fail("A DOM read must not prompt for write approval"),
      requestModel:async()=>count++===0 ? nativeOrCompatible(config,[
        command("browser_dom",{tab_id:77,selector:"#qa-output"},flag ?? false),
      ].map(call=>{
        if (flag===undefined) delete call.args.read_only;
        return call;
      })) : nativeOrCompatible(config,[],true),
    });
    assert.equal(calls.length,1);
  }
});

test("a later denied operation preserves earlier click evidence even after another successful read",async()=>{
  const job="browser_0d136ce2-81a5-4a75-8d8a-caad2d670079";
  const {mcp,calls}=fixtureGateway({
    endpoint:"https://gateway.example/rpsuite-gateway/index.php",
    serverInfo:{name:"RpSuite Standalone Gateway"},
    initialInstructions:"Use browser.devices for discovery and browser_tabs to check the selected device.",
    invoke:({arguments:args})=>{
      if(args.operation==="browser_click") return {structuredContent:{
        ok:true,status:"completed",terminal:true,job_id:job,result:{application_effect_verified:true},
      }};
      assert.equal(args.operation,"browser_dom");
      return success({visible:"prova QA 58213"});
    },
  });
  await mcp.discover();
  const config={provider:"nvidia",model:"fixture",effort:"low"};
  const phases=[
    [command("browser_click",{tab_id:77,selector:"#qa-apply"},false)],
    [command("browser_observation_bundle",{tab_id:77},false)],
    [command("browser_dom",{tab_id:77,selector:"#qa-output"},false)],
  ];
  const events=[];
  await runMcpTurn({config,mcp,history:[{role:"user",content:"Premi e verifica il risultato"}],
    approve:async call=>call.args.operation==="browser_click",
    requestModel:async()=>phases.length ? nativeOrCompatible(config,phases.shift()) : nativeOrCompatible(config,[],true),
    onEvent:event=>events.push(event),
  });
  assert.deepEqual(calls.map(call=>call.arguments.operation),["browser_click","browser_dom"]);
  const final=events.at(-1);
  assert.equal(final.kind,"assistant");
  assert.equal(final.partial,true);
  assert.ok(final.text.includes("browser_click · job "+job+" · effetto verificato"));
  assert.match(final.text,/browser_observation_bundle · conferma non concessa/);
});

test("WordPress anchors tab inventory and resumes an unfinished opening on the same live readback job",async()=>{
  const device="3d7ab953-ec7e-43c0-9628-5eda09ab49c5",lane="lane_"+"a".repeat(32);
  const target={device_id:device,tab_id:77,lane_handle:lane};
  const url="https://trends.google.com/trends/";
  const readId="57341c89-7b51-4d2a-a251-93c832ff3665";
  let complete=false;
  const {mcp,calls}=fixtureGateway({
    endpoint:"https://gateway.example/rpsuite-gateway/index.php",
    serverInfo:{name:"RpSuite Standalone Gateway"},
    initialInstructions:"RpConnector orchestrates the paired browser through WordPress.",
    invoke:({name,arguments:args})=>{
      if (name==="prstudio_job") {
        assert.equal(args.job_id,readId);
        return {structuredContent:{
          ok:true,status:"completed",terminal:true,task_id:complete ? readId : "wrong_job",
          target,data:{tabId:77,matched:true,url},
        }};
      }
      assert.equal(args.args.device_id,device);
      if (args.operation==="tabs") return success({tabs:[]});
      if (args.operation==="browser_open") return {isError:true,structuredContent:{
        ok:false,status:"execution_result_unverified",terminal:true,job_id:"opening_job",
        task_id:"opening_task",effect:{executed:true},target,data:{tabId:77,url},
      }};
      assert.equal(args.operation,"browser_verify_url");
      assert.deepEqual(args.args,{device_id:device,lane_handle:lane,tab_id:77,url});
      assert.equal(args.read_only,true);
      return {structuredContent:{ok:true,status:"running",terminal:false,task_id:readId,poll_after_ms:1}};
    },
  });
  await mcp.discover();
  assert.equal(mcp.browserMode,"wordpress");
  const config={provider:"nvidia",model:"fixture",effort:"low"};
  const session={},events=[],history=[{role:"user",content:"Apri una tab e vai su Google Trends"}];
  const phases=[[command("tabs",{})],[command("browser_open",{url},false)]];
  const base={config,mcp,session,history,pairedBrowserDevice:device,
    onEvent:event=>events.push(event),approve:async()=>true,
    readLocalTab:async target=>{assert.equal(target.reveal,true);return {matched:false};},
  };
  await runMcpTurn({...base,requestModel:async()=>nativeOrCompatible(config,phases.shift())});
  assert.match(events.at(-1).text,/Verifica dell’effetto in corso/);
  assert.match(events.at(-1).text,new RegExp(readId));
  history.push({role:"user",content:"Apri la tab"});
  complete=true;
  await runMcpTurn({...base,requestModel:async()=>assert.fail("Recover the bound original without asking the model")});
  assert.deepEqual(calls.map(call=>call.arguments.operation??call.name),
    ["tabs","browser_open","browser_verify_url","prstudio_job","prstudio_job"]);
  assert.match(events.at(-1).text,/Visibilit|visibilità/);
  assert.match(events.at(-1).text,/non è confermata/);
  assert.equal(session.browserNavigation,null);
});

test("tab inventory alone cannot support a model claim of an opening",async()=>{
  const url="https://trends.google.com/trends/";
  const device="3d7ab953-ec7e-43c0-9628-5eda09ab49c5";
  const {mcp,calls}=fixtureGateway({
    endpoint:"https://gateway.example/rpsuite-gateway/index.php",
    serverInfo:{name:"RpSuite Standalone Gateway"},
    initialInstructions:"RpConnector orchestrates the paired browser through WordPress.",
    invoke:()=>success({tabs:[{tabId:77,url}]}),
  });
  await mcp.discover();
  const config={provider:"nvidia",model:"fixture",effort:"low"};
  const events=[];
  let count=0;
  await runMcpTurn({config,mcp,history:[{role:"user",content:"Apri una tab e vai su Google Trends"}],
    pairedBrowserDevice:device,onEvent:event=>events.push(event),
    requestModel:async()=>count++===0 ? nativeOrCompatible(config,[command("tabs",{})]) :
      textResponse(config,"La tab è aperta, attiva e verificata."),
  });
  assert.equal(calls.length,1);
  assert.equal(calls[0].arguments.args.device_id,device);
  assert.match(events.at(-1).text,/^Apertura non verificata/);
});

test("Trends research replaces only a lost observation and requires results from the new comparison",async()=>{
  const device="3d7ab953-ec7e-43c0-9628-5eda09ab49c5",lane="lane_"+"a".repeat(32);
  const oldUrl="https://trends.google.com/trends/";
  const newUrl="https://trends.google.com/trends/explore?geo=IT&q=mele,pere";
  const original={isError:true,structuredContent:{ok:false,status:"execution_result_unverified",terminal:true,
    job_id:"old_opening",task_id:"old_opening_task",effect:{executed:true},
    target:{device_id:device,tab_id:77,lane_handle:lane},data:{tabId:77,url:oldUrl}}};
  const session={browserNavigation:{operation:"browser_open",tool:"prstudio_command",args:{args:{url:oldUrl}},
    original,reveal:true,readback:{exactTab:true,result:{structuredContent:{ok:true,status:"running",terminal:false,
      task_id:"old_read",poll_after_ms:1}}}}};
  let comparisonReady=false;
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:({name,arguments:args})=>{
    if (name==="prstudio_job") {
      assert.equal(args.job_id,"old_read");
      return {isError:true,structuredContent:{ok:false,status:"rejected",terminal:true,error:{code:"job_not_found"}}};
    }
    assert.equal(args.args.device_id,device);
    if (args.operation==="browser_open") {
      assert.equal(args.args.url,newUrl);
      return {structuredContent:{ok:true,status:"completed",terminal:true,job_id:"new_opening",
        target:{device_id:device,tab_id:78,lane_handle:lane},data:{tabId:78,url:newUrl}}};
    }
    assert.equal(args.read_only,true);
    if (args.operation==="browser_verify_url") {
      assert.equal(args.args.lane_handle,lane);
      if (args.args.tab_id===77) return {isError:true,structuredContent:{ok:false,status:"failed",terminal:true,
        error:{code:"TAB_NOT_CONTROLLED"}}};
      return success({tabId:78,matched:true,url:newUrl});
    }
    if (args.operation==="tabs") return success({tabs:[{tabId:78,url:newUrl}]});
    assert.equal(args.operation,"browser_dom");
    assert.equal(args.args.tab_id,78);
    assert.equal(args.args.lane_handle,lane);
    return success({url:newUrl,text:comparisonReady ? "Related queries\nmele verdi\n+95%" : "Compare · Related queries"});
  }});
  await mcp.discover();
  const config={provider:"nvidia",model:"fixture",effort:"low"};
  const events=[],history=[{role:"user",content:"No devi andare su Google Trends e cercare le migliori parole chiave per questo prodotto"}];
  let approvals=0;
  const base={config,mcp,session,history,pairedBrowserDevice:device,
    onEvent:event=>events.push(event),approve:async()=>{approvals++;return true;}};
  const requests=[
    [command("browser_open",{url:oldUrl},false)],
    [command("browser_open",{url:"https://example.test/other"},false)],
    [command("browser_open",{url:newUrl},false)],
    [command("browser_dom",{tab_id:78})],
  ];
  await runMcpTurn({...base,requestModel:async body=>{
    assert.match(systemFrom(config,body),/dati da Google Trends/);
    const next=requests.shift();
    return next ? nativeOrCompatible(config,next) : textResponse(config,"Ho letto i risultati.");
  }});
  assert.equal(approvals,1);
  assert.equal(session.browserNavigation,null);
  assert.equal(session.supersededBrowserOpenings[0].original,original);
  assert.equal(session.browserSearchPending,true);
  assert.match(events.at(-1).text,/Nessun risultato è stato letto/);
  const operations=calls.map(row=>row.arguments.operation ?? row.name);
  assert.deepEqual(operations.slice(0,3),["prstudio_job","browser_verify_url","browser_open"]);
  assert.equal(operations.filter(name=>name==="browser_open").length,1);

  history.push({role:"user",content:"Fatto?"});
  await runMcpTurn({...base,requestModel:async()=>assert.fail("Status needs no model")});
  assert.match(events.at(-1).text,/ricerca su Google Trends è ancora incompleta/);
  assert.equal(calls.length,operations.length);

  history.push({role:"user",content:"Risolvi e procedi"});
  comparisonReady=true;
  const followup=[
    [command("browser_dom",{tab_id:77})],
    [command("browser_dom",{tab_id:78})],
  ];
  await runMcpTurn({...base,requestModel:async()=>followup.length ? nativeOrCompatible(config,followup.shift()) :
    textResponse(config,"Le query correlate includono mele verdi.")});
  assert.equal(session.browserSearchPending,false);
  assert.equal(approvals,1);
  assert.deepEqual(calls.slice(operations.length).map(row=>row.arguments.operation),["browser_dom"]);
  assert.match(events.at(-1).text,/query correlate includono mele verdi/);
});

test("WordPress observation and wait are read-only and an observed Trends 429 keeps research incomplete",async()=>{
  const url="https://trends.google.com/trends/explore?geo=IT&q=mele,pere";
  const {mcp,calls}=fixtureGateway({endpoint:wordpressEndpoint,invoke:({arguments:args})=>{
    assert.equal(args.read_only,true);
    if (args.operation==="browser_wait") return success({ready:true});
    assert.equal(args.operation,"browser_dom");
    return success({url,title:"Error 429 (Too Many Requests)!!1",text:"Please try again later."});
  }});
  await mcp.discover();
  const config={provider:"nvidia",model:"fixture",effort:"low"};
  const session={},events=[],history=[{role:"user",content:"Confronta su Google Trends i termini mele e pere"}];
  const wait=command("browser_wait",{tab_id:77,mode:"load"});
  delete wait.args.read_only;
  const responses=[
    nativeOrCompatible(config,[wait,command("browser_dom",{tab_id:77,view:"text"},false,"browser","browser",{operation_kind:"tool"})]),
    textResponse(config,"Ho completato il confronto."),
  ];
  const base={config,mcp,history,session,onEvent:event=>events.push(event),
    approve:async()=>assert.fail("Observation must not ask for write approval")};
  await runMcpTurn({...base,requestModel:async()=>responses.shift()});
  assert.equal(session.browserSearchPending,true);
  assert.match(events.at(-1).text,/Google Trends ha restituito HTTP 429/);
  assert.deepEqual(calls.map(call=>call.arguments.operation),["browser_wait","browser_dom"]);
  history.push({role:"user",content:"Fatto?"});
  await runMcpTurn({...base,requestModel:async()=>assert.fail("Status needs no model")});
  assert.match(events.at(-1).text,/ricerca su Google Trends è ancora incompleta.*HTTP 429/);
});

test("resident navigation verifies the new owned tab only with a matching creation receipt",async()=>{
  const device="3d7ab953-ec7e-43c0-9628-5eda09ab49c5",originalTab=77,newTab=78;
  const from="https://iana.example/reserved",destination="https://rfc.example/rfc";
  for (const scenario of ["created","unproven","other_origin","other_device"]) {
    const actualDevice=scenario==="other_device" ? "87eac4a9-76e2-4780-a1b0-96d84c32b40f" : device;
    const actualDestination=scenario==="other_origin" ? "https://different.example/rfc" : destination;
    const {mcp,calls}=fixtureGateway({
      endpoint:"https://gateway.example/rpsuite-gateway/index.php",
      serverInfo:{name:"RpSuite Standalone Gateway"},
      initialInstructions:"Use browser.devices and browser_tabs.",
      invoke:({arguments:args})=>{
        if (args.operation==="browser_navigate") {
          assert.equal(args.args.tab_id,originalTab);
          return {structuredContent:{ok:true,status:"completed",terminal:true,job_id:"navigation",
            target:{tab_id:originalTab,device_id:actualDevice},result:{tabId:newTab,url:actualDestination,created:true,
              ownedBeforeNavigation:scenario!=="unproven",tabDisposition:"created_background_tab"}}};
        }
        assert.equal(args.operation,"browser_tabs");
        assert.equal(args.read_only,true);
        return success({tabs:[{tabId:originalTab,url:from},{tabId:newTab,url:destination}]});
      },
    });
    await mcp.discover();
    const config={provider:"nvidia",model:"fixture",effort:"low"};
    const session={verifiedBrowserTarget:{tab_id:originalTab,device_id:device,observed_url:from}},events=[];
    let rounds=0;
    await runMcpTurn({config,mcp,session,history:[{role:"user",content:"Vai alla pagina RFC"}],
      approve:async()=>true,onEvent:event=>events.push(event),
      requestModel:async()=>rounds++ ? textResponse(config,"Navigazione terminata.") :
        nativeOrCompatible(config,[command("browser_navigate",{tab_id:originalTab,url:destination},false)]),
    });
    const check=events.find(event=>event.name==="browser_navigate" && event.verification)?.verification;
    assert.equal(check.verified,scenario==="created",scenario);
    assert.equal(check.tab_id,scenario==="created" ? newTab : originalTab);
    assert.deepEqual(calls.map(row=>row.arguments.operation),["browser_navigate","browser_tabs"]);
    if (scenario==="created") assert.equal(session.verifiedBrowserTarget.tab_id,newTab);
    else assert.match(events.at(-1).text,/Verifica URL non conforme/);
  }
});
