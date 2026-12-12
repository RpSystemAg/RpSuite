import hashlib
from pathlib import Path
import tempfile
import threading
import time
import unittest

from rp_local_agent.db import Database
from rp_local_agent.dispatcher import Dispatcher
from rp_local_agent.fs_provider import FilesystemProvider
from rp_local_agent.path_policy import RootPolicy
from rp_local_agent.registry_provider import SkillWorkflowRegistry
from rp_local_agent.search_sessions import SearchSessions
from rp_local_agent.supervisor import DurableObjectiveSupervisor
from rp_local_agent.worker import OutboundWorker
from rp_local_agent.workflow_executor import WorkflowExecutor


class WordPressPeer:
    def __init__(self):
        self.completions = []
        self.failures = []
        self.second_heartbeat = threading.Event()
        self.heartbeat_rejected = threading.Event()
        self.heartbeat_leases = []
        self.lose_completion = False
        self.lose_heartbeat = False
        self.site = "https://example.invalid"
        self.completion_attempts = 0

    def creds(self):
        return {"site_url": self.site, "device_id": "worker-device"}

    def running(self, task_id, lease, *, expected_pairing=None):
        pass

    def task_heartbeat(self, task_id, lease, *, expected_pairing=None):
        self.heartbeat_leases.append(lease)
        if len(self.heartbeat_leases) == 2:
            self.second_heartbeat.set()
        if self.lose_heartbeat:
            self.heartbeat_rejected.set()
            return {"ok": False}
        return {"ok": True}

    def complete(self, task_id, lease, result, receipt=None, *, expected_pairing=None):
        self.completion_attempts += 1
        if self.lose_completion:
            raise ConnectionError("acknowledgement_lost")
        self.completions.append((task_id, lease, result, receipt))

    def fail(self, task_id, lease, error, *, expected_pairing=None):
        self.failures.append((task_id, lease, error))


class FederatedWorkerTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        root = Path(self.temp.name)
        self.db = Database(root / "worker.sqlite3")
        self.addCleanup(self.db.close_thread)
        self.supervisor = DurableObjectiveSupervisor(self.db)
        self.dispatcher = Dispatcher(FilesystemProvider(RootPolicy([root])), None, None, None)
        self.wp = WordPressPeer()
        self.worker = OutboundWorker(self.wp, None, self.dispatcher, self.supervisor)
        self.worker.heartbeat_interval_seconds = 0.05
        self.target = root / "proof.txt"
        self.task = {
            "task_uuid": "fixture", "lease_token": "first-lease",
            "attempt_count": 1,
            "action": "local.fs.write", "arguments": {"path": str(self.target), "data": "nuovo"},
        }

    def operation(self):
        row = self.db.connect().execute(
            "SELECT operation_id FROM operations WHERE idempotency_key='wp:fixture'"
        ).fetchone()
        return self.supervisor.get_operation(row[0])

    def test_move_rejects_alias_of_source_without_touching_it(self):
        self.target.write_bytes(b'preserve this file')
        alias = self.target.parent / 'unused' / '..' / self.target.name
        with self.assertRaisesRegex(ValueError, 'move_destination_equals_source'):
            self.dispatcher.fs.move(self.target, alias, overwrite=True)
        self.assertEqual(self.target.read_bytes(), b'preserve this file')

    def test_move_into_source_keeps_the_existing_destination(self):
        source = self.target.parent / 'source'
        destination = source / 'destination'
        destination.mkdir(parents=True)
        (destination / 'stay.txt').write_bytes(b'preserve this directory')
        with self.assertRaisesRegex(ValueError, 'move_destination_inside_source'):
            self.dispatcher.fs.move(source, destination, overwrite=True)
        self.assertEqual((destination / 'stay.txt').read_bytes(), b'preserve this directory')

    def test_move_missing_source_preserves_existing_destination(self):
        self.target.write_bytes(b'preserve this file')
        with self.assertRaises(FileNotFoundError):
            self.dispatcher.fs.move(self.target.with_name('missing.txt'), self.target, overwrite=True)
        self.assertEqual(self.target.read_bytes(), b'preserve this file')

    def test_move_source_inside_destination_preserves_both(self):
        destination = self.target.parent / 'directory'
        destination.mkdir()
        source = destination / 'source.txt'
        source.write_bytes(b'preserve inside file')
        with self.assertRaisesRegex(ValueError, 'move_source_inside_destination'):
            self.dispatcher.fs.move(source, destination, overwrite=True)
        self.assertEqual(source.read_bytes(), b'preserve inside file')

    def test_append_readback_survives_lost_delivery_without_repeating_bytes(self):
        self.target.write_bytes(b'prefix')
        task = {**self.task, 'action': 'local.fs.append',
                'arguments': {'path': str(self.target), 'data': 'c3a9', 'binary': True}}
        self.wp.lose_completion = True
        self.worker._handle(task)
        self.assertEqual(self.target.read_bytes(), b'prefix' + 'é'.encode())
        self.wp.lose_completion = False
        self.worker._handle({**task, 'lease_token': 'renewed-lease', 'attempt_count': 2})
        self.assertEqual(self.wp.failures, [])
        _, _, result, receipt = self.wp.completions[-1]
        self.assertEqual(receipt['task_id'], task['task_uuid'])
        self.assertEqual(receipt['readback']['payload_sha256'], hashlib.sha256('é'.encode()).hexdigest())
        self.assertEqual(result['sha256'], hashlib.sha256(b'prefix' + 'é'.encode()).hexdigest())
        self.assertEqual(self.target.read_bytes(), b'prefix' + 'é'.encode())

    def test_workflow_plan_returns_task_bound_readback(self):
        registry = SkillWorkflowRegistry(self.db)
        self.dispatcher.registry = registry
        self.dispatcher.workflow_executor = WorkflowExecutor(registry, self.supervisor, self.dispatcher)
        registry.register_workflow({'id':'plan-fixture','version':'1','steps':[{'opcode':'local.fs.hash'}]})
        task = {**self.task, 'action':'workflow.plan', 'arguments':{'workflow_id':'plan-fixture'}}
        self.worker._handle(task)
        self.assertEqual(self.wp.failures, [])
        _, _, plan, receipt = self.wp.completions[0]
        self.assertEqual(receipt['task_id'], task['task_uuid'])
        self.assertEqual(receipt['readback']['objective_id'], plan['objective_id'])
        self.assertEqual(receipt['readback']['subtasks'], plan['subtasks'])
        self.assertEqual([row['status'] for row in registry.list_subtasks(plan['objective_id'])], ['planned'])

    def test_generic_registry_effects_survive_lost_delivery(self):
        registry = SkillWorkflowRegistry(self.db)
        self.dispatcher.registry = registry
        self.dispatcher.workflow_executor = WorkflowExecutor(registry, self.supervisor, self.dispatcher)
        self.target.write_bytes(b'local proof')
        steps = [{'opcode': 'local.fs.hash', 'arguments': {'path': str(self.target)}}]
        workflow = {'id': 'generic-workflow', 'version': '1', 'steps': steps}
        skill = {**workflow, 'id': 'generic-skill', 'capability_requirements': ['local.fs.hash'],
                 'success_criteria': ['hashed file'], 'failure_criteria': ['missing file'], 'validation': {}}

        def dispatch(action, args, suffix=''):
            task = {**self.task, 'task_uuid': action + suffix, 'action': action, 'arguments': args}
            self.worker._handle(task)
            self.assertEqual(self.wp.failures, [])
            task_id, _, result, receipt = self.wp.completions[-1]
            self.assertEqual(task_id, task['task_uuid'])
            self.assertEqual(receipt['task_id'], task_id)
            self.assertTrue(receipt['verified'])
            return result, receipt['readback']

        for kind, manifest in [('skill', skill), ('workflow', workflow)]:
            _, evidence = dispatch(f'{kind}.register', {'manifest': manifest})
            self.assertEqual(evidence['id'], manifest['id'])
            self.assertEqual(registry.get(kind, manifest['id'])['manifest'], manifest)
        result, evidence = dispatch('workflow.execute', {'workflow_id': workflow['id']})
        self.assertEqual(evidence['completed_steps'], 1)
        resumed, _ = dispatch('workflow.resume', {'workflow_id': workflow['id'], 'objective_id': result['objective_id']})
        self.assertEqual(resumed, result)

        for kind, manifest in [('skill', skill), ('workflow', workflow)]:
            args = {f'{kind}_id': manifest['id']}
            action = f'{kind}.delete'
            self.wp.lose_completion = True
            self.worker._handle({**self.task, 'task_uuid': action, 'action': action, 'arguments': args})
            self.assertIsNone(registry.get(kind, manifest['id']))
            self.wp.lose_completion = False
            result, evidence = dispatch(action, args)
            self.assertEqual(result['deleted'], 1)
            self.assertFalse(evidence['present'])
            result, _ = dispatch(action, args, '-new-task')
            self.assertEqual(result['deleted'], 0)

    def test_verified_procedure_persists_and_reuses_across_worker_restart(self):
        def bind_worker():
            self.dispatcher.registry = SkillWorkflowRegistry(self.db)
            self.dispatcher.workflow_executor = WorkflowExecutor(self.dispatcher.registry, self.supervisor, self.dispatcher)
            self.worker = OutboundWorker(self.wp, None, self.dispatcher, self.supervisor)

        def dispatch(task_id, action, args):
            self.worker._handle({**self.task, 'task_uuid': task_id, 'action': action,
                                 'arguments': {**args, 'verified_procedure': True}})

        bind_worker()
        self.target.write_text('test workflow', encoding='utf-8')
        manifest = {'id': 'workspace-hash', 'version': '1', 'steps': [
            {'opcode': 'local.fs.hash', 'arguments': {'path': '${path}'}},
        ]}
        dispatch('register-workflow', 'workflow.register', {'manifest': manifest})
        self.assertEqual(self.wp.completions[-1][3]['readback']['id'], 'workspace-hash')
        skill = {**manifest, 'id': 'workspace-hash-skill', 'capability_requirements': ['local.fs.hash'],
                 'validation': {}, 'success_criteria': ['digest'], 'failure_criteria': ['missing file']}
        dispatch('register-skill', 'skill.register', {'manifest': skill})
        self.assertEqual(self.wp.completions[-1][3]['readback']['id'], 'workspace-hash-skill')
        self.db.close_thread()
        bind_worker()
        self.assertEqual(self.dispatcher.execute('skill.match', {'capability': 'local.fs.hash'})['skills'][0]['skill_id'], 'workspace-hash-skill')
        request = {'workflow_id': manifest['id'], 'arguments': {'path': str(self.target)}}
        dispatch('run-registered-workflow', 'workflow.execute', request)
        _, _, result, receipt = self.wp.completions[-1]
        self.assertEqual(receipt['readback']['completed_steps'], 1)
        self.assertEqual(result['results'][0]['steps'][0]['digest'], hashlib.sha256(self.target.read_bytes()).hexdigest())
        dispatch('resume-registered-workflow', 'workflow.resume', {'workflow_id': manifest['id'], 'objective_id': result['objective_id']})
        self.assertEqual(self.wp.completions[-1][2]['results'], result['results'])
        bad = {**manifest, 'id': 'unapproved', 'steps': [{'opcode': 'local.fs.write'}]}
        dispatch('reject-unsafe-workflow', 'workflow.register', {'manifest': bad})
        self.assertFalse(self.dispatcher.registry.get('workflow', bad['id']))
        self.assertEqual(self.wp.failures[-1][0], 'reject-unsafe-workflow')

    def test_write_is_marked_before_effect_and_verified_from_requested_bytes(self):
        execute = self.dispatcher.execute

        def check_before_effect(opcode, args):
            if opcode == "local.fs.write":
                self.assertEqual(self.operation()["do_not_replay"], 1)
                self.assertEqual(self.operation()["verification_state"], "mutation_started")
            return execute(opcode, args)

        self.dispatcher.execute = check_before_effect
        self.worker._handle(self.task)
        self.assertEqual(self.target.read_text(encoding="utf-8"), "nuovo")
        self.assertEqual(self.operation()["verification_state"], "verified")
        _, _, result, receipt = self.wp.completions[0]
        digest = hashlib.sha256(b"nuovo").hexdigest()
        self.assertEqual(result["sha256"], digest)
        self.assertEqual(receipt["schema"], "rpsuite.task-effect.v1")
        self.assertEqual(receipt["effect"], "confirmed")
        self.assertEqual(receipt["readback"]["expected_sha256"], digest)
        self.assertEqual(receipt["readback"]["observed_sha256"], digest)

    def test_redelivery_after_lost_ack_reuses_proof_without_dispatch(self):
        self.wp.lose_completion = True
        self.worker._handle(self.task)
        self.assertEqual(self.operation()["verification_state"], "verified")
        self.assertFalse(self.wp.failures)
        self.wp.lose_completion = False

        def forbidden_dispatch(opcode, args):
            self.fail(f"redelivery dispatched {opcode}")

        self.dispatcher.execute = forbidden_dispatch
        self.worker._handle({**self.task, "lease_token": "replacement-lease", "attempt_count": 2})
        self.assertEqual(len(self.wp.completions), 1)
        self.assertEqual(self.wp.completions[0][1], "replacement-lease")
        self.assertEqual(self.wp.completions[0][3]["attempt"], 1)

    def test_unverified_append_is_not_reported_as_completed_or_repeated(self):
        self.target.touch()
        task = {**self.task, "action": "local.fs.append"}
        execute = self.dispatcher.execute

        def concurrent_update(opcode, args):
            result = execute(opcode, args)
            if opcode == "local.fs.append":
                with self.target.open("ab") as stream:
                    stream.write(b"-concurrent")
            return result

        self.dispatcher.execute = concurrent_update
        self.worker._handle(task)
        self.worker._handle({**task, "lease_token": "replacement-lease", "attempt_count": 2})
        self.assertEqual(self.target.read_text(encoding="utf-8"), "nuovo-concurrent")
        self.assertEqual(self.operation()["do_not_replay"], 1)
        self.assertEqual(self.operation()["verification_state"], "unverified")
        self.assertFalse(self.wp.completions)
        self.assertEqual(len(self.wp.failures), 2)
        for _, _, error in self.wp.failures:
            self.assertTrue(error["readback_required"])
            self.assertTrue(error["do_not_replay"])
            self.assertFalse(error["retryable"])
            self.assertFalse(error["receipt"]["verified"])

    def test_digest_mismatch_is_reported_as_unverified(self):
        execute = self.dispatcher.execute

        def overridden_digest(opcode, args):
            if opcode == "local.fs.hash":
                self.target.write_bytes(b"concurrent update")
            return execute(opcode, args)

        self.dispatcher.execute = overridden_digest
        self.worker._handle(self.task)
        self.assertFalse(self.wp.completions)
        self.assertEqual(self.operation()["verification_state"], "unverified")
        receipt = self.wp.failures[0][2]["receipt"]
        self.assertNotEqual(receipt["readback"]["expected_sha256"], receipt["readback"]["observed_sha256"])

    def test_active_rpc_renews_both_leases(self):
        execute = self.dispatcher.execute

        def slow_write(opcode, args):
            if opcode == "local.fs.write":
                first_expiry = self.operation()["lease_expires_at"]
                self.assertTrue(self.wp.second_heartbeat.wait(2.0))
                expires = time.monotonic() + 2
                while time.monotonic() < expires and self.operation()["lease_expires_at"] <= first_expiry:
                    time.sleep(0.02)
                self.assertGreater(self.operation()["lease_expires_at"], first_expiry)
            return execute(opcode, args)

        self.dispatcher.execute = slow_write
        self.worker._handle(self.task)
        self.assertGreater(len(self.wp.heartbeat_leases), 1)
        self.assertEqual(self.operation()["verification_state"], "verified")

    def test_upstream_lease_loss_retains_local_evidence_for_original_task(self):
        execute = self.dispatcher.execute

        def write_after_lease_loss(opcode, args):
            if opcode == "local.fs.write":
                self.wp.lose_heartbeat = True
                self.assertTrue(self.wp.heartbeat_rejected.wait(1.0))
            return execute(opcode, args)

        self.dispatcher.execute = write_after_lease_loss
        self.worker._handle(self.task)
        self.assertEqual(self.operation()["verification_state"], "verified")
        self.assertFalse(self.wp.completions)
        self.assertFalse(self.wp.failures)
        self.wp.lose_heartbeat = False
        self.worker._handle({**self.task, "lease_token": "replacement-lease", "attempt_count": 2})
        self.assertEqual(self.wp.completions[0][1], "replacement-lease")
        self.assertEqual(self.wp.completions[0][3]["attempt"], 1)

    def test_read_wire_format_unchanged(self):
        self.target.write_bytes(b"example")
        read = {**self.task, "action": "local.fs.read", "arguments": {"path": str(self.target)}}
        self.worker._handle(read)
        _, _, result, receipt = self.wp.completions[0]
        self.assertEqual(result["text"], "example")
        self.assertIsNone(receipt)

    def test_read_uses_connector_limits_and_explicit_encoding(self):
        self.target.write_bytes('caffè'.encode('cp1252'))
        read = {**self.task, 'action': 'local.fs.read', 'arguments': {
            'path': str(self.target), 'offset': 3, 'max_bytes': 2, 'encoding': 'cp1252',
        }}
        self.worker._handle(read)
        _, _, result, _ = self.wp.completions[0]
        self.assertEqual(result['text'], 'fè')
        self.assertEqual(result['bytes'], 2)
        self.assertFalse(result['truncated'])

    def test_patch_preserves_bytes_outside_the_changed_block(self):
        original = b'\xef\xbb\xbfheader\r\nfirst\r\nsecond\r\nend\n'
        self.target.write_bytes(original)
        args = {'path': str(self.target), 'old': 'first\nsecond', 'new': 'uno\ndue',
                'expected_sha256': hashlib.sha256(original).hexdigest()}
        result = self.dispatcher.execute('local.fs.patch', args)
        self.assertEqual(result['matches_before'], 1)
        self.assertEqual(self.target.read_bytes(), b'\xef\xbb\xbfheader\r\nuno\r\ndue\r\nend\n')
        with self.assertRaisesRegex(RuntimeError, 'precondition_sha_mismatch'):
            self.dispatcher.execute('local.fs.patch', args)

    def test_read_paging_preserves_utf8_and_binary_data(self):
        args = {'path': str(self.target), 'max_bytes': 3}
        self.target.write_bytes('A🙂B'.encode('utf-8'))
        first = self.dispatcher.execute('local.fs.read', args)
        self.assertEqual((first['text'], first['next_offset']), ('A', 1))
        second = self.dispatcher.execute('local.fs.read', {**args, 'offset': first['next_offset'], 'max_bytes': 5})
        self.assertEqual((second['text'], second['next_offset']), ('🙂B', None))
        self.assertEqual(first['sha256'], second['sha256'])
        self.target.write_bytes(b'\xff' * 65537)
        binary = self.dispatcher.execute('local.fs.read', {**args, 'max_bytes': 65537})
        self.assertEqual((binary['bytes'], binary['next_offset']), (65536, 65536))
        self.assertEqual(bytes.fromhex(binary['hex']), b'\xff' * 65536)

    def test_base64_pages_preserve_the_exact_binary_file(self):
        import base64

        data = bytes(range(256)) * 300
        self.target.write_bytes(data)
        args = {'path': str(self.target), 'encoding': 'base64', 'max_bytes': 65536}
        offset = 0
        pages = []
        while offset is not None:
            result = self.dispatcher.execute('local.fs.read', {**args, 'offset': offset})
            body = base64.b64decode(result['content'], validate=True)
            self.assertEqual(result['encoding'], 'base64')
            self.assertEqual(result['offset'], offset)
            self.assertEqual(result['bytes'], len(body))
            self.assertLessEqual(len(body), 32768)
            self.assertEqual(result['page_sha256'], hashlib.sha256(body).hexdigest())
            self.assertEqual(result['sha256'], hashlib.sha256(data).hexdigest())
            pages.append(body)
            offset = result['next_offset']
        self.assertEqual(len(pages), 3)
        self.assertEqual(b''.join(pages), data)

    def test_batch_read_preserves_order_scope_and_individual_errors(self):
        self.target.write_text('fixture', encoding='utf-8')
        missing = self.target.with_name('missing.txt')
        denied = self.target.parent.parent / 'outside.txt'
        read = {**self.task, 'action': 'local.fs.read_many', 'arguments': {
            'paths': [str(self.target), str(missing), str(denied)], 'max_bytes_per_file': 5,
        }}
        self.worker._handle(read)
        _, _, result, receipt = self.wp.completions[0]
        self.assertIsNone(receipt)
        self.assertTrue(result['complete'])
        self.assertEqual(result['items'][0]['file']['text'], 'fixtu')
        self.assertEqual(result['items'][0]['file']['next_offset'], 5)
        self.assertEqual(result['items'][1]['error'], 'file_not_found')
        self.assertEqual(result['items'][2]['error'], 'path_denied')

    def test_batch_read_continues_from_exact_next_index(self):
        self.target.write_bytes(b'\xff' * 8192)
        args = {'paths': [str(self.target)] * 5, 'max_bytes_per_file': 8192}
        start = 0
        collected = []
        while start is not None:
            result = self.dispatcher.execute('local.fs.read_many', {**args, 'start_index': start})
            self.assertTrue(result['items'])
            collected.extend(item['index'] for item in result['items'])
            start = result['next_index']
        self.assertEqual(collected, list(range(5)))

    def test_listing_search_and_zip_only_report_truncation_if_items_are_omitted(self):
        from zipfile import ZipFile

        directory = self.target.parent / 'listings'
        directory.mkdir()
        archive = self.target.parent / 'listing.zip'
        with ZipFile(archive, 'w') as zipped:
            for name in ('first.txt', 'second.txt'):
                (directory / name).write_text('fixture', encoding='utf-8')
                zipped.writestr(name, 'fixture')
        for action, args, limit, rows in (
            ('local.fs.list', {'path': str(directory)}, 'max_entries', 'entries'),
            ('local.fs.find', {'path': str(directory), 'glob': '*.txt'}, 'max_results', 'results'),
            ('local.archive.inspect', {'archive': str(archive)}, 'max_entries', 'entries'),
        ):
            with self.subTest(action=action):
                exact = self.dispatcher.execute(action, {**args, limit: 2})
                self.assertEqual(len(exact[rows]), 2)
                self.assertFalse(exact['truncated'])
                bounded = self.dispatcher.execute(action, {**args, limit: 1})
                self.assertEqual(len(bounded[rows]), 1)
                self.assertTrue(bounded['truncated'])

    def test_listing_missing_or_non_directory_cannot_return_an_empty_success(self):
        self.target.write_text('fixture', encoding='utf-8')
        missing = self.target.with_name('directory-does-not-exist')
        for action in ('local.fs.list', 'local.fs.find'):
            with self.subTest(action=action):
                with self.assertRaises(NotADirectoryError):
                    self.dispatcher.execute(action, {'path': str(self.target)})
                with self.assertRaises(FileNotFoundError):
                    self.dispatcher.execute(action, {'path': str(missing)})

    def test_search_resume_paging_and_owner_binding(self):
        root = self.target.parent / 'search-fixture'
        (root / 'nested').mkdir(parents=True)
        (root / 'first.txt').write_text('find this', encoding='utf-8')
        (root / 'nested' / 'second.txt').write_text('find this also', encoding='utf-8')
        (root / 'ignore.txt').write_text('unrelated', encoding='utf-8')
        owner = {'_prstudio_owner_hash': 'a'*64}
        old = SearchSessions(self.db, self.dispatcher.fs.policy)
        self.dispatcher.search = old
        self.worker._handle({**self.task, 'action':'local.fs.search.start', 'arguments': {
            **owner, 'path':str(root), 'glob':'*.txt', 'content':'find this',
        }})
        search_id = self.wp.completions[0][2]['search']['id']
        old.shutdown()
        resumed = SearchSessions(self.db, self.dispatcher.fs.policy)
        resumed.start_worker()
        self.addCleanup(resumed.shutdown)
        for _ in range(100):
            first = resumed.call('results', {**owner, 'search_id':search_id, 'limit':1})
            if first['search']['state'] == 'completed':
                break
            time.sleep(.025)
        self.assertEqual(first['search']['state'], 'completed')
        self.assertFalse(first['search']['partial'])
        second = resumed.call('results', {**owner, 'search_id':search_id, 'offset':first['next_offset'], 'limit':1})
        self.assertIsNone(second['next_offset'])
        self.assertEqual({Path(row['relative']).name for row in first['results']+second['results']}, {'first.txt','second.txt'})
        with self.assertRaisesRegex(ValueError, 'search_not_found'):
            resumed.call('results', {'_prstudio_owner_hash':'b'*64, 'search_id':search_id})
        self.assertEqual(resumed.call('list', {'_prstudio_owner_hash':'b'*64})['searches'], [])

    def test_search_cancel_stops_queued_work_without_losing_its_state(self):
        search = SearchSessions(self.db, self.dispatcher.fs.policy)
        owner = {'_prstudio_owner_hash':'c'*64}
        start = search.call('start', {**owner,'path':str(self.target.parent), '_prstudio_search_task':'test-cancel'})
        duplicate = search.call('start', {**owner,'path':str(self.target.parent), '_prstudio_search_task':'test-cancel'})
        self.assertEqual(start['search']['id'], duplicate['search']['id'])
        args = {**owner, 'search_id':start['search']['id']}
        self.assertEqual(search.call('cancel', args)['search']['state'], 'cancelled')
        self.assertEqual(search.call('results', args)['results'], [])

    def test_search_worker_reaps_expired_state_without_new_requests(self):
        search = SearchSessions(self.db, self.dispatcher.fs.policy)
        owner = {'_prstudio_owner_hash':'c'*64}
        start = search.call('start', {**owner,'path':str(self.target.parent)})
        search_id = start['search']['id']
        self.db.connect().execute('UPDATE local_search_jobs SET updated_at=0 WHERE search_id=?', (search_id,))
        search.start_worker()
        self.addCleanup(search.shutdown)
        for _ in range(80):
            found = self.db.connect().execute('SELECT 1 FROM local_search_jobs WHERE search_id=?', (search_id,)).fetchone()
            if found is None:
                break
            time.sleep(.025)
        self.assertIsNone(found)


    def test_outbox_recovers_after_extended_outage_without_replay(self):
        self.wp.lose_completion = True
        self.worker._handle({**self.task, "action": "local.fs.append"})
        db = self.db.connect()
        for attempt in range(10):
            db.execute("UPDATE wordpress_outbox SET next_attempt_at=0")
            self.worker._retry_deliveries(self.wp.creds())
        self.wp.lose_completion = False
        db.execute("UPDATE wordpress_outbox SET next_attempt_at=0")
        self.worker._retry_deliveries(self.wp.creds())
        self.assertEqual(len(self.wp.completions), 1)
        self.assertEqual(self.target.read_bytes(), b"nuovo")
        self.assertIsNone(db.execute("SELECT lease_token FROM wordpress_outbox").fetchone()[0])

    def test_live_service_distinguishes_unreachable_device_from_saved_pairing(self):
        import json
        import urllib.request
        from unittest.mock import Mock, patch
        from rp_local_agent.api import Api
        from rp_local_agent.wordpress_transport import WordPressTransport
        store = Mock()
        store.load.return_value = {**self.wp.creds(), "device_key": "synthetic-only",
                                   "api_base": "https://example.invalid/wp-json/prstudio-unified/v1"}
        wp = WordPressTransport(store)
        browser = Mock()
        browser.status.return_value = {}
        browser.official_extension_status.return_value = {}
        worker = OutboundWorker(wp, None, self.dispatcher, self.supervisor)
        api = Api("127.0.0.1", 0, None, browser, self.dispatcher, self.supervisor, wp, worker, None)
        port = api.start().server_port
        self.addCleanup(api.stop)

        def health():
            with urllib.request.build_opener(urllib.request.ProxyHandler({})).open(
                    f"http://127.0.0.1:{port}/health", timeout=5) as response:
                raw = response.read()
            self.assertNotIn(b"synthetic-only", raw)
            result = json.loads(raw)
            self.assertTrue(result["ok"] and result["wordpress_paired"])
            return result["wordpress"]

        wp._request = Mock(side_effect=ConnectionError("offline"))
        with self.assertRaises(ConnectionError):
            wp.next_task()
        self.assertEqual(health()["state"], "unreachable")
        wp._request.side_effect = RuntimeError("http_403:denied")
        with self.assertRaises(RuntimeError):
            wp.next_task()
        self.assertEqual(health()["state"], "access_denied")
        wp._request.side_effect = None
        wp._request.return_value = {}
        with self.assertRaises(RuntimeError):
            wp.next_task()
        self.assertEqual(health()["state"], "invalid_response")
        wp._request.return_value = {"task": None}
        wp.next_task()
        self.assertEqual(health()["state"], "poll_confirmed")
        self.assertFalse(health()["worker_running"])
        self.assertIsNone(health()["last_completion_age_seconds"])
        wp._request.return_value = {"status": "completed", "task_uuid": "fixture"}
        wp.complete("fixture", "lease", {})
        self.assertIsNotNone(health()["last_completion_age_seconds"])
        with patch("rp_local_agent.wordpress_transport.time.monotonic", return_value=time.monotonic()+91):
            self.assertEqual(health()["state"], "stale")
        store.load.return_value["device_key"] = "rotated"
        self.assertEqual(health()["state"], "unconfirmed")
        self.assertIsNone(health()["last_completion_age_seconds"])

    def test_outbox_recovers_lost_ack_after_worker_restart_without_redispatch(self):
        self.wp.lose_completion = True
        self.worker._handle(self.task)
        original = self.operation()
        self.assertEqual(original["verification_state"], "verified")

        def forbidden_dispatch(opcode, args):
            self.fail(f"outbox dispatched {opcode}")

        self.dispatcher.execute = forbidden_dispatch
        self.wp.lose_completion = False
        self.db.connect().execute("UPDATE wordpress_outbox SET next_attempt_at=0")
        worker = OutboundWorker(self.wp, None, self.dispatcher, DurableObjectiveSupervisor(self.db))
        worker._retry_deliveries(self.wp.creds())
        self.assertEqual(len(self.wp.completions), 1)
        task_id, lease, _, receipt = self.wp.completions[0]
        self.assertEqual(task_id, self.task["task_uuid"])
        self.assertEqual(lease, self.task["lease_token"])
        self.assertEqual(receipt["operation_id"], original["operation_id"])
        worker._retry_deliveries(self.wp.creds())
        self.assertEqual(self.wp.completion_attempts, 2)

    def test_outbox_does_not_deliver_to_a_new_wordpress_pairing(self):
        self.wp.lose_completion = True
        self.worker._handle(self.task)
        self.wp.lose_completion = False
        self.wp.site = "https://other.invalid"
        self.db.connect().execute("UPDATE wordpress_outbox SET next_attempt_at=0")
        self.worker._retry_deliveries(self.wp.creds())
        self.assertEqual(self.wp.completion_attempts, 1)
        self.worker._handle({**self.task, "lease_token": "foreign-lease"})
        self.assertEqual(self.wp.completion_attempts, 1)

    def test_delayed_old_claim_does_not_replace_newer_outbox_lease(self):
        self.wp.lose_completion = True
        self.worker._handle(self.task)
        self.worker._handle({**self.task, "lease_token": "new-lease", "attempt_count": 2})
        self.worker._handle(self.task)
        self.wp.lose_completion = False
        self.db.connect().execute("UPDATE wordpress_outbox SET next_attempt_at=0")
        self.worker._retry_deliveries(self.wp.creds())
        self.assertEqual([row[1] for row in self.wp.completions], ["new-lease"])


if __name__ == "__main__":
    unittest.main()
