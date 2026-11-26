import unittest

from rp_local_agent.workflow_executor import WorkflowExecutor


class WorkflowReceiptTests(unittest.TestCase):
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
