from __future__ import annotations
import threading
import math
from .util import utc_ts

class LostLeaseError(RuntimeError):
    pass

class LeaseHeartbeat:
    # One per-thread SQLite connection, never share the executing thread's handle.
    def __init__(self, db, kind, operation_id=None, subtask_id=None, lease_token=None,
                 fence_version=None, interval_seconds=10, lease_seconds=60):
        if kind not in ('operation','subtask'):raise ValueError('unknown_lease_kind')
        self.db=db;self.kind=kind
        self.operation_id=operation_id;self.subtask_id=subtask_id
        self.lease_token=lease_token;self.fence_version=fence_version
        self.interval_seconds=float(interval_seconds);self.lease_seconds=int(lease_seconds)
        if not math.isfinite(self.interval_seconds) or not 0 < self.interval_seconds < self.lease_seconds or self.lease_seconds<2:raise ValueError('invalid_lease_intervals')
        self.stopping=threading.Event()
        self.failure=None;self._thread=None
    def start(self):
        if self._thread is not None:raise RuntimeError('heartbeat_already_started')
        self._thread=threading.Thread(target=self._loop,name='RpSuite-'+self.kind+'-heartbeat',daemon=True)
        self._thread.start()
        return self
    def _loop(self):
        try:
            from .supervisor import DurableObjectiveSupervisor
            while not self.stopping.wait(self.interval_seconds):
                if self.kind=='operation':
                    # No constructor: constructor runs orphan recovery, which would be
                    # incorrect as an incidental effect of sending a heartbeat.
                    sup=object.__new__(DurableObjectiveSupervisor)
                    sup.db=self.db
                    sup.heartbeat(self.operation_id,self.lease_token,self.fence_version,self.lease_seconds)
                else:
                    now=utc_ts()
                    with self.db.tx() as c:
                        cur=c.execute('UPDATE subtasks SET claim_expires_at=?,updated_at=? WHERE subtask_id=? AND claim_token=? AND claim_fence=? AND status IN (\'running\',\'recovering\') AND claim_expires_at>?',
                                      (now+self.lease_seconds,now,self.subtask_id,self.lease_token,self.fence_version,now))
                        if cur.rowcount!=1:raise LostLeaseError('subtask_lease_lost')
        except Exception as exc:
            if not self.stopping.is_set():self.failure=exc
        finally:
            if self.db is not None:
                self.db.close_thread()
    def check(self):
        if self.failure:raise LostLeaseError('lease_heartbeat_lost:'+str(self.failure))
    def stop(self):
        self.stopping.set()
        if self._thread:
            self._thread.join(timeout=max(2.0,self.interval_seconds*2))
            if self._thread.is_alive():raise LostLeaseError('heartbeat_thread_failed_to_stop')
        self.check()
