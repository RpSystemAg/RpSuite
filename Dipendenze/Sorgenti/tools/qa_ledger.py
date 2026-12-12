"""Verify and summarize the persisted RpSuite runtime QA ledgers."""

import argparse
from collections import Counter, defaultdict
import csv
from hashlib import sha256
import io
import json
from pathlib import Path
import re
import sys


SHADOW = "browser_action_shadow"
SHADOW_VERIFIED = "OWNER_EFFECT_FIXTURE_PASS"
SHADOW_PENDING = "OWNER_PROOF_MISSING"
NON_EXECUTABLE = "NON_EXECUTABLE_RECORD"
SHA256 = re.compile(r"[a-fA-F0-9]{64}")


def verify_digest(data, expected, field):
    digest = sha256(data).hexdigest()
    if not isinstance(expected, str) or not SHA256.fullmatch(expected):
        raise ValueError(f"{field} must be a SHA-256 digest")
    if digest != expected.lower():
        raise ValueError(f"{field} differs from the file's SHA-256")
    return digest


def read_ledger(checkpoint, directory, path_field, digest_field, required_columns):
    name = checkpoint.get(path_field)
    if not isinstance(name, str) or not name.strip():
        raise ValueError(f"{path_field} must identify the ledger file")
    data = (directory / name).read_bytes()
    digest = verify_digest(data, checkpoint.get(digest_field), digest_field)
    reader = csv.DictReader(io.StringIO(data.decode("utf-8-sig"), newline=""), strict=True)
    header = reader.fieldnames or []
    if len(set(header)) != len(header) or not required_columns.issubset(header):
        raise ValueError(f"{path_field} has missing or duplicate columns")

    rows = []
    for row in reader:
        if None in row or any(not row[column] for column in required_columns):
            raise ValueError(f"{path_field} has a malformed row at line {reader.line_num}")
        if any(value is None for value in row.values()):
            raise ValueError(f"{path_field} has an incomplete row at line {reader.line_num}")
        rows.append(row)
    return rows, digest


def inventory_summary(rows, digest):
    keys = set()
    statuses = Counter()
    kinds = defaultdict(Counter)
    pending = []
    required = 0

    for row in rows:
        kind, identifier, key, status = (row[field] for field in ("kind", "id", "key", "status"))
        if key != f"{kind}|{identifier}":
            raise ValueError("inventory key differs from kind|id")
        if key in keys:
            raise ValueError("duplicate inventory key")
        keys.add(key)

        requirement = row["required"]
        if requirement not in {"0", "1"} or (requirement == "0") != (status == NON_EXECUTABLE):
            raise ValueError("inventory row has inconsistent required and status fields")
        required += int(requirement)

        if kind == SHADOW:
            if status not in {SHADOW_PENDING, SHADOW_VERIFIED}:
                raise ValueError("inventory shadow status is not recognized")
            if status == SHADOW_PENDING:
                pending.append(identifier)
        statuses[status] += 1
        kinds[kind][status] += 1

    verified = kinds[SHADOW][SHADOW_VERIFIED]
    return {
        "sha256": digest,
        "rows": len(rows),
        "required": required,
        "non_executable": statuses[NON_EXECUTABLE],
        "not_tested": statuses["NOT_TESTED"],
        "by_status": dict(statuses),
        "by_kind": {kind: dict(counts) for kind, counts in kinds.items() if counts},
        "shadow": {
            "total": verified + len(pending),
            "verified": verified,
            "remaining": len(pending),
            "remaining_ids": sorted(pending),
        },
    }


def scenario_summary(rows, digest):
    cases = set()
    evidence = set()
    statuses = Counter()
    for row in rows:
        case = row["case"]
        if case in cases:
            raise ValueError("duplicate scenario case")
        cases.add(case)
        evidence_digest = row["evidence_sha256"]
        if not SHA256.fullmatch(evidence_digest):
            raise ValueError("scenario evidence_sha256 must be a SHA-256 digest")
        evidence.add(evidence_digest.lower())
        statuses[row["status"]] += 1
    return {
        "sha256": digest,
        "rows": len(rows),
        "by_status": dict(statuses),
        "unique_evidence_sha256": len(evidence),
    }


def build_report(checkpoint_path, expected_sha256):
    data = checkpoint_path.read_bytes()
    if expected_sha256 is not None:
        digest = verify_digest(data, expected_sha256, "checkpoint_sha256")
    else:
        digest = sha256(data).hexdigest()
    checkpoint = json.loads(data)
    if not isinstance(checkpoint, dict):
        raise ValueError("checkpoint must be a JSON object")
    for field in ("cycle", "gate"):
        if not isinstance(checkpoint.get(field), str) or not checkpoint[field].strip():
            raise ValueError(f"checkpoint {field} must be a non-empty string")

    directory = checkpoint_path.parent
    inventory_rows, inventory_digest = read_ledger(
        checkpoint, directory, "inventory_ledger", "inventory_sha256",
        {"key", "kind", "id", "required", "status"},
    )
    scenario_rows, scenario_digest = read_ledger(
        checkpoint, directory, "scenario_ledger", "scenario_sha256",
        {"case", "operation", "status", "evidence_sha256"},
    )
    inventory = inventory_summary(inventory_rows, inventory_digest)
    scenarios = scenario_summary(scenario_rows, scenario_digest)
    measured = {
        "inventory_rows": inventory["rows"],
        "shadow_total": inventory["shadow"]["total"],
        "shadow_verified": inventory["shadow"]["verified"],
        "not_tested": inventory["not_tested"],
        "scenario_records": scenarios["rows"],
    }
    for field, actual in measured.items():
        declared = checkpoint.get(field)
        if type(declared) is not int or declared != actual:
            raise ValueError(f"checkpoint {field} does not match the ledger count ({actual})")
    return {
        "cycle": checkpoint["cycle"],
        "gate": checkpoint["gate"],
        "checkpoint_sha256": digest,
        "inventory": inventory,
        "scenarios": scenarios,
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--checkpoint", type=Path, required=True)
    parser.add_argument("--expected-checkpoint-sha256", help="Independently recorded checkpoint digest")
    parser.add_argument("--output", type=Path, help="Write a new JSON file instead of stdout")
    args = parser.parse_args()
    try:
        report = build_report(args.checkpoint, args.expected_checkpoint_sha256)
        rendered = json.dumps(report, indent=2, sort_keys=True) + "\n"
        if args.output is None:
            sys.stdout.write(rendered)
        else:
            with args.output.open("x", encoding="utf-8", newline="\n") as output:
                output.write(rendered)
    except FileExistsError:
        print("qa_ledger: output already exists", file=sys.stderr)
        return 1
    except (OSError, ValueError, csv.Error) as error:
        print(f"qa_ledger: {error}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
