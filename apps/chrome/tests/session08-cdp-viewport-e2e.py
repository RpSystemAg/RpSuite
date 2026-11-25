"""Real isolated Chromium/CDP viewport and exact bitmap verification.

This is a browser engine integration smoke test, NOT proof that the live
Browser Agent extension or production WordPress site has been exercised.
"""
import base64
from io import BytesIO
from PIL import Image
from playwright.sync_api import sync_playwright

SIZES = [(320, 700), (390, 844), (768, 1024), (1440, 900), (1920, 1080)]


def run():
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path='/usr/bin/chromium', headless=True, args=['--no-sandbox'])
        try:
            page = browser.new_page(viewport={'width':1280,'height':720})
            page.set_content('<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1"><body>RpSuite CDP QA fixture</body>')
            session = page.context.new_cdp_session(page)
            for width, height in SIZES:
                session.send('Emulation.setDeviceMetricsOverride', {
                    'width':width,'height':height,'deviceScaleFactor':1,'mobile':False
                })
                dom = page.evaluate('({width:innerWidth,height:innerHeight})')
                metrics = session.send('Page.getLayoutMetrics').get('cssVisualViewport', {})
                screenshot = session.send('Page.captureScreenshot', {'format':'png','fromSurface':True,'captureBeyondViewport':False,
                    'clip':{'x':0,'y':0,'width':width,'height':height,'scale':1}})
                bitmap = Image.open(BytesIO(base64.b64decode(screenshot['data'])))
                assert (dom['width'],dom['height']) == (width,height)
                assert (round(metrics['clientWidth']),round(metrics['clientHeight'])) == (width,height)
                assert bitmap.size == (width,height)
                print(f'PASS CDP fixture {width}x{height}: DOM+CDP+PNG agree')
            session.send('Emulation.clearDeviceMetricsOverride')
        finally:
            browser.close()
    print(f'Session08 isolated CDP E2E pass: {len(SIZES)} viewports')


if __name__ == '__main__':
    run()
