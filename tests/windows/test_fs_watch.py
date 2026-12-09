from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import sqlite3
import tempfile
import unittest
from threading import Event
from unittest.mock import patch

from rp_local_agent.db import Database
from rp_local_agent.fs_provider import FilesystemProvider
from rp_local_agent.path_policy import RootPolicy
from rp_local_agent.supervisor import DurableObjectiveSupervisor


class FileWatchTests(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        self.files = self.root / 'files'
        self.files.mkdir()
        self.database_path = self.root / 'state.sqlite3'
        self.reopen()

    def reopen(self):
        self.db = Database(self.database_path)
        self.addCleanup(self.db.close_all)
        self.fs = FilesystemProvider(RootPolicy((self.root,)), self.db)

    def test_pending_pages_survive_restart_and_concurrent_polls(self):
        watch = self.fs.watch_start(self.files)['watch_id']
        for name in ('a.txt', 'b.txt', 'c.txt', 'd.txt'):
            (self.files / name).write_text(name, encoding='utf-8')
        first = self.fs.watch_poll(watch, max_events=1)
        self.assertTrue(first['truncated'])
        self.db.close_all()
        self.reopen()
        (self.files / 'b.txt').unlink()

        def poll(_):
            try:
                return self.fs.watch_poll(watch, max_events=1)
            finally:
                self.db.close_thread()

        with ThreadPoolExecutor(max_workers=3) as pool:
            pages = list(pool.map(poll, range(3)))
        created = [item['path'] for page in [first, *pages]
                   for item in page['events'] if item['kind'] == 'created']
        self.assertCountEqual(created, ['a.txt', 'b.txt', 'c.txt', 'd.txt'])

        later = self.fs.watch_poll(watch)
        if not any(item['kind'] == 'deleted' for item in later['events']):
            later = self.fs.watch_poll(watch)
        self.assertIn(('deleted', 'b.txt'), [(item['kind'], item['path']) for item in later['events']])
        self.assertEqual(self.fs.watch_poll(watch)['events'], [])
        self.assertTrue(self.fs.watch_stop(watch)['stopped'])
        self.assertFalse(self.fs.watch_poll(watch)['ok'])

    def test_wordpress_page_is_bounded_before_dequeue(self):
        watch = self.fs.watch_start(self.files)['watch_id']
        for index in range(520):
            (self.files / f'entry-{index:04d}.txt').touch()
        first = self.fs.watch_poll(watch, max_events=520, wordpress_page=True)
        self.assertLessEqual(len(first['events']), 128)
        self.assertTrue(first['truncated'])
        delivered = list(first['events'])
        page = first
        while page['truncated']:
            page = self.fs.watch_poll(watch, max_events=520, wordpress_page=True)
            self.assertTrue(page['events'])
            delivered.extend(page['events'])
        expected = [f'entry-{index:04d}.txt' for index in range(520)]
        self.assertCountEqual([event['path'] for event in delivered if event['kind'] == 'created'], expected)

    def test_dequeued_page_replays_after_database_reopen_before_completion(self):
        watch = self.fs.watch_start(self.files)['watch_id']
        for name in ('first.txt', 'second.txt'):
            (self.files / name).touch()
        sup = DurableObjectiveSupervisor(self.db)
        sup.create_objective('watch-fixture')
        op = sup.plan_operation('watch-fixture', 'local', 'local.fs.watch.poll', watch,
                                {'watch_id': watch}, 'read_only', 'watch-fixture-page')
        op_id = op['operation_id']
        lease = sup.claim(op_id, 'fixture-worker', 60)
        token, fence = lease['lease_token'], lease['fence_version']
        sup.mark_running(op_id, token, fence)
        first = self.fs.watch_poll(watch, max_events=1, receipt_lease=(op_id, token, fence))
        self.assertTrue(first['truncated'])
        self.db.close_all()
        self.reopen()
        sup = DurableObjectiveSupervisor(self.db)
        replay = self.fs.watch_poll(watch, max_events=1, receipt_lease=(op_id, token, fence))
        self.assertEqual(replay, first)
        sup.complete(op_id, token, fence, replay, verified=True)
        self.assertIsNone(sup.latest_receipt(op_id, 'watch.poll.page'))
        later = self.fs.watch_poll(watch)
        self.assertNotEqual(later['events'][0]['path'], first['events'][0]['path'])

    def test_reclaimed_watch_operation_replays_exact_page_and_fences_old_worker(self):
        watch = self.fs.watch_start(self.files)['watch_id']
        before_dir = self.files.stat().st_mtime_ns
        for name in ('first.txt', 'second.txt'):
            (self.files / name).write_text(name, encoding='utf-8')
        after_dir = self.files.stat().st_mtime_ns
        sup = DurableObjectiveSupervisor(self.db)
        sup.create_objective('watch-reclaim-fixture')
        op = sup.plan_operation('watch-reclaim-fixture', 'local', 'local.fs.watch.poll', watch,
                                {'watch_id': watch, 'max_events': 1}, 'read_only', 'watch-reclaim')
        op_id = op['operation_id']
        first_lease = sup.claim(op_id, 'first-worker', 60)
        old = (op_id, first_lease['lease_token'], first_lease['fence_version'])
        sup.mark_running(*old)
        first = self.fs.watch_poll(watch, max_events=1, receipt_lease=old, wordpress_page=True)
        self.assertTrue(first['truncated'])
        # Force only the disposable fixture's lease expiration, then reopen SQLite.
        self.db.connect().execute('UPDATE operations SET lease_expires_at=0 WHERE operation_id=?', (op_id,))
        self.db.close_all()
        self.reopen()
        sup = DurableObjectiveSupervisor(self.db)
        new_lease = sup.claim(op_id, 'replacement-worker', 60)
        new = (op_id, new_lease['lease_token'], new_lease['fence_version'])
        sup.mark_running(*new)
        self.assertGreater(new[2], old[2])
        with self.assertRaisesRegex(RuntimeError, 'watch_poll_operation_lease_lost'):
            self.fs.watch_poll(watch, max_events=1, receipt_lease=old, wordpress_page=True)
        replay = self.fs.watch_poll(watch, max_events=1, receipt_lease=new, wordpress_page=True)
        self.assertEqual(replay, first)
        sup.complete(*new, replay, verified=True)
        self.assertIsNone(sup.latest_receipt(op_id, 'watch.poll.page'))
        delivered = list(first['events'])
        for _ in range(3):
            later = self.fs.watch_poll(watch, max_events=1)
            delivered.extend(later['events'])
            if not later['truncated']:
                break
        expected = [('created', 'first.txt'), ('created', 'second.txt')]
        if before_dir != after_dir:
            expected.append(('modified', '.'))
        self.assertCountEqual([(event['kind'], event['path']) for event in delivered], expected)
        for event in delivered:
            if event['path'] == '.':
                self.assertEqual(event['before']['mtime_ns'], before_dir)
                self.assertEqual(event['after']['mtime_ns'], after_dir)
        self.assertEqual(self.fs.watch_poll(watch)['events'], [])

    def test_scanning_does_not_block_an_unrelated_database_write(self):
        watch = self.fs.watch_start(self.files)['watch_id']
        entered = Event()
        release = Event()
        snapshot = self.fs._watch_snapshot

        def slow_scan(*args, **kwargs):
            entered.set()
            if not release.wait(5):
                raise TimeoutError('Watch scan fixture was not released')
            return snapshot(*args, **kwargs)

        def in_thread(operation):
            try:
                return operation()
            finally:
                self.db.close_thread()

        with patch.object(self.fs, '_watch_snapshot', side_effect=slow_scan), ThreadPoolExecutor(max_workers=2) as pool:
            pending = pool.submit(in_thread, lambda: self.fs.watch_poll(watch))
            try:
                self.assertTrue(entered.wait(5))
                other_write = pool.submit(in_thread, lambda: self.db.connect().execute('PRAGMA user_version=1'))
                other_write.result(timeout=2)
            finally:
                release.set()
            self.assertTrue(pending.result(timeout=5)['ok'])

    def test_deleted_watch_root_emits_removal_and_can_reappear(self):
        file = self.files / 'watched.txt'
        file.write_text('original', encoding='utf-8')
        watch = self.fs.watch_start(file)['watch_id']
        file.unlink()
        deleted = self.fs.watch_poll(watch)['events']
        self.assertEqual([(item['kind'], item['path']) for item in deleted], [('deleted', '.')])
        self.assertEqual(self.fs.watch_poll(watch)['events'], [])
        file.write_text('replacement', encoding='utf-8')
        created = self.fs.watch_poll(watch)['events']
        self.assertEqual([(item['kind'], item['path']) for item in created], [('created', '.')])

    def test_incomplete_poll_keeps_baseline_for_next_complete_scan(self):
        for name in ('a.txt', 'b.txt', 'c.txt'):
            (self.files / name).write_text(name, encoding='utf-8')
        watch = self.fs.watch_start(self.files)['watch_id']
        (self.files / 'c.txt').unlink()
        with self.assertRaisesRegex(ValueError, 'watch_scan_incomplete'):
            self.fs.watch_poll(watch, max_entries=1)
        events = self.fs.watch_poll(watch)['events']
        self.assertEqual([item['path'] for item in events if item['kind'] == 'deleted'], ['c.txt'])

    def test_incomplete_initial_scan_leaves_no_watch(self):
        (self.files / 'a.txt').write_text('a', encoding='utf-8')
        with self.assertRaisesRegex(ValueError, 'watch_baseline_incomplete'):
            self.fs.watch_start(self.files, max_entries=1)
        self.assertEqual(self.fs.watch_list(), [])

    def test_legacy_baseline_is_kept_until_watch_is_explicitly_recreated(self):
        legacy = self.root / 'legacy.sqlite3'
        with sqlite3.connect(legacy) as conn:
            conn.execute("""
                CREATE TABLE file_watches (
                    watch_id TEXT PRIMARY KEY, root_path TEXT NOT NULL,
                    recursive INTEGER NOT NULL DEFAULT 1, glob_pattern TEXT NOT NULL DEFAULT '*',
                    snapshot TEXT NOT NULL DEFAULT '{}', status TEXT NOT NULL DEFAULT 'active',
                    created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL
                )
            """)
            conn.execute('INSERT INTO file_watches VALUES (?, ?, 1, ?, ?, ?, 1, 1)',
                         ('legacy', str(self.files), '*', '{}', 'active'))
        conn.close()
        db = Database(legacy)
        self.addCleanup(db.close_all)
        fs = FilesystemProvider(RootPolicy((self.root,)), db)
        with self.assertRaisesRegex(ValueError, 'legacy_baseline'):
            fs.watch_poll('legacy')
        self.assertFalse(fs.watch_list()[0]['snapshot_verified'])
        self.assertEqual(db.connect().execute('SELECT snapshot FROM file_watches').fetchone()[0], '{}')
        self.assertTrue(fs.watch_stop('legacy')['stopped'])
        self.assertTrue(fs.watch_start(self.files)['ok'])
