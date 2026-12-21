import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { PanelMCP } from "../lib/panel-mcp.js";
import { requestProvider, providerConfig } from "../lib/panel-chat-api.js";
import { runMcpTurn } from "../lib/panel-mcp-chat.js";
import { argumentError } from "../lib/panel-mcp-policy.js";

const wordpress = "../../wordpress/rpsuite-unified-control/";
const readJSON = async path=>JSON.parse(await readFile(new URL(wordpress+path,import.meta.url),"utf8"));
const tools = Object.values(await readJSON("standalone-gateway/public-tools.json"));
const registry = (await readJSON("capabilities/capability-registry.json")).capabilities;
const device_id="4bf6ffa4-762a-4141-851a-7b6e392f2ca0";
const id=91084;
const job_id="browser_5e954b60-b67f-4cd7-aba0-f57b8f26c221";
const work_id="work_parity_fixture";
const url="https://trends.google.com/";
const title="Titolo di collaudo RpSuite";
const search={name:"prstudio_capability_search",args:{query:"commerce.product.update",domain:"commerce"}};
const describe={name:"prstudio_capability_describe",args:{capability:"commerce.product.update"}};
const command=(domain,entity,operation,args,read_only)=>({name:"prstudio_command",args:{domain,entity,operation,args,read_only}});
const readSearch={name:search.name,args:{query:"commerce.product.read",domain:"commerce"}};
const readDescribe={name:describe.name,args:{capability:"commerce.product.read"}};
const product=command("commerce","product","commerce.product.read",{id},true);
const update=command("commerce","product","commerce.product.update",{id,changes:{name:title}},false);
update.args.operation_kind="capability";
update.args.idempotency_key="parity-product-title";
const devices=command("browser","browser","browser.devices",{},true);
const tabs=command("browser","browser","browser_tabs",{device_id},true);
const open=command("browser","browser","browser_open",{device_id,url},false);
open.args.idempotency_key="parity-browser-open";
const conflict={foreign:"prstudio_foreign_work_conflict",verification:"prstudio_active_work_requires_verification"};
const requests={
  open:[devices,tabs,open],redirect:[devices,tabs,open],resume:[devices,tabs,open],
  product_read:[readSearch,readDescribe,product],product_title:[search,describe,update],
  foreign:[search,describe,update],verification:[search,describe,update],
};
const variants=[
  {provider:"openai",model:"fixture-openai",endpoint:"https://openai.example/v1/chat/completions"},
  {provider:"anthropic",model:"claude-sonnet-4-6",endpoint:"https://anthropic.example/v1/messages",native:true},
  {provider:"nvidia",model:"nvidia/nemotron-3.5-super-vl-120b-a12b",endpoint:"https://nim.example/v1/chat/completions"},
];
const levels=["auto","low","medium","high","xhigh"];

function mockGateway(scenario,trace) {
  let opened=false, name="Titolo iniziale", interrupted=false;
  const terminal=(body={})=>({ok:true,status:"completed",terminal:true,...body});
  const error=(code,message,details={})=>({ok:false,terminal:true,status:"error",error:{code,message,details}});
  const receipt={job_id,device_id,status:"queued",terminal:false,poll_after_ms:1,
    next_action:{tool:"prstudio_job",arguments:{job_id}}};
  return async (_url,request)=>{
    const wire=JSON.parse(request.body);
    const respond=result=>Response.json({jsonrpc:"2.0",id:wire.id,result});
    if (wire.method==="initialize") return respond({protocolVersion:"2025-06-18",instructions:"ISTRUZIONI_GATEWAY_FIXTURE"});
    if (wire.method==="tools/list") return respond(wire.params.cursor
      ? {tools:tools.slice(3)} : {tools:tools.slice(0,3),nextCursor:"fixture-page-two"});
    const {name:tool,arguments:args}=wire.params;
    const call={tool,args};
    trace.push(call);
    assert.equal(argumentError(tools.find(t=>t.name===tool)?.inputSchema,args),"");
    let result;
    if (tool==="prstudio_capability_search") result={items:registry.filter(cap=>cap.id===args.query)};
    else if (tool==="prstudio_capability_describe") result=registry.find(cap=>cap.id===args.capability);
    else if (tool==="prstudio_job") {
      assert.equal(args.job_id,job_id);
      if (scenario==="resume" && !interrupted) {
        interrupted=true;
        call.error="fixture_transport_interrupted";
        throw new Error("fixture interruption");
      }
      result=terminal({job_id,result:{observation:{data:{tab_id:77}}}});
    } else if (args.operation==="browser.devices") result=terminal({devices:[{device_id}]});
    else if (args.operation==="browser_tabs") {
      assert.equal(args.read_only,true);
      assert.equal(args.args.device_id,device_id);
      result=terminal({result:{observation:{data:{tabs:opened ? [{tab_id:77,url:scenario==="redirect" ? url+"trends/" : url}] : []}}}});
    } else if (args.operation==="browser_open") {
      assert.equal(opened,false);
      assert.deepEqual(args.args,{device_id,url});
      assert.equal(args.idempotency_key,"parity-browser-open");
      opened=true;
      result=receipt;
    } else if (args.operation==="commerce.product.read") {
      assert.equal(args.read_only,true);
      assert.deepEqual(args.args,{id});
      result=terminal({result:{id,name}});
    } else if (args.operation==="commerce.product.update") {
      assert.deepEqual(args.args,{id,changes:{name:title}});
      assert.equal(args.idempotency_key,"parity-product-title");
      if (conflict[scenario]) result=error(conflict[scenario],"Lavoro da verificare",{...(scenario==="verification" ? {work_id} : {}),executed:false,mutated:false});
      else {
        name=args.args.changes.name;
        result=terminal({result:{id,changed:1}});
      }
    } else result=error("command_entity_route_conflict","Contratto della route non rispettato",{executed:false});
    if (!result.error && (tool.startsWith("prstudio_capability_") || args.operation?.startsWith("commerce."))) {
      const data=result.result ?? result;
      result=terminal({result:{status:"completed",terminal:true,result:data},data});
    }
    if (result.error) call.error=result.error.code;
    return respond({structuredContent:result,isError:Boolean(result.error)});
  };
}

function modelReply(config, proposal, index, invalid=false) {
  const callID=invalid ? undefined : "fixture_"+index;
  const input=invalid ? null : proposal?.args;
  if (config.native) return {content:proposal ? [
    {type:"thinking",thinking:"fixture",signature:"fixture_signature"},
    {type:"tool_use",id:callID,name:proposal.name,input},
  ] : [{type:"text",text:"Esito riportato dal modello."}]};
  return {choices:[{message:proposal ? {tool_calls:[{id:callID,type:"function",
    function:{name:proposal.name,arguments:invalid ? "{" : JSON.stringify(input)}}]}
    : {content:"Esito riportato dal modello."}}]};
}

async function runCase(scenario,variant,effort) {
  const trace=[],events=[],approvals=[],payloads=[];
  const config={...variant,effort,key:"fixture-model-secret"};
  const mcp=new PanelMCP("https://gateway.example/mcp","fixture-gateway-secret",mockGateway(scenario,trace));
  await mcp.discover();
  const sequence=[...requests[scenario]];
  const history=[{role:"user",content:scenario}];
  const session={};
  let index=0;
  let invalid=config.provider==="nvidia";
  const requestModel=(payload,signal)=>requestProvider(config,payload,signal,async (_url,request)=>{
    const body=JSON.parse(request.body);
    const serialized=JSON.stringify(body);
    if (config.provider==="nvidia" && body.reasoning_effort==="xhigh") return Response.json({}, {status:422});
    payloads.push(body);
    assert.ok(serialized.includes("ISTRUZIONI_GATEWAY_FIXTURE"));
    assert.ok(!serialized.includes("fixture-gateway-secret") && !serialized.includes("fixture-model-secret"));
    if (invalid) {
      invalid=false;
      return Response.json(modelReply(config,sequence[0],index++,true));
    }
    return Response.json(modelReply(config,sequence.shift(),index++));
  });
  const params={config,mcp,history,requestModel,session,wordpressObjective:"Fixture parity",
    signal:AbortSignal.timeout(10000),onEvent:event=>events.push(event),
    approve:async call=>{approvals.push(call);return true;}};
  await runMcpTurn(params);
  if (scenario==="resume") await runMcpTurn(params);
  assert.deepEqual(trace.map(row=>row.args.operation ?? row.tool),{
    open:["browser.devices","browser_tabs","browser_open","prstudio_job","browser_tabs"],
    redirect:["browser.devices","browser_tabs","browser_open","prstudio_job","browser_tabs"],
    resume:["browser.devices","browser_tabs","browser_open","prstudio_job","prstudio_job","browser_tabs"],
    product_read:["prstudio_capability_search","prstudio_capability_describe","commerce.product.read"],
    product_title:["prstudio_capability_search","prstudio_capability_describe","commerce.product.update","commerce.product.read"],
    foreign:["prstudio_capability_search","prstudio_capability_describe","commerce.product.update"],
    verification:["prstudio_capability_search","prstudio_capability_describe","commerce.product.update"],
  }[scenario]);
  assert.equal(approvals.length,scenario==="product_read" ? 0 : 1);
  if (conflict[scenario]) {
    const actual=events.at(-1).text;
    assert.ok(actual.includes(scenario==="verification" ? work_id : "work_id non esposto dal gateway") && actual.includes(conflict[scenario]) && actual.includes("Tools > PR STUDIO"));
  }
  if (scenario==="redirect") assert.match(events.at(-1).text,/Verifica URL non conforme/);
  if (["open","resume","product_title"].includes(scenario)) assert.ok(events.some(e=>e.verification?.verified));
  if (config.native && payloads.length>1) assert.match(JSON.stringify(payloads[1]),/fixture_signature/);
  const applied=payloads[0].reasoning_effort ?? payloads[0].output_config?.effort ?? "auto";
  assert.equal(applied, config.provider==="nvidia" && effort==="xhigh" ? "high" : effort);
  return {scenario,provider:variant.provider,model:variant.model,effort,applied,
    result:scenario==="redirect" ? "expected_url_mismatch":"fixture_pass",calls:trace};
}

async function liveRead() {
  const {RPSUITE_MCP_ENDPOINT,RPSUITE_MCP_TOKEN}=process.env;
  if (!RPSUITE_MCP_ENDPOINT || !RPSUITE_MCP_TOKEN) throw Error("Credenziali gateway assenti: RPSUITE_MCP_ENDPOINT e RPSUITE_MCP_TOKEN.");
  const mcp=new PanelMCP(RPSUITE_MCP_ENDPOINT,RPSUITE_MCP_TOKEN);
  const signal=AbortSignal.timeout(90000);
  await mcp.discover(signal);
  const {RPSUITE_PROVIDER,RPSUITE_MODEL,RPSUITE_API_KEY,RPSUITE_PROVIDER_ENDPOINT}=process.env;
  const config=RPSUITE_PROVIDER
    ? {...providerConfig({provider:RPSUITE_PROVIDER,model:RPSUITE_MODEL,key:RPSUITE_API_KEY,endpoint:RPSUITE_PROVIDER_ENDPOINT}),effort:process.env.RPSUITE_EFFORT ?? "auto"}
    : {model:"fixture-read",key:""};
  const calls=[];
  const guarded={
    instructions:mcp.instructions,
    tools:()=>mcp.tools(),
    async call(alias,args,signal) {
      const tool=mcp.tools().find(row=>row.name===alias);
      const status=tool?.originalName==="prstudio_job";
      const exact=tool?.originalName==="prstudio_command" && Object.keys(args).every(key=>key in product.args || key==="operation_kind")
        && args.operation===product.args.operation && args.read_only===true &&
        args.domain==="commerce" && args.entity==="product" && args.args?.id===id && Object.keys(args.args).length===1;
      const discovery=[readSearch,readDescribe].some(proposal=>proposal.name===tool?.originalName &&
        Object.keys(args).every(key=>key in proposal.args) &&
        Object.entries(proposal.args).every(([key,value])=>args[key]===value));
      if (!exact && !status && !discovery) throw Error("Chiamata fuori dallo scenario live di sola lettura.");
      const result=await mcp.call(alias,args,signal);
      const summary=result.structuredContent;
      calls.push({tool:tool.originalName,error:result.isError===true,status:summary?.status});
      return result;
    },
  };
  let round=0;
  const history=[{role:"user",content:"Leggi il prodotto WooCommerce 91084 in sola lettura con commerce.product.read, domain commerce, entity product, args id 91084, read_only true."}];
  await runMcpTurn({config,mcp:guarded,history,signal,approve:async()=>false,
    requestModel:(payload,signal)=>RPSUITE_PROVIDER ? requestProvider(config,payload,signal) :
      modelReply(config,[readSearch,readDescribe,product][round++],round)});
  assert.ok(calls.length>0 && calls.every(call=>!call.error));
  const result=history.filter(row=>row.role==="tool").at(-1);
  const value=JSON.parse(result.text).structuredContent;
  assert.equal(value.data?.id ?? value.result?.result?.id ?? value.result?.id ?? value.id,id);
  return {scenario:"product_read",mode:"live",calls};
}

try {
  const report=process.argv.includes("--live-read") ? await liveRead() :
    await Promise.all(Object.keys(requests).flatMap(scenario=>variants.flatMap(variant=>levels.map(level=>runCase(scenario,variant,level)))));
  process.stdout.write(JSON.stringify(report,null,2)+"\n");
} catch (error) {
  // Hosted errors can contain private payloads. Fixture diagnostics use only synthetic data.
  console.error(process.argv.includes("--live-read") && !error.message.startsWith("Credenziali gateway assenti")
    ? "Collaudo live non riuscito. Nessun dato del gateway o del provider incluso." : error);
  process.exitCode=1;
}
