"""Real isolated Local Core HTTP, persisted profile identity and rejection effects."""
import os
import base64
from urllib.parse import urlsplit
from concurrent.futures import ThreadPoolExecutor
from contextlib import closing
import json
from pathlib import Path
import socket
import sqlite3
import subprocess as sp
import sys
import tempfile
import time
from urllib.request import Request, build_opener, ProxyHandler
from urllib.error import HTTPError
from uuid import uuid4

ROOT=Path(__file__).resolve().parents[2]
EXT='ocpopmjnfhmpbijhghggejdohfakfkpg'
ORIGIN='chrome-extension://'+EXT+'/'
KEY='interface:local-native-auth'

def check(ok,label):
    if not ok:raise AssertionError(label)
def proof(checkname,oracle):
    print('QA_ACCEPTANCE '+json.dumps({'obligation':KEY,'check':checkname,'oracle':oracle,'pass':True}),flush=True)
def main():
    with tempfile.TemporaryDirectory(prefix='rpsuite-native-http-') as d:
        root=Path(d);state=root/'state';workspace=root/'workspace'
        state.mkdir();workspace.mkdir()
        with socket.socket() as reserve:
            reserve.bind(('127.0.0.1',0));port=reserve.getsockname()[1]
        env=dict(os.environ,PYTHONPATH=str(ROOT/'apps/windows/agent'),RPSUITE_STATE_ROOT=str(state),
                 RPSUITE_ALLOWED_ROOT=str(workspace),RPSUITE_PORT=str(port),PYTHONUTF8='1')
        base=f'http://127.0.0.1:{port}'
        opener=build_opener(ProxyHandler({}))
        def req(path,payload=None,secret=None):
            data=None if payload is None else json.dumps(payload).encode()
            headers={'Content-Type':'application/json'}
            if secret is not None:headers['X-RP-Native-Host-Secret']=secret
            try:
                with opener.open(Request(base+path,data,headers),timeout=10) as res:return res.status,json.load(res)
            except HTTPError as res:return res.code,json.load(res)
        def start():
            proc=sp.Popen([sys.executable,'-B','-c','import sys; sys.path.insert(0,sys.argv.pop(1)); from rp_local_agent.main import run; raise SystemExit(run())',str(ROOT/'apps/windows/agent')],env=env,cwd=workspace,
                          stdout=sp.DEVNULL,stderr=sp.PIPE)
            try:
                for _ in range(150):
                    if proc.poll() is not None:raise AssertionError('isolated Local Core exited: '+proc.stderr.read().decode('utf-8','replace')[-2500:])
                    try:
                        status,body=req('/health')
                        if status==200 and body.get('component')=='rp_local_agent' and (state/'native-host-secret.txt').exists():
                            check(not body['wordpress_paired'],'unexpected pairing')
                            return proc
                    except OSError:pass
                    time.sleep(.1)
                raise AssertionError('Local Core did not start')
            except BaseException:
                proc.kill();proc.wait();raise
        def stop(proc):
            if proc.poll() is None:
                (state/'controller-stop.request').write_text('stop')
                try:proc.wait(timeout=15)
                except sp.TimeoutExpired:proc.kill();proc.wait();raise
            proc.stderr.close()
            check(proc.returncode==0,'Local Core did not stop cleanly')
        def sessions():return req('/health')[1]['browser_bridge']['sessions']
        def ws_status(url):
            u=urlsplit(url)
            key=base64.b64encode(os.urandom(16)).decode()
            target=u.path+'?'+u.query
            with socket.create_connection(('127.0.0.1',port),timeout=5) as conn:
                conn.sendall(('GET '+target+' HTTP/1.1\r\nHost: 127.0.0.1:'+str(port)+'\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: '+key+'\r\nOrigin: '+ORIGIN.rstrip('/')+'\r\n\r\n').encode())
                raw=b''
                while b'\r\n' not in raw:
                    chunk=conn.recv(1024)
                    check(bool(chunk),'websocket response absent')
                    raw+=chunk
                return int(raw.split(b'\r\n',1)[0].split()[1])

        def counts():
            with closing(sqlite3.connect(state/'agent.sqlite3')) as db:
                return tuple(db.execute('SELECT COUNT(*) FROM '+t).fetchone()[0] for t in ('devices','device_sessions'))
        pid=str(uuid4());message={'type':'bootstrap','extension_id':EXT,'profile_instance_id':pid,'browser_family':'chrome','hello_ack_version':1}
        def bootstrap(msg=None,secret=None,origin=ORIGIN):
            return req('/browser/native',{'origin':origin,'message':msg or message},secret)
        proc=start()
        try:
            secret=(state/'native-host-secret.txt').read_text().strip()
            before=counts();check(not sessions(),'unexpected pre-existing browser session')
            for invalid in (None,'not-the-secret'):
                status,body=bootstrap(secret=invalid)
                check(status==403 and body.get('code')=='native_host_auth_failed','invalid secret accepted')
            for msg,origin in ((dict(message,extension_id='a'*32),ORIGIN),
                               (dict(message,profile_instance_id='invalid'),ORIGIN),
                               (message,'https://example.invalid')):
                status,body=bootstrap(msg,secret,origin)
                check(status==403,'invalid native identity accepted')
            check(counts()==before and not sessions(),'denials had side effects')
            proof('denial-no-mutation','actual-http-secret-origin-profile-denied-sql-unchanged')
            status,first=bootstrap(secret=secret);check(status==200 and first['ok'],'valid bootstrap failed')
            status,second=bootstrap(secret=secret);check(status==200 and second['ok'],'valid reconnect failed')
            one=first['identity']['local_core'];two=second['identity']['local_core']
            check(one['device_id']==two['device_id'] and one['session_token']!=two['session_token'],'device continuity/rotation')
            check(first['browser_session_id']==second['browser_session_id'] and first['extension_ws_url']!=second['extension_ws_url'],'bridge token rotation')
            check(len(sessions())==1 and counts()[0]==before[0]+1,'duplicate device')
            status,other=bootstrap(dict(message,profile_instance_id=str(uuid4())),secret)
            check(status==200 and other['identity']['local_core']['device_id']!=one['device_id'],'different profiles share device')
            check(other['browser_session_id']!=first['browser_session_id'] and len(sessions())==2,'different profiles share bridge')
            proof('profile-identity-rotation','actual-http-same-profile-reconnect-distinct-profile-sql')
            old=sessions();oldcount=counts()
            status,body=bootstrap(dict(message,browser_family='edge'),secret)
            check(status==403 and body.get('message')=='browser_profile_family_ownership_changed','family conflict not rejected')
            check(sessions()==old and counts()==oldcount,'rejected family changed a live bridge or database')
            check(ws_status(first['extension_ws_url'])==403,'old rotated websocket token accepted')
            check(ws_status(second['extension_ws_url'])==101,'denied handshake invalidated current websocket token')
            # Concurrent first connection for a distinct profile may rotate
            # credentials, but must never create two durable devices.
            newprofile=dict(message,profile_instance_id=str(uuid4()))
            with ThreadPoolExecutor(max_workers=2) as pool:
                results=list(pool.map(lambda _:bootstrap(newprofile,secret),range(2)))
            check(all(code==200 and result['ok'] for code,result in results),'concurrent valid bootstrap failed')
            check(len({result['identity']['local_core']['device_id'] for _,result in results})==1,'concurrent bootstrap duplicated device')
            check(counts()[0]==before[0]+3,'concurrent durable identity count')
            proof('concurrent-identity','two-real-http-bootstrap-one-durable-profile-device')

            proof('foreign-profile-no-mutation','actual-http-family-conflict-sessions-and-sql-unchanged')
        finally:stop(proc)
        proc=start()
        try:
            check(not sessions(),'bridge session leaked across process')
            check((state/'native-host-secret.txt').read_text().strip()==secret,'native secret changed on restart')
            oldcount=counts()
            status,body=bootstrap(dict(message,browser_family='edge'),secret)
            check(status==403 and body.get('message')=='browser_profile_family_ownership_changed','durable family conflict not rejected')
            check(not sessions() and counts()==oldcount,'rejected durable owner created a ghost session')
            status,again=bootstrap(secret=secret)
            check(status==200 and again['identity']['local_core']['device_id']==one['device_id'],'persisted browser identity lost')
            check(again['identity']['local_core']['session_token']!=two['session_token'],'session did not rotate')
            check(counts()[0]==before[0]+3,'duplicate device after restart')
            proof('restart','actual-process-restart-durable-device-identity')
        finally:stop(proc)
if __name__=='__main__':main()
