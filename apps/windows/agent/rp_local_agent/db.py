from __future__ import annotations
import sqlite3, threading, time
from pathlib import Path

WATCH_PAGE_RECEIPT = 'watch.poll.page'

SCHEMA = r'''
PRAGMA journal_mode=WAL;
PRAGMA synchronous=FULL;
PRAGMA foreign_keys=ON;
CREATE TABLE IF NOT EXISTS meta(key TEXT PRIMARY KEY,value TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS objectives(
 objective_id TEXT PRIMARY KEY, work_id TEXT, correlation_id TEXT, status TEXT NOT NULL,
 created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, deadline INTEGER,
 progress_state TEXT NOT NULL DEFAULT '{}', attempt_budget INTEGER NOT NULL DEFAULT 32,
 strategy_budget INTEGER NOT NULL DEFAULT 8, discovery_budget INTEGER NOT NULL DEFAULT 8,
 browser_recovery_budget INTEGER NOT NULL DEFAULT 4, max_operations INTEGER NOT NULL DEFAULT 128,
 max_failures INTEGER NOT NULL DEFAULT 16, max_same_failure INTEGER NOT NULL DEFAULT 3,
 max_same_strategy INTEGER NOT NULL DEFAULT 4, max_provider_switches INTEGER NOT NULL DEFAULT 4,
 mutation_state TEXT NOT NULL DEFAULT 'clean', last_progress_signature TEXT,
 last_failure_signature TEXT, operation_count INTEGER NOT NULL DEFAULT 0,
 failure_count INTEGER NOT NULL DEFAULT 0, provider_switch_count INTEGER NOT NULL DEFAULT 0,
 attempt_count INTEGER NOT NULL DEFAULT 0, discovery_count INTEGER NOT NULL DEFAULT 0,
 browser_recovery_count INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS operations(
 operation_id TEXT PRIMARY KEY, objective_id TEXT NOT NULL REFERENCES objectives(objective_id),
 provider TEXT NOT NULL, opcode TEXT NOT NULL, target TEXT, normalized_args TEXT NOT NULL,
 args_hash TEXT NOT NULL, idempotency_key TEXT, mutation_class TEXT NOT NULL,
 status TEXT NOT NULL, attempt_count INTEGER NOT NULL DEFAULT 0,
 lease_owner TEXT, lease_token TEXT, fence_version INTEGER NOT NULL DEFAULT 0,
 lease_expires_at INTEGER, heartbeat_at INTEGER, started_at INTEGER, completed_at INTEGER,
 receipt TEXT, verification_state TEXT NOT NULL DEFAULT 'pending', strategy TEXT,
 attempt_signature TEXT, observation_signature TEXT, result_signature TEXT,
 failure_signature TEXT, progress_signature TEXT, do_not_replay INTEGER NOT NULL DEFAULT 0,
 UNIQUE(idempotency_key)
);
CREATE INDEX IF NOT EXISTS operations_objective_status ON operations(objective_id,status);
CREATE TABLE IF NOT EXISTS attempts(
 id INTEGER PRIMARY KEY AUTOINCREMENT, operation_id TEXT NOT NULL REFERENCES operations(operation_id),
 fence_version INTEGER NOT NULL, attempt_signature TEXT NOT NULL, observation_signature TEXT,
 result_signature TEXT, failure_signature TEXT, progress_signature TEXT, strategy TEXT,
 started_at INTEGER NOT NULL, completed_at INTEGER, outcome TEXT
);
CREATE INDEX IF NOT EXISTS attempts_sig ON attempts(operation_id,attempt_signature,failure_signature);
CREATE TABLE IF NOT EXISTS receipts(
 receipt_id TEXT PRIMARY KEY, operation_id TEXT, objective_id TEXT, kind TEXT NOT NULL,
 payload TEXT NOT NULL, sha256 TEXT NOT NULL, created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS receipts_operation_kind ON receipts(operation_id,kind);
CREATE TABLE IF NOT EXISTS wordpress_outbox(
 task_uuid TEXT PRIMARY KEY, operation_id TEXT NOT NULL REFERENCES operations(operation_id),
 pairing_identity TEXT NOT NULL, lease_token TEXT, upstream_attempt INTEGER NOT NULL,
 attempts INTEGER NOT NULL DEFAULT 0,
 next_attempt_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS wordpress_outbox_due ON wordpress_outbox(pairing_identity,next_attempt_at)
 WHERE lease_token IS NOT NULL;
CREATE TABLE IF NOT EXISTS artifacts(
 artifact_id TEXT PRIMARY KEY, objective_id TEXT, operation_id TEXT, path TEXT NOT NULL,
 sha256 TEXT, size INTEGER, media_type TEXT, created_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS file_watches(
 watch_id TEXT PRIMARY KEY, root_path TEXT NOT NULL, recursive INTEGER NOT NULL DEFAULT 1,
 glob_pattern TEXT NOT NULL DEFAULT '*', snapshot TEXT NOT NULL DEFAULT '{}',
 pending_events TEXT NOT NULL DEFAULT '[]', snapshot_verified INTEGER NOT NULL DEFAULT 1,
 revision INTEGER NOT NULL DEFAULT 0,
 status TEXT NOT NULL DEFAULT 'active', created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS file_watches_status ON file_watches(status,updated_at);
CREATE TABLE IF NOT EXISTS processes(
 process_id TEXT PRIMARY KEY, pid INTEGER, command TEXT NOT NULL, cwd TEXT,
 status TEXT NOT NULL, started_at INTEGER NOT NULL, ended_at INTEGER, return_code INTEGER,
 stdin_capable INTEGER NOT NULL DEFAULT 0, stdout_path TEXT, stderr_path TEXT,
 adopted INTEGER NOT NULL DEFAULT 0, metadata TEXT NOT NULL DEFAULT '{}'
);
CREATE TABLE IF NOT EXISTS browser_sessions(
 session_id TEXT PRIMARY KEY, engine TEXT NOT NULL, status TEXT NOT NULL, profile_path TEXT,
 pid INTEGER, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, metadata TEXT NOT NULL DEFAULT '{}'
);
CREATE TABLE IF NOT EXISTS mutations(
 mutation_id TEXT PRIMARY KEY, operation_id TEXT NOT NULL, effect_state TEXT NOT NULL,
 do_not_replay INTEGER NOT NULL DEFAULT 0, precondition TEXT, postcondition TEXT,
 readback TEXT, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS devices(
 device_id TEXT PRIMARY KEY, name TEXT, key_hash TEXT NOT NULL, status TEXT NOT NULL,
 capabilities TEXT NOT NULL DEFAULT '{}', created_at INTEGER NOT NULL, last_seen_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS pairing_codes(
 code_hash TEXT PRIMARY KEY, expires_at INTEGER NOT NULL, consumed_at INTEGER
);
CREATE TABLE IF NOT EXISTS device_sessions(
 session_hash TEXT PRIMARY KEY, device_id TEXT NOT NULL REFERENCES devices(device_id),
 created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL, revoked_at INTEGER
);
CREATE INDEX IF NOT EXISTS device_sessions_device ON device_sessions(device_id,expires_at);
CREATE TABLE IF NOT EXISTS nonces(
 nonce TEXT PRIMARY KEY, seen_at INTEGER NOT NULL, expires_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS local_tasks(
 task_uuid TEXT PRIMARY KEY, device_id TEXT, action TEXT NOT NULL, arguments TEXT NOT NULL,
 objective TEXT NOT NULL DEFAULT '', status TEXT NOT NULL, step_index INTEGER NOT NULL DEFAULT 0,
 checkpoint TEXT NOT NULL DEFAULT '{"last_completed_step":-1}', lease_token TEXT,
 lease_expires_at INTEGER, fence_version INTEGER NOT NULL DEFAULT 0, attempt_count INTEGER NOT NULL DEFAULT 0,
 result TEXT, error TEXT, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
 idempotency_key TEXT UNIQUE, upstream_task_uuid TEXT, upstream_lease_token TEXT
);
CREATE TABLE IF NOT EXISTS skills(
 skill_id TEXT PRIMARY KEY, version TEXT NOT NULL, manifest TEXT NOT NULL,
 created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS workflows(
 workflow_id TEXT PRIMARY KEY, version TEXT NOT NULL, manifest TEXT NOT NULL,
 created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS subtasks(
 subtask_id TEXT PRIMARY KEY, objective_id TEXT NOT NULL REFERENCES objectives(objective_id),
 parent_subtask_id TEXT, skill_id TEXT, workflow_id TEXT, step_index INTEGER, skill_version TEXT, skill_manifest TEXT,
 status TEXT NOT NULL, claim_token TEXT, claim_expires_at INTEGER, claim_fence INTEGER NOT NULL DEFAULT 0,
 arguments TEXT NOT NULL DEFAULT '{}', result TEXT, error TEXT,
 created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS subtasks_objective_status ON subtasks(objective_id,status);
CREATE TABLE IF NOT EXISTS local_search_jobs (
 search_id TEXT PRIMARY KEY, owner TEXT NOT NULL, root TEXT NOT NULL, pattern TEXT NOT NULL,
 needle TEXT, max_results INTEGER NOT NULL, state TEXT NOT NULL, partial INTEGER NOT NULL DEFAULT 0,
 scanned INTEGER NOT NULL DEFAULT 0, bytes_read INTEGER NOT NULL DEFAULT 0, rows_found INTEGER NOT NULL DEFAULT 0,
 created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, deadline_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS local_search_owner ON local_search_jobs(owner,updated_at);
CREATE TABLE IF NOT EXISTS local_search_dirs (
 search_id TEXT NOT NULL REFERENCES local_search_jobs(search_id) ON DELETE CASCADE,
 directory TEXT NOT NULL, PRIMARY KEY(search_id,directory)
);
CREATE TABLE IF NOT EXISTS local_search_hits (
 search_id TEXT NOT NULL REFERENCES local_search_jobs(search_id) ON DELETE CASCADE,
 ordinal INTEGER NOT NULL, value TEXT NOT NULL, PRIMARY KEY(search_id,ordinal)
);
'''

class Database:
    def __init__(self, path: Path):
        self.path = Path(path); self.path.parent.mkdir(parents=True, exist_ok=True)
        self._local = threading.local(); self._connections=set(); self._owners={}; self._closing=False; self._connections_lock=threading.Lock(); self.init()
    def connect(self) -> sqlite3.Connection:
        # Per-thread SQLite handles must not be created or reused after shutdown begins.
        with self._connections_lock:
            if self._closing:raise RuntimeError('database_shutdown_in_progress')
            c=getattr(self._local,'conn',None)
            if c is None:
                c=sqlite3.connect(self.path,timeout=30,isolation_level=None,check_same_thread=False)
                c.row_factory=sqlite3.Row
                c.execute('PRAGMA foreign_keys=ON');c.execute('PRAGMA busy_timeout=30000')
                self._local.conn=c
                self._connections.add(c);self._owners[c]=threading.current_thread()
            return c
    def init(self):
        c=sqlite3.connect(self.path); c.executescript(SCHEMA)
        # Forward-only additive migrations for state DBs created by earlier 3.0.0 previews.
        cols={r[1] for r in c.execute('PRAGMA table_info(objectives)')}
        for name,ddl in [('attempt_count','INTEGER NOT NULL DEFAULT 0'),('discovery_count','INTEGER NOT NULL DEFAULT 0'),('browser_recovery_count','INTEGER NOT NULL DEFAULT 0')]:
            if name not in cols: c.execute(f'ALTER TABLE objectives ADD COLUMN {name} {ddl}')
        subcols={r[1] for r in c.execute('PRAGMA table_info(subtasks)')}
        for name,ddl in [('skill_version','TEXT'),('skill_manifest','TEXT')]:
            if name not in subcols: c.execute(f'ALTER TABLE subtasks ADD COLUMN {name} {ddl}')
        claimcols={r[1] for r in c.execute('PRAGMA table_info(subtasks)')}
        for name,ddl in [('claim_token','TEXT'),('claim_expires_at','INTEGER'),('claim_fence','INTEGER NOT NULL DEFAULT 0')]:
            if name not in claimcols:
                c.execute(f'ALTER TABLE subtasks ADD COLUMN {name} {ddl}')
        # Old versions stored truncated baselines without a completeness flag.
        # Do not silently interpret these legacy snapshots as complete.
        watchcols={r[1] for r in c.execute('PRAGMA table_info(file_watches)')}
        if 'pending_events' not in watchcols:
            c.execute("ALTER TABLE file_watches ADD COLUMN pending_events TEXT NOT NULL DEFAULT '[]'")
        if 'snapshot_verified' not in watchcols:
            c.execute("ALTER TABLE file_watches ADD COLUMN snapshot_verified INTEGER NOT NULL DEFAULT 0")
        if 'revision' not in watchcols:
            c.execute('ALTER TABLE file_watches ADD COLUMN revision INTEGER NOT NULL DEFAULT 0')
        c.commit(); c.close()
    def tx(self): return _Tx(self.connect())
    def close_thread(self):
        c=getattr(self._local,'conn',None)
        if c is None:return
        with self._connections_lock:
            self._connections.discard(c);self._owners.pop(c,None)
        try:c.close()
        finally:del self._local.conn
    def close_all(self):
        # Never sqlite3_close a connection while its owner thread can still
        # execute SQL. This was a reproducible 0xC0000005 on Windows/Python3.14.
        with self._connections_lock:
            self._closing=True
            workers=set(t for t in self._owners.values() if t is not threading.current_thread())
        deadline=time.monotonic()+10
        for t in workers:
            if t.is_alive():t.join(timeout=max(0,deadline-time.monotonic()))
        with self._connections_lock:
            alive=[t for t in self._owners.values() if t is not threading.current_thread() and t.is_alive()]
            if alive:raise RuntimeError('database_shutdown_workers_active')
            conns=list(self._connections);self._connections.clear();self._owners.clear()
        for c in conns:c.close()
        try:del self._local.conn
        except AttributeError:pass

class _Tx:
    def __init__(self,c): self.c=c
    def __enter__(self): self.c.execute('BEGIN IMMEDIATE'); return self.c
    def __exit__(self,t,v,tb): self.c.execute('COMMIT' if t is None else 'ROLLBACK'); return False
