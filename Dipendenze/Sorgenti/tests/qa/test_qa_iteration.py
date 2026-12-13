import importlib.util
import json
import subprocess
import sys
from tempfile import TemporaryDirectory
from unittest.mock import patch
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))

class IterationTests(unittest.TestCase):
    def setUp(self):
        spec = importlib.util.find_spec("qa_iteration")
        self.assertIsNotNone(spec, "QA Factory has no iteration planner")
        self.q = __import__("qa_iteration")
        self.parent = "a" * 40
        self.head = "b" * 40
        self.ref = "RpConnectorSystem"

    def test_official_full_includes_all_groups_even_for_leaf_change(self):
        result = self.q.plan(self.ref, self.head, [self.parent],
                             ["tests/integration/test-shadow-routing-wave9.php"])
        self.assertEqual(result["mode"], "full")
        self.assertEqual(result["wordpress"], list(self.q.WP_GROUPS))
        self.assertEqual([x["group"] for x in result["system"]], list(self.q.SYSTEM_GROUPS))
        self.assertTrue(result["release_eligible"])

    def test_all_other_refs_rejected(self):
        for ref in ("main", "rpsuite-build-abc", "rpsuite-iteration-invalid", "refs/tags/example", ""):
            with self.subTest(ref=ref), self.assertRaises(ValueError):
                self.q.plan(ref, self.head, [self.parent], ["tests/integration/test-shadow-routing-wave9.php"])

    def test_scope_and_job_states_cannot_be_forged_by_empty_or_duplicate_list(self):
        for value in ("[]", '["routing", "routing"]', '["unknown"]', '"routing"'):
            with self.subTest(value=value), self.assertRaises(ValueError):
                self.q.group_subset(value, self.q.WP_GROUPS)
        self.assertEqual(self.q.group_subset('["routing"]', self.q.WP_GROUPS), ("routing",))
        self.assertFalse(self.q.gate_ok("targeted", True, False, "success", "skipped"))
        self.assertFalse(self.q.gate_ok("targeted", True, False, "success", "skipped", iteration=True))
        self.assertFalse(self.q.gate_ok("full", True, False, "success", "skipped"))
        self.assertTrue(self.q.gate_ok("full", True, True, "success", "success"))
        self.assertFalse(self.q.gate_ok("full", True, True, "success", "success", postgres_result="skipped"))
        self.assertFalse(self.q.gate_ok("full", True, True, "success", "success", iteration=True))

    def test_planner_binds_exact_commit_and_writes_complete_matrix(self):
        with TemporaryDirectory() as d:
            root = Path(d)
            output, report = root / "outputs", root / "report.json"
            with patch.object(self.q, "git", return_value=self.head.encode()):
                self.q.write_plan(self.ref, output, report)
            result = json.loads(report.read_text())
            self.assertEqual(result["source"], self.head)
            self.assertEqual(result["wordpress"], list(self.q.WP_GROUPS))
            self.assertEqual([x["group"] for x in result["system"]], list(self.q.SYSTEM_GROUPS))
            self.assertIn("want_wp=true", output.read_text())
            self.assertIn("want_system=true", output.read_text())

    def test_fixture_catalog_matches_full_matrices(self):
        import qa_factory, qa_system
        self.assertEqual(tuple(qa_factory.GROUPS), self.q.WP_GROUPS)
        self.assertEqual(tuple(qa_system.GROUPS), self.q.SYSTEM_GROUPS)
        for group, fixtures in qa_factory.GROUPS.items():
            for name, _ in fixtures:
                self.assertEqual(self.q.LEAF["tests/integration/" + name], ("wordpress", group))
