import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0,str(Path(__file__).resolve().parents[2]/"tools"))
import qa_campaign
import qa_inventory

class ReliabilityTest(unittest.TestCase):
    def test_inventory_path_containment(self):
        with tempfile.TemporaryDirectory() as temp:
            with self.assertRaises(ValueError):
                qa_inventory.under(Path(temp),"../outside")
    def test_rejects_bad_shard(self):
        import gzip,hashlib
        with tempfile.TemporaryDirectory() as temp:
            base=Path(temp)
            raw=b'{"one":1}'
            compressed=gzip.compress(raw)
            (base/"one.gz").write_bytes(compressed)
            meta={"a":{"path":"one.gz","sha256":hashlib.sha256(compressed).hexdigest(),
                       "uncompressed_bytes":len(raw),"count":1}}
            self.assertEqual(qa_inventory.merge_shards(base,meta),{"one":1})
            meta["a"]["sha256"]="0"*64
            with self.assertRaises(ValueError):
                qa_inventory.merge_shards(base,meta)
    def test_skip_not_promoted(self):
        row={"case":"reliability-stale-write","status":"PASS_WITH_SKIPS","fingerprint":"f"}
        self.assertEqual(qa_campaign.evidence(Path("."),row)["status"],"PASS_WITH_SKIPS")
    def test_receipt_must_be_valid_and_have_oracle(self):
        row={"case":"reliability-stale-write","status":"PASS","fingerprint":"f","receipt":{"log":"logs/1.log"}}
        with tempfile.TemporaryDirectory() as temp:
            state=Path(temp)
            (state/"logs").mkdir()
            log=state/"logs/1.log"
            log.write_text("PASS without proof")
            with patch.object(qa_campaign.qa_runner,"reusable",return_value=False):
                self.assertEqual(qa_campaign.evidence(state,row)["status"],"INVALID_RECEIPT")
            with patch.object(qa_campaign.qa_runner,"reusable",return_value=True):
                self.assertEqual(qa_campaign.evidence(state,row)["status"],"INVALID_PROOF")
                proof={"scenario":"stale-write","scope":"isolated_windows_agent_worker",
                       "observations":{"denied":True,"unchanged_sha256":qa_campaign.EXPECTED_DIGESTS["stale-write"]["unchanged_sha256"]}}
                log.write_text(qa_campaign.MARKER+json.dumps(proof))
                self.assertEqual(qa_campaign.evidence(state,row)["status"],"SCOPED_PASS")
                proof["observations"]["unchanged_sha256"]="a"*64
                log.write_text(qa_campaign.MARKER+json.dumps(proof))
                self.assertEqual(qa_campaign.evidence(state,row)["status"],"INVALID_PROOF")
                proof["observations"]["unchanged_sha256"]=qa_campaign.EXPECTED_DIGESTS["stale-write"]["unchanged_sha256"]
                proof["observations"]["denied"]=False
                log.write_text(qa_campaign.MARKER+json.dumps(proof))
                self.assertEqual(qa_campaign.evidence(state,row)["status"],"INVALID_PROOF")

if __name__=="__main__":
    unittest.main()
