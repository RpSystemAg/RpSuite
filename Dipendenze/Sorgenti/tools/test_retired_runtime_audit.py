import gzip
import io
from pathlib import Path
import tempfile
import unittest
import zipfile
from check_retired_runtime import inspect_payload, audit_tree, finding_scope, summarize_findings, physical_findings


class RetirementAudit(unittest.TestCase):
    def test_browser_local_apis_are_not_the_retired_runtime(self):
        self.assertEqual(inspect_payload('worker.js', b'chrome.storage.local.get("key"); localStorage.getItem("foo"); chrome.debugger.sendCommand(tab,"Page.enable");'), [])

    def test_obsolete_branding_in_active_payloads(self):
        for marker in (b"Local Studio", b"Local-Studio", b"local-core", b"Local Agent", b"Local Playwright"):
            self.assertTrue(inspect_payload("plugin.json", marker))
        self.assertEqual(inspect_payload("plugin.json", b"Browser Studio"), [])

    def test_native_calls_and_catalogs(self):
        self.assertTrue(inspect_payload('worker.js', b'chrome.runtime.connectNative("com.rpsuite.browser_bridge")'))
        self.assertTrue(inspect_payload('index.json.gz', gzip.compress(b'{"executor_lane":"local_core"}')))
        self.assertTrue(inspect_payload('runtime-registry-v3/route/local_core_commands/00.json.gz', gzip.compress(b'{}')))

    def test_retired_federation_lanes_and_gateway_aliases(self):
        for marker in ('local_core_native', 'local_core_running', 'local_wp_cli',
                       'local_wp_cli_bridge', 'local_filesystem', 'local_database',
                       'local_process_state', 'single_local_static_authority'):
            data = ('{"execution_chain":["wordpress_native","' + marker + '"]}').encode()
            self.assertTrue(inspect_payload('route.json.gz', gzip.compress(data)), marker)
        self.assertTrue(inspect_payload('gateway.php', b'rpsg_exact_local_status($args)'))
        self.assertTrue(inspect_payload('route.json', b'{"id":"local.command"}'))
        self.assertEqual(inspect_payload('route.json', b'{"id":"local_attributes_audit","executor_lane":"workflow"}'), [])

    def test_nested_zip_and_bad_archive(self):
        output = io.BytesIO()
        with zipfile.ZipFile(output, 'w') as archive:
            archive.writestr('contract/index.json.gz', gzip.compress(b'{"kind":"mcp_tools_local_core"}'))
            archive.writestr('Setup.exe', b'MZ')
        hits = inspect_payload('distribution.zip', output.getvalue())
        self.assertTrue(any('index.json' in p for p, _ in hits))
        self.assertTrue(any('Setup.exe' in p for p, _ in hits))
        self.assertTrue(inspect_payload('bad.zip', b'invalid'))

    def test_scope_report_never_drops_or_double_counts_findings(self):
        hits = [
            ('BrowserExtension/worker.js', 'marker A'),
            ('Dipendenze/RpSuite-Chrome-2.0.31.zip!/worker.js', 'marker A'),
            ('RpSuite-WordPress.zip!/includes/worker.php', 'marker A'),
            ('RpConnector-ChatGPT.zip!/plugin.json', 'marker A'),
            ('Dipendenze/Sorgenti/tests/integration/test-retired.php', 'marker A'),
            ('Dipendenze/Sorgenti/tools/runner.py', 'marker A'),
            ('Dipendenze/Sorgenti/tools/runner.py', 'marker B'),
        ]
        summary = summarize_findings(hits)
        self.assertEqual(sum(item['findings'] for item in summary.values()), len(hits))
        self.assertEqual(summary['chrome'], {'findings': 2, 'paths': 2})
        self.assertEqual(summary['wordpress'], {'findings': 1, 'paths': 1})
        self.assertEqual(summary['connector'], {'findings': 1, 'paths': 1})
        self.assertEqual(summary['shared-tests'], {'findings': 1, 'paths': 1})
        self.assertEqual(summary['shared-other'], {'findings': 2, 'paths': 1})
        self.assertEqual(finding_scope('Dipendenze/Sorgenti/apps/wordpress/a.php'), 'wordpress')
        self.assertEqual(finding_scope('Dipendenze/Sorgenti/apps/chrome/a.js'), 'chrome')
        self.assertEqual(finding_scope('Dipendenze/Sorgenti/integrations/chatgpt/a.json'), 'connector')

    def test_physical_summary_keeps_catalog_and_inspection_failures_distinct(self):
        hits = [
            ('release.zip!/apps/windows/runtime.py', 'retired path or executable'),
            ('release.zip!/Setup.exe', 'retired path or executable'),
            ('release.zip!/local_core_commands/00.json', 'retired path or executable'),
            ('worker.js', 'line 1: nativeMessaging'),
            ('broken.zip', 'unreadable archive: invalid'),
            ('missing.js', 'missing or non-regular tracked file'),
        ]
        self.assertEqual(physical_findings(hits), (
            ['release.zip!/Setup.exe', 'release.zip!/apps/windows/runtime.py'],
            ['broken.zip', 'missing.js']))
        self.assertEqual(physical_findings([]), ([], []))

    def test_reviewed_cleanup_is_scoped_and_does_not_hide_new_calls(self):
        line = b'await chrome.storage.local.remove(["prstudioLocalCoreConfig", "prstudioRemoteHostPreference"]).catch(logError);'
        path = 'apps/chrome/service-worker.js'
        defensive = []
        self.assertEqual(inspect_payload(path, line, defensive=defensive), [])
        self.assertEqual(len(defensive), 1)
        self.assertTrue(inspect_payload('apps/chrome/other.js', line))
        self.assertTrue(inspect_payload(path, line + b'\n' + line))
        self.assertTrue(inspect_payload(path, line + b'\nchrome.runtime.connectNative("com.rpsuite.browser_bridge");'))
        self.assertTrue(inspect_payload(path, line + b' connectNative();'))
        self.assertEqual(inspect_payload('BrowserExtension/service-worker.js', line), [])
        for archive, member in [('RpSuite-Chrome-2.0.31.zip', 'BrowserExtension/service-worker.js'),
                                ('RpSuite-Chrome-WebStore-2.0.31.zip', 'service-worker.js')]:
            output = io.BytesIO()
            with zipfile.ZipFile(output, 'w') as z:
                z.writestr(member, line)
            self.assertEqual(inspect_payload(archive, output.getvalue()), [])
        self.assertTrue(inspect_payload('catalog.json.gz', gzip.compress(b'{"localTaskExecutor":true}')))
        self.assertTrue(inspect_payload('source.js', b'import "./rp-playwright-extension-bridge.js";'))

    def test_missing_tracked_file_fails(self):
        with tempfile.TemporaryDirectory() as tmp:
            self.assertTrue(audit_tree(Path(tmp), ['missing.js']))


if __name__ == '__main__':
    unittest.main()
