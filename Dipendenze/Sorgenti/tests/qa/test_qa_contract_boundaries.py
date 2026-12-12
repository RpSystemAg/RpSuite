import json
from pathlib import Path
import sqlite3
import tempfile
import unittest
import sys
sys.path.insert(0,str(Path(__file__).resolve().parents[2]/'tools'))
import qa_contract_boundaries as q

class BoundaryTests(unittest.TestCase):
    def test_exact_membership_and_independent_expected_values(self):
        schema={'type':'object','required':['sku'],'additionalProperties':False,'properties':{'sku':{'type':'string'}}}
        db=sqlite3.connect(':memory:');db.execute('CREATE TABLE contract(key,definition)')
        db.executemany('INSERT INTO contract VALUES(?,?)',[(k,json.dumps({'input_schema':schema})) for k in ('a','b')])
        h=q.sha(schema);checks={name:{'expected':expected,'actual':expected,'exact':exact,'pass':True} for name,_,expected,exact in q.plan(schema)}
        with tempfile.TemporaryDirectory() as temp:
            p=Path(temp)/'proof.log'
            proof={'schema':h,'checks':checks,'pass':True}
            members=['CONTRACT_BOUNDARY '+json.dumps({'contract':k,'schema':h}) for k in ('a','b')]
            def write():p.write_text('SCHEMA_BOUNDARY '+json.dumps(proof)+'\n'+'\n'.join(members)+'\n',encoding='utf-8')
            write();self.assertEqual(q.verify_log(db,p),{'a':h,'b':h})
            members.pop();write()
            with self.assertRaises(ValueError):q.verify_log(db,p)
            members.append('CONTRACT_BOUNDARY '+json.dumps({'contract':'b','schema':h}));checks['wrong-root']['actual']=[];write()
            with self.assertRaises(ValueError):q.verify_log(db,p)
        db.close()
if __name__=='__main__':unittest.main()
