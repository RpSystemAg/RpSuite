// chrome.scripting serializes this function into the isolated world. Keep all
// DOM inspection and the final preconditions here, in the same JavaScript turn.
export async function inspectChatPage(origin, connectorId, request) {
  if (location.origin !== origin || window !== window.top) return null;
  const normalize = value => String(value ?? "").replace(/\s+/gu, " ").trim();
  const comparable = value => String(value ?? "").replace(/\r\n?/g, "\n").replace(/\u00a0/g, " ")
    .replace(/ *\n[ \n]*/g, "\n").trim();
  const visible = node => Boolean(node?.isConnected && node.getClientRects().length && getComputedStyle(node).visibility === "visible");
  const label = node => normalize(node.getAttribute("aria-label") || node.innerText);
  const clickable = node => visible(node) && !node.disabled && node.getAttribute("aria-disabled") !== "true";
  const path = location.pathname;
  const chatId = /^\/(?:g\/g-p-[a-zA-Z0-9_-]+\/)?c\/([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})\/?$/.exec(path)?.[1] ?? null;
  const home = path === "/";
  if (!home && !chatId) return null;
  const editor = [...document.querySelectorAll('#prompt-textarea[contenteditable="true"], form [role="textbox"][contenteditable="true"]')].find(visible);
  const composer = editor?.closest("form");
  const profile = [...document.querySelectorAll('[data-testid="profile-button"],button[aria-haspopup="menu"]')]
    .find(node => visible(node) && (node.getAttribute("data-testid") === "profile-button"
      || /^(?:open profile menu|apri menu del profilo|profile menu|menu del profilo)$/i.test(label(node))));
  const profileReady = clickable(profile);
  const accountCacheKey = Symbol.for("rpsuite.chat-account-witness");
  async function accountWitness() {
    if (!profileReady) return "";
    const encode = async (type, identity) => {
      const digest = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(identity));
      return type + ":" + Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, "0")).join("");
    };
    const accountId = profile.getAttribute("data-account-id");
    if (accountId && /^[a-z\d][a-z\d_-]{7,127}$/i.test(accountId)) return encode("id", accountId);
    if (!request.requireAccount && request.action === "inspect") return "";
    const fresh = request.action !== "inspect";
    const cached = window[accountCacheKey];
    if (!fresh && cached?.profile === profile && Date.now() - cached.at < 5000) return cached.witness;
    if (profile.getAttribute("aria-expanded") === "true"
        || [...document.querySelectorAll('[role="menu"],[role="dialog"]')].some(visible)) return "";
    const active = document.activeElement;
    const key = (node, value) => node.dispatchEvent(new KeyboardEvent("keydown", {
      key: value, code: value, bubbles: true, cancelable: true,
    }));
    const controlledMenu = controller => {
      const id = controller?.getAttribute("aria-controls");
      const menu = id && document.getElementById(id);
      return menu?.getAttribute("role") === "menu" && visible(menu) ? menu : null;
    };
    const awaitMenu = async controller => {
      for (let attempt = 0; attempt < 12; attempt++) {
        const menu = controlledMenu(controller);
        if (menu) return menu;
        await new Promise(resolve => setTimeout(resolve, 25));
      }
      return null;
    };
    let panel, submenu;
    try {
      key(profile, "ArrowDown");
      panel = await awaitMenu(profile);
      const accountMenu = panel && [...panel.querySelectorAll('[role="menuitem"]')].find(visible);
      if (accountMenu?.getAttribute("aria-haspopup") !== "menu") return "";
      key(accountMenu, "ArrowRight");
      submenu = await awaitMenu(accountMenu);
      if (!submenu) return "";
      const items = [...submenu.querySelectorAll('[role="menuitem"],[role="menuitemradio"]')].filter(visible);
      const email = normalize(items[0]?.innerText).match(/[a-z\d.!#$%&'*+/=?^_`{|}~-]+@[a-z\d.-]+\.[a-z]{2,}/ig);
      const workspaces = items.filter(item => item.getAttribute("aria-current") === "true" || item.getAttribute("aria-checked") === "true");
      if (email?.length !== 1 || workspaces.length > 1 || !profile.isConnected || location.pathname !== path) return "";
      const workspace = normalize(workspaces[0]?.innerText);
      const witness = await encode("account", JSON.stringify([email[0].toLowerCase(), workspace]));
      window[accountCacheKey] = { profile, at: Date.now(), witness };
      return witness;
    } finally {
      if (visible(submenu)) key(submenu, "Escape");
      if (visible(panel)) key(panel, "Escape");
      if (active?.isConnected && (document.activeElement === profile
          || panel?.contains(document.activeElement) || submenu?.contains(document.activeElement))) {
        active.focus({ preventScroll: true });
      }
    }
  }
  const account = await accountWitness();
  if (location.pathname !== path || (profileReady && !profile.isConnected)) return null;
  const modes = [...document.querySelectorAll('[role="group"][aria-label]')]
    .find(node => visible(node) && /^(?:modalità composer|composer mode)$/i.test(label(node)));
  const modeButton = name => [...modes?.querySelectorAll("button[aria-pressed]") ?? []]
    .find(node => visible(node) && label(node).toLowerCase() === name);
  const chatButton = modeButton("chat");
  const workButton = modeButton("work");
  const mode = chatButton?.getAttribute("aria-pressed") === "true" ? "chat"
    : workButton?.getAttribute("aria-pressed") === "true" ? "work"
      : !modes && (chatId || editor?.id === "prompt-textarea") ? "chat" : "unknown";
  const temporary = new URLSearchParams(location.search).has("temporary-chat")
    || [...document.querySelectorAll("button[aria-label]")].some(node => visible(node)
      && /(?:temporary chat|chat temporanea)/i.test(label(node))
      && (node.getAttribute("aria-pressed") === "true" || node.getAttribute("data-state") === "on"
        || /^(?:turn off|disable|disattiva)/i.test(label(node))));
  const scope = document.querySelector('[role="region"][aria-label="Conversazione"],[role="region"][aria-label="Conversation"]')
    || document.querySelector("main");
  const ready = Boolean(visible(editor) && composer && profileReady && !temporary
    && !editor.matches('[aria-disabled="true"],[id="pending-home-input"]')
    && (home || scope));
  const busy = [...composer?.querySelectorAll("button") ?? []].some(node => visible(node)
    && (node.getAttribute("data-testid") === "stop-button"
      || /^(?:stop|stop generating|stop response|interrompi|interrompi (?:generazione|risposta|elaborazione))$/i.test(label(node))))
    || Boolean(scope?.querySelector('[data-is-streaming="true"]'));
  const send = [...composer?.querySelectorAll("button") ?? []].find(node => clickable(node)
    && (node.getAttribute("data-testid") === "send-button" || /^(?:invia|send|send prompt|invia messaggio)$/i.test(label(node))));
  const pendingAttachment = [...composer?.querySelectorAll('button,[role="button"],input[type="file"]') ?? []].some(node =>
    Boolean(node.matches('input[type="file"]') && node.files?.length) || (visible(node)
      && /^(?:remove|rimuovi|elimina) (?:file|attachment|allegato|image|immagine|upload|photo|foto|.+\.[a-z0-9]{2,6})\b/i.test(label(node))));
  const blocked = [...scope?.querySelectorAll('button,a,[role="button"]') ?? [],
    ...document.querySelectorAll('[role="dialog"] button')]
    .some(node => visible(node) && /^(?:autorizza|authorize|allow|collega|connect)(?: l[’']app)?\s+@?rpconnector(?:[.!])?$/i.test(label(node)))
    ? "authorization_required" : "";
  const contextLimit = Boolean(profileReady && !temporary && [...document.querySelectorAll('[role="alert"]')]
    .some(node => visible(node) && /(?:maximum length for (?:this|the) conversation|(?:this )?conversation (?:is|has become) too long|raggiunt[oa] (?:la )?lunghezza massima)/i.test(node.innerText)));

  const appPath = "app://" + connectorId;
  const appHref = "/plugins/plugin_" + connectorId;
  const chipSelector = '[app-mention-path="' + appPath + '"],[data-prompt-link-href="' + appPath + '"]';
  const linkSelector = 'a[href="' + appHref + '"],a[href="' + origin + appHref + '"]';
  const connectorLink = node => [...node?.querySelectorAll(linkSelector) ?? []]
    .some(link => visible(link) && link.querySelector(chipSelector)
      && normalize(link.innerText).replace(/^@/u, "").toLowerCase() === "rpconnector");
  const chip = editor?.querySelector(chipSelector);
  const chipText = normalize(chip?.innerText);
  const editorText = comparable(editor?.innerText);
  const chipOnly = Boolean(chip && chipText.toLowerCase() === "rpconnector" && editorText === chipText);
  const draftEmpty = Boolean(editor && !editorText && !pendingAttachment && !editor.querySelector('[contenteditable="false"],img,video'));
  const mentionDraft = !chip && editorText === "@RpConnector";
  const draftBody = chip && editorText.startsWith(chipText) ? editorText.slice(chipText.length).trimStart() : editorText;
  const sourceMarker = "RPSUITE-CHECKPOINT " + request.ticket;
  const destinationMarker = "RPSUITE-RIPRESA " + request.ticket;
  const ownedDraft = draftBody.split("\n", 1)[0] === (request.destination ? destinationMarker : sourceMarker)
    ? draftBody : undefined;

  const currentUnits = '[data-chatgpt-search-unit-key$=":user"],[data-chatgpt-assistant-response]';
  const legacyUnits = '[data-message-author-role="user"],[data-message-author-role="assistant"]';
  const candidates = chatId ? [...scope?.querySelectorAll(currentUnits) ?? []] : [];
  const units = candidates.length ? candidates : chatId ? [...scope?.querySelectorAll(legacyUnits) ?? []] : [];
  const userTurn = unit => unit.matches('[data-chatgpt-search-unit-key$=":user"],[data-message-author-role="user"]');
  const messageId = unit => unit?.getAttribute("data-message-id")
    || unit?.getAttribute("data-chatgpt-search-message-ids")?.split(" ", 1)[0] || null;
  const messageBody = unit => unit?.querySelector('[data-markdown-text-tone="user-message"],[data-response-body]')
    || unit?.querySelector(".whitespace-pre-wrap,.markdown") || unit;
  const messageText = unit => (messageBody(unit)?.innerText || "").trim();
  const withoutMention = text => text.replace(/^\s*@?RpConnector(?:\s+|$)/i, "");
  const users = units.filter(userTurn);
  const last = users.at(-1);
  const lastText = messageText(last);
  const turnId = messageId(last);
  const stopAt = request.turnId ? users.findIndex(unit => messageId(unit) === request.turnId) : users.length - 1;
  let anchor = null;
  for (let index = stopAt; index >= 0; index--) {
    const unit = users[index];
    if (connectorLink(unit)) {
      anchor = unit;
      break;
    }
    if (unit.querySelector('a[href^="/plugins/"],a[href^="' + origin + '/plugins/"],[app-mention-path]')) break;
  }
  const anchorId = messageId(anchor);
  const anchorText = anchor ? withoutMention(messageText(anchor)) : "";
  const inherited = Boolean(request.inheritedTicket && anchorText.startsWith("RPSUITE-RIPRESA " + request.inheritedTicket + "\n"));
  const controlTurn = /^RPSUITE-(?:CHECKPOINT|RIPRESA) [a-f0-9]{32}(?:\s|$)/u.test(withoutMention(lastText));
  const checkpointWitness = Boolean(request.source && stopAt >= 0 && last !== users[stopAt]
    && users[stopAt + 1] === last && request.checkpointText
    && comparable(lastText) === comparable(request.checkpointText));
  const destinationWitness = Boolean(request.destination && chatId && !path.includes("/g/")
    && users.length >= 1 && connectorLink(users[0])
    && normalize(withoutMention(messageText(users[0]))).startsWith(destinationMarker + " "));
  let checkpoint;
  if (checkpointWitness && !busy) {
    const latestAnswer = units.slice(units.indexOf(last) + 1).filter(unit => !userTurn(unit)).at(-1);
    if (latestAnswer) {
      const answer = messageBody(latestAnswer);
      const code = [...answer.querySelectorAll("pre code,[data-code-block] code")].map(node => node.innerText.trim())
        .filter(value => value.length <= 2400);
      const plain = answer.innerText.trim();
      checkpoint = code.length ? code : plain.startsWith("{") && plain.length <= 2400 ? [plain] : [];
    }
  }
  let intents;
  if (request.source && anchor && stopAt >= 0 && anchorId === request.anchorId) {
    const first = users.indexOf(anchor);
    const messages = users.slice(first, stopAt + 1);
    const ownPrompts = messages.map(unit => connectorLink(unit) ? withoutMention(messageText(unit)) : messageText(unit));
    if (inherited) {
      const original = anchorText.split("\n").find(line => line.startsWith("RPSUITE-RICHIESTE "));
      try {
        const parsed = JSON.parse(original.slice("RPSUITE-RICHIESTE ".length));
        if (Array.isArray(parsed)) ownPrompts.splice(0, 1, ...parsed);
      } catch {
        ownPrompts.length = 0;
      }
    } else if (anchorText.startsWith("RPSUITE-RIPRESA ")) {
      // Only a handoff witnessed and tracked by this extension can import
      // a previous source mandate.
      ownPrompts.length = 0;
    }
    intents = ownPrompts.filter(value => typeof value === "string" && value.trim()
      && !/^RPSUITE-(?:CHECKPOINT|RIPRESA) [a-f0-9]{32}(?:\s|$)/u.test(value));
  }

  if (request.action === "inspect") {
    let characters = 0;
    for (const unit of units) {
      characters += messageBody(unit)?.textContent?.length ?? 0;
      if (characters >= 36_000) break;
    }
    return {
      home, chatId, mode, account, ready, busy, blocked, contextLimit, draftEmpty, mentionDraft, chipOnly, ownedDraft,
      turnId, anchorId, inherited, controlTurn, turns: users.length, characters,
      checkpointWitness, destinationWitness, checkpoint, intents,
    };
  }

  function insert(value) {
    editor.focus();
    const selection = window.getSelection();
    const range = document.createRange();
    const lastBlock = editor.lastElementChild;
    range.selectNodeContents(lastBlock?.matches("p,div") ? lastBlock : editor);
    range.collapse(false);
    selection.removeAllRanges();
    selection.addRange(range);
    return document.execCommand("insertText", false, value);
  }

  if (!ready || busy || blocked || pendingAttachment || !account || account !== request.account) return { applied: false };
  if (request.source) {
    if (chatId !== request.chatId || mode !== "chat" || turnId !== request.turnId || anchorId !== request.anchorId) return { applied: false };
    if (request.action === "draft_checkpoint" && draftEmpty) return { applied: insert(request.text) };
    if (request.action === "send_checkpoint" && !chip && ownedDraft === comparable(request.text) && send) {
      send.click();
      return { applied: true };
    }
  }
  if (request.destination && home) {
    if (request.action === "select_chat" && mode === "work" && draftEmpty && clickable(chatButton)) {
      chatButton.click();
      return { applied: true };
    }
    if (mode !== "chat") return { applied: false };
    if (request.action === "type_mention" && draftEmpty) return { applied: insert("@RpConnector") };
    if (request.action === "pick_connector" && mentionDraft) {
      const picker = [...document.querySelectorAll('button[data-plugin-impression-id="' + connectorId + '"]')]
        .filter(node => clickable(node) && [...node.querySelectorAll("span")]
          .some(item => normalize(item.innerText) === "RpConnector"));
      if (picker.length === 1) {
        picker[0].click();
        return { applied: true };
      }
    }
    if (request.action === "draft_destination" && chipOnly) return { applied: insert(" " + request.text) };
    if (request.action === "send_destination" && chip && ownedDraft === comparable(request.text) && send) {
      send.click();
      return { applied: true };
    }
  }
  return { applied: false };
}
