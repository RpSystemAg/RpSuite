"""Real MV3 package, real Chromium, disposable profile and loopback DOM.
No native host, OAuth or actual ChatGPT acceptance is inferred.
"""
import base64
import hashlib
import http.server
import json
import os
from pathlib import Path
import sys
import tempfile
import threading
import time
from zipfile import ZipFile
from playwright.sync_api import sync_playwright, expect
ROOT=Path(__file__).resolve().parents[2]
sys.path.insert(0,str(ROOT/'tools'))
import release

def check(ok,label):
    if not ok:raise AssertionError(label)
def proof(key,checkname,oracle):
    print('QA_ACCEPTANCE '+json.dumps({'obligation':key,'check':checkname,'oracle':oracle,'pass':True},sort_keys=True),flush=True)

HTML=b"""<!doctype html><meta charset="utf-8"><title>RpSuite isolated browser fixture</title>
<label>Value<input id="value" value="before"></label>
<button id="go">Commit</button><output id="result">none</output>
<label>Enabled<input type="checkbox" id="enabled"></label>
<label>Choice<select id="choice"><option value="a">A</option><option value="b">B</option></select></label>
<div style="height:2000px"></div>
<script>
document.querySelector('#go').addEventListener('click',()=>{document.querySelector('#result').textContent=document.querySelector('#value').value});
document.querySelector('#value').addEventListener('keydown',e=>{if(e.key==='Enter')document.querySelector('#result').textContent='enter:'+e.target.value});
</script>"""
class Handler(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        if self.path!='/fixture':self.send_error(404);return
        self.send_response(200);self.send_header('Content-Type','text/html; charset=utf-8');self.send_header('Content-Length',str(len(HTML)));self.end_headers();self.wfile.write(HTML)
    def log_message(self,*args):pass

def main():
    with tempfile.TemporaryDirectory(prefix='rpsuite-mv3-') as d, http.server.ThreadingHTTPServer(('127.0.0.1',0),Handler) as server, sync_playwright() as pw:
        root=Path(d);extension=root/'extension';extension.mkdir()
        files,version=release.load_component(ROOT/'apps/chrome','COMPONENT-MANIFEST.json',is_chrome=True)
        for name in ('COMPONENT-MANIFEST.json','FILE-INTEGRITY.json'):
            check(files[name]==(ROOT/'apps/chrome'/name).read_bytes(),'stale package manifest')
        archive=root/'chrome.zip'
        release.write_archive(archive,{'BrowserExtension/'+name:body for name,body in files.items()})
        with ZipFile(archive) as z:
            check(set(z.namelist())=={'BrowserExtension/'+name for name in files} and z.testzip() is None,'package inventory')
            for name,body in files.items():
                target=extension/name;target.parent.mkdir(parents=True,exist_ok=True)
                payload=z.read('BrowserExtension/'+name);check(payload==body,'archive bytes');target.write_bytes(payload)
        manifest=json.loads(files['manifest.json'])
        eid=hashlib.sha256(base64.b64decode(manifest['key'],validate=True)).hexdigest()[:32].translate(str.maketrans('0123456789abcdef','abcdefghijklmnop'))
        origin='chrome-extension://'+eid
        url='http://127.0.0.1:'+str(server.server_port)+'/fixture'
        thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
        profile=root/'profile'
        try:
            def launch():
                return pw.chromium.launch_persistent_context(str(profile),channel='chromium',executable_path=os.environ.get('RPSUITE_QA_CHROMIUM'),headless=True,args=[f'--disable-extensions-except={extension}',f'--load-extension={extension}','--disable-background-networking','--no-first-run'])
            def worker(context):
                return next((w for w in context.service_workers if w.url.startswith(origin+'/')),None) or context.wait_for_event('serviceworker',predicate=lambda w:w.url.startswith(origin+'/'),timeout=20000)
            with launch() as context:
                w=worker(context)
                check(w.url==origin+'/'+manifest['background']['service_worker'],'actual packaged MV3 worker')
                check(w.evaluate('chrome.runtime.getManifest().version')==version,'running version')
                page=context.new_page();page.goto(url,wait_until='load')
                def send(kind,**args):
                    return w.evaluate("""async ({url,payload}) => {
                      const tabs=await chrome.tabs.query({});
                      const tab=tabs.find(t=>t.url===url);
                      if (!tab) throw new Error('fixture tab missing');
                      return await chrome.tabs.sendMessage(tab.id,{channel:'prstudio-page-runtime',...payload});
                    }""",{'url':url,'payload':{'kind':kind,**args}})
                ping=send('ping')
                check(ping['ok'] and ping['result']['pong'] and ping['result']['url']==url,'runtime ping')
                check(page.evaluate("typeof globalThis.__PRSTUDIO_PAGE_RUNTIME_V3__")=='undefined','isolated world')
                def action(name,**args):
                    response=send('dom_action',action=name,args=args)
                    check(response['ok'] and response['result']['ok'],name+': '+str(response))
                    return response['result']
                action('fill',selector='#value',value='fixture-123')
                expect(page.locator('#value')).to_have_value('fixture-123')
                action('click',selector='#go')
                expect(page.locator('#result')).to_have_text('fixture-123')
                action('press',selector='#value',key='Enter')
                expect(page.locator('#result')).to_have_text('enter:fixture-123')
                action('check',selector='#enabled',value=True)
                expect(page.locator('#enabled')).to_be_checked()
                action('select',selector='#choice',value='b')
                expect(page.locator('#choice')).to_have_value('b')
                read=send('read_value',selector='#choice')['result']
                check(read['selectedValues']==['b'],'real readback')
                result=send('dom_action',action='fill',args={'selector':'#does-not-exist','value':'no'})
                check(result['ok'] and not result['result']['ok'],'missing target rejected')
                expect(page.locator('#value')).to_have_value('fixture-123')
                page.evaluate("document.body.insertAdjacentHTML('afterbegin','<button id=\"dynamic\">New</button>')")
                deadline=time.monotonic()+8
                while time.monotonic()<deadline:
                    new=send('ping')['result']
                    if new['domVersion']>ping['result']['domVersion']:break
                    time.sleep(.1)
                else:raise AssertionError('dynamic DOM invalidation absent')
                check(action('locate',selector='#dynamic')['matched'],'dynamic target')
                proof('interface:chrome-runtime','dom-effects','packaged-worker-message-independent-dom-readback')
                panel=context.new_page();errors=[]
                panel.on('pageerror',lambda e:errors.append(str(e)))
                panel.goto(origin+'/sidepanel.html')
                expect(panel.locator('h1')).to_have_text('RpSuite Browser')
                panel.locator('[data-tab="logs"]').click()
                expect(panel.locator('#tab-logs')).to_be_visible()
                panel.locator('[data-tab="automation"]').click()
                expect(panel.locator('#tab-automation')).to_be_visible()
                toggle=panel.locator('#chatContinuationEnabled')
                expect(toggle).to_be_checked()
                toggle.uncheck()
                expect(panel.locator('#chatContinuationStatus')).to_have_text('Ripresa automatica in pausa.')
                check(w.evaluate("async()=> (await chrome.storage.local.get('rpChatContinuationEnabled')).rpChatContinuationEnabled") is False,'storage independent readback')
                check(not errors,'panel page errors: '+str(errors))
            with launch() as context:
                w=worker(context)
                panel=context.new_page();panel.goto(origin+'/sidepanel.html')
                panel.locator('[data-tab="automation"]').click()
                expect(panel.locator('#tab-automation')).to_be_visible()
                expect(panel.locator('#chatContinuationEnabled')).not_to_be_checked()
                expect(panel.locator('#chatContinuationStatus')).to_have_text('Ripresa automatica in pausa.')
                check(w.evaluate("async()=> (await chrome.storage.local.get('rpChatContinuationEnabled')).rpChatContinuationEnabled") is False,'restart storage')
                panel.locator('#chatContinuationEnabled').check()
                expect(panel.locator('#chatContinuationStatus')).not_to_have_text('Ripresa automatica in pausa.')
                check(w.evaluate("async()=> (await chrome.storage.local.get('rpChatContinuationEnabled')).rpChatContinuationEnabled") is True,'restore setting')
                for key in ('ui:apps/chrome/sidepanel.html','ui:apps/chrome/sidepanel.css'):
                    proof(key,'runtime-render','actual-packaged-sidepanel-tabs-visible')
                    proof(key,'interaction-or-resource-validation','actual-sidepanel-setting-persisted-restart')
                proof('interface:chrome-runtime','worker-and-sidepanel','packaged-worker-version-panel-restart-storage')
        finally:
            server.shutdown();thread.join(5)
            check(not thread.is_alive(),'fixture stopped')

if __name__=='__main__':main()
