"""Actual process death after durable effect, before transport acknowledgement."""
import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
from test_reliability_scenarios import Fixture, Transport, task

EXIT_CRASH=73
class CrashTransport(Transport):
    def complete(self,tid,lease,result,receipt=None,**kwargs):
        assert receipt and receipt['verified'] is True
        os._exit(EXIT_CRASH)

def child(base,mode):
    f=Fixture.__new__(Fixture)
    f.base=base
    f.root=base/'allowed'
    f.path=f.root/'fixture.txt'
    f.peer=CrashTransport() if mode=='crash' else Transport()
    f.open()
    try:
        t=json.loads((base/'task.json').read_text(encoding='utf-8'))
        f.worker._handle(t)
        assert mode!='crash','fault boundary not reached'
        f.successful(t['task_uuid'])
        receipt=f.peer.completed[t['task_uuid']][1]
        assert receipt['verified'] is True
        print(json.dumps({'pid':os.getpid(),'task':t['task_uuid'],'receipt':receipt}))
    finally:
        f.close()

def main():
    if len(sys.argv)==3:
        child(Path(sys.argv[1]),sys.argv[2])
        return
    with tempfile.TemporaryDirectory(prefix='rpsuite-process-crash-') as tmp:
        base=Path(tmp)
        f=Fixture(base)
        t=task('local.fs.append',path=str(f.path),data='!')
        (base/'task.json').write_text(json.dumps(t),encoding='utf-8')
        f.close()
        cmd=[sys.executable,'-B',str(Path(__file__).resolve()),str(base)]
        crash=subprocess.run(cmd+['crash'],capture_output=True,timeout=30)
        assert crash.returncode==EXIT_CRASH,(crash.returncode,crash.stderr)
        assert f.path.read_bytes()==b'before!'
        # New OS process, not merely a new database connection or worker object.
        replay=subprocess.run(cmd+['replay'],capture_output=True,timeout=30,check=True)
        proof=json.loads(replay.stdout)
        assert proof['pid']!=os.getpid() and proof['task']==t['task_uuid']
        assert f.path.read_bytes()==b'before!'
        assert proof['receipt']['verified'] and proof['receipt']['do_not_replay']
        f.open()
        try:
            rows=f.db.connect().execute('SELECT attempt_count,status,verification_state FROM operations WHERE objective_id=?',('wp:'+t['task_uuid'],)).fetchall()
            assert len(rows)==1 and rows[0]['attempt_count']==1 and rows[0]['status']=='completed'
            assert rows[0]['verification_state'] in ('verified','recovered_verified')
            out=f.db.connect().execute('SELECT lease_token FROM wordpress_outbox WHERE task_uuid=?',(t['task_uuid'],)).fetchone()
            assert out is not None and out['lease_token'] is None
        finally:
            f.close()
        print('PASS actual process death, durable receipt, new process replay, one append and cleared outbox')
        print('PASS observed_sha256 '+hashlib.sha256(f.path.read_bytes()).hexdigest())

if __name__=='__main__':
    main()
