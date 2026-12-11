"""Smoke-test an installed RpSuite bridge against a running, unpaired Local agent."""
import argparse
import hashlib
import hmac
import http.server
import json
import os
from pathlib import Path
import struct
import subprocess
from tempfile import TemporaryDirectory
import time
import threading
from urllib.error import HTTPError
from urllib.request import Request, build_opener, ProxyHandler, urlopen
from uuid import uuid4


EXTENSION_ID = "ocpopmjnfhmpbijhghggejdohfakfkpg"
ORIGIN = f"chrome-extension://{EXTENSION_ID}/"


def frame(value):
    raw = json.dumps(value).encode()
    return struct.pack("<I", len(raw)) + raw


def replies(payload):
    while payload:
        length, = struct.unpack_from("<I", payload)
        assert len(payload) >= 4 + length
        yield json.loads(payload[4:4 + length])
        payload = payload[4 + length:]


def health():
    with urlopen("http://127.0.0.1:19487/health", timeout=4) as response:
        return json.load(response)


def signed(config,path,body,*,nonce=None):
    """Actual credential issued through the native host, never logged."""
    api=config['apiBase']
    assert api=='http://127.0.0.1:19487/prstudio-unified/v1'
    credential=config.get('sessionToken') or config['deviceKey']
    data=json.dumps(body,separators=(',',':')).encode()
    timestamp=str(int(time.time()))
    nonce=nonce or str(uuid4())
    target='/prstudio-unified/v1'+path
    canonical='\n'.join(('POST',target,timestamp,nonce,hashlib.sha256(data).hexdigest())).encode()
    signature=hmac.new(hashlib.sha256(credential.encode()).digest(),canonical,hashlib.sha256).hexdigest()
    headers={'Content-Type':'application/json','X-RP-Timestamp':timestamp,'X-RP-Nonce':nonce,'X-RP-Signature':signature}
    headers['X-RP-Session-Token' if config.get('sessionToken') else 'X-PRStudio-Device-Key']=credential
    opener=build_opener(ProxyHandler({}))
    try:
        with opener.open(Request(api+path,data,headers),timeout=75) as res:return res.status,json.load(res)
    except HTTPError as res:
        with res:return res.code,json.load(res)

HTML=b"""<!doctype html><meta charset=utf-8><title>Native host QA</title>
<label>Value<input id="value" value="before"></label>
<button id="increment" onclick="document.querySelector('#count').textContent=String(Number(document.querySelector('#count').textContent)+1)">Increment</button>
<output id="count">0</output>"""
class Fixture(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        if self.path!='/native-wire':self.send_error(404);return
        self.send_response(200);self.send_header('Content-Type','text/html');self.send_header('Content-Length',str(len(HTML)));self.end_headers();self.wfile.write(HTML)
    def log_message(self,*args):pass

def exercise_native_wire(context,worker,session,url,foreign,previous=None,*,request_fn=signed):
    from playwright.sync_api import expect
    config=worker.evaluate("async()=> (await chrome.storage.local.get('prstudioLocalCoreConfig')).prstudioLocalCoreConfig")
    assert config and config['deviceId'] and config.get('sessionToken'),'native bridge credentials absent'
    profile=worker.evaluate("async()=> (await chrome.storage.local.get('rpBrowserProfileInstanceId')).rpBrowserProfileInstanceId")
    assert profile==session['profile_instance_id']
    if previous:
        assert config['deviceId']==previous['device'] and profile==previous['profile'],'same profile lost durable identity'
        assert hashlib.sha256(config['sessionToken'].encode()).hexdigest()!=previous['session_hash'],'native reconnect did not rotate token'
    objective='native-wire-'+str(uuid4())
    def payload(action,args,binding):
        return {'objective_id':objective,'idempotency_key':str(uuid4()),'action':action,
                'arguments':args,'binding':binding,'profile_instance_id':profile,
                'browser_family':session['browser_family']}
    def execute(request):
        code,result=request_fn(config,'/playwright/execute',request)
        assert code==200 and result.get('ok') and result.get('delivery_attempted'),('native request failed',code,result.get('code'),result.get('error'),result.get('type'))
        return result
    def verify(request,result,observed):
        if result['mutation_class']=='mutation':
            data={'operation_id':result['operation_id'],'objective_id':request['objective_id'],
                  'postcondition_verified':True,'readback':observed}
            code,reply=request_fn(config,'/playwright/verify',data)
            assert code==200 and reply.get('ok') and reply.get('verification_state') in ('verified','recovered_verified'),'real receipt verification rejected'
    create=payload('playwright_bridge_create_owned_tab',{'url':url},{'mode':'new'})
    result=execute(create)
    tab=int(result['result']['tab_id'])
    visible=worker.evaluate("async id=>{const t=await chrome.tabs.get(id);return {id:t.id,url:t.url,pendingUrl:t.pendingUrl}}",tab)
    assert visible['id']==tab and (visible.get('url')==url or visible.get('pendingUrl')==url),'native tab creation not independently observed'
    page=next((p for p in context.pages if p.url==url),None)
    if page is None:
        # Page event may have preceded navigation; use an exact URL with a bounded poll.
        for _ in range(100):
            page=next((p for p in context.pages if p.url==url),None)
            if page is not None:break
            worker.evaluate("()=>true")
            time.sleep(.1)
    assert page is not None and sum(p.url==url for p in context.pages)==1,'native tab URL was not unique'
    expect(page.locator('#value')).to_have_value('before')
    verify(create,result,{'tab_id':tab,'url':page.url,'title':page.title()})
    binding={'tab_id':tab}
    request=payload('playwright_fill',{'selector':'#value','value':'native-wire-value','_execution_engine':'official_playwright'},binding)
    denied=dict(request,profile_instance_id=str(uuid4()))
    code,reply=request_fn(config,'/playwright/execute',denied)
    assert code==403 and reply.get('code')=='browser_profile_device_scope_mismatch','foreign profile accepted'
    expect(page.locator('#value')).to_have_value('before')
    result=execute(request)
    assert result['result']['engine']=='microsoft/playwright-python' and result['result']['tab_id']==tab,'official Playwright path or exact tab not exercised'
    expect(page.locator('#value')).to_have_value('native-wire-value')
    verify(request,result,{'tab_id':tab,'value':page.locator('#value').input_value()})
    click=payload('playwright_click',{'selector':'#increment','_execution_engine':'official_playwright'},binding)
    result=execute(click)
    expect(page.locator('#count')).to_have_text('1')
    code,reply=request_fn(config,'/playwright/execute',click)
    assert code==200 and reply.get('deduplicated') and not reply.get('delivery_attempted') and reply.get('do_not_replay'),'unverified mutation replay was not blocked'
    expect(page.locator('#count')).to_have_text('1')
    evidence={'operation_id':result['operation_id'],'objective_id':click['objective_id'],'postcondition_verified':True,'readback':{'count':1}}
    code,reply=request_fn(foreign,'/playwright/verify',evidence)
    assert code==403 and reply.get('code')=='browser_receipt_device_scope_mismatch','foreign browser verified mutation'
    verify(click,result,{'tab_id':tab,'count':int(page.locator('#count').inner_text())})
    code,reply=request_fn(config,'/playwright/execute',click)
    assert code==200 and reply.get('ok') and reply.get('deduplicated') and not reply.get('delivery_attempted') and reply.get('operation_id')==result['operation_id'],'verified mutation replay changed identity'
    expect(page.locator('#count')).to_have_text('1')
    if previous:
        code,reply=request_fn(config,'/playwright/execute',previous['click'])
        assert code==200 and reply.get('ok') and reply.get('deduplicated') and not reply.get('delivery_attempted') and reply.get('operation_id')==previous['operation'],'old mutation was not reconciled after browser restart'
        expect(page.locator('#count')).to_have_text('1')
    page.close()
    print('PASS '+('native host' if request_fn is signed else 'native port fixture')+' -> authenticated Local HTTP -> actual extension websocket -> official Playwright -> independent DOM -> receipt -> replay',flush=True)
    return {'device':config['deviceId'],'profile':profile,'session_hash':hashlib.sha256(config['sessionToken'].encode()).hexdigest(),'click':click,'operation':result['operation_id']}

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("install", type=Path)
    parser.add_argument("--chrome", type=Path)
    parser.add_argument("--profile", type=Path)
    parser.add_argument("--fresh-chromium", action="store_true")
    args = parser.parse_args()
    status = health()
    assert status["component"] == "rp_local_agent" and not status["wordpress_paired"]
    assert status["browser"]["standalone_browser_ready"]
    dependencies = args.install / "Dipendenze"
    if not dependencies.is_dir():
        dependencies = args.install
    host = dependencies / "native-host/RpSuite-NativeHost.exe"
    invalid_origin = subprocess.run([host, "chrome-extension://" + "a" * 32 + "/"],
                                    input=b"", capture_output=True, timeout=5)
    assert invalid_origin.returncode == 2 and not invalid_origin.stdout
    oversized = subprocess.run([host, ORIGIN], input=struct.pack("<I", 16385),
                               capture_output=True, timeout=5)
    assert oversized.returncode == 3 and not oversized.stdout
    bootstrap = {"type": "bootstrap", "hello_ack_version": 1, "extension_id": EXTENSION_ID,
                 "profile_instance_id": str(uuid4()), "browser_family": "chrome"}
    result = subprocess.run([host, ORIGIN], input=frame({}) + frame(bootstrap) + frame(bootstrap),
                            capture_output=True, timeout=20, check=True)
    denied, first, second = replies(result.stdout)
    assert denied == {"ok": False, "code": "native_invalid_bootstrap"}
    for reply in (first, second):
        assert reply["ok"] and reply["protocol_version"] == 2
        assert reply["extension_ws_url"].startswith("ws://127.0.0.1:19487/browser-bridge/extension/")
        assert reply["identity"] and "cdp_ws_url" not in reply
    assert first["browser_session_id"] == second["browser_session_id"]
    assert first["extension_ws_url"] != second["extension_ws_url"]
    print("Native Messaging: invalid origin, framing, bootstrap and token rotation passed")

    if args.chrome or args.fresh_chromium:
        from playwright.sync_api import sync_playwright

        extension = (args.install / "BrowserExtension").resolve()
        manifest = json.loads((extension / "manifest.json").read_bytes())
        if os.environ.get("RUNNER_ENVIRONMENT")!="github-hosted":
            raise RuntimeError("Native Messaging product journey requires disposable hosted Windows; no local production profile")
        identity=second["identity"]["local_core"]
        foreign={"apiBase":identity["api_base"],"deviceKey":identity["device_key"],"sessionToken":identity["session_token"]}
        with TemporaryDirectory(prefix="rpsuite-chrome-test-") as fresh, sync_playwright() as playwright, http.server.ThreadingHTTPServer(("127.0.0.1",0),Fixture) as server:
            url=f"http://127.0.0.1:{server.server_port}/native-wire"
            thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
            try:
                previous=None
                profile = args.profile if args.profile is not None else Path(fresh)
                chrome = args.chrome if args.chrome is not None else playwright.chromium.executable_path
                previous_worker = None
                for attempt in range(2):
                    with playwright.chromium.launch_persistent_context(
                        profile, executable_path=chrome, headless=True,
                        args=[f"--disable-extensions-except={extension}", f"--load-extension={extension}"]
                    ) as context:
                        worker = next(iter(context.service_workers), None)
                        if worker is None:
                            worker = context.wait_for_event("serviceworker", timeout=15000)
                        assert worker.url.startswith(ORIGIN)
                        deadline = time.monotonic() + 20
                        while time.monotonic() < deadline:
                            sessions = health()["browser_bridge"]["sessions"]
                            matching = [session for session in sessions
                                        if session["connected"] and session["extension_id"] == EXTENSION_ID
                                        and session["extension_version"] == manifest["version"]
                                        and session["worker_instance_id"] != previous_worker]
                            if len(matching) == 1:
                                previous_worker = matching[0]["worker_instance_id"]
                                session=matching[0]
                                break
                            time.sleep(0.5)
                        else:
                            raise AssertionError("Chrome did not establish its Native Messaging session")
                        previous=exercise_native_wire(context,worker,session,url,foreign,previous)
                    print(f"Chrome bootstrap passed, launch {attempt + 1}")
            finally:
                server.shutdown();thread.join(5)
            assert not thread.is_alive()
            print("PASS exact installed MV3 native messaging, signed HTTP, official browser effects and replay after browser restart")


if __name__ == "__main__":
    main()
