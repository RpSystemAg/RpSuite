import json
from pathlib import Path
import sqlite3
import sys
import tempfile
import unittest
sys.path.insert(0,str(Path(__file__).resolve().parents[2]/'tools'))
import qa_functional_plan as f

class FunctionalPlanTests(unittest.TestCase):
    def setUp(self):
        self.db=sqlite3.connect(':memory:')
        self.addCleanup(self.db.close)
        self.db.executescript("""
        CREATE TABLE inventory(key,kind,role,contract_ref,definition);
        CREATE TABLE contract(key,definition);
        CREATE TABLE workflow(id,definition);
        CREATE TABLE phase(workflow_id,ordinal,definition);
        """)
        cap={'id':'fixture.cap','executor':'fixture','execution_chain':['native']}
        phase={'id':'p01','executor_kind':'capability','capability':'fixture.cap','arguments':{'value':'a'}}
        self.phase=phase
        self.db.execute('INSERT INTO contract VALUES(?,?)',('cap:fixture',json.dumps({'input_schema':{'type':'object'}})))
        self.db.execute('INSERT INTO inventory VALUES(?,?,?,?,?)',('capabilities|fixture.cap','capabilities','execute','cap:fixture',json.dumps(cap)))
        for wf in ('one','two'):
            self.db.execute('INSERT INTO inventory VALUES(?,?,?,?,?)',('workflows|'+wf,'workflows','orchestrate',None,json.dumps({'id':wf})))
            self.db.execute('INSERT INTO workflow VALUES(?,?)',(wf,json.dumps({'phases':[phase],'input_schema':{},'execution_mode':'durable'})))
            self.db.execute('INSERT INTO phase VALUES(?,?,?)',(wf,0,json.dumps(phase)))
    def test_grouping_preserves_each_occurrence(self):
        rows,s=f.plan(self.db)
        self.assertEqual((s['operations'],s['workflows'],s['phases'],s['phase_targets'],s['distinct_phase_signatures']),(3,2,2,1,1))
        self.assertEqual(len({x['key'] for x in rows}),5)
        self.assertNotEqual(rows[-1]['key'],rows[-2]['key'])
        with tempfile.TemporaryDirectory() as tmp:
            out=Path(tmp);self.assertEqual(f.write(self.db,out),f.verify(self.db,out))
            p=out/'functional-plan.jsonl';p.write_text(p.read_text(encoding='utf-8').replace('fixture.cap','fake.cap',1),encoding='utf-8')
            with self.assertRaises(ValueError):f.verify(self.db,out)
    def test_phase_identity_duplicate_or_missing_refused(self):
        with tempfile.TemporaryDirectory() as tmp:
            p=Path(tmp)/'proof.log'
            rows=[{'workflow':wf,'ordinal':0,'phase_id':'p01','kind':'capability','name':'fixture.cap'} for wf in ('one','two')]
            def save(items):p.write_text(''.join('QA_PHASE_COMPILED '+json.dumps(x)+'\n' for x in items),encoding='utf-8')
            save(rows);self.assertEqual(len(f.verify_compiler_log(self.db,p)),2)
            for bad in (rows[:1],rows+rows[:1],[dict(rows[0],name='wrong'),rows[1]]):
                save(bad)
                with self.assertRaises(ValueError):f.verify_compiler_log(self.db,p)
    def test_unbound_target_refused(self):
        self.db.execute("DELETE FROM inventory WHERE kind='capabilities'")
        with self.assertRaises(ValueError):f.plan(self.db)
if __name__=='__main__':unittest.main()
