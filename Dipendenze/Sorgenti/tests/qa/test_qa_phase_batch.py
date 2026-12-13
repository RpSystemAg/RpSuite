import copy,hashlib,sys,unittest
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[2]/"tools"))
import qa_phase_batch as b
class PhaseBatchTests(unittest.TestCase):
    def fixture(self):
        key="phase:fixture:0";source="a"*40;cap="legacy.data-storage.files-manage.read"
        phase={"key":key,"workflow":"fixture","phase_id":"p01","name":cap,"definition_sha256":"b"*64,"scenario_signature":b.FAMILIES[cap][0]}
        token=b.sha(key.encode())[:24];path="wp-content/qa-phase-pilot-00000000-0000-4000-8000-000000000001/"+token+".txt"
        content=f"line-one\nneedle-{token}\nline-three\n";d=b.sha(content.encode());args={"path":path,"offset":0,"length":len(content)}
        data={"path":path,"content":content,"complete":True,"consistent":True,"redacted":False,"offset":0,"size":len(content),"bytes":len(content),"sha256":d,"page_sha256":d,"delivered_sha256":d}
        native={"route":"/files-manage","action":"read","provider":"wordpress_native","executed":True,"mutated":False,"verified":True,"result":data}
        row={"ok":True,"execution_id":"flow_00000000-0000-4000-8000-000000000002:p01","execution_contract_id":"fixture:p01","phase_id":"p01","name":cap,"outcome":{"evidence_present":True,"evidence_required":True},"result":{"ok":True,"terminal":True,"status":"completed","fast_path":True,"verification":{"ok":True},"result":native}}
        neg={"ok":False,"execution_id":"flow_00000000-0000-4000-8000-000000000003:p01","execution_contract_id":"fixture:p01","phase_id":"p01","name":cap,"error":{"code":"wpaib_file_missing"},"outcome":{"ok":False}}
        e={"op":key,"source":source,"phase_id":"p01","capability":cap,"definition_sha256":"b"*64,"scenario_signature":phase["scenario_signature"],"path":path,"fixture_sha256":d,"after_sha256":d,"arguments":args,"negative_arguments":dict(args,path=path+".missing"),"positive":{"ok":True,"terminal":True,"status":"completed_verified","steps_executed":1,"results":[row]},"negative":{"ok":False,"terminal":True,"status":"failed","steps_executed":1,"results":[neg]},"pass":True}
        return e,phase,source
    def test_exact_receipt(self):
        e,p,s=self.fixture();used=set();r=b.verify_event(e,p,s,used)
        self.assertEqual(len(used),2);self.assertEqual({q["check"] for q in r["proofs"]},{"execution","independent-oracle"})
        with self.assertRaises(ValueError):b.verify_event(e,p,s,used)
    def test_wrong_bytes_mutation_or_negative(self):
        e,p,s=self.fixture()
        for change in (lambda v:v.update(after_sha256="wrong"),lambda v:v.update(definition_sha256="wrong"),
            lambda v:v["positive"]["results"][0]["result"]["result"]["result"].update(content="bad"),
            lambda v:v["positive"]["results"][0]["result"]["result"].update(mutated=True),
            lambda v:v["negative"]["results"][0]["error"].update(code="required_evidence_missing"),
            lambda v:v.update(negative=v["positive"])):
            n=copy.deepcopy(e);change(n)
            with self.assertRaises(ValueError):b.verify_event(n,p,s,set())
    def test_no_pass_without_exact_fixture(self):
        e,p,s=self.fixture();e["arguments"]["path"]+="wrong"
        with self.assertRaises(ValueError):b.verify_event(e,p,s,set())
if __name__=="__main__":unittest.main()
