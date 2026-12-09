"""Exercise the actual Local worker and WordPress verifier with isolated effects."""

import json
from pathlib import Path
import subprocess
import sys
import tempfile
from uuid import uuid4

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'apps/windows/agent'))

from rp_local_agent.db import Database
from rp_local_agent.dispatcher import Dispatcher
from rp_local_agent.fs_provider import FilesystemProvider
from rp_local_agent.path_policy import RootPolicy
from rp_local_agent.process_provider import ProcessProvider
from rp_local_agent.supervisor import DurableObjectiveSupervisor
from rp_local_agent.worker import OutboundWorker


class WordPressTransport:
    def __init__(self):
        self.published = {}

    def creds(self):
        return {'site_url': 'https://example.invalid', 'device_id': 'effect-fixture'}

    def running(self, task_id, lease, **kwargs):
        pass

    def task_heartbeat(self, task_id, lease, **kwargs):
        return {'ok': True}

    def complete(self, task_id, lease, result, receipt=None, **kwargs):
        self.published[task_id] = (result, receipt)

    def fail(self, task_id, lease, error, **kwargs):
        raise AssertionError(f'Local worker refused {task_id}: {error}')


def run(php, wordpress):
    with tempfile.TemporaryDirectory(prefix='rpsuite-effect-wire-') as directory:
        root = Path(directory)
        db = Database(root / 'state.sqlite3')
        process = ProcessProvider(db, root / 'processes')
        fs = FilesystemProvider(RootPolicy((root,)), db)
        peer = WordPressTransport()
        worker = OutboundWorker(peer, None, Dispatcher(fs, process, None, None), DurableObjectiveSupervisor(db))
        observations = []

        def dispatch(action, **arguments):
            task_id = str(uuid4())
            task = {'task_uuid': task_id, 'action': action, 'arguments': arguments}
            worker._handle({**task, 'lease_token': 'fixture-lease', 'attempt_count': 1})
            assert task_id in peer.published, f'No durable publication for {action}'
            result, receipt = peer.published[task_id]
            observations.append({'task': {**task, 'device_uuid': 'isolated-local'},
                                 'result': result, 'receipt': receipt})
            return result

        try:
            workspace = root / 'workspace'
            path = workspace / 'a.txt'
            copy = workspace / 'copy.txt'
            moved = workspace / 'moved.txt'
            renamed = workspace / 'renamed.txt'
            archive = root / 'bundle.zip'
            extraction = root / 'out'
            dispatch('local.fs.mkdir', path=str(workspace))
            path.write_bytes(b'prefix')
            dispatch('local.fs.append', path=str(path), data=' tail')
            assert path.read_bytes() == b'prefix tail'
            dispatch('local.fs.patch', path=str(path), old='tail', new='body')
            dispatch('local.fs.copy', src=str(path), dst=str(copy))
            dispatch('local.fs.move', src=str(copy), dst=str(moved))
            dispatch('local.fs.rename', src=str(moved), dst=str(renamed))
            assert renamed.read_bytes() == b'prefix body' and not copy.exists() and not moved.exists()
            dispatch('local.fs.delete', path=str(renamed))
            empty = workspace / 'empty'
            empty.mkdir()
            dispatch('local.fs.cleanup_empty', path=str(workspace))
            assert not empty.exists() and not renamed.exists()
            dispatch('local.fs.archive', paths=[str(path)], destination=str(archive))
            dispatch('local.fs.extract', archive=str(archive), destination=str(extraction))
            assert (extraction / path.name).read_bytes() == b'prefix body'
            if fs._seven_zip():
                seven_archive = root / 'bundle.7z'
                seven_extraction = root / 'out-seven'
                dispatch('local.fs.archive', paths=[str(workspace)], destination=str(seven_archive), format='7z')
                dispatch('local.fs.extract', archive=str(seven_archive), destination=str(seven_extraction))
                assert (seven_extraction / workspace.name / path.name).read_bytes() == b'prefix body'
            temp = dispatch('local.fs.temp_workspace', prefix='evidence-')
            assert Path(temp['path']).is_dir() and Path(temp['path']).parent == root
            watch = dispatch('local.fs.watch.start', path=str(workspace))
            dispatch('local.fs.watch.stop', watch_id=watch['watch_id'])
            command = dispatch('local.shell.exec', argv=[sys.executable, '-c', 'print("observed output")'], cwd=str(root))
            assert command['stdout'].strip() == 'observed output'
            child = process.spawn([sys.executable, '-u', '-c', 'import sys; print(sys.stdin.readline().strip())'],
                                  cwd=str(root), interactive=True)
            dispatch('local.process.write', process_id=child['process_id'], data='observed input\n')
            child_handle, _ = process._live.get(child['process_id'], (None, None))
            if child_handle is not None:
                child_handle.wait(timeout=10)
            assert Path(child['stdout_path']).read_text(encoding='utf-8').strip() == 'observed input'
            sleeping = process.spawn([sys.executable, '-c', 'import time; time.sleep(20)'], cwd=str(root))
            dispatch('local.process.terminate', process_id=sleeping['process_id'], force=True)
        finally:
            for process_id in list(process._live):
                process.kill(process_id, force=True)
            process.list()
            db.close_all()

        serialized = root / 'worker-receipts.json'
        serialized.write_text(json.dumps(observations), encoding='utf-8')
        verifier = Path(__file__).with_name('verify-local-effect-wire.php')
        subprocess.run([php, '-n', str(verifier), wordpress, str(serialized)], check=True)


if __name__ == '__main__':
    run(sys.argv[1], sys.argv[2])
