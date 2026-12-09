import hashlib
import json
from pathlib import Path
import sys
import tempfile
import time
import unittest
from unittest.mock import patch

from rp_local_agent.db import Database
from rp_local_agent.process_provider import ProcessProvider


class ReplacedLogProvider(ProcessProvider):
    def _observe_exec_log(self, path, original):
        if path.name.endswith('.stdout.log'):
            replacement = path.with_suffix('.replacement')
            replacement.write_bytes(b'OUT')
            replacement.replace(path)
        return super()._observe_exec_log(path, original)


class ShortPipe:
    def __init__(self, pipe, stall=False):
        self.pipe = pipe
        self.stall = stall
        self.wrote = False

    @property
    def closed(self):
        return self.pipe.closed

    def write(self, data):
        if self.stall and self.wrote:
            return 0
        count = self.pipe.write(data[:2])
        self.wrote = True
        return count

    def flush(self):
        return self.pipe.flush()

    def close(self):
        return self.pipe.close()


class ProcessEffectEvidenceTests(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.root = Path(self.directory.name)
        self.db = Database(self.root / 'agent.db')
        self.addCleanup(self.db.close_all)
        self.provider = ProcessProvider(self.db, self.root / 'logs')

    def launch(self, code):
        process = self.provider.spawn([sys.executable, '-B', '-c', code])
        self.addCleanup(self.provider.kill, process['process_id'], force=True)
        return process

    def wait_for_output(self, process_id, expected):
        deadline = time.monotonic() + 8
        while time.monotonic() < deadline:
            if self.provider.read(process_id)['text'] == expected:
                return
            time.sleep(0.025)
        self.fail('Timed out waiting for fixture stdout')

    def test_exec_evidence_observes_exit_and_full_binary_logs(self):
        self.provider.EXEC_PREVIEW_BYTES = 2
        result = self.provider.exec([
            sys.executable, '-B', '-c',
            "import sys; sys.stdout.buffer.write(b'abc\\xff'); "
            "sys.stderr.buffer.write(b'err\\x00'); sys.exit(7)",
        ])
        observation = result.get('process_effect') or {}
        self.assertFalse(result['ok'])
        self.assertEqual(result['stdout'], 'ab')
        self.assertTrue(result['stdout_truncated'])
        self.assertGreater(observation.get('pid', 0), 0)
        self.assertEqual(observation, {
            'kind': 'process_exit_and_logs', 'pid': observation['pid'],
            'return_code': 7, 'timeout': False,
            'stdout_bytes': 4, 'stdout_sha256': hashlib.sha256(b'abc\xff').hexdigest(),
            'stderr_bytes': 4, 'stderr_sha256': hashlib.sha256(b'err\x00').hexdigest(),
        })
        self.assertEqual(Path(result['stdout_path']).read_bytes(), b'abc\xff')
        self.assertEqual(Path(result['stderr_path']).read_bytes(), b'err\x00')

    def test_exec_evidence_refuses_replaced_log(self):
        provider = ReplacedLogProvider(self.db, self.root / 'other-logs')
        result = provider.exec([sys.executable, '-B', '-c', "import sys; sys.stdout.write('out')"])
        self.assertTrue(result['ok'])
        self.assertEqual(Path(result['stdout_path']).read_bytes(), b'OUT')
        self.assertIsNone(result.get('process_effect'))

    def test_exec_timeout_evidence_records_terminated_child(self):
        result = self.provider.exec([sys.executable, '-B', '-c', 'import time; time.sleep(30)'], timeout=0.1)
        self.assertFalse(result['ok'])
        self.assertTrue(result['timeout'])
        observation = result.get('process_effect') or {}
        self.assertIs(observation.get('timeout'), True)
        self.assertIsInstance(observation.get('return_code'), int)
        self.assertEqual(observation['return_code'], result['return_code'])

    def test_stdin_evidence_matches_bytes_consumed_by_child(self):
        process = self.launch('import sys; data = sys.stdin.buffer.read(7); sys.stdout.buffer.write(data.hex().encode())')
        process_id = process['process_id']
        result = self.provider.stdin(process_id, 'f\u00f6\U0001f642')
        self.wait_for_output(process_id, '66c3b6f09f9982')
        digest = hashlib.sha256(bytes.fromhex('66c3b6f09f9982')).hexdigest()
        identity = json.loads(process['metadata'])['identity']
        self.assertEqual(result, {
            'ok': True, 'bytes': 7, 'process_id': process_id, 'sha256': digest,
            'process_effect': {
                'kind': 'stdin_pipe_write', 'process_id': process_id, 'pid': process['pid'],
                'creation_token': identity['creation_token'], 'bytes': 7, 'sha256': digest,
            },
        })
        self.assertTrue(result['process_effect']['creation_token'])

    def test_stdin_completes_short_writes_against_the_real_pipe(self):
        process = self.launch('import sys; data = sys.stdin.buffer.read(4); sys.stdout.buffer.write(data.hex().encode())')
        process_id = process['process_id']
        child = self.provider._live[process_id][0]
        with patch.object(child, 'stdin', ShortPipe(child.stdin)):
            result = self.provider.stdin(process_id, 'abcd')
            self.wait_for_output(process_id, '61626364')
        self.assertEqual(result['bytes'], 4)
        self.assertEqual(result['sha256'], hashlib.sha256(b'abcd').hexdigest())

    def test_stdin_does_not_report_success_for_stalled_partial_write(self):
        process = self.launch('import sys; sys.stdin.buffer.read(4)')
        process_id = process['process_id']
        child = self.provider._live[process_id][0]
        with patch.object(child, 'stdin', ShortPipe(child.stdin, stall=True)):
            with self.assertRaisesRegex(RuntimeError, 'process_stdin_incomplete_write'):
                self.provider.stdin(process_id, 'abcd')
