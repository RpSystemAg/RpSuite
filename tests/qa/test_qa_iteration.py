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
        self.ref = f"rpsuite-iteration-{self.parent}-{self.head[:12]}"

    def test_exact_leaf_selection_and_release_isolation(self):
        result = self.q.plan(self.ref, self.head, [self.parent],
                             ["tests/integration/test-shadow-routing-wave9.php"])
        self.assertEqual(result["mode"], "targeted")
        self.assertEqual(result["wordpress"], ["routing"])
        self.assertEqual(result["system"], [])
        self.assertFalse(result["release_eligible"])

    def test_unclassified_shared_paths_and_bad_identity_run_everything(self):
        cases = [(self.ref, [self.parent], ["tools/qa_runner.py"]),
                 (self.ref, [self.parent], ["unrecognised"]),
                 (self.ref, [self.parent], []),
                 (self.ref, [self.parent, "c" * 40], ["tests/windows/test_archive_effect.py"]),
                 (self.ref, ["c" * 40], ["tests/windows/test_archive_effect.py"]),
                 ("rpsuite-iteration-invalid", [self.parent], ["tests/windows/test_archive_effect.py"])]
        for ref, parents, paths in cases:
            with self.subTest(ref=ref, parents=parents, paths=paths):
                result = self.q.plan(ref, self.head, parents, paths)
                self.assertEqual(result["mode"], "fallback-full")
                self.assertEqual(result["wordpress"], list(self.q.WP_GROUPS))
                self.assertEqual([x["group"] for x in result["system"]], list(self.q.SYSTEM_GROUPS))
                self.assertFalse(result["release_eligible"])

    def test_source_full_does_not_inherit_iteration_selection(self):
        result = self.q.plan("rpsuite-build-abc", self.head, [self.parent],
                             ["tests/windows/test_archive_effect.py"])
        self.assertEqual(result["mode"], "full")
        self.assertTrue(result["release_eligible"])

    def test_scope_and_job_states_cannot_be_forged_by_empty_or_duplicate_list(self):
        for value in ("[]", '["routing", "routing"]', '["unknown"]', '"routing"'):
            with self.subTest(value=value), self.assertRaises(ValueError):
                self.q.group_subset(value, self.q.WP_GROUPS)
        self.assertEqual(self.q.group_subset('["routing"]', self.q.WP_GROUPS), ("routing",))
        self.assertFalse(self.q.gate_ok("targeted", True, False, "success", "skipped"))
        self.assertTrue(self.q.gate_ok("targeted", True, False, "success", "skipped", iteration=True, postgres_result="skipped"))
        self.assertFalse(self.q.gate_ok("targeted", True, False, "success", "failure", iteration=True, postgres_result="skipped"))
        self.assertFalse(self.q.gate_ok("full", True, False, "success", "skipped"))
        self.assertTrue(self.q.gate_ok("full", True, True, "success", "success"))
        self.assertFalse(self.q.gate_ok("full", True, True, "success", "success", postgres_result="skipped"))
        self.assertFalse(self.q.gate_ok("fallback-full", True, True, "success", "success",
                                        iteration=True, postgres_result="skipped"))
        self.assertTrue(self.q.gate_ok("fallback-full", True, True, "success", "success",
                                       iteration=True, postgres_result="success"))

    def test_planner_reads_exact_git_changes_and_writes_matrix(self):
        with TemporaryDirectory() as d:
            root = Path(d)
            def git(*args):
                return subprocess.check_output(["git", "-C", d, *args])
            git("init", "-q")
            git("config", "user.name", "RpSuite QA")
            git("config", "user.email", "qa@example.invalid")
            git("commit", "--allow-empty", "-qm", "base")
            parent = git("rev-parse", "HEAD").decode().strip()
            leaf = root / "tests/windows/test_archive_effect.py"
            leaf.parent.mkdir(parents=True)
            leaf.write_text("# independent fixture change")
            git("add", ".")
            git("commit", "-qm", "fixture")
            head = git("rev-parse", "HEAD").decode().strip()
            output, report = root / "outputs", root / "report.json"
            with patch.object(self.q, "git", side_effect=git):
                self.q.write_plan(f"rpsuite-iteration-{parent}-{head[:12]}", output, report)
            result = json.loads(report.read_text())
            self.assertEqual(result["source"], head)
            self.assertEqual(result["base"], parent)
            self.assertEqual(result["system"], [{"group":"windows","os":"windows-2025"}])
            self.assertIn("want_wp=false", output.read_text())
            self.assertIn("single_system=windows", output.read_text())
            self.assertIn("single_wp=\n", output.read_text())

    def test_fixture_catalog_matches_full_matrices(self):
        import qa_factory, qa_system
        self.assertEqual(tuple(qa_factory.GROUPS), self.q.WP_GROUPS)
        self.assertEqual(tuple(qa_system.GROUPS), self.q.SYSTEM_GROUPS)
        for group, fixtures in qa_factory.GROUPS.items():
            for name, _ in fixtures:
                self.assertEqual(self.q.LEAF["tests/integration/" + name], ("wordpress", group))
