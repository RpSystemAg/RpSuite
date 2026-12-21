import test from "node:test";
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { fileURLToPath } from "node:url";

test("RpConnector chat contract matrix",()=>{
  const output=execFileSync(process.execPath,[fileURLToPath(new URL("./panel-parity-harness.mjs",import.meta.url))],{
    encoding:"utf8",maxBuffer:2_000_000,timeout:30000,
  });
  const matrix=JSON.parse(output);
  assert.equal(matrix.length,105);
  assert.equal(matrix.filter(row=>row.result==="expected_url_mismatch").length,15);
  assert.equal(matrix.filter(row=>row.result==="fixture_pass").length,90);
});
