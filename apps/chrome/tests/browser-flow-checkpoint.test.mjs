import assert from "node:assert/strict";
import test from "node:test";
import { createRuntimeState, restoreBrowserFlowResults, resumableState } from "../lib/protocol.js";

const row = index => ({ index, step_digest: "a".repeat(64), result: { tabId: 31 + index, verified: true } });
const committed = {
  last_completed_step: 2,
  last_result: { flow: true, stepCount: 4, results: [row(0), row(1), row(2)], tabId: 33 },
};

test("the complete acknowledged browser prefix and owned tab survive a worker restart", () => {
  const task = { task_uuid: "original", step_index: 3, checkpoint: structuredClone(committed) };
  const state = createRuntimeState(task);
  assert.equal(state.tabId, 33);
  assert.equal(resumableState({ ...state, tabId: 31 }, task).tabId, 33);
  const rows = restoreBrowserFlowResults(state.checkpoint, 4, state.stepIndex);
  rows.push(row(3));
  assert.deepEqual(rows.map(receipt => receipt.index), [0, 1, 2, 3]);
  assert.equal(task.checkpoint.last_result.results.length, 3);
});

test("resume cannot import receipts beyond the acknowledged index or from a different batch length", () => {
  assert.deepEqual(restoreBrowserFlowResults(committed, 4, 2).map(row => row.index), [0, 1]);
  assert.deepEqual(restoreBrowserFlowResults(committed, 5, 3), []);
  const corrupt = structuredClone(committed);
  corrupt.last_result.results.splice(1, 0, row(0));
  assert.deepEqual(restoreBrowserFlowResults(corrupt, 4, 3), []);
  corrupt.last_result.results = [row(1), row(2)];
  assert.deepEqual(restoreBrowserFlowResults(corrupt, 4, 3).map(row => row.index), [1, 2]);
});
