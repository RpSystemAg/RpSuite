import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch
sys.path.insert(0,str(Path(__file__).resolve().parents[2]/"tools"))
import qa_codeql_gate as g

class CodeQLGateTests(unittest.TestCase):
    def setUp(self):
        self.sha="a"*40
        self.run={"id":1,"head_sha":self.sha,"name":g.NAME,"path":g.PATH,"status":"completed",
                  "conclusion":"success","event":"push","head_branch":"RpConnectorSystem"}
        self.jobs=[{"name":"scan","status":"completed","conclusion":"success"}]
    def test_exact_run_and_newer_failure(self):
        self.assertEqual(g.verify_run(self.run,self.jobs,self.sha),1)
        latest=g.select_run([{"workflow_runs":[self.run,dict(self.run,id=2,conclusion="failure")]}],self.sha)
        with self.assertRaises(ValueError):g.verify_run(latest,self.jobs,self.sha)
        for run,jobs,sha in [(self.run,[],self.sha),(self.run,self.jobs,"b"*40),
                              (dict(self.run,status="in_progress"),self.jobs,self.sha),
                              (dict(self.run,path="other.yml"),self.jobs,self.sha),
                              (self.run,[dict(self.jobs[0],conclusion="skipped")],self.sha)]:
            with self.assertRaises(ValueError):g.verify_run(run,jobs,sha)
    def test_other_refs_rejected(self):
        for ref in ("main", "rpsuite-qa-security-test", "rpsuite-build-test"):
            with self.assertRaises(ValueError):
                g.select_run([{"workflow_runs":[dict(self.run,head_branch=ref)]}],self.sha)
    def test_findings_not_suppressed_and_malformed_scan_denied(self):
        with tempfile.TemporaryDirectory() as d,patch("qa_codeql_gate.sp.check_output",return_value=self.sha):
            path=Path(d);sarif=path/"javascript.sarif"
            with self.assertRaises(ValueError):g.collect(path,self.sha)
            data={"version":"2.1.0","runs":[{"tool":{"driver":{"name":"CodeQL"}},"results":[]}]}
            def save():sarif.write_text(json.dumps(data),encoding="utf-8")
            save();self.assertEqual(g.collect(path,self.sha)["findings"],0)
            data["runs"][0]["results"]=[{"ruleId":"js/path-injection","suppressions":[{"kind":"inSource"}]}]
            save();self.assertEqual(g.collect(path,self.sha)["findings"],1)
            data["runs"][0]["invocations"]=[{"executionSuccessful":False}]
            save()
            with self.assertRaises(ValueError):g.collect(path,self.sha)
            data["runs"][0].pop("invocations");data["runs"][0].pop("results")
            save()
            with self.assertRaises(ValueError):g.collect(path,self.sha)

if __name__=="__main__":unittest.main()
