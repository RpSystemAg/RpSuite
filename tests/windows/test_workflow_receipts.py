import hashlib
import hmac
import json
from pathlib import Path
from tempfile import TemporaryDirectory
from time import sleep, time
import unittest
from unittest.mock import patch
from urllib.request import Request, urlopen
from uuid import uuid4

from rp_local_agent import local_effect
from rp_local_agent.api import Api
from rp_local_agent.db import Database
from rp_local_agent.dispatcher import Dispatcher
from rp_local_agent.fs_provider import FilesystemProvider
from rp_local_agent.path_policy import RootPolicy
from rp_local_agent.registry_provider import SkillWorkflowRegistry
from rp_local_agent.supervisor import DurableObjectiveSupervisor
from rp_local_agent.task_store import LocalTaskStore
from rp_local_agent.workflow_executor import WorkflowExecutor, WorkflowExecutionError


class WorkflowReceiptTests(unittest.TestCase):
    def test_signed_local_http_registry_returns_verified_retries(self):
        with TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'sample.txt'
            source.write_bytes(b'local HTTP workflow evidence')
            db = Database(root / 'state.sqlite3')
            supervisor = DurableObjectiveSupervisor(db)
            registry = SkillWorkflowRegistry(db)
            dispatcher = Dispatcher(FilesystemProvider(RootPolicy((root,))), None, None, None, registry)
            dispatcher.workflow_executor = WorkflowExecutor(registry, supervisor, dispatcher)
            tasks = LocalTaskStore(db)
            credential = tasks.pair_device(tasks.issue_pairing_code(), 'isolated HTTP fixture', {'localTaskExecutor':True})['session_token']
            api = Api('127.0.0.1', 0, tasks, None, dispatcher, supervisor, None, None, None)
            try:
                port = api.start().server_address[1]
                route = '/agent/execute'

                def execute(opcode, arguments, objective_id, key):
                    body = json.dumps({'opcode':opcode, 'arguments':arguments, 'objective_id':objective_id,
                                       'idempotency_key':key}).encode()
                    timestamp, nonce = str(int(time())), uuid4().hex
                    canonical = '\n'.join(('POST',route,timestamp,nonce,hashlib.sha256(body).hexdigest())).encode()
                    signature = hmac.new(hashlib.sha256(credential.encode()).digest(), canonical, 'sha256').hexdigest()
                    request = Request(f'http://127.0.0.1:{port}{route}', data=body, headers={
                        'Content-Type':'application/json', 'X-RP-Session-Token':credential,
                        'X-RP-Timestamp':timestamp, 'X-RP-Nonce':nonce, 'X-RP-Signature':signature,
                    })
                    with urlopen(request, timeout=5) as response:
                        result = json.load(response)
                    self.assertTrue(result['ok'], result)
                    return result

                manifest = {'id':'first', 'version':'1', 'steps':[
                    {'opcode':'local.fs.hash', 'arguments':{'path':str(source)}},
                ]}
                args = {'workflow_id':manifest['id']}
                execute('workflow.register', {'manifest':manifest}, 'registry', 'register')
                plan = execute('workflow.plan', args, 'registry', 'plan')['result']
                self.assertEqual(len(plan['subtasks']), 1)
                objective = plan['objective_id']
                result = execute('workflow.execute', args, objective, 'execute')['result']
                self.assertEqual(result['results'][0]['steps'][0]['digest'], hashlib.sha256(source.read_bytes()).hexdigest())
                retry = execute('workflow.execute', args, objective, 'execute')
                self.assertTrue(retry['deduplicated'])
                self.assertFalse(retry['delivery_attempted'])
                self.assertEqual(retry['result'], result)
                self.assertEqual(execute('workflow.delete', args, 'registry', 'delete')['result']['deleted'], 1)
                self.assertIsNone(registry.get('workflow', manifest['id']))

                claim = supervisor.claim
                readback = local_effect.readback

                def short_claim(operation, worker, lease_seconds):
                    return claim(operation, worker, 3)

                def slow_readback(*args):
                    sleep(3.2)
                    return readback(*args)

                api.operation_lease_seconds = 3
                api.operation_heartbeat_interval = 0.1
                with patch.object(supervisor, 'claim', side_effect=short_claim), \
                        patch.object(local_effect, 'readback', side_effect=slow_readback):
                    appended = execute('local.fs.append', {'path': str(source), 'data': ' resumed'}, 'lease', 'append')
                self.assertEqual(source.read_bytes(), b'local HTTP workflow evidence resumed')
                retried = execute('local.fs.append', {'path': str(source), 'data': ' resumed'}, 'lease', 'append')
                self.assertTrue(retried['deduplicated'])
                self.assertEqual(retried['operation_id'], appended['operation_id'])
                self.assertEqual(source.read_bytes(), b'local HTTP workflow evidence resumed')
            finally:
                api.stop()
                db.close_all()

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

    def test_real_append_workflow_requires_hash_and_never_repeats(self):
        for good in (True, False):
            with self.subTest(good=good), TemporaryDirectory() as directory:
                root=Path(directory)
                path=root/'sample.txt'
                path.write_bytes(b'created')
                db=Database(root/'state.sqlite3')
                try:
                    registry=SkillWorkflowRegistry(db)
                    dispatcher=Dispatcher(FilesystemProvider(RootPolicy((root,))), None, None, None, registry)
                    dispatcher.workflow_executor=WorkflowExecutor(registry, DurableObjectiveSupervisor(db), dispatcher)
                    expected=hashlib.sha256(b'created!' if good else b'wrong').hexdigest()
                    dispatcher.execute('workflow.register', {'manifest':{'id':'append','version':'1','steps':[
                        {'opcode':'local.fs.append','arguments':{'path':str(path),'data':'!'},
                         'verification':{'opcode':'local.fs.hash','arguments':{'path':str(path)},'expect':{'digest':expected}}}]}})
                    plan=dispatcher.execute('workflow.plan',{'workflow_id':'append'})
                    identity={'workflow_id':'append','objective_id':plan['objective_id']}
                    if good:
                        result=dispatcher.execute('workflow.execute',identity)
                        self.assertTrue(result['ok'])
                        self.assertEqual(dispatcher.execute('workflow.resume',identity),result)
                    else:
                        with self.assertRaises(WorkflowExecutionError):
                            dispatcher.execute('workflow.execute',identity)
                        self.assertEqual(path.read_bytes(),b'created!')
                        with self.assertRaises(WorkflowExecutionError):
                            dispatcher.execute('workflow.resume',identity)
                    self.assertEqual(path.read_bytes(),b'created!')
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
