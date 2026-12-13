import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
const worker=fs.readFileSync(new URL('../service-worker.js',import.meta.url),'utf8');
const manifest=JSON.parse(fs.readFileSync(new URL('../manifest.json',import.meta.url),'utf8'));
test('native transport files and permission are absent',()=>{
  assert.ok(!manifest.permissions.includes('nativeMessaging'));
  for(const name of ['rp-playwright-extension-bridge.js','local-core-transport.js']) {
    assert.equal(fs.existsSync(new URL('../lib/'+name,import.meta.url)),false);
    assert.ok(!worker.includes(name));
  }
  assert.doesNotMatch(worker,/connectNative\s*\(|sendNativeMessage\s*\(/);
});
