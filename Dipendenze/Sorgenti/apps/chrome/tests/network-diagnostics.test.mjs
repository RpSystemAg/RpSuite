import test from 'node:test';
import assert from 'node:assert/strict';
import { isNetworkStreamEvent, startConnectionObservation } from '../lib/network-diagnostics.js';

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
