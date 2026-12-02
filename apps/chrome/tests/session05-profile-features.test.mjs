import assert from 'node:assert/strict';
import fs from 'node:fs';
import { executeBrowserProfileStep } from '../lib/browser-profile-api.js';
import { compileBrowserCommand, validateCustomSteps } from '../lib/protocol.js';
import { isMutatingStep } from '../lib/policy.js';

const manifest=JSON.parse(fs.readFileSync(new URL('../manifest.json',import.meta.url)));
for(const permission of ['debugger','history','notifications','bookmarks','downloads','nativeMessaging','tabGroups'])assert.ok(manifest.permissions.includes(permission));
assert.deepEqual(manifest.host_permissions, ['http://*/*', 'https://*/*']);
const continuationWatch = manifest.content_scripts.find(script => script.js.includes("chat-continuation-watch.js"));
assert.deepEqual(continuationWatch?.matches, ["https://chatgpt.com/*"]);
assert.ok(!continuationWatch.all_frames && !continuationWatch.match_about_blank);
assert.deepEqual(manifest.content_scripts.filter(script => script !== continuationWatch).flatMap(script => script.matches), manifest.host_permissions);
assert.ok(manifest.background.service_worker);
for(const [family,reads,writes] of [
  ['history',['search','visits'],['add','delete_url']],
  ['bookmarks',['children','get','search'],['create','update','move','remove']],
  ['downloads',['search','status'],['start','pause','resume','cancel']],
]) {
  for(const operation of [...reads,...writes]) {
    const compiled=compileBrowserCommand({domain:'browser',operation:family,facet:operation,args:{}});
    const step=compiled.arguments.steps[0];
    assert.equal(step.type,'profile_'+family);
    assert.equal(isMutatingStep(step),writes.includes(operation));
  }
}
assert.throws(()=>compileBrowserCommand({intent:'browser.history.delete_all'}));
assert.throws(()=>compileBrowserCommand({intent:'browser.bookmarks.remove_tree'}));
let mutationCalls=0;
const api={history:{addUrl:async()=>mutationCalls++,getVisits:async()=>[],search:async query=>{assert.equal(query.maxResults,100);return[];}},downloads:{download:async()=>mutationCalls++},bookmarks:{create:async()=>mutationCalls++}};
await assert.rejects(executeBrowserProfileStep({type:'profile_history',operation:'add',args:{url:'javascript:alert(1)'}},api));
await assert.rejects(executeBrowserProfileStep({type:'profile_bookmarks',operation:'create',args:{title:'X',parentId:'-1'}},api));
await assert.rejects(executeBrowserProfileStep({type:'profile_downloads',operation:'start',args:{url:'https://example.test/a',filename:'../outside'}},api));
assert.equal(mutationCalls,0);
await executeBrowserProfileStep({type:'profile_history',operation:'search',args:{limit:999}},api);
const unknown=await executeBrowserProfileStep({type:'profile_history',operation:'add',args:{url:'https://example.test/'}},api);
assert.equal(unknown.verified,false);
assert.equal(unknown.application_effect_verified,null);
assert.equal(unknown.do_not_repeat_mutation,true);
assert.equal(validateCustomSteps([{type:'profile_history',operation:'search',args:{}}])[0].type,'profile_history');
console.log('Browser permissions/profile operations, validation and unknown write readback: passed');
