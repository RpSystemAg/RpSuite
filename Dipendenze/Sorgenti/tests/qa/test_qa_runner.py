import hashlib
from contextlib import closing
import sqlite3
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
import qa_runner


class RunnerTest(unittest.TestCase):
    def setUp(self):
        state = tempfile.TemporaryDirectory()
        self.addCleanup(state.cleanup)
        self.state = Path(state.name)
        self.marker = self.state / "effects.txt"
        command = (
            f"from pathlib import Path; p = Path({str(self.marker)!r}); "
            "p.write_text((p.read_text() if p.exists() else '') + 'x'); print('verified fixture')"
        )
        self.task = qa_runner.Case("fixture", "wordpress", (sys.executable, "-c", command), 15)
        qa_runner.initialize(self.state)

    def execute(self, key="a", retry_failed=False, task=None):
        return qa_runner.execute_case(self.state, key, task or self.task, retry_failed)

    def receipts(self):
        with closing(sqlite3.connect(self.state / "receipts.sqlite3")) as db:
            return db.execute("SELECT status FROM attempts ORDER BY id").fetchall()

    def test_receipt_skips_replay_and_new_inputs_execute(self):
        self.assertEqual(self.execute(), "PASS")
        self.assertEqual(self.execute(), "CACHED")
        self.assertEqual(self.execute("b"), "PASS")
        self.assertEqual(self.marker.read_text(), "xx")
        self.assertEqual(self.receipts(), [("PASS",), ("PASS",)])

    def test_tampered_log_invalidates_cache(self):
        self.assertEqual(self.execute(), "PASS")
        receipt = qa_runner.latest(self.state, "a", self.task.name)
        receipt_log = self.state / receipt["log"]
        self.assertEqual(hashlib.sha256(receipt_log.read_bytes()).hexdigest(), receipt["sha256"])
        receipt_log.write_text("changed")
        self.assertEqual(self.execute(), "PASS")
        self.assertEqual(self.marker.read_text(), "xx")

    def test_case_lock_blocks_duplicates(self):
        with qa_runner.lease(qa_runner.case_lock(self.state, "a", self.task.name)):
            self.assertEqual(self.execute(), "BUSY")
        self.assertFalse(self.marker.exists())
        self.assertEqual(self.execute(), "PASS")

    def test_failure_retained_until_explicit_retry(self):
        failure = qa_runner.Case(self.task.name, "wordpress",
                                 (sys.executable, "-c", "raise SystemExit(4)"), 15)
        self.assertEqual(self.execute(task=failure), "FAIL")
        self.assertEqual(self.execute(task=failure), "FAIL")
        self.assertEqual(self.receipts(), [("FAIL",)])
        self.assertEqual(self.execute(task=failure, retry_failed=True), "FAIL")
        self.assertEqual(self.receipts(), [("FAIL",), ("FAIL",)])

    def test_interrupted_attempt_remains_in_history(self):
        qa_runner.record_start(self.state, "a", self.task.name)
        self.assertEqual(self.execute(), "PASS")
        self.assertEqual(self.receipts(), [("INTERRUPTED",), ("PASS",)])

    def test_missing_tool_and_timeout_have_distinct_terminal_status(self):
        absent = qa_runner.Case("missing", "wordpress", (str(self.state / "absent"),), 15)
        slow = qa_runner.Case("slow", "wordpress",
                              (sys.executable, "-c", "import time; time.sleep(5)"), 0.1)
        self.assertEqual(self.execute(task=absent), "BLOCKED")
        self.assertEqual(self.execute(task=slow), "TIMEOUT")
        self.assertEqual(self.receipts(), [("BLOCKED",), ("TIMEOUT",)])

    def test_skipped_fixture_not_reported_as_full_pass(self):
        child = "import unittest; C=type('C',(unittest.TestCase,),{'test_skip': unittest.skip('fixture')(lambda self:None)}); unittest.main(defaultTest='C')"
        task = qa_runner.Case("skip", "wordpress", (sys.executable, "-c", child), 15)
        self.assertEqual(self.execute(task=task), "PASS_WITH_SKIPS")
        self.assertEqual(self.execute(task=task), "CACHED_WITH_SKIPS")
        self.assertEqual(qa_runner.latest(self.state, "a", task.name)["skips"], 1)

    def test_receipt_rejects_nonzero_exit_and_path_escape(self):
        self.assertEqual(self.execute(), "PASS")
        receipt = qa_runner.latest(self.state, "a", self.task.name)
        self.assertFalse(qa_runner.reusable(self.state, dict(receipt, exit_code=1)))
        self.assertFalse(qa_runner.reusable(self.state, dict(receipt, log="../outside.log")))

    def test_fixture_environment_does_not_inherit_secret(self):
        from unittest.mock import patch
        with patch.dict(qa_runner.os.environ, {"GITHUB_TOKEN": "fixture-secret", "OPENAI_API_KEY": "fixture-key"}):
            env = qa_runner.fixture_env()
            self.assertNotIn("GITHUB_TOKEN", env)
            self.assertNotIn("OPENAI_API_KEY", env)
            self.assertIn("PATH", env)

    def test_catalog_reuses_existing_fixture_entry_points(self):
        cases = qa_runner.catalog()
        self.assertEqual(len({case.name for case in cases}), len(cases))
        self.assertIn("retired-compiler", {case.name for case in cases})
        for case in cases:
            scripts = [arg for arg in case.argv if arg.endswith((".php", ".py", ".mjs"))]
            for script in scripts:
                self.assertTrue((qa_runner.ROOT / script).is_file(), (case.name, script))

    def test_retired_supervisor_is_not_required(self):
        from unittest.mock import patch
        self.assertNotIn("PYTHONPATH", qa_runner.fixture_env())
        self.assertNotIn("windows", qa_runner.SCOPE_PATHS)
        with patch.object(qa_runner.os, "name", "nt"), open(self.state / "fixture.log", "wb") as stream:
            with self.assertRaisesRegex(OSError, "POSIX QA host"):
                qa_runner.run_fixture(self.task, {}, stream)


if __name__ == "__main__":
    unittest.main()
