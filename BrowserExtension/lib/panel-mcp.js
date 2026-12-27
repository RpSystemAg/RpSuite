import { isStandaloneGatewayUrl } from "./wp-rest-url.js";

// The model provider never receives the gateway access token or PKCE verifier.
const PROTOCOL = "2025-06-18";
const SCOPE = "prstudio.read prstudio.write";
const MAX_WIRE_BYTES = 8_500_000;
const own = (value, key) => Object.hasOwn(value, key);
const object = value => Boolean(value && typeof value === "object" && !Array.isArray(value));

const isWordPressMcp = url => /\/wp-json\/prstudio-unified\/v1\/mcp\/?$/i.test(url.pathname) ||
  url.searchParams.get("rest_route")==="/prstudio-unified/v1/mcp";

export class PanelGatewayError extends Error {}

export function gatewayEndpoint(input) {
  let url;
  try { url = new URL(input); }
  catch { throw new PanelGatewayError("Indica l’endpoint HTTPS MCP completo del gateway."); }
  const route = [...url.searchParams];
  const wordpressQuery = route.length===1 && route[0][0]==="rest_route" && isWordPressMcp(url);
  if (url.protocol !== "https:" || url.username || url.password || (url.search && !wordpressQuery) || url.hash) {
    throw new PanelGatewayError("Indica l’endpoint HTTPS MCP completo del gateway.");
  }
  if (url.pathname==="/" && !wordpressQuery) {
    throw new PanelGatewayError("È stato indicato solo il sito. Inserisci l’endpoint MCP completo riportato in Controllo o in RP STUDIO.");
  }
  return url.href;
}

function oauthMetadataUrl(endpoint) {
  const url = new URL(endpoint);
  if (!isStandaloneGatewayUrl(url)) return new URL("/.well-known/oauth-authorization-server",url);
  url.searchParams.set("meta","authorization");
  return url;
}

function validateMetadataEndpoint(value, resource, credentialEndpoint) {
  let url;
  try { url = new URL(value); } catch { throw new PanelGatewayError("Il gateway non pubblica endpoint OAuth validi."); }
  if (url.protocol!=="https:" || url.username || url.password || url.hash ||
      credentialEndpoint && url.origin!==new URL(resource).origin) {
    throw new PanelGatewayError("Metadati OAuth non validi per l’endpoint configurato.");
  }
  return url.href;
}

async function discoverOAuth(endpoint, transport) {
  const response = await transport(oauthMetadataUrl(endpoint).href,{
    method:"GET",headers:{Accept:"application/json"},credentials:"omit",redirect:"error",cache:"no-store",
    referrerPolicy:"no-referrer",signal:AbortSignal.timeout(15000),
  });
  const metadata = await checkedJSON(response);
  if (!response.ok || !object(metadata)) throw new PanelGatewayError("Metadati OAuth non disponibili (HTTP "+response.status+").");
  const issuer = validateMetadataEndpoint(metadata.issuer,endpoint,false);
  if (new URL(issuer).search) throw new PanelGatewayError("Identità del server OAuth non valida.");
  const authorization = validateMetadataEndpoint(metadata.authorization_endpoint,endpoint,false);
  if (new URL(authorization).origin!==new URL(issuer).origin) {
    throw new PanelGatewayError("L’origine del consenso non corrisponde al server OAuth dichiarato.");
  }
  return {issuer:metadata.issuer,authorization,
    registration:validateMetadataEndpoint(metadata.registration_endpoint,endpoint,true),
    token:validateMetadataEndpoint(metadata.token_endpoint,endpoint,true)};
}

async function atStage(label, action) {
  try { return await action(); }
  catch (error) {
    const wrapped = new PanelGatewayError(label+" · "+(error instanceof PanelGatewayError ?
      error.message : "Richiesta interrotta o non raggiungibile."));
    wrapped.oauthCode = error?.oauthCode;
    throw wrapped;
  }
}

function base64url(bytes) {
  return btoa(String.fromCharCode(...bytes)).replaceAll("+", "-").replaceAll("/", "_").replace(/=+$/, "");
}

async function boundedJSON(response) {
  if (!response.body) throw new Error("Risposta gateway mancante.");
  const decoder = new TextDecoder();
  const reader = response.body.getReader();
  let length = 0;
  let text = "";
  try {
    while (true) {
      const row = await reader.read();
      if (row.done) break;
      length += row.value.length;
      if (length > MAX_WIRE_BYTES) {
        await reader.cancel();
        throw new Error("Risposta gateway oltre il limite di trasporto.");
      }
      text += decoder.decode(row.value, {stream:true});
    }
    text += decoder.decode();
  } finally { reader.releaseLock(); }
  return JSON.parse(text);
}

async function checkedJSON(response) {
  try { return await boundedJSON(response); }
  catch { throw new PanelGatewayError("Risposta JSON non valida (HTTP "+response.status+")."); }
}

async function request(url, body, { token, transport = fetch, signal, form = false, protocol, oauth = false } = {}) {
  const response = await transport(url, {
    method: "POST",
    headers: {
      "Content-Type": form ? "application/x-www-form-urlencoded" : "application/json",
      Accept: "application/json",
      ...(token ? { Authorization: "Bearer " + token } : {}),
      ...(protocol ? { "MCP-Protocol-Version": protocol } : {}),
    }, body: form ? new URLSearchParams(body) : JSON.stringify(body),
    cache: "no-store", credentials: "omit", redirect: "error", referrerPolicy: "no-referrer", signal,
  });
  const result = await checkedJSON(response);
  // Preserve authenticated RPC errors for the caller. Never expose raw auth errors or tokens.
  if (oauth && !response.ok) {
    const code = result?.error ?? result?.code;
    const known = ["invalid_client","invalid_grant","access_denied","invalid_client_metadata","invalid_target","slow_down","temporarily_unavailable"].includes(code);
    const error = new PanelGatewayError("Richiesta OAuth rifiutata (HTTP " + response.status + (known ? ", "+code : "") + ").");
    if (code === "invalid_client") error.oauthCode = code;
    throw error;
  }
  if (!response.ok && protocol && result?.id==null) {
    throw new PanelGatewayError("Richiesta MCP rifiutata (HTTP " + response.status + ").");
  }
  if (!response.ok && !object(result?.error) && !object(result?.result)) {
    throw new PanelGatewayError("Gateway HTTP " + response.status + ".");
  }
  return result;
}

const validClient = id => typeof id === "string" && /^prstudio_client_[\w-]{1,128}$/.test(id);

export async function authorizeGateway(endpointInput, identity, transport = fetch, clients) {
  const endpoint = gatewayEndpoint(endpointInput);
  const redirect = identity.getRedirectURL("rpconnector");
  const oauth = await atStage("Scoperta OAuth",()=>discoverOAuth(endpoint,transport));
  const cacheKey = JSON.stringify([endpoint,redirect]);
  const cached = clients ? await clients.get(cacheKey) : null;
  let clientId = validClient(cached) ? cached : null;
  async function register() {
    const client = await atStage("Registrazione OAuth",()=>request(oauth.registration, {
      client_name:"RpSuite Browser Chat",redirect_uris:[redirect],grant_types:["authorization_code"],
      token_endpoint_auth_method:"none",response_types:["code"],scope:SCOPE,
    },{transport,signal:AbortSignal.timeout(20000),oauth:true}));
    if (!validClient(client.client_id)) throw new PanelGatewayError("Registrazione OAuth del gateway non valida.");
    if (clients) await clients.set(cacheKey,client.client_id);
    return client.client_id;
  }
  if (!clientId) clientId = await register();
  try {
    return await authorizeClient(endpoint,oauth,identity,redirect,clientId,transport,Boolean(clients));
  } catch (error) {
    if (clientId !== cached || error.oauthCode !== "invalid_client") throw error;
    return authorizeClient(endpoint,oauth,identity,redirect,await register(),transport,true);
  }
}

async function authorizeClient(endpoint, oauth, identity, redirect, clientId, transport, exposeClient) {
  const random = () => base64url(crypto.getRandomValues(new Uint8Array(32)));
  const verifier = random();
  const state = random();
  const challenge = base64url(new Uint8Array(await crypto.subtle.digest("SHA-256", new TextEncoder().encode(verifier))));
  const authorize = new URL(oauth.authorization);
  for (const [k,v] of Object.entries({
    client_id:clientId, redirect_uri:redirect, response_type:"code", scope:SCOPE,
    code_challenge:challenge, code_challenge_method:"S256", resource:endpoint, state,
  })) authorize.searchParams.set(k,v);
  const callback = await atStage("Consenso OAuth",()=>identity.launchWebAuthFlow({url:authorize.href, interactive:true}));
  if (!callback) throw new PanelGatewayError("Consenso OAuth interrotto.");
  let result;
  try { result = new URL(callback); }
  catch { throw new PanelGatewayError("Callback OAuth non verificata."); }
  const expected = new URL(redirect);
  if (result.origin !== expected.origin || result.pathname !== expected.pathname ||
      result.hash || result.searchParams.getAll("state").length !== 1 || result.searchParams.get("state") !== state ||
      result.searchParams.getAll("iss").length!==1 || result.searchParams.get("iss") !== oauth.issuer) {
    throw new PanelGatewayError("Callback OAuth non verificata.");
  }
  if (result.searchParams.getAll("error").length === 1 && !result.searchParams.has("code")) {
    const error = new PanelGatewayError("Consenso OAuth rifiutato.");
    if (result.searchParams.get("error") === "invalid_client") error.oauthCode = "invalid_client";
    throw error;
  }
  if (result.searchParams.getAll("code").length !== 1 || result.searchParams.has("error")) {
    throw new PanelGatewayError("Callback OAuth non verificata.");
  }
  const token = await atStage("Scambio del codice OAuth",()=>request(oauth.token, {
    grant_type:"authorization_code", client_id:clientId, code:result.searchParams.get("code"),
    redirect_uri:redirect, code_verifier:verifier, resource:endpoint,
  }, {form:true,oauth:true,transport,signal:AbortSignal.timeout(20000)}));
  if (typeof token.access_token !== "string" || !token.access_token || typeof token.scope !== "string" ||
      !token.scope.split(/\s+/).includes("prstudio.write") || !token.scope.split(/\s+/).includes("prstudio.read")) {
    throw new PanelGatewayError("Il gateway non ha rilasciato le autorizzazioni richieste.");
  }
  return {endpoint,token:token.access_token,...(exposeClient ? {clientId} : {})};
}

const validName = /^[A-Za-z0-9_-]{1,64}$/;
const panelToolNames = new Set(["rpconnector_skill","rpconnector_resources_list","rpconnector_resource_read"]);

export class PanelMCP {
  #endpoint;
  #token;
  #transport;
  #counter = 0;
  #protocol = PROTOCOL;
  #tools = new Map();
  instructions = "";
  browserMode = "unknown";
  supportsResources = false;

  constructor(endpoint, token, transport = fetch) {
    this.#endpoint = gatewayEndpoint(endpoint);
    if (typeof token !== "string" || !/^[!-~]{1,4096}$/.test(token)) throw new PanelGatewayError("Token OAuth non valido.");
    this.#token = token;
    this.#transport = transport;
  }

  pairedWordPressDevice(status) {
    if (this.browserMode!=="wordpress" || status?.paired!==true || status.authExpired ||
        !/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/i.test(status.deviceId ?? "")) return undefined;
    try {
      if (gatewayEndpoint(status.mcpEndpoint)===this.#endpoint) return status.deviceId;
    } catch { /* No matching authenticated endpoint. */ }
    return undefined;
  }

  async readPairedBrowserTab(target, runtime, signal) {
    signal?.throwIfAborted();
    const result = await runtime.sendMessage({ ...target, type:"chat_browser_readback", endpoint:this.#endpoint }).catch(()=>null);
    signal?.throwIfAborted();
    return result;
  }

  async rpc(method, params = {}, signal) {
    const id = "panel-" + (++this.#counter);
    const wire = await request(this.#endpoint, {jsonrpc:"2.0",id,method,params}, {
      token:this.#token, transport:this.#transport, protocol:this.#protocol, signal,
    });
    if (wire.id !== id || wire.jsonrpc !== "2.0" || !own(wire,"result") && !own(wire,"error")) {
      throw new PanelGatewayError("Risposta MCP non correlata alla richiesta.");
    }
    return wire;
  }

  async discover(signal) {
    const initialized = await atStage("Inizializzazione MCP",()=>this.rpc("initialize", {
      protocolVersion:PROTOCOL, capabilities:{}, clientInfo:{name:"RpSuite Browser Chat",version:"1.0"},
    }, signal));
    if (initialized.error) throw new PanelGatewayError("Inizializzazione MCP rifiutata dal gateway.");
    const info = initialized.result;
    if (!object(info) || info.protocolVersion !== PROTOCOL) throw new PanelGatewayError("Protocollo MCP incompatibile.");
    if (typeof info.instructions !== "string" || !info.instructions.trim()) {
      throw new PanelGatewayError("Istruzioni operative RpConnector mancanti nella risposta initialize.");
    }
    const instructions = this.sanitize(info.instructions);
    const next = new Map();
    const seen = new Set();
    let cursor;
    do {
      const response = await atStage("Catalogo MCP",()=>this.rpc("tools/list",cursor ? {cursor} : {},signal));
      const page = response.result;
      if (!Array.isArray(page?.tools)) throw new PanelGatewayError("Catalogo MCP non disponibile.");
      for (const tool of page.tools) {
        if (!object(tool) || typeof tool.name !== "string" || !object(tool.inputSchema) || next.has(tool.name)) {
          throw new PanelGatewayError("Definizione MCP non valida o duplicata.");
        }
        // Avoid exposing a gateway credential in a tool description or schema.
        if (JSON.stringify(this.sanitize(tool)) !== JSON.stringify(tool)) {
          throw new PanelGatewayError("Il catalogo MCP contiene una credenziale.");
        }
        next.set(tool.name, tool);
      }
      cursor = page.nextCursor;
      if (cursor && (typeof cursor !== "string" || seen.has(cursor) || seen.size >= 1000)) {
        throw new PanelGatewayError("Paginazione del catalogo MCP non valida.");
      }
      if (cursor) seen.add(cursor);
    } while (cursor);
    if (!next.size) throw new PanelGatewayError("Catalogo MCP vuoto.");
    // Commit the instruction/catalog snapshot together only on successful discovery.
    this.#tools = next;
    this.instructions = instructions;
    this.supportsResources = object(info.capabilities?.resources);
    const endpoint=new URL(this.#endpoint);
    const wordpressProxy=isStandaloneGatewayUrl(endpoint) && info.serverInfo?.name==="RpSuite Standalone Gateway" &&
      instructions.includes("paired browser through WordPress");
    this.browserMode = isWordPressMcp(endpoint) || wordpressProxy ? "wordpress" :
      instructions.includes("browser.devices") && instructions.includes("browser_tabs") ? "resident" : "unknown";
    return this.tools();
  }

  tools() {
    // The provider schemas use the same JSON Schema definitions. A name outside
    // the provider's naming constraints is exposed through a reversible alias.
    const all = [...this.#tools.values()];
    return all.map((tool,index)=>({
      name: validName.test(tool.name) && !panelToolNames.has(tool.name) && !tool.name.startsWith("rpsuite_mcp_alias_")
        ? tool.name : "rpsuite_mcp_alias_"+index,
      description: String(tool.description || tool.title || tool.name),
      parameters: tool.inputSchema,
      originalName: tool.name,
      annotations: tool.annotations ?? {},
    }));
  }

  async call(alias, args, signal) {
    const tool = this.tools().find(row=>row.name === alias);
    if (!tool || !object(args)) throw new Error("Comando fuori dal catalogo MCP.");
    const wire = await this.rpc("tools/call", {name:tool.originalName,arguments:args}, signal);
    return this.sanitize(wire.result ?? {isError:true,error:wire.error});
  }

  async resource(method, args, signal) {
    if (!this.supportsResources || !["resources/list","resources/read"].includes(method)) {
      throw new PanelGatewayError("Metodo risorse MCP non disponibile.");
    }
    const wire = await this.rpc(method,args,signal);
    return this.sanitize(wire.result ?? {isError:true,error:wire.error});
  }

  sanitize(value) {
    // The RPC token is held solely in this class and is never part of tool results.
    return JSON.parse(JSON.stringify(value, (_key,item) =>
      typeof item==="string" ? item.replaceAll(this.#token,"[REDACTED]") : item));
  }

  get endpoint() { return this.#endpoint; }
  async pair(signal) {
    const response = await this.rpc("tools/call", {name:"prstudio_command",arguments:{operation:"browser.pairing.create"}}, signal);
    const body = response.result?.structuredContent;
    if (response.result?.isError || typeof body?.code !== "string" || !/^rpbp_[a-f0-9]{48}$/.test(body.code) ||
        body.endpoint !== this.#endpoint) throw new Error("Pairing OAuth non disponibile.");
    return {code:body.code,endpoint:body.endpoint};
  }
}
