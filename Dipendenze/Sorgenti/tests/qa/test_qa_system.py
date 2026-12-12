import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0,str(Path(__file__).resolve().parents[2]/"tools"))
import qa_system as q
import qa_runner

class SystemTests(unittest.TestCase):
    def test_all_registered_cases_assigned_once(self):
        groups=q.assignment()
        names=[n for group in groups.values() for n in group]
        self.assertEqual(len(names),len(set(names)))
        self.assertEqual(set(names),{c.name for c in qa_runner.catalog()})
        self.assertEqual(set(groups),set(q.GROUPS))
        for group in q.GROUPS:
            self.assertTrue(groups[group] or q.EXTRAS.get(group))
    def test_missing_group_blocks_acceptance(self):
        with tempfile.TemporaryDirectory() as d,patch.object(q.factory,"head",return_value="test-commit"):
            base=Path(d)
            self.assertEqual(q.merge(base,base/"summary.json"),1)
            r=json.loads((base/"summary.json").read_text())
            self.assertEqual(r["groups_passed"],0)
            self.assertEqual(r["product_gate"],"BLOCKED")
            self.assertEqual(len(r["errors"]),len(q.GROUPS))
    def test_wrong_report_identity_or_missing_case_rejected(self):
        with tempfile.TemporaryDirectory() as d,patch.object(q.factory,"head",return_value="test-commit"):
            base=Path(d)
            for commit in ("wrong-commit","test-commit"):
                (base/"report.json").write_text(json.dumps({"source":commit,"group":"security","scope":q.SCOPE,"cases":{},"extras":{},"status":"SCOPED_PASS"}))
                with self.assertRaises(ValueError):q.check_report(base,"security")
if __name__=="__main__":
    unittest.main()
