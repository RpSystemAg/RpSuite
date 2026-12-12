"""Actual Chromium, source Local Agent and signed HTTP/WebSocket; native port is a fixture. Not an installed-host proof."""
from pathlib import Path
import argparse
import sys,os,subprocess as sp,threading,socket,json,time,tempfile,hashlib,hmac
from urllib.request import Request,build_opener,ProxyHandler
from urllib.error import HTTPError
from uuid import uuid4
from http.server import ThreadingHTTPServer
from playwright.sync_api import sync_playwright
r=Path(__file__).resolve().parents[2]
sys.path[:0]=[str(r/'tools'),str(r/'tests/integration')]
import release
import test_rebuilt_native_host as test
from qa_runner import fixture_env
shim=r'''
function event() {
  const handlers=new Set();
  return {addListener:f=>handlers.add(f),removeListener:f=>handlers.delete(f),emit:v=>{for(const f of [...handlers])f(v)}};
}
chrome.runtime.connectNative = name => {
  if(name!=="com.rpsuite.browser_bridge")throw new Error("unexpected fixture host");
  const onMessage=event(),onDisconnect=event();
  return {onMessage,onDisconnect,postMessage(payload){
    const fixture=globalThis.__qaNative;
    if(!fixture||payload.type!=="bootstrap"||payload.profile_instance_id!==fixture.profile||payload.extension_id!==chrome.runtime.id)
      throw new Error("fixture bootstrap scope mismatch");
    queueMicrotask(()=>onMessage.emit(fixture.response));
  },disconnect(){onDisconnect.emit(null)}};
};
'''
child=r'''
import sys
sys.path.insert(0,sys.argv.pop(1))
from rp_local_agent.main import run
raise SystemExit(run())
'''
def compile_qa_host(root, state, port):
    """Compile the real host in isolation, replacing only its state path and loopback port."""
    source = (r/'apps/windows/native-host/Program.cs').read_text()
    start = source.index('string secretPath = Path.Combine(')
    end = source.index('string secret;',start)
    secret = str(state/'native-host-secret.txt').replace('"','""')
    source = source[:start] + f'string secretPath = @"{secret}";\n        ' + source[end:]
    if source.count("19487") != 2:
        raise ValueError("Check endpoint isolation before compiling Native Host")
    (root/'Program.cs').write_text(source.replace('19487',str(port)),encoding='utf-8')
    exe = root/'RpSuite-QA-NativeHost.exe'
    compiler = Path(os.environ["SystemRoot"])/'Microsoft.NET/Framework64/v4.0.30319/csc.exe'
    sp.run([str(compiler),'/nologo','/target:exe','/r:System.Net.Http.dll',
            '/r:System.Web.Extensions.dll',f'/out:{exe}',str(root/'Program.cs')],check=True)
    assert sp.run([str(exe),'chrome-extension://invalid/'],input=b'',timeout=10).returncode == 2
    return exe

def exercise_host_stdio(exe,worker):
    # Only the OS registration and Chrome's port launcher are replaced.
    for _ in range(150):
        message=worker.evaluate('()=>globalThis.__qaMessage')
        if message:break
        time.sleep(.1)
    else: raise RuntimeError("full worker did not bootstrap")
    assert message['extension_id']==test.EXTENSION_ID and message['type']=='bootstrap'
    proc=sp.run([str(exe),test.ORIGIN],input=test.frame(message),capture_output=True,timeout=30,check=True)
    reply,=test.replies(proc.stdout)
    assert reply.get('ok') and 'cdp_ws_url' not in reply, reply.get('code')
    worker.evaluate('reply=>globalThis.__qaDeliver(reply)',reply)
    return message['profile_instance_id']

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--chrome",type=Path)
    parser.add_argument("--host-stdio",action="store_true",help="Windows QA source host via stdio port fixture with full worker and content scripts")
    args=parser.parse_args()
    with tempfile.TemporaryDirectory(prefix='rpsuite-bridge-source-') as temp, ThreadingHTTPServer(('127.0.0.1',0),test.Fixture) as server,sync_playwright() as pw:
        root=Path(temp);state=root/'state';workspace=root/'workspace';extension=root/'extension';state.mkdir();workspace.mkdir();extension.mkdir()
        with socket.socket() as reserve:
            reserve.bind(('127.0.0.1',0));port=reserve.getsockname()[1]
        base='http://127.0.0.1:'+str(port)
        env=dict(fixture_env(),RPSUITE_STATE_ROOT=str(state),RPSUITE_ALLOWED_ROOT=str(workspace),RPSUITE_PORT=str(port),PYTHONUTF8='1')
        opener=build_opener(ProxyHandler({}))
        def request(path,payload=None,headers=None):
            raw=None if payload is None else json.dumps(payload,separators=(',',':')).encode()
            try:
                with opener.open(Request(base+path,raw,headers or {}),timeout=75) as res:return res.status,json.load(res)
            except HTTPError as res:
                with res:return res.code,json.load(res)
        def signed(config,path,body,*,nonce=None):
            assert config['apiBase']==base+'/prstudio-unified/v1'
            raw=json.dumps(body,separators=(',',':')).encode()
            token=config.get('sessionToken') or config['deviceKey']
            stamp=str(int(time.time()));nonce=nonce or str(uuid4());route='/prstudio-unified/v1'+path
            signature=hmac.new(hashlib.sha256(token.encode()).digest(),'\n'.join(('POST',route,stamp,nonce,hashlib.sha256(raw).hexdigest())).encode(),hashlib.sha256).hexdigest()
            headers={'Content-Type':'application/json','X-RP-Timestamp':stamp,'X-RP-Nonce':nonce,'X-RP-Signature':signature}
            headers['X-RP-Session-Token' if config.get('sessionToken') else 'X-PRStudio-Device-Key']=token
            return request(route,body,headers)
        trace=root/'agent.log'
        with trace.open('xb') as log:
            proc=sp.Popen([sys.executable,'-B','-c',child,str(r/'apps/windows/agent')],cwd=workspace,env=env,stdout=log,stderr=sp.STDOUT)
            thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
            try:
                for _ in range(150):
                    if proc.poll() is not None:raise RuntimeError('agent exited before health')
                    try:
                        status,health=request('/health')
                        if status==200 and (state/'native-host-secret.txt').exists():break
                    except OSError:pass
                    time.sleep(.1)
                else:raise RuntimeError('agent startup timed out')
                assert not health['wordpress_paired']
                secret=(state/'native-host-secret.txt').read_text().strip()
                files,version=release.load_component(r/'apps/chrome','COMPONENT-MANIFEST.json',is_chrome=True)
                for name,data in files.items():
                    p=extension/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(data)
                if args.host_stdio:
                    exe=compile_qa_host(root,state,port)
                    port_js=shim[:shim.index('    const fixture=')] + """
    globalThis.__qaMessage=payload;
    globalThis.__qaDeliver=message=>onMessage.emit(message);
  },disconnect(){onDisconnect.emit(null)}};
};
"""
                    (extension/'qa-native-fixture-port.js').write_text(port_js,encoding='utf-8')
                    entry=extension/'service-worker-bootstrap.js'
                    entry.write_bytes(b"import './qa-native-fixture-port.js';\n"+entry.read_bytes())
                else:
                    manifest=json.loads(files['manifest.json'])
                    manifest['background']['service_worker']='qa-native-fixture.js'
                    manifest.pop('content_scripts',None)
                    (extension/'manifest.json').write_text(json.dumps(manifest),encoding='utf-8')
                    (extension/'qa-native-fixture-port.js').write_text(shim,encoding='utf-8')
                    (extension/'qa-native-fixture.js').write_text("import './qa-native-fixture-port.js'; import {ensureRpBrowserBridge,rpBrowserBridgeStatus} from './lib/rp-playwright-extension-bridge.js'; globalThis.__qaStart=ensureRpBrowserBridge;globalThis.__qaStatus=rpBrowserBridgeStatus;",encoding='utf-8')
                chrome=args.chrome or Path(pw.chromium.executable_path)
                assert chrome.is_file()
                profile=str(uuid4())
                def bootstrap(pid):
                    status,body=request('/browser/native',{'origin':test.ORIGIN,'message':{'type':'bootstrap','extension_id':test.EXTENSION_ID,'profile_instance_id':pid,'browser_family':'chrome','hello_ack_version':1}},{'Content-Type':'application/json','X-RP-Native-Host-Secret':secret})
                    assert status==200 and body['ok']
                    return body
                foreign=bootstrap(str(uuid4()))['identity']['local_core']
                foreign={'apiBase':foreign['api_base'],'deviceKey':foreign['device_key'],'sessionToken':foreign['session_token']}
                previous=None
                for attempt in range(2):
                    if not args.host_stdio: response=bootstrap(profile)
                    with pw.chromium.launch_persistent_context(str(root/'browser-profile'),channel='chromium',executable_path=str(chrome),headless=True,args=[f'--disable-extensions-except={extension}',f'--load-extension={extension}','--disable-background-networking','--no-first-run']) as context:
                        worker=next((w for w in context.service_workers if w.url.startswith('chrome-extension://'+test.EXTENSION_ID+'/')),None)
                        if worker is None:worker=context.wait_for_event('serviceworker',timeout=20000,predicate=lambda w:w.url.startswith('chrome-extension://'+test.EXTENSION_ID+'/'))
                        if args.host_stdio:
                            assert worker.url.endswith('/service-worker-bootstrap.js')
                            profile=exercise_host_stdio(exe,worker)
                            for _ in range(150):
                                sessions=request('/health')[1]['browser_bridge']['sessions']
                                if any(x['profile_instance_id']==profile and x['connected'] for x in sessions): break
                                time.sleep(.1)
                            else: raise RuntimeError('Native host handshake failed')
                        else:
                            boot=worker.evaluate("""async ({profile,response})=>{
                                    globalThis.__qaNative={profile,response};
                                    await chrome.storage.local.set({rpBrowserProfileInstanceId:profile});
                                    return (await globalThis.__qaStart('isolated-fixture')).ok;
                            }""",{'profile':profile,'response':response})
                            assert boot,'fixture native bootstrap did not connect'
                        sessions=request('/health')[1]['browser_bridge']['sessions']
                        session=next(x for x in sessions if x['profile_instance_id']==profile and x['connected'])
                        print('CONNECTED',attempt+1,'extension',version,flush=True)
                        previous=test.exercise_native_wire(context,worker,session,'http://127.0.0.1:'+str(server.server_port)+'/native-wire',foreign,previous,request_fn=signed)
                print('NATIVE_STDIO_PORT_FIXTURE_PASS' if args.host_stdio else 'SOURCE_NATIVE_FIXTURE_PASS',flush=True)
            finally:
                server.shutdown();thread.join(5)
                if proc.poll() is None:
                    (state/'controller-stop.request').write_text('stop')
                    try:proc.wait(timeout=15)
                    except sp.TimeoutExpired:proc.kill();proc.wait()
                print('AGENT_EXIT',proc.returncode,flush=True)
                assert proc.returncode==0
if __name__=='__main__':main()
