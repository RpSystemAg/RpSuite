"""Generated stateful checks of the real Local worker, with independent bytes oracle."""
import hashlib
from pathlib import Path
import tempfile
import unittest
from hypothesis import settings, strategies as st
from hypothesis.stateful import RuleBasedStateMachine, invariant, rule
from test_reliability_scenarios import Fixture, task

def digest(value):
    return hashlib.sha256(value).hexdigest()

text = st.text(alphabet=st.characters(blacklist_categories=("Cs","Cc")),min_size=1,max_size=24)

class WorkerState(RuleBasedStateMachine):
    def __init__(self):
        super().__init__()
        self.temp=tempfile.TemporaryDirectory(prefix="rpsuite-qa-stateful-")
        self.fixture=Fixture(Path(self.temp.name))
        self.model=b"before"
    @rule(value=text)
    def write(self,value):
        f=self.fixture
        f.successful(f.call("local.fs.write",path=str(f.path),data=value,expected_sha256=digest(self.model)))
        self.model=value.encode()
    @rule(value=text)
    def stale(self,value):
        f=self.fixture
        wrong="0"*64 if digest(self.model)!="0"*64 else "1"*64
        f.denied(f.call("local.fs.write",path=str(f.path),data=value,expected_sha256=wrong))
    @rule(value=text)
    def append_and_replay(self,value):
        f=self.fixture
        t=task("local.fs.append",path=str(f.path),data=value)
        f.peer.drop_ack=True
        f.worker._handle(t)
        assert t["task_uuid"] not in f.peer.completed
        self.model+=value.encode()
        assert f.path.read_bytes()==self.model
        f.restart()
        f.worker._handle(t)
        f.successful(t["task_uuid"])
        assert f.path.read_bytes()==self.model
    @rule()
    def restart(self):
        self.fixture.restart()
    @rule(value=text)
    def reject_outside_root(self,value):
        f=self.fixture
        outside=f.base/"outside.txt"
        outside.write_bytes(b"protected")
        f.denied(f.call("local.fs.write",path=str(outside),data=value))
        assert outside.read_bytes()==b"protected"
    @invariant()
    def bytes_and_hash(self):
        f=self.fixture
        assert f.path.read_bytes()==self.model
        result=f.successful(f.call("local.fs.hash",path=str(f.path)))
        assert result["digest"]==digest(self.model)
    def teardown(self):
        self.fixture.close()
        self.temp.cleanup()

TestWorkerState=WorkerState.TestCase
TestWorkerState.settings=settings(max_examples=40,stateful_step_count=12,deadline=None,derandomize=True,database=None)
if __name__=="__main__":
    unittest.main(verbosity=2)
