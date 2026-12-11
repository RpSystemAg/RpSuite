"""Plan conservative QA Factory iteration runs; never supply release evidence."""
import argparse
import json
import os
from pathlib import Path
import re
import subprocess as sp

PREFIX = "rpsuite-iteration-"
WP_GROUPS = ("commerce", "data", "persistence", "records", "native-rest", "lease-recovery", "routing", "contacts",
             "http-effects", "http-reports")
SYSTEM_GROUPS = ("catalog", "security", "workflow", "resilience", "windows", "browser-bridge",
                 "release", "acceptance-wire", "chrome-0", "chrome-1", "chrome-2", "chrome-3", "browser-real")
# Exact fixture paths only. Product, contract and shared changes retain full coverage.
WP_PREFIX = "tests/integration/"
LEAF = {WP_PREFIX + name: ("wordpress", group) for name, group in {
    "test-woocommerce-trade-lifecycle.php": "commerce",
    "test-woocommerce-product-batch.php": "commerce",
    "test-shadow-commerce-native.php": "commerce",
    "test-shadow-commerce-wave2.php": "commerce",
    "test-shadow-data-wave4.php": "data",
    "test-shadow-persistence-wave3.php": "persistence",
    "test-shadow-durable-records-wave6.php": "records",
    "test-rest-response-wordpress.php": "native-rest",
    "test-oauth-registration-wordpress.php": "native-rest",
    "test-crawl-lease-wordpress.php": "lease-recovery",
    "test-work-recovery-wordpress.php": "lease-recovery",
    "test-shadow-routing-wave9.php": "routing",
    "test-shadow-contact-wave8.php": "contacts",
    "test-shadow-http-wave5.php": "http-effects",
    "test-shadow-report-http-wave7.php": "http-reports",
}.items()}
LEAF.update({"tests/windows/test_archive_effect.py": ("system", "windows"),
             "tests/integration/test_runtime.py": ("system", "browser-real")})


def os_for(group):
    return "windows-2025" if group == "windows" else "ubuntu-24.04"


def plan(ref, head, parents, paths):
    iteration = ref.startswith(PREFIX)
    match = re.fullmatch(PREFIX + r"([0-9a-f]{40})-([0-9a-f]{12})", ref)
    base = match[1] if match else None
    wp, system = set(WP_GROUPS), set(SYSTEM_GROUPS)
    mode, reason = "full", "standard full campaign"
    if iteration:
        mode = "fallback-full"
        if not (match and head.startswith(match[2]) and list(parents) == [base]):
            reason = "iteration tag does not identify this exact single-parent change"
        elif not paths or any(path not in LEAF for path in paths):
            reason = "empty, shared or unclassified change; all groups required"
        else:
            wp = {LEAF[path][1] for path in paths if LEAF[path][0] == "wordpress"}
            system = {LEAF[path][1] for path in paths if LEAF[path][0] == "system"}
            mode, reason = "targeted", "explicitly mapped leaf fixture changes"
    return {"source": head, "base": base, "mode": mode, "reason": reason,
            "release_eligible": not iteration,
            "wordpress": [g for g in WP_GROUPS if g in wp],
            "system": [{"group": g, "os": os_for(g)} for g in SYSTEM_GROUPS if g in system]}


def group_subset(raw, allowed):
    if raw is None:
        return tuple(allowed)
    groups = json.loads(raw)
    if (not isinstance(groups, list) or not groups
            or not all(isinstance(g, str) and g in allowed for g in groups)
            or len(groups) != len(set(groups))):
        raise ValueError("Invalid group selection")
    return tuple(groups)


def gate_ok(mode, want_wp, want_system, wp_result, system_result, *, iteration=False, postgres_result="success"):
    if not iteration:
        return mode == "full" and want_wp and want_system and wp_result == system_result == postgres_result == "success"
    if mode == "fallback-full" and not (want_wp and want_system):
        return False
    return (mode in ("targeted", "fallback-full") and (want_wp or want_system)
            and postgres_result == ("success" if mode == "fallback-full" else "skipped")
            and wp_result == ("success" if want_wp else "skipped")
            and system_result == ("success" if want_system else "skipped"))


def git(*args):
    return sp.check_output(["git", *args], timeout=30)


def write_plan(ref, output, report):
    # Reject matrix drift before starting a hosted campaign.
    from qa_factory import GROUPS as wordpress_groups
    from qa_system import GROUPS as system_groups
    if tuple(wordpress_groups) != WP_GROUPS or tuple(system_groups) != SYSTEM_GROUPS:
        raise ValueError("QA matrix and fixture inventories differ")
    head = git("rev-parse", "HEAD").decode("ascii").strip()
    parents, paths = [], []
    if ref.startswith(PREFIX):
        try:
            parents = git("show", "-s", "--format=%P", head).decode("ascii").split()
            if len(parents) == 1:
                raw = git("diff", "--no-renames", "--name-only", "-z", parents[0], head, "--")
                paths = raw.decode("utf-8").split("\0")[:-1]
        except (sp.SubprocessError, UnicodeError):
            # Missing history or unreadable paths are not permission to skip work.
            parents, paths = [], []
    result = plan(ref, head, parents, paths)
    wp, system = result["wordpress"], result["system"]
    fields = {"wordpress": wp, "system": {"include": system},
              "system_groups": [r["group"] for r in system],
              "single_wp": wp[0] if len(wp) == 1 else "",
              "single_system": system[0]["group"] if len(system) == 1 else "",
              "want_wp": bool(wp), "want_system": bool(system), "mode": result["mode"]}
    with output.open("a", encoding="utf-8") as f:
        for key, value in fields.items():
            f.write(key + "=" + (value if isinstance(value, str) else json.dumps(value, separators=(",", ":"))) + "\n")
    report.write_text(json.dumps(result, indent=2) + "\n", encoding="utf-8")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="action", required=True)
    p = sub.add_parser("plan")
    p.add_argument("--ref", required=True)
    p.add_argument("--output", type=Path, required=True)
    p.add_argument("--report", type=Path, required=True)
    sub.add_parser("gate")
    a = parser.parse_args()
    if a.action == "plan":
        write_plan(a.ref, a.output, a.report)
        return 0
    env = os.environ
    iteration = env.get("REF_TYPE") == "tag" and env.get("REF_NAME", "").startswith(PREFIX)
    ok = gate_ok(env.get("MODE"), env.get("WANT_WP") == "true", env.get("WANT_SYSTEM") == "true",
                 env.get("WP_GATE"), env.get("SYSTEM_GATE"), iteration=iteration,
                 postgres_result=env.get("POSTGRES_GATE"))
    print("Iteration only; not release evidence." if iteration else
          "Full hosted campaign; operational acceptance remains separate.")
    return 0 if ok else 1


if __name__ == "__main__":
    raise SystemExit(main())
