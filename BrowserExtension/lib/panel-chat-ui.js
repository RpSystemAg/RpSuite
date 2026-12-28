import { CHAT_PROVIDERS, ProviderHttpError, listModels, providerConfig, requestProvider, sendChat } from "./panel-chat-api.js";
import { authorizeGateway, PanelGatewayError, PanelMCP } from "./panel-mcp.js";
import { panelMcpTools } from "./panel-mcp-policy.js";
import { PanelModelProtocolError, portableMcpHistory, runMcpTurn, verifyPendingMcpWork } from "./panel-mcp-chat.js";

const get = id => document.getElementById(id);
const provider = get("chatProvider");
const model = get("chatModel");
const endpoint = get("chatEndpoint");
const key = get("chatKey");
const prompt = get("chatPrompt");
const transcript = get("chatTranscript");
const timeline = get("chatTimeline");
const composer = get("chatComposer");
const status = get("chatStatus");
const effort = get("chatEffort");
const toolMode = get("chatToolMode");
const effortApplied = get("chatEffortApplied");
let effortChanged = false;
chrome.storage.local.get("chatEffort").then(({chatEffort})=>{
  if (!effortChanged && [...effort.options].some(option=>option.value===chatEffort)) effort.value=chatEffort;
}).catch(()=>{});
effort.addEventListener("change",()=>{
  effortChanged=true;
  effortApplied.hidden=true;
  chrome.storage.local.set({chatEffort:effort.value}).catch(()=>{
    status.textContent="Impossibile salvare il livello di ragionamento.";
  });
});
function showEffort(label) {
  effortApplied.textContent="Ragionamento: "+label;
  effortApplied.hidden=false;
}
const approval = get("chatApproval");
const preview = get("chatPreview");
let history = [];
let providerSession = "ses_"+crypto.randomUUID();
const providerTraffic = {limits:new Map(),effort:new Map()};
let trafficBinding;
let config;
let active;
let pending;
let loadingModels;
let gateway = null;
let gatewayBusy = false;
let previousJobs = new Set();
let mcpSession = {};
let gatewayBinding;
let wordpressObjective = "RpSuite Browser " + crypto.randomUUID();
let turnCount = 0;
let returnToChat = false;
let retryCurrent = false;

function updateControls() {
  get("chatSend").disabled = !config || !prompt.value.trim() || Boolean(active || pending || gatewayBusy);
  get("chatSend").hidden = Boolean(active);
  effort.disabled = Boolean(active);
  toolMode.disabled = Boolean(active || pending);
  get("chatClear").disabled = Boolean(active || pending) || transcript.childElementCount===0;
  get("chatEmpty").hidden = transcript.childElementCount > 0;
  get("chatGatewayBadge").textContent = gateway ? "RpConnector attivo" : "Gateway scollegato";
  get("chatGatewayBadge").classList.toggle("neutral", !gateway);
  composer.setAttribute("aria-busy", String(Boolean(active)));
  get("chatStop").hidden = !active;
  approval.hidden = !pending;
  get("chatTools").disabled = Boolean(active || pending);
  get("chatSkipConfirmation").disabled = Boolean(active || pending);
  get("chatUseCatalog").disabled = Boolean(active);
  get("chatConnectGateway").disabled = Boolean(active || gatewayBusy);
  get("chatDisconnectGateway").hidden = !gateway;
  get("chatDisconnectGateway").disabled = Boolean(active || gatewayBusy);
  get("chatPairGateway").hidden = !gateway;
  get("chatPairGateway").disabled = Boolean(active || gatewayBusy);
  const canVerify=Boolean(gateway && (mcpSession.browserNavigation || mcpSession.pending));
  get("chatVerifyPending").hidden = !canVerify;
  get("chatRetry").hidden = !retryCurrent || !config;
  get("chatRecoveryActions").hidden = !canVerify && (!retryCurrent || !config);
  get("chatVerifyPending").disabled = Boolean(active || pending || gatewayBusy);
  get("chatRetry").disabled = Boolean(active || pending || gatewayBusy);
  get("chatCarryHistoryLabel").hidden = history.length===0;
  get("chatConfigure").disabled = Boolean(active || pending || gatewayBusy);
  get("chatShare").disabled = !pending;
  get("chatSkip").disabled = !pending;
}

function scrollConversation() {
  timeline.scrollTop = timeline.scrollHeight;
}

function line(role, label, text, images = []) {
  if (!text) return;
  const row = document.createElement("article");
  row.dataset.role = role;
  const heading = document.createElement("strong");
  heading.textContent = label;
  const content = document.createElement("p");
  content.textContent = text;
  row.append(heading, content);
  for (const {mimeType,data} of images) {
    const evidence = document.createElement("img");
    evidence.alt = "Prova visiva restituita da RpConnector";
    evidence.src = "data:" + mimeType + ";base64," + data;
    row.append(evidence);
  }
  transcript.append(row);
  get("chatEmpty").hidden = true;
  scrollConversation();
}

function stop() {
  active?.abort();
}

function reset() {
  providerSession = "ses_"+crypto.randomUUID();
  stop();
  history = [];
  delete mcpSession.browserSearchPending;
  delete mcpSession.verifiedBrowserTarget;
  delete mcpSession.mutationTurn;
  retryCurrent = false;
  get("chatCarryHistory").checked = false;
  turnCount = 0;
  settleApproval(false);
  preview.textContent = "";
  transcript.replaceChildren();
  prompt.value = "";
  updateControls();
}

for (const [value, entry] of Object.entries(CHAT_PROVIDERS)) provider.add(new Option(entry.label, value));
function settingsConfig(requireModel = true) {
  const draft={
    provider: provider.value,
    model: model.value.trim(),
    key: key.value.trim(),
    endpoint: endpoint.value.trim(),
  };
  if (!draft.key && config?.key && draft.provider===config.provider) {
    const next=providerConfig({...draft,key:config.key},requireModel);
    if (next.endpoint===config.endpoint) return next;
  }
  return providerConfig(draft,requireModel);
}

function activateConfig(next) {
  if (active || pending || gatewayBusy) throw new Error("Attendi la conclusione dell’operazione corrente.");
  const sameConnection=config?.provider===next.provider && config?.endpoint===next.endpoint && config?.key===next.key;
  const keep=history.length>0 && (sameConnection || get("chatCarryHistory").checked);
  if (keep && (!sameConnection || config.model!==next.model)) history=portableMcpHistory(history);
  if (!keep) reset();
  providerSession = "ses_"+crypto.randomUUID();
  config = next;
  delete mcpSession.textTools;
  delete mcpSession.noImageInputs;
  key.value = "";
  key.required = false;
  get("chatCarryHistory").checked = false;
  get("chatConnection").textContent = CHAT_PROVIDERS[next.provider].label + " · " + next.model;
  get("chatSettingsStatus").textContent = keep ?
    "Modello attivo. Chat e job originali disponibili per la ripresa." :
    "Configurazione attiva per questo pannello.";
  status.textContent = keep && retryCurrent ? "Riprendi la richiesta interrotta dal pannello." : "";
  updateControls();
  if (returnToChat) {
    returnToChat = false;
    document.querySelector('.tabButton[data-tab="chat"]').click();
    prompt.focus();
  }
}

let catalogModels = [];
const modelCatalog = get("chatModelCatalog");
const modelFilter = get("chatModelFilter");
const modelList = get("chatModelList");

function renderModels() {
  const filter = modelFilter.value.trim().toLowerCase();
  const matches = catalogModels.filter(row=>(row.id+" "+row.label).toLowerCase().includes(filter));
  const options = document.createDocumentFragment();
  for (const {id,label,restriction} of matches) {
    const name=label===id ? id : label+" · "+id;
    const option=new Option(restriction==="opencode_client" ? name+" · Solo nel client OpenCode" : name,id);
    option.disabled=restriction==="opencode_client";
    options.append(option);
  }
  modelList.replaceChildren(options);
  modelList.value=model.value.trim();
  get("chatModelCount").textContent=matches.length+" di "+catalogModels.length+" modelli restituiti dal provider";
}

function resetModels() {
  loadingModels?.abort();
  catalogModels = [];
  modelFilter.value="";
  modelList.replaceChildren();
  modelCatalog.hidden=true;
}
modelFilter.addEventListener("input",renderModels);
modelList.addEventListener("change",()=>{ if (modelList.value) model.value=modelList.value; });

provider.addEventListener("change", () => {
  const selected = CHAT_PROVIDERS[provider.value];
  get("chatEndpointLabel").hidden = !selected.parameter;
  key.required = !selected.local && provider.value!==config?.provider;
  get("chatKeyCaption").textContent = selected.local ? "Chiave API (se richiesta dal server)" : "Chiave API";
  get("chatEndpointCaption").textContent = selected.parameter || "Endpoint";
  endpoint.value = "";
  endpoint.placeholder = selected.placeholder || "";
  get("chatLoadModels").textContent = selected.local ? "Carica modelli locali" : "Carica modelli con la chiave";
  get("chatSettingsStatus").textContent = selected.local ? "Avvia il server del modello sul PC e carica il catalogo." : "";
  model.value = "";
  key.value = "";
  resetModels();
});
endpoint.addEventListener("input", resetModels);
key.addEventListener("input", resetModels);

async function discoverModels() {
  if (loadingModels) return;
  const settingsStatus = get("chatSettingsStatus");
  const button = get("chatLoadModels");
  const controller = new AbortController();
  loadingModels = controller;
  button.disabled = true;
  const deadline = setTimeout(() => {
    settingsStatus.textContent="Tempo esaurito durante il caricamento del catalogo. Puoi riprovare o inserire l’ID manualmente.";
    controller.abort();
  }, 45_000);
  try {
    const draft = settingsConfig(false);
    settingsStatus.textContent = "Caricamento dei modelli disponibili…";
    const models = await listModels(draft, controller.signal);
    if (controller.signal.aborted) return;
    catalogModels=models;
    modelFilter.value="";
    modelCatalog.hidden=models.length===0;
    renderModels();
    if (models.length === 1 && !models[0].restriction && draft.provider!=="azure" && !model.value.trim()) {
      model.value = models[0].id;
      activateConfig(settingsConfig());
      return;
    }
    settingsStatus.textContent = models.length ? (draft.provider==="azure" ?
      "Catalogo Azure caricato. Se il deployment ha un nome diverso, inseriscilo nel campo ID modello." :
      "Catalogo caricato. Seleziona un modello oppure inserisci il suo ID.") :
      "Catalogo vuoto. Inserisci l’ID di un modello abilitato alla chat.";
    (modelCatalog.hidden ? model : modelFilter).focus();
  } catch (error) {
    if (!controller.signal.aborted) {
      const message = error?.message ?? "";
      const safe = error instanceof ProviderHttpError || /^(?:Il provider ha restituito HTTP \d+\.|Il catalogo modelli |Il provider segnala altre pagine|Il collegamento di paginazione|Catalogo modelli troppo esteso|Risposta del provider troppo grande)/.test(message);
      settingsStatus.textContent = error instanceof ProviderHttpError && error.status===403 ? message :
        (safe ? message+" " : "Caricamento non riuscito. ")+"Puoi inserire l’ID manualmente.";
    }
  } finally {
    clearTimeout(deadline);
    if (loadingModels === controller) loadingModels = null;
    button.disabled = false;
  }
}
get("chatLoadModels").addEventListener("click", () => void discoverModels());
get("chatSettings").addEventListener("submit", event => {
  event.preventDefault();
  if (!model.value.trim()) {
    void discoverModels();
    return;
  }
  try {
    loadingModels?.abort();
    activateConfig(settingsConfig());
  } catch (error) {
    get("chatSettingsStatus").textContent = error instanceof TypeError ? "Endpoint non valido." : error.message;
  }
});

get("chatForget").addEventListener("click", () => {
  config = null;
  trafficBinding = null;
  providerTraffic.limits.clear();
  providerTraffic.effort.clear();
  delete providerTraffic.freeDaily;
  resetModels();
  key.value = "";
  reset();
  key.required = !CHAT_PROVIDERS[provider.value].local;
  get("chatConnection").textContent = "Provider da configurare";
  get("chatSettingsStatus").textContent = "Chiave rimossa dalla sessione.";
  status.textContent = "";
});
get("chatConfigure").addEventListener("click", () => {
  if (active) return;
  returnToChat = true;
  document.querySelector('.tabButton[data-tab="automation"]').click();
  get("chatProviderSettings").open = true;
  get("chatCarryHistory").checked = false;
  updateControls();
  provider.focus();
});
get("chatClear").addEventListener("click", () => {
  reset();
  status.textContent = "";
  prompt.focus();
});
get("chatStop").addEventListener("click", stop);

const gatewayStatus = get("chatGatewayStatus");
const endpointInput = get("chatGatewayEndpoint");
const tokenInput = get("chatGatewayToken");
const oauthClients = {
  async get(binding) {
    const {chatOAuthClients = {}} = await chrome.storage.local.get("chatOAuthClients");
    return chatOAuthClients[binding];
  },
  async set(binding, clientId) {
    const {chatOAuthClients = {}} = await chrome.storage.local.get("chatOAuthClients");
    await chrome.storage.local.set({chatOAuthClients:{...chatOAuthClients,[binding]:clientId}});
  },
};
chrome.runtime.sendMessage({type:"status"}).then(remote=>{
  if (!endpointInput.value && remote?.mcpEndpoint) endpointInput.value = remote.mcpEndpoint;
}).catch(()=>{});

get("chatConnectGateway").addEventListener("click", async () => {
  if (gatewayBusy || active) return;
  if (!endpointInput.value.trim()) {
    get("chatOAuthSettings").open = true;
    endpointInput.focus();
    gatewayStatus.textContent = "Indica l’endpoint MCP del gateway.";
    return;
  }
  gatewayBusy = true;
  updateControls();
  gatewayStatus.textContent = "Autorizzazione e lettura del catalogo MCP…";
  try {
    const manual = tokenInput.value.trim();
    const authorization = manual ?
      {endpoint:endpointInput.value.trim(), token:manual} :
      await authorizeGateway(endpointInput.value.trim(), chrome.identity, fetch, oauthClients);
    const client = new PanelMCP(authorization.endpoint, authorization.token);
    const tools = await client.discover(AbortSignal.timeout(30000));
    if (!tools.length) throw new Error("Il gateway non ha esposto strumenti MCP.");
    const binding = authorization.clientId ? JSON.stringify([authorization.endpoint,authorization.clientId]) : null;
    if (gateway) reset();
    gateway = client;
    if (!binding || binding!==gatewayBinding) {
      get("chatSkipConfirmation").checked = false;
      previousJobs = new Set();
      mcpSession = {};
      wordpressObjective = "RpSuite Browser " + crypto.randomUUID();
    }
    gatewayBinding = binding;
    tokenInput.value = "";
    get("chatOAuthSettings").open = false;
    gatewayStatus.textContent = tools.length + " strumenti nel catalogo MCP. " + panelMcpTools(tools).length + " disponibili dalla chat. Le scritture richiedono conferma.";
  } catch (error) {
    tokenInput.value = "";
    gatewayStatus.textContent = error instanceof PanelGatewayError ? error.message :
      "Autorizzazione RpConnector non riuscita. Verifica la connessione al gateway e riprova.";
  } finally {
    gatewayBusy = false;
    updateControls();
  }
});
get("chatPairGateway").addEventListener("click", async () => {
  if (!gateway || gatewayBusy || active) return;
  if (!confirm("Associare il browser a questo client OAuth? L’associazione corrente verrà sostituita. I job del client precedente restano separati.")) return;
  gatewayBusy = true;
  updateControls();
  gatewayStatus.textContent = "Associazione del browser al client OAuth…";
  try {
    const pair = await gateway.pair(AbortSignal.timeout(15000));
    const result = await chrome.runtime.sendMessage({type:"pair",siteUrl:pair.endpoint,code:pair.code,name:"RpSuite Browser"});
    if (!result?.ok) {
      gatewayStatus.textContent = result?.error?.message || "Il browser non ha confermato l’associazione.";
      return;
    }
    gatewayStatus.textContent = "Browser associato alla sessione OAuth.";
  } catch {
    gatewayStatus.textContent = "Associazione non riuscita. Verifica Controllo e lo stato del job corrente.";
  } finally {
    gatewayBusy = false;
    updateControls();
  }
});
get("chatDisconnectGateway").addEventListener("click", () => {
  if (active || gatewayBusy) return;
  gateway = null;
  get("chatSkipConfirmation").checked = false;
  tokenInput.value = "";
  reset();
  gatewayStatus.textContent = "RpConnector non autorizzato.";
});

function settleApproval(approved) {
  const operation = pending;
  pending = null;
  if (operation) operation.resolve(approved);
  preview.textContent = "";
  updateControls();
}

function approveCommand(call, signal) {
  if (signal.aborted) return Promise.resolve(false);
  if (get("chatSkipConfirmation").checked) return Promise.resolve(true);
  return new Promise(resolve => {
    const cancel = () => settleApproval(false);
    pending = {resolve: value => {
      signal.removeEventListener("abort", cancel);
      resolve(value);
    }};
    preview.textContent = JSON.stringify(call, null, 2);
    status.textContent = "Il modello attende la tua conferma.";
    signal.addEventListener("abort", cancel, {once:true});
    updateControls();
    scrollConversation();
  });
}

get("chatShare").addEventListener("click", () => settleApproval(true));
get("chatSkip").addEventListener("click", () => settleApproval(false));

async function ask(messages, resume=false) {
  retryCurrent=false;
  const turn = new AbortController();
  if (!trafficBinding || trafficBinding.provider!==config.provider || trafficBinding.endpoint!==config.endpoint ||
      trafficBinding.key!==config.key) {
    providerTraffic.limits.clear();
    providerTraffic.effort.clear();
    delete providerTraffic.freeDaily;
    trafficBinding=config;
  }
  const using = {...config,effort:effort.value,toolMode:toolMode.value,providerSession,providerTraffic};
  const connected = gateway;
  effortApplied.hidden = true;
  history = messages;
  active = turn;
  const localModel = Boolean(CHAT_PROVIDERS[using.provider].local);
  const timeout = localModel ? 300_000 : connected ? 180_000 : 50_000;
  // Bound each active operation, not the combined sequence of model requests,
  // verified jobs and explicit user confirmations.
  let deadline;
  const armDeadline = () => {
    clearTimeout(deadline);
    deadline = setTimeout(() => turn.abort(), timeout);
  };
  armDeadline();
  updateControls();
  status.textContent = "In attesa del modello…";
  let toolUsed = false;
  let writeSent = false;
  let writeStatus = "";
  try {
    if (connected && get("chatTools").checked) {
      // The exact same public MCP tools as the gateway client. No local
      // execution shortcuts or duplicate operation catalog.
      if (get("chatUseCatalog").checked) {
        const tools = await connected.discover(turn.signal);
        get("chatCatalogStatus").textContent = tools.length + " strumenti MCP dal gateway.";
      }
      const pairedBrowserDevice = connected.browserMode==="wordpress" ? connected.pairedWordPressDevice(
        await chrome.runtime.sendMessage({type:"status"}).catch(()=>null)
      ) : undefined;
      await runMcpTurn({
        pairedBrowserDevice,
        readLocalTab:(target,signal)=>connected.readPairedBrowserTab(target,chrome.runtime,signal),
        config:using,mcp:connected,history,signal:turn.signal,previousJobs,wordpressObjective,session:mcpSession,resume,
        approve:async (call,signal)=>{
          clearTimeout(deadline);
          try { return await approveCommand(call,signal); }
          finally { if (!signal.aborted) armDeadline(); }
        },
        requestModel:(payload,signal)=>{
          armDeadline();
          status.textContent = "In attesa del modello…";
          return requestProvider(using,payload,signal,fetch,showEffort);
        },
        onEvent:event=>{
          if(event.kind==="assistant") {
            if (event.partial) writeStatus="Alcuni passaggi non sono stati completati. Consulta l’esito in chat.";
            line("assistant",using.model,event.text);
          }
          else if(event.kind==="progress") line("tool","RpConnector",event.text);
          else if(event.kind==="tool_mode") line("tool","RpConnector","Compatibilità JSON attiva per questo modello.");
          else if(event.kind==="image_mode") line("tool","RpConnector","Il provider ha rifiutato il messaggio con immagini. Le prove sono disponibili nel pannello e il modello riceve i risultati testuali.");
          else if(event.kind==="call") {
            armDeadline();
            toolUsed = true;
            writeSent ||= event.write===true;
            status.textContent = "Esecuzione " + event.name + "…";
          }
          else if(event.kind==="job") {
            line("tool","RpConnector",event.name + " · attendo il job " + event.jobId);
            if (event.deviceId && event.jobId.startsWith("browser_")) {
              chrome.runtime.sendMessage({type:"chat_browser_job_ready",deviceId:event.deviceId,jobId:event.jobId}).catch(()=>{});
            }
          }
          else if (event.kind==="result") {
            if (event.write) writeStatus = event.verified ? "Operazione verificata." :
              event.verification?.status==="readback_pending" ? "Verifica dell’operazione in corso." :
              event.terminal===false ? "Operazione in corso." :
              event.isError || event.verification?.verified===false ? "Operazione non verificata. Consulta l’esito in chat." :
              "Risposta dell’operazione ricevuta.";
            line("tool","RpConnector",event.name + (event.isError ? " · errore del gateway" :
            event.terminal===false ? " · job in corso" :
              ["prstudio_capability_search","prstudio_capability_describe","prstudio_tool_manual","prstudio_workflow"].includes(event.name)
                ? " · contratto consultato" : " · risposta ricevuta") +
            (event.jobId ? " · job " + event.jobId : "") + (event.workId ? " · lavoro " + event.workId : "") +
            (event.detail ? " · "+event.detail.code+" · "+event.detail.message : "") +
            (event.verification ? " · "+event.verification.status : ""),event.images);
          }
        },
      });
    } else {
      const plain = messages.filter(row=>row.role==="user" || row.role==="assistant" && !row.calls?.length)
        .map(row=>({role:row.role,content:row.content}));
      const reply = await sendChat(using,plain.slice(-15),null,turn.signal,fetch,false,showEffort);
      if (turn.signal.aborted) return;
      history = [...messages,{role:"assistant",content:reply.text}];
      line("assistant",using.model,reply.text);
    }
    status.textContent = writeStatus ||
      (toolUsed && !writeSent ? "Turno concluso. Nessuna modifica inviata." : "");
  } catch (error) {
    if (active === turn && !turn.signal.aborted) {
      retryCurrent=error instanceof ProviderHttpError || error instanceof PanelModelProtocolError;
    }
    if (active === turn && error instanceof ProviderHttpError && error.status===429 && !turn.signal.aborted) {
      status.textContent = [error.message,writeStatus].filter(Boolean).join(" ");
    } else if (active === turn) status.textContent = turn.signal.aborted ?
      "Richiesta interrotta o scaduta. Verifica gli identificativi dei job originali prima di ripetere." :
      error instanceof ProviderHttpError || error instanceof PanelModelProtocolError || error instanceof PanelGatewayError ? error.message :
      (connected ? "Esecuzione interrotta. Verifica gli strumenti, le autorizzazioni e l’eventuale job originale." :
      (localModel ? "Risposta non disponibile. Verifica che il server locale sia attivo e che il modello sia caricato." :
        "Risposta non disponibile. Controlla chiave e modello."));
  } finally {
    clearTimeout(deadline);
    if (active === turn) active = null;
    updateControls();
  }
}

get("chatRetry").addEventListener("click",()=>{
  if (!active && !pending && !gatewayBusy && config && retryCurrent) void ask(history,true);
});

get("chatVerifyPending").addEventListener("click",async()=>{
  if (active || pending || gatewayBusy || !gateway || !(mcpSession.browserNavigation || mcpSession.pending)) return;
  const connected=gateway;
  const turn=new AbortController();
  const deadline=setTimeout(()=>turn.abort(),90_000);
  active=turn;
  status.textContent="Lettura del job originale…";
  updateControls();
  try {
    await verifyPendingMcpWork({
      mcp:connected,session:mcpSession,signal:turn.signal,
      readLocalTab:(target,signal)=>connected.readPairedBrowserTab(target,chrome.runtime,signal),
      onEvent:event=>{
        if (event.kind==="assistant") {
          status.textContent=event.text;
          line("tool","RpConnector",event.text);
        } else if (event.kind==="job") line("tool","RpConnector",event.name+" · job "+event.jobId);
      },
    });
  } catch (error) {
    status.textContent=error instanceof PanelGatewayError ? error.message :
      "Lettura del job interrotta. Il lavoro originale resta disponibile per la verifica.";
  } finally {
    clearTimeout(deadline);
    active=null;
    updateControls();
  }
});

prompt.addEventListener("input", updateControls);
prompt.addEventListener("keydown", event => {
  if (event.key !== "Enter" || event.shiftKey || event.isComposing) return;
  event.preventDefault();
  if (!get("chatSend").disabled) composer.requestSubmit();
});
composer.addEventListener("submit", event => {
  event.preventDefault();
  const text = prompt.value.trim();
  if (!config || !text || active || pending) return;
  if (config.key && text.includes(config.key) || tokenInput.value && text.includes(tokenInput.value)) {
    status.textContent = "Rimuovi le credenziali dal messaggio.";
    return;
  }
  if (++turnCount > 40) {
    status.textContent = "Conversazione estesa. Salva gli identificativi necessari e avvia una nuova chat.";
    return;
  }
  prompt.value = "";
  line("user","Tu",text);
  prompt.focus();
  void ask([...history,{role:"user",content:text}]);
});
window.addEventListener("pagehide", () => { stop(); loadingModels?.abort(); });
updateControls();
