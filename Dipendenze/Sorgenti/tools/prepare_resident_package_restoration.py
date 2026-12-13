"""Reconstruct retained component archives from exact current source; never certify or update refs."""
import base64
import hashlib
import json
import os
from pathlib import Path
import subprocess as sp
import tempfile
from zipfile import ZipFile

from release import ROOT, load_component, write_archive, CHROME_STORE_PREFIX
from check_retired_runtime import inspect_payload

repo=os.environ['GITHUB_REPOSITORY']
source=os.environ['GITHUB_SHA']
assert os.environ['GITHUB_REF']=='refs/heads/RpConnectorSystem'
assert sp.check_output(['git','rev-parse','HEAD'],text=True).strip()==source

def build(base, manifest, chrome=False):
    files,version=load_component(base,manifest,is_chrome=chrome)
    for n in (manifest,'FILE-INTEGRITY.json'):
        assert files[n]==(base/n).read_bytes(), ('stale manifest',n)
    for n in files:
        assert not n.lower().endswith(('.exe','.msi')),n
        assert 'rp_local_agent/' not in n and 'native-host/' not in n,n
    findings=[hit for n,d in files.items() for hit in inspect_payload(n,d)]
    return files,version,findings

def publish_blob(path,files):
    write_archive(path,files)
    with ZipFile(path) as z:
        assert z.testzip() is None
        assert set(z.namelist())==set(files)
        assert all(z.read(n)==d for n,d in files.items())
    data=path.read_bytes()
    gitsha=hashlib.sha1(b'blob '+str(len(data)).encode()+b'\0'+data).hexdigest()
    result=json.loads(sp.check_output(['gh','api','--method','POST',f'repos/{repo}/git/blobs','--input','-'],input=json.dumps({'content':base64.b64encode(data).decode(),'encoding':'base64'}).encode()))
    assert result['sha']==gitsha
    return {'blob':gitsha,'sha256':hashlib.sha256(data).hexdigest(),'bytes':len(data),'members':len(files)}

wp,v,wfind=build(ROOT/'apps/wordpress/rpsuite-unified-control','MANIFEST.json')
chrome,cv,cfind=build(ROOT/'apps/chrome','COMPONENT-MANIFEST.json',True)
for name in wp:
    if name.endswith('.php'):
        sp.run(['php','-l',str(ROOT/'apps/wordpress/rpsuite-unified-control'/name)],check=True,stdout=sp.DEVNULL)
print('PHP_LINT_PASS',sum(n.endswith('.php') for n in wp),flush=True)
with tempfile.TemporaryDirectory() as tmp:
    out=Path(tmp)
    result={'source':source,'release_status':'BLOCKED','wordpress_findings':len(wfind),'chrome_findings':len(cfind),'packages':{}}
    result['packages']['RpSuite-WordPress.zip']=publish_blob(out/'RpSuite-WordPress.zip',{'rpsuite-unified-control/'+n:d for n,d in wp.items()})
    name=f'{CHROME_STORE_PREFIX}{cv}.zip'
    result['packages']['Dipendenze/'+name]=publish_blob(out/name,chrome)
    print('RESIDENT_PACKAGE_RESTORATION='+json.dumps(result,sort_keys=True),flush=True)
# This only stages binary objects; the caller reviews and publishes canonical paths.
# Existing release, retirement and QA gates remain independent and mandatory.
