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
from rp_local_agent.supervisor import DurableObjectiveSupervisor
from rp_local_agent.worker import OutboundWorker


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
        self.worker._handle(task)
        self.worker._handle({**task, "lease_token": "replacement-lease", "attempt_count": 2})
        self.assertEqual(self.target.read_text(encoding="utf-8"), "nuovo")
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
