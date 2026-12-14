import hashlib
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
    def test_release_checks_hashes_canonical_packages_without_staging_archives(self):
        with tempfile.TemporaryDirectory() as d:
            root=Path(d)
            dependencies=root/"Dipendenze"
            dependencies.mkdir()
            paths={
                root/"RpSuite-WordPress.zip":b"wordpress",
                root/q.CHATGPT_ARCHIVE:b"connector",
                dependencies/q.RESIDENT_GATEWAY_ARCHIVE:b"resident",
                dependencies/"RpSuite-Chrome-2.0.31.zip":b"chrome",
                dependencies/f"{q.CHROME_STORE_PREFIX}2.0.31.zip":b"webstore",
            }
            for path,data in paths.items():path.write_bytes(data)
            with patch.object(q,"REPOSITORY_ROOT",root),patch.object(q,"verify_layout") as verify:
                result=q.canonical_package_hashes()
            verify.assert_called_once_with(root)
            self.assertEqual(result,{path.name:hashlib.sha256(data).hexdigest()
                                     for path,data in paths.items()})

    def test_release_receipt_requires_all_five_canonical_package_hashes(self):
        with tempfile.TemporaryDirectory() as d:
            base=Path(d)
            log=base/"canonical-packages.log"
            log.write_text("fixture verification\n",encoding="utf-8")
            actual={
                "RpSuite-WordPress.zip":"a"*64, q.CHATGPT_ARCHIVE:"b"*64,
                q.RESIDENT_GATEWAY_ARCHIVE:"c"*64,
                "RpSuite-Chrome-2.0.31.zip":"d"*64,
                f"{q.CHROME_STORE_PREFIX}2.0.31.zip":"e"*64,
            }
            report={"source":"test-commit","scope":q.SCOPE,"group":"release","cases":{},
                    "extras":{"canonical-packages":{"exit":0,"sha256":hashlib.sha256(log.read_bytes()).hexdigest()}},
                    "status":"SCOPED_PASS","packages":actual}
            with patch.object(q.factory,"head",return_value="test-commit"),patch.object(q,"assignment",return_value={"release":[]}),patch.object(q,"canonical_package_hashes",return_value=actual):
                (base/"report.json").write_text(json.dumps(report))
                self.assertEqual(q.check_report(base,"release")["packages"],actual)
                for bad in ({k:v for k,v in actual.items() if k!=q.RESIDENT_GATEWAY_ARCHIVE},
                            dict(actual,**{q.RESIDENT_GATEWAY_ARCHIVE:"0"*64}),
                            dict(actual,**{"extra.zip":"f"*64})):
                    (base/"report.json").write_text(json.dumps(dict(report,packages=bad)))
                    with self.assertRaises(ValueError):q.check_report(base,"release")
    def test_resident_browser_both_dependency_modes_required(self):
        self.assertIn("resident-browser-no-wordpress",q.EXTRAS["browser-real"])
        self.assertIn("resident-browser-wordpress-offline",q.EXTRAS["browser-real"])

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
