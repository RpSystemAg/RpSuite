import sys
import unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[2]/"tools"))
import qa_factory_gate as g

class GateTests(unittest.TestCase):
    def setUp(self):
        self.sha="a"*40
        self.run={"id":1,"head_sha":self.sha,"name":"QA Factory","path":g.PATH,
                  "status":"completed","conclusion":"success",
                  "event":"push","head_branch":"rpsuite-qa-factory-abc"}
        self.jobs=[{"name":n,"status":"completed","conclusion":"success"}
                   for n in sorted(g.REQUIRED)]
    def test_exact(self):
        self.assertEqual(g.verify(self.run,self.jobs,self.sha),1)
    def test_newest_failure_blocks_old(self):
        failed=dict(self.run,id=2,conclusion="failure")
        latest=g.select_run([{"workflow_runs":[self.run,failed]}],self.sha)
        with self.assertRaises(ValueError):
            g.verify(latest,self.jobs,self.sha)
    def test_fail_closed(self):
        for run,jobs,sha in [(self.run,self.jobs[:-1],self.sha),
                             (self.run,self.jobs+self.jobs[:1],self.sha),
                             (self.run,self.jobs,"b"*40),
                             (dict(self.run,status="in_progress"),self.jobs,self.sha),
                             (self.run,[dict(self.jobs[0],conclusion="skipped")]+self.jobs[1:],self.sha)]:
            with self.assertRaises(ValueError):
                g.verify(run,jobs,sha)
    def test_unrelated_workflow_not_selected(self):
        with self.assertRaises(ValueError):
            g.select_run([{"workflow_runs":[dict(self.run,path="other.yml")]}],self.sha)

    def test_iteration_never_promotes_even_with_all_green_jobs(self):
        delta = dict(self.run, id=2, head_branch="rpsuite-iteration-example")
        self.assertEqual(g.select_run([{"workflow_runs":[self.run,delta]}],self.sha),self.run)
        with self.assertRaises(ValueError):
            g.verify(delta,self.jobs,self.sha)

    def test_missing_one_matrix_group_blocks_release(self):
        jobs = [job for job in self.jobs if job["name"] != "wordpress (routing)"]
        with self.assertRaises(ValueError):
            g.verify(self.run,jobs,self.sha)

    def test_experimental_only_waives_final_coverage_decision(self):
        import json
        from tempfile import TemporaryDirectory
        from unittest.mock import patch
        with TemporaryDirectory() as temp:
            path=Path(temp)
            summary={"source":self.sha,"mode":"full-hosted","status":"BLOCKED",
                     "measurement_errors":[],"counts":{"PASS":1,"MISSING":1}}
            def save(): (path/"summary.json").write_text(json.dumps(summary),encoding="utf-8")
            save()
            with patch("qa_full_system.verify",side_effect=ValueError("full operational coverage BLOCKED: {'PASS': 1, 'MISSING': 1}")):
                with self.assertRaises(ValueError):g.check_coverage(path,self.sha)
                self.assertEqual(g.check_coverage(path,self.sha,True),"BLOCKED_EXPERIMENTAL_EXCEPTION")
            with patch("qa_full_system.verify",side_effect=ValueError("audit digest mismatch")):
                with self.assertRaises(ValueError):g.check_coverage(path,self.sha,True)
            summary["measurement_errors"]=["broken measurement"];save()
            with self.assertRaises(ValueError):g.check_coverage(path,self.sha,True)

    def test_experimental_wrong_repo_parent_and_delta_denied(self):
        from unittest.mock import patch
        with self.assertRaises(ValueError):g.experimental_scope("wrong/repo",self.sha)
        fake=[self.sha,"tree x\nparent wrong"]
        with patch("qa_factory_gate.sp.check_output",side_effect=fake):
            with self.assertRaises(ValueError):g.experimental_scope("RpSystemAg/RpSuite",self.sha)
        fake=[self.sha,"tree x\nparent "+g.EXPERIMENTAL_PARENT,"apps/windows/agent/rp_local_agent/api.py"]
        with patch("qa_factory_gate.sp.check_output",side_effect=fake):
            with self.assertRaises(ValueError):g.experimental_scope("RpSystemAg/RpSuite",self.sha)

if __name__ == "__main__":
    unittest.main()
