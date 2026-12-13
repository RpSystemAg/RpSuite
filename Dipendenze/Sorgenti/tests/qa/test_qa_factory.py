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
    def test_canonical_package_record_binds_source_and_exact_archive(self):
        with tempfile.TemporaryDirectory() as d:
            source=Path(d)/"RELEASE-SOURCE.txt"
            source.write_text("a"*40+"\n")
            package=Path(d)/"RpSuite-WordPress.zip"
            plugin=Path(d)/"plugin"
            files={"main.php":b"<?php echo 1;\n"}
            with patch.object(q,"RELEASE_SOURCE",source),patch.object(q,"PACKAGE_ARCHIVE",package),\
                 patch.object(q,"PLUGIN_SOURCE",plugin),patch.object(q,"load_component",return_value=(files,"1")),\
                 patch.object(q,"verify_archive") as verify,patch.object(q,"sha",return_value="b"*64):
                record=q.canonical_package_record()
            self.assertEqual(record,{"path":"RpSuite-WordPress.zip","source":"a"*40,"sha256":"b"*64})
            verify.assert_called_once_with(package,{"rpsuite-unified-control/main.php":files["main.php"]})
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
                q.save(p/"report.json",{"source":"test-commit","scope":q.SCOPE,"group":group,"input_sha256":"a","package_source_sha":"c","package_sha256":"b","phases":phases,"http_ports_closed":True,"status":"SCOPED_PASS"})
            self.assertEqual(q.merge(art,base/"good.json"),0)
            summary=json.loads((base/"good.json").read_text())
            self.assertEqual(summary["package_source_sha"],"c")
            self.assertEqual(summary["package_sha256"],"b")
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
