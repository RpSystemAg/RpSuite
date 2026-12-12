from pathlib import Path
import sys
import tempfile
import time
import unittest

from rp_local_agent.db import Database
from rp_local_agent.dispatcher import Dispatcher
from rp_local_agent.process_provider import ProcessProvider


class ProcessOutputTests(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        root = Path(self.directory.name)
        self.db = Database(root / 'agent.db')
        self.provider = ProcessProvider(self.db, root / 'logs')
        self.dispatcher = Dispatcher(None, self.provider, None, None)
        self.children = []

    def tearDown(self):
        try:
            for child in self.children:
                self.provider.kill(child, force=True)
            self.provider.list()
        finally:
            self.db.close_all()
            self.directory.cleanup()

    def launch(self, code):
        process = self.provider.spawn([sys.executable, '-B', '-c', code])
        self.children.append(process['process_id'])
        return process['process_id']

    def wait_until(self, read):
        deadline = time.monotonic() + 8
        while time.monotonic() < deadline:
            if read():
                return
            time.sleep(0.025)
        self.fail('Timed out waiting for the fixture process')

    def read(self, process, **arguments):
        return self.dispatcher.execute('local.process.read', {'process_id': process, **arguments})

    def test_paging_preserves_utf8_and_makes_progress_with_one_byte_limit(self):
        process = self.launch("import sys; sys.stdout.buffer.write(bytes.fromhex('41f09f998242')); "
                              "sys.stderr.buffer.write(bytes.fromhex('c3'))")
        self.wait_until(lambda: self.provider.status(process)['status'] == 'completed')
        first = self.read(process, limit=3, offset=-4)
        self.assertEqual((first['offset'], first['text'], first['next_offset']), (0, 'A', 1))
        second = self.read(process, limit=1, offset=first['next_offset'])
        self.assertEqual((second['text'], second['bytes'], second['next_offset']), ('🙂', 4, 5))
        last = self.read(process, limit=1, offset=second['next_offset'])
        self.assertEqual((last['text'], last['truncated']), ('B', False))
        self.assertEqual(self.read(process, stream='stderr')['text'], '�')
        with self.assertRaisesRegex(ValueError, 'invalid_process_stream'):
            self.read(process, stream='unknown')

    def test_new_bytes_complete_a_character_written_in_two_steps(self):
        process = self.launch("import sys; out=sys.stdout.buffer; out.write(bytes.fromhex('f09f')); out.flush(); "
                              "sys.stdin.readline(); out.write(bytes.fromhex('9982')); out.flush()")
        self.wait_until(lambda: self.read(process)['total_bytes'] == 2)
        first = self.read(process)
        self.assertEqual((first['text'], first['next_offset'], first['truncated']), ('', 0, True))
        self.provider.stdin(process, '\n')
        self.wait_until(lambda: self.provider.status(process)['status'] == 'completed')
        last = self.read(process, offset=first['next_offset'])
        self.assertEqual((last['text'], last['next_offset'], last['truncated']), ('🙂', 4, False))

    def test_interactive_python_repl_state(self):
        process = self.provider.spawn([sys.executable, '-u', '-i', '-q'])
        pid = process['process_id']
        self.children.append(pid)
        self.wait_until(lambda: '>>>' in self.read(pid, stream='stderr')['text'])
        self.provider.stdin(pid, 'answer = 40\n')
        self.provider.stdin(pid, 'print(answer + 2)\n')
        self.wait_until(lambda: '42' in self.read(pid)['text'])
        self.provider.stdin(pid, 'exit()\n')
        self.wait_until(lambda: self.provider.status(pid)['status'] == 'completed')
