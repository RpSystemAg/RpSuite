"""Regression for deep portable packaging on Windows."""
import os
from pathlib import Path
import shutil
import sys
from tempfile import TemporaryDirectory, gettempdir
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
from build_windows_rebuilt import windows_extended_path


class PortableBuildPathTest(unittest.TestCase):
    def test_deep_dependency_copy_without_machine_policy(self):
        with TemporaryDirectory(dir=windows_extended_path(Path(gettempdir()))) as work:
            root = windows_extended_path(Path(work))
            source = root / "source"
            relative = Path(*(["deep-playwright-dependency"] * 9)) / "fixture.bin"
            file = source / relative
            file.parent.mkdir(parents=True)
            file.write_bytes(b"fixture\x00\xff")
            if os.name == "nt":
                self.assertGreater(len(str(file)), 260)
                self.assertTrue(str(file).startswith("\\\\?\\"))
            destination = root / "destination"
            shutil.copytree(source, destination)
            self.assertEqual((destination / relative).read_bytes(), file.read_bytes())
            self.assertEqual(windows_extended_path(root), root)
