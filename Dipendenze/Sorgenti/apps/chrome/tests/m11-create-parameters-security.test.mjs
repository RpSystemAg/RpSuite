import test from 'node:test';
import assert from 'node:assert/strict';
import {authorizeBridgeTabCreation} from '../lib/bridge-cdp-policy.js';

test('M11: no hidden Chrome create options or cross-tab opener authority',()=>{
  const invalid=[
    {url:'https://test.example/ok',openerTabId:11},
    {url:'https://test.example/ok',windowId:'2'},
    {url:'https://test.example/ok',active:'true'},
    {url:'https://test.example/ok',pinned:'false'},
    {url:'https://test.example/ok',index:-1},
    {url:'https://test.example/ok',unexpectedOption:'x'},
  ];
  for(const options of invalid)
    assert.equal(authorizeBridgeTabCreation(options).ok,false,JSON.stringify(options));
});

test('M11: explicitly typed safe options retain authorized tab creation',()=>{
  for(const opts of [
    {},{url:'about:blank'},{url:'https://test.example/ok'},
    {url:'https://test.example/ok',active:false,windowId:1,index:0,pinned:false},
  ])assert.equal(authorizeBridgeTabCreation(opts).ok,true,JSON.stringify(opts));
});
