// Encode a bounded sequence of CDP screenshots as VP8/WebM in the extension service worker.
// Chrome's lossy WebP encoder produces independently decodable VP8 intra frames.
const LIMIT=6291456;
const utf8=new TextEncoder();
const concat=(...parts)=>{const a=new Uint8Array(parts.reduce((n,p)=>n+p.length,0));let i=0;for(const p of parts){a.set(p,i);i+=p.length}return a};
function uint(n){if(!Number.isSafeInteger(n)||n<0)throw Error("invalid_uint");const a=[];do{a.unshift(n%256);n=Math.floor(n/256)}while(n);return Uint8Array.from(a)}
function size(n){for(let w=1;w<=6;w++)if(n<2**(7*w)-1){const a=new Uint8Array(w);let v=n;for(let i=w-1;i>=0;i--){a[i]=v%256;v=Math.floor(v/256)}a[0]|=1<<(8-w);return a}throw Error("ebml_size")}
function el(id,data){return concat(uint(id),size(data.length),data)}
const u=(id,n)=>el(id,uint(n)),s=(id,v)=>el(id,utf8.encode(v));
function f(id,n){const a=new Uint8Array(8);new DataView(a.buffer).setFloat64(0,n);return el(id,a)}
export function extractVp8(webp){
 const v=new DataView(webp.buffer,webp.byteOffset,webp.byteLength);
 const tag=i=>String.fromCharCode(...webp.subarray(i,i+4));
 if(webp.length<20||tag(0)!=="RIFF"||tag(8)!=="WEBP"||v.getUint32(4,true)+8!==webp.length)throw Error("invalid_webp");
 for(let i=12;i+8<=webp.length;){const n=v.getUint32(i+4,true);if(i+8+n>webp.length)throw Error("invalid_webp_chunk");
  if(tag(i)==="VP8 "){const b=webp.slice(i+8,i+8+n);if(b.length<10||(b[0]&1)||b[3]!==157||b[4]!==1||b[5]!==42)throw Error("invalid_vp8_keyframe");return {data:b,width:(b[6]|b[7]<<8)&16383,height:(b[8]|b[9]<<8)&16383}}
  i+=8+n+(n&1);
 }
 throw Error("lossy_vp8_unavailable");
}
export function muxVp8Webm(frames,width,height,durationMs,maxBytes=LIMIT){
 if(!frames.length||frames.length>60||width<1||width>1280||height<1||height>720||!Number.isFinite(durationMs)||durationMs<1)throw Error("invalid_webm_input");
 const header=el(0x1a45dfa3,concat(u(0x4286,1),u(0x42f7,1),u(0x42f2,4),u(0x42f3,8),s(0x4282,"webm"),u(0x4287,2),u(0x4285,2)));
 const info=el(0x1549a966,concat(u(0x2ad7b1,1000000),s(0x4d80,"RpSuite"),s(0x5741,"RpSuite"),f(0x4489,durationMs)));
 const track=el(0xae,concat(u(0xd7,1),u(0x73c5,1),u(0x83,1),u(0x9c,0),s(0x86,"V_VP8"),el(0xe0,concat(u(0xb0,width),u(0xba,height)))));
 const tracks=el(0x1654ae6b,track);
 let previous=-1,bytes=header.length+info.length+tracks.length;
 const clusters=frames.map(({data,at})=>{if(!Number.isSafeInteger(at)||at<0||at<=previous||at>=durationMs||!(data instanceof Uint8Array)||!data.length)throw Error("invalid_frame_time");previous=at;const block=el(0xa3,concat(Uint8Array.of(0x81,0,0,0x80),data));const c=el(0x1f43b675,concat(u(0xe7,at),block));bytes+=c.length;if(bytes+16>maxBytes)throw Error("webm_artifact_too_large");return c});
 return concat(header,el(0x18538067,concat(info,tracks,...clusters)));
}
export async function encodeScreencastWebm(frames){
 if(!Array.isArray(frames)||!frames.length||frames.length>60)throw Error("screencast_frames_missing");
 if(typeof OffscreenCanvas!=="function"||typeof createImageBitmap!=="function")throw Error("resident_video_encoder_unavailable");
 let canvas,ctx,width,height,first=Number(frames[0].at),previous=-1,total=0;const encoded=[];
 if(!Number.isFinite(first))throw Error("invalid_capture_time");
 for(const frame of frames){
  const at=Math.max(previous+1,Math.round(Number(frame.at)-first));
  if(!Number.isSafeInteger(at)||at<0||at>3600000)throw Error("invalid_capture_time");
  const raw=Uint8Array.from(atob(frame.data),c=>c.charCodeAt(0));
  const bmp=await createImageBitmap(new Blob([raw],{type:"image/png"}));
  try{
   if(!canvas){const scale=Math.min(1,1280/bmp.width,720/bmp.height);width=Math.max(1,Math.floor(bmp.width*scale));height=Math.max(1,Math.floor(bmp.height*scale));canvas=new OffscreenCanvas(width,height);ctx=canvas.getContext("2d",{alpha:false});if(!ctx)throw Error("canvas_context_unavailable")}
   ctx.fillStyle="#000";ctx.fillRect(0,0,width,height);const scale=Math.min(width/bmp.width,height/bmp.height);const w=bmp.width*scale,h=bmp.height*scale;ctx.drawImage(bmp,(width-w)/2,(height-h)/2,w,h);
   const blob=await canvas.convertToBlob({type:"image/webp",quality:0.72});
   if(blob.type!=="image/webp")throw Error("webp_encoder_unavailable");
   const vp8=extractVp8(new Uint8Array(await blob.arrayBuffer()));
   if(vp8.width!==width||vp8.height!==height)throw Error("webm_frame_dimensions");
   total+=vp8.data.length;if(total>LIMIT)throw Error("webm_artifact_too_large");
   encoded.push({data:vp8.data,at});previous=at;
  }finally{bmp.close()}
 }
 const durationMs=Math.ceil(previous+Math.max(33,Math.min(1000,encoded.length>1?previous/(encoded.length-1):100)));
 return {bytes:muxVp8Webm(encoded,width,height,durationMs),width,height,durationMs,frameCount:encoded.length};
}
const TRACE_NAMES=new Set(["Layout","UpdateLayoutTree","Paint","PrePaint","CompositeLayers","RasterTask","RunTask","FunctionCall","EvaluateScript","EventDispatch","TimerFire","AnimationFrame","FireAnimationFrame","MinorGC","MajorGC","ParseHTML","Commit","BeginFrame","DrawFrame","ResourceSendRequest","ResourceReceiveResponse","ResourceFinish"]);
const TRACE_CATS=new Set(["devtools.timeline","disabled-by-default-devtools.timeline","v8.execute","blink.user_timing","toplevel","cc","blink"]);
export function traceEvidence(events){
 // Never export page-generated labels, arbitrary trace args, URLs or request payloads.
 const rows=[];
 for(const e of events||[]){if(!e||!Number.isFinite(e.ts)||!Number.isSafeInteger(e.pid)||!Number.isSafeInteger(e.tid)||!/^[BEbensXICR]$/.test(String(e.ph||"")))continue;
  const row={name:TRACE_NAMES.has(e.name)?e.name:"redacted",cat:String(e.cat||"").split(",").filter(c=>TRACE_CATS.has(c)).join(","),ph:String(e.ph),ts:e.ts,pid:e.pid,tid:e.tid};
  if(Number.isFinite(e.dur)&&e.dur>=0)row.dur=e.dur;
  rows.push(row);
 }
 return utf8.encode(JSON.stringify({traceEvents:rows,redacted:true,sourceEventCount:events.length}));
}
export async function evidenceDigest(bytes){return Array.from(new Uint8Array(await crypto.subtle.digest("SHA-256",bytes)),x=>x.toString(16).padStart(2,"0")).join("")}
export function evidenceBase64(bytes){let text="";for(let i=0;i<bytes.length;i+=8192)text+=String.fromCharCode(...bytes.subarray(i,i+8192));return btoa(text)}
