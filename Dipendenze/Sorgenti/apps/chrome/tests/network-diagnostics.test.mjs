import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { webcrypto } from 'node:crypto';
import { originBindingDecision } from '../lib/origin-safety.js';
import { isNetworkStreamEvent, startConnectionObservation } from '../lib/network-diagnostics.js';

test('resource inventory reports loaded same-origin CSS without authorizing any stylesheet content read', async () => {
  const source = readFileSync(new URL('../service-worker.js', import.meta.url), 'utf8');
  const section = (start, end) => {
    const from = source.indexOf(start), to = source.indexOf(end, from);
    assert.ok(from >= 0 && to > from);
    return source.slice(from, to);
  };
  const origin = 'https://example.test';
  const css = { type: 'Stylesheet', url: origin + '/style/abc?secret=private#fragment',
    mimeType: 'text/css; charset=utf-8', headers: {cookie:'private'}, body:'private', contentSize:42 };
  const frameTree = { frame:{ id:'root', url:origin }, resources:[
    css, { ...css }, { ...css, url:'https://other.test/foreign' },
    { ...css, url:origin + '/failed', failed:true },
    { ...css, url:origin + '/cancel', canceled:true },
    { ...css, url:origin + '/badmime', mimeType:'text/html' },
    { ...css, url:origin + '/script', type:'Script' },
    { type:'Image', mimeType:'image/png', url: origin + '/icon.png' },
  ], childFrames:[{frame:{id:'other',url:'https://other.test/'},resources:[css]}] };
  let documentKey = 'doc1';
  const commands = [];
  const observe = runInNewContext([
    section('async function sha256Text(', 'async function getBaselines('),
    section('const BROWSER_RESOURCE_CONTENT_TYPES', 'async function observeHeapUsage('),
    'observeBrowserResources',
  ].join('\n'), {
    URL, TextEncoder, crypto: webcrypto, originBindingDecision,
    currentCdpDocumentIdentity: async () => ({ documentKey }),
    currentTabOrigin: async () => ({ origin }),
    attachDebuggerIfNeeded: async id => assert.equal(id, 7),
    codedError: (code, message) => Object.assign(new Error(message), { code }),
    debuggerCommandWithTimeout: async (id, method) => {
      commands.push(method);
      assert.equal(method, 'Page.getResourceTree');
      return { frameTree };
    },
  });
  const report = await observe(7, {});
  assert.equal(report.truncated, false);
  assert.equal(report.resources.length, 2);
  const [style, icon] = report.resources;
  assert.equal(icon.type, 'Image');
  assert.match(style.id, /^[a-f0-9]{64}$/);
  assert.deepEqual({ ...style }, { id:style.id, type:'Stylesheet', path:'/style/abc',
    mime:'text/css', metadataOnly:true, bytes:42 });
  assert.doesNotMatch(JSON.stringify(report), /secret|private|fragment|headers|body|foreign/);
  for (const includeBytes of [false, true]) {
    await assert.rejects(observe(7, {resourceId:style.id, includeBytes}), { code:'browser_resource_metadata_only' });
  }
  documentKey = 'doc2';
  await assert.rejects(observe(7, {resourceId:style.id}), { code:'browser_resource_missing' });
  assert.equal(commands.includes('Page.getResourceContent'), false);
});

test('TLS and stream metadata stay same-origin and omit response data', () => {
  const view = startConnectionObservation('https://example.test');
  view.record('Network.responseReceived', {type:'Document',response:{
    url:'https://other.test/secret-public-path',securityDetails:{issuer:'foreign-cert'},
  }});
  assert.equal(view.snapshot().tls, null);
  view.record('Network.responseReceived', {type:'Document',response:{
    url:'https://example.test/path?auth=private',
    headers:{'Strict-Transport-Security':'max-age=120','Set-Cookie':'private-cookie'},
    securityDetails:{protocol:'TLS 1.3',cipher:'AES_128_GCM',issuer:'Fixture CA',validTo:42},
  }});
  view.record('Network.webSocketCreated', {requestId:'foreign-1',url:'wss://other.test/secret'});
  view.record('Network.webSocketFrameSent', {requestId:'foreign-1',response:{opcode:1,payloadData:'foreign-secret'}});
  view.record('Network.webSocketCreated', {requestId:'allowed-1',url:'wss://example.test/session?key=private'});
  view.record('Network.webSocketFrameSent', {requestId:'allowed-1',response:{opcode:1,payloadData:'é'}});
  view.record('Network.webSocketFrameReceived', {requestId:'allowed-1',response:{opcode:2,payloadData:'AQI='}});
  const report = view.snapshot();
  assert.equal(report.tls.protocol, 'TLS 1.3');
  assert.equal(report.tls.hstsHeaderObserved, true);
  assert.equal(report.streams.length, 1);
  assert.deepEqual(report.streams[0].sent, {count:1,bytes:2,unsized:0});
  assert.deepEqual(report.streams[0].received, {count:1,bytes:2,unsized:0});
  assert.doesNotMatch(JSON.stringify(report), /foreign|private|secret|AQI=|allowed-1/);
  assert.equal(isNetworkStreamEvent('Network.webSocketWillSendHandshakeRequest'), true);
  assert.equal(isNetworkStreamEvent('Network.eventSourceMessageReceived'), true);
  view.interrupted = true;
  view.record('Network.webSocketFrameReceived', {requestId:'allowed-1',response:{opcode:1,payloadData:'extra'}});
  assert.equal(view.snapshot().streams[0].received.count, 1);
});
