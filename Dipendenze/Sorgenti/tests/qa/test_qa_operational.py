"""Synthetic verifier tests: never product certification."""
import copy
from pathlib import Path
import sys
import unittest
from unittest.mock import Mock, patch
sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
import qa_operational as q


class HostedEvidenceTimingTests(unittest.TestCase):
    def test_waits_for_exact_latest_run_and_preserves_terminal_failures(self):
        import qa_wait_for_evidence as wait
        rows = [dict(head_sha="a" * 40, head_branch="RpConnectorSystem", path=path, id=n,
                     event="workflow_dispatch", status="completed", conclusion="failure")
                for n, path in enumerate(wait.WORKFLOWS)]
        self.assertEqual(wait.pending(rows, "a" * 40), [])
        self.assertEqual(wait.pending(rows, "b" * 40), list(wait.WORKFLOWS))
        self.assertEqual(wait.pending([{**r, "event": "pull_request"} for r in rows], "a" * 40), list(wait.WORKFLOWS))
        newer = {**rows[1], "id": 3, "status": "in_progress", "conclusion": None}
        self.assertEqual(wait.pending([newer, *rows], "a" * 40), [wait.WORKFLOWS[1]])
        with self.assertRaises(TimeoutError):
            wait.wait_for_runs(lambda: [*rows, newer], "a" * 40, timeout=0)
        fetch = Mock(side_effect=[[newer, *rows], [{**newer, "status": "completed", "conclusion": "failure"}, *rows]])
        with patch.object(wait.time, "sleep") as pause:
            wait.wait_for_runs(fetch, "a" * 40)
        pause.assert_called_once()
        self.assertEqual(fetch.call_count, 2)


class BrowserObserverTests(unittest.TestCase):
    def setUp(self):
        from qa_browser_observer import BrowserObserver
        self.observer = BrowserObserver.__new__(BrowserObserver)
        self.browser = self.observer.browser = Mock()
        self.context = Mock()
        self.browser.contexts = [self.context]

    def test_covered_window_uses_visibility_readback_before_input(self):
        page = Mock()
        page.evaluate.side_effect = ["hidden", "visible"]
        with patch("qa_browser_observer.time.sleep") as pause:
            self.observer.foreground(page)
        page.bring_to_front.assert_called_once_with()
        pause.assert_called_once()
        self.assertEqual(page.evaluate.call_count, 2)
        page.evaluate.side_effect = ["hidden"]
        with patch("qa_browser_observer.time.monotonic", side_effect=[0, 9]):
            with self.assertRaisesRegex(q.QualificationError, "did not become visible"):
                self.observer.foreground(page)

    def test_viewport_requires_stable_real_reads_and_original_size(self):
        page = Mock()
        page.evaluate.side_effect = [[1280, 749], [1280, 750], [1280, 750]]
        with patch("qa_browser_observer.time.sleep"), patch(
                "qa_browser_observer.time.monotonic", side_effect=[0, .1, .3, 1.4]):
            self.assertEqual(self.observer.settled_viewport(page, [1280, 750]), [1280, 750])
        page.evaluate.side_effect = [[1280, 710], [1280, 710]]
        with patch("qa_browser_observer.time.sleep"), patch(
                "qa_browser_observer.time.monotonic", side_effect=[0, 1, 16]):
            with self.assertRaisesRegex(q.QualificationError, "viewport did not stabilize"):
                self.observer.settled_viewport(page, [1280, 750])

    def test_selects_manifest_worker_and_rejects_an_ambiguous_match(self):
        self.observer.worker_path = "/service-worker-bootstrap.js"
        expected = Mock(url="chrome-extension://qa/service-worker-bootstrap.js")
        self.context.service_workers = [Mock(url="chrome-extension://other/background.js"), expected]
        self.assertIs(self.observer.worker(), expected)
        self.context.service_workers.append(Mock(url="chrome-extension://other/service-worker-bootstrap.js"))
        with self.assertRaises(q.QualificationError):
            self.observer.worker()

    def test_release_disconnects_once_and_observations_reconnect(self):
        self.observer.pw = Mock()
        self.observer.endpoint = "ws://127.0.0.1:1234/devtools/browser/test"
        self.observer.release()
        self.observer.release()
        self.browser.close.assert_called_once_with()
        self.assertIsNone(self.observer.browser)
        self.observer.pw.chromium.connect_over_cdp.return_value.contexts = [self.context]
        self.assertIs(self.observer.context, self.context)
        self.assertIsNot(self.observer.browser, self.browser)

    def test_absence_from_stale_pages_alone_cannot_pass_close(self):
        self.context.pages = []
        session = self.browser.new_browser_cdp_session.return_value
        session.send.return_value = {"targetInfos": [{"targetId": "owned"}]}
        with self.assertRaises(q.QualificationError):
            self.observer.find("owned")
        self.assertIsNone(self.observer.find("closed"))
        self.assertEqual(session.detach.call_count, 2)


class OperationalVerifierTests(unittest.TestCase):
    def test_browser_failure_keeps_typed_context_and_caller_without_raw_stack(self):
        error = {"code": "PAGE_RUNTIME_ERROR", "name": "Error", "legacyCode": "agent_tab_not_controlled",
                 "failureClass": "provider_failure", "timeoutStage": "navigation",
                 "legacy_code": "https://private.example/?key=sensitive",
                 "message": "private target https://private.example",
                 "stack": "at codedError (service-worker.js:6860:17)\n"
                          "at caller (chrome-extension://private-id/service-worker.js:7123:4)"}
        self.assertEqual(q.safe_job_failure({"error": error}),
                         "PAGE_RUNTIME_ERROR name=Error legacy_code=agent_tab_not_controlled "
                         "failure_class=provider_failure timeout_stage=navigation "
                         "service-worker.js:6860:17 service-worker.js:7123:4")

    def setUp(self):
        self.identity = {"package_source": "a" * 40, "packages": {"test": "b" * 64},
                         "extension_inventory_sha256": "f" * 64}
        self.run = {"source": "a" * 40, "run_id": "1", "attempt": "1"}
        self.frozen = {q.OPEN: q.OPEN_CHECKS, "operation:commands|other": q.OPEN_CHECKS}
        self.operations = {k: {"checks": v, "component": "commands", "role": "execute",
                               "definition_sha256": q.OPEN_DEFINITION if k == q.OPEN else "c" * 64} for k, v in self.frozen.items()}

    @staticmethod
    def denial(code):
        return {"http": 200, "is_error": True, "ok": False, "status": "rejected",
                "terminal": True, "code": code, "has_job": False}

    def row(self, mode, letter):
        nonce = letter * 32
        origin = "http://127.0.0.1:34567"
        target = origin + "/result/" + nonce
        job = {"job_id": "browser_" + letter * 36, "status": "completed", "terminal": True,
               "tab_id": 1, "url": target}
        return {"schema": 1, "operation": q.OPEN, "mode": mode, "identity": self.identity, "run": self.run,
                "nonce": nonce, "origin": origin, "requested_url": origin + "/redirect/" + nonce,
                "expected_final_url": target, "original": dict(job), "replay": dict(job),
                "after_restart": dict(job), "browser_observation": [{"url": target, "title": nonce, "text": nonce}],
                "http_requests": ["/redirect/" + nonce, "/result/" + nonce],
                "foreign_denial": self.denial("browser_device_not_found"),
                "foreign_job_denial": self.denial("browser_job_not_found"),
                "conflict_denial": self.denial("browser_idempotency_conflict"),
                "negative": {"job_id": "browser_" + ("d" if letter == "a" else "e") * 36,
                             "status": "failed", "terminal": True, "code": "NAVIGATION_FAILED"},
                "foreign_page_requests": 0, "browser_engine": "Chrome/159", "browser_user_agent": "Chrome/159",
                "installed_before": "f" * 64, "installed_after": "f" * 64,
                "gateway_pid_before": 1, "gateway_pid_after": 2,
                "wordpress_configured": mode == "wordpress-offline"}

    def report(self, rows, blocked=None):
        with patch.object(q, "validate_frozen", side_effect=lambda x: x), patch.object(q, "FROZEN_TOTAL", 2):
            return q.summarize(self.operations, self.frozen, rows, self.identity, self.run, blocked)

    def test_exact_effect_only_no_alias_and_release_blocked(self):
        report, ledger = self.report({m: self.row(m, c) for m, c in zip(q.MODES, "ab")})
        self.assertEqual(report["current"]["pass"], 1)
        self.assertEqual(report["frozen"]["pass"], 1)
        self.assertEqual(report["gate"], "BLOCKED")
        self.assertEqual(report["actual_chatgpt_acceptance"], "MISSING")
        self.assertEqual([r["key"] for r in ledger if r["status"] == "PASS"], [q.OPEN])

    def test_structural_regressions_fail_closed_independently_of_operations(self):
        rows = {m: self.row(m, c) for m, c in zip(q.MODES, "ab")}
        report, _ = self.report(rows)
        self.assertEqual(report["current"]["pass"], 1)
        self.assertEqual(set(report["structural_regressions"]), set(q.STRUCTURAL_CRITICAL))
        self.assertTrue(all(v == "MISSING" for v in report["structural_regressions"].values()))
        self.assertEqual(report["gate"], "BLOCKED")
        # Even if the existing interface adapters all pass, missing structural
        # evidence must not permit release.
        self.operations = {q.OPEN: self.operations[q.OPEN]}
        self.frozen = {q.OPEN: q.OPEN_CHECKS}
        adapters = {key: (lambda *args: True) for key in q.CRITICAL}
        with patch.object(q, "INTERFACE_ADAPTERS", adapters), patch.object(q, "validate_frozen", side_effect=lambda x: x), patch.object(q, "FROZEN_TOTAL", 1):
            report, _ = q.summarize(self.operations, self.frozen, rows, self.identity, self.run)
        self.assertEqual(report["frozen"]["pass"], 1)
        self.assertEqual(report["gate"], "BLOCKED")

    def test_no_inheritance_or_unexecuted_pass(self):
        self.assertEqual(self.report({})[0]["current"]["pass"], 0)
        self.assertEqual(self.report({q.MODES[0]: self.row(q.MODES[0], "a")})[0]["current"]["pass"], 0)
        self.assertEqual(self.report({m: self.row(m, c) for m, c in zip(q.MODES, "ab")}, "blocked")[0]["current"]["pass"], 0)

    def test_corrupted_observations_never_pass(self):
        good = {m: self.row(m, c) for m, c in zip(q.MODES, "ab")}
        for field, value in (("foreign_denial", self.denial("wrong_code")),
                ("conflict_denial", {**self.denial("browser_idempotency_conflict"), "has_job": True}),
                ("foreign_job_denial", {}),
                ("http_requests", []), ("browser_observation", []), ("installed_after", "changed"),
                ("gateway_pid_after", 1), ("wordpress_configured", True), ("after_restart", {}),
                ("identity", {}), ("run", {}), ("negative", {"status": "completed"}),
                ("replay", {}), ("foreign_page_requests", 1)):
            with self.subTest(field=field):
                rows = copy.deepcopy(good)
                rows[q.MODES[0]][field] = value
                self.assertEqual(self.report(rows)[0]["current"]["pass"], 0)

    def test_removed_and_changed_frozen_identity_preserved(self):
        self.operations.pop("operation:commands|other")
        self.operations[q.OPEN]["checks"] = ["effect"]
        report, _ = self.report({})
        self.assertEqual(report["frozen"]["total"], 2)
        self.assertEqual(report["frozen"]["removed"], ["operation:commands|other"])
        self.assertEqual(report["frozen"]["changed_requirements"], [q.OPEN])

    def test_click_never_inherits_open_and_has_own_contract(self):
        self.operations[q.CLICK] = {"checks": q.OPEN_CHECKS, "component": "commands",
                                    "role": "execute", "definition_sha256": q.CLICK_DEFINITION}
        report, ledger = self.report({m: self.row(m, c) for m, c in zip(q.MODES, "ab")})
        self.assertEqual(report["current"]["pass"], 1)
        self.assertEqual(next(r for r in ledger if r["key"] == q.CLICK)["status"], "MISSING")
        self.operations[q.OPEN]["definition_sha256"] = "0" * 64
        report, _ = self.report({m: self.row(m, c) for m, c in zip(q.MODES, "ab")})
        self.assertEqual(report["current"]["pass"], 0)

    def test_engine_cannot_be_substituted(self):
        self.assertTrue(q.engine_matches("Chrome/159", "Chrome/159 Edg/159", "edge"))
        self.assertFalse(q.engine_matches("Chrome/159", "Chrome/159", "edge"))
        self.assertFalse(q.engine_matches("Chrome/159", "Chrome/159 Edg/159", "chromium"))
        self.assertFalse(q.engine_matches("Chrome/159", "", "chromium"))

    def test_extra_adapter_does_not_inherit_open(self):
        for name, definition in q.EXTRA_DEFINITIONS.items():
            self.operations[q.EXTRA_PREFIX + name] = {
                "checks": q.OPEN_CHECKS, "component": "commands",
                "role": "execute", "definition_sha256": definition}
        report, ledger = self.report({m: self.row(m, c) for m, c in zip(q.MODES, "ab")})
        self.assertEqual(report["current"]["pass"], 1)
        self.assertTrue(all(r["status"] == "MISSING" for r in ledger
                            if r["key"].removeprefix(q.EXTRA_PREFIX) in q.EXTRA_DEFINITIONS))

    def test_mcp_rejection_not_equivalent_to_http_success(self):
        expected = self.denial("browser_device_not_found")
        actual = q.denial_view(200, {"ok": False, "status": "rejected", "terminal": True,
                                   "error": {"code": "browser_device_not_found"}}, True)
        self.assertEqual(actual, expected)
        q.verify_denial(actual, "browser_device_not_found")
        for field, bad in (("is_error", False), ("ok", True), ("terminal", False),
                           ("code", None), ("status", "completed"), ("has_job", True)):
            with self.subTest(field=field):
                with self.assertRaises(ValueError):
                    q.verify_denial({**actual, field: bad}, "browser_device_not_found")

    def test_png_capture_parser_rejects_corruption(self):
        import struct
        import zlib
        from qa_capture_oracle import png_samples
        def chunk(name, value):
            return struct.pack(">I",len(value))+name+value+struct.pack(">I",zlib.crc32(name+value))
        raw = (b"\x89PNG\r\n\x1a\n"
               + chunk(b"IHDR",struct.pack(">IIBBBBB",2,1,8,2,0,0,0))
               + chunk(b"IDAT",zlib.compress(bytes([0,23,103,69,11,22,33])))
               + chunk(b"IEND",b""))
        self.assertEqual(png_samples(raw,[(0,0),(1,0)]),([2,1],[[23,103,69],[11,22,33]]))
        with self.assertRaises(ValueError):
            png_samples(raw[:-4],[(0,0)])
        with self.assertRaises(ValueError):
            png_samples(raw,[(2,0)])

    def test_atomic_diagnostic_checkpoint_preserves_last_good_snapshot(self):
        import tempfile
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'diagnostic-progress.json'
            first = {'certification': False, 'events': [{'stage': 'case-start'}]}
            q.write_checkpoint(path, first)
            original = path.read_bytes()
            with patch.object(q.os, 'replace', side_effect=OSError('interrupted')):
                with self.assertRaises(OSError):
                    q.write_checkpoint(path, {'certification': False, 'events': []})
            self.assertEqual(path.read_bytes(), original)
            self.assertEqual(list(Path(directory).iterdir()), [path])
            second = {'certification': False, 'events': [{'stage': 'case-returned'}]}
            q.write_checkpoint(path, second)
            self.assertEqual(q.read(path), second)
            self.assertEqual(list(Path(directory).iterdir()), [path])

    def test_operation_batches_are_exact_and_artifacts_isolated(self):
        groups = q.operation_batches()
        self.assertEqual([name for group in groups for name in group], list(q.EXTRA_DEFINITIONS))
        self.assertTrue(all(1 <= len(group) <= 3 for group in groups))
        for name in q.ARTIFACT_OPERATIONS:
            self.assertIn((name,), groups)

    def test_batch_merge_rejects_missing_duplicate_and_unreviewed_evidence(self):
        name = next(iter(q.EXTRA_DEFINITIONS))
        target = {"cases": {}, "errors": {}, "batches": {}}
        before = copy.deepcopy(target)
        for malformed in ({"cases": {}, "errors": {}},
                          {"cases": {name: {}}, "errors": {name: "error"}},
                          {"cases": {"unreviewed": {}}, "errors": {}}):
            with self.assertRaises(ValueError):
                q.merge_operation_batch(target, (name,), malformed)
            self.assertEqual(target, before)
        q.merge_operation_batch(target, (name,), {"cases": {name: {"proof": 1}},
                                                  "errors": {}, "origin": "fixture"})
        self.assertEqual(target["batches"][name], {"origin": "fixture"})
        with self.assertRaises(ValueError):
            q.merge_operation_batch(target, (name,), {"cases": {name: {}}, "errors": {}})

    def test_frozen_digest_fail_closed(self):
        with self.assertRaises(ValueError):
            q.validate_frozen(self.frozen)


if __name__ == "__main__":
    unittest.main()
