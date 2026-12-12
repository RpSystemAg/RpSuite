from pathlib import Path
import os
import tempfile
import unittest
from unittest.mock import patch

from rp_local_agent.path_policy import RootPolicy, PathPolicyError


class CanonicalRootTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.base = Path(self.temp.name).resolve()
        self.root = self.base / "ALIAS~1"
        self.root.mkdir()
        self.file = self.root / "fixture.pdf"
        self.file.write_bytes(b"fixture")
        self.long = self.base / "Long root name"

    def test_short_root_and_child_share_canonical_namespace(self):
        original = os.path.realpath
        def alias(path):
            path = Path(path)
            if path == self.root or self.root in path.parents:
                return str(self.long / path.relative_to(self.root))
            return original(path)
        with patch("rp_local_agent.path_policy.os.path.realpath", side_effect=alias):
            policy = RootPolicy.from_paths([self.root])
            self.assertEqual(policy.resolve(self.file), self.file)
            with self.assertRaisesRegex(PathPolicyError, "path_outside_allowed_roots"):
                policy.resolve(self.long / "fixture.pdf")

    def test_canonical_escape_and_prefix_collision_rejected(self):
        original = os.path.realpath
        def escape(path):
            path = Path(path)
            if path == self.file:
                return str(self.long.with_name(self.long.name + "-outside") / path.name)
            if path == self.root:
                return str(self.long)
            return original(path)
        with patch("rp_local_agent.path_policy.os.path.realpath", side_effect=escape):
            policy = RootPolicy.from_paths([self.root])
            with self.assertRaisesRegex(PathPolicyError, "canonical_escape"):
                policy.resolve(self.file)
        with self.assertRaisesRegex(PathPolicyError, "path_outside_allowed_roots"):
            policy.resolve(self.root.with_name("ALIAS~1-outside") / "fixture.pdf")

    def test_root_redirect_after_policy_creation_does_not_expand_scope(self):
        policy = RootPolicy.from_paths([self.root])
        original = os.path.realpath
        def redirect(path):
            path = Path(path)
            if path == self.root or self.root in path.parents:
                return str(self.long / path.relative_to(self.root))
            return original(path)
        with patch("rp_local_agent.path_policy.os.path.realpath", side_effect=redirect):
            with self.assertRaisesRegex(PathPolicyError, "canonical_escape"):
                policy.resolve(self.file)

    def test_reparse_rejected_before_canonicalization(self):
        policy = RootPolicy.from_paths([self.root])
        with patch("rp_local_agent.path_policy._is_reparse", return_value=True):
            with self.assertRaisesRegex(PathPolicyError, "symlink_or_reparse_forbidden"):
                policy.resolve(self.file)

    def test_actual_windows_short_path_when_available(self):
        if os.name != "nt":
            self.skipTest("Windows filesystem only")
        import ctypes
        long = self.base / "A longer directory for short path testing"
        long.mkdir()
        (long / "fixture.pdf").write_bytes(b"fixture")
        get_short = ctypes.windll.kernel32.GetShortPathNameW
        buffer = ctypes.create_unicode_buffer(32768)
        size = get_short(str(long), buffer, len(buffer))
        if not size or size >= len(buffer) or Path(buffer.value) == long:
            self.skipTest("8.3 aliases not enabled on fixture volume")
        short = Path(buffer.value)
        policy = RootPolicy.from_paths([short])
        self.assertEqual(policy.resolve(short / "fixture.pdf").read_bytes(), b"fixture")
