import gzip
import io
from pathlib import Path
import tempfile
import unittest
import zipfile
from check_retired_runtime import inspect_payload, audit_tree


class RetirementAudit(unittest.TestCase):
    def test_browser_local_apis_are_not_the_retired_runtime(self):
        self.assertEqual(inspect_payload('worker.js', b'chrome.storage.local.get("key"); localStorage.getItem("foo"); chrome.debugger.sendCommand(tab,"Page.enable");'), [])

    def test_native_calls_and_catalogs(self):
        self.assertTrue(inspect_payload('worker.js', b'chrome.runtime.connectNative("com.rpsuite.browser_bridge")'))
        self.assertTrue(inspect_payload('index.json.gz', gzip.compress(b'{"executor_lane":"local_core"}')))
        self.assertTrue(inspect_payload('runtime-registry-v3/route/local_core_commands/00.json.gz', gzip.compress(b'{}')))

    def test_nested_zip_and_bad_archive(self):
        output = io.BytesIO()
        with zipfile.ZipFile(output, 'w') as archive:
            archive.writestr('contract/index.json.gz', gzip.compress(b'{"kind":"mcp_tools_local_core"}'))
            archive.writestr('Setup.exe', b'MZ')
        hits = inspect_payload('distribution.zip', output.getvalue())
        self.assertTrue(any('index.json' in p for p, _ in hits))
        self.assertTrue(any('Setup.exe' in p for p, _ in hits))
        self.assertTrue(inspect_payload('bad.zip', b'invalid'))

    def test_missing_tracked_file_fails(self):
        with tempfile.TemporaryDirectory() as tmp:
            self.assertTrue(audit_tree(Path(tmp), ['missing.js']))


if __name__ == '__main__':
    unittest.main()
