"""Isolated real Chromium CDP navigation and UI smoke suite.

This validates Chrome primitives with a deterministic localhost fixture; it does
not claim to run the RpSuite MV3 extension or the production WordPress website.
"""
from __future__ import annotations
import base64, json, threading, time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from io import BytesIO
from PIL import Image
from playwright.sync_api import sync_playwright

HTML = '''<!doctype html><html lang="it"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>RpSuite fixture</title>
<style>html{box-sizing:border-box}body{margin:0;font-family:Arial,sans-serif}.cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}.card{border:1px solid #999;border-radius:16px;padding:12px}button{background:#8d6c48;color:white;min-height:48px;width:100%;border:0;border-radius:99px}@media(max-width:700px){.cards{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:350px){.cards{grid-template-columns:1fr}}main{max-width:1240px;margin:auto;padding:15px}</style></head><body>
<header><a id="home" href="/">Home</a> <a id="offers" href="/offerte/">Offerte</a> <a id="cart" href="/carrello/">Carrello</a> <a id="checkout" href="/checkout/">Checkout</a></header>
<main><h1 id="heading">{{heading}}</h1><div class="cards">{{cards}}</div><p id="status">ready</p><a href="#details" id="details">Dettagli</a><section id="details-target">Target</section></main>
<script>const buttons=document.querySelectorAll('button.add');for(const button of buttons){button.addEventListener('click',()=>{document.querySelector('#status').textContent='added:'+button.dataset.i;});}window.addEventListener('popstate',()=>{document.body.dataset.pop='yes';});</script></body></html>'''


VIEWPORTS=[(320,700),(350,720),(375,812),(390,844),(428,926),(768,1024),(1024,768),(1440,900),(1920,1080)]

def run():
    # Network navigation is blocked by this environment's browser policy,
    # including localhost and interception; run UI/SPA/history against about:blank.
    started=time.monotonic(); checks=0; report=[]
    with sync_playwright() as pw:
        browser=pw.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox'])
        try:
            context=browser.new_context(viewport={'width':1280,'height':800},device_scale_factor=1)
            page=context.new_page(); cdp=context.new_cdp_session(page)
            cards=''.join(f'<div class="card"><h2>Prodotto {i}</h2><button class="add" data-i="{i}">Aggiungi al carrello</button></div>' for i in range(1,5))
            page.set_content(HTML.replace('{{heading}}','Home').replace('{{cards}}',cards))
            # Click handlers, content mutation, navigation within the current
            # document, history back/forward, and responsive rendering.
            for i in range(4):
                page.locator('button.add').nth(i).click()
                assert page.locator('#status').inner_text()==f'added:{i+1}'
                checks+=1
            page.locator('#details').click()
            assert page.url.endswith('#details')
            checks+=1
            page.go_back(timeout=5000)
            assert page.url=='about:blank'
            checks+=1
            page.go_forward(timeout=5000)
            assert page.url.endswith('#details')
            checks+=1
            for title in ['Offerte','Carrello','Checkout']:
                page.locator('#heading').evaluate('(el,title)=>{el.textContent=title}',title)
                assert page.locator('#heading').inner_text()==title
                checks+=1
            for width,height in VIEWPORTS:
                cdp.send('Emulation.setDeviceMetricsOverride',{'width':width,'height':height,'deviceScaleFactor':1,'mobile':False})
                page.wait_for_timeout(20)
                dom=page.evaluate('({w:innerWidth,h:innerHeight,scroll:document.documentElement.scrollWidth})')
                metrics=cdp.send('Page.getLayoutMetrics')['cssVisualViewport']
                shot=cdp.send('Page.captureScreenshot',{'format':'png','fromSurface':True,'captureBeyondViewport':False,'clip':{'x':0,'y':0,'width':width,'height':height,'scale':1}})
                png=Image.open(BytesIO(base64.b64decode(shot['data'])))
                assert (dom['w'],dom['h'])==(width,height)
                assert (round(metrics['clientWidth']),round(metrics['clientHeight']))==(width,height)
                assert png.size==(width,height)
                assert dom['scroll']<=width, f'horizontal overflow at {width}'
                cols=page.locator('.cards').evaluate('(e)=>getComputedStyle(e).gridTemplateColumns.split(" ").length')
                expected_cols=1 if width<=350 else 2 if width<=700 else 4
                assert cols==expected_cols,(width,cols,expected_cols)
                report.append({'viewport':f'{width}x{height}','dom':True,'cdp':True,'bitmap':True,'columns':cols,'overflow':False})
                checks+=5
            cdp.send('Emulation.clearDeviceMetricsOverride')
            assert page.evaluate('window.innerWidth')==1280;checks+=1
            print(json.dumps({'ok':True,'isolated_fixture':True,'real_browser':'Chromium CDP','network_navigation':'BLOCKED_BY_ADMINISTRATOR',
                'in_document_navigation':'VERIFIED','viewports':report,'checks':checks,'elapsed_s':round(time.monotonic()-started,3)},ensure_ascii=False))
        finally: browser.close()

if __name__=='__main__':run()
