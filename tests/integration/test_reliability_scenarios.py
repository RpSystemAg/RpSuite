"""Synthetic fixtures exercising the actual Local Agent worker.
Transport is mocked, not proof of a real MCP/ChatGPT connection."""
import argparse
import hashlib
import json
from pathlib import Path
import sys
import tempfile
from uuid import uuid4

ROOT=Path(__file__).resolve().parents[2]
sys.path.insert(0,str(ROOT/"apps/windows/agent"))
from rp_local_agent.db import Database
from rp_local_agent.dispatcher import Dispatcher
from rp_local_agent.fs_provider import FilesystemProvider
from rp_local_agent.path_policy import RootPolicy
from rp_local_agent.supervisor import DurableObjectiveSupervisor
from rp_local_agent.worker import OutboundWorker

class Transport:
    def __init__(self):
        self.completed={}
        self.failed={}
        self.drop_ack=False
    def creds(self):
        return {"site_url":"https://fixture.invalid","device_id":"qa-fixture"}
    def running(self,*args,**kwargs):
        pass
    def task_heartbeat(self,*args,**kwargs):
        return {"ok":True}
    def complete(self,tid,lease,result,receipt=None,**kwargs):
        if self.drop_ack:
            self.drop_ack=False
            raise ConnectionError("synthetic acknowledgement loss")
        self.completed[tid]=(result,receipt)
    def fail(self,tid,lease,error,**kwargs):
        self.failed[tid]=error

def check(ok,label):
    if not ok:
        raise AssertionError(label)

def sha(data):
    return hashlib.sha256(data).hexdigest()

def task(action,**arguments):
    return {"task_uuid":str(uuid4()),"lease_token":"fixture-lease","attempt_count":1,
            "action":action,"arguments":arguments}

class Fixture:
    def __init__(self,base):
        self.base=base
        self.root=base/"allowed"
        self.root.mkdir()
        self.path=self.root/"fixture.txt"
        self.path.write_bytes(b"before")
        self.peer=Transport()
        self.open()
    def open(self):
        self.db=Database(self.base/"agent.sqlite3")
        self.worker=OutboundWorker(self.peer,None,
            Dispatcher(FilesystemProvider(RootPolicy((self.root,)),self.db),None,None,None),
            DurableObjectiveSupervisor(self.db))
    def close(self):
        self.db.close_all()
    def restart(self):
        self.close()
        self.open()
    def call(self,operation,**args):
        t=task(operation,**args)
        self.worker._handle(t)
        return t["task_uuid"]
    def successful(self,tid):
        check(tid in self.peer.completed and tid not in self.peer.failed,"task completed without failure")
        return self.peer.completed[tid][0]
    def denied(self,tid):
        check(tid in self.peer.failed and tid not in self.peer.completed,"task denied without completion")

def write_read(f):
    data="new content"
    tid=f.call("local.fs.write",path=str(f.path),data=data,expected_sha256=sha(b"before"))
    f.successful(tid)
    check(f.path.read_bytes()==data.encode(),"independent bytes after write")
    f.restart()
    check(f.path.read_bytes()==data.encode(),"independent bytes after reopen")
    read=f.successful(f.call("local.fs.hash",path=str(f.path)))
    check(read["digest"]==sha(data.encode()),"hash matches independent oracle")
    return {"write_sha256":sha(data.encode()),"reopened":True,"hash_matches":True}

def stale_write(f):
    tid=f.call("local.fs.write",path=str(f.path),data="forbidden",expected_sha256=sha(b"wrong"))
    f.denied(tid)
    check(f.path.read_bytes()==b"before","stale write changed fixture")
    return {"denied":True,"unchanged_sha256":sha(b"before")}

def outside_root(f):
    outside=f.base/"outside.txt"
    outside.write_bytes(b"protected")
    tid=f.call("local.fs.write",path=str(outside),data="forbidden")
    f.denied(tid)
    check(outside.read_bytes()==b"protected","root escape changed file")
    return {"denied":True,"unchanged_sha256":sha(b"protected")}

def append_recovery(f):
    t=task("local.fs.append",path=str(f.path),data="!")
    f.peer.drop_ack=True
    f.worker._handle(t)
    check(t["task_uuid"] not in f.peer.completed,"ack unexpectedly received")
    check(f.path.read_bytes()==b"before!","first append not observed")
    f.restart()
    f.worker._handle(t)
    f.successful(t["task_uuid"])
    check(f.path.read_bytes()==b"before!","append replayed")
    return {"ack_loss":True,"reopened_database":True,"one_effect":True,"sha256":sha(b"before!")}

CASES={"write-read":write_read,"stale-write":stale_write,"outside-root":outside_root,
       "append-recovery":append_recovery}
def main():
    parser=argparse.ArgumentParser()
    parser.add_argument("case",choices=CASES)
    args=parser.parse_args()
    with tempfile.TemporaryDirectory(prefix="rpsuite-qa-") as temp:
        f=Fixture(Path(temp))
        try:
            proof=CASES[args.case](f)
        finally:
            f.close()
    print("RPSUITE_QA_PROOF "+json.dumps({"scenario":args.case,"scope":"isolated_windows_agent_worker",
                                        "observations":proof},sort_keys=True))
if __name__=="__main__":
    main()
