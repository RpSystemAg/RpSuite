from __future__ import annotations

import fnmatch
import hashlib
import json
import os
from pathlib import Path
import re
from threading import Event, Thread
from uuid import uuid4

from .path_policy import PathPolicyError
from .util import utc_ts


class SearchSessions:
    def __init__(self, db, policy):
        self.db = db
        self.policy = policy
        self.wake = Event()
        self.stop = Event()
        self.thread = Thread(target=self._run, name='rp-local-search', daemon=True)

    def start_worker(self):
        self.thread.start()

    def shutdown(self):
        self.stop.set()
        self.wake.set()
        if self.thread.is_alive():
            self.thread.join(3)

    def call(self, action, args):
        owner = args.get('_prstudio_owner_hash')
        if not isinstance(owner, str) or not re.fullmatch(r'[0-9a-f]{64}', owner):
            raise ValueError('search_owner_required')
        now = utc_ts()
        if action == 'start':
            return self._start(owner, args, now)
        if action == 'list':
            rows = self.db.connect().execute('SELECT * FROM local_search_jobs WHERE owner=? AND updated_at>=? ORDER BY updated_at DESC LIMIT 16', (owner, now-3600))
            return {'searches': [self._view(row) for row in rows]}
        search_id = args.get('search_id')
        if not isinstance(search_id, str) or not re.fullmatch(r'[0-9a-f]{40}', search_id):
            raise ValueError('search_not_found')
        with self.db.tx() as conn:
            row = conn.execute('SELECT * FROM local_search_jobs WHERE search_id=? AND owner=? AND updated_at>=?', (search_id, owner, now-3600)).fetchone()
            if row is None:
                raise ValueError('search_not_found')
            if action == 'cancel' and row['state'] in ('queued', 'running'):
                conn.execute("UPDATE local_search_jobs SET state='cancelled',partial=1,updated_at=? WHERE search_id=?", (now, search_id))
                conn.execute('DELETE FROM local_search_dirs WHERE search_id=?', (search_id,))
                row = conn.execute('SELECT * FROM local_search_jobs WHERE search_id=?', (search_id,)).fetchone()
            view = self._view(row)
            if action != 'results':
                return {'search': view}
            offset = args.get('offset', 0)
            limit = args.get('limit', 32)
            if type(offset) is not int or not 0 <= offset <= row['rows_found'] or type(limit) is not int or not 1 <= limit <= 48:
                raise ValueError('search_page_invalid')
            hits = conn.execute('SELECT value FROM local_search_hits WHERE search_id=? AND ordinal>=? ORDER BY ordinal LIMIT ?', (search_id, offset, limit))
            results = []
            budget = 40000
            for hit in hits:
                value = hit['value']
                size = len(value.encode('utf-8')) + 1
                if size > budget:
                    break
                results.append(json.loads(value))
                budget -= size
            next_offset = offset + len(results)
            available = view['state'] in ('queued', 'running') or next_offset < row['rows_found']
            return {'search': view, 'results': results, 'next_offset': next_offset if available else None}

    def _start(self, owner, args, now):
        path = args.get('path')
        if not isinstance(path, str) or not path.strip():
            raise ValueError('search_directory_required')
        root = self.policy.resolve(path)
        if not root.is_dir():
            raise ValueError('search_directory_required')
        pattern = args.get('glob', '*')
        needle = args.get('content')
        limit = args.get('max_results', 500)
        if (not isinstance(pattern, str) or not 1 <= len(pattern) <= 200 or
                (needle is not None and (not isinstance(needle, str) or not 1 <= len(needle) <= 500)) or
                type(limit) is not int or not 1 <= limit <= 2000):
            raise ValueError('search_parameters_invalid')
        request_id = args.get('_prstudio_search_task') or uuid4().hex
        search_id = hashlib.sha256(f'{owner}:{request_id}'.encode()).hexdigest()[:40]
        with self.db.tx() as conn:
            conn.execute('DELETE FROM local_search_jobs WHERE updated_at<?', (now-3600,))
            found = conn.execute('SELECT * FROM local_search_jobs WHERE search_id=? AND owner=?', (search_id, owner)).fetchone()
            if found is not None:
                return {'search': self._view(found)}
            active = conn.execute("SELECT count(*) FROM local_search_jobs WHERE state IN ('queued','running')").fetchone()[0]
            total = conn.execute('SELECT count(*) FROM local_search_jobs').fetchone()[0]
            if active >= 8 or total >= 64:
                raise ValueError('search_capacity_reached')
            conn.execute("INSERT INTO local_search_jobs(search_id,owner,root,pattern,needle,max_results,state,created_at,updated_at,deadline_at) VALUES (?,?,?,?,?,?,'queued',?,?,?)",
                         (search_id, owner, str(root), pattern, needle, limit, now, now, now+180))
            conn.execute('INSERT INTO local_search_dirs VALUES (?,?)', (search_id, str(root)))
            found = conn.execute('SELECT * FROM local_search_jobs WHERE search_id=?', (search_id,)).fetchone()
        self.wake.set()
        return {'search': self._view(found)}

    @staticmethod
    def _view(row):
        return {'id': row['search_id'], 'state': row['state'], 'partial': bool(row['partial']),
                'files_scanned': row['scanned'], 'matches': row['rows_found'], 'poll_after_ms': 250}

    def _run(self):
        next_prune = 0
        try:
            while not self.stop.is_set():
                with self.db.tx() as conn:
                    now = utc_ts()
                    if now >= next_prune:
                        conn.execute('DELETE FROM local_search_jobs WHERE updated_at<?', (now-3600,))
                        next_prune = now + 60
                    conn.execute("UPDATE local_search_jobs SET state='expired',partial=1,updated_at=? WHERE state IN ('queued','running') AND deadline_at<=?", (now, now))
                    conn.execute("DELETE FROM local_search_dirs WHERE search_id IN (SELECT search_id FROM local_search_jobs WHERE state='expired')")
                    pending = conn.execute("SELECT j.*,d.directory FROM local_search_jobs j JOIN local_search_dirs d USING(search_id) WHERE state IN ('queued','running') ORDER BY j.updated_at,j.created_at,d.directory LIMIT 1").fetchone()
                    if pending is not None:
                        conn.execute("UPDATE local_search_jobs SET state='running' WHERE search_id=?", (pending['search_id'],))
                if pending is None:
                    self.wake.wait(.5)
                    self.wake.clear()
                    continue
                self._scan_directory(pending)
        finally:
            self.db.close_thread()

    def _scan_directory(self, job):
        directories = []
        results = []
        scanned = 0
        bytes_read = 0
        partial = False
        root = Path(job['root'])
        remaining = job['max_results'] - job['rows_found']
        try:
            directory = self.policy.resolve(job['directory'])
            with os.scandir(directory) as entries:
                for number, entry in enumerate(entries):
                    if self.stop.is_set():
                        return
                    if number % 64 == 0:
                        state = self.db.connect().execute('SELECT state FROM local_search_jobs WHERE search_id=?', (job['search_id'],)).fetchone()
                        if not state or state['state'] != 'running':
                            return
                    if utc_ts() >= job['deadline_at'] or number >= 10000 or scanned + job['scanned'] >= 40000:
                        partial = True
                        break
                    try:
                        item = self.policy.resolve(entry.path)
                        if not item.is_relative_to(root):
                            partial = True
                            continue
                        if entry.is_dir(follow_symlinks=False):
                            directories.append(str(item))
                            continue
                        if not entry.is_file(follow_symlinks=False):
                            continue
                        scanned += 1
                        if not fnmatch.fnmatch(entry.name, job['pattern']):
                            continue
                        relative = str(item.relative_to(root))
                        if len(relative) > 700:
                            partial = True
                            continue
                        hit = {'relative': relative}
                        if job['needle'] is not None:
                            if bytes_read + job['bytes_read'] >= 64*1024*1024:
                                partial = True
                                break
                            with item.open('rb') as stream:
                                text = stream.read(262145)
                            bytes_read += len(text)
                            if len(text) > 262144:
                                partial = True
                                continue
                            decoded = text.decode('utf-8', errors='replace')
                            position = decoded.find(job['needle'])
                            if position < 0:
                                continue
                            hit['match'] = {'start': position, 'text': decoded[position:position+200]}
                        if len(results) == remaining:
                            partial = True
                            break
                        results.append(hit)
                    except (OSError, PathPolicyError):
                        partial = True
        except (OSError, PathPolicyError):
            partial = True
        with self.db.tx() as conn:
            latest = conn.execute('SELECT * FROM local_search_jobs WHERE search_id=?', (job['search_id'],)).fetchone()
            if latest is None or latest['state'] != 'running' or latest['rows_found'] != job['rows_found']:
                return
            removed = conn.execute('DELETE FROM local_search_dirs WHERE search_id=? AND directory=?', (job['search_id'], job['directory'])).rowcount
            if not removed:
                return
            count = latest['rows_found']
            conn.executemany('INSERT INTO local_search_hits VALUES (?,?,?)',
                             ((job['search_id'], count+i, json.dumps(hit, ensure_ascii=False)) for i, hit in enumerate(results)))
            count += len(results)
            if count < latest['max_results'] or not partial:
                conn.executemany('INSERT OR IGNORE INTO local_search_dirs VALUES (?,?)', ((job['search_id'], path) for path in directories))
            queued = conn.execute('SELECT count(*) FROM local_search_dirs WHERE search_id=?', (job['search_id'],)).fetchone()[0]
            if queued and (count >= latest['max_results'] or queued > 10000 or scanned + latest['scanned'] >= 40000
                           or bytes_read + latest['bytes_read'] >= 64*1024*1024 or utc_ts() >= latest['deadline_at']):
                conn.execute('DELETE FROM local_search_dirs WHERE search_id=?', (job['search_id'],))
                queued = 0
                partial = True
            state = 'running' if queued else 'completed'
            conn.execute('UPDATE local_search_jobs SET state=?,partial=?,scanned=scanned+?,bytes_read=bytes_read+?,rows_found=?,updated_at=? WHERE search_id=?',
                         (state, int(bool(latest['partial']) or partial), scanned, bytes_read, count, utc_ts(), job['search_id']))
