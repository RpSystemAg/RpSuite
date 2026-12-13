import unittest
from coverage_progress import compare,work_queue,TARGET,unique_rows

def fixture(status="PARTIAL",definition="original"):
    k="phase:workflow:0"
    return {"rows":{k:{"kind":"phase","component":"workflow","required":["execution","independent-oracle"],"status":status}},
            "plan":{k:{"key":k,"target":"capability:example","scenario_signature":definition}}}

class ControlTests(unittest.TestCase):
    def test_exact_promotion(self):
        a,b=fixture(),fixture("PASS")
        self.assertEqual(compare(a,a,b)["net_functional"],1)
    def test_changed_definition_not_credit(self):
        a,b=fixture(),fixture("PASS","changed")
        self.assertEqual(compare(a,a,b)["net_functional"],0)
    def test_removed_pass_is_regression(self):
        a=fixture("PASS")
        self.assertEqual(compare(a,a,{"rows":{},"plan":{}})["net_functional"],-1)
    def test_new_key_is_not_credit(self):
        a,b=fixture(),fixture()
        b["rows"]["new"]={"status":"PASS"}
        self.assertEqual(compare(a,a,b)["new_keys"],1)
        self.assertEqual(compare(a,a,b)["net_functional"],0)
    def test_queue_not_acceptance(self):
        b,_=work_queue(fixture())
        self.assertEqual(b[0]["status"],"UNEXECUTED")
        self.assertEqual(len(b[0]["candidates"]),1)
        self.assertEqual(work_queue(fixture("PASS"))[0],[])
    def test_duplicate_rejected(self):
        with self.assertRaises(ValueError):unique_rows(b'{"key":"a"}\n{"key":"a"}')
    def test_target(self):self.assertEqual(TARGET,4236)
if __name__=="__main__":unittest.main()
