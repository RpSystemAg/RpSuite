import { CHAT_PROVIDERS, listModels, providerConfig, sendChat } from "./panel-chat-api.js";

const get = id => document.getElementById(id);
const provider = get("chatProvider");
const model = get("chatModel");
const endpoint = get("chatEndpoint");
const key = get("chatKey");
const prompt = get("chatPrompt");
const transcript = get("chatTranscript");
const status = get("chatStatus");
const approval = get("chatApproval");
const preview = get("chatPreview");
let history = [];
let config;
let active;
let pending;
let loadingModels;

function updateControls() {
  get("chatSend").disabled = !config || Boolean(active || pending);
  get("chatStop").hidden = !active;
  approval.hidden = !pending;
  get("chatTools").disabled = Boolean(active || pending);
  get("chatShare").disabled = Boolean(active);
  get("chatSkip").disabled = Boolean(active);
}

function line(label, text) {
  if (!text) return;
  const row = document.createElement("article");
  const heading = document.createElement("strong");
  heading.textContent = label;
  const content = document.createElement("p");
  content.textContent = text;
  row.append(heading, content);
  transcript.append(row);
  if (transcript.childElementCount > 40) transcript.firstElementChild.remove();
  transcript.scrollTop = transcript.scrollHeight;
}

function stop() {
  active?.abort();
}

function reset() {
  stop();
  history = [];
  pending = null;
  preview.textContent = "";
  transcript.replaceChildren();
  prompt.value = "";
  updateControls();
}

for (const [value, entry] of Object.entries(CHAT_PROVIDERS)) provider.add(new Option(entry.label, value));
function settingsConfig(requireModel = true) {
  return providerConfig({
    provider: provider.value,
    model: model.value.trim(),
    key: key.value.trim(),
    endpoint: endpoint.value.trim(),
  }, requireModel);
}

function activateConfig(next) {
  reset();
  config = next;
  key.value = "";
  get("chatConnection").textContent = CHAT_PROVIDERS[next.provider].label + " · " + next.model;
  get("chatSettingsStatus").textContent = "Configurazione attiva per questo pannello.";
  status.textContent = "Pronta.";
  updateControls();
}

function resetModels() {
  loadingModels?.abort();
  get("chatModelList").replaceChildren();
}

provider.addEventListener("change", () => {
  get("chatEndpointLabel").hidden = provider.value !== "compatible";
  get("chatLoadModels").hidden = Boolean(CHAT_PROVIDERS[provider.value].manualModels);
  get("chatSettingsStatus").textContent = CHAT_PROVIDERS[provider.value].manualModels
    ? "Questo endpoint richiede l’ID del modello. Copialo dal catalogo del provider." : "";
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
  const deadline = setTimeout(() => controller.abort(), 20_000);
  try {
    const draft = settingsConfig(false);
    settingsStatus.textContent = "Caricamento dei modelli disponibili…";
    const models = await listModels(draft, controller.signal);
    if (controller.signal.aborted) return;
    get("chatModelList").replaceChildren(...models.map(({id, label}) => new Option(label, id)));
    if (models.length === 1 && !model.value.trim()) {
      model.value = models[0].id;
      activateConfig(settingsConfig());
      return;
    }
    settingsStatus.textContent = models.length ? models.length + " modelli disponibili. Scegline uno oppure inserisci un ID." :
      "Catalogo vuoto. Inserisci l’ID di un modello abilitato alla chat.";
    model.focus();
  } catch {
    if (!controller.signal.aborted) settingsStatus.textContent =
      "Caricamento non riuscito. Controlla chiave ed endpoint oppure inserisci l’ID manualmente.";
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
  resetModels();
  key.value = "";
  reset();
  get("chatConnection").textContent = "Provider da configurare";
  get("chatSettingsStatus").textContent = "Chiave rimossa dalla sessione.";
  status.textContent = "";
});
get("chatClear").addEventListener("click", () => {
  reset();
  status.textContent = "Conversazione svuotata.";
});
get("chatStop").addEventListener("click", stop);

async function ask(messages, approved = null) {
  const turn = new AbortController();
  const using = config;
  active = turn;
  const deadline = setTimeout(() => turn.abort(), 50_000);
  updateControls();
  status.textContent = "In attesa del modello…";
  try {
    const reply = await sendChat(using, messages, approved, turn.signal, fetch, get("chatTools").checked);
    if (turn.signal.aborted) return;
    if (reply.tool) {
      // The worker is called only to build the local preview. The provider
      // receives the preview solely from the explicit Share handler below.
      const audit = await chrome.runtime.sendMessage({ type: "panel_chat_page_health" }).catch(() => null);
      if (turn.signal.aborted) return;
      if (!audit?.ok) {
        history = messages;
        status.textContent = "Diagnosi non disponibile sulla scheda attiva. Apri una scheda web personale e riprova.";
        return;
      }
      pending = { id: reply.tool.id, result: audit.result };
      preview.textContent = JSON.stringify(audit.result, null, 2);
    }
    history = [...messages, ...(reply.text ? [{ role: "assistant", content: reply.text }] : [])];
    line("Assistente", reply.text);
    status.textContent = pending ? "Il modello ha richiesto la diagnosi pagina." : "Risposta completata.";
  } catch (error) {
    if (using === config) status.textContent = turn.signal.aborted ? "Richiesta interrotta o scaduta." :
      (/^Il provider ha restituito HTTP \d{3}\.$/.test(error?.message) ? error.message :
      "Risposta non disponibile. Controlla chiave, modello e supporto agli strumenti del provider.");
  } finally {
    clearTimeout(deadline);
    if (active === turn) active = null;
    updateControls();
  }
}

get("chatComposer").addEventListener("submit", event => {
  event.preventDefault();
  const text = prompt.value.trim();
  if (!config || !text || active || pending) return;
  if (text.includes(config.key)) {
    status.textContent = "Rimuovi la chiave API dal messaggio.";
    return;
  }
  prompt.value = "";
  line("Tu", text);
  void ask([...history.slice(-15), { role: "user", content: text }]);
});
get("chatShare").addEventListener("click", () => {
  if (!config || !pending || active) return;
  const approved = pending;
  pending = null;
  preview.textContent = "";
  void ask(history.at(-1)?.role === "assistant" ? history.slice(0, -1) : history, approved);
});
get("chatSkip").addEventListener("click", () => {
  pending = null;
  preview.textContent = "";
  status.textContent = "Metriche non condivise.";
  updateControls();
});
window.addEventListener("pagehide", () => { stop(); loadingModels?.abort(); });
updateControls();
