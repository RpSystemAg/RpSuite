import hashlib
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest

from rp_local_agent.db import Database
from rp_local_agent.dispatcher import Dispatcher
from rp_local_agent.fs_provider import FilesystemProvider
from rp_local_agent.path_policy import RootPolicy
from rp_local_agent.registry_provider import SkillWorkflowRegistry
from rp_local_agent.supervisor import DurableObjectiveSupervisor
from rp_local_agent.workflow_executor import WorkflowExecutor, WorkflowExecutionError


class WorkflowReceiptTests(unittest.TestCase):
    def test_dispatch_and_resume_match_original_workflow_and_arguments(self):
        with TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'sample.txt'
            source.write_bytes(b'independent readback')
            db = Database(root / 'state.sqlite3')
            try:
                registry = SkillWorkflowRegistry(db)
                dispatcher = Dispatcher(FilesystemProvider(RootPolicy((root,))), None, None, None, registry)
                dispatcher.workflow_executor = WorkflowExecutor(registry, DurableObjectiveSupervisor(db), dispatcher)
                for workflow_id in ('first', 'other'):
                    dispatcher.execute('workflow.register', {'manifest': {
                        'id': workflow_id, 'version': '1', 'steps': [
                            {'opcode': 'local.fs.hash', 'arguments': {'path': '${path}'}},
                        ],
                    }})
                request = {'workflow_id': 'first', 'arguments': {'path': str(source)}}
                plan = dispatcher.execute('workflow.plan', request)
                self.assertEqual(plan['count'], 1)
                identity = {'workflow_id': 'first', 'objective_id': plan['objective_id']}
                self.assertEqual(dispatcher.execute('workflow.plan', {**request, **identity})['subtasks'], plan['subtasks'])
                pending = dispatcher.execute('subtask.list', identity)['subtasks']
                self.assertEqual([row['status'] for row in pending], ['planned'])
                run = dispatcher.execute('workflow.execute', {**request, **identity})
                self.assertEqual(run['results'][0]['steps'][0]['digest'], hashlib.sha256(source.read_bytes()).hexdigest())
                resumed = dispatcher.execute('workflow.resume', identity)
                self.assertEqual(resumed['results'], run['results'])
                for conflict in ({'workflow_id': 'other'}, {'arguments': {'path': 'changed'}}):
                    with self.assertRaises(WorkflowExecutionError):
                        dispatcher.execute('workflow.resume', {**identity, **conflict})
            finally:
                db.close_all()

    def test_incomplete_nested_effect_prevents_workflow_completion(self):
        for result in (
            {'status': 'waiting_for_browser'}, {'complete': False},
            {'applicationAccepted': False}, {'readback_required_before_retry': True},
            {'status': ' pending '}, {'status': 'accepted'},
        ):
            with self.subTest(result=result):
                receipt = {'ok': True, 'data': {'job': {'result': result}}}
                self.assertFalse(WorkflowExecutor._terminal_success(receipt))

    def test_nested_completion_and_inspection_bound(self):
        receipt = {'ok': True, 'result': {'verified': True, 'status': 'completed'}}
        self.assertTrue(WorkflowExecutor._terminal_success(receipt))
        for _ in range(18):
            receipt = {'ok': True, 'result': receipt}
        self.assertFalse(WorkflowExecutor._terminal_success(receipt))
