import test from "node:test";
import assert from "node:assert/strict";
import { CHAT_PROVIDERS, PAGE_HEALTH_TOOL, providerConfig, sendChat } from "../lib/panel-chat-api.js";

const key = "test-key-not-real";
const history = [{ role: "user", content: "Controlla la pagina" }];
const configFor = provider => providerConfig({ provider, model: "fixture-model", key });
const json = value => new Response(JSON.stringify(value));
const openAiToolReply = (args = "{}", name = PAGE_HEALTH_TOOL.name, id = "tool_1") =>
  json({ choices: [{ message: { content: null, tool_calls: [{ id, function: { name, arguments: args } }] } }] });

test("preset origins fixed and custom HTTPS endpoint validated", () => {
  for (const [provider, entry] of Object.entries(CHAT_PROVIDERS)) {
    if (provider === "compatible") continue;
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
  const reply = await sendChat(config, history, null, null, async (_, options) => {
    assert.ok(!JSON.parse(options.body).tools);
    return json({ choices: [{ message: { content: "Pronta" } }] });
  }, false);
  assert.equal(reply.text, "Pronta");
});
