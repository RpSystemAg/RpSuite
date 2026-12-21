import test from "node:test";
import assert from "node:assert/strict";
import { readFile, readdir } from "node:fs/promises";
import { CHAT_PROVIDERS, providerConfig, requestProvider } from "../lib/panel-chat-api.js";
import { PanelMCP } from "../lib/panel-mcp.js";
import { buildMcpRequest, runMcpTurn } from "../lib/panel-mcp-chat.js";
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

function fixtureGateway({catalog=tools,initialInstructions=instructions}={}) {
  const calls=[];
  const pages=[];
  let pageOverride;
  let instructionOverride=initialInstructions;
  const mcp=new PanelMCP("https://gateway.example/mcp",gatewayToken,async(_url,request)=>{
    assert.equal(request.headers.Authorization,"Bearer "+gatewayToken);
    const wire=JSON.parse(request.body);
    let result;
    if(wire.method==="initialize") result={protocolVersion:"2025-06-18",instructions:instructionOverride};
    else if(wire.method==="tools/list") {
      const cursor=wire.params.cursor;
      pages.push(cursor ?? "");
      result=pageOverride ? pageOverride(cursor) : cursor==="p2" ? {tools:catalog.slice(4)} : {tools:catalog.slice(0,4),nextCursor:"p2"};
    } else {
      assert.equal(wire.method,"tools/call");
      calls.push(wire.params);
      result={structuredContent:{ok:true,status:"completed",terminal:true}};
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

test("DeepSeek replays reasoning metadata while continuing MCP tool calls",async()=>{
  const {mcp,calls}=fixtureGateway();
  await mcp.discover();
  const cfg={model:"fixture",provider:"deepseek",effort:"high"};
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
