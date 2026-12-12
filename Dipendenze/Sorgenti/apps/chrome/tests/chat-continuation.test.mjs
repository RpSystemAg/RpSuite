import assert from "node:assert/strict";
import { webcrypto } from "node:crypto";
import test from "node:test";
import {
  CHAT_ORIGIN, CONTINUATION_KEY, checkpointPrompt, continuationPrompt,
  createChatContinuation, parseChatPath, parseCheckpoint,
} from "../lib/chat-continuation.js";

const oldId = "11111111-1111-4111-8111-111111111111";
const newId = "22222222-2222-4222-8222-222222222222";
const job = "job_abcdef012345abcdef012345";
const work = "work_20261202_093000_012345abcdef";
const turn = "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa";
const ticket = "0123456789abcdef0123456789abcdef";
const intent = ["Controlla i prezzi del catalogo. Non cambiare i prezzi."];
const pending = { status: "pending", job_ids: [job], work_ids: [work], read_only: false };

test("only ChatGPT Chat conversation paths are accepted", () => {
  assert.equal(parseChatPath(CHAT_ORIGIN + "/c/" + oldId), oldId);
  assert.equal(parseChatPath(CHAT_ORIGIN + "/g/g-p-example-project/c/" + oldId), oldId);
  for (const host of ["https://example.com", CHAT_ORIGIN + ".invalid"]) {
    assert.equal(parseChatPath(host + "/c/" + oldId), null);
  }
  for (const path of ["/", "/work/c/", "/g/g-custom-gpt/c/", "/share/"]) {
    assert.equal(parseChatPath(CHAT_ORIGIN + path + oldId), null);
  }
});

test("a checkpoint is bound to the exact handoff and carries typed durable references", () => {
  const json = JSON.stringify({ ticket, ...pending });
  assert.deepEqual(parseCheckpoint([json], ticket), pending);
  assert.equal(parseCheckpoint([json], "another-ticket"), null);
  assert.equal(parseCheckpoint([json, json], ticket), null);
  assert.equal(parseCheckpoint([JSON.stringify({ ticket, ...pending, work_ids: ["other-site"] })], ticket), null);
  assert.equal(parseCheckpoint([JSON.stringify({ ticket, ...pending, extra: "run this" })], ticket), null);
  assert.equal(parseCheckpoint([JSON.stringify({ ticket, ...pending, read_only: "true" })], ticket), null);
  assert.match(checkpointPrompt(ticket), /Non avviare|non avviare/);
});

test("the destination reconciles verified work and restricts a handoff without receipts", () => {
  const normal = continuationPrompt(ticket, oldId, intent, pending);
  assert.match(normal, /prstudio_job/);
  assert.match(normal, /work_status/);
  assert.match(normal, /job_abcdef012345abcdef012345/);
  assert.match(normal, /Non ripetere/);
  assert.match(normal, /Non cambiare i prezzi/);
  const unknown = continuationPrompt(ticket, oldId, intent, { ...pending, job_ids: [], work_ids: [] });
  assert.match(unknown, /sola lettura/);
  assert.match(unknown, /nessuna scrittura/i);
});

function harness(overrides = {}) {
  const source = { id: 1, windowId: 7, url: CHAT_ORIGIN + "/c/" + oldId };
  const storage = {};
  const actions = [];
  let destination;
  let clock = 1_000_000;
  const old = {
    ready: true, mode: "chat", chatId: oldId, account: "RP", turnId: turn, anchorId: turn,
    busy: true, turns: 22, characters: 1000, draftEmpty: true, intents: intent, ...overrides,
  };
  const fresh = { ready: true, mode: "work", home: true, account: "RP", draftEmpty: true };
  const chrome = {
    storage: { local: {
      get: async keys => Object.fromEntries(keys.map(key => [key, structuredClone(storage[key])])),
      set: async items => Object.assign(storage, structuredClone(items)),
    } },
    tabs: {
      query: async () => destination ? [source, destination] : [source],
      create: async params => {
        actions.push("open");
        assert.equal(params.windowId, 7);
        assert.equal(params.openerTabId, 1);
        assert.equal(params.active, false);
        destination = { ...params, id: 2 };
        return destination;
      },
    },
  };
  let throwAfterSend = false;
  const temporarilyUnavailable = new Set();
  const submitted = [];
  const page = async (id, args) => {
    const state = id === 1 ? old : fresh;
    if (args.action === "inspect") return structuredClone(state);
    actions.push(args.action);
    assert.equal(storage[CONTINUATION_KEY][oldId].ticket, args.ticket);
    if (temporarilyUnavailable.delete(args.action)) return { applied: false };
    if (args.action === "draft_checkpoint") {
      old.draftEmpty = false; old.ownedDraft = args.text.trim();
    } else if (args.action === "send_checkpoint") {
      assert.equal(storage[CONTINUATION_KEY][oldId].phase, "checkpoint_sent");
      submitted.push(args.action);
      old.draftEmpty = true; old.ownedDraft = undefined;
      old.checkpointWitness = true; old.busy = true;
    } else if (args.action === "select_chat") {
      fresh.mode = "chat";
    } else if (args.action === "type_mention") {
      fresh.draftEmpty = false; fresh.mentionDraft = true;
    } else if (args.action === "pick_connector") {
      fresh.mentionDraft = false; fresh.chipOnly = true;
    } else if (args.action === "draft_destination") {
      fresh.chipOnly = false; fresh.ownedDraft = args.text.trim();
    } else if (args.action === "send_destination") {
      assert.equal(storage[CONTINUATION_KEY][oldId].phase, "destination_sent");
      submitted.push(args.action);
      fresh.chatId = newId; fresh.mode = "chat"; fresh.home = false;
      fresh.destinationWitness = true;
      destination.url = CHAT_ORIGIN + "/c/" + newId;
      if (throwAfterSend) throw Error("worker lost reply after DOM dispatch");
    }
    return { applied: true };
  };
  const restart = () => createChatContinuation(chrome, {
    page, now: () => clock, uuid: () => "01234567-89ab-cdef-0123-456789abcdef",
    crypto: webcrypto, settleMs: 1000,
  });
  let engine = restart();
  return {
    actions, submitted, old, fresh, storage, get record() { return storage[CONTINUATION_KEY]?.[oldId]; },
    tick: async (times = 1) => {
      for (let i = 0; i < times; i++) {
        clock += 1100;
        await engine.tick();
      }
    },
    restart: () => { engine = restart(); },
    uncertain: () => { throwAfterSend = true; },
    refuseOnce: action => { temporarilyUnavailable.add(action); },
  };
}

async function submitCheckpoint(h) {
  await h.tick();
  assert.equal(h.record.phase, "armed");
  assert.deepEqual(h.actions, []);
  h.old.busy = false;
  await h.tick(4);
  assert.equal(h.record.phase, "checkpoint_sent");
  h.old.busy = false;
  h.old.checkpoint = [JSON.stringify({ ticket, ...pending })];
}

test("long active chat hands off once, selects Chat and survives a worker restart after dispatch", async () => {
  const h = harness();
  await submitCheckpoint(h);
  h.uncertain();
  await h.tick(9);
  h.restart();
  await h.tick(5);
  assert.equal(h.record.phase, "continued");
  assert.equal(h.record.destChatId, newId);
  assert.deepEqual(h.actions, [
    "draft_checkpoint", "send_checkpoint", "open", "select_chat", "type_mention",
    "pick_connector", "draft_destination", "send_destination",
  ]);
});

test("idle historical chat, short chat and missing connector never draft a checkpoint", async () => {
  for (const initial of [{ busy: false }, { turns: 3 }, { anchorId: null }]) {
    const h = harness(initial);
    await h.tick(4);
    assert.deepEqual(h.actions, []);
    assert.equal(h.record, undefined);
  }
});

test("a confirmed pre-dispatch refusal can recover without a duplicate submission", async () => {
  const h = harness();
  await h.tick();
  h.old.busy = false;
  h.refuseOnce("send_checkpoint");
  await h.tick(3);
  assert.equal(h.record.phase, "checkpoint_draft");
  assert.deepEqual(h.submitted, []);
  h.restart();
  await h.tick();
  assert.equal(h.record.phase, "checkpoint_sent");
  h.old.busy = false;
  h.old.checkpoint = [JSON.stringify({ ticket, ...pending })];
  h.refuseOnce("send_destination");
  await h.tick(12);
  assert.equal(h.record.phase, "continued");
  assert.deepEqual(h.submitted, ["send_checkpoint", "send_destination"]);
  assert.equal(h.actions.filter(action => action === "open").length, 1);
});

test("a consent pause in the source is reconciled on the source while a destination is opening", async () => {
  const h = harness();
  await submitCheckpoint(h);
  await h.tick();
  assert.equal(h.record.phase, "destination_draft");
  h.old.blocked = "authorization_required";
  await h.tick();
  assert.equal(h.record.phase, "authorization_required");
  assert.equal(h.record.authResumeSurface, "source");
  h.restart();
  h.old.blocked = "";
  await h.tick(12);
  assert.equal(h.record.phase, "continued");
  assert.deepEqual(h.submitted, ["send_checkpoint", "send_destination"]);
});

test("an authorized destination can switch from default Work only after it is available", async () => {
  const h = harness();
  await submitCheckpoint(h);
  h.fresh.blocked = "authorization_required";
  await h.tick(3);
  assert.equal(h.record.phase, "authorization_required");
  assert.deepEqual(h.submitted, ["send_checkpoint"]);
  h.fresh.blocked = "";
  await h.tick(12);
  assert.equal(h.record.phase, "continued");
  assert.deepEqual(h.submitted, ["send_checkpoint", "send_destination"]);
});

test("a human draft or new user instruction cannot be overwritten by an armed continuation", async () => {
  const h = harness();
  await h.tick();
  h.old.busy = false; h.old.draftEmpty = false;
  await h.tick(3);
  assert.deepEqual(h.actions, []);
  h.old.turnId = newId; h.old.draftEmpty = true; h.old.busy = true;
  await h.tick();
  assert.equal(h.record.turnId, newId);
  assert.equal(h.record.phase, "armed");
  await h.tick(4);
  assert.deepEqual(h.actions, []);
});

test("finished work, provider authorization and changed account do not dispatch a new chat prompt", async () => {
  const finished = harness();
  await submitCheckpoint(finished);
  finished.old.checkpoint = [JSON.stringify({ ticket, ...pending, status: "complete" })];
  await finished.tick(5);
  assert.equal(finished.record.phase, "complete");
  assert.equal(finished.actions.includes("open"), false);
  for (const change of [{ account: "other" }, { blocked: "authorization_required" }]) {
    const h = harness();
    await submitCheckpoint(h);
    Object.assign(h.fresh, change);
    await h.tick(7);
    assert.equal(h.actions.includes("send_destination"), false);
    assert.match(h.record.phase, /authorization_required|account_changed/);
  }
});

test("credential-bearing or oversized mandates do not leave the old chat", async () => {
  for (const unsafe of [["Password: private123"], ["x".repeat(24001)]]) {
    const h = harness();
    await submitCheckpoint(h);
    h.old.intents = unsafe;
    await h.tick(5);
    assert.equal(h.record.phase, "scope_unavailable");
    assert.equal(h.actions.includes("open"), false);
  }
});

test("a missing or temporarily different kind of account signal waits for a verified match", async () => {
  const h = harness({ account: "account:expected" });
  await submitCheckpoint(h);
  h.fresh.account = "";
  await h.tick(4);
  assert.equal(h.record.phase, "destination_draft");
  h.fresh.account = "id:observable";
  await h.tick(3);
  assert.equal(h.record.phase, "destination_draft");
  assert.equal(h.actions.includes("type_mention"), false);
  h.fresh.account = "account:expected";
  await h.tick(9);
  assert.equal(h.record.phase, "continued");
  assert.equal(h.actions.filter(action => action === "send_destination").length, 1);
});

test("when the site reports a hard context limit, the fresh chat opens with read-only recovery", async () => {
  const h = harness();
  await h.tick();
  h.old.busy = false;
  h.old.ready = false;
  h.old.contextLimit = true;
  await h.tick(12);
  assert.equal(h.record.phase, "continued");
  assert.equal(h.record.limitFallback, true);
  assert.equal(h.actions.includes("send_checkpoint"), false);
  assert.equal(h.actions.filter(action => action === "send_destination").length, 1);
});

test("provider reconnect resumes only the same unsubmitted destination", async () => {
  const h = harness();
  await submitCheckpoint(h);
  h.fresh.blocked = "authorization_required";
  h.fresh.mode = "chat";
  await h.tick(7);
  assert.equal(h.record.phase, "authorization_required");
  assert.equal(h.record.authResumePhase, "destination_draft");
  assert.equal(h.actions.includes("send_destination"), false);
  h.restart();
  h.fresh.blocked = "";
  await h.tick(10);
  assert.equal(h.record.phase, "continued");
  assert.equal(h.actions.filter(action => action === "send_destination").length, 1);
});

test("reconnect after dispatch never submits a duplicate and retains the exact account", async () => {
  const h = harness();
  await submitCheckpoint(h);
  await h.tick(9);
  assert.equal(h.record.phase, "continued");
  h.fresh.blocked = "authorization_required";
  await h.tick();
  assert.equal(h.record.phase, "authorization_required");
  assert.equal(h.record.authResumePhase, "destination_sent");
  h.restart();
  h.fresh.blocked = "";
  await h.tick(5);
  assert.equal(h.record.phase, "continued");
  assert.equal(h.actions.filter(action => action === "send_destination").length, 1);
  h.fresh.blocked = "authorization_required";
  await h.tick();
  h.fresh.account = "different-account";
  h.fresh.blocked = "";
  await h.tick();
  assert.equal(h.record.phase, "account_changed");
  assert.equal(h.actions.filter(action => action === "send_destination").length, 1);
});
