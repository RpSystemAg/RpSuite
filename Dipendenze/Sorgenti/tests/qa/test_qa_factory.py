import hashlib
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch
from zipfile import ZipFile

sys.path.insert(0,str(Path(__file__).resolve().parents[2]/"tools"))
import qa_factory as q

class FactoryTests(unittest.TestCase):
    def test_exact_upstream_manifest_and_tamper(self):
        with tempfile.TemporaryDirectory() as d:
            base=Path(d)
            data=b"fixture"
            manifest={"a.php":{"sha256":hashlib.sha256(data).hexdigest()}}
            spec={"key":"files","count":1,"algorithm":"sha256","manifest_sha256":hashlib.sha256(q.canonical(manifest)).hexdigest()}
            (base/"m.json").write_text(json.dumps({"files":manifest}))
            for name,value,ok in (("good",data,True),("bad",b"modified",False)):
                with ZipFile(base/(name+".zip"),"w") as z:
                    z.writestr("root/a.php",value)
                if ok:
                    self.assertEqual(q.verify_upstream(base/(name+".zip"),base/"m.json","root",spec),1)
                else:
                    with self.assertRaises(ValueError):
                        q.verify_upstream(base/(name+".zip"),base/"m.json","root",spec)
    def test_zip_traversal_and_extra(self):
        with tempfile.TemporaryDirectory() as d:
            zpath=Path(d)/"z.zip"
            with ZipFile(zpath,"w") as z:z.writestr("root/../escape",b"no")
            with ZipFile(zpath) as z:
                with self.assertRaises(ValueError):q.entries(z,"root")
    def test_evidence_false_is_not_success(self):
        with tempfile.TemporaryDirectory() as d:
            f=Path(d)/"t.log"
            f.write_text('PASS synthetic\nOBSERVATION {"op":"x","stage":"read","pass":false}\n')
            counts,failed,subjects=q.observations(f)
            self.assertEqual(counts,{"PASS":1,"OBSERVATION":1})
            self.assertEqual(failed,["x"])
            self.assertEqual(subjects,["x"])
    def test_source_tree_digest_binds_paths_and_content(self):
        with tempfile.TemporaryDirectory() as d:
            root=Path(d)/"plugin"
            root.mkdir()
            file=root/"main.php"
            file.write_text("<?php echo 1;\n")
            first=q.source_tree_record(root)
            self.assertEqual(first["files"],1)
            file.rename(root/"renamed.php")
            self.assertNotEqual(first["sha256"],q.source_tree_record(root)["sha256"])
            file=root/"renamed.php"
            file.write_text("<?php echo 2;\n")
            self.assertNotEqual(first["sha256"],q.source_tree_record(root)["sha256"])
    def test_merge_requires_every_group_and_exact_phase(self):
        with tempfile.TemporaryDirectory() as d,patch.object(q,"head",return_value="test-commit"):
            base=Path(d)
            art=base/"artifacts"
            for group in q.GROUPS:
                p=art/("factory-"+group)
                p.mkdir(parents=True)
                phases={}
                for label in q.expected_phases(group):
                    log=p/(label+".log");log.write_text("PASS oracle\n")
                    counts,failed,subjects=q.observations(log)
                    phases[label]={"exit":0,"log":log.name,"sha256":q.sha(log),"markers":counts,"failed_observations":failed,"subjects":subjects}
                q.save(p/"report.json",{"source":"test-commit","scope":q.SCOPE,"group":group,"input_sha256":"a","source_tree_sha256":"b","phases":phases,"http_ports_closed":True,"status":"SCOPED_PASS"})
            self.assertEqual(q.merge(art,base/"good.json"),0)
            p=art/"factory-contacts"/"guard.log"
            p.write_text("PASS altered log\n")
            self.assertEqual(q.merge(art,base/"bad.json"),1)
            self.assertEqual(json.loads((base/"bad.json").read_text())["groups_passed"],len(q.GROUPS)-1)
            (art/"factory-data"/"report.json").unlink()
            self.assertEqual(q.merge(art,base/"missing.json"),1)
    def test_groups_reference_existing_tests(self):
        for group,tests in q.GROUPS.items():
            for name,phases in tests:
                self.assertTrue((q.ROOT/"tests/integration"/name).is_file())
                if phases:self.assertEqual(phases[-1],"cleanup")

if __name__=="__main__":
    unittest.main()
