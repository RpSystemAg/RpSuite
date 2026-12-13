from pathlib import Path
import sys
import tempfile
import unittest

sys.path.insert(0,str(Path(__file__).resolve().parents[2]/"tools"))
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
if __name__=="__main__":
    unittest.main()
