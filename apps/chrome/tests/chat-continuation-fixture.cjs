const assert = require("node:assert/strict");

const connector = "asdk_app_6ab38de1c10081919a7bd5e4bc68d984";
const cases = {
  pending: "11111111-1111-4111-8111-111111111111",
  complete: "22222222-2222-4222-8222-222222222222",
  blocked: "33333333-3333-4333-8333-333333333333",
};
const destId = "55555555-5555-4555-8555-555555555555";
const userId = "66666666-6666-4666-8666-666666666666";
const job = "job_abcdef012345abcdef012345";
const work = "work_20261202_093000_012345abcdef";

function fixturePage(data) {
  const { connector, destId, userId, job, work, type } = data;
  const editor = document.querySelector("[contenteditable]");
  const region = document.querySelector('[aria-label="Conversazione"]');
  const form = editor.closest("form");
  const send = form.querySelector('button[aria-label="Invia"]');
  const picker = document.querySelector("#picker");
  const profile = document.querySelector("#fixture-profile");
  const profileMenu = document.querySelector("#fixture-profile-menu");
  const accountMenu = document.querySelector("#fixture-account-menu");
  const currentAccount = document.querySelector("#fixture-account");
  const active = type !== "destination";
  let submissions = 0;
  let picked = "";
  let selectChat = 0;
  let temporarySendRefusal = 0;
  profile.onkeydown = event => {
    if (event.key !== "ArrowDown") return;
    if (!temporarySendRefusal && ((type === "pending" && editor.innerText.startsWith("RPSUITE-CHECKPOINT "))
        || (type === "destination" && editor.innerText.includes("RPSUITE-RIPRESA ")))) {
      temporarySendRefusal++;
      send.disabled = true;
      setTimeout(() => { send.disabled = !editor.innerText.trim(); }, 600);
    }
    profile.setAttribute("aria-expanded", "true");
    profileMenu.hidden = false;
  };
  currentAccount.onkeydown = event => {
    if (event.key === "ArrowRight") accountMenu.hidden = false;
  };
  profileMenu.onkeydown = event => {
    if (event.key !== "Escape") return;
    profile.setAttribute("aria-expanded", "false");
    profileMenu.hidden = true;
    accountMenu.hidden = true;
  };
  accountMenu.onkeydown = event => { if (event.key === "Escape") accountMenu.hidden = true; };

  function user(id, text, withConnector) {
    const turn = document.createElement("div");
    turn.setAttribute("data-chatgpt-search-unit-key", id + ":0:user");
    turn.setAttribute("data-chatgpt-search-message-ids", id);
    const body = document.createElement("div");
    body.setAttribute("data-markdown-text-tone", "user-message");
    body.style.whiteSpace = "pre-wrap";
    if (withConnector) {
      const link = document.createElement("a");
      link.href = "/plugins/plugin_" + connector;
      const badge = document.createElement("span");
      badge.setAttribute("data-prompt-link-href", "app://" + connector);
      badge.textContent = "RpConnector";
      link.append(badge);
      body.append(link, " ");
    }
    body.append(text);
    turn.append(body);
    region.append(turn);
  }

  function answer(text, asCode) {
    const turn = document.createElement("div");
    turn.setAttribute("data-chatgpt-assistant-response", "");
    turn.setAttribute("data-final-response", "");
    const body = document.createElement("div");
    body.setAttribute("data-response-body", "");
    if (asCode) {
      const pre = document.createElement("div");
      pre.setAttribute("data-code-block", "");
      const code = document.createElement("code");
      code.textContent = text;
      code.style.whiteSpace = "pre";
      pre.append(code);
      body.append(pre);
    } else {
      body.textContent = text;
    }
    turn.append(body);
    region.append(turn);
  }

  if (active) {
    user(userId, "Continua il controllo in sola lettura. SKU Ω e prezzo 10,20 €. Conserva il nome listino  finale.csv.", true);
    answer("Verifica del catalogo. ".repeat(1740), false);
  }
  document.querySelector("#finish").onclick = () => {
    form.querySelector('button[aria-label="Interrompi"]')?.remove();
  };
  document.querySelector("#chat").onclick = () => {
    selectChat++;
    document.querySelector("#chat").setAttribute("aria-pressed", "true");
    document.querySelector("#work").setAttribute("aria-pressed", "false");
  };
  editor.addEventListener("input", () => {
    picker.hidden = editor.innerText.trim() !== "@RpConnector";
    send.disabled = !editor.innerText.trim();
  });
  for (const button of picker.querySelectorAll("button")) {
    button.onclick = () => {
      picked = button.dataset.pluginImpressionId;
      const chip = document.createElement("span");
      chip.setAttribute("app-mention-path", "app://" + picked);
      chip.contentEditable = "false";
      chip.textContent = "RpConnector";
      const line = document.createElement("p");
      line.append(chip, "\u00a0");
      editor.replaceChildren(line);
      picker.hidden = true;
    };
  }
  form.addEventListener("submit", event => {
    event.preventDefault();
    submissions++;
    const text = editor.innerText.trim();
    editor.innerHTML = "<p><br></p>";
    send.disabled = true;
    if (active) {
      user("77777777-7777-4777-8777-777777777777", text, false);
      const ticket = /^RPSUITE-CHECKPOINT ([a-f0-9]{32})/.exec(text)?.[1];
      if (ticket) {
        answer(JSON.stringify({ ticket, status: type, job_ids: [job], work_ids: [work], read_only: true }, null, 2), true);
      }
    } else {
      history.pushState({}, "", "/c/" + destId);
      user(userId, text.replace(/^RpConnector\s+/, ""), picked === connector);
    }
  });
  window.fixture = () => ({ submissions, picked, selectChat, temporarySendRefusal,
    mode: document.querySelector("#chat").getAttribute("aria-pressed") });
}

function respond(request, response) {
  const path = new URL(request.url, "http://localhost").pathname;
  const type = path === "/" ? "destination" : Object.keys(cases).find(key => path === "/c/" + cases[key]);
  if (!type) { response.writeHead(404); response.end(); return; }
  const isDestination = type === "destination";
  response.setHeader("Content-Type", "text/html; charset=utf-8");
  response.end(`<!doctype html><meta charset="utf-8"><title>RpSuite isolated Chat fixture</title>
<button id="fixture-profile" type="button" aria-haspopup="menu" aria-label="Apri menu del profilo"
 aria-expanded="false" aria-controls="fixture-profile-menu">RP</button>
<div role="menu" id="fixture-profile-menu" hidden>
  <button type="button" role="menuitem" id="fixture-account" aria-haspopup="menu" aria-controls="fixture-account-menu">RP</button>
</div>
<div role="menu" id="fixture-account-menu" hidden>
  <button type="button" role="menuitem">rp-fixture@example.test</button>
  <button type="button" role="menuitem" aria-current="true">Personale</button>
</div>
<main>
<div role="group" aria-label="Modalità composer">
<button type="button" id="chat" aria-pressed="${!isDestination}">Chat</button>
<button type="button" id="work" aria-pressed="${isDestination}">Work</button></div>
<button type="button" id="finish">Termina risposta di prova</button>
<section role="region" aria-label="Conversazione"></section>
<form><div role="textbox" aria-label="Chiedi a ChatGPT" contenteditable="true" style="white-space:pre-wrap"><p><br></p></div>
${isDestination ? "" : '<button type="button" aria-label="Interrompi">■</button>'}
<button aria-label="Invia" disabled>Invia</button></form>
<div id="picker" hidden>
<button data-plugin-impression-id="wrong"><span>RpConnector</span><span>App diversa</span></button>
<button data-plugin-impression-id="${connector}"><span>RpConnector</span><span>App corretta</span></button>
</div></main>
<script>(${fixturePage.toString()})(${JSON.stringify({ connector, destId, userId, job, work, type })})</script>`);
}

async function checkContinuation({ check, worker, url, wait }) {
  const origin = new URL(url).origin;
  const get = async chatId => worker.evaluate(async chatId => (await chrome.storage.local.get("rpChatContinuations")).rpChatContinuations?.[chatId], chatId);
  const until = async (label, read, timeout = 40_000) => {
    const start = Date.now();
    while (Date.now() - start < timeout) {
      const result = await read();
      if (result) return result;
      await wait(250);
    }
    throw Error("No browser witness for " + label);
  };
  async function begin(type) {
    const chatId = cases[type];
    const { id } = await worker.evaluate(async address => chrome.tabs.create({ url: address }), origin + "/c/" + chatId);
    await until("armed " + type, async () => (await get(chatId))?.phase === "armed");
    await worker.evaluate(async id => chrome.scripting.executeScript({
      target: { tabId: id }, func: () => document.querySelector("#finish").click(),
    }), id);
    return { chatId, id };
  }
  async function probe(id) {
    return worker.evaluate(async id => (await chrome.scripting.executeScript({
      target: { tabId: id }, world: "MAIN", func: () => ({
        ...window.fixture(), text: document.querySelector('[aria-label="Conversazione"]').innerText,
      }),
    }))[0].result, id);
  }
  await check("MV3 recovers pre-dispatch refusals and submits Unicode content once to the exact app in Chat", async () => {
    const { chatId, id } = await begin("pending");
    const continuation = await until("continuation sent", async () => {
      const record = await get(chatId);
      if (record?.phase === "continued") return record;
      if (record?.phase === "draft_changed" && record.destTabId) {
        const draft = await worker.evaluate(async id => (await chrome.scripting.executeScript({
          target: { tabId: id }, func: () => document.querySelector("[contenteditable]").innerText,
        }))[0].result, record.destTabId);
        assert.fail("Unrecognized fixture draft: " + JSON.stringify(draft));
      }
      assert.ok(!["account_changed", "superseded", "draft_changed", "checkpoint_unavailable", "destination_unavailable"].includes(record?.phase), JSON.stringify(record));
    });
    const old = await probe(id);
    const fresh = await probe(continuation.destTabId);
    assert.match(continuation.account, /^account:[a-f0-9]{64}$/);
    assert.equal(old.temporarySendRefusal, 1);
    assert.equal(fresh.temporarySendRefusal, 1);
    assert.equal(old.submissions, 1);
    assert.equal(fresh.selectChat, 1);
    assert.equal(fresh.mode, "true");
    assert.equal(fresh.picked, connector);
    assert.equal(fresh.submissions, 1);
    assert.match(fresh.text, /prstudio_job/);
    assert.match(fresh.text, new RegExp(job));
    assert.match(fresh.text, new RegExp(work));
    assert.match(fresh.text, /SKU Ω e prezzo 10,20 €/);
    const request = fresh.text.split("\n").find(line => line.startsWith("RPSUITE-RICHIESTE "));
    assert.match(JSON.parse(request.slice("RPSUITE-RICHIESTE ".length))[0], /listino  finale\.csv/);
  });
  for (const type of ["complete", "blocked"]) {
    await check("MV3 does not open a new chat for " + type + " work", async () => {
      const { chatId, id } = await begin(type);
      await until("checkpoint " + type, async () => (await get(chatId))?.phase === type);
      assert.equal((await get(chatId)).destTabId, undefined);
      assert.equal((await probe(id)).submissions, 1);
    });
  }
}

module.exports = { respond, checkContinuation };
