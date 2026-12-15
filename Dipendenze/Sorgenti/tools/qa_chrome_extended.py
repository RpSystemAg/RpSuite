"""Real Chromium tests using deliberately instrumented isolated MV3 copies.
No external site flags are inherited; continuation and gateway HTTP are local
fixtures, not real ChatGPT. The production native host is disabled.
"""
import argparse
from contextlib import nullcontext
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess as sp
import tempfile

ROOT=Path(__file__).resolve().parents[1]
MODES={
    'cdp':None,'continuation':'RPSUITE_TEST_CHAT_CONTINUATION',
    'pixel':'RPSUITE_TEST_PIXEL_GRID','download':'RPSUITE_TEST_DOWNLOAD_BYTES',
    'screencast':'RPSUITE_TEST_SCREENCAST',
    'render-environment':'RPSUITE_TEST_RENDER_ENVIRONMENT',
    'connections':'RPSUITE_TEST_CONNECTIONS',
    'node-inspection':'RPSUITE_TEST_NODE_INSPECTION',
    'crawl-worker':'RPSUITE_TEST_CRAWL_RESTART','crawl-browser':None,
}
INTERFACES={mode:'chrome-'+('resident-cdp' if mode=='cdp' else mode)+'-fixture' for mode in MODES}
def need(ok,message):
    if not ok:raise RuntimeError(message)
def names():
    data=json.loads((ROOT/'tools/qa-chrome-scenarios.json').read_text(encoding='utf-8'))
    need(set(data)==set(MODES),'scenario manifest mismatch')
    for key,rows in data.items():need(rows and len(rows)==len(set(rows)),'empty or duplicate scenario: '+key)
    return data
def validate(mode,work,log,expected):
    if mode=='crawl-browser':
        observed=re.findall(r'^PASS browser process restart / ([a-z_]+): ',log,re.M)
    else:
        d=json.loads((work/'results.json').read_text(encoding='utf-8'))
        need(d['production_native_host_disabled'] is True,'fixture did not disable production native host')
        for file,sha in d['runtime_sha256'].items():
            p=(ROOT/'apps/chrome'/file).resolve()
            need(p.is_relative_to((ROOT/'apps/chrome').resolve()) and p.is_file(),'unsafe source file')
            need(hashlib.sha256(p.read_bytes()).hexdigest()==sha,'source bytes differ')
        build=json.loads((ROOT/'apps/chrome/BUILD-INFO.json').read_text(encoding='utf-8'))
        need(set(d['runtime_sha256'])==set(build['executor_source_scope']),'incomplete source identity')
        need(d['content_scripts_enabled']==(mode=='continuation'),'fixture content script scope mismatch')
        need(all(x['status']=='passed' for x in d['results']),'scenario failure')
        observed=[x['name'] for x in d['results']]
    need(len(observed)==len(set(observed)) and set(observed)==set(expected),'missing, duplicate or unreviewed scenario: '+mode)
    for check in expected:
        print('QA_ACCEPTANCE '+json.dumps({'obligation':'interface:'+INTERFACES[mode],
            'check':check,'oracle':'real-isolated-mv3-'+mode,'pass':True},ensure_ascii=True,sort_keys=True),flush=True)

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--browser',type=Path)
    parser.add_argument('--work',type=Path)
    parser.add_argument('--mode',choices=MODES,action='append')
    args=parser.parse_args()
    browser=args.browser
    if browser is None:
        from playwright.sync_api import sync_playwright
        with sync_playwright() as pw:browser=Path(pw.chromium.executable_path)
    need(browser.is_file(),'Chromium executable unavailable')
    tests=ROOT/'apps/chrome/tests';source=ROOT/'apps/chrome';expected=names()
    env={k:v for k,v in os.environ.items() if not k.startswith('RPSUITE_TEST_')}
    env['RPSUITE_TEST_BROWSER_EXE']=str(browser.resolve())
    env['NO_PROXY']='localhost,127.0.0.1';env['no_proxy']=env['NO_PROXY']
    failures=[]
    if args.work:args.work.mkdir(parents=True,exist_ok=False)
    holder=nullcontext(str(args.work)) if args.work else tempfile.TemporaryDirectory(prefix='rpsuite-extended-chrome-',dir=ROOT.parent)
    with holder as tmp:
        for mode in args.mode or MODES:
            work=Path(tmp)/mode;work.mkdir()
            e=dict(env,RPSUITE_TEST_WORK=str(work))
            if MODES[mode]:e[MODES[mode]]='only'
            command=['node',str(tests/'crawl-browser-restart.cjs'),str(browser.resolve()),str(source)] if mode=='crawl-browser' else ['node',str(tests/'cdp-only-e2e.cjs'),str(source)]
            print('SCENARIO_START '+mode,flush=True)
            cp=sp.run(command,cwd=ROOT,env=e,stdout=sp.PIPE,stderr=sp.STDOUT,encoding='utf-8',errors='replace',timeout=420 if mode=='crawl-browser' else 300)
            print(cp.stdout,flush=True)
            try:
                need(cp.returncode==0,'nonzero scenario exit')
                validate(mode,work,cp.stdout,expected[mode])
            except (OSError,ValueError,KeyError,RuntimeError) as error:
                failures.append((mode,str(error)))
    print(json.dumps({'scenarios':sum(len(expected[m]) for m in args.mode or MODES),'failed':failures,'scope':'isolated instrumented MV3, not installed native host or ChatGPT'}),flush=True)
    return int(bool(failures))
if __name__=='__main__':raise SystemExit(main())
