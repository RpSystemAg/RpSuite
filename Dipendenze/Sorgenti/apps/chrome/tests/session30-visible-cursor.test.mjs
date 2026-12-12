import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {join,dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
const root=join(dirname(fileURLToPath(import.meta.url)),'..');
const worker=readFileSync(join(root,'service-worker.js'),'utf8');
const painter=readFileSync(join(root,'lib/agent-cursor.js'),'utf8');

test('S30: input is dispatched by CDP before visual arrow without DOM-click substitutes',()=>{
 assert.match(worker,/await debuggerCommandWithTimeout\(tabId, command.method/);
 const dispatchIndex=worker.indexOf('await debuggerCommandWithTimeout(tabId, command.method');
 const painterIndex=worker.indexOf('await paintAgentCursor(tabId, command.params?.x');
 assert.ok(dispatchIndex>0 && painterIndex>dispatchIndex);
 assert.match(worker,/func: agentCursorPainter,/);
 assert.match(painter,/createElementNS\("http:\/\/www.w3.org\/2000\/svg", "svg"\)/);
 assert.match(painter,/pointer-events:none/);
 const executable=painter.slice(painter.indexOf('export function agentCursorPainter'),painter.indexOf('export function isDrawablePoint'));
 assert.doesNotMatch(executable,/(?:\.click\(\)|dispatchEvent\()/);
});
test('S30: screenshot hides visual cursor and restricted-origin fallback does not obstruct input',()=>{
 assert.match(worker,/await hideAgentCursor\(tabId\)/);
 assert.match(worker,/args: \[0, 0, "hide", CURSOR_ELEMENT_ID\]/);
 assert.match(worker,/Overlay\.highlightRect/);
 assert.match(worker,/catch \{ \/\* never alter the result of the actual mouse event \*\/ \}/);
});
