"""Regression: governance can change only through exact official tracked bytes."""
from pathlib import Path
from tempfile import TemporaryDirectory
import subprocess
import sys
import unittest

def verify_official_metadata(delivery, name):
    """Verify administrative bytes against the exact checked-out Git object."""
    prefix = ["git", "-C", str(delivery)]
    head_blob = subprocess.check_output(prefix + ["rev-parse", "HEAD:" + name], text=True).strip()
    actual_blob = subprocess.check_output(prefix + ["hash-object", "--no-filters", str(delivery / name)], text=True).strip()
    assert actual_blob == head_blob, name

class OfficialMetadataTest(unittest.TestCase):
    def test_committed_workflow_and_tamper(self):
        with TemporaryDirectory() as d:
            root = Path(d)
            def git(*args):
                subprocess.run(["git", "-C", d, *args], check=True, capture_output=True)
            git("init", "-q")
            git("config", "user.name", "RpSuite QA")
            git("config", "user.email", "qa@example.invalid")
            name = ".github/workflows/distribution.yml"
            path = root / name
            path.parent.mkdir(parents=True)
            path.write_bytes(b"official workflow\n")
            git("add", name)
            git("commit", "-qm", "synthetic verification fixture\n\nCo-authored-by: copilot-swe-agent[bot] <198982749+Copilot@users.noreply.github.com>")
            verify_official_metadata(root, name)
            path.write_bytes(b"tampered workflow\n")
            with self.assertRaises(AssertionError):
                verify_official_metadata(root, name)

if __name__ == "__main__":
    unittest.main()
