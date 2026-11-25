import test from 'node:test';
import assert from 'node:assert/strict';
import { mapPointThroughFrameOwner } from '../lib/frame-coordinates.js';

test('missing screenshot/frame coordinate rejects rather than crashing', () => {
  const owner={contentX:5,contentY:5,visualContentWidth:100,visualContentHeight:100};
  const viewport={width:100,height:100};
  assert.equal(mapPointThroughFrameOwner(null,owner,viewport),null);
  assert.equal(mapPointThroughFrameOwner({x:null,y:30},owner,viewport),null);
  assert.equal(mapPointThroughFrameOwner({x:10,y:undefined},owner,viewport),null);
  assert.equal(mapPointThroughFrameOwner({x:10,y:20},null,viewport),null);
  assert.equal(mapPointThroughFrameOwner({x:10,y:20},owner,null),null);
});

test('valid coordinate mapping preserves deterministic exact scaling',()=>{
 const result=mapPointThroughFrameOwner({x:20,y:30},{contentX:10,contentY:12,visualContentWidth:200,visualContentHeight:200},{width:100,height:100});
 assert.deepEqual(result,{x:50,y:72});
});
