import test from "node:test";
import assert from "node:assert/strict";
import { CHAT_PROVIDERS, PAGE_HEALTH_TOOL, listModels, providerConfig, requestProvider, sendChat } from "../lib/panel-chat-api.js";

const key = "test-key-not-real";
const history = [{ role: "user", content: "Controlla la pagina" }];
const configFor = provider => providerConfig({ provider, model: "fixture-model", key });
const json = value => new Response(JSON.stringify(value));
const openAiToolReply = (args = "{}", name = PAGE_HEALTH_TOOL.name, id = "tool_1") =>
  json({ choices: [{ message: { content: null, tool_calls: [{ id, function: { name, arguments: args } }] } }] });

test("preset origins fixed and custom HTTPS endpoint validated", () => {
  for (const [provider, entry] of Object.entries(CHAT_PROVIDERS)) {
    if (!entry.endpoint) continue;
    assert.equal(providerConfig({ provider, model: "test", key, endpoint: "https://example.net" }).endpoint, entry.endpoint);
  }
  for (const endpoint of ["http://example.net/v1/chat/completions", "https://127.0.0.1/v1/chat/completions",
    "https://example.local/v1/chat/completions", "https://id:secret@example.net/v1/chat/completions",
    "https://example.net/v1/chat/completions?secret=value", "https://example.net/chat"]) {
    assert.throws(() => providerConfig({ provider: "compatible", model: "test", key, endpoint }), /HTTPS/);
  }
  assert.equal(providerConfig({ provider: "compatible", model: "vendor/test", key,
    endpoint: "https://example.net/v1/chat/completions" }).endpoint, "https://example.net/v1/chat/completions");
});

test("tool proposal sends no observations, approval returns only the chosen result", async () => {
  const config = configFor("openai");
  const reply = await sendChat(config, history, null, null, async (url, options) => {
    const body = JSON.parse(options.body);
    assert.equal(url, CHAT_PROVIDERS.openai.endpoint);
    assert.equal(options.headers.Authorization, "Bearer " + key);
    assert.equal(options.credentials, "omit");
    assert.equal(options.redirect, "error");
    assert.equal(body.tools[0].function.name, PAGE_HEALTH_TOOL.name);
    assert.ok(!options.body.includes(key));
    assert.ok(!options.body.includes("imageCount"));
    return openAiToolReply();
  });
  assert.deepEqual(reply.tool, { id: "tool_1" });
  const result = await sendChat(config, history, { ...reply.tool, result: { imageCount: 2 } }, null, async (_, options) => {
    const body = JSON.parse(options.body);
    assert.ok(!body.tools);
    assert.deepEqual(body.messages.at(-1), { role: "tool", tool_call_id: "tool_1", content: '{"imageCount":2}' });
    return json({ choices: [{ message: { content: "Trovate 2 immagini" } }] });
  });
  assert.match(result.text, /2 immagini/);
});

test("Anthropic uses its Messages format and browser API headers", async () => {
  const result = await sendChat(configFor("anthropic"), history, { id: "toolu_1", result: { linkCount: 2 } }, null, async (_, options) => {
    assert.equal(options.headers["x-api-key"], key);
    assert.equal(options.headers["anthropic-dangerous-direct-browser-access"], "true");
    const { messages, tools } = JSON.parse(options.body);
    assert.equal(tools, undefined);
    assert.equal(messages.at(-2).content[0].type, "tool_use");
    assert.equal(messages.at(-1).content[0].tool_use_id, "toolu_1");
    return json({ content: [{ type: "text", text: "ok " + key }] });
  });
  assert.equal(result.text, "ok [chiave rimossa]");
});

test("unexpected tools and arguments are rejected, plain chat and HTTP failures stay scoped", async () => {
  const config = configFor("gemini");
  await assert.rejects(sendChat(config, history, null, null, async () => openAiToolReply('{"url":"https://example.com"}')), /perimetro/);
  await assert.rejects(sendChat(config, history, null, null, async () => openAiToolReply("{}", "arbitrary_js")), /perimetro/);
  await assert.rejects(sendChat(config, history, null, null, async () => new Response(key, { status: 401 })), /^Error: Il provider ha restituito HTTP 401\.$/);
  await assert.rejects(sendChat(config, history, null, null, async () => new Response(key, { status: 403 })),
    error => error.status === 403 && /chiave sia autorizzata/.test(error.message) && !error.message.includes(key));
  const reply = await sendChat(config, history, null, null, async (_, options) => {
    assert.ok(!JSON.parse(options.body).tools);
    return json({ choices: [{ message: { content: "Pronta" } }] });
  }, false);
  assert.equal(reply.text, "Pronta");
});

test("429 uses only recognized provider details, separates quota from waiting and protects the key", async()=>{
  const send=async (provider,error,headers={})=>requestProvider({...configFor(provider),effort:"low"},{messages:history},
    null,async()=>Response.json({error:{...error,message:"private "+key}},{status:429,headers}));
  await assert.rejects(send("anthropic",{details:{error_code:"enforced_spend_limit_reached"}},{"Retry-After":"60"}),
    error=>error.reason==="quota" && error.retryAt===undefined && /quota/.test(error.message) && !error.message.includes(key));
  await assert.rejects(send("openai",{code:"project_spend_limit_exceeded"}),
    error=>error.reason==="quota" && /HTTP 429/.test(error.message));
  await assert.rejects(send("openrouter",{metadata:{limit_source:"openrouter_guardrail_rate_limit"}},
    {"X-Should-Retry":"false","Retry-After":"60"}),
    error=>error.reason==="request_limit" && error.retryAt===undefined && /supera il limite/.test(error.message));
  await assert.rejects(send("openrouter",{metadata:{provider_code:429}},{"Retry-After":"13"}),
    error=>error.reason==="upstream" && error.retryAt>Date.now() && /Riprova tra 13 s/.test(error.message));
  await assert.rejects(listModels(configFor("opencode"),null,async()=>new Response("Limit",{status:429})),
    error=>error.status===429 && error.retryAt===undefined && /del catalogo/.test(error.message));
});

test("OpenRouter free-model cooldown reads its documented reset timestamp", async () => {
  const config={...configFor("openrouter"),model:"openrouter/free",providerTraffic:{limits:new Map(),effort:new Map()}};
  const reset=Date.now()+45_000;
  let sent=0;
  const response=async ()=>{
    sent++;
    return Response.json({error:{code:429,metadata:{error_type:"rate_limit_exceeded"}}},
      {status:429,headers:{"X-RateLimit-Reset":String(reset)}});
  };
  for (let attempt=0;attempt<2;attempt++) {
    await assert.rejects(requestProvider(config,{messages:history},null,response),
      error=>error.retryAt===reset && /Riprova tra/.test(error.message));
  }
  assert.equal(sent,1);
  await assert.rejects(requestProvider(configFor("nvidia"),{messages:history},null,response),
    error=>error.status===429 && error.retryAt===undefined);
});

test("confirmed OpenRouter daily exhaustion pauses all free models for that key", async () => {
  const config={...configFor("openrouter"),model:"openrouter/free",providerTraffic:{limits:new Map(),effort:new Map()}};
  const day=86_400_000;
  const reset=(Math.floor(Date.now()/day)+1)*day;
  const methods=[];
  const transport=async (url,options)=>{
    methods.push(options.method);
    if (options.method==="GET") {
      assert.equal(url,"https://openrouter.ai/api/v1/key");
      assert.equal(options.headers.Authorization,"Bearer "+key);
      assert.equal(options.redirect,"error");
      return Response.json({data:{free_model_daily_requests:{used:52,limit:50,remaining:0}}});
    }
    return Response.json({error:{code:429,metadata:{error_type:"rate_limit_exceeded"}}},
      {status:429,headers:{"X-RateLimit-Reset":String(reset)}});
  };
  const chat={messages:history};
  for (const model of ["openrouter/free","test/other:free"]) {
    await assert.rejects(requestProvider({...config,model},chat,null,transport), error=>
      error.reason==="openrouter_free_daily" && error.retryAt===reset && /quota giornaliera/.test(error.message));
  }
  assert.deepEqual(methods,["POST","GET"]);
  const completed=async (_,options)=>{
    assert.equal(options.method,"POST");
    return Response.json({choices:[{message:{content:"ok"}}]});
  };
  await requestProvider({...config,key:"different-key"},chat,null,completed);
  await requestProvider({...config,model:"test/other"},chat,null,completed);
});

test("inference honors Retry-After for the selected model without sending another request", async()=>{
  const config={...configFor("openrouter"),effort:"low",providerTraffic:{limits:new Map(),effort:new Map()}};
  let requests=0;
  const limited=async()=>{requests++;return new Response("",{status:429,headers:{"Retry-After":"60"}});};
  await assert.rejects(requestProvider(config,{messages:history},null,limited),/HTTP 429/);
  await assert.rejects(requestProvider(config,{messages:history},null,limited),/HTTP 429/);
  assert.equal(requests,1);
  await requestProvider({...config,model:"other-model"},{messages:history},null,async()=>{
    requests++;
    return json({choices:[{message:{content:"ok"}}]});
  });
  assert.equal(requests,2);
});

test("a successful reasoning fallback is reused for matching requests", async()=>{
  const config={...configFor("openrouter"),effort:"low",providerTraffic:{limits:new Map(),effort:new Map()}};
  const calls=[];
  const request=async (_,options)=>{
    const payload=JSON.parse(options.body);
    calls.push(payload.reasoning?.effort ?? "prompt");
    return payload.reasoning ? new Response("",{status:422}) : json({choices:[{message:{content:"ok"}}]});
  };
  await requestProvider(config,{messages:history},null,request);
  await requestProvider(config,{messages:history},null,request);
  assert.deepEqual(calls,["low","prompt","prompt"]);
});

test("discovers model lists using the provider key and supports Anthropic pagination", async () => {
  const draft = providerConfig({ provider: "anthropic", key }, false);
  let page = 0;
  const list = await listModels(draft, null, async (url, options) => {
    assert.equal(options.method, "GET");
    assert.equal(options.headers["x-api-key"], key);
    assert.equal(options.redirect, "error");
    assert.equal(options.credentials, "omit");
    assert.equal(url, "https://api.anthropic.com/v1/models" + (page ? "?after_id=claude-one" : ""));
    return !page++ ? json({ data: [{ id: "claude-one", display_name: "Primo" }], has_more: true, last_id: "claude-one" }) :
      json({ data: [{ id: "claude-two", display_name: "Secondo" }], has_more: false });
  });
  assert.deepEqual(list.map(row => row.id), ["claude-one", "claude-two"]);
});

test("Zen labels its client-only models and prevents manual selection in the chat", async () => {
  const free = "deepseek-v4.1-flash-free";
  const paid = "deepseek-v4.1-flash";
  const transport = async () => json({data:[{id:free},{id:paid},{id:"big-pickle"}]});
  const settings = {provider:"opencode",model:free,key};
  const models = await listModels(providerConfig(settings,false),null,transport);
  assert.deepEqual(models.filter(model=>model.restriction==="opencode_client").map(model=>model.id),["big-pickle",free]);
  assert.equal(models.find(model=>model.id===paid).restriction,undefined);
  assert.throws(()=>providerConfig(settings),/riservate al client OpenCode/);
  assert.throws(()=>providerConfig({...settings,model:"big-pickle"}),/riservate al client OpenCode/);
  assert.equal(providerConfig({...settings,model:paid}).model,paid);
  const go = await listModels(providerConfig({...settings,provider:"opencode_go"}),null,transport);
  assert.ok(go.every(model=>model.restriction===undefined));
});

test("Zen FreeUsageLimitError takes precedence over its 429 Retry-After", async () => {
  const config = {...configFor("opencode"), effort:"low",providerTraffic:{limits:new Map(),effort:new Map()}};
  const transport = async () => Response.json({error:{type:"FreeUsageLimitError",message:"private "+key}},
    {status:429,headers:{"Retry-After":"3716"}});
  await assert.rejects(requestProvider(config,{messages:history},null,transport), error =>
    error.status===429 && error.reason==="opencode_client_only" && !error.retryAt &&
    /client OpenCode/.test(error.message) && !error.message.includes(key) && !/Riprova/.test(error.message));
  assert.equal(config.providerTraffic.limits.size,0);

  const throttle = async () => Response.json({error:{type:"RateLimitError"}},{status:429,headers:{"Retry-After":"3716"}});
  await assert.rejects(requestProvider(config,{messages:history},null,throttle), error =>
    error.status===429 && error.retryAt>Date.now() && /Riprova tra 371[56] s/.test(error.message));
  assert.equal(config.providerTraffic.limits.size,1);
});

test("403 distinguishes OpenCode model refusal, Go entitlement, and catalog permissions", async () => {
  const deny = type => async () => Response.json({error:{type,message:"private "+key}},{status:403});
  for (const [provider,type,phase,pattern] of [
    ["opencode","FreeUsageLimitError","modello",/client OpenCode/],
    ["opencode_go","EntitlementError","modello",/piano Go attivo/],
    ["opencode","forbidden","catalogo",/Models › Read/],
    ["openrouter","content_policy_violation","modello",/politica sui contenuti/],
  ]) {
    const config = configFor(provider);
    const operation = phase==="catalogo" ? listModels(config,null,deny(type)) :
      requestProvider(config,{messages:history},null,deny(type));
    await assert.rejects(operation,error=>error.status===403 && pattern.test(error.message) &&
      error.message.includes(phase) && !error.message.includes(key));
  }
});

for (const [provider,plan] of [["opencode",""],["opencode_go","/go"]]) {
  test(provider+" loads its authorized chat catalog and sends a stable conversation session",async()=>{
    const config={...configFor(provider),effort:"low"};
    const base="https://opencode.ai/inference"+plan;
    const listed=await listModels(config,null,async (url,options)=>{
      assert.equal(url,base+"/v1/models");
      assert.equal(options.headers.Authorization,"Bearer "+key);
      assert.equal(options.headers["x-opencode-session"],undefined);
      return json({data:[
        {id:"native-messages",name:"Chat via translation",type:"chat",api:{messages:{base_url:"https://other.example"}}},
        {id:"minimal-metadata"},
        {id:"embed",type:"embedding"},
        {id:"decision",type:"decision"},
      ]});
    });
    assert.deepEqual(listed.map(model=>model.id),["minimal-metadata","native-messages"]);
    assert.notEqual(config.providerSession,configFor(provider).providerSession);
    const sent=[];
    const result=await requestProvider({...config,model:"native-messages"},{messages:history},null,async (url,options)=>{
      assert.equal(url,base+"/openai/v1/chat/completions");
      assert.equal(options.headers.Authorization,"Bearer "+key);
      assert.equal(options.redirect,"error");
      assert.equal(options.headers["x-opencode-session"],config.providerSession);
      sent.push(JSON.parse(options.body));
      return sent.length===1 ? new Response("",{status:422}) : json({choices:[{message:{content:"Risposta"}}]});
    });
    assert.match(config.providerSession,/^ses_/);
    assert.equal(sent[0].reasoning_effort,"low");
    assert.equal(sent[1].reasoning_effort,undefined);
    assert.equal(result.choices[0].message.content,"Risposta");
  });
}

test("Gemini models require generateContent and use the native authenticated catalog", async () => {
  const result = await listModels(configFor("gemini"), null, async (url, options) => {
    assert.equal(url, "https://generativelanguage.googleapis.com/v1beta/models");
    assert.equal(options.headers["x-goog-api-key"], key);
    assert.equal(options.headers.Authorization, undefined);
    return json({ models: [
      { name: "models/gemini-fixture", supportedGenerationMethods: ["generateContent"] },
      { name: "models/embedding-fixture", supportedGenerationMethods: ["embedContent"] },
    ] });
  });
  assert.deepEqual(result.map(row => row.id), ["gemini-fixture"]);
});

test("supported compatible providers discover models at the sibling route and hide echoed keys", async () => {
  const draft = providerConfig({ provider: "compatible", key,
    endpoint: "https://example.net/v42/chat/completions" }, false);
  const list = await listModels(draft, null, async (url, options) => {
    assert.equal(new URL(url).pathname, "/v42/models");
    assert.equal(options.headers.Authorization, "Bearer " + key);
    return json({ data: [{ id: "example/fixture", name: key }, { id: key }] });
  });
  assert.deepEqual(list, [{ id: "example/fixture", label: "[chiave rimossa]" }]);
});

test("collects all NVIDIA catalog entries even when the response exceeds the chat size limit", async () => {
  const rows = Array.from({ length: 33 }, (_, i) => ({
    id: "nvidia/fixture-" + String(i).padStart(2, "0"),
    description: "x".repeat(32_000),
  }));
  const result = await listModels(configFor("nvidia"), null, async () => json({ data: rows }));
  assert.deepEqual(result.map(row => row.id), rows.map(row => row.id));
});

test("OpenRouter follows relative links and uses the returned total for offset pagination", async () => {
  const urls = [];
  const result = await listModels(configFor("openrouter"), null, async url => {
    urls.push(url);
    if (urls.length === 1) return json({
      data: [{ id: "v/one" }], total_count: 3, links: { next: "/api/v1/models?offset=1&limit=100" },
    });
    if (urls.length === 2) return json({ data: [{ id: "v/two" }], total_count: 3 });
    return json({ data: [{ id: "v/three" }], total_count: 3 });
  });
  assert.deepEqual(urls.map(url => [new URL(url).searchParams.get("limit"), new URL(url).searchParams.get("offset")]),
    [["100", null], ["100", "1"], ["100", "2"]]);
  assert.deepEqual(result.map(row => row.id), ["v/one", "v/three", "v/two"]);
  await assert.rejects(listModels(configFor("openrouter"), null,
    async () => json({ data: [], total_count: 3 })), /pagina vuota/);
});

test("compatible catalogs follow Link pagination without sending the key to other routes", async () => {
  const config = providerConfig({ provider: "compatible", key,
    endpoint: "https://example.net/v42/chat/completions" }, false);
  let pages = 0;
  const models = await listModels(config, null, async (url, options) => {
    assert.equal(url, "https://example.net/v42/models" + (pages ? "?after=one" : ""));
    assert.equal(options.headers.Authorization, "Bearer " + key);
    return !pages++ ? new Response(JSON.stringify({ data: [{ id: "one" }] }),
      { headers: { Link: '<?after=one>; rel="next"' } }) : json({ data: [{ id: "two" }] });
  });
  assert.deepEqual(models.map(row => row.id), ["one", "two"]);
  for (const next of ["https://other.invalid/v42/models", "/other", "?token=" + key]) {
    let calls = 0;
    await assert.rejects(listModels(config, null, async () => {
      calls++;
      return json({ data: [{ id: "one" }], links: { next } });
    }), /collegamento/);
    assert.equal(calls, 1);
  }
  await assert.rejects(listModels(config, null, async () => json({ data: [], has_more: true })), /altre pagine/);
});

test("provider catalog errors preserve manual model configuration", async () => {
  for (const id of ["fireworks", "zai", "minimax", "azure"]) {
    const config = providerConfig({provider:id,model:"fixture/~model+variant",key,endpoint:id==="azure" ? "my-foundry" : undefined});
    await assert.rejects(listModels(config, null, async (url,options) => {
      assert.equal(url,config.endpoint.replace(/chat\/completions$/,"models"));
      assert.equal(options.headers[id==="azure" ? "api-key" : "Authorization"],id==="azure" ? key : "Bearer "+key);
      return new Response(null,{status:404});
    }), /HTTP 404/);
    await sendChat(config, history, null, null, async (url, options) => {
      assert.equal(url, config.endpoint);
      assert.equal(JSON.parse(options.body).model, "fixture/~model+variant");
      return json({ choices: [{ message: { content: "ok" } }] });
    });
  }
});

test("Cloudflare searches the account catalog across pages", async () => {
  const account="11".repeat(16);
  const config=providerConfig({provider:"cloudflare",endpoint:account,model:"@cf/test",key});
  const rows=Array.from({length:101},(_,index)=>({name:"@cf/model-"+index}));
  let calls=0;
  const models=await listModels(config,null,async (url,options)=>{
    const target=new URL(url);
    assert.equal(target.pathname,"/client/v4/accounts/"+account+"/ai/models/search");
    assert.equal(target.searchParams.get("task"),"Text Generation");
    assert.equal(target.searchParams.get("page"),String(++calls));
    assert.equal(options.headers.Authorization,"Bearer "+key);
    return json({result:calls===1 ? rows.slice(0,100) : rows.slice(100)});
  });
  assert.equal(calls,2);
  assert.deepEqual(new Set(models.map(row=>row.id)),new Set(rows.map(row=>row.name)));
});

test("hosted provider catalogs use their fixed chat API prefix and never follow redirects", async () => {
  for (const [provider, base] of Object.entries({
    nvidia: "https://integrate.api.nvidia.com/v1",
    sambanova: "https://api.sambanova.ai/v1",
    nebius: "https://api.tokenfactory.nebius.com/v1",
    perplexity: "https://api.perplexity.ai/orchestrator/v1",
    venice: "https://api.venice.ai/api/v1",
    novita: "https://api.novita.ai/openai/v1",
  })) {
    const config = configFor(provider);
    assert.equal(config.endpoint, base + "/chat/completions");
    const models = await listModels(config, null, async (url, options) => {
      assert.equal(url, base + "/models");
      assert.equal(options.headers.Authorization, "Bearer " + key);
      assert.equal(options.redirect, "error");
      assert.equal(options.credentials, "omit");
      return json({ data: [{ id: "org/chat-model" }, { id: key }] });
    });
    assert.deepEqual(models, [{ id: "org/chat-model", label: "org/chat-model" }]);
  }
});

test("Cohere uses its native chat catalog, filters deprecated models and rejects cursor loops", async () => {
  const config = configFor("cohere");
  assert.equal(config.endpoint, "https://api.cohere.ai/compatibility/v1/chat/completions");
  let page = 0;
  const models = await listModels(config, null, async (url, options) => {
    assert.equal(url, "https://api.cohere.com/v1/models?endpoint=chat" + (page ? "&page_token=c%2B%3D" : ""));
    assert.equal(options.headers.Authorization, "Bearer " + key);
    assert.equal(options.redirect, "error");
    return !page++ ? json({ models: [{ name: "command", endpoints: ["chat"] },
      { name: "embed", endpoints: ["embed"] }, { name: "old", is_deprecated: true }], next_page_token: "c+=" })
      : json({ models: [{ name: "command-next" }, { name: key }] });
  });
  assert.deepEqual(models.map(row => row.id), ["command", "command-next"]);
  await assert.rejects(listModels(config, null, async () => json({ models: [], next_page_token: "same" })), /cursore/);
});

test("account-bound presets build endpoints on the provider authority and reject crafted account fields", async () => {
  const cases = [
    ["bedrock","us-east-1","https://bedrock-mantle.us-east-1.api.aws/v1/chat/completions"],
    ["azure","my-foundry","https://my-foundry.openai.azure.com/openai/v1/chat/completions"],
    ["cloudflare","11".repeat(16),"https://api.cloudflare.com/client/v4/accounts/"+"11".repeat(16)+"/ai/v1/chat/completions"],
    ["alibaba","ws-abc:ap-southeast-1","https://ws-abc.ap-southeast-1.maas.aliyuncs.com/compatible-mode/v1/chat/completions"],
  ];
  for (const [provider, endpoint, expected] of cases) {
    const config = providerConfig({ provider, endpoint, model:"fixture-model", key });
    assert.equal(config.endpoint,expected);
    assert.throws(()=>providerConfig({provider,endpoint:"https://other.invalid",model:"fixture-model",key}));
    await sendChat(config,history,null,null,async (url,options)=>{
      assert.equal(url,expected);
      if (provider==="azure") {
        assert.equal(options.headers["api-key"],key);
        assert.equal(options.headers.Authorization,undefined);
      } else assert.equal(options.headers.Authorization,"Bearer "+key);
      return json({choices:[{message:{content:"ok"}}]});
    });
  }
});

test("local providers use a loopback-only model API with optional credentials", async()=>{
  const config=providerConfig({provider:"ollama",model:"qwen3:8b"});
  assert.equal(config.endpoint,"http://127.0.0.1:11434/v1/chat/completions");
  assert.equal(providerConfig({provider:"local_compatible",model:"fixture",endpoint:"8000"}).endpoint,
    "http://127.0.0.1:8000/v1/chat/completions");
  assert.equal(providerConfig({provider:"lmstudio",model:"fixture",endpoint:"8123"}).endpoint,
    "http://127.0.0.1:8123/v1/chat/completions");
  for(const endpoint of ["https://example.net","127.0.0.1:1234","1","65536","1234/path","1234@127.0.0.1"]) {
    assert.throws(()=>providerConfig({provider:"ollama",model:"fixture",endpoint}),/porta locale/);
  }
  assert.throws(()=>providerConfig({provider:"openai",model:"fixture"}),/chiave API/);
  const models=await listModels(config,null,async(url,request)=>{
    assert.equal(url,"http://127.0.0.1:11434/v1/models");
    assert.equal(request.headers.Authorization,undefined);
    assert.equal(request.redirect,"error");
    return json({data:[{id:"qwen3:8b"}]});
  });
  assert.deepEqual(models,[{id:"qwen3:8b",label:"qwen3:8b"}]);
  const reply=await sendChat(config,history,null,null,async(url,request)=>{
    assert.equal(url,config.endpoint);
    assert.equal(request.headers.Authorization,undefined);
    return json({choices:[{message:{content:"Una risposta locale"}}]});
  },false);
  assert.equal(reply.text,"Una risposta locale");
  const authenticated=providerConfig({provider:"lmstudio",model:"fixture",key});
  await sendChat(authenticated,history,null,null,async(url,request)=>{
    assert.equal(request.headers.Authorization,"Bearer "+key);
    return json({choices:[{message:{content:"OK "+key}}]});
  },false);
});

test("reasoning payloads, fallback and display retain provider identity", async()=>{
  for (const [provider,model] of [["openai","fixture"],["anthropic","claude-sonnet-4-6"],
    ["anthropic","claude-sonnet-4-5"],["openrouter","fixture"],["deepseek","fixture"],["nvidia","nvidia/nemotron-3.5-super-vl-120b-a12b"],
    ["compatible","fixture"],["ollama","fixture"]]) {
    const endpoint=provider==="compatible" ? "https://provider.example/v1/chat/completions" : undefined;
    const cfg={...providerConfig({provider,model,key,endpoint}),effort:"xhigh"};
    const payload={model,max_tokens:4096,messages:[{role:"user",content:"fixture"}]};
    const sent=[],applied=[];
    await requestProvider(cfg,payload,undefined,async (url,options)=>{
      assert.equal(url,cfg.endpoint);
      const body=JSON.parse(options.body);
      sent.push(body);
      assert.equal(body.model,model);
      if (["compatible","ollama"].includes(provider) && body.reasoning_effort) return Response.json({}, {status:422});
      return Response.json({choices:[{message:{content:"fixture"}}]});
    },label=>applied.push(label));
    assert.equal(applied.length,1);
    assert.ok(JSON.stringify(sent[0]).includes("Extra alto"));
    if (provider==="anthropic") {
      if (model.endsWith("4-6")) {
        assert.equal(sent[0].thinking.type,"adaptive");
        assert.equal(sent[0].output_config.effort,"xhigh");
      } else {
        assert.ok(sent[0].max_tokens>sent[0].thinking.budget_tokens);
      }
    } else if (provider==="openrouter") assert.equal(sent[0].reasoning.effort,"xhigh");
    else if (provider==="deepseek") assert.equal(sent[0].reasoning_effort,"max");
    else assert.equal(sent[0].reasoning_effort,"xhigh");
    if (["compatible","ollama"].includes(provider)) {
      assert.equal(sent.length,3);
      assert.equal(sent.at(-1).reasoning_effort,undefined);
      assert.match(applied[0],/indicazione al modello/);
    } else assert.match(applied[0],/parametro API/);
  }
});
