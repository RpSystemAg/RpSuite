import json
from pathlib import Path
import sqlite3
import sys
import tempfile
import unittest
from unittest.mock import patch
sys.path.insert(0,str(Path(__file__).resolve().parents[2]/'tools'))
import qa_full_system as q

class FullSystemTests(unittest.TestCase):
    def test_components_and_every_file_in_denominator(self):
        for path,component in [('apps/chrome/service-worker.js','chrome'),
            ('integrations/chatgpt/rpconnector/skills/rpconnector-setup/SKILL.md','rpconnector'),
            ('tools/configure_chatgpt.py','rpconnector'),
            ('apps/wordpress/rpsuite-unified-control/example.php','wordpress')]:
            self.assertEqual(q.classify(path)[0],component)
        db=sqlite3.connect(':memory:')
        db.executescript('CREATE TABLE inventory(key,kind,role); CREATE TABLE phase(workflow_id,ordinal); CREATE TABLE contract(key,definition);')
        db.execute("INSERT INTO inventory VALUES('browser_action_shadow|x','browser_action_shadow','contract')")
        db.execute("INSERT INTO phase VALUES('wf',0)")
        db.execute("INSERT INTO contract VALUES('contract-x','{}')")
        rows=list(q.required_obligations(db,[dict(path='apps/chrome/a.js',kind='code',component='chrome')]))
        keys={x[0]:x[3] for x in rows}
        self.assertIn('file:apps/chrome/a.js',keys)
        self.assertIn('code:apps/chrome/a.js',keys)
        self.assertIn('owner-effect',keys['operation:browser_action_shadow|x'])
        self.assertEqual(keys['contract-boundary:contract-x'],('root-validator-boundaries',))
        self.assertIn('independent-oracle',keys['phase:wf:0'])
        self.assertIn('interface:acceptance-chatgpt',keys)
        for retired in ('local-native-auth','wp-local','local-filesystem','local-recovery','chrome-native'):
            self.assertNotIn('interface:'+retired,keys)
        self.assertIn('interface:release-installation',keys)
        self.assertIn('interface:connector-skills',keys)
        self.assertEqual(keys['interface:resident-browser-autonomy'],('canonical-no-wordpress-job-and-artifact','wordpress-operation-fails-in-isolation','inflight-and-new-browser-job-through-wordpress-outage','client-isolation-and-lease-recovery'))
        self.assertFalse(q.confirmed_rule('interface:resident-browser-autonomy',{},Path('.'),keys['interface:resident-browser-autonomy']))
    def test_chrome_fixture_proofs_cover_every_reviewed_scenario(self):
        from qa_chrome_extended import names, INTERFACES
        rules = q.reviewed_rules()
        for mode, checks in names().items():
            with self.subTest(mode=mode):
                proofs = rules['interface:'+INTERFACES[mode]]['proofs']
                self.assertEqual([p['check'] for p in proofs], checks)
                for proof in proofs:
                    self.assertEqual(proof, dict(check=proof['check'], kind='system-extra',
                        group='browser-real', case='chrome-extended', oracle='real-isolated-mv3-'+mode))
    def test_lcov_union_keeps_missed_lines_branches_and_functions(self):
        with tempfile.TemporaryDirectory() as temp:
            path=Path(temp)/'test.info'
            path.write_text('SF:apps/chrome/a.js\nFN:1,foo\nFNDA:0,foo\nDA:1,0\nDA:2,2\nBRDA:1,0,0,-\nBRDA:1,0,1,1\nend_of_record\n')
            m={};q.lcov(path,m)
            self.assertEqual(q.metric_status(m['apps/chrome/a.js']),{'lines':{'hit':1,'total':2},'branches':{'hit':1,'total':2},'functions':{'hit':0,'total':1}})
            q.union(m['apps/chrome/a.js'],{'lines':{'1':1}})
            self.assertEqual(q.metric_status(m['apps/chrome/a.js'])['lines']['hit'],2)
    def test_no_proof_for_missing_log_and_no_scope_promotion(self):
        with tempfile.TemporaryDirectory() as temp:
            self.assertFalse(q.confirmed_rule('interface:connector-portable',{},Path(temp)))
            self.assertFalse(q.confirmed_rule('interface:acceptance-chatgpt',{},Path(temp)))
            self.assertFalse(q.confirmed_rule('operation:commands|x',{},Path(temp)))
    def test_invalid_metric_and_path_rejected(self):
        self.assertIsNone(q.canon_path('../escape.js'))
        self.assertIsNone(q.canon_path('C:/escape.js'))
        with self.assertRaises(ValueError):q.union(q.empty_metrics(),{'lines':{'1':2}})
    def test_partial_or_stale_audit_not_acceptable(self):
        with tempfile.TemporaryDirectory() as temp:
            path=Path(temp)
            q.save(path/'summary.json',{'source':'a'*40,'mode':'local-inventory'})
            with patch.object(q,'source',return_value='a'*40),self.assertRaises(ValueError):
                q.verify(path,'a'*40)
if __name__=='__main__':unittest.main()
