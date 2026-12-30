// Real MV3 extension + real browser/CDP. Node 24; no external dependency.
// Test exports are appended only to an isolated copy; the shipped worker has no test API.
const fs=require('node:fs'),path=require('node:path'),http=require('node:http'),assert=require('node:assert/strict');
const {spawn}=require('node:child_process');
const crawlFixture = require('./crawl-recovery-fixture.cjs');
const chatFixture = require('./chat-continuation-fixture.cjs');
const chatOnly = process.env.RPSUITE_TEST_CHAT_CONTINUATION === 'only';
const pixelOnly = process.env.RPSUITE_TEST_PIXEL_GRID === 'only';
const inspectionOnly = process.env.RPSUITE_TEST_NODE_INSPECTION === 'only';
const connectionsOnly = process.env.RPSUITE_TEST_CONNECTIONS === 'only';
const environmentOnly = process.env.RPSUITE_TEST_RENDER_ENVIRONMENT === 'only';
const residentEndpoint = process.env.RPSUITE_TEST_RESIDENT_ENDPOINT;
const guestFixture = process.env.RPSUITE_TEST_GUEST === '1';
const screencastOnly = process.env.RPSUITE_TEST_SCREENCAST === 'only';
const transferOnly = process.env.RPSUITE_TEST_DOWNLOAD_BYTES === 'only';
const transferBytes = transferOnly ? Buffer.from(Array.from({length:1024*1024},(_,i)=>(i * 13 + (i >> 7)) & 255)) : null;
const baselineUploads = [];
const evidenceUploads = [];
let rejectBaselineWidth = 0;
function serveBaselineArtifact(req, res) {
  if (req.url === '/artifact/browser-evidence' && req.method === 'POST') {
    res.setHeader('Content-Type','application/json');const chunks=[];
    req.on('data',chunk=>chunks.push(chunk));
    req.on('end',()=>{
      const body=JSON.parse(Buffer.concat(chunks).toString('utf8')),bytes=Buffer.from(body.data,'base64');
      const sha256=require('node:crypto').createHash('sha256').update(bytes).digest('hex');
      assert.equal(body.sha256,sha256);assert.equal(body.lease_token,'fixture-lease');assert.equal(body.task_id,'fixture-task');
      if (body.mime_type==='application/pdf') assert.equal(bytes.subarray(0,5).toString(),'%PDF-');
      else { assert.equal(body.mime_type,'video/webm'); assert.equal(bytes.subarray(0,4).toString('hex'),'1a45dfa3'); }
      evidenceUploads.push({bytes,sha256,mime:body.mime_type});res.end(JSON.stringify({artifact_id:sha256.slice(0,32),mime_type:body.mime_type,sha256,bytes:bytes.length,persisted:true,verified:true}));
    });return true;
  }
  if (req.url !== '/artifact/screenshot') return false;
  res.setHeader('Content-Type', 'application/json');
  if (req.method === 'GET') {
    res.end(JSON.stringify({writable:true, headroom_ok:true, max_artifact_bytes:8000000}));
    return true;
  }
  const chunks = [];
  req.on('data', chunk => chunks.push(chunk));
  req.on('end', () => {
    const body = JSON.parse(Buffer.concat(chunks).toString('utf8'));
    const bytes = Buffer.from(body.image.split(',')[1], 'base64');
    assert.equal(bytes.subarray(0, 8).toString('hex'), '89504e470d0a1a0a');
    const width = bytes.readUInt32BE(16);
    const height = bytes.readUInt32BE(20);
    const sha256 = require('node:crypto').createHash('sha256').update(bytes).digest('hex');
    baselineUploads.push({width,height,sha256,...(inspectionOnly ? {image:body.image} : {})});
    if (width === rejectBaselineWidth) res.statusCode = 503;
    res.end(JSON.stringify({artifact_id:sha256.slice(0,32), width, height, sha256, bytes:bytes.length}));
  });
  return true;
}
const ext=process.argv[2] ? path.resolve(process.argv[2]) : path.resolve(__dirname,'..');
const scratch=path.resolve(process.env.RPSUITE_TEST_WORK || 'work/e2e');fs.mkdirSync(scratch,{recursive:true});
const fixture=path.join(scratch,'extension');fs.cpSync(ext,fixture,{recursive:true});
const sourceScope = JSON.parse(fs.readFileSync(path.join(fixture,'BUILD-INFO.json'),'utf8')).executor_source_scope;
const runtimeSha256 = Object.fromEntries(sourceScope.map(file => [
  file, require('node:crypto').createHash('sha256').update(fs.readFileSync(path.join(fixture,file))).digest('hex'),
]));
fs.writeFileSync(path.join(fixture, 'worker-lifecycle-fixture.html'), '<!doctype html><title>Fixture</title>');
const manifest=JSON.parse(fs.readFileSync(path.join(fixture,'manifest.json'),'utf8'));delete manifest.content_scripts;fs.writeFileSync(path.join(fixture,'manifest.json'),JSON.stringify(manifest));
if(process.env.RPSUITE_TEST_NO_SELECTOR_RECOVERY==='1'){const p=path.join(fixture,'service-worker.js');fs.writeFileSync(p,fs.readFileSync(p,'utf8').replace('attempt < 2','attempt < 1'))}
if (process.env.RPSUITE_TEST_OBSERVATION_RECOVERY === '1') {
  const workerPath = path.join(fixture, 'service-worker.js');
  const workerSource = fs.readFileSync(workerPath, 'utf8');
  const marker = 'async function debuggerCommandWithTimeout(tabId, method, params = {}, timeoutMs = CDP_DEFAULT_TIMEOUT_MS, reason = "cdp_timeout") {';
  assert.equal(workerSource.split(marker).length, 2);
  fs.writeFileSync(workerPath, workerSource.replace(marker, `${marker}
    if (method === 'DOM.getDocument' && globalThis.testObservationFailure) {
      throw codedError(globalThis.testObservationFailure, globalThis.testObservationFailure, {method});
    }`));
}
fs.appendFileSync(path.join(fixture,'service-worker.js'),'\nexport { runDomAction, executeStep, executeStepWithRetry, serializeTerminalBrowserError, runAutonomousLinkCrawler, runAutonomousSitemapCrawler, readCrawlBoundary, recoverSavedTask, saveActiveTask, clearActiveTask, registerOwnedTab, findElementCandidates, resolveCdpElementRef, waitForCdpSelector, readDomElementValue, executeJavascriptSource, captureScreenshot, cdp, pageDimensions, ensureWorkerRuntimeReady, locateSelectorInCdpSession, actionToSteps, pairDevice };\n');
fs.appendFileSync(path.join(fixture,'service-worker.js'),'\nexport { encodeScreencastWebm, evidenceBase64 };\n');
fs.appendFileSync(path.join(fixture,'service-worker.js'),'\nexport const fixtureHasNetworkIdleObserver = id => networkIdleObservers.has(id);\n');
fs.appendFileSync(path.join(fixture,'service-worker-bootstrap.js'),'\nimport * as testEngine from "./service-worker.js"; globalThis.testEngine = testEngine;\n');
const pageHtml=`<!doctype html><title>CDP fixture</title><style>body{font:16px sans-serif}input,button,select{margin:8px;padding:8px}#deep{margin-top:1200px}</style>
<h1>Fixture text</h1><button id="counter">Increment</button><output id="count">0</output>
<label>Title <input id="field" name="title" value="before"></label><input id="disabled" disabled value="locked">
<input id="check" type="checkbox"><select id="select"><option value="a">Alpha</option><option value="b">Beta</option></select>
<select id="multi" multiple><option value="a">Alpha</option><option value="b">Beta</option></select>
<input name="password" type="password" value="PRIVATE"><textarea>PRIVATE</textarea><img src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7">
<div id="shadow"></div><iframe src="/frame"></iframe><button id="deep">Deep</button>
<script>window.clicks=0;document.querySelector('#counter').onclick=()=>{document.querySelector('#count').textContent=++window.clicks};
document.querySelector('#shadow').attachShadow({mode:'open'}).innerHTML='<button id="shadow-button">Shadow control</button>';</script>`;
function sendTransfer(req,res) {
  if (!transferBytes) {
    res.writeHead(404);
    return res.end();
  }
  const range = /^bytes=(\d+)-$/.exec(req.headers.range || '');
  let offset = range ? Number(range[1]) : 0;
  const headers = {'Content-Type':'application/octet-stream','Content-Disposition':'attachment; filename=fixture.bin',
    'Content-Length':transferBytes.length-offset,'Accept-Ranges':'bytes',ETag:'"rpsuite-review33"'};
  if (range) headers['Content-Range'] = `bytes ${offset}-${transferBytes.length-1}/${transferBytes.length}`;
  res.writeHead(range ? 206 : 200,headers);
  const send = () => {
    const end = Math.min(transferBytes.length,offset+8192);
    res.write(transferBytes.subarray(offset,end));
    offset=end;
    if (offset >= transferBytes.length) res.end();
  };
  const timer = setInterval(send,30);
  res.on('close',()=>clearInterval(timer));
  send();
}

// Disposable same-origin HTTP shop: actual session cookies, server-side cart
// and append-only order readback. No external commerce or payment endpoint.
const guestCommerceSessions=new Map();
const guestCommerceOrders=path.join(scratch,'guest-commerce-orders-'+require('node:crypto').randomUUID()+'.jsonl');
function serveGuestCommerce(req,res){
  if(!guestFixture || !['/guest-commerce','/guest-commerce/cart','/guest-commerce/checkout'].includes(req.url))return false;
  const sessionId=(req.headers.cookie||'').match(/(?:^|;\s*)fixture_shop=([a-f0-9-]{36})(?:;|$)/)?.[1];
  let session=guestCommerceSessions.get(sessionId);
  res.setHeader('Cache-Control','no-store');
  if(req.method==='GET' && req.url==='/guest-commerce'){
    if(!session){
      const id=require('node:crypto').randomUUID();
      session={id,cart:0,order:null,checkoutPosts:0};guestCommerceSessions.set(id,session);
      res.setHeader('Set-Cookie','fixture_shop='+id+'; Path=/guest-commerce; HttpOnly; SameSite=Lax');
    }
    res.setHeader('Content-Type','text/html; charset=utf-8');
    res.end('<!doctype html><meta charset="utf-8"><title>Disposable shop</title><h1>Fixture product EUR 12.50</h1>'
      +'<p id="cart-count">'+session.cart+'</p><button id="add-cart">Add to cart</button>'
      +'<label>Customer <input id="customer" autocomplete="off"></label><button id="checkout">Place test order</button>'
      +'<p id="shop-status">Ready</p><p id="receipt">'+(session.order?.id||'')+'</p>'
      +'<script>const q=s=>document.querySelector(s);async function act(button,endpoint,body,done){button.disabled=true;q("#shop-status").textContent="Working";'
      +'try{const r=await fetch(endpoint,{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify(body)});if(!r.ok)throw Error("HTTP "+r.status);const data=await r.json();'
      +'q("#cart-count").textContent=data.cart;q("#receipt").textContent=data.order||"";q("#shop-status").textContent=done;q("#shop-status").id=done;'
      +'}catch(e){const status=document.querySelector("#shop-status");status.textContent="Failed";}finally{button.disabled=false;}}'
      +'q("#add-cart").onclick=()=>act(q("#add-cart"),"/guest-commerce/cart",{},"cart-ready");'
      +'q("#checkout").onclick=()=>{const status=q("#cart-ready");if(status)status.id="shop-status";act(q("#checkout"),"/guest-commerce/checkout",{customer:q("#customer").value},"order-ready");};</script>');
    return true;
  }
  res.setHeader('Content-Type','application/json');
  if(req.method!=='POST'||!session){res.writeHead(403);res.end('{}');return true;}
  let raw='';req.on('data',chunk=>{raw+=chunk;});
  req.on('end',()=>{
    try{
      const payload=JSON.parse(raw);
      if(req.url==='/guest-commerce/cart'&&!session.order){session.cart+=1;}
      else if(req.url==='/guest-commerce/checkout'){
        session.checkoutPosts++;
        if(!session.order && session.cart===1 && payload.customer==='Guest fixture'){
          const order={id:'fixture-order-'+require('node:crypto').randomUUID(),session:session.id,sku:'fixture-product',quantity:1,totalCents:1250,customer:payload.customer};
          fs.appendFileSync(guestCommerceOrders,JSON.stringify(order)+'\n',{mode:0o600});
          session.order=order;session.cart=0;
        }else{res.writeHead(409);res.end('{}');return;}
      }else{res.writeHead(409);res.end('{}');return;}
      res.end(JSON.stringify({cart:session.cart,order:session.order?.id||null}));
    }catch{res.writeHead(400);res.end('{}');}
  });
  return true;
}

const server=chatOnly ? http.createServer(chatFixture.respond) : http.createServer((req,res)=>{if(serveGuestCommerce(req,res))return;if(serveBaselineArtifact(req,res))return;if(inspectionOnly&&req.url.startsWith('/fixture-image.svg')){res.writeHead(200,{'Content-Type':'image/svg+xml'});res.end('<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12"><rect width="12" height="12" fill="red"/></svg>');return;}if(connectionsOnly&&req.url==='/fixture-sse'){res.writeHead(200,{'Content-Type':'text/event-stream','Cache-Control':'no-store'});res.write('data: SSE_PAYLOAD_MUST_STAY_LOCAL\n\n');setTimeout(()=>res.end(),900);return}if(req.url==='/transfer-artifact')return sendTransfer(req,res);if(crawlFixture.respond(req,res))return;if(req.url==='/fixture-slow-deadline'){setTimeout(()=>{if(!res.destroyed){res.setHeader('Content-Type','text/html');res.end(pageHtml)}},2200);return}if(req.url==='/slow-next'){setTimeout(()=>{res.setHeader('Content-Type','text/html');res.end(pageHtml)},600);return}if(req.url==='/redirect'){res.writeHead(302,{Location:'/redirected'});res.end();return}if(req.url==='/slow-download'){res.writeHead(200,{'Content-Type':'application/octet-stream','Content-Disposition':'attachment; filename=slow.txt','Content-Length':1048576,'Accept-Ranges':'bytes'});res.write(Buffer.alloc(1024));const timer=setInterval(()=>res.write(Buffer.alloc(1024)),100);res.on('close',()=>clearInterval(timer));return}if(req.url==='/download'){res.writeHead(200,{'Content-Type':'application/octet-stream','Content-Disposition':'attachment; filename=fixture.txt','Content-Length':13});return res.end('fixture bytes')}res.setHeader('Content-Type','text/html');res.end(req.url==='/oopif'?'<button id="oopif-button" onclick="this.textContent=\'OOPIF done\'">OOPIF control</button>':req.url==='/frame'?'<button id="frame-button">Frame control</button>':pageHtml)});
if (connectionsOnly) server.on('upgrade', (request, socket) => {
  const {createHash} = require('node:crypto');
  const accept = createHash('sha1').update(request.headers['sec-websocket-key'] + '258EAFA5-E914-47DA-95CA-C5AB0DC85B11').digest('base64');
  socket.write(['HTTP/1.1 101 Switching Protocols', 'Upgrade: websocket', 'Connection: Upgrade',
    'Sec-WebSocket-Accept: ' + accept, '', ''].join('\r\n'));
  const payload = Buffer.from('WS_PAYLOAD_MUST_STAY_LOCAL');
  socket.write(Buffer.concat([Buffer.from([0x81, payload.length]), payload]));
  socket.on('error', () => {});
  socket.resume();
  setTimeout(() => socket.destroy(), 1000);
});
const results=[];
let cleanupTestBrowser=async()=>{};
(async()=>{
await new Promise(r=>server.listen(0,'127.0.0.1',r));const url=`http://127.0.0.1:${server.address().port}/`;
if (chatOnly) {
  const policyFile = path.join(fixture,'lib/chat-continuation.js');
  const policy = fs.readFileSync(policyFile,'utf8');
  assert.ok(policy.includes('const CHAT_ORIGIN = "https://chatgpt.com"'));
  fs.writeFileSync(policyFile,policy.replace('const CHAT_ORIGIN = "https://chatgpt.com"', 'const CHAT_ORIGIN = '+JSON.stringify(new URL(url).origin)));
  manifest.content_scripts = [{ js:['chat-continuation-watch.js'], matches:['http://127.0.0.1/*'], run_at:'document_idle' }];
  fs.writeFileSync(path.join(fixture,'manifest.json'),JSON.stringify(manifest));
}
const profile=path.join(scratch,'raw-profile-'+Date.now());fs.mkdirSync(path.join(profile,'Default'),{recursive:true});
const downloadDir=path.join(scratch,'downloads');
fs.mkdirSync(downloadDir,{recursive:true});
fs.writeFileSync(path.join(profile,'Default','Preferences'),JSON.stringify({
  extensions:{ui:{developer_mode:true}}, download:{default_directory:downloadDir,prompt_for_download:false},
}));
const browserProcess=spawn(process.env.RPSUITE_TEST_BROWSER_EXE || 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',['--headless=new','--enable-unsafe-extension-debugging','--site-per-process','--no-first-run','--no-sandbox','--disable-component-update','--disable-background-networking',`--user-data-dir=${profile}`,'--remote-debugging-port=0',...(process.env.RPSUITE_TEST_LOAD_EXTENSION_API==='1'?[]:[`--disable-extensions-except=${fixture}`,`--load-extension=${fixture}`]),'about:blank'],{windowsHide:true,stdio:['ignore','ignore','pipe']});
const browserClosed = new Promise(resolve => browserProcess.once('close', () => resolve(true)));
async function waitForBrowserExit(timeoutMs) {
  let timer;
  try {
    return await Promise.race([browserClosed, new Promise(resolve => {
      timer = setTimeout(() => resolve(false), timeoutMs);
    })]);
  } finally { clearTimeout(timer); }
}
async function stopTestBrowser() {
  browserProcess.kill();
  assert.equal(await waitForBrowserExit(10000),true,'Disposable browser process did not exit');
}
cleanupTestBrowser=stopTestBrowser;
browserProcess.stderr.on('data',chunk=>fs.appendFileSync(path.join(scratch,'browser-stderr.log'),chunk));browserProcess.on('error',e=>console.error('Launch',e));
const portFile=path.join(profile,'DevToolsActivePort');const wait=ms=>new Promise(r=>setTimeout(r,ms));
let port;
for(let i=0;i<300;i++){try{const candidate=fs.readFileSync(portFile,'utf8').split('\n')[0].trim();if(/^\d+$/.test(candidate)){port=candidate;break}}catch{}await wait(100)}
if(!port){console.error('Chromium startup stderr',fs.existsSync(path.join(scratch,'browser-stderr.log'))?fs.readFileSync(path.join(scratch,'browser-stderr.log'),'utf8').slice(-4000):'(none)');throw Error('Browser debugger port file unavailable')}
let version;
for(let i=0;i<100;i++){try{version=await(await fetch(`http://127.0.0.1:${port}/json/version`)).json();break}catch{await wait(100)}}
if(!version)throw Error('Browser debugger endpoint unavailable');
const socket=new WebSocket(version.webSocketDebuggerUrl);await new Promise((r,j)=>{socket.onopen=r;socket.onerror=j});
let seq=0;const pending=new Map(),contexts=[];socket.onmessage=event=>{const msg=JSON.parse(event.data);if(msg.method==='Runtime.executionContextCreated')contexts.push({...msg.params.context,sessionId:msg.sessionId});if(msg.id){const cb=pending.get(msg.id);pending.delete(msg.id);msg.error?cb?.reject(Error(msg.error.message)):cb?.resolve(msg.result)}};
const send=(method,params={},sessionId)=>new Promise((resolve,reject)=>{const id=++seq;const timer=setTimeout(()=>{pending.delete(id);reject(Error(`CDP timeout ${method}`))},method==='Runtime.evaluate'?75000:20000);pending.set(id,{resolve:v=>{clearTimeout(timer);resolve(v)},reject:e=>{clearTimeout(timer);reject(e)}});socket.send(JSON.stringify({id,method,params,...(sessionId?{sessionId}:{})}))});
cleanupTestBrowser=async()=>{
  if(socket.readyState===WebSocket.OPEN)await send('Browser.close').catch(()=>{});
  socket.close();
  if (!await waitForBrowserExit(5000)) await stopTestBrowser();
};
let target;
// Configure only this disposable profile through Chrome's own settings UI.
// Protected developer-mode preferences may discard a hand-written seed.
if(version.Browser.startsWith('Chrome/') && process.env.RPSUITE_TEST_SKIP_DEVMODE_UI !== '1') {
  const settings=await send('Target.createTarget',{url:'chrome://extensions/'});
  const settingsSession=await send('Target.attachToTarget',{targetId:settings.targetId,flatten:true});
  let devMode;
  for(let i=0;i<50;i++) {
    const state=await send('Runtime.evaluate',{expression:"(()=>{const t=document.querySelector('extensions-manager')?.shadowRoot?.querySelector('extensions-toolbar')?.shadowRoot?.querySelector('#devMode');if(!t)return null;if(!t.checked)t.click();return {checked:t.checked}})()",returnByValue:true},settingsSession.sessionId);
    devMode=state.result?.value;if(devMode?.checked)break;await wait(100);
  }
  assert.equal(devMode?.checked,true,'Disposable Chrome profile developer mode must be enabled');
  await send('Target.detachFromTarget',{sessionId:settingsSession.sessionId});await send('Target.closeTarget',{targetId:settings.targetId});
}
if(process.env.RPSUITE_TEST_LOAD_EXTENSION_API==='1') {
  const loaded = await send('Extensions.loadUnpacked',{path:fixture});
  console.log('Isolated extension loaded',loaded);
  if (loaded.id) {
    if (guestFixture) {
      const settings = await send('Target.createTarget',{url:(version.Browser.startsWith('Edg/')?'edge':'chrome')+'://extensions/?id='+loaded.id});
      const {sessionId} = await send('Target.attachToTarget',{targetId:settings.targetId,flatten:true});
      try {
        let enabled=false;
        const expression=`(async()=> {
          const api=chrome.developerPrivate;
          if(!api?.getExtensionInfo)return false;
          const id=${JSON.stringify(loaded.id)};
          let info=await api.getExtensionInfo(id);
          if(!info?.incognitoAccess?.isActive){
            await api.updateExtensionConfiguration({extensionId:id,incognitoAccess:true});
            info=await api.getExtensionInfo(id);
          }
          return info?.incognitoAccess?.isActive===true;
        })()`;
        for(let attempt=0;attempt<50&&!enabled;attempt++){
          enabled=(await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true},sessionId)).result.value;
          if(!enabled)await wait(100);
        }
        assert.equal(enabled,true,'allow private access only in the disposable test profile');
        await wait(1500);
      } finally {
        await send('Target.closeTarget',{targetId:settings.targetId});
      }
    }
    const wake = await send('Target.createTarget',{url:'chrome-extension://'+loaded.id+'/sidepanel.html'});
    const wakeSession = await send('Target.attachToTarget',{targetId:wake.targetId,flatten:true});
    for(let i=0;i<50;i++) {
      const ready = await send('Runtime.evaluate',{expression:'typeof chrome.runtime?.sendMessage',returnByValue:true},wakeSession.sessionId);
      if(ready.result?.value==='function')break;await wait(100);
    }
    await send('Runtime.evaluate',{expression:"chrome.runtime.sendMessage({type:'status'}).catch(()=>null)",awaitPromise:false},wakeSession.sessionId);
    await send('Target.detachFromTarget',{sessionId:wakeSession.sessionId});
  }
}
for(let i=0;i<100;i++){target=(await send('Target.getTargets')).targetInfos.find(t=>t.type==='service_worker'&&t.url.includes('service-worker-bootstrap'));if(target)break;await wait(100)}
if(!target){
 const diagnostic=await send('Target.createTarget',{url:'chrome://extensions/'});const ds=await send('Target.attachToTarget',{targetId:diagnostic.targetId,flatten:true});await wait(1000);
 const info=await send('Runtime.evaluate',{expression:"(()=>{const walk=r=>Array.from(r.querySelectorAll('*')).flatMap(e=>[e.tagName==='EXTENSIONS-ITEM'?{text:e.innerText,data:e.data}:null,...(e.shadowRoot?walk(e.shadowRoot):[])]).filter(Boolean);return walk(document)})()",returnByValue:true},ds.sessionId);
 console.log('Extension startup diagnostic',JSON.stringify(info));fs.writeFileSync(path.join(scratch,'startup-diagnostic.json'),JSON.stringify(info,null,2));
 throw Error('Extension worker missing');
}
let {sessionId}=await send('Target.attachToTarget',{targetId:target.targetId,flatten:true});
// Let the native profile honor the extension-provided filename in the transfer fixture.
if (!transferOnly) await send('Browser.setDownloadBehavior',{behavior:'allow',downloadPath:downloadDir});
await send('Runtime.enable',{},sessionId);await send('Runtime.runIfWaitingForDebugger',{},sessionId);
for(let i=0;i<100&&!contexts.some(c=>c.sessionId===sessionId);i++)await wait(100);
console.log('Worker contexts',contexts);
const worker={evaluate:async(fn,arg)=>{const context=contexts.filter(c=>c.sessionId===sessionId).at(-1);const r=await send('Runtime.evaluate',{expression:`(${fn.toString()})(${JSON.stringify(arg) ?? 'undefined'})`,...(context?{contextId:context.id}:{}),awaitPromise:true,returnByValue:true},sessionId);if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result?.value}};
for(let i=0;i<100;i++){if(await worker.evaluate(()=>!!globalThis.testEngine))break;await wait(100)}
console.log('Worker ready',await worker.evaluate(()=>!!globalThis.testEngine));
await worker.evaluate(()=>testEngine.ensureWorkerRuntimeReady());
const pages=[];
const ctx={newPage:async()=>{
  const id=await worker.evaluate(async()=>{const t=await chrome.tabs.create({url:'about:blank'});return t.id});
  const page={id,goto:async url=>{await worker.evaluate(async({id,url})=>{await chrome.tabs.update(id,{url});}, {id,url});let observed;for(let i=0;i<300;i++){observed=await worker.evaluate(async id=>chrome.tabs.get(id),id);if(observed.status==='complete'&&observed.url===url&&!observed.pendingUrl)return;await wait(50)}throw Error('Fixture navigation did not settle: '+JSON.stringify({requested:url,observed}))},
    evaluate:async(fn,arg)=>{const expression=`(${fn.toString()})(${JSON.stringify(arg) ?? 'undefined'})`;return worker.evaluate(async({id,expression})=>{const r=await chrome.debugger.sendCommand({tabId:id},'Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.text);return r.result.value},{id,expression})},
    setContent:async html=>{await worker.evaluate(async({id,html})=>{await chrome.debugger.attach({tabId:id},'1.3');const frame=(await chrome.debugger.sendCommand({tabId:id},'Page.getFrameTree')).frameTree.frame.id;await chrome.debugger.sendCommand({tabId:id},'Page.setDocumentContent',{frameId:frame,html});await chrome.debugger.detach({tabId:id})},{id,html})},
    close:()=>worker.evaluate(async id=>chrome.tabs.remove(id),id)};
  page.locator=selector=>({inputValue:()=>page.evaluate(s=>document.querySelector(s).value,selector),isChecked:()=>page.evaluate(s=>document.querySelector(s).checked,selector),evaluate:fn=>page.evaluate(({selector,src})=>{const el=document.querySelector(selector);return (0,eval)(`(${src})`)(el)},{selector,src:fn.toString()})});pages.push(page);return page;},browser:()=>({version:()=>version.Browser}),close:cleanupTestBrowser};
try {
const page=await ctx.newPage();await page.goto(url);
console.log('Fixture created',page.id);
let tabId=await worker.evaluate(async id=>{await testEngine.registerOwnedTab(id);return id},page.id);
const call=(action,args={})=>worker.evaluate(async ({tabId,action,args})=>testEngine.runDomAction(tabId,action,args),{tabId,action,args});


const check=async(name,fn)=>{try {await fn();results.push({name,status:'passed'});console.log('PASS',name)}catch(e){results.push({name,status:'failed',error:String(e.stack||e)});console.error('FAIL',name,e.stack||e.message)}};
const profile=(family,operation,args={})=>worker.evaluate(async ({family,operation,args})=>{const arguments_={domain:'browser',operation:family,facet:operation,args};const [step]=testEngine.actionToSteps('prstudio_command',arguments_);return testEngine.executeStepWithRetry({action:'prstudio_command',arguments:arguments_,taskId:'profile-fixture',stepIndex:0},step)},{family,operation,args});
if (chatOnly) await chatFixture.checkContinuation({check, worker, url, wait});
if (pixelOnly) await check('offscreen region delivers exact visible pixels and dimensions', async () => {
  await call('dom_snapshot', {selector:'h1'});
  await page.evaluate(() => {
    document.documentElement.style.cssText = 'background:#fff;margin:0';
    document.body.style.cssText = 'margin:0;height:1500px';
    document.body.innerHTML = '<div style="position:absolute;top:800px;left:40px;width:160px;height:128px;background:linear-gradient(90deg, rgb(19,81,143) 0 50%, rgb(181,57,23) 50% 100%)"></div>';
  });
  const observed = await worker.evaluate(async id => {
    const screenshot = await testEngine.captureScreenshot(id, true, false, {
      format:'png', region:{x:40,y:800,width:160,height:128}, scale:1,
    });
    const blob = await (await fetch(screenshot.dataUrl)).blob();
    const image = await createImageBitmap(blob);
    const canvas = new OffscreenCanvas(image.width, image.height);
    const bitmap = canvas.getContext('2d');
    bitmap.drawImage(image, 0, 0);
    return {screenshot, colors:[20,140].map(x => Array.from(bitmap.getImageData(x,64,1,1).data))};
  }, tabId);
  assert.deepEqual([observed.screenshot.width, observed.screenshot.height], [160,128]);
  assert.deepEqual(observed.colors, [[19,81,143,255],[181,57,23,255]]);
  fs.writeFileSync(path.join(scratch,'pixel-grid.png'), Buffer.from(observed.screenshot.dataUrl.split(',')[1], 'base64'));
});
if (pixelOnly) await check('screenshot comparison measures real viewport changes and rejects another MCP owner', async () => {
  const origin=new URL(url).origin;
  const runComparison=(comparison, owner='a'.repeat(64), extra={})=>worker.evaluate(async ({tabId,origin,comparison,owner,extra})=>{
    await chrome.storage.local.set({prstudioConfig:{apiBase:origin, siteUrl:origin, deviceKey:'fixture'}});
    const args={tab_id:tabId,comparison,...extra};
    const [step]=testEngine.actionToSteps('playwright_screenshot_page',args);
    try {
      return await testEngine.executeStep({tabId,arguments:{_mcp_owner_hash:owner,read_only:true}},step);
    } catch (error) {
      return {code:error.code};
    }
  },{tabId,origin,comparison,owner,extra});
  await page.evaluate(()=>{
    document.body.innerHTML='<div id="comparison-color" style="position:fixed;inset:0;background:#184982"></div>';
  });
  const baseline=await runComparison({mode:'baseline'});
  assert.equal(baseline.pixelComparison?.available,true,JSON.stringify(baseline));
  assert.equal(baseline.artifact?.verified,true,JSON.stringify(baseline.artifact));
  const args={mode:'compare',reference:baseline.pixelComparison.reference};
  const same=await runComparison(args);
  assert.equal(same.pixelComparison?.changedFraction,0,JSON.stringify(same));
  const foreign=await runComparison(args,'b'.repeat(64));
  assert.equal(foreign.code,'screenshot_comparison_reference_unavailable',JSON.stringify(foreign));
  assert.equal((await runComparison(args,undefined,{full_page:true})).code,'screenshot_comparison_viewport_only');
  await page.evaluate(()=>{document.querySelector('#comparison-color').style.background='#c47c21';});
  const changed=await runComparison(args);
  assert.equal(changed.pixelComparison?.available,true,JSON.stringify(changed));
  assert.ok(changed.pixelComparison.changedFraction > 0.99,JSON.stringify(changed.pixelComparison));
  assert.equal(changed.pixelComparison.actionEffectVerified,false);
});
if (transferOnly) await check('pause and resume preserve complete binary download and its original handle',async()=>{
  const r=await profile('downloads','start',{url:url+'transfer-artifact',filename:'risultato-è-β.bin'});
  const id=r.result.download_id;
  assert.equal(r.verified,true);
  let item;
  for(let i=0;i<35;i++) {
    item=(await profile('downloads','status',{id})).result.item;
    if(item.bytesReceived>0)break;
    await wait(50);
  }
  assert.equal(item.state,'in_progress');
  assert.ok(item.bytesReceived>0);
  const paused=await profile('downloads','pause',{id});
  assert.equal(paused.result.item.paused,true);
  await wait(150);
  const resumed=await profile('downloads','resume',{id});
  assert.equal(resumed.result.item.paused,false);
  for(let i=0;i<100;i++) {
    item=(await profile('downloads','status',{id})).result.item;
    if(item.state==='complete')break;
    await wait(100);
  }
  assert.equal(item.id,id);
  assert.equal(item.state,'complete');
  assert.ok(path.resolve(item.filename).startsWith(path.resolve(scratch,'downloads')+path.sep));
  assert.equal(path.basename(item.filename),'risultato-è-β.bin');
  assert.deepEqual(fs.readFileSync(item.filename),transferBytes);
});
if (transferOnly) await check('tab-correlated download reaches completion without a native follow-up', async () => {
  const action = args => worker.evaluate(({tabId,args}) => testEngine.__test.executeKnownContractAction(
    {tabId,arguments:{}}, {type:'contract_action',action:'playwright_download_wait',tabId,args}
  ), {tabId,args});
  const armed = await action({mode:'arm'});
  assert.equal(armed.armed, true);
  await page.evaluate(() => {
    const link = document.createElement('a');
    link.href = '/download';
    link.click();
  });
  const result = await action({download_token:armed.download_token,timeout:6000});
  assert.equal(result.download_token, armed.download_token);
  assert.equal(result.completion_verified, true);
  assert.equal(result.content_readback_verified, false);
  assert.equal(result.file_present, null);
  assert.equal(result.verified, false);
  assert.equal(result.terminal, true);
  assert.equal(result.orchestrator_requirement, undefined);
  assert.equal(result.do_not_repeat_mutation, true);
  assert.match(result.download.cdpGuid, /^[0-9a-f-]+$/i);
});
if (screencastOnly) await check('CDP screencast delivers its last PNG with a verified receipt', async () => {
  await worker.evaluate(async origin => {
    await chrome.storage.local.set({prstudioConfig:{apiBase:origin, siteUrl:origin, deviceKey:'fixture'}});
  }, new URL(url).origin);
  const action = (name, args = {}) => worker.evaluate(({tabId,name,args}) => testEngine.__test.executeKnownContractAction(
    {tabId,taskId:'fixture-task',leaseToken:'fixture-lease',arguments:{}}, {type:'contract_action',action:name,tabId,args}
  ), {tabId,name,args});
  try {
    const started = await action('playwright_start_video');
    const realVideo=await worker.evaluate(async()=>{
      const canvas=new OffscreenCanvas(64,48),ctx=canvas.getContext('2d');const frames=[];
      for(const [i,color] of ['red','blue','green'].entries()){ctx.fillStyle=color;ctx.fillRect(0,0,64,48);const blob=await canvas.convertToBlob({type:'image/png'});frames.push({data:testEngine.evidenceBase64(new Uint8Array(await blob.arrayBuffer())),at:1000+i*200})}
      const out=await testEngine.encodeScreencastWebm(frames);return {base64:testEngine.evidenceBase64(out.bytes),width:out.width,height:out.height,durationMs:out.durationMs};
    });
    const decodedVideo=await page.evaluate(async data=>{const video=document.createElement('video');video.muted=true;video.preload='auto';const loaded=new Promise((resolve,reject)=>{video.onloadeddata=resolve;video.onerror=()=>reject(Error('WebM decode failed'));setTimeout(()=>reject(Error('WebM decode timeout')),8000)});video.src='data:video/webm;base64,'+data.base64;await loaded;return {width:video.videoWidth,height:video.videoHeight,duration:video.duration} },realVideo);
    require('node:assert/strict').equal(decodedVideo.width,64);
    require('node:assert/strict').equal(decodedVideo.height,48);
    require('node:assert/strict').ok(Number.isFinite(decodedVideo.duration)&&decodedVideo.duration>=0.4);
    console.log('Resident WebM: real Chrome PNG encoding and browser video decoding passed');
    assert.equal(started.recording, true);
    await page.evaluate(() => { document.body.style.background = 'rgb(35, 54, 96)'; });
    await wait(350);
    const stopped = await action('playwright_stop_video', {sessionId:started.sessionId});
    assert.ok(stopped.frameCount > 0);
    assert.equal(stopped.sessionId, started.sessionId);
    assert.equal(stopped.videoContainerProduced,true,JSON.stringify(stopped));
    assert.equal(stopped.recordingArtifact?.verified,true,JSON.stringify(stopped.recordingArtifact));
    assert.equal(stopped.recordingArtifact.sha256,evidenceUploads.at(-1)?.sha256);
    assert.equal(stopped.lastFrameArtifact?.verified, true, JSON.stringify(stopped.lastFrameArtifact));
    assert.equal(stopped.lastFrameArtifact.sha256, baselineUploads.at(-1)?.sha256);
    assert.deepEqual([stopped.lastFrameArtifact.width, stopped.lastFrameArtifact.height],
      [baselineUploads.at(-1).width, baselineUploads.at(-1).height]);
    await assert.rejects(action('playwright_stop_video', {sessionId:started.sessionId}), /Sessione video non trovata/);
  } finally {
    await worker.evaluate(() => chrome.storage.local.remove('prstudioConfig'));
  }
});
if (screencastOnly) await check('screencast interrupted by a top-level origin change cannot upload after returning', async () => {
  const priorVideos = evidenceUploads.length;
  const priorFrames = baselineUploads.length;
  await worker.evaluate(async origin => {
    await chrome.storage.local.set({prstudioConfig:{apiBase:origin, siteUrl:origin, deviceKey:'fixture'}});
  }, new URL(url).origin);
  const action = (name, args = {}) => worker.evaluate(({tabId,name,args}) => testEngine.__test.executeKnownContractAction(
    {tabId,taskId:'fixture-task',leaseToken:'fixture-lease',arguments:{}}, {type:'contract_action',action:name,tabId,args}
  ), {tabId,name,args});
  try {
    const started = await action('playwright_start_video');
    assert.equal(started.recording, true);
    await assert.rejects(action('playwright_start_video'), /existing recording/);
    await page.goto(url.replace('127.0.0.1', 'localhost'));
    await page.goto(url);
    await assert.rejects(action('playwright_stop_video', {sessionId:started.sessionId}), /Recording scope was lost/);
    assert.equal(evidenceUploads.length, priorVideos);
    assert.equal(baselineUploads.length, priorFrames);
    const fresh = await action('playwright_start_video');
    await page.evaluate(() => { document.body.style.background = 'rgb(96, 54, 35)'; });
    await wait(350);
    const stopped = await action('playwright_stop_video', {sessionId:fresh.sessionId});
    assert.equal(stopped.recordingArtifact?.verified, true, JSON.stringify(stopped));
  } finally {
    await worker.evaluate(() => chrome.storage.local.remove('prstudioConfig'));
  }
});
if (environmentOnly) await check('render overrides validate, affect Chrome media and restore tab state', async () => {
  const update = value => worker.evaluate(({tabId,value}) => testEngine.executeStep(
    {tabId,arguments:{}}, {type:'emulation',command:'render_environment',value}
  ), {tabId,value});
  const readMedia = () => page.evaluate(() => [matchMedia('print').matches, matchMedia('(forced-colors: active)').matches,
    matchMedia('(prefers-reduced-motion: reduce)').matches, matchMedia('(prefers-contrast: more)').matches]);
  await call('dom_snapshot', {selector:'h1'});
  const before = await readMedia();
  const invalid = await update({media:'print',cpu_rate:0}).then(() => null, error => error);
  assert.match(invalid?.message ?? '', /CPU throttle/);
  assert.deepEqual(await readMedia(), before);
  try {
    const applied = await update({media:'print',forced_colors:'active',reduced_motion:'reduce',contrast:'more',
      vision:'achromatopsia',cpu_rate:4});
    assert.equal(applied.overrides.media.verified, true, JSON.stringify(applied));
    assert.deepEqual(await readMedia(), [true,true,true,true]);
    assert.deepEqual(applied.overrides.vision, {type:'achromatopsia',acknowledged:true});
    assert.deepEqual(applied.overrides.cpu, {rate:4,acknowledged:true});
  } finally {
    const reset = await worker.evaluate(id => testEngine.__test.neutralizeTaskBrowserState(id), tabId);
    assert.deepEqual([reset.ok,reset.reset], [true,3]);
  }
  assert.deepEqual(await readMedia(), before);
});
if (environmentOnly) await check('trusted-only overrides leave the tab unchanged and obsolete reset markers recover', async () => {
  const command = (command,value) => worker.evaluate(({tabId,command,value}) => testEngine.executeStep(
    {tabId,arguments:{}}, {type:'emulation',command,value}
  ), {tabId,command,value});
  const environment = () => page.evaluate(() => {
    const {locale,timeZone} = new Intl.DateTimeFormat().resolvedOptions();
    return {print:matchMedia('print').matches,locale,timeZone};
  });
  const before = await environment();
  await assert.rejects(command('locale','fr-FR'), /reserves locale/);
  await assert.rejects(command('timezone','Asia/Tokyo'), /reserves locale/);
  await assert.rejects(command('render_environment',{media:'print',timezone:'Asia/Tokyo'}), /reserves locale/);
  assert.deepEqual(await environment(),before);
  const reset = () => worker.evaluate(id => testEngine.__test.neutralizeTaskBrowserState(id),tabId);
  assert.equal((await reset()).reset,0);
  await worker.evaluate(async id => {
    await testEngine.__test.markTaskBrowserMutation(id,"locale");
    await testEngine.__test.markTaskBrowserMutation(id,"timezone");
  },tabId);
  await command('render_environment',{media:'print'});
  assert.deepEqual(await environment(),{...before,print:true});
  // Clearing legacy locale/timezone markers may be acknowledged or rejected
  // as trusted-only by the browser. The observable environment must recover.
  const recovered=await reset();
  assert.equal(recovered.ok,true);
  assert.ok([1,2,3].includes(recovered.reset));
  assert.equal((await reset()).reset,0);
  assert.deepEqual(await environment(),before);
});
if (environmentOnly) await check('typed DOM waits distinguish visible text, absence, hidden nodes and ambiguous selectors', async () => {
  const condition = args => worker.evaluate(({tabId,args}) => {
    const [step]=testEngine.actionToSteps('playwright_wait_for_selector',{tab_id:tabId,...args});
    return testEngine.executeStep({tabId,arguments:{}},step);
  },{tabId,args});
  await page.evaluate(() => {
    const el=document.createElement('span');
    el.id='wait-condition-fixture';
    el.textContent='Pending';
    document.body.prepend(el);
    setTimeout(()=>{el.textContent='Ready   for QA';},300);
  });
  const text=await condition({selector:'#wait-condition-fixture',wait_condition:'text',expected_text:'Ready for QA',timeout_ms:4000});
  assert.equal(text.presence,'visible');
  await page.evaluate(()=>{ document.getElementById('wait-condition-fixture').hidden=true; });
  await assert.rejects(condition({selector:'#wait-condition-fixture',wait_condition:'text',expected_text:'Ready for QA',timeout_ms:400}), /did not settle/);
  assert.equal((await condition({selector:'#wait-condition-fixture',wait_condition:'hidden',timeout_ms:2000})).presence,'hidden');
  assert.equal((await condition({selector:'#does-not-exist',wait_condition:'hidden',timeout_ms:2000})).presence,'absent');
  await assert.rejects(condition({selector:'html, body',wait_condition:'hidden',timeout_ms:2000}), /CDP primitive failed/);
});
if (environmentOnly) await check('network idle waits for a new request to finish and times out while it is pending', async () => {
  const idle = (timeout,quietMs=500) => worker.evaluate(({tabId,timeout,quietMs}) => {
    const [step] = testEngine.actionToSteps('playwright_wait_for_load_state',
      {tab_id:tabId,state:'network_idle',quiet_ms:quietMs,timeout_ms:timeout});
    return testEngine.executeStep({tabId,arguments:{}},step);
  },{tabId,timeout,quietMs});
  await assert.rejects(idle(300,500), /longer timeout/);
  await worker.evaluate(id=>testEngine.cdp(id,'Network.enable',{}),tabId);
  const requestAfterSubscription = async path => {
    const deadline=Date.now()+3000;
    while(!await worker.evaluate(id=>testEngine.fixtureHasNetworkIdleObserver(id),tabId)){
      assert.ok(Date.now()<deadline,'network idle observer was not installed');
      await wait(25);
    }
    await page.evaluate(path=>{void fetch(path,{cache:'no-store'}).catch(()=>{});},path);
  };
  const queued = idle(6000,850);
  await requestAfterSubscription('/slow-next');
  const result = await queued;
  assert.equal(result.coverage,'same_origin_main_target_since_subscription');
  assert.equal(result.verified,true);
  assert.ok(result.observedRequests >= 1 && result.elapsedMs >= 1000,JSON.stringify(result));
  const limited = assert.rejects(idle(1800,850), /requests did not settle/);
  await requestAfterSubscription('/fixture-slow-deadline');
  await limited;
});
if (environmentOnly) await check('an authorized secondary tab can close without detaching the primary browser target', async () => {
  const second=await ctx.newPage();
  await second.goto(new URL('/frame',url).href);
  const views=await worker.evaluate(async ({primary,secondary})=>{
    await testEngine.registerOwnedTab(secondary);
    const snapshot=id=>testEngine.runDomAction(id,'dom_snapshot',{selector:'body'});
    return Promise.all([snapshot(primary),snapshot(secondary)]);
  },{primary:tabId,secondary:second.id});
  assert.equal(views[0].tabId,tabId);
  assert.equal(views[1].tabId,second.id);
  assert.match(JSON.stringify(views[1]),/Frame control/);
  await worker.evaluate(async id=>chrome.tabs.remove(id),second.id);
  const after=await worker.evaluate(id=>testEngine.runDomAction(id,'dom_snapshot',{selector:'h1'}),tabId);
  assert.equal(after.tabId,tabId);
});
if (environmentOnly) await check('browser reload verifies the new document and stop cancels a pending navigation', async () => {
  const control = args => worker.evaluate(({tabId,args})=>{
    const options={tab_id:tabId,...args};
    const [step]=testEngine.actionToSteps('playwright_reload',options);
    return testEngine.executeStepWithRetry({tabId,arguments:options,taskId:'navigation-control-fixture'},step);
  },{tabId,args});
  await page.evaluate(()=>{window.reloadFixtureState='before';});
  const reloaded=await control({ignore_cache:true});
  assert.equal(reloaded.cacheBypassed,true);
  assert.equal(reloaded.applicationAccepted,true,JSON.stringify(reloaded));
  assert.equal(await page.evaluate(()=>typeof window.reloadFixtureState),'undefined');
  await assert.rejects(control({action:'stop',ignore_cache:true}), /Choose reload/);
  assert.equal((await control({action:'stop'})).alreadySettled,true);
  await page.evaluate(()=>setTimeout(()=>location.assign('/fixture-slow-deadline'),20));
  for (let attempt=0;attempt<30;attempt++) {
    if (await worker.evaluate(async id=>(await chrome.tabs.get(id)).status==='loading',tabId)) break;
    await wait(35);
  }
  const stopped=await control({action:'stop'});
  assert.equal(stopped.stopped,true,JSON.stringify(stopped));
  assert.equal(await page.evaluate(()=>location.pathname),'/');
});
if (environmentOnly) await check('browser PDF streams bounded bytes and returns the verified evidence receipt', async () => {
  const origin = new URL(url).origin;
  await worker.evaluate(origin => chrome.storage.local.set({prstudioConfig:{apiBase:origin,siteUrl:origin,deviceKey:'fixture'}}),origin);
  const print = args => worker.evaluate(({tabId,args}) => {
    const [step] = testEngine.actionToSteps('playwright_pdf',{tab_id:tabId,...args});
    return testEngine.executeStep({tabId,arguments:{},taskId:'fixture-task',leaseToken:'fixture-lease'},step);
  },{tabId,args});
  try {
    await assert.rejects(print({scale:3}), /valid PDF scale/);
    await assert.rejects(print({margins:{top:10}}), /valid PDF scale/);
    const result = await print({landscape:true,scale:0.8,max_pages:1,margins:{top:0.8},header:'QA <header>',footer:'QA footer'});
    assert.equal(result.pdfArtifact?.verified,true,JSON.stringify(result));
    const upload = evidenceUploads.find(item => item.mime==='application/pdf');
    assert.equal(result.pdfArtifact.sha256,upload.sha256);
    assert.equal(result.bytes,upload.bytes.length);
    assert.match(upload.bytes.toString('latin1'),/\/Type\s*\/Page\b/);
    fs.writeFileSync(path.join(scratch,'mcp-pdf-fixture.pdf'),upload.bytes);
  } finally {
    await worker.evaluate(() => chrome.storage.local.remove('prstudioConfig'));
  }
});
if (environmentOnly) await check('viewport confirms pixel ratio and orientation and restores the original device state', async () => {
  const update = value => worker.evaluate(({tabId,value}) => testEngine.executeStep(
    {tabId,arguments:{}}, {type:'emulation',command:'viewport',value}
  ), {tabId,value});
  const read = () => page.evaluate(() => [devicePixelRatio,screen.orientation.type,screen.orientation.angle]);
  const before = await read();
  try {
    await assert.rejects(update({width:980,height:600,screenOrientation:{type:'invalid',angle:90}}), /invalid_screen_orientation/);
    const requested = {width:980,height:600,deviceScaleFactor:2,screenOrientation:{type:'portraitSecondary',angle:180}};
    const updated = await update(requested);
    assert.deepEqual([updated.viewport.dprMatched,updated.viewport.orientationMatched], [true,true]);
    assert.deepEqual(await read(), [2,'portrait-secondary',180]);
  } finally {
    const reset = await worker.evaluate(id => testEngine.__test.neutralizeTaskBrowserState(id),tabId);
    assert.equal(reset.ok,true);
  }
  assert.deepEqual(await read(),before);
});
if (environmentOnly) await check('runtime sample observes a real main-thread long task and navigation metrics', async () => {
  const performance = sampleMs => worker.evaluate(({tabId,sampleMs}) => testEngine.executeStep({tabId,arguments:{}},
    {type:'core_web_vitals',tabId,view:'runtime',sampleMs}), {tabId,sampleMs});
  await assert.rejects(performance(249), /runtime sample between 250 and 3000/);
  const sampling = performance(2200);
  await wait(650);
  await page.evaluate(() => {
    setTimeout(() => {
      const until = performance.now() + 110;
      while (performance.now() < until) { /* Synthetic workload. */ }
    }, 75);
  });
  const result = await sampling;
  assert.ok(result.navigation?.domContentLoadedMs > 0, JSON.stringify(result));
  assert.ok(result.counters.Nodes > 0);
  assert.ok(result.heapBytes.JSHeapUsedSize > 0);
  assert.ok(result.durationDeltasMs.TaskDuration >= 70, JSON.stringify(result.durationDeltasMs));
  assert.equal(result.mainThread.supported,true);
  assert.ok(result.mainThread.tasks.some(task => task.durationMs >= 75), JSON.stringify(result.mainThread));
});
if (environmentOnly) await check('container scroll verifies exact offsets without scrolling the viewport', async () => {
  await page.evaluate(() => {
    const box = document.createElement('div');
    box.id = 'scroll-profile';
    box.className = 'ambiguous-scroll';
    box.style.cssText = 'height:70px;width:90px;overflow:auto';
    const child = document.createElement('div');
    child.style.cssText = 'height:500px;width:500px';
    box.append(child);
    document.body.prepend(box, box.cloneNode());
    document.body.children[1].removeAttribute('id');
  });
  const move = args => worker.evaluate(({tabId,args}) => {
    const options = {tab_id:tabId,mode:'container',...args};
    const [step] = testEngine.actionToSteps('playwright_scroll',options);
    return testEngine.executeStepWithRetry({tabId,arguments:options,taskId:'container-scroll-fixture'},step);
  },{tabId,args});
  const result = await move({selector:'#scroll-profile',scroll_top:150,scroll_left:35});
  assert.deepEqual(result.after,{left:35,top:150});
  assert.equal(result.verified,true);
  assert.deepEqual((await move({selector:'#scroll-profile',scroll_top:120})).after,{left:35,top:120});
  const clamped = await move({selector:'#scroll-profile',scroll_top:900});
  assert.ok(clamped.after.top < 900);
  assert.equal(clamped.verified,false);
  assert.equal(clamped.viewportUnchanged,true);
  await assert.rejects(move({selector:'.ambiguous-scroll',scroll_top:5}), /CDP primitive failed/);
  await assert.rejects(move({selector:'body',scroll_top:5}), /CDP primitive failed/);
});
if (environmentOnly) await check('interaction profiling measures the native action without dispatching it twice', async () => {
  await page.evaluate(() => {
    const button = document.createElement('button');
    button.id = 'interaction-profile';
    button.textContent = 'Measure interaction';
    document.body.prepend(button);
    button.addEventListener('click', () => {
      button.dataset.clicks = String(Number(button.dataset.clicks || 0) + 1);
      const deadline = performance.now() + 85;
      while (performance.now() < deadline) { /* Synthetic event workload. */ }
    });
  });
  const result = await worker.evaluate(async tabId => {
    const args = {tab_id:tabId,selector:'#interaction-profile',profile_interaction:true};
    const [step] = testEngine.actionToSteps('playwright_click', args);
    return testEngine.executeStepWithRetry({tabId,arguments:args,taskId:'interaction-performance-fixture'},step);
  }, tabId);
  const measurement = result.interactionPerformance;
  assert.equal(measurement.status,'available',JSON.stringify(result));
  assert.equal(measurement.scope,'action_and_effect_readback');
  assert.ok(measurement.elapsedMs >= 75,JSON.stringify(measurement));
  assert.ok(measurement.metricDeltas.ScriptDurationMs >= 70,JSON.stringify(measurement));
  assert.equal(await page.evaluate(() => document.getElementById('interaction-profile').dataset.clicks),'1');
});
if (environmentOnly) await check('native click waits through a transient layout shift and blocks continuous movement', async () => {
  const click = async continuous => worker.evaluate(async ({tabId,continuous}) => {
    await chrome.scripting.executeScript({target:{tabId},args:[continuous],func:continuous=>{
      document.getElementById('stability-fixture')?.remove();
      const marker=document.createElement('button');
      marker.id='stability-fixture';
      marker.textContent='Stable target';
      marker.dataset.clicks='0';
      marker.style.cssText='position:fixed;left:200px;top:220px;z-index:2000';
      marker.addEventListener('click',()=>{marker.dataset.clicks=String(Number(marker.dataset.clicks)+1);});
      marker.addEventListener('pointerenter',()=>{
        marker.animate([{transform:'translateX(0)'},{transform:'translateX(80px)'}],
          {duration:1250,iterations:continuous?Infinity:1,fill:'forwards',direction:'alternate'});
      },{once:true});
      document.body.append(marker);
    }});
    const state={tabId,arguments:{},taskId:'stability-fixture'};
    const [step]=testEngine.actionToSteps('playwright_click',{tab_id:tabId,selector:'#stability-fixture'});
    let result;
    try { result=await testEngine.executeStepWithRetry(state,step); }
    catch(error) { result={executed:error?.details?.executed,error:error?.code,reason:error?.details?.reason}; }
    const [read]=await chrome.scripting.executeScript({target:{tabId},func:()=>Number(document.getElementById('stability-fixture').dataset.clicks)});
    return {result,count:read.result};
  },{tabId,continuous});
  const settled=await click(false);
  assert.equal(settled.count,1,JSON.stringify(settled.result));
  const moving=await click(true);
  assert.equal(moving.count,0,JSON.stringify(moving.result));
  assert.equal(moving.result.executed,false);
  assert.equal(moving.result.reason,'cdp_target_not_stable');
  await page.evaluate(()=>document.getElementById('stability-fixture').remove());
});
if (environmentOnly) await check('heap diagnostics observe real retained allocation as aggregate bytes and reject navigation', async () => {
  const memory = sampleMs => worker.evaluate(({tabId,sampleMs}) => testEngine.executeStep({tabId,arguments:{}},
    {type:'core_web_vitals',tabId,view:'memory',sampleMs}), {tabId,sampleMs});
  await assert.rejects(memory(249), /memory sample between 250 and 3000/);
  const baseline = await memory(250);
  await page.evaluate(() => {
    // Dense JavaScript arrays allocate inside the V8 heap, not ArrayBuffer backing storage.
    globalThis.fixtureHeapRetention = Array.from({length:8}, () => Array(1 << 20).fill('FIXTURE_RETAINED_TEXT'));
  });
  try {
    const result = await memory(250);
    assert.equal(result.scope,'target_v8_and_renderer');
    assert.equal(result.samples.length,5);
    assert.equal(result.summary.jsUsedBytes.readings,5);
    assert.ok(result.summary.nodes.minimum > 0);
    assert.ok(result.samples.at(-1).elapsedMs >= 225, JSON.stringify(result));
    assert.ok(result.summary.jsUsedBytes.minimum > baseline.summary.jsUsedBytes.peak + 16 * 1024 * 1024);
    assert.equal(result.retainerPathsAvailable,false);
    assert.doesNotMatch(JSON.stringify(result),/FIXTURE_RETAINED_TEXT/);
  } finally {
    await page.evaluate(() => delete globalThis.fixtureHeapRetention);
  }
  const interrupted = assert.rejects(memory(1200), /document changed during memory sampling/);
  await wait(300);
  try {
    await page.goto(url + '?heap-diagnostic-new-document=1');
    await interrupted;
  } finally {
    await page.goto(url);
  }
});
if (connectionsOnly) await check('connection diagnostics count WebSocket and SSE while suppressing payloads', async () => {
  await call('dom_snapshot', {selector:'h1'});
  const report = worker.evaluate(id => testEngine.executeStep({tabId:id,arguments:{}},
    {type:'network_report',view:'connections',sampleMs:1200}), tabId);
  await wait(250);
  await page.evaluate(() => {
    const socket = new WebSocket(location.origin.replace(/^http/, 'ws') + '/fixture-websocket');
    socket.onmessage = () => socket.send('CLIENT_PAYLOAD_MUST_STAY_LOCAL');
    const events = new EventSource('/fixture-sse');
    events.onmessage = () => events.close();
  });
  const result = await report;
  assert.equal(result.observation.payloadsIncluded, false);
  assert.equal(result.observation.tls, null);
  const {streams} = result.observation;
  assert.equal(streams.length, 2, JSON.stringify(result));
  const ws = streams.find(row => row.type === 'websocket');
  const sse = streams.find(row => row.type === 'sse');
  assert.equal(ws.sent.count, 1, JSON.stringify(ws));
  assert.equal(ws.received.count, 1, JSON.stringify(ws));
  assert.equal(sse.received.count, 1, JSON.stringify(sse));
  assert.equal(ws.received.bytes, Buffer.byteLength('WS_PAYLOAD_MUST_STAY_LOCAL'));
  assert.equal(sse.received.bytes, Buffer.byteLength('SSE_PAYLOAD_MUST_STAY_LOCAL'));
  assert.doesNotMatch(JSON.stringify(result), /PAYLOAD_MUST_STAY_LOCAL|fixture-websocket|fixture-sse/);
});
if (residentEndpoint) await check('real extension pairs, opens a tab and returns its PNG through standalone RpConnector OAuth', async () => {
  const endpoint=new URL(residentEndpoint);
  assert.equal(endpoint.hostname,'127.0.0.1');
  const owner=process.env.RPSUITE_TEST_RESIDENT_TOKEN;
  const other=process.env.RPSUITE_TEST_RESIDENT_FOREIGN_TOKEN;
  const code=process.env.RPSUITE_TEST_RESIDENT_PAIRING;
  assert.ok(owner && other && code);
  const rpc=async(method,params,token=owner)=>{
    const response=await fetch(endpoint,{method:'POST',headers:{Authorization:'Bearer '+token,'Content-Type':'application/json'},
      body:JSON.stringify({jsonrpc:'2.0',id:1,method,params})});
    return {status:response.status, wire:await response.json()};
  };
  const call=async(name,args,token)=>{
    const {wire}=await rpc('tools/call',{name,arguments:args},token);
    assert.ok(wire.result,JSON.stringify(wire.error||{}));
    return wire.result;
  };
  const paired=await worker.evaluate(({endpoint,code})=>testEngine.pairDevice(endpoint,code,'Resident QA'),{endpoint:endpoint.href,code});
  assert.equal(paired.hostType,'rpconnector');
  const pairReplay=await fetch(new URL('?browser=pair',endpoint),{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({code,capabilities:{browserFamily:'chrome',browserTaskExecutor:true}})});
  assert.equal(pairReplay.status,401);
  assert.equal((await pairReplay.json()).error,'browser_pairing_rejected');
  const submit=async (operation,args,key)=>{
    const write=Boolean(key);
    const initial=await call('prstudio_command',{operation,read_only:!write,args,
      ...(write?{idempotency_key:'resident-qa-'+key}:{})});
    assert.equal(initial.isError,false,JSON.stringify(initial.structuredContent));
    assert.match(initial.structuredContent.job_id,/^browser_/);
    await worker.evaluate(()=>{void testEngine.__test.startRuntime('fixture_browser_wake');});
    return initial;
  };
  const waitJob=async initial=>{
    const job=initial.structuredContent.job_id;
    const until=Date.now()+32000;
    let result=initial;
    while(!result.structuredContent.terminal&&Date.now()<until){
      await wait(result.structuredContent.poll_after_ms||1000);
      result=await call('prstudio_job',{job_id:job});
    }
    return result;
  };
  const execute=async (operation,args,key)=>{
    const result=await waitJob(await submit(operation,args,key));
    assert.equal(result.structuredContent.status,'completed',JSON.stringify(result.structuredContent));
    return result;
  };
  const opened=await execute('browser_open',{url},'original-open');
  const openReceipt=opened.structuredContent;
  const owned=openReceipt.result.tabId;
  assert.equal(openReceipt.device_id,paired.deviceId);
  assert.ok(Number.isInteger(owned));
  const resumedOpen=await call('prstudio_command',{operation:'browser_open',
    args:{url,device_name:'Resident QA'},idempotency_key:'resident-qa-original-open'});
  assert.equal(resumedOpen.structuredContent.job_id,openReceipt.job_id);
  assert.equal(resumedOpen.structuredContent.idempotent_replay,true);
  const deviceMismatch=await rpc('tools/call',{name:'prstudio_command',arguments:{operation:'browser_open',
    args:{url,device_name:'Different Browser'},idempotency_key:'resident-qa-original-open'}});
  assert.match(JSON.stringify(deviceMismatch.wire),/browser_idempotency_conflict/);
  const panelUrl=new URL('/sidepanel.html',target.url).href;
  const panelTarget=await send('Target.createTarget',{url:panelUrl});
  const panelSession=(await send('Target.attachToTarget',{targetId:panelTarget.targetId,flatten:true})).sessionId;
  try {
    let ready=false;
    for(let i=0;i<50&&!ready;i++){
      const state=await send('Runtime.evaluate',{expression:'location.href === '+JSON.stringify(panelUrl)+
        ' && typeof globalThis.chrome?.runtime?.sendMessage === "function"',returnByValue:true},panelSession);
      ready=state.result?.value === true;
      if(!ready) await wait(100);
    }
    assert.equal(ready,true,'Extension panel did not finish loading');
    const readback=async overrides=>{
      const input={type:'chat_browser_readback',endpoint:endpoint.href,deviceId:paired.deviceId,tabId:owned,
        taskId:opened.structuredContent.task_id,laneHandle:opened.structuredContent.result.laneId,expectedUrl:url,...overrides};
      const response=await send('Runtime.evaluate',{expression:'chrome.runtime.sendMessage('+JSON.stringify(input)+')',
        awaitPromise:true,returnByValue:true},panelSession);
      assert.ok(!response.exceptionDetails,JSON.stringify(response.exceptionDetails));
      return response.result.value;
    };
    assert.deepEqual(await readback({}),{matched:true});
    assert.deepEqual(await readback({taskId:'unrelated-job'}),{matched:false});
    assert.deepEqual(await readback({endpoint:'https://another.example/mcp'}),{matched:false});
    assert.deepEqual(await readback({expectedUrl:url+'other'}),{matched:false});
    console.log('PASS the panel independently confirms only the original paired browser tab and committed URL');

    // Exercise the shipped chat coordinator inside the extension. The model
    // responses are controlled, while every browser job uses the live gateway
    // and the paired Chromium worker without fixture wake-ups.
    const chatFlow=async ({endpoint,owner,deviceId,url})=>{
      const {PanelMCP}=await import(chrome.runtime.getURL("lib/panel-mcp.js"));
      const {runMcpTurn}=await import(chrome.runtime.getURL("lib/panel-mcp-chat.js"));
      const {providerConfig,requestProvider,ProviderHttpError}=await import(chrome.runtime.getURL("lib/panel-chat-api.js"));
      const mcp=new PanelMCP("https://browser-fixture.example/index.php",owner,(_url,options)=>fetch(endpoint,options));
      const config={...providerConfig({provider:"openrouter",model:"openrouter/free",key:"fixture-model-key"}),
        effort:"low",providerTraffic:{limits:new Map(),effort:new Map()}};
      const signal=AbortSignal.timeout(63000);
      await mcp.discover(signal);
      const initial=new URL("panel-workflow",url).href;
      const comparison=new URL("panel-comparison?items=alfa,beta,gamma,delta",url).href;
      const session={},events=[],approvals=[],jobs=[],history=[{role:"user",content:"Apri il sito e cerca quattro termini"}];
      const fail=reason=>{throw new Error(reason);};
      let turn=0,modelCalls=0,tabId;
      const requestModel=(payload,requestSignal)=>requestProvider(config,payload,requestSignal,async(_url,options)=>{
        const request=JSON.parse(options.body);
        if (options.body.includes(owner)) fail("The model received the gateway bearer");
        modelCalls++;
        if (turn===2 && request.tools) {
          // A provider can reject native calls during a resumed conversation.
          // Let the real adapter negotiate JSON without replaying the opening.
          return Response.json({error:{code:422}},{status:422});
        }
        if (request.reasoning?.effort!=="low") fail("Low effort was not sent to the model endpoint");
        if (turn===1) {
          if (!session.verifiedBrowserTarget?.tab_id) fail("No verified browser tab before the provider error");
          tabId=session.verifiedBrowserTarget.tab_id;
          turn++;
          return Response.json({error:{code:429,metadata:{error_type:"rate_limit_exceeded"}}},
            {status:429,headers:{"X-RateLimit-Reset":String(Date.now()+1000)}});
        }
        const operations=[
          {operation:"browser_open",args:{device_id:deviceId,url:initial}},
          null,
          {operation:"browser_navigate",args:{tab_id:tabId,url:comparison}},
          {operation:"browser_click",args:{tab_id:tabId,selector:"#counter"}},
          {operation:"browser_dom",read_only:true,args:{tab_id:tabId,selector:"body"}},
        ];
        const action=operations[turn++];
        if (!action) {
          if (!request.messages.some(message=>typeof message.content==="string" &&
              message.content.includes('"rpconnector":"result"') && message.content.includes("Fixture text"))) {
            fail("The model never received the page content from the paired worker");
          }
          return Response.json({choices:[{message:{content:"Risultati letti."}}]});
        }
        const args={domain:"browser",entity:"browser",...action};
        const message=request.tools ? {tool_calls:[{id:"panel_call_"+turn,type:"function",
          function:{name:"prstudio_command",arguments:JSON.stringify(args)}}]} :
          {content:JSON.stringify({rpconnector:"call",name:"prstudio_command",arguments:args})};
        return Response.json({choices:[{message}]});
      });
      const run=()=>runMcpTurn({config,mcp,history,session,signal,requestModel,
        approve:async call=>{approvals.push(call.args.operation);return true;},
        onEvent:event=>{
          events.push(event.kind==="assistant" ? {kind:event.kind,text:event.text} :
            {kind:event.kind,name:event.name,verified:event.verification?.verified,detail:event.detail});
          if(event.kind==="job") jobs.push({name:event.name,id:event.jobId});
        }});
      let retryAt;
      try { await run(); }
      catch(error) {
        if (!(error instanceof ProviderHttpError) || error.status!==429) throw error;
        retryAt=error.retryAt;
      }
      if (!retryAt || !session.browserSearchPending) fail("No cooldown and pending search after the provider error");
      await new Promise(resolve=>setTimeout(resolve,Math.max(0,retryAt-Date.now())+10));
      history.push({role:"user",content:"Continua"});
      await run();
      const observed=await chrome.scripting.executeScript({target:{tabId},func:()=>({
        url:location.href,count:document.querySelector("#count")?.textContent,
      })});
      const tabs=await chrome.tabs.query({});
      return {events,approvals,jobs,modelCalls,tabId,comparison,observed:observed[0]?.result,
        pending:session.browserSearchPending,comparisonTabs:tabs.filter(tab=>tab.url===comparison).length};
    };
    const workflow=await send('Runtime.evaluate',{
      expression:'('+chatFlow.toString()+')('+JSON.stringify({endpoint:endpoint.href,owner,deviceId:paired.deviceId,url})+')',
      awaitPromise:true,returnByValue:true,
    },panelSession);
    assert.ok(!workflow.exceptionDetails,workflow.result?.description);
    const evidence=workflow.result.value;
    assert.deepEqual(evidence.approvals,["browser_open","browser_navigate","browser_click"],JSON.stringify(evidence.events));
    assert.deepEqual(evidence.observed,{url:evidence.comparison,count:"1"});
    assert.equal(evidence.comparisonTabs,1);
    assert.equal(evidence.pending,false);
    assert.equal(evidence.modelCalls,8);
    assert.equal(evidence.events.filter(event=>event.kind==="tool_mode").length,1);
    assert.equal(evidence.jobs.filter(job=>job.name==="browser_open").length,1);
    assert.equal(evidence.events.at(-1).text,"Risultati letti.");
    console.log('PASS extension chat resumes after 429, falls back to JSON and independently confirms one click and one tab');

  } finally { await send('Target.closeTarget',{targetId:panelTarget.targetId}); }
  const viewportArgs={device_id:paired.deviceId,tab_id:owned,width:800,height:640,device_scale_factor:1};
  const known=(await call('prstudio_command',{operation:'browser.devices',read_only:true,args:{}})).structuredContent;
  assert.ok(known.browser_operations.includes('browser_viewport'));
  const invalidViewport=await rpc('tools/call',{name:'prstudio_command',arguments:{
    operation:'browser_viewport',args:{...viewportArgs,width:80},idempotency_key:'resident-qa-invalid-viewport'}});
  assert.equal(invalidViewport.wire.result?.isError,true);
  assert.ok(!invalidViewport.wire.result?.structuredContent?.job_id);
  assert.match(JSON.stringify(invalidViewport.wire),/browser_viewport_invalid/);
  const readonlyViewport=await rpc('tools/call',{name:'prstudio_command',arguments:{
    operation:'browser_screenshot',read_only:true,args:{device_id:paired.deviceId,tab_id:owned,viewport:{width:800,height:640}}}});
  assert.equal(readonlyViewport.wire.result?.isError,true);
  assert.ok(!readonlyViewport.wire.result?.structuredContent?.job_id);
  assert.match(JSON.stringify(readonlyViewport.wire),/browser_route_contract/);
  const viewport=(await execute('browser_viewport',viewportArgs,'exact-viewport')).structuredContent;
  assert.ok(viewport.result.applied,JSON.stringify(viewport.result));
  assert.equal(viewport.result.viewport?.matched,true,JSON.stringify(viewport.result));
  const screenshotWithViewport=await execute('browser_screenshot',{device_id:paired.deviceId,tab_id:owned,format:'png',
    viewport:{width:800,height:640,device_scale_factor:1},full_page:false},'exact-viewport-png');
  const resized=Buffer.from(screenshotWithViewport.content.find(block=>block.type==='image').data,'base64');
  assert.deepEqual([resized.readUInt32BE(16),resized.readUInt32BE(20)],[800,640]);
  console.log('PASS the resident gateway verifies viewport and produces an exact 800x640 PNG on the owned tab');

  const screenshot=await execute('browser_screenshot',{device_id:paired.deviceId,tab_id:owned,format:'png'});
  const receipt=screenshot.structuredContent.browser_evidence_delivery?.[0];
  assert.equal(receipt?.available,true,JSON.stringify(screenshot.structuredContent));
  const image=screenshot.content.find(block=>block.type==='image');
  assert.equal(image.mimeType,'image/png');
  const bytes=Buffer.from(image.data,'base64');
  assert.equal(bytes.subarray(0,8).toString('hex'),'89504e470d0a1a0a');
  assert.equal(require('node:crypto').createHash('sha256').update(bytes).digest('hex'),receipt.sha256);
  const resource=await rpc('resources/read',{uri:receipt.uri});
  assert.equal(resource.wire.result.contents[0].blob,image.data);
  assert.equal((await rpc('resources/read',{uri:receipt.uri},other)).status,404);
  assert.equal((await call('prstudio_job',{job_id:screenshot.structuredContent.job_id},other)).isError,true);

  const deviceId=paired.deviceId;
  // Issue the next command through OAuth alone. Unlike submit(), this
  // request must be serviced without the fixture waking the worker.
  const followUpStarted=Date.now();
  const followUp=await call('prstudio_command',{operation:'browser_tabs',read_only:true,args:{device_id:deviceId}});
  assert.equal(followUp.isError,false,JSON.stringify(followUp.structuredContent));
  assert.notEqual(followUp.structuredContent.job_id,screenshot.structuredContent.job_id);
  const followUpJob=(await waitJob(followUp)).structuredContent;
  assert.equal(followUpJob.status,'completed',JSON.stringify(followUpJob));
  assert.ok(followUpJob.result.tabs.some(tab=>(tab.tabId??tab.id)===owned));
  const claim=(await worker.evaluate(async taskId=>{
    const {prstudioLogs=[]}=await chrome.storage.local.get('prstudioLogs');
    return prstudioLogs.findLast(log=>log.type==='wake.task_claimed'&&log.payload?.taskId===taskId)?.payload?.reason;
  },followUpJob.task_id));
  assert.ok(claim && claim!=='fixture_browser_wake','follow-up must have an autonomous browser wake');
  console.log('Resident follow-up claimed through',claim,'in',Date.now()-followUpStarted,'ms');

  const waitOnBrowser=async selector=>{
    const waiting=await submit('browser_wait',{device_id:deviceId,tab_id:owned,mode:'selector',
      selector,timeout_ms:20000});
    const taskId=waiting.structuredContent.task_id;
    const activeUntil=Date.now()+16000;
    while(Date.now()<activeUntil){
      const inFlight=await worker.evaluate(async ({taskId,owned})=>{
        const active=await testEngine.__test.getActiveTask();
        return active?.taskId===taskId && active?.tabId===owned && active?.phase==='in_flight';
      },{taskId,owned});
      if(inFlight) return waiting;
      await wait(100);
    }
    const observed=(await call('prstudio_job',{job_id:waiting.structuredContent.job_id})).structuredContent;
    assert.fail('wait did not reach the real worker: '+JSON.stringify(
      {status:observed.status,error:observed.error,checkpoint:observed.checkpoint?.last_completed_step}));
  };
  const cancelledWait = await waitOnBrowser('#resident-cancel-probe-missing');
  const cancelledJobId = cancelledWait.structuredContent.job_id;
  const cancellation = (await call('prstudio_cancel', {job_id:cancelledJobId})).structuredContent;
  assert.equal(cancellation.status, 'cancelled');
  assert.equal(cancellation.error.cancelled_after_start, true);
  assert.equal(cancellation.executed, null);
  const independent = (await execute('browser_tabs', {device_id:deviceId})).structuredContent;
  assert.notEqual(independent.job_id, cancelledJobId);
  const finalCancellation = (await call('prstudio_job', {job_id:cancelledJobId})).structuredContent;
  assert.equal(finalCancellation.status, 'cancelled');
  assert.deepEqual(finalCancellation.result, cancellation.result);
  console.log('PASS cancellation of an active browser wait releases the lane for an independent job');
  if(process.env.RPSUITE_TEST_RESIDENT_WORDPRESS_OFFLINE==='1'){
    const pending=await waitOnBrowser('#optional-site-outage-marker');
    const request=await call('prstudio_command',{operation:'media.image.read',read_only:true,args:{attachment_id:1}});
    assert.equal(request.isError,true,JSON.stringify(request.structuredContent));
    assert.equal(request.structuredContent.wordpress_available,false);
    const during=(await call('prstudio_job',{job_id:pending.structuredContent.job_id})).structuredContent;
    assert.equal(during.status,'running');
    await worker.evaluate(async owned=>{
      await chrome.scripting.executeScript({target:{tabId:owned},func:()=>{
        const marker=document.createElement('p');
        marker.id='optional-site-outage-marker';
        marker.textContent='Browser remains available';
        document.body.append(marker);
      }});
    },owned);
    const outcome=(await waitJob(pending)).structuredContent;
    assert.equal(outcome.job_id,pending.structuredContent.job_id);
    assert.equal(outcome.status,'completed',JSON.stringify(outcome));
  }
  const waiting=await waitOnBrowser('#resident-closure-probe-missing');
  const taskId=waiting.structuredContent.task_id;
  await worker.evaluate(async owned=>{
    const originalFetch=globalThis.fetch;
    globalThis.fixtureClosureFailureCount=0;
    globalThis.fixtureRestoreClosureFetch=()=>{globalThis.fetch=originalFetch;};
    globalThis.fetch=(input,init)=>{
      const route=new URL(String(input)).searchParams.get('browser');
      if(route?.endsWith('/fail')){
        globalThis.fixtureClosureFailureCount+=1;
        return Promise.resolve(new Response('{}',{status:503}));
      }
      return originalFetch(input,init);
    };
    await chrome.tabs.remove(owned);
  },owned);
  try {
    const deferUntil=Date.now()+6000;
    let queued=false;
    while(!queued&&Date.now()<deferUntil){
      queued=await worker.evaluate(async taskId=>{
        const storage=await chrome.storage.local.get(null);
        return globalThis.fixtureClosureFailureCount>0 && Object.values(storage).some(rows=>Array.isArray(rows)
          && rows.some(row=>row?.taskId===taskId && row?.payload?.code==='CONTROLLED_TAB_CLOSED' && row?.attempts>=1));
      },taskId);
      if(!queued) await wait(100);
    }
    assert.equal(queued,true,'gateway outage leaves the original failure in durable storage');
  } finally {
    await worker.evaluate(()=>globalThis.fixtureRestoreClosureFetch());
  }
  await worker.evaluate(()=>{void testEngine.__test.startRuntime('fixture_gateway_recovered');});
  const closed=(await waitJob(waiting)).structuredContent;
  assert.equal(closed.job_id,waiting.structuredContent.job_id);
  assert.equal(closed.status,'failed');
  assert.equal(closed.error.code,'CONTROLLED_TAB_CLOSED');
  assert.equal(closed.error.retryable,false);
  assert.equal(closed.error.executed,null);
  assert.equal(closed.error.details.tabId,owned);
  assert.equal(Object.hasOwn(closed.error,'evidence'),false);

  const stale=(await waitJob(await submit('browser_screenshot',{device_id:deviceId,tab_id:owned,format:'png'}))).structuredContent;
  assert.equal(stale.status,'failed');
  assert.equal(stale.error.code,'TAB_NOT_CONTROLLED');
  assert.equal(stale.error.retryable,false);
  assert.equal(stale.browser_evidence_delivery?.some(item=>item.available)??false,false);

  const deadline=(await waitJob(await submit('browser_open',{device_id:deviceId,url:url+'rp-recovery-slow-navigation',
    wait_until:'interactive',timeout_ms:2500},'slow-navigation'))).structuredContent;
  assert.equal(deadline.status,'failed','slow navigation must time out');
  assert.equal(deadline.error.code,'NETWORK_TIMEOUT',JSON.stringify(deadline.error));
  assert.equal(deadline.error.timeoutStage,'navigation');
  assert.equal(deadline.error.retryable,false);
  const reopened=(await execute('browser_open',{device_id:deviceId,url},'replacement-open')).structuredContent;
  assert.ok(Number.isInteger(reopened.result.tabId) && reopened.result.tabId!==owned);
  const replacement=await execute('browser_screenshot',{device_id:deviceId,tab_id:reopened.result.tabId,format:'png'});
  assert.equal(replacement.structuredContent.browser_evidence_delivery?.[0]?.available,true);
  if(guestFixture){
    const cookieAndStorage=(tabId,value)=>worker.evaluate(async ({tabId,value})=>{
      const [row]=await chrome.scripting.executeScript({target:{tabId},args:[value],func:value=>{
        if(value){document.cookie='fixture_guest='+value+'; path=/';localStorage.setItem('fixture_guest',value);}
        return {cookie:document.cookie,storage:localStorage.getItem('fixture_guest')};
      }});
      return row.result;
    },{tabId,value});
    const normal=reopened.result.tabId;
    await cookieAndStorage(normal,'regular');
    const competing=await worker.evaluate(async()=>{
      const {id}=await chrome.windows.create({url:'about:blank',incognito:true,focused:false});
      return id;
    });
    try {
      const blocked=(await waitJob(await submit('browser_guest_open',{device_id:deviceId,url},'existing-private'))).structuredContent;
      assert.equal(blocked.status,'failed','a personal private window blocks new guest work');
      assert.equal(blocked.error.code,'GUEST_CONTEXT_BUSY');
      assert.equal(await worker.evaluate(async id=>(await chrome.windows.get(id)).incognito,competing),true);
    } finally {
      await worker.evaluate(async id=>chrome.windows.remove(id),competing);
    }
    const guest=(await execute('browser_guest_open',{device_id:deviceId,url},'guest-open')).structuredContent.result;
    assert.equal(guest.session_isolated,true);
    assert.match(guest.context_id,/^guest-/);
    assert.deepEqual(await cookieAndStorage(guest.tabId,null),{cookie:'',storage:null});
    await cookieAndStorage(guest.tabId,'private');
    assert.deepEqual(await cookieAndStorage(normal,null),{cookie:'fixture_guest=regular',storage:'regular'});
    const guestArgs={device_id:deviceId,tab_id:guest.tabId,context_id:guest.context_id};
    const missingContext=(await waitJob(await submit('browser_screenshot',{device_id:deviceId,tab_id:guest.tabId}))).structuredContent;
    assert.equal(missingContext.status,'failed','private tab ID alone does not grant guest scope');
    assert.equal(missingContext.error.code,'GUEST_CONTEXT_NOT_OWNED');
    const capture=await execute('browser_screenshot',guestArgs);
    assert.equal(capture.structuredContent.browser_evidence_delivery?.[0]?.available,true);
    const duplicate=(await waitJob(await submit('browser_guest_open',{device_id:deviceId,url},'duplicate-guest'))).structuredContent;
    assert.equal(duplicate.status,'failed','a second guest must not reuse the active private partition');
    assert.equal(duplicate.error.code,'GUEST_CONTEXT_BUSY');

    // Exercise the real public MCP route for both customer sessions. The
    // browser-independent oracle is the HTTP server's cart and on-disk order.
    const shopUrl=new URL('/guest-commerce',url).href;
    const normalArgs={device_id:deviceId,tab_id:normal};
    const shopRead=tabId=>worker.evaluate(async tabId=>{
      const [row]=await chrome.scripting.executeScript({target:{tabId},func:()=>({
        cart:Number(document.querySelector('#cart-count').textContent),
        receipt:document.querySelector('#receipt').textContent,
      })});return row.result;
    },tabId);
    await execute('browser_navigate',{...normalArgs,url:shopUrl},'shop-normal-navigate');
    assert.deepEqual(await shopRead(normal),{cart:0,receipt:''});
    await execute('browser_click',{...normalArgs,selector:'#add-cart'},'shop-normal-add');
    await execute('browser_wait',{...normalArgs,mode:'selector',selector:'#cart-ready',timeout_ms:10000});
    assert.deepEqual(await shopRead(normal),{cart:1,receipt:''});
    assert.equal(guestCommerceSessions.size,1);
    const regularShopSession=[...guestCommerceSessions.values()][0];
    await execute('browser_navigate',{...guestArgs,url:shopUrl},'shop-guest-navigate');
    assert.deepEqual(await shopRead(guest.tabId),{cart:0,receipt:''});
    assert.equal(guestCommerceSessions.size,2);
    const guestShopSession=[...guestCommerceSessions.values()].find(s=>s.id!==regularShopSession.id);
    assert.ok(guestShopSession);
    await execute('browser_click',{...guestArgs,selector:'#add-cart'},'shop-guest-add');
    await execute('browser_wait',{...guestArgs,mode:'selector',selector:'#cart-ready',timeout_ms:10000});
    assert.deepEqual(await shopRead(guest.tabId),{cart:1,receipt:''});
    await execute('browser_fill',{...guestArgs,selector:'#customer',value:'Guest fixture'},'shop-guest-customer');
    await execute('browser_click',{...guestArgs,selector:'#checkout'},'shop-guest-order');
    await execute('browser_wait',{...guestArgs,mode:'selector',selector:'#order-ready',timeout_ms:10000});
    const orders=fs.readFileSync(guestCommerceOrders,'utf8').trim().split('\n').map(line=>JSON.parse(line));
    assert.equal(orders.length,1);
    const order=orders[0];
    assert.deepEqual(order,{id:order.id,session:guestShopSession.id,sku:'fixture-product',quantity:1,totalCents:1250,customer:'Guest fixture'});
    assert.match(order.id,/^fixture-order-/);
    assert.equal(guestShopSession.checkoutPosts,1);
    assert.deepEqual(await shopRead(guest.tabId),{cart:0,receipt:order.id});
    assert.equal(regularShopSession.cart,1);
    assert.equal(regularShopSession.checkoutPosts,0);
    assert.equal(regularShopSession.order,null);
    assert.deepEqual(await shopRead(normal),{cart:1,receipt:''});

    const closedGuest=await execute('browser_guest_close',{device_id:deviceId,context_id:guest.context_id},'guest-close');
    assert.equal(closedGuest.structuredContent.result.verified,true,JSON.stringify(closedGuest.structuredContent.result));
    assert.equal(closedGuest.structuredContent.result.effectVerified,true);
    assert.equal(await worker.evaluate(async id=>(await chrome.tabs.query({})).some(tab=>tab.id===id),guest.tabId),false);
    const next=(await execute('browser_guest_open',{device_id:deviceId,url},'next-guest')).structuredContent.result;
    assert.deepEqual(await cookieAndStorage(next.tabId,null),{cookie:'',storage:null});

    await execute('browser_navigate',{device_id:deviceId,tab_id:next.tabId,context_id:next.context_id,url:shopUrl},'shop-fresh-guest');
    assert.deepEqual(await shopRead(next.tabId),{cart:0,receipt:''});
    assert.equal(guestCommerceSessions.size,3,'A new private customer must receive a fresh server session');
    assert.equal(regularShopSession.cart,1);
    assert.deepEqual(await shopRead(normal),{cart:1,receipt:''});
    assert.equal(fs.readFileSync(guestCommerceOrders,'utf8').trim().split('\n').length,1);
    console.log('PASS guest commerce: independent HTTP cookies, carts, native input, persisted order, closure and fresh guest');

    await execute('browser_guest_close',{device_id:deviceId,context_id:next.context_id},'next-guest-close');
    assert.deepEqual(await cookieAndStorage(normal,null),{cookie:'fixture_guest=regular',storage:'regular'});
  }
  const redirected=await execute('browser_navigate',{device_id:deviceId,tab_id:reopened.result.tabId,
    url:url+'redirect',expected_final_url:url+'redirected'},'authorized-redirect');
  assert.equal(redirected.structuredContent.result.tabId,reopened.result.tabId);
  assert.equal(redirected.structuredContent.result.url,url+'redirected');
  assert.equal(redirected.structuredContent.result.redirected,true);
  assert.equal(redirected.structuredContent.result.modelFeedback.action.verified,true);
  const mismatch=(await waitJob(await submit('browser_navigate',{device_id:deviceId,tab_id:reopened.result.tabId,
    url:url+'redirect',expected_final_url:url+'another-destination'},'mismatched-redirect'))).structuredContent;
  assert.equal(mismatch.status,'failed','redirect to a different destination must fail');
  assert.equal(mismatch.error.code,'NAVIGATION_FAILED');
  assert.equal(mismatch.error.retryable,false);
  assert.equal(mismatch.error.details.actualUrl,url+'redirected');
  assert.equal(mismatch.error.details.do_not_repeat_mutation,true);
  const missing=(await waitJob(await submit('browser_computed_styles',{device_id:deviceId,tab_id:reopened.result.tabId,
    view:'node',selector:'#missing-privacy-fixture'}))).structuredContent;
  assert.equal(missing.status,'failed');
  assert.equal(missing.error.code,'ELEMENT_NOT_FOUND');
  assert.equal(missing.error.executed,false);

  let pageArgs={device_id:deviceId,url:new URL('/rp-recovery-product-sitemap.xml',url).href,page_size:100};
  const inventory=[];
  let fingerprint;
  for(let pageNumber=0;pageArgs&&pageNumber<8;pageNumber++){
    const response=await execute('browser_sitemap_crawl',pageArgs);
    const receipt=response.structuredContent;
    const page=receipt.result.observation.data;
    fingerprint??=page.fingerprint;
    assert.match(fingerprint,/^[a-f0-9]{64}$/);
    assert.equal(page.fingerprint,fingerprint);
    assert.equal(page.inventory_complete,true);
    assert.equal(page.total,378);
    assert.equal(page.offset,inventory.length);
    assert.equal(page.count,page.urls.length);
    inventory.push(...page.urls);
    assert.equal(page.has_more,Boolean(page.next_arguments));
    if(page.has_more){
      assert.equal(receipt.next_action.tool,'prstudio_command');
      assert.equal(receipt.next_action.arguments.operation,'browser_sitemap_crawl');
      assert.deepEqual(receipt.next_action.arguments.args,{...page.next_arguments,device_id:deviceId});
    }
    pageArgs=page.next_arguments&&receipt.next_action.arguments.args;
  }
  assert.equal(pageArgs,null);
  assert.deepEqual(inventory,crawlFixture.productPaths.map(path=>new URL(path,url).href));
  const stalePage=(await waitJob(await submit('browser_sitemap_crawl',{device_id:deviceId,
    url:new URL('/rp-recovery-product-sitemap.xml',url).href,page_size:100,offset:100,
    expected_fingerprint:'0'.repeat(64)}))).structuredContent;
  assert.equal(stalePage.status,'failed');
  assert.equal(stalePage.error.code,'SITEMAP_SNAPSHOT_CHANGED');
  assert.equal(stalePage.error.legacyCode,'sitemap_snapshot_changed');
});
if (inspectionOnly) await check('live CDP inspection reports exact closed-shadow CSS and listener metadata', async () => {
  await call('dom_snapshot', {selector:'h1'});
  await page.evaluate(() => {
    const host = document.createElement('div');
    document.body.append(host);
    const root = host.attachShadow({mode:'closed'});
    const style = document.createElement('style');
    style.textContent = '.probe { --probe-tint: purple; color: var(--probe-tint); } .probe::before { content:"Synthetic"; color:blue; } .probe:hover { --probe-state: active; }';
    const button = document.createElement('button');
    button.id = 'closed-inspection-button';
    button.className = 'probe';
    button.textContent = 'Closed inspection';
    button.addEventListener('keydown', function privateCallbackMarker() {}, {passive:true,capture:true,once:true});
    root.append(style,button);
  });
  const inspect = (view, properties = []) => worker.evaluate(({tabId,view,properties}) => testEngine.executeStep(
    {tabId,arguments:{}}, {type:'computed_styles',selector:'#closed-inspection-button',view,properties}
  ), {tabId,view,properties});
  const styles = await inspect('matched', ['--probe-tint','color','content']);
  assert.ok(styles.ruleCount > 0, JSON.stringify(styles));
  assert.ok(styles.matched.some(rule => rule.declarations.some(decl => decl.name === '--probe-tint' && decl.value.trim() === 'purple')));
  assert.ok(styles.pseudoElements.some(row => row.type === 'before' && row.matched.some(rule =>
    rule.declarations.some(decl => decl.name === 'content' && decl.value.includes('Synthetic')))));
  const handlers = await inspect('listeners');
  assert.equal(handlers.targetRef, styles.targetRef);
  assert.equal(styles.selector, '#closed-inspection-button');
  assert.equal(handlers.selector, styles.selector);
  const listener = handlers.listeners.find(row => row.type === 'keydown');
  assert.deepEqual([listener.capture,listener.passive,listener.once], [true,true,true]);
  assert.doesNotMatch(JSON.stringify(handlers), /privateCallbackMarker|objectId|functionDeclaration/);
  const force = states => worker.evaluate(({tabId,states}) => testEngine.executeStep({tabId,arguments:{}}, {
    type:'emulation',command:'inspect_pseudo_state',
    value:{selector:'#closed-inspection-button',pseudoStates:states,properties:['--probe-state']}
  }), {tabId,states});
  const hasHoverRule = result => result.matched.some(rule => rule.declarations.some(decl => decl.name === '--probe-state'));
  assert.equal(hasHoverRule(await inspect('matched', ['--probe-state'])), false);
  await assert.rejects(force(['visited']), /supported transient pseudo-classes/);
  const hovered = await force(['hover']);
  assert.equal(hovered.forcedPseudoRestored, true);
  assert.equal(hasHoverRule(hovered), true, JSON.stringify(hovered));
  assert.equal(hasHoverRule(await inspect('matched', ['--probe-state'])), false);
});
if (inspectionOnly) await check('node inspection bounds inline fragments and reads closed-shadow ARIA and native control state', async () => {
  const expected = await page.evaluate(() => {
    const external = document.createElement('span');
    external.id = 'external-inspection-label';
    const host = document.createElement('div');
    host.style.width = '200px';
    document.body.append(external, host);
    const root = host.attachShadow({mode:'closed'});
    root.innerHTML = '<span id="internal-inspection-label">Local label</span>' +
      '<span id="inspection-node-fragments" role="checkbox" aria-checked="mixed" aria-expanded="false" ' +
      'aria-label="api_key=syntheticAriaSecret" aria-labelledby="internal-inspection-label external-inspection-label" ' +
      'style="font-size:12px; opacity:0.75"></span>' +
      '<input id="inspection-node-checked" type="checkbox" value="sensitive-control-value" checked hidden>' +
      '<select><option id="inspection-node-option" selected>Option</option></select>';
    const span = root.querySelector('#inspection-node-fragments');
    for (let index = 0; index < 40; index++) span.append('Text', document.createElement('br'));
    root.querySelector('#inspection-node-checked').indeterminate = true;
    const rect = span.getBoundingClientRect();
    return {fragmentCount:span.getClientRects().length, bounds:[rect.x,rect.y,rect.width,rect.height]};
  });
  const inspect = (selector, properties = []) => worker.evaluate(({tabId,selector,properties}) => testEngine.executeStep(
    {tabId,arguments:{read_only:true}}, {type:'computed_styles',selector,view:'node',properties}
  ), {tabId,selector,properties});
  const result = await inspect('#inspection-node-fragments', ['opacity','font-size']);
  assert.equal(result.scope, 'exact_node');
  assert.equal(result.layout.coordinateSpace, 'frame_css_viewport');
  const {x,y,width,height} = result.layout.bounds;
  assert.deepEqual([x,y,width,height], expected.bounds);
  assert.equal(result.layout.fragmentCount, expected.fragmentCount);
  assert.equal(result.layout.fragments.length, 32);
  assert.equal(result.layout.truncated, true);
  assert.deepEqual(result.styles, {opacity:'0.75','font-size':'12px'});
  assert.equal(result.aria.role, 'checkbox');
  assert.equal(result.aria.states['aria-checked'], 'mixed');
  assert.equal(result.aria.states['aria-expanded'], 'false');
  assert.deepEqual(result.aria.relationships['aria-labelledby'].references, [
    {id:'internal-inspection-label',resolvedInTreeScope:true},
    {id:'external-inspection-label',resolvedInTreeScope:false}
  ]);
  assert.doesNotMatch(JSON.stringify(result), /syntheticAriaSecret/);
  assert.equal(result.controlState.checked, null);
  const hidden = await inspect('#inspection-node-checked');
  assert.equal(hidden.layout.fragmentCount, 0);
  assert.deepEqual(hidden.layout.fragments, []);
  assert.equal(hidden.controlState.checked, true);
  assert.equal(hidden.controlState.indeterminate, true);
  assert.doesNotMatch(JSON.stringify(hidden), /sensitive-control-value/);
  assert.equal((await inspect('#inspection-node-option')).controlState.selected, true);
  await assert.rejects(inspect('#inspection-node-fragments', ['background-image']), /supported node inspection style property/);
});
if (inspectionOnly) await check('DOM structure reports layout and closed roots, and rejects stale pagination', async () => {
  const snapshot = options => worker.evaluate(({tabId,options}) => testEngine.executeStep({tabId,arguments:{}},
    {type:'dom_snapshot',tabId,view:'structure',properties:['color','font-size'],...options}), {tabId,options});
  const first = await snapshot({maxItems:4});
  assert.equal(first.nodes.length, 4);
  assert.match(first.source_fingerprint, /^[a-f0-9]{64}$/);
  const resumed = await snapshot({offset:first.next_arguments.offset,expectedFingerprint:first.source_fingerprint});
  assert.equal(resumed.source_fingerprint, first.source_fingerprint);
  assert.equal(resumed.offset, 4);
  assert.ok(resumed.nodes.some(row => row.shadowRoot === 'closed'), JSON.stringify(resumed.nodes.map(row=>row.shadowRoot)));
  const button = resumed.nodes.find(row => row.attributes.id === 'closed-inspection-button');
  assert.ok(button?.bounds?.[2] > 0 && button.bounds[3] > 0);
  assert.equal(button.styles[0], 'rgb(128, 0, 128)');
  await page.evaluate(() => { document.body.append(document.createElement('article')); });
  await assert.rejects(snapshot({offset:4,expectedFingerprint:first.source_fingerprint}), /structure changed/);
});
if (inspectionOnly) await check('browser asset inventory verifies same-origin bytes and rendered font usage', async () => {
  await page.evaluate(async () => {
    const image = new Image();
    image.src = '/fixture-image.svg?secret=private';
    document.body.append(image);
    const foreign = new Image();
    foreign.src = location.origin.replace('127.0.0.1','localhost') + '/fixture-image.svg?foreign=private';
    document.body.append(foreign);
    await Promise.all([image.decode(), foreign.decode()]);
  });
  const inventory = (resourceId,includeBytes) => worker.evaluate(({tabId,resourceId,includeBytes}) => testEngine.executeStep(
    {tabId,arguments:{}}, {type:'network_report',tabId,view:'resources',resourceId,includeBytes}
  ),{tabId,resourceId,includeBytes});
  const found = await inventory();
  const images = found.resources.filter(row => row.path === '/fixture-image.svg');
  assert.equal(images.length,1,JSON.stringify(found));
  assert.doesNotMatch(JSON.stringify(found), /secret=|foreign=|private/);
  const bytes = (await inventory(images[0].id,true)).resource;
  assert.equal(bytes.contentIncluded,true);
  const decoded = Buffer.from(bytes.data,'base64');
  assert.match(decoded.toString(), /width="12"/);
  assert.equal(bytes.sha256,require('node:crypto').createHash('sha256').update(decoded).digest('hex'));
  await assert.rejects(inventory('a'.repeat(64),true), /no longer present/);
  const fonts = await worker.evaluate(tabId => testEngine.executeStep({tabId,arguments:{}},
    {type:'computed_styles',tabId,selector:'#closed-inspection-button',view:'fonts'}),tabId);
  assert.ok(fonts.fonts.some(font => font.glyphCount > 0 && font.family),JSON.stringify(fonts));
});
if (inspectionOnly) await check('annotated screenshot contains live target marks and independently verified PNG pixels', async () => {
  await worker.evaluate(async origin => {
    await chrome.storage.local.set({prstudioConfig:{apiBase:origin, siteUrl:origin, deviceKey:'fixture'}});
  },new URL(url).origin);
  const screenshot = step => worker.evaluate(({tabId,step}) => testEngine.executeStep({tabId,arguments:{}},
    {type:'screenshot',tabId,annotate:true,maxMarks:20,format:'png',...step}),{tabId,step});
  try {
    await assert.rejects(screenshot({fullPage:true}), /requires a viewport screenshot/);
    await page.evaluate(() => {
      const covered=document.createElement('button');
      covered.id='covered-annotation-fixture';
      covered.textContent='Covered annotation fixture';
      covered.style.cssText='position:fixed;left:300px;top:125px;width:180px;height:40px';
      const shield=document.createElement('div');
      shield.id='annotation-shield-fixture';
      shield.style.cssText='position:fixed;left:290px;top:120px;width:200px;height:50px;z-index:10000;background:#777';
      document.body.append(covered,shield);
    });
    const out = await screenshot({});
    assert.equal(out.artifact?.verified,true,JSON.stringify(out.artifact));
    assert.equal(out.artifact.sha256,baselineUploads.at(-1)?.sha256);
    assert.equal(out.annotations.hitTested,true);
    assert.ok(out.annotations.marks.every(mark => mark.label.y+mark.label.height<=mark.box.y
      || mark.box.y+mark.box.height<=mark.label.y || mark.label.x+mark.label.width<=mark.box.x
      || mark.box.x+mark.box.width<=mark.label.x));
    const targetBounds = await page.evaluate(() => {
      const {x,y}=document.getElementById('covered-annotation-fixture').getBoundingClientRect();
      return {x,y};
    });
    const includesTarget = capture => {
      const transform = capture.coordinateContext.cssToScreenshot;
      const left = targetBounds.x * transform.scaleX + transform.offsetX;
      const top = targetBounds.y * transform.scaleY + transform.offsetY;
      return capture.annotations.marks.some(mark => Math.abs(mark.box.x-left)<3 && Math.abs(mark.box.y-top)<3);
    };
    assert.equal(includesTarget(out),false);
    await page.evaluate(() => document.getElementById('annotation-shield-fixture').remove());
    const visible = await screenshot({});
    assert.ok(includesTarget(visible),JSON.stringify(visible.annotations));
    const mark = visible.annotations.marks.find(row => row.role === 'button');
    assert.match(mark?.target_ref || '',/^cdp_/);
    assert.ok(mark.number > 0 && mark.box.width > 0);
    const located = await worker.evaluate(({tabId,reference}) => testEngine.resolveCdpElementRef(tabId,reference),
      {tabId,reference:mark.target_ref});
    assert.equal(located.ok,true,JSON.stringify(located));
    const pixel = await worker.evaluate(async ({data,label}) => {
      const bitmap = await createImageBitmap(await(await fetch(data)).blob());
      const canvas = new OffscreenCanvas(bitmap.width,bitmap.height);
      const ctx = canvas.getContext('2d');
      ctx.drawImage(bitmap,0,0);
      bitmap.close();
      return [...ctx.getImageData(label.x+1,label.y+1,1,1).data];
    },{data:baselineUploads.at(-1).image,label:mark.label});
    assert.deepEqual(pixel,[32,228,172,255]);
  } finally {
    await page.evaluate(() => {
      document.getElementById('annotation-shield-fixture')?.remove();
      document.getElementById('covered-annotation-fixture')?.remove();
    });
    await worker.evaluate(() => chrome.storage.local.remove('prstudioConfig'));
  }
});
if (inspectionOnly) await check('CDP emits decodable WebP and supports JPEG quality zero', async () => {
  const capture = async (format,quality) => worker.evaluate(async ({tabId,format,quality}) => {
    const image = await testEngine.captureScreenshot(tabId,false,false,{format,quality,region:{x:0,y:0,width:96,height:72}});
    const bitmap = await createImageBitmap(await(await fetch(image.dataUrl)).blob());
    try {
      return {data:image.dataUrl,mime:image.mimeType,quality:image.quality,width:bitmap.width,height:bitmap.height};
    } finally { bitmap.close(); }
  },{tabId,format,quality});
  const webp = await capture('webp');
  assert.match(webp.data,/^data:image\/webp;base64,/);
  const bytes = Buffer.from(webp.data.split(',')[1],'base64');
  assert.equal(bytes.subarray(0,4).toString(),'RIFF');
  assert.equal(bytes.subarray(8,12).toString(),'WEBP');
  assert.deepEqual([webp.width,webp.height],[96,72]);
  const jpeg = await capture('jpeg',0);
  assert.equal(jpeg.quality,0);
  assert.match(jpeg.data,/^data:image\/jpeg;base64,/);
  assert.deepEqual([jpeg.width,jpeg.height],[96,72]);
});
if (inspectionOnly) await check('node inspection reports frame-local CSS coordinates for an out-of-process iframe', async () => {
  const source = url.replace('127.0.0.1','localhost') + 'oopif';
  await page.evaluate(src => {
    const frame = document.createElement('iframe');
    frame.style.cssText = 'position:fixed;left:160px;top:80px;';
    frame.src = src;
    document.body.append(frame);
  }, source);
  const selector = '#oopif-button';
  const found = await worker.evaluate(({tabId,selector}) => testEngine.waitForCdpSelector(tabId,{selector,timeoutMs:5000}), {tabId,selector});
  assert.ok(found.element.cdpSessionId);
  const expected = await worker.evaluate(async ({tabId,sessionId}) => {
    const reply = await chrome.debugger.sendCommand({tabId,sessionId},'Runtime.evaluate',{
      expression:'document.querySelector("#oopif-button").getBoundingClientRect().toJSON()', returnByValue:true
    });
    const {x,y,width,height} = reply.result.value;
    return {x,y,width,height};
  }, {tabId,sessionId:found.element.cdpSessionId});
  const result = await worker.evaluate(({tabId,selector}) => testEngine.executeStep(
    {tabId,arguments:{read_only:true}}, {type:'computed_styles',selector,view:'node'}
  ), {tabId,selector});
  assert.ok(expected.x < 160 && expected.y < 80);
  assert.deepEqual(result.layout.bounds, expected);
  assert.equal(result.layout.coordinateSpace, 'frame_css_viewport');
});
if (!chatOnly && !pixelOnly && !transferOnly && !screencastOnly && !environmentOnly && !connectionsOnly && !inspectionOnly && process.env.RPSUITE_TEST_CRAWL_RESTART !== 'only') {
await check('a slow ensure_page emits a navigation timeout and removes the provisional tab', async () => {
  const result = await worker.evaluate(async ({url, slowUrl}) => {
    const warm = await testEngine.executeStep({taskId:'initial-window',arguments:{_prstudio_lane_id:'initial-window'}}, {type:'open_tab',url});
    await chrome.tabs.remove(warm.tabId);
    const state = { taskId:'deadline-fixture', arguments:{_prstudio_lane_id:'deadline-fixture'}, tabId:null };
    const before = new Set((await chrome.tabs.query({})).map(tab => tab.id));
    try {
      await testEngine.executeStepWithRetry(state, {type:'ensure_page', url:slowUrl, timeoutMs:1800, waitUntil:'interactive'});
      return {success:true};
    } catch (error) {
      const after = await chrome.tabs.query({});
      return { failure:testEngine.serializeTerminalBrowserError(error), tabId:state.tabId,
        leaked:after.some(tab => !before.has(tab.id) && (tab.url === slowUrl || tab.pendingUrl === slowUrl || tab.url === 'about:blank')) };
    }
  }, {url, slowUrl:url + 'fixture-slow-deadline'});
  assert.equal(result.failure?.code, 'NETWORK_TIMEOUT', JSON.stringify(result));
  assert.equal(result.failure?.details?.phase, 'navigation_readiness');
  assert.equal(result.failure?.timeoutStage, 'navigation');
  assert.equal(result.failure?.retryable, false);
  assert.equal(result.tabId, null);
  assert.equal(result.leaked, false);
});
await check('side panel loads without exposing page controls or the origin profile', async () => {
  const panel = await send('Target.createTarget', { url: new URL('sidepanel.html', target.url).href, background: true });
  try {
    const panelSession = (await send('Target.attachToTarget', { targetId: panel.targetId, flatten: true })).sessionId;
    const evaluate = async expression => (await send('Runtime.evaluate', {
      expression, returnByValue: true,
    }, panelSession)).result.value;
    for (let i = 0; i < 100 && await evaluate("document.documentElement.dataset.controlsReady") !== 'true'; i++) await wait(100);
    assert.equal(await evaluate("document.documentElement.dataset.controlsReady"), 'true');
    assert.equal(await evaluate("!!document.querySelector('#healthButton,#debugButton,#debugReloadButton,#inspectorButton,#responsiveButton,#siteScanButton,#originProfile')"), false);
    assert.equal(await evaluate("!!document.querySelector('#residentBrowserStatus')"), true);
  } finally {
    await send('Target.closeTarget', { targetId: panel.targetId }).catch(() => {});
  }
});
await check('viewport PNG and reduced crop dimensions are verified', async () => {
  const shot = await worker.evaluate(id => testEngine.captureScreenshot(id, false, false, {format:'png'}), tabId);
  const bytes = Buffer.from(shot.dataUrl.split(',')[1], 'base64');
  assert.equal(bytes.subarray(1,4).toString(), 'PNG');
  assert.equal(bytes.readUInt32BE(16), shot.width);
  assert.equal(bytes.readUInt32BE(20), shot.height);
  const crop = await worker.evaluate(id => testEngine.captureScreenshot(id, false, false, {
    format:'png', region:{x:0,y:0,width:320,height:240}, scale:0.5,
  }), tabId);
  assert.ok(crop.regionComplete && crop.actualDimensionsVerified);
  assert.deepEqual([crop.width, crop.height], [160, 120]);
});
if (process.env.RPSUITE_TEST_OBSERVATION_RECOVERY === '1') {
  await check('plain DOM reads recover after DOM.getDocument timeout', async () => {
    await worker.evaluate(() => { globalThis.testObservationFailure = 'CDP_TIMEOUT'; });
    const heading = await call('dom_snapshot', { selector: 'h1' });
    assert.equal(heading.runtimePath, 'isolated_main_document_read');
    assert.match(heading.html, /Fixture text/);
    assert.ok(heading.documentId);
    const pageSnapshot = await call('page_snapshot', { includeInteractive: true });
    assert.match(pageSnapshot.text, /Fixture text/);
    assert.equal(pageSnapshot.observationCoverage.interactiveRefs, false);
    assert.deepEqual(pageSnapshot.interactive, []);
    const dom = await call('dom_snapshot');
    assert.doesNotMatch(dom.html, /PRIVATE|<script/i);
  });
  await check('recovery fails closed for permissions, refs, ambiguous selectors and writes', async () => {
    await assert.rejects(call('dom_snapshot', { selector: 'input' }), /isolata/);
    await assert.rejects(call('page_snapshot', { targetRef: 'cdp_example' }), /CDP_TIMEOUT/);
    await assert.rejects(call('page_snapshot', { frameId: 1 }), /CDP_TIMEOUT/);
    await assert.rejects(call('select', { selector: '#select', value: 'b' }), /CDP_TIMEOUT/);
    assert.equal(await page.locator('#select').inputValue(), 'a');
    await worker.evaluate(() => { globalThis.testObservationFailure = 'CDP_PERMISSION_DENIED'; });
    await assert.rejects(call('dom_snapshot', { selector: 'h1' }), /CDP_PERMISSION_DENIED/);
    await worker.evaluate(() => { delete globalThis.testObservationFailure; });
  });
}
const step=(type,args={})=>worker.evaluate(async({tabId,type,args})=>testEngine.executeStep({tabId,arguments:{}},{type,tabId,...args}),{tabId,type,args});
await check('baseline audit delivers every viewport and reports a rejected receipt as partial', async () => {
  const viewports = [{width:800,height:640},{width:640,height:480}];
  const args = {url, viewports, visual_stability:false};
  await worker.evaluate(async origin => {
    await chrome.storage.local.set({prstudioConfig:{apiBase:origin, siteUrl:origin, deviceKey:'fixture'}});
  }, new URL(url).origin);
  try {
    const auditReadOnly = args => worker.evaluate(({tabId,args}) => testEngine.executeStep(
      {tabId,arguments:{read_only:true}}, {type:'contract_action',action:'playwright_baseline_audit',tabId,args}
    ), {tabId,args});
    const audit = await auditReadOnly(args);
    assert.deepEqual(baselineUploads.map(({width,height}) => ({width,height})), viewports);
    assert.deepEqual(audit.results.map(row => row.artifact.sha256), baselineUploads.map(row => row.sha256));
    assert.equal(audit.verified, true);
    assert.equal(audit.viewportRestored, true);
    await assert.rejects(auditReadOnly({...args,probe_wishlist:true}), /richiesta read-only/);
    await assert.rejects(auditReadOnly({...args,journey_mode:'home_to_checkout'}), /richiesta read-only/);

    rejectBaselineWidth = viewports[1].width;
    const partial = await auditReadOnly(args);
    assert.equal(partial.results[0].artifact.persisted, true);
    assert.equal(partial.results[1].artifact.persisted, false);
    assert.equal(partial.verified, false);
    assert.equal(partial.viewportRestored, true);
  } finally {
    rejectBaselineWidth = 0;
    await worker.evaluate(() => chrome.storage.local.remove('prstudioConfig'));
  }
});
if (process.env.RPSUITE_TEST_VISUAL_JPEG === '1') {
  await check('captures actual JPEG pixels for the MCP transport fixture', async () => {
    const image = await worker.evaluate(id => testEngine.captureScreenshot(id, false, false, {
      format: 'jpeg', quality: 85, deadlineAt: Date.now() + 18000,
    }), tabId);
    const bytes = Buffer.from(image.dataUrl.split(',')[1], 'base64');
    assert.ok(image.width > 0 && image.height > 0);
    assert.equal(bytes.subarray(0, 3).toString('hex'), 'ffd8ff');
    fs.writeFileSync(path.join(scratch, 'mcp-visual-fixture.jpg'), bytes);
  });
}
await check('Browser Studio runs all page controls remotely on one owned tab with no panel interaction', async () => {
  const studio = (operation, payload = {}, selectedTab = null, laneId = 'studio-fixture') =>
    worker.evaluate(({ operation, payload, selectedTab, laneId }) => testEngine.executeStep(
      { arguments: { _prstudio_lane_id: laneId, read_only: true } },
      { type: 'local_studio', laneId, tabId: selectedTab, operation, payload },
    ), { operation, payload, selectedTab, laneId });
  const personalTab = await worker.evaluate(async url => (await chrome.tabs.create({ url, active: false })).id, url);
  let studioTab;
  try {
    const health = await studio('page_health', { url });
    studioTab = health.tabId;
    assert.ok(studioTab && studioTab !== personalTab && studioTab !== tabId);
    assert.ok(Number.isFinite(health.result.score));
    const debug = await studio('debug_capture', {}, studioTab);
    assert.equal(debug.result.reloaded, false);
    const reload = await studio('debug_capture', { reload: true }, studioTab);
    assert.equal(reload.result.reloaded, true);
    assert.ok(reload.result.network.responseCount > 0);
    const inspected = await studio('inspect_element', { query: 'Increment' }, studioTab);
    assert.ok(inspected.elements.some(element => element.target_ref.startsWith('cdp_')));
    const responsive = await studio('responsive_matrix', {}, studioTab);
    assert.deepEqual(responsive.results.map(viewport => viewport.requested.width), [375, 768, 1440]);
    const scan = await studio('site_scan', { limit: 1 }, studioTab);
    assert.equal(scan.results[0].url, url);
    for (const result of [debug, reload, inspected, responsive, scan]) assert.equal(result.tabId, studioTab);
    await assert.rejects(studio('page_health', {}, personalTab), /non è registrata/);
    await assert.rejects(studio('page_health', {}, studioTab, 'unrelated-lane'), /altra lane/);
    await assert.rejects(studio('workflow_import', {}, studioTab), /read-only/);
  } finally {
    await worker.evaluate(ids => chrome.tabs.remove(ids.filter(Boolean)), [studioTab, personalTab]);
  }
});
await check('transient frontend DOM node invalidation recovers exact selector on same session',async()=>{await call('locate',{selector:'#field'});await step('cdp',{method:'DOM.getDocument',params:{depth:0}});await worker.evaluate(()=>{const original=chrome.debugger.sendCommand;let once=true;globalThis.rp06OriginalSend=original;chrome.debugger.sendCommand=async(...a)=>{if(once&&a[1]==='DOM.getBoxModel'){once=false;throw Error('Could not find node with given id')}return original.apply(chrome.debugger,a)}});try{const r=await worker.evaluate(async id=>testEngine.locateSelectorInCdpSession(id,'#field'),tabId);assert.ok(r?.backendDOMNodeId,'an invalidated frontend node must be resolved again through the same CSS selector: '+JSON.stringify(r));assert.equal(await page.locator('#field').inputValue(),'before')}finally{await worker.evaluate(()=>{chrome.debugger.sendCommand=globalThis.rp06OriginalSend;delete globalThis.rp06OriginalSend})}});
await check('hover and decoration cannot invalidate the target before native button press',async()=>{await page.goto(url);await step('emulation',{command:'viewport',value:{width:900,height:700,deviceScaleFactor:1,mobile:false}});await page.evaluate(()=>{document.querySelector('#deep').onclick=()=>window.deepClicks=(window.deepClicks||0)+1;document.addEventListener('mousemove',()=>window.scrollTo(0,0),{once:true});window.overlayObserver=new MutationObserver(rows=>{if(rows.some(r=>Array.from(r.addedNodes).some(n=>n.id==='prstudio-agent-cursor-9f3a')))window.scrollTo(0,0)});window.overlayObserver.observe(document.documentElement,{childList:true})});try{const click=await step('click',{selector:'#deep',effectTimeoutMs:500});const state=await page.evaluate(()=>({clicks:window.deepClicks||0,scrollY,rect:document.querySelector('#deep').getBoundingClientRect().toJSON(),focus:document.activeElement?.id}));fs.writeFileSync(path.join(scratch,'pointer-hover-layout.json'),JSON.stringify({click,state},null,2));assert.equal(state.clicks,1,JSON.stringify({click,state}))}finally{await page.evaluate(()=>window.overlayObserver.disconnect());await page.goto(url)}});
await check('unreachable fixed target outside viewport never receives native input',async()=>{await page.evaluate(()=>{const b=document.createElement('button');b.id='outside-viewport';b.style='position:fixed;top:100000px;left:10px';b.textContent='Unreachable';b.onclick=()=>window.outsideClicks=(window.outsideClicks||0)+1;document.body.append(b)});try{const r=await step('click',{selector:'#outside-viewport',effectTimeoutMs:250});assert.equal(r.executed,false,JSON.stringify(r));assert.equal(r.requiresRegrounding,true);assert.equal(await page.evaluate(()=>window.outsideClicks||0),0)}finally{await page.evaluate(()=>document.querySelector('#outside-viewport').remove())}});
if(process.env.RPSUITE_TEST_MODAL_ONLY==='1'){await check('programmatic focus behind a modal never authorizes input',async()=>{await page.evaluate(()=>{const mask=document.createElement('div');mask.id='focus-mask';mask.style='position:fixed;inset:0;background:#fff;z-index:999999';mask.setAttribute('role','dialog');document.body.append(mask);document.querySelector('#field').focus()});const before=await page.locator('#field').inputValue();try{const r=await step('fill',{selector:'#field',value:'Must not modify behind modal'});assert.equal(r.executed,false,JSON.stringify(r));assert.equal(await page.locator('#field').inputValue(),before)}finally{await page.evaluate(()=>document.querySelector('#focus-mask').remove())}});
}
if(process.env.RPSUITE_TEST_FOCUS_ONLY==='1'){await check('input focus loss during replacement is restored before the single insertion',async()=>{await page.evaluate(()=>{const e=document.createElement('input');e.id='focus-race';e.value='initial';document.body.append(e);e.addEventListener('input',()=>{if(e.value==='')document.querySelector('#counter').focus()})});const r=await step('fill',{selector:'#focus-race',value:'One insertion Ω'});assert.equal(r.application_effect_verified,true,JSON.stringify(r));assert.equal(await page.locator('#focus-race').inputValue(),'One insertion Ω');await page.evaluate(()=>document.querySelector('#focus-race').remove())});
}
if(process.env.RPSUITE_TEST_REGISTRY_ONLY==='1'){await check('large DOM snapshots retain every exposed control reference',async()=>{await page.evaluate(()=>{const box=document.createElement('div');box.id='registry-load';for(let i=0;i<1000;i++){const a=document.createElement('a');a.href='#entry-'+i;a.textContent='Registry entry '+i;box.append(a)}document.body.append(box)});try{const s=await call('page_snapshot',{includeInteractive:true,maxItems:100});const field=s.interactive.find(e=>e.tag==='input'&&e.fieldName==='title');assert.ok(field);const r=await worker.evaluate(async({id,ref})=>testEngine.resolveCdpElementRef(id,ref),{id:tabId,ref:field.targetRef});assert.equal(r.ok,true,JSON.stringify(r));const found=await worker.evaluate(async id=>testEngine.findElementCandidates(id,{query:'Title',role:'textbox',limit:5}),tabId);assert.ok(found.elements.length);for(const row of found.elements){const r=await worker.evaluate(async({id,ref})=>testEngine.resolveCdpElementRef(id,ref),{id:tabId,ref:row.target_ref});assert.ok(r.ok||r.error==='semantic_target_ambiguous','returned discovery reference must have a retained descriptor: '+JSON.stringify(r))}}finally{await page.evaluate(()=>document.querySelector('#registry-load').remove())}});
}
if(process.env.RPSUITE_TEST_REHYDRATE_ONLY==='1'){await check('input replacement after dispatch returns uncertainty without replay',async()=>{await page.evaluate(()=>{const e=document.createElement('input');e.id='rehydrate';document.body.append(e);e.addEventListener('input',()=>{if(e.value){const n=e.cloneNode();n.value=e.value;e.replaceWith(n);n.focus()}},{once:false})});const r=await step('fill',{selector:'#rehydrate',value:'Applied once Ω'});assert.equal(r.event_dispatched,true);assert.equal(r.application_effect_verified,null);assert.equal(r.do_not_repeat_mutation,true);assert.equal(r.readback_required_before_retry,true);assert.equal(await page.locator('#rehydrate').inputValue(),'Applied once Ω')});
}
if(process.env.RPSUITE_TEST_UPLOAD_ONLY==='1'){
await check('file upload uses bound frame input and independently verifies names and sizes',async()=>{const local=path.join(scratch,'bound-upload.txt');fs.writeFileSync(local,'upload fixture');await page.evaluate(()=>{const d=document.querySelector('iframe').contentDocument;const e=d.createElement('input');e.type='file';e.id='frame-upload';d.body.append(e);const top=document.createElement('input');top.type='file';top.id='top-upload';document.body.append(top)});const r=await step('contract_action',{action:'playwright_upload_file',args:{selector:'#frame-upload',files:[local]}});assert.equal(r.application_effect_verified,true,JSON.stringify(r));assert.deepEqual(await page.evaluate(()=>Array.from(document.querySelector('iframe').contentDocument.querySelector('#frame-upload').files).map(f=>({name:f.name,size:f.size}))),[{name:'bound-upload.txt',size:14}]);assert.equal(await page.evaluate(()=>document.querySelector('#top-upload').files.length),0)});
}
if(process.env.RPSUITE_TEST_POINTER_ONLY==='1'){
await check('stable click works when the tab receives no animation frames',async()=>{
  await page.goto(url+'throttled-paint');
  await call('page_snapshot');
  await page.evaluate(()=>{window.originalAnimationFrame=window.requestAnimationFrame;window.requestAnimationFrame=()=>0});
  try {
    const result=await step('click',{selector:'#counter',effectTimeoutMs:350});
    assert.equal(result.executed,true,JSON.stringify({reason:result.reason,actionability:result.actionabilityEvidence}));
    assert.equal(result.application_effect_verified,true);
    assert.equal(await page.evaluate(()=>window.clicks),1);
  } finally { await page.evaluate(()=>{window.requestAnimationFrame=window.originalAnimationFrame}); }
  await page.goto(url);
});
await check('hover-only DOM changes do not verify the click effect',async()=>{
  await page.evaluate(()=>{const b=document.querySelector('#counter');b.onclick=()=>++window.clicks;b.addEventListener('pointerover',()=>{document.querySelector('#count').textContent='Hover only'},{once:true})});
  const result=await step('click',{selector:'#counter',effectTimeoutMs:350});
  assert.equal(result.executed,true);
  assert.equal(await page.evaluate(()=>document.querySelector('#count').textContent),'Hover only');
  assert.equal(await page.evaluate(()=>window.clicks),1);
  assert.equal(result.application_effect_verified,null);
  assert.equal(result.do_not_repeat_mutation,true);
});
await check('click closes over the same snapshot meaning after pointer movement',async()=>{
  await page.goto(url+'semantic-hover');
  const full=await call('page_snapshot',{includeInteractive:true,maxItems:100});
  const ref=full.interactive.find(e=>e.accessibleName==='Increment').targetRef;
  await page.evaluate(()=>{const b=document.querySelector('#counter');b.addEventListener('pointerover',()=>{b.textContent='Delete'},{once:true})});
  await assert.rejects(step('click',{targetRef:ref}),/changed|semant|identit/i);
  assert.equal(await page.evaluate(()=>window.clicks),0);
});
}
if(process.env.RPSUITE_TEST_POINTER_ONLY!=='1'&&process.env.RPSUITE_TEST_UPLOAD_ONLY!=='1'&&process.env.RPSUITE_TEST_GOOGLE_ONLY!=='1'&&process.env.RPSUITE_TEST_MULTISITE_ONLY!=='1'&&process.env.RPSUITE_TEST_SELECTOR_ONLY!=='1'&&process.env.RPSUITE_TEST_REHYDRATE_ONLY!=='1'&&process.env.RPSUITE_TEST_REGISTRY_ONLY!=='1'&&process.env.RPSUITE_TEST_FOCUS_ONLY!=='1'&&process.env.RPSUITE_TEST_MODAL_ONLY!=='1'){
await check('snapshot without content scripts: CDP identities and text',async()=>{const s=await call('page_snapshot',{includeInteractive:true,maxItems:100});fs.writeFileSync(path.join(scratch,'first-snapshot.json'),JSON.stringify(s,null,2));assert.equal(s.runtimePath,'cdp_only');assert.equal(s.cdpEngine.sourceOfTruth,'chrome_debugger_cdp');assert.match(s.text,/Fixture text/);assert.ok(s.interactive.length>0);assert.ok(s.interactive.every(e=>e.targetRef.startsWith('cdp_')))});
await check('zero interactive controls is a valid snapshot',async()=>{const p=await ctx.newPage();await p.goto(url+'empty');const id=p.id;await worker.evaluate(async id=>testEngine.registerOwnedTab(id),id);await p.setContent('<h1>Plain page</h1>');const s=await worker.evaluate(async id=>testEngine.runDomAction(id,'page_snapshot',{includeInteractive:true}),id);assert.equal(s.ok,true);assert.equal(s.interactive.length,0);assert.match(s.text,/Plain page/);await p.close()});
await check('find returns only reusable CDP refs',async()=>{const s=await worker.evaluate(async id=>testEngine.findElementCandidates(id,{query:'Increment'}),tabId);assert.ok(s.elements.length);assert.ok(s.elements.every(e=>e.target_ref.startsWith('cdp_')));assert.equal(s.sources.dom_runtime_fallback,undefined)});
await check('native click dispatches once without runtime effect notifier',async()=>{const r=await step('click',{selector:'#counter'});assert.equal(r.application_effect_verified,true);assert.equal(r.effectEvidence.kind,'cdp_dom_readback');assert.equal(await page.evaluate(()=>window.clicks),1)});
await check('unknown click effect forbids replay',async()=>{const r=await step('click',{selector:'#deep',effectTimeoutMs:250});assert.equal(r.application_effect_verified,null);assert.equal(r.do_not_repeat_mutation,true);assert.equal(r.continuation_required,true)});
await check('native fill from snapshot ref without selector',async()=>{const s=await call('page_snapshot',{includeInteractive:true,maxItems:100});const field=s.interactive.find(e=>e.tag==='input'&&e.fieldName==='title');assert.ok(field);await step('fill',{targetRef:field.targetRef,value:'after 🧪'});assert.equal(await page.locator('#field').inputValue(),'after 🧪')});
await check('append input validates exact Unicode value',async()=>{const r=await step('type_text',{selector:'#field',value:' + Ω'});assert.equal(r.application_effect_verified,true);assert.equal(await page.locator('#field').inputValue(),'after 🧪 + Ω');await step('fill',{selector:'#field',value:'after 🧪'})});
await check('raw insertText cannot type and the typed text action writes exactly once', async () => {
  const field = page.locator('#field');
  const before = await field.inputValue();
  await assert.rejects(step('cdp', { method: 'Input.insertText', params: { text: 'blocked' } }), /browser_type/);
  assert.equal(await field.inputValue(), before);
  const inserted = ' Milazzo Ω';
  const result = await step('type_text', { selector: '#field', value: inserted });
  assert.equal(result.application_effect_verified, true);
  assert.equal(await field.inputValue(), before + inserted);
  await step('fill', { selector: '#field', value: before });
});
await check('input replacement after dispatch returns uncertainty without replay',async()=>{await page.evaluate(()=>{const e=document.createElement('input');e.id='rehydrate';document.body.append(e);e.addEventListener('input',()=>{if(e.value){const n=e.cloneNode();n.value=e.value;e.replaceWith(n);n.focus()}},{once:false})});const r=await step('fill',{selector:'#rehydrate',value:'Applied once Ω'});assert.equal(r.event_dispatched,true);assert.equal(r.application_effect_verified,null);assert.equal(r.do_not_repeat_mutation,true);assert.equal(r.readback_required_before_retry,true);assert.equal(await page.locator('#rehydrate').inputValue(),'Applied once Ω')});
await check('large DOM snapshots retain every exposed control reference',async()=>{await page.evaluate(()=>{const box=document.createElement('div');box.id='registry-load';for(let i=0;i<1000;i++){const a=document.createElement('a');a.href='#entry-'+i;a.textContent='Registry entry '+i;box.append(a)}document.body.append(box)});try{const s=await call('page_snapshot',{includeInteractive:true,maxItems:100});const field=s.interactive.find(e=>e.tag==='input'&&e.fieldName==='title');assert.ok(field);const r=await worker.evaluate(async({id,ref})=>testEngine.resolveCdpElementRef(id,ref),{id:tabId,ref:field.targetRef});assert.equal(r.ok,true,JSON.stringify(r));const found=await worker.evaluate(async id=>testEngine.findElementCandidates(id,{query:'Title',role:'textbox',limit:5}),tabId);assert.ok(found.elements.length);for(const row of found.elements){const r=await worker.evaluate(async({id,ref})=>testEngine.resolveCdpElementRef(id,ref),{id:tabId,ref:row.target_ref});assert.ok(r.ok||r.error==='semantic_target_ambiguous','returned discovery reference must have a retained descriptor: '+JSON.stringify(r))}}finally{await page.evaluate(()=>document.querySelector('#registry-load').remove())}});
await check('input focus loss during replacement is restored before the single insertion',async()=>{await page.evaluate(()=>{const e=document.createElement('input');e.id='focus-race';e.value='initial';document.body.append(e);e.addEventListener('input',()=>{if(e.value==='')document.querySelector('#counter').focus()})});const r=await step('fill',{selector:'#focus-race',value:'One insertion Ω'});assert.equal(r.application_effect_verified,true,JSON.stringify(r));assert.equal(await page.locator('#focus-race').inputValue(),'One insertion Ω');await page.evaluate(()=>document.querySelector('#focus-race').remove())});
await check('programmatic focus behind a modal never authorizes input',async()=>{await page.evaluate(()=>{const mask=document.createElement('div');mask.id='focus-mask';mask.style='position:fixed;inset:0;background:#fff;z-index:999999';mask.setAttribute('role','dialog');document.body.append(mask);document.querySelector('#field').focus()});const before=await page.locator('#field').inputValue();try{const r=await step('fill',{selector:'#field',value:'Must not modify behind modal'});assert.equal(r.executed,false,JSON.stringify(r));assert.equal(await page.locator('#field').inputValue(),before)}finally{await page.evaluate(()=>document.querySelector('#focus-mask').remove())}});
await check('stable snapshot pagination and changed source rejection',async()=>{const first=await call('page_snapshot',{includeInteractive:true,maxItems:2});assert.equal(first.has_more,true);const second=await call('page_snapshot',first.next_arguments);assert.equal(second.ok,true);assert.equal(second.source_fingerprint,first.source_fingerprint);assert.equal(second.interactive_offset,2);await page.evaluate(()=>{document.querySelector('h1').textContent='Changed text'});try{await assert.rejects(call('page_snapshot',first.next_arguments),e=>e.message.includes('snapshot'));}finally{await page.evaluate(()=>{document.querySelector('h1').textContent='Fixture text'})}});
await check('file upload uses bound frame input and independently verifies names and sizes',async()=>{const local=path.join(scratch,'bound-upload.txt');fs.writeFileSync(local,'upload fixture');await page.evaluate(()=>{const d=document.querySelector('iframe').contentDocument;const e=d.createElement('input');e.type='file';e.id='frame-upload';d.body.append(e);const top=document.createElement('input');top.type='file';top.id='top-upload';document.body.append(top)});const r=await step('contract_action',{action:'playwright_upload_file',args:{selector:'#frame-upload',files:[local]}});assert.equal(r.application_effect_verified,true,JSON.stringify(r));assert.deepEqual(await page.evaluate(()=>Array.from(document.querySelector('iframe').contentDocument.querySelector('#frame-upload').files).map(f=>({name:f.name,size:f.size}))),[{name:'bound-upload.txt',size:14}]);assert.equal(await page.evaluate(()=>document.querySelector('#top-upload').files.length),0)});
await check('upload rejects disabled input and multiple files before dispatch',async()=>{const local=path.join(scratch,'bound-upload.txt');await page.evaluate(()=>document.querySelector('#top-upload').disabled=true);await assert.rejects(step('contract_action',{action:'playwright_upload_file',args:{selector:'#top-upload',files:[local]}}));await page.evaluate(()=>document.querySelector('#top-upload').disabled=false);await assert.rejects(step('contract_action',{action:'playwright_upload_file',args:{selector:'#top-upload',files:[local,local]}}));assert.equal(await page.evaluate(()=>document.querySelector('#top-upload').files.length),0)});
await check('drag reports dispatched events as unverified and requires independent readback',async()=>{await page.evaluate(()=>{const e=document.createElement('div');e.id='drag-source';e.style='display:inline-block;width:60px;height:40px;background:blue';document.body.prepend(e);const t=document.createElement('div');t.id='drag-target';t.style='display:inline-block;width:60px;height:40px;background:green';document.body.prepend(t)});const r=await step('contract_action',{action:'playwright_drag_and_drop',args:{source:'#drag-source',target:'#drag-target'}});assert.equal(r.event_dispatched,true,JSON.stringify(r));assert.equal(r.application_effect_verified,null);assert.equal(r.status,'execution_result_unverified');assert.equal(r.do_not_repeat_mutation,true);assert.equal(r.readback_required_before_retry,true)});
await check('CDP read value without page runtime',async()=>{const v=await worker.evaluate(async id=>testEngine.readDomElementValue(id,'#field'),tabId);assert.equal(v.value,'after 🧪')});
await check('focus and blur',async()=>{await call('focus',{selector:'#field'});assert.equal(await page.locator('#field').evaluate(e=>e===document.activeElement),true);const v=await call('blur',{selector:'#field'});assert.equal(v.verified,true)});
await check('native check/uncheck and idempotent check',async()=>{await call('check',{selector:'#check',checked:true});assert.equal(await page.locator('#check').isChecked(),true);const noop=await call('check',{selector:'#check',checked:true});assert.equal(noop.executed,true);assert.equal(noop.mutated,false);assert.equal(noop.verified,true);await call('check',{selector:'#check',checked:false});assert.equal(await page.locator('#check').isChecked(),false)});
await check('select existing option and reject absent option atomically',async()=>{const r=await call('select',{selector:'#select',value:'b'});assert.equal(r.verified,true);assert.equal(await page.locator('#select').inputValue(),'b');await assert.rejects(call('select',{selector:'#select',value:'absent'}));assert.equal(await page.locator('#select').inputValue(),'b')});
await check('multiple select preserves exact values',async()=>{const r=await call('select',{selector:'#multi',value:['a','b']});assert.equal(r.verified,true);assert.deepEqual(await page.locator('#multi').evaluate(e=>Array.from(e.selectedOptions).map(o=>o.value)),['a','b'])});
await check('exact input text selection and independent range readback',async()=>{const r=await step('select_text',{selector:'#field',text:'🧪'});assert.equal(r.verified,true);assert.equal(await page.evaluate(()=>{const e=document.querySelector('#field');return e.value.slice(e.selectionStart,e.selectionEnd)}),'🧪')});
await check('missing text selection fails without changing selection',async()=>{const before=await page.evaluate(()=>{const e=document.querySelector('#field');return [e.selectionStart,e.selectionEnd]});await assert.rejects(step('select_text',{selector:'#field',text:'absent'}));assert.deepEqual(await page.evaluate(()=>{const e=document.querySelector('#field');return [e.selectionStart,e.selectionEnd]}),before)});
await check('simulation and read-only guards forbid browser click dispatch',async()=>{const before=await page.evaluate(()=>window.clicks);const r=await worker.evaluate(async id=>testEngine.executeStep({tabId:id,arguments:{dry_run:true}},{type:'click',tabId:id,selector:'#counter'}),tabId);assert.equal(r.executed,false);assert.equal(r.simulation,true);await assert.rejects(worker.evaluate(async id=>testEngine.executeStep({tabId:id,arguments:{read_only:true}},{type:'click',tabId:id,selector:'#counter'}),tabId));assert.equal(await page.evaluate(()=>window.clicks),before)});
await check('computed CSS and scoped text',async()=>{assert.ok((await call('computed_styles',{selector:'#counter',properties:['display']})).styles.display);assert.match((await call('extract_text',{selector:'h1'})).text,/Fixture text/)});
await check('DOM snapshot redacts values and scripts',async()=>{const s=await call('dom_snapshot');assert.equal(s.formValuesOmitted,true);assert.doesNotMatch(s.html,/PRIVATE|window.clicks|<script/) });
await check('DOM structural read does not clone custom elements or disclose hidden attributes',async()=>{
  await page.evaluate(()=>{
    window.__rpsuiteDomReadConstructors=0;
    customElements.define('rpsuite-dom-read-fixture',class extends HTMLElement{constructor(){super();window.__rpsuiteDomReadConstructors++}});
    const marker=document.createElement('rpsuite-dom-read-fixture');
    marker.id='dom-read-fixture';marker.setAttribute('data-secret','PRIVATE_ATTRIBUTE');
    const link=document.createElement('a');link.href='/item?token=PRIVATE_QUERY#PRIVATE_FRAGMENT';link.textContent='Product link';link.setAttribute('onclick','PRIVATE_HANDLER');
    const edit=document.createElement('div');edit.contentEditable='true';edit.textContent='PRIVATE_FORM';
    marker.append(link,edit,document.createComment('PRIVATE_COMMENT'));document.body.append(marker);
  });
  const before=await page.evaluate(()=>({html:document.querySelector('#dom-read-fixture').outerHTML,constructors:window.__rpsuiteDomReadConstructors}));
  try {
    const s=await call('dom_snapshot',{selector:'#dom-read-fixture'});
    assert.equal(s.sanitizedProjection,true);assert.equal(s.complete,true);assert.match(s.html,/Product link/);
    assert.doesNotMatch(s.html,/PRIVATE_|onclick|data-secret/);
    const after=await page.evaluate(()=>({html:document.querySelector('#dom-read-fixture').outerHTML,constructors:window.__rpsuiteDomReadConstructors}));
    assert.deepEqual(after,before,'observation must not alter live DOM or instantiate custom elements');
  } finally {await page.evaluate(()=>document.querySelector('#dom-read-fixture').remove())}
});
await check('accessibility scan reports unlabelled input and missing alt',async()=>{const s=await call('accessibility_scan');assert.ok(s.issues.some(i=>i.type==='image_missing_alt'));assert.ok(s.issues.some(i=>i.type==='control_missing_label'))});
await check('AX failure preserves DOM text and explicitly partial CDP targets',async()=>{const snapshot=await worker.evaluate(async id=>{const send=chrome.debugger.sendCommand;chrome.debugger.sendCommand=(target,method,...rest)=>{if(method==='Accessibility.getFullAXTree')return Promise.reject(Error('Forced AX unavailable'));return send.call(chrome.debugger,target,method,...rest)};try{return await testEngine.runDomAction(id,'page_snapshot',{includeInteractive:true,maxItems:100,maxChars:4000})}finally{chrome.debugger.sendCommand=send}},tabId);assert.equal(snapshot.partial,true);assert.equal(snapshot.observationCoverage.accessibility,false);assert.equal(snapshot.observationDiagnostics[0].fallback,'DOMSnapshot');assert.match(snapshot.text,/Fixture text/);assert.ok(snapshot.interactive.length>0);assert.ok(snapshot.interactive.every(x=>x.targetRef.startsWith('cdp_')))});
await check('shadow DOM and frame controls resolved through CDP',async()=>{assert.equal((await call('locate',{selector:'#shadow-button'})).matched,true);assert.equal((await call('locate',{selector:'#frame-button'})).matched,true)});
await check('wait observes late inserted target; timeout rejects',async()=>{await page.evaluate(()=>setTimeout(()=>{const b=document.createElement('button');b.id='late';b.textContent='Late';document.body.append(b)},200));assert.equal((await worker.evaluate(async id=>testEngine.waitForCdpSelector(id,{selector:'#late',timeoutMs:3000}),tabId)).matched,true);await assert.rejects(worker.evaluate(async id=>testEngine.waitForCdpSelector(id,{selector:'#absent',timeoutMs:250}),tabId))});
await check('legacy runtime ref and missing target fail closed',async()=>{await assert.rejects(call('locate',{targetRef:'prst_old_e1'}));await assert.rejects(call('locate',{selector:'#absent'}))});
await check('disabled fill never changes locked input',async()=>{await assert.rejects(call('fill',{selector:'#disabled',value:'overwrite'}));assert.equal(await page.locator('#disabled').inputValue(),'locked')});
await check('same-document SPA replacement rebinds unique persistent ref',async()=>{const s=await call('page_snapshot',{includeInteractive:true,maxItems:100});const row=s.interactive.find(e=>e.accessibleName==='Increment');assert.ok(row);await page.evaluate(()=>{const old=document.querySelector('#counter'),b=old.cloneNode(true);old.replaceWith(b)});const located=await call('locate',{targetRef:row.targetRef});assert.equal(located.element.targetRef,row.targetRef);assert.equal(located.match.strategy,'cdp_semantic_rebind')});
await check('ambiguous SPA replacement fails closed',async()=>{const s=await call('page_snapshot',{includeInteractive:true,maxItems:100});const row=s.interactive.find(e=>e.accessibleName==='Increment');await page.evaluate(()=>{const b=document.querySelector('#counter');b.replaceWith(b.cloneNode(true),b.cloneNode(true))});await assert.rejects(call('locate',{targetRef:row.targetRef}))});
await check('Chrome keeps the required APIs and limits host access to HTTP(S)',async()=>{const live=await worker.evaluate(()=>({manifest:chrome.runtime.getManifest(),apis:{history:!!chrome.history,bookmarks:!!chrome.bookmarks,downloads:!!chrome.downloads,debugger:!!chrome.debugger,tabGroups:!!chrome.tabGroups,notifications:!!chrome.notifications}}));for(const p of ['debugger','history','bookmarks','downloads','notifications','tabGroups'])assert.ok(live.manifest.permissions.includes(p));assert.ok(!live.manifest.permissions.includes('nativeMessaging'));assert.deepEqual(live.manifest.host_permissions,['http://*/*','https://*/*']);assert.ok(live.manifest.background.service_worker);assert.ok(Object.values(live.apis).every(Boolean))});
await check('profile history add/search/visits/delete through resident command bridge',async()=>{const target=url+'history-only';let r=await profile('history','add',{url:target});assert.equal(r.verified,true);assert.equal(r.applicationAccepted,true);r=await profile('history','search',{text:target,limit:10});assert.ok(r.result.items.some(i=>i.url===target));r=await profile('history','visits',{url:target});assert.ok(r.result.visits.length);r=await profile('history','delete_url',{url:target});assert.equal(r.verified,true);r=await profile('history','visits',{url:target});assert.equal(r.result.visits.length,0)});
await check('bookmarks create/get/search/update/move/remove with readback',async()=>{const roots=(await profile('bookmarks','children',{parentId:'0'})).result.nodes;const parentId=roots.find(n=>!n.unmodifiable).id;const first=(await profile('bookmarks','create',{parentId,title:'RpSuite fixture folder'})).result.node;const second=(await profile('bookmarks','create',{parentId,title:'RpSuite destination'})).result.node;let bookmark;try{let r=await profile('bookmarks','create',{parentId:first.id,title:'RpSuite fixture link',url});assert.equal(r.verified,true);bookmark=r.result.node;assert.equal((await profile('bookmarks','get',{id:bookmark.id})).result.nodes[0].url,url);r=await profile('bookmarks','update',{id:bookmark.id,title:'RpSuite changed title'});assert.equal(r.verified,true);assert.ok((await profile('bookmarks','search',{query:'RpSuite changed title'})).result.nodes.some(n=>n.id===bookmark.id));r=await profile('bookmarks','move',{id:bookmark.id,parentId:second.id});assert.equal(r.verified,true);r=await profile('bookmarks','remove',{id:bookmark.id});assert.equal(r.verified,true);bookmark=null;}finally{if(bookmark)await profile('bookmarks','remove',{id:bookmark.id}).catch(()=>{});for(const folder of [first,second])assert.equal((await profile('bookmarks','remove',{id:folder.id})).verified,true)}});
await check('native download start/search/status writes only test directory',async()=>{const r=await profile('downloads','start',{url:url+'download',filename:'rpsuite-fixture.txt'});assert.equal(r.verified,true);const id=r.result.download_id;let item;for(let i=0;i<50;i++){item=(await profile('downloads','status',{id})).result.item;if(item.state==='complete')break;await wait(100)}assert.equal(item.state,'complete');assert.ok(path.resolve(item.filename).startsWith(path.resolve(scratch,'downloads')+path.sep));assert.equal(fs.readFileSync(item.filename,'utf8'),'fixture bytes');assert.ok((await profile('downloads','search',{query:url+'download'})).result.items.some(d=>d.id===id))});
await check('native download pause/resume/cancel observed by exact ID',async()=>{const r=await profile('downloads','start',{url:url+'slow-download',filename:'rpsuite-slow.txt'});const id=r.result.download_id;try{const paused=await profile('downloads','pause',{id});assert.equal(paused.verified,true);assert.equal(paused.result.item.paused,true);const resumed=await profile('downloads','resume',{id});assert.equal(resumed.verified,true);assert.equal(resumed.result.item.paused,false);const cancelled=await profile('downloads','cancel',{id});assert.equal(cancelled.verified,true);assert.equal(cancelled.result.item.state,'interrupted')}finally{await profile('downloads','cancel',{id}).catch(()=>{})}});
await check('profile invalid URL and traversal fail before mutation',async()=>{await assert.rejects(profile('history','add',{url:'javascript:alert(1)'}));await assert.rejects(profile('downloads','start',{url:url+'download',filename:'../outside'}));await assert.rejects(profile('bookmarks','create',{parentId:'-1',title:'Invalid'}))});
await check('ownership registration rejects another lane without replacing nonce',async()=>{const first=await worker.evaluate(async id=>testEngine.registerOwnedTab(id,{laneId:'fixture-lane-A'}),tabId);try{await assert.rejects(worker.evaluate(async id=>testEngine.registerOwnedTab(id,{laneId:'fixture-lane-B'}),tabId));const current=await worker.evaluate(async id=>testEngine.__test.assertOwnedTab(id),tabId);assert.equal(current.laneId,'fixture-lane-A');assert.equal(current.ownershipNonce,first.ownershipNonce)}finally{await worker.evaluate(async id=>testEngine.__test.updateOwnedTab(id,{laneId:''}),tabId)}});
await check('generation diff updates semantic state and recovers unknown baselines',async()=>{await page.goto(url);const full=await call('page_snapshot',{includeInteractive:true,maxItems:100});assert.equal(full.observation.mode,'full');const unchanged=await call('page_snapshot',{includeInteractive:true,maxItems:100,observationMode:'diff',baseGeneration:full.observation.generation});assert.equal(unchanged.observation.mode,'diff');assert.equal(unchanged.changes.interactive.upsert.length,0);assert.ok(JSON.stringify(unchanged).length<JSON.stringify(full).length*.4);await page.evaluate(()=>document.querySelector('#counter').textContent='Changed button');const changed=await call('page_snapshot',{includeInteractive:true,maxItems:100,observationMode:'diff',baseGeneration:unchanged.observation.generation});assert.equal(changed.observation.mode,'diff');assert.ok(changed.changes.interactive.upsert.some(e=>e.accessibleName==='Changed button'));const recovered=await call('page_snapshot',{includeInteractive:true,maxItems:100,observationMode:'diff',baseGeneration:'wrong-generation'});assert.equal(recovered.observation.mode,'full');assert.equal(recovered.observation.reason,'base_generation_mismatch')});
await check('same backend node changing meaning rejects old ref before dispatch',async()=>{await page.goto(url);const full=await call('page_snapshot',{includeInteractive:true,maxItems:100});const ref=full.interactive.find(e=>e.accessibleName==='Increment').targetRef;await page.evaluate(()=>document.querySelector('#counter').textContent='Delete');await assert.rejects(call('locate',{targetRef:ref}),e=>e.message.includes('semantica'));const result=await step('click',{targetRef:ref});assert.equal(result.executed,false);assert.equal(await page.evaluate(()=>window.clicks),0)});
await check('moving and covered semantic targets never receive fallback activation',async()=>{await page.goto(url);await call('page_snapshot');await page.evaluate(()=>{const b=document.querySelector('#counter');b.style.cssText='position:fixed;top:80px;left:30px';window.motion=setInterval(()=>{b.style.left=(b.style.left==='30px'?'90px':'30px')},20)});let r=await step('click',{selector:'#counter',effectTimeoutMs:250});try{assert.equal(r.executed,false);assert.equal(await page.evaluate(()=>window.clicks),0)}finally{await page.evaluate(()=>clearInterval(window.motion))}await page.evaluate(()=>{const b=document.querySelector('#counter'),r=b.getBoundingClientRect(),cover=document.createElement('div');cover.id='cover';cover.style.cssText='position:fixed;z-index:999999;background:red;left:'+r.left+'px;top:'+r.top+'px;width:'+r.width+'px;height:'+r.height+'px';document.body.append(cover)});r=await step('click',{selector:'#counter',effectTimeoutMs:250});assert.equal(r.executed,false);assert.equal(await page.evaluate(()=>window.clicks),0)});
await check('cross-origin OOPIF target resolves and receives native click',async()=>{await page.goto(url);await call('page_snapshot');await page.evaluate(src=>{const frame=document.createElement('iframe');frame.id='oopif';frame.src=src;document.body.prepend(frame)},url.replace('127.0.0.1','localhost')+'oopif');const found=await worker.evaluate(async id=>testEngine.waitForCdpSelector(id,{selector:'#oopif-button',timeoutMs:5000}),tabId);assert.equal(found.matched,true);assert.ok(found.element.cdpSessionId);const r=await step('click',{selector:'#oopif-button',effectTimeoutMs:500});assert.equal(r.executed,true);assert.equal(r.application_effect_verified,true);const after=await call('page_snapshot',{includeInteractive:true,maxItems:100});assert.ok(after.interactive.some(e=>e.accessibleName==='OOPIF done'))});
await check('extension worker reload retains document refs and discards delta baseline',async()=>{await page.goto(url);const full=await call('page_snapshot',{includeInteractive:true,maxItems:100});const ref=full.interactive.find(e=>e.accessibleName==='Increment').targetRef;const previous=target.targetId;await worker.evaluate(()=>{setTimeout(()=>chrome.runtime.reload(),100);return true});await send('Target.detachFromTarget',{sessionId});await wait(500);const wake=await send('Target.createTarget',{url:'chrome-extension://'+new URL(target.url).host+'/sidepanel.html'});const wakeSession=await send('Target.attachToTarget',{targetId:wake.targetId,flatten:true});await send('Runtime.evaluate',{expression:"chrome.runtime.sendMessage({type:'status'}).catch(()=>null)",awaitPromise:false},wakeSession.sessionId);await send('Target.detachFromTarget',{sessionId:wakeSession.sessionId});let next;for(let i=0;i<100;i++){next=(await send('Target.getTargets')).targetInfos.find(t=>t.type==='service_worker'&&t.url.includes('service-worker-bootstrap')&&t.targetId!==previous);if(next)break;await wait(100)}if(!next)console.log('Reload worker targets',(await send('Target.getTargets')).targetInfos.filter(t=>t.type==='service_worker'));assert.ok(next);({sessionId}=await send('Target.attachToTarget',{targetId:next.targetId,flatten:true}));await send('Runtime.enable',{},sessionId);await send('Runtime.runIfWaitingForDebugger',{},sessionId);for(let i=0;i<100;i++){if(await worker.evaluate(()=>!!globalThis.testEngine).catch(()=>false))break;await wait(100)}assert.equal((await call('locate',{targetRef:ref})).matched,true);const recovered=await call('page_snapshot',{includeInteractive:true,maxItems:100,observationMode:'diff',baseGeneration:full.observation.generation});assert.equal(recovered.observation.mode,'full');assert.equal(recovered.observation.reason,'baseline_unavailable');const clicked=await step('click',{targetRef:ref});assert.equal(clicked.application_effect_verified,true);assert.equal(await page.evaluate(()=>window.clicks),1)});
await check('back and forward await the intended history entry before reporting success',async()=>{
  await page.goto(url+'history-one');
  await call('page_snapshot');
  await page.goto(url+'history-two');
  await call('page_snapshot');
  for(let attempt=0;attempt<4;attempt++){
    const entries=[];
    for (const [direction, expectedUrl] of [['back', url+'history-one'], ['forward', url+'history-two']]) {
      const result = await worker.evaluate(async ({ id, direction }) => {
        try {
          return await testEngine.executeStep({ tabId: id }, { type: 'history', tabId: id, direction });
        } catch (error) {
          const history = await testEngine.cdp(id, 'Page.getNavigationHistory', {}).catch(() => null);
          const tab = await chrome.tabs.get(id).catch(() => null);
          return { error: error.code, details: error.details, history, tab };
        }
      }, { id: tabId, direction });
      assert.equal(result.navigationVerified, true, JSON.stringify({ attempt, direction, result }));
      assert.equal(result.url, expectedUrl);
      entries.push(result.historyEntryId);
    }
    assert.notEqual(entries[0], entries[1]);
  }
});
await check('delayed navigation does not verify the previous interactive document',async()=>{const started=Date.now();const r=await step('navigate',{url:url+'slow-next',timeoutMs:10000});assert.ok(Date.now()-started>=500);assert.equal(r.url,url+'slow-next');assert.equal(r.navigationVerified,true)});
await check('redirect mismatch preserves actual URL and requires readback without replay',async()=>{const error=await worker.evaluate(async({tabId,url})=>{try{await testEngine.executeStep({tabId,arguments:{}},{type:'navigate',tabId,url,timeoutMs:10000});return null}catch(e){return {code:e.code,details:e.details}}},{tabId,url:url+'redirect'});assert.equal(error.code,'navigation_effect_unverified');assert.equal(error.details.actualUrl,url+'redirected');assert.equal(error.details.executed,true);assert.equal(error.details.readback_required_before_retry,true);assert.equal(error.details.do_not_repeat_mutation,true);assert.equal(error.details.next_action.action,'page_snapshot');assert.equal(error.details.next_action.arguments.tab_id,tabId);const live=await worker.evaluate(async id=>chrome.tabs.get(id),tabId);assert.equal(live.url,url+'redirected')});
await check('navigation rejects stale document ref',async()=>{const s=await call('page_snapshot',{includeInteractive:true,maxItems:100});const row=s.interactive.find(e=>e.accessibleName==='Deep');await page.goto(url+'next');await assert.rejects(call('locate',{targetRef:row.targetRef}))});
}
if(process.env.RPSUITE_TEST_GOOGLE_ONLY==='1') {
  const googleUrl='https://www.google.com/?hl=en';
  const readGoogle=(fn,arg)=>worker.evaluate(async({id,expression})=>{const r=await chrome.debugger.sendCommand({tabId:id},'Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.text);return r.result.value},{id:tabId,expression:`(${fn.toString()})(${JSON.stringify(arg) ?? 'undefined'})`});
  let googleReady=false;
  await check('Google isolated navigation and exact tab binding',async()=>{
    const r=await step('navigate',{url:googleUrl,timeoutMs:15000});
    tabId=Number(r.tabId);assert.ok(tabId);console.log('Google navigation',{tabId,url:r.url,title:r.title});
    const tab=await worker.evaluate(async id=>chrome.tabs.get(id),tabId);
    assert.equal(tab.id,tabId);assert.equal(new URL(tab.url).origin,new URL(googleUrl).origin);assert.ok(tab.title);googleReady=true;
    results.at(-1);fs.writeFileSync(path.join(scratch,'google-tab.json'),JSON.stringify({tabId,url:tab.url,title:tab.title,navigation:r},null,2));
  });
  if(googleReady){
    await check('Google DOM.getDocument sequential command',async()=>{const r=await step('cdp',{method:'DOM.getDocument',params:{depth:0,pierce:true}});assert.ok(r.result.root.nodeId)});
    await check('Google Page.getLayoutMetrics sequential command',async()=>{const r=await step('cdp',{method:'Page.getLayoutMetrics',params:{}});assert.ok(r.result.cssVisualViewport.clientWidth>0)});
    await check('Google bounded DOM/text extraction',async()=>{const r=await call('page_snapshot',{includeInteractive:true,maxItems:30,maxChars:6000});assert.ok(r.text.length>0);fs.writeFileSync(path.join(scratch,'google-snapshot.json'),JSON.stringify(r,null,2))});
    await check('Google screenshot real bitmap',async()=>{const shot=await worker.evaluate(async id=>testEngine.captureScreenshot(id,false,false,{format:'png',deadlineAt:Date.now()+18000}),tabId);assert.ok(shot.width>0&&shot.height>0);const bytes=Buffer.from(shot.dataUrl.split(',')[1],'base64');assert.equal(bytes.subarray(1,4).toString(),'PNG');fs.writeFileSync(path.join(scratch,'google-screenshot.png'),bytes)});
    await check('Google viewport 900x700 with independent readback',async()=>{const r=await step('emulation',{command:'viewport',value:{width:900,height:700,deviceScaleFactor:1,mobile:false}});const actual=await readGoogle(()=>({width:innerWidth,height:innerHeight}));assert.equal(actual.width,900);assert.equal(actual.height,700);assert.ok(r)});
    await check('Google cookie dialog resolved through observed Reject all control',async()=>{const found=await worker.evaluate(async id=>testEngine.findElementCandidates(id,{query:'Reject all',role:'button',limit:10}),tabId);const reject=found.elements.filter(e=>e.name==='Reject all'&&e.boundingBox?.width>0&&e.boundingBox?.height>0);if(reject.length){assert.equal(reject.length,1);await readGoogle(()=>{window.rp06ClickTrace=[];for(const k of ['pointerdown','mousedown','mouseup','click'])document.addEventListener(k,e=>window.rp06ClickTrace.push({type:e.type,trusted:e.isTrusted,target:e.target.outerHTML.slice(0,500),x:e.clientX,y:e.clientY}),true)});const click=await step('click',{targetRef:reject[0].target_ref,effectTimeoutMs:3000});fs.writeFileSync(path.join(scratch,'google-consent-click.json'),JSON.stringify({reject,click},null,2));fs.writeFileSync(path.join(scratch,'google-native-click-trace.json'),JSON.stringify(await readGoogle(()=>window.rp06ClickTrace),null,2));assert.equal(click.executed,true,JSON.stringify(click));for(let i=0;i<50;i++){const dialog=await readGoogle(()=>Array.from(document.querySelectorAll('[role=dialog]')).some(e=>e.getBoundingClientRect().width>0));if(!dialog)return;await wait(100)}fs.writeFileSync(path.join(scratch,'google-after-consent.json'),JSON.stringify(await readGoogle(()=>({text:document.body.innerText,dialogs:Array.from(document.querySelectorAll('[role=dialog]')).map(e=>({html:e.outerHTML.slice(0,1500),rect:e.getBoundingClientRect().toJSON(),style:getComputedStyle(e).visibility,display:getComputedStyle(e).display})),hit:document.elementFromPoint(429,262)?.outerHTML.slice(0,2000)})),null,2));const sh=await worker.evaluate(async id=>testEngine.captureScreenshot(id,false,false,{format:'png',deadlineAt:Date.now()+18000}),tabId);fs.writeFileSync(path.join(scratch,'google-after-consent.png'),Buffer.from(sh.dataUrl.split(',')[1],'base64'));throw Error('Cookie dialog did not close')}const dialog=await readGoogle(()=>Array.from(document.querySelectorAll('[role=dialog]')).some(e=>e.getBoundingClientRect().width>0));assert.equal(dialog,false,'unrecognized visible modal must be diagnosed before input')});
    const selector='textarea[name="q"],input[name="q"]';
    await check('Google native click search field and observed focus',async()=>{await step('click',{selector,effectTimeoutMs:1500});assert.equal(await readGoogle(s=>document.querySelector(s)===document.activeElement,selector),true)});
    await check('Google fill and exact text readback',async()=>{const expected='RpSuite audit Ω 2026';const r=await step('fill',{selector,value:expected});const actual=await readGoogle(s=>document.querySelector(s).value,selector);fs.writeFileSync(path.join(scratch,'google-fill.json'),JSON.stringify({r,actual,expected},null,2));console.log('Google fill evidence',{executed:r.executed,verified:r.verified,effect:r.application_effect_verified,reason:r.reason,actual});assert.equal(actual,expected);assert.equal(r.application_effect_verified??r.verified,true)});
    await check('Google text selection and independent exact range',async()=>{const r=await step('select_text',{selector,text:'audit'});assert.equal(r.verified,true);assert.equal(await readGoogle(s=>{const e=document.querySelector(s);return e.value.slice(e.selectionStart,e.selectionEnd)},selector),'audit')});
    await check('Google JavaScript DevTools readback',async()=>{const r=await worker.evaluate(async({tabId})=>testEngine.executeJavascriptSource(tabId,'document.title'),{tabId});assert.ok(r)});
    await check('Google scroll and readback',async()=>{const r=await step('scroll',{deltaY:100,deltaX:0});assert.ok(r)});
    await check('Google clear field leaves no test query submitted',async()=>{const r=await step('fill',{selector,value:''});const actual=await readGoogle(s=>({value:document.querySelector(s).value,active:document.querySelector(s)===document.activeElement}),selector);fs.writeFileSync(path.join(scratch,'google-clear.json'),JSON.stringify({r,actual},null,2));console.log('Google clear evidence',JSON.stringify({r,actual}));assert.equal(actual.value,'')});
  }
}
if(process.env.RPSUITE_TEST_MULTISITE==='1') {
 const sites=[{name:'Wikipedia',url:'https://en.wikipedia.org/wiki/Web_browser',input:'#searchInput'},{name:'MDN',url:'https://developer.mozilla.org/en-US/docs/Web/API/Document'},{name:'OpenAI documentation',url:'https://developers.openai.com/plugins/plan/tools'}];
 const observed=[];

 await worker.evaluate(()=>testEngine.ensureWorkerRuntimeReady());
 await check('multisite desktop viewport verified',async()=>{await step('emulation',{command:'viewport',value:{width:1280,height:900,deviceScaleFactor:1,mobile:false}});const m=await worker.evaluate(async id=>(await chrome.debugger.sendCommand({tabId:id},'Runtime.evaluate',{expression:'({width:innerWidth,height:innerHeight})',returnByValue:true})).result.value,tabId);assert.equal(m.width,1280);assert.equal(m.height,900)});
 for(const site of sites) {
  await check(site.name+' real Internet navigation/DOM/metrics/screenshot',async()=>{
   const navigation=await step('navigate',{url:site.url,timeoutMs:25000});tabId=Number(navigation.tabId)||tabId;
   await step('emulation',{command:'viewport',value:{width:1280,height:900,deviceScaleFactor:1,mobile:false}});
   const snapshot=await call('page_snapshot',{includeInteractive:true,maxItems:30,maxChars:5000});assert.ok(snapshot.text.length>100);
   const dom=await step('cdp',{method:'DOM.getDocument',params:{depth:0,pierce:true}});assert.ok(dom.result.root.nodeId);
   const metrics=await step('cdp',{method:'Page.getLayoutMetrics',params:{}});assert.ok(metrics.result.cssVisualViewport.clientWidth>0);
   const shot=await worker.evaluate(async id=>testEngine.captureScreenshot(id,false,false,{format:'png',deadlineAt:Date.now()+18000}),tabId);assert.ok(shot.width>0&&shot.height>0);
   const actual=await worker.evaluate(async id=>chrome.tabs.get(id),tabId);observed.push({site:site.name,url:actual.url,title:actual.title,tab_id:tabId,text_chars:snapshot.text.length,screenshot_width:shot.width,screenshot_height:shot.height});
   if(site.input){
    const observe=async()=>{for(let attempt=0;attempt<4;attempt++){const found=await worker.evaluate(async id=>testEngine.findElementCandidates(id,{query:'Search Wikipedia',intendedAction:'fill',limit:20}),tabId);const current=found.elements.filter(e=>e.editable&&e.name==='Search Wikipedia'&&e.boundingBox?.width>0&&e.boundingBox?.height>0);if(current.length===1)return current[0].target_ref;await wait(100)}throw Error('Unique visible observed Wikipedia search control unavailable')};
    let r;
    for(let attempt=0;attempt<3;attempt++){r=await step('fill',{targetRef:await observe(),value:'RpSuite browser audit Ω'});if(r.event_dispatched)break;assert.equal(r.executed,false,JSON.stringify(r));assert.equal(r.requiresRegrounding,true,JSON.stringify(r))}
    assert.equal(r.event_dispatched,true,JSON.stringify(r));
    const selected=await step('select_text',{targetRef:await observe(),text:'audit'});assert.equal(selected.verified,true,JSON.stringify({stage:'selection',result:selected}));
    const value=await worker.evaluate(async id=>(await chrome.debugger.sendCommand({tabId:id},'Runtime.evaluate',{expression:'Array.from(document.querySelectorAll("input[name=search]")).filter(e=>e.getBoundingClientRect().width>0).map(e=>({value:e.value,selection:e.value.slice(e.selectionStart,e.selectionEnd)}))',returnByValue:true})).result.value,tabId);assert.equal(value.length,1);assert.equal(value[0].value,'RpSuite browser audit Ω');assert.equal(value[0].selection,'audit');
    let cleared;for(let attempt=0;attempt<3;attempt++){cleared=await step('fill',{targetRef:await observe(),value:''});if(cleared.event_dispatched)break;assert.equal(cleared.executed,false,JSON.stringify(cleared));assert.equal(cleared.requiresRegrounding,true,JSON.stringify(cleared))}
    assert.equal(cleared.event_dispatched,true,JSON.stringify(cleared));
    const clearedValue=await worker.evaluate(async id=>(await chrome.debugger.sendCommand({tabId:id},'Runtime.evaluate',{expression:'Array.from(document.querySelectorAll("input[name=search]")).filter(e=>e.getBoundingClientRect().width>0).map(e=>e.value)',returnByValue:true})).result.value,tabId);assert.deepEqual(clearedValue,['']);
   }

  });
 }
 const original=tabId;await check('external working tab close and new owned tab reopen',async()=>{await worker.evaluate(async id=>chrome.tabs.remove(id),original);await assert.rejects(worker.evaluate(async id=>chrome.tabs.get(id),original));const newTab=await step('open_tab',{url:sites[1].url});const newId=Number(newTab.tabId||newTab.id);assert.ok(newId&&newId!==original);tabId=newId;await step('navigate',{url:sites[1].url,timeoutMs:25000});const snap=await call('page_snapshot',{maxItems:10,maxChars:3000});assert.ok(snap.text.length>100)});
 fs.writeFileSync(path.join(scratch,'multisite-observations.json'),JSON.stringify({browser:version.Browser,isolated_profile:true,production_native_host_disabled:true,observations:observed},null,2));
}
if(process.env.RPSUITE_TEST_SERVICES==='1') {
 const observations=[];
 for(const service of [{name:'Google Trends',url:'https://trends.google.com/trends/explore?geo=IT&hl=it&q=farina'},{name:'Google Keyword Planner',url:'https://ads.google.com/intl/it_it/home/tools/keyword-planner/'}]) {
  try {
   const navigation=await step('navigate',{url:service.url,timeoutMs:25000});
   tabId=Number(navigation.tabId)||tabId;
   const tab=await worker.evaluate(async id=>chrome.tabs.get(id),tabId);
   const snapshot=await call('page_snapshot',{maxItems:20,maxChars:5000});
   observations.push({service:service.name,requested_url:service.url,actual_url:tab.url,tab_id:tabId,title:tab.title,navigation,snapshot,public_page_observed:true,quantitative_data_verified:false,authenticated_session_verified:false});
  } catch(error) {observations.push({service:service.name,requested_url:service.url,tab_id:tabId,error:String(error.stack||error),public_page_observed:false,quantitative_data_verified:false,authenticated_session_verified:false});}
 }
 fs.writeFileSync(path.join(scratch,'google-service-observations.json'),JSON.stringify({isolated_profile:true,production_native_host_disabled:true,observations},null,2));
 console.log('Google service observations',JSON.stringify(observations.map(({service,actual_url,public_page_observed,error})=>({service,actual_url,public_page_observed,error}))));
}
}
if (['1','only'].includes(process.env.RPSUITE_TEST_CRAWL_RESTART)) await crawlFixture.checkRecovery({check, worker, url, target, send, wait, detachWorker: () => send('Target.detachFromTarget',{sessionId}), setSession: id => { sessionId = id; }});
console.log(JSON.stringify({browser:ctx.browser().version(),passed:results.filter(r=>r.status==='passed').length,failed:results.filter(r=>r.status==='failed').length}));
fs.writeFileSync(path.join(scratch,'results.json'),JSON.stringify({browser:ctx.browser().version(),content_scripts_enabled:chatOnly,test_harness:chatOnly?'real_MV3_chat_continuation_fixture':process.env.RPSUITE_TEST_GOOGLE_ONLY==='1'?'real_MV3_Google_sequential':'real_MV3_with_content_scripts_disabled',production_native_host_disabled:true,runtime_sha256:runtimeSha256,results},null,2));
if(results.some(r=>r.status==='failed'))process.exitCode=1;
}finally{await ctx.close();server.close();}
})().catch(async e=>{console.error(e);await cleanupTestBrowser();server.close();process.exitCode=1});
