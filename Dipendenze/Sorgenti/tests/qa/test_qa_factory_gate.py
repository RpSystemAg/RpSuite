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
                  "event":"push","head_branch":"RpConnectorSystem"}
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

    def test_full_coverage_cannot_be_waived(self):
        from unittest.mock import patch
        with patch("qa_full_system.verify", side_effect=ValueError("full operational coverage BLOCKED")):
            with self.assertRaises(ValueError):
                g.check_coverage(Path("."), self.sha)

    def test_summary_binds_canonical_package_to_release_source_and_qa_run(self):
        run_sha="b"*40
        summary={"source":run_sha,"package_source_sha":self.sha,"package_sha256":"c"*64,
                 "status":"SCOPED_PASS","groups_passed":26,"groups_required":26,"errors":[]}
        g.verify_package_identity(summary,self.sha,run_sha)
        for field,value in (("source",self.sha),("package_source_sha","d"*40),
                            ("package_sha256","invalid"),("groups_passed",25),("status","FAIL")):
            broken=dict(summary,**{field:value})
            with self.assertRaises(ValueError):
                g.verify_package_identity(broken,self.sha,run_sha)

    def test_all_nonofficial_refs_rejected(self):
        for ref in ("main", "rpsuite-build-test", "rpsuite-qa-factory-test", "rpsuite-iteration-test"):
            with self.assertRaises(ValueError):
                g.verify(dict(self.run, head_branch=ref), self.jobs, self.sha)
        self.assertEqual(g.verify(dict(self.run, event="workflow_dispatch"), self.jobs, self.sha), 1)


if __name__ == "__main__":
    unittest.main()
