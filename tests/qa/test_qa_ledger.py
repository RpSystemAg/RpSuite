import csv
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest


SCRIPT = Path(__file__).resolve().parents[2] / "tools/qa_ledger.py"


class LedgerReportTests(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.directory = Path(temporary.name)
        self.inventory = self.directory / "inventory.csv"
        self.scenarios = self.directory / "scenarios.csv"
        self.checkpoint = self.directory / "checkpoint.json"
        self.inventory_rows = [
            ("browser_action_shadow|done", "browser_action_shadow", "done", "1", "OWNER_EFFECT_FIXTURE_PASS"),
            ("browser_action_shadow|open", "browser_action_shadow", "open", "1", "OWNER_PROOF_MISSING"),
            ("commands|read", "commands", "read", "1", "NOT_TESTED"),
            ("catalog_schema|meta", "catalog_schema", "meta", "0", "NON_EXECUTABLE_RECORD"),
        ]
        self.scenario_rows = [
            ("read_scenario", "read", "PASS", "a" * 64),
            ("other_scenario", "read", "PASS", "a" * 64),
        ]
        self.manifest = {
            "cycle": "7E",
            "gate": "BLOCKED",
            "inventory_ledger": self.inventory.name,
            "inventory_rows": 4,
            "shadow_verified": 1,
            "shadow_total": 2,
            "not_tested": 1,
            "scenario_ledger": self.scenarios.name,
            "scenario_records": 2,
        }
        self.write_fixtures()

    def write_fixtures(self):
        for path, header, rows, sha_key in (
            (self.inventory, ("key", "kind", "id", "required", "status"),
             self.inventory_rows, "inventory_sha256"),
            (self.scenarios, ("case", "operation", "status", "evidence_sha256"),
             self.scenario_rows, "scenario_sha256"),
        ):
            with path.open("w", newline="", encoding="utf-8-sig") as file:
                writer = csv.writer(file)
                writer.writerow(header)
                writer.writerows(rows)
            self.manifest[sha_key] = hashlib.sha256(path.read_bytes()).hexdigest()
        self.checkpoint.write_text(json.dumps(self.manifest), encoding="utf-8")

    def report(self, *args):
        return subprocess.run(
            [sys.executable, "-B", str(SCRIPT), "--checkpoint", str(self.checkpoint), *map(str, args)],
            capture_output=True, text=True, encoding="utf-8", cwd=self.directory, check=False,
        )

    def assert_rejected(self, result, detail):
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(result.stdout, "")
        self.assertIn(detail, result.stderr)

    def test_counts_source_statuses_without_promoting_shared_scenarios(self):
        result = self.report()
        self.assertEqual(result.returncode, 0, result.stderr)
        report = json.loads(result.stdout)
        self.assertEqual(report["gate"], "BLOCKED")
        inventory = report["inventory"]
        self.assertEqual(inventory["rows"], 4)
        self.assertEqual(inventory["required"], 3)
        self.assertEqual(inventory["non_executable"], 1)
        self.assertEqual(inventory["not_tested"], 1)
        self.assertEqual(inventory["by_kind"]["commands"], {"NOT_TESTED": 1})
        self.assertEqual(inventory["shadow"], {
            "total": 2, "verified": 1, "remaining": 1, "remaining_ids": ["open"],
        })
        self.assertEqual(report["scenarios"]["rows"], 2)
        self.assertEqual(report["scenarios"]["by_status"], {"PASS": 2})
        self.assertEqual(report["scenarios"]["unique_evidence_sha256"], 1)

    def test_fails_closed_before_writing_when_a_ledger_differs_from_its_digest(self):
        with self.inventory.open("ab") as file:
            file.write(b"altered\n")
        output = self.directory / "report.json"
        self.assert_rejected(self.report("--output", output), "inventory_sha256")
        self.assertFalse(output.exists())

    def test_fails_closed_on_duplicate_inventory_and_scenario_keys(self):
        for table, rows in (("inventory", self.inventory_rows), ("scenarios", self.scenario_rows)):
            with self.subTest(table=table):
                rows.append(rows[0])
                self.write_fixtures()
                self.assert_rejected(self.report(), "duplicate")
                rows.pop()

    def test_checks_canonical_inventory_keys_and_checkpoint_denominators(self):
        original = self.inventory_rows[0]
        self.inventory_rows[0] = ("browser_action_shadow|wrong", *original[1:])
        self.write_fixtures()
        self.assert_rejected(self.report(), "inventory key")
        self.inventory_rows[0] = original
        for field in ("inventory_rows", "shadow_total", "shadow_verified", "not_tested", "scenario_records"):
            with self.subTest(field=field):
                self.manifest[field] += 1
                self.write_fixtures()
                self.assert_rejected(self.report(), field)
                self.manifest[field] -= 1

    def test_output_is_exclusive_and_preserves_input(self):
        input_bytes = self.inventory.read_bytes()
        self.assert_rejected(self.report("--output", self.inventory), "already exists")
        self.assertEqual(self.inventory.read_bytes(), input_bytes)
        output = self.directory / "report.json"
        result = self.report("--output", output)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout, "")
        self.assertEqual(json.loads(output.read_text(encoding="utf-8"))["inventory"]["rows"], 4)
        self.assert_rejected(self.report("--output", output), "already exists")

    def test_checks_independently_pinned_checkpoint_sha256(self):
        self.assert_rejected(self.report("--expected-checkpoint-sha256", "0" * 64), "checkpoint_sha256")
        expected = hashlib.sha256(self.checkpoint.read_bytes()).hexdigest()
        result = self.report("--expected-checkpoint-sha256", expected)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(result.stdout)["checkpoint_sha256"], expected)


if __name__ == "__main__":
    unittest.main()
