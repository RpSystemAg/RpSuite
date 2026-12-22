"""Independent, fail-closed operational certification of exact public operations."""
import argparse
from collections import Counter
from contextlib import closing
import hashlib
import json
import os
from pathlib import Path
import re
import sqlite3
import subprocess as sp
import tempfile
import sys
import time

# Script and imported collectors must share the same exception class.
if __name__ == "__main__":
    sys.modules["qa_operational"] = sys.modules[__name__]

ROOT = Path(__file__).resolve().parents[1]
REPO = ROOT.parents[1]
FROZEN_SOURCE = "f45b0a16216def612b82920efc75857ec66a168d"
FROZEN_TOTAL = 25829
FROZEN_DIGEST = "7c2eda77edf4e738161518996221ad40623f4289111e922aa5f1c0ec058b5873"
OPEN = "operation:commands|browser_open"
CLICK = "operation:commands|browser_click"
OPEN_DEFINITION = "d0b3ea00fee8932e09436fc28c67efd872c7a16586d1de893f95a2eaa96040d9"
CLICK_DEFINITION = "985cd94dda4f9eda0c81c1725f430a83a5e7e52761a8bc4f47edce4957227b39"
OPEN_CHECKS = ["effect", "negative", "persistence", "replay"]
MODES = ("no-wordpress", "wordpress-offline")
WORKFLOW = ".github/workflows/qa-operational.yml"
JOB = "operation-certification"
ARTIFACT = "operational-usability"
CRITICAL = ("acceptance-chatgpt", "resident-browser-autonomy", "chrome-runtime",
            "chrome-cdp", "security", "release-installation", "connector-continuity",
            "workflow-runtime", "providers")
# Rule 2: separate mandatory end-to-end structural regression obligations.
# Missing evidence remains MISSING; never inherit a PASS from another operation.
STRUCTURAL_CRITICAL = (
    "abandoned-work-reconciliation", "long-running-crawl-resume",
    "guest-session-storage-isolation",
    "device-lane-tab-affinity", "external-session-block-resume",
    "trusted-types-csp-diagnostics", "accessibility-regression",
    "repeatable-performance", "chat-interruption-continuation",
)


class QualificationError(ValueError):
    """Only harness-authored diagnostics; never raw authentication exceptions."""


def require(ok, message):
    if not ok:
        raise QualificationError(message)


def safe_error(error):
    return str(error)[:200] if isinstance(error, QualificationError) else type(error).__name__


def safe_code(value):
    error = value.get("error") if isinstance(value, dict) else None
    code = error.get("code") if isinstance(error, dict) else None
    return code if isinstance(code, str) and re.fullmatch(r"[a-zA-Z0-9_]{1,100}", code) else None


def safe_job_failure(value):
    """Preserve allowlisted codes and source locations; never raw messages."""
    fields = [safe_code(value) or "unknown"]
    error = value.get("error") if isinstance(value, dict) else None
    if isinstance(error, dict):
        for key, alias in (("name", "name"), ("legacy_code", "legacyCode"),
                           ("failure_class", "failureClass"), ("timeout_stage", "timeoutStage")):
            for name in dict.fromkeys((key, alias)):
                part = error.get(name)
                if isinstance(part, str) and re.fullmatch(r"[a-zA-Z0-9_]{1,100}", part):
                    fields.append(key + "=" + part)
                    break
        for key in ("message", "stack"):
            part = error.get(key)
            if isinstance(part, str):
                locations = dict.fromkeys(re.findall(r"service-worker\.js:\d{1,7}:\d{1,5}\b", part))
                fields.extend(list(locations)[:2])
    return " ".join(dict.fromkeys(fields))


def denial_view(status, value, is_error):
    """MCP tool rejections can use HTTP 200; preserve the actual outcome."""
    return {"http": status, "is_error": is_error, "ok": value.get("ok"),
            "status": value.get("status"), "terminal": value.get("terminal"),
            "code": safe_code(value), "has_job": bool(value.get("job_id") or value.get("task_id"))}


def verify_denial(value, code):
    require(value == {"http": 200, "is_error": True, "ok": False,
                      "status": "rejected", "terminal": True, "code": code,
                      "has_job": False}, "MCP rejection differs: " + code)


def verify_job_denials(row):
    verify_denial(row["foreign_denial"], "browser_device_not_found")
    verify_denial(row["foreign_job_denial"], "browser_job_not_found")
    verify_denial(row["conflict_denial"], "browser_idempotency_conflict")



def encode(value):
    return json.dumps(value, sort_keys=True, ensure_ascii=True,
                      separators=(",", ":"), allow_nan=False).encode()


def digest(value):
    return hashlib.sha256(encode(value)).hexdigest()


def file_digest(path):
    with path.open("rb") as f:
        return hashlib.file_digest(f, "sha256").hexdigest()


def read(path):
    def unique(pairs):
        out = {}
        for key, value in pairs:
            require(key not in out, "duplicate JSON key")
            out[key] = value
        return out
    return json.loads(path.read_text(encoding="utf-8"), object_pairs_hook=unique)


def write(path, value):
    with path.open("xb") as f:
        f.write(encode(value) + b"\n")


def write_checkpoint(path, value):
    """Publish a complete diagnostic snapshot, never a certification receipt."""
    temporary = None
    try:
        with tempfile.NamedTemporaryFile(dir=path.parent, prefix='.' + path.name + '.', delete=False) as f:
            temporary = Path(f.name)
            f.write(encode(value) + b"\n")
            f.flush()
            os.fsync(f.fileno())
        os.replace(temporary, path)
    finally:
        if temporary is not None:
            temporary.unlink(missing_ok=True)


def git(directory, *args):
    return sp.check_output(["git", "-C", str(directory), *args],
                           text=True, timeout=60).strip()


def inventory(root):
    import qa_inventory
    from qa_full_system import required_obligations
    with tempfile.TemporaryDirectory() as temp:
        path = Path(temp) / "catalog.sqlite"
        qa_inventory.create(root, path)
        with closing(sqlite3.connect(path)) as db:
            definitions = {}
            for key, role, definition, contract, workflow in db.execute(
                    "SELECT i.key,i.role,i.definition,c.definition,w.definition "
                    "FROM inventory i LEFT JOIN contract c ON c.key=i.contract_ref "
                    "LEFT JOIN workflow w ON i.kind='workflows' AND i.id=w.id"):
                definitions["operation:" + key] = {
                    "role": role, "definition_sha256": digest([definition, contract, workflow])}
            operations = {}
            for key, kind, component, checks in required_obligations(db, []):
                if kind != "operation":
                    continue
                require(key not in operations, "duplicate operation")
                operations[key] = {"checks": list(checks), "component": component,
                                   **definitions[key]}
            require(set(operations) == set(definitions), "catalog projection incomplete")
    require(operations, "empty operational catalog")
    return operations


def validate_frozen(value):
    require(isinstance(value, dict) and len(value) == FROZEN_TOTAL
            and digest(value) == FROZEN_DIGEST, "frozen identities/requirements changed")
    return value


def frozen_catalog(root):
    require(git(root, "rev-parse", "HEAD") == FROZEN_SOURCE, "wrong frozen source")
    details = inventory(root)
    validate_frozen({k: v["checks"] for k, v in details.items()})
    return details


def frozen_from_git():
    """Reconstruct immutable contract definitions without trusting a run artifact."""
    import io
    import tarfile
    directory = "Dipendenze/Sorgenti/apps/wordpress/rpsuite-unified-control"
    raw = sp.check_output(["git", "-C", str(REPO), "archive", FROZEN_SOURCE,
                           directory + "/contract", directory + "/capabilities",
                           directory + "/runtime/workflows"], timeout=120)
    with tempfile.TemporaryDirectory() as temp:
        with tarfile.open(fileobj=io.BytesIO(raw)) as archive:
            archive.extractall(temp, filter="data")
        details = inventory(Path(temp) / "Dipendenze/Sorgenti")
    validate_frozen({k: v["checks"] for k, v in details.items()})
    return details


def package_identity():
    from check_delivery_layout import verify_layout
    verify_layout(REPO)
    release_source = (REPO / "Dipendenze/RELEASE-SOURCE.txt").read_text().strip()
    require(re.fullmatch(r"[a-f0-9]{40}", release_source), "invalid release source")
    require(sp.run(["git", "-C", str(REPO), "merge-base", "--is-ancestor",
                    release_source, "HEAD"], capture_output=True, timeout=60).returncode == 0,
            "release source is not an ancestor")
    version = read(REPO / "BrowserExtension/manifest.json")["version"]
    paths = ("RpSuite-WordPress.zip", "RpConnector-ChatGPT.zip",
             "Dipendenze/RpConnector-Gateway.zip",
             f"Dipendenze/RpSuite-Chrome-{version}.zip",
             f"Dipendenze/RpSuite-Chrome-WebStore-{version}.zip")
    sums = {}
    for line in (REPO / "Dipendenze/SHA256SUMS.txt").read_text().splitlines():
        sha, name = line.split("  ", 1)
        require(name not in sums, "duplicate distribution checksum")
        sums[name] = sha
    actual = {name: file_digest(REPO / name) for name in paths}
    require(all(sums.get(k) == v for k, v in actual.items()), "canonical package hash mismatch")
    # Bind the oracle to the exact archive contents independently of its claims.
    from zipfile import ZipFile
    with ZipFile(REPO / f"Dipendenze/RpSuite-Chrome-{version}.zip") as z:
        names = z.namelist()
        require(len(names) == len(set(names)) and all(n.startswith("BrowserExtension/") for n in names),
                "invalid extension inventory")
        extension_tree = {n.removeprefix("BrowserExtension/"): hashlib.sha256(z.read(n)).hexdigest()
                          for n in names}
    return {"package_source": release_source, "browser_version": version, "packages": actual,
            "extension_inventory_sha256": digest(extension_tree)}


def open_evidence(row, identity, run, mode):
    """Derive qualification from concrete observed facts, not a PASS field."""
    require(row["schema"] == 1 and row["operation"] == OPEN and row["mode"] == mode,
            "wrong adapter or scenario")
    require(row["identity"] == identity and row["run"] == run, "stale or foreign evidence")
    nonce = row["nonce"]
    require(re.fullmatch(r"[a-f0-9]{32}", nonce), "invalid execution nonce")
    origin = row["origin"]
    require(re.fullmatch(r"http://127\.0\.0\.1:[1-9][0-9]{0,4}", origin), "wrong fixture origin")
    target = origin + "/result/" + nonce
    start = origin + "/redirect/" + nonce
    job = row["original"]
    require(re.fullmatch(r"browser_[a-f0-9-]{36}", job["job_id"]), "invalid job identity")
    require(row["requested_url"] == start and row["expected_final_url"] == target,
            "wrong request binding")
    require(job["status"] == "completed" and job["terminal"] is True
            and type(job["tab_id"]) is int and job["tab_id"] > 0
            and job["url"] == target, "job failed or wrong final destination")
    require(row["browser_observation"] == [{"url": target, "title": nonce, "text": nonce}],
            "independent browser observation differs")
    require(row["http_requests"].count("/redirect/" + nonce) == 1
            and row["http_requests"].count("/result/" + nonce) == 1,
            "missing or duplicate network effect")
    require(row["replay"] == job and row["after_restart"] == job,
            "original job not persisted or idempotent")
    verify_job_denials(row)
    require(row["negative"]["status"] == "failed" and row["negative"]["terminal"] is True
            and re.fullmatch(r"browser_[a-f0-9-]{36}", row["negative"]["job_id"])
            and row["negative"]["job_id"] != job["job_id"], "wrong redirect accepted")
    require(row["negative"]["code"] in ("NAVIGATION_FAILED", "NAVIGATION_URL_MISMATCH"),
            "unexpected negative outcome")
    require(row["foreign_page_requests"] == 0, "unauthorized effect")
    require(engine_matches(row["browser_engine"], row.get("browser_user_agent", ""), run.get("engine", "chromium")),
            "actual browser identity absent or differs")
    require(row["installed_before"] == row["installed_after"]
            == identity["extension_inventory_sha256"], "installed extension differs from canonical archive")
    require(row["gateway_pid_before"] != row["gateway_pid_after"],
            "gateway restart not observed")
    require(row["wordpress_configured"] is (mode == "wordpress-offline"),
            "dependency mode not verified")
    return nonce, job["job_id"], row["negative"]["job_id"]


def click_evidence(row, identity, run, mode):
    # The prerequisite open proves the target binding; it never substitutes
    # for the independent click observation or its own terminal job.
    open_evidence(row, identity, run, mode)
    click = row["click"]
    require(click["operation"] == CLICK and re.fullmatch(r"[a-f0-9]{32}", click["execution_id"]),
            "wrong click identity")
    job = click["original"]
    require(re.fullmatch(r"browser_[a-f0-9-]{36}", job["job_id"])
            and job["job_id"] != row["original"]["job_id"]
            and job["status"] == "completed" and job["terminal"] is True
            and job["executed"] is True and job["tab_id"] == row["original"]["tab_id"],
            "click was not dispatched to the authorized tab")
    require(click["before"] == "0" and click["after"] == "1"
            and click["after_negative"] == "1" and click["http_clicks"] == 1,
            "click effect missing or duplicated")
    require(click["replay"] == job and click["after_restart"] == job,
            "click replay or durable job differs")
    verify_job_denials(click)
    negative = click["negative"]
    require(re.fullmatch(r"browser_[a-f0-9-]{36}", negative["job_id"])
            and negative["job_id"] != job["job_id"] and negative["terminal"] is True
            and negative["status"] == "failed" and negative["code"] == "ELEMENT_NOT_FOUND",
            "missing element not denied explicitly")
    return click["execution_id"], job["job_id"], negative["job_id"]



EXTRA_DEFINITIONS = {
    "browser_navigate": "ef8d50adebf0d5a958034c706ece3f97d94cd5f6cfc6f57d50511859259d082a",
    "browser_fill": "19425339b01092b73d7dae8e0ebed44002a0c6bb3fc844446630bd212dc03e88",
    "browser_press": "66bf5541471860038420d01cb89dbe90767d4a4512c9154b74831fbea219718f",
    "browser_reload": "343712b15bce9e7b6d2a5aa705a1e29bc2a74c7ae2a611025641b0bd30dc6f75",
    "browser_scroll": "df565c4595774e31749149222da6a28214fe201751640c3a8991c152e247edb3",
    "browser_close": "79d0ad7b6e7590327a0a12d113252da4eb7519d25061fbbe59af79924b10bb7b",
    "browser_tabs": "c13b51389de0271fae1228f21850991c017c3adb5e7435e30c075042869cd569",
    "browser_dom": "1a76111d70b7fdb21c810c914aed620ed234934245757a3e7ffffeb655850a6a",
    "browser_accessibility": "c2bd7d3f05beb4d06fca523b4241703f15f2fb35b78df21e6b6813f5a8fab68d",
    "browser_computed_styles": "4ff5033e65be6ef12473cd368c090f703c801aa54177770e14992aa81c80fd69",
    "browser_wait": "34191fc99a7b59c196a21727f3cfeb9b43646582c7885558b617cafda872a412",
    "browser_screenshot": "c9c70a8bbc6cd4d72e0f5e351972fc3b7de41f5dcee9e9ac452256888107b5a0",
    "browser_pdf": "7206c0356d1628f3aa35196c5a528d4d90e2021e56ea23de34c313319e24ef3a",
    "browser_network": "8b6fae01b006b19e5d18f5ff999f039678ff6d86d5132c41aae4fd334466ba17",
    "browser_core_web_vitals": "b7a412f7aa286d884e8a3babf5af08b800b79fc89231617649ce0037877d2ee9"
}
ARTIFACT_OPERATIONS = {"browser_screenshot", "browser_pdf"}
READ_OPERATIONS = {"browser_tabs", "browser_dom", "browser_accessibility",
                   "browser_computed_styles", "browser_wait", "browser_network",
                   "browser_core_web_vitals"} | ARTIFACT_OPERATIONS

EXTRA_PREFIX = "operation:commands|"


def engine_matches(product, user_agent, engine):
    return (isinstance(product, str) and product.startswith(("Chromium/", "Chrome/", "Edg/"))
            and isinstance(user_agent, str) and "Chrome/" in user_agent
            and (("Edg/" in user_agent) if engine == "edge" else ("Edg/" not in user_agent)))


def operation_batches():
    """Keep short independent fixtures; artifact TTL must not span other cases."""
    groups, pending = [], []
    for name in EXTRA_DEFINITIONS:
        if name in ARTIFACT_OPERATIONS:
            if pending:
                groups.append(tuple(pending))
                pending = []
            groups.append((name,))
        else:
            pending.append(name)
            if len(pending) == 3:
                groups.append(tuple(pending))
                pending = []
    if pending:
        groups.append(tuple(pending))
    return tuple(groups)


def merge_operation_batch(target, names, batch):
    """No missing, duplicate or unreviewed case can silently disappear."""
    cases, errors = batch["cases"], batch["errors"]
    expected = set(names)
    require(len(names) == len(expected) and expected <= set(EXTRA_DEFINITIONS), "invalid case selection")
    require(not (set(cases) & set(errors)) and set(cases) | set(errors) == expected,
            "incomplete or overlapping batch evidence")
    require(not (expected & (set(target["cases"]) | set(target["errors"]))), "duplicate batch evidence")
    metadata = {k: v for k, v in batch.items() if k not in ("cases", "errors")}
    target["cases"].update(cases)
    target["errors"].update(errors)
    target["batches"].update({name: metadata for name in cases})


def extra_evidence(row, identity, run, mode, name):
    """Derive qualification from each operation's actual job and page oracle."""
    batch = row["extra"]["batches"][name]
    require(batch["identity"] == identity and batch["run"] == run and batch["mode"] == mode,
            "foreign extra batch")
    require(batch["installed_before"] == batch["installed_after"]
            == identity["extension_inventory_sha256"], "extension bytes changed")
    require(engine_matches(batch["browser_engine"], batch["browser_user_agent"], run.get("engine", "chromium")),
            "wrong browser engine")
    require(batch["browser_family"] == ("edge" if run.get("engine") == "edge" else "chrome"),
            "paired browser family differs")
    require(batch["wordpress_configured"] is (mode == "wordpress-offline")
            and batch["gateway_pid_before"] != batch["gateway_pid_after"],
            "dependency mode or persistence not verified")
    case = row["extra"]["cases"][name]
    require(case["operation"] == EXTRA_PREFIX + name, "wrong case")
    nonce = case["nonce"]
    require(re.fullmatch(r"[a-f0-9]{32}", nonce), "invalid case nonce")
    origin = batch["origin"]
    require(re.fullmatch(r"http://127\.0\.0\.1:[1-9][0-9]{0,4}", origin), "wrong local origin")
    url = origin + "/case/" + nonce
    tab = case["tab_id"]
    job = case["original"]
    require(type(tab) is int and tab > 0 and job["terminal"] is True
            and job["status"] == "completed" and re.fullmatch(r"browser_[a-f0-9-]{36}", job["job_id"]),
            "invalid terminal job")
    require(case["replay"] == job == case["after_restart"], "replayed or persisted job differs")
    verify_denial(case["foreign_denial"], "browser_device_not_found")
    verify_denial(case["foreign_job_denial"], "browser_job_not_found")
    require(case["before"]["url"] == url, "wrong prerequisite page")
    before, after, final = case["before"], case["after"], case["final"]
    result = job["result"]
    require(final == after, "effect changed after replay or denial")
    require(case["sentinel_unchanged"] is True, "other owned tab changed")
    ids = [nonce, job["job_id"]]
    if name != "browser_tabs":
        negative = case["negative"]
        allowed = ("ELEMENT_NOT_FOUND",) if name in ("browser_fill", "browser_press",
                    "browser_dom", "browser_computed_styles", "browser_wait") else (
            "TAB_NOT_CONTROLLED", "CONTROLLED_TAB_CLOSED")
        require(negative["status"] == "failed" and negative["terminal"] is True
                and negative["code"] in allowed
                and re.fullmatch(r"browser_[a-f0-9-]{36}", negative["job_id"]),
                "negative scenario not rejected")
        ids.append(negative["job_id"])
        verify_denial(case["conflict_denial"], "browser_idempotency_conflict")
        require(result.get("tabId") == tab, "job returned different tab")
    else:
        require(case["negative"] == case["foreign_denial"], "wrong tabs denial")
    if name == "browser_navigate":
        target = origin + "/target/" + nonce
        require(after["url"] == target == result.get("url") and after["title"] == nonce
                and case["redirect_hits"] == case["target_hits"] == 1, "navigation did not reach intended page")
    elif name == "browser_fill":
        require(before["value"] == "initial" and after["value"] == "value-" + nonce
                and after["input_events"] > before["input_events"] and after["url"] == url,
                "actual input value or native input effect differs")
    elif name == "browser_press":
        require(before["presses"] == 0 and after["presses"] == 1 and case["press_hits"] == 1
                and after["url"] == url, "key event missing or duplicated")
    elif name == "browser_reload":
        require(before["document_marker"] != after["document_marker"]
                and before["document_marker"] and after["document_marker"]
                and after["url"] == url and case["case_hits"] == 2,
                "reload did not replace the real document exactly once")
    elif name == "browser_scroll":
        require(before["scroll"] == [0, 0] and after["scroll"] == [35, 120]
                and before["viewport"] == after["viewport"] and after["url"] == url,
                "container offset or viewport differs")
    elif name == "browser_close":
        require(before["present"] is True and after["present"] is False
                and result.get("closed") is True and result.get("verifiedAbsent") is True,
                "owned tab not safely closed")
    elif name in ARTIFACT_OPERATIONS:
        from qa_capture_oracle import verify_capture
        require(before == after, "artifact capture changed the controlled document")
        verify_capture(name, case)
    elif name == "browser_wait":
        # wait_selector is a direct public result, not an observation envelope.
        require(before["ready_count"] == 0 and after["ready_count"] == 1
                and {**before, "ready_count": 1} == after
                and case["wait_running"] is True
                and case["wait_elapsed_ms"] >= 250
                and result.get("matched") is True
                and result.get("element", {}).get("selector") == "#late-ready",
                "real delayed element was not observed on original job")
    elif name in READ_OPERATIONS - {"browser_tabs"}:
        observation = result["observation"]
        require(observation["trust"] == "untrusted_web_content"
                and observation["provenance"]["tabId"] == tab
                and observation["provenance"]["url"] == url
                and observation["truncated"] is False, "observation scope or completeness differs")
        data = observation["data"]
        require(data.get("tabId") == tab, "observation tab differs")
        if name == "browser_dom":
            from html.parser import HTMLParser
            class ProofParser(HTMLParser):
                def __init__(self):
                    super().__init__(convert_charrefs=True)
                    self.heading = []
                    self.in_heading = False
                    self.ids = []
                    self.unsafe = False
                def handle_starttag(self, tag, attrs):
                    fields = dict(attrs)
                    if "id" in fields:
                        self.ids.append(fields["id"])
                    if tag == "h2":
                        self.in_heading = True
                    if tag == "script" or "value" in fields:
                        self.unsafe = True
                def handle_endtag(self, tag):
                    if tag == "h2":
                        self.in_heading = False
                def handle_data(self, text):
                    if self.in_heading:
                        self.heading.append(text)
            html = data["html"]
            parser = ProofParser()
            parser.feed(html)
            require(before == after and before["proof_text"] == "QA " + nonce
                    and "".join(parser.heading) == before["proof_text"]
                    and parser.ids.count("proof") == 1 and not parser.unsafe
                    and "private-" + nonce not in html and data["formValuesOmitted"] is True
                    and data["scriptsOmitted"] is True, "scoped DOM or privacy differs")
        elif name == "browser_accessibility":
            def ax_value(value):
                return value.get("value") if isinstance(value, dict) else value
            nodes = data["nodes"]
            hits = [n for n in nodes if ax_value(n.get("role")) == "button"
                    and ax_value(n.get("name")) == before["key_name"] and not n.get("ignored")]
            require(before == after and before["key_name"] == "QA key " + nonce
                    and before["key_count"] == 1 and len(hits) == 1
                    and type(hits[0].get("backendDOMNodeId")) is int
                    and hits[0]["backendDOMNodeId"] > 0, "accessible name/role differs")
        elif name == "browser_computed_styles":
            require(before == after and before["styles"] == {
                    "color": "rgb(23, 45, 67)", "font-size": "19px", "width": "123px"}
                    and data["styles"] == before["styles"], "computed style differs")
        elif name == "browser_network":
            resource_path = "/style/" + nonce
            resources = data["resources"]
            matches = [r for r in resources if r.get("path") == resource_path]
            require(before == after and before["stylesheet_loaded"] is True
                    and case["style_hits"] == 1 and data["origin"] == origin
                    and data["truncated"] is False and len(matches) == 1
                    and matches[0]["type"] == "Stylesheet" and matches[0]["mime"] == "text/css"
                    and re.fullmatch(r"[a-f0-9]{64}", matches[0]["id"])
                    and not ({"data", "body", "headers"} & matches[0].keys()),
                    "actual loaded resource differs from network inventory")
        elif name == "browser_core_web_vitals":
            from math import isfinite
            nav = case["navigation_oracle"]
            measured = data["navigation"]
            require(before == after and data["provider"] == "chrome_cdp_and_performance_observer"
                    and data["sampleMs"] == 2000 and data["elapsedMs"] >= 1800
                    and nav["type"] == measured["type"]
                    and nav["transferBytes"] == measured["transferBytes"]
                    and all(isinstance(nav[k], (int, float)) and isfinite(nav[k])
                            and isinstance(measured[k], (int, float)) and isfinite(measured[k])
                            and abs(nav[k] - measured[k]) <= 1
                            for k in ("responseStartMs", "domInteractiveMs", "domContentLoadedMs", "loadMs"))
                    and nav["loadMs"] > 0 and case["wait_running"] is True
                    and case["long_task_oracle_ms"] >= 100
                    and data["mainThread"]["supported"] is True
                    and any(task["durationMs"] >= 100 for task in data["mainThread"]["tasks"])
                    and data["durationDeltasMs"]["TaskDuration"] >= 90,
                    "real navigation or main-thread sample differs")
        else:
            raise ValueError("unreviewed read")
    elif name == "browser_tabs":
        require(before == after and case["owned_urls_before"] == case["owned_urls_after"]
                and case["owned_urls_before"], "list operation changed actual pages")
        tabs = result.get("tabs")
        require(isinstance(tabs, list) and result.get("count") == len(tabs)
                and sorted(t["url"] for t in tabs) == case["owned_urls_before"]
                and any(t.get("tabId") == tab or t.get("id") == tab for t in tabs),
                "owned tab inventory differs from independent page oracle")
    else:
        raise ValueError("unreviewed operation")
    require(len(ids) == len(set(ids)), "reused case identity")
    return tuple(ids)


def make_extra_verifier(name):
    def verify(row, identity, run, mode):
        return extra_evidence(row, identity, run, mode, name)
    return verify


# Reviewed exact-contract adapters. Adding a producer alone cannot earn credit.
# Each adapter owns its exact identity, contract digest, required checks and
# independent oracle. No generic event-to-PASS path exists.
ADAPTERS = {
    OPEN: ("canonical-browser-open-v1", OPEN_DEFINITION, OPEN_CHECKS, open_evidence),
    CLICK: ("canonical-browser-click-v1", CLICK_DEFINITION, OPEN_CHECKS, click_evidence),
    **{EXTRA_PREFIX + name: ("canonical-" + name + "-v1", definition, OPEN_CHECKS, make_extra_verifier(name))
       for name, definition in EXTRA_DEFINITIONS.items()},
}
# Future real-client/interface adapters are separately reviewed and never inherit
# an operation's PASS. Until implemented they remain explicitly MISSING.
INTERFACE_ADAPTERS = {}


def summarize(operations, frozen, observations, identity, run, blocked=None, frozen_details=None):
    validate_frozen(frozen)
    passed = {}
    errors = []
    statuses = {}
    all_ids = set()
    require(set(observations) <= set(MODES), "unreviewed scenario")
    for key, (adapter, expected_definition, checks, verifier) in ADAPTERS.items():
        if key not in operations:
            continue
        if operations[key]["definition_sha256"] != expected_definition or operations[key]["checks"] != checks:
            statuses[key] = "BLOCKED"
            errors.append(key + ": contract changed; adapter review required")
            continue
        if blocked or not identity:
            statuses[key] = "BLOCKED" if blocked else "MISSING"
            continue
        verified = {}
        for mode in MODES:
            row = observations.get(mode)
            if key == OPEN and row and row.get("open_error"):
                statuses[key] = "FAIL"
                errors.append(key + "/" + mode + ": " + row["open_error"])
                continue
            extra_name = key.removeprefix(EXTRA_PREFIX)
            if key not in (OPEN, CLICK) and (not row or extra_name not in row.get("extra", {}).get("cases", {})):
                if row and row.get("extra", {}).get("errors", {}).get(extra_name):
                    statuses[key] = "FAIL"
                    errors.append(key + "/" + mode + ": " + row["extra"]["errors"][extra_name])
                continue
            if row is None or (key == CLICK and "click" not in row):
                if row and key == CLICK and row.get("click_error"):
                    errors.append(key + "/" + mode + ": " + row["click_error"])
                    statuses[key] = "FAIL"
                continue
            try:
                verified[mode] = verifier(row, identity, run, mode)
            except (ValueError, KeyError, TypeError, AttributeError, OSError, sp.SubprocessError) as error:
                errors.append(key + "/" + mode + ": " + (str(error) if isinstance(error, (ValueError, KeyError, TypeError, AttributeError)) else type(error).__name__))
                statuses[key] = "FAIL"
        if set(verified) != set(MODES) or statuses.get(key) == "FAIL":
            statuses.setdefault(key, "PARTIAL" if verified else "MISSING")
            continue
        ids = [x for evidence in verified.values() for x in evidence]
        if len(set(ids)) != len(ids) or set(ids) & all_ids:
            statuses[key] = "FAIL"
            errors.append(key + ": reused execution or job identity")
            continue
        all_ids.update(ids)
        statuses[key] = "PASS"
        passed[key] = {"adapter": adapter, "scenarios": list(MODES),
                       "scope": "public MCP, isolated " + run.get("engine", "chromium"),
                       "evidence_sha256": {m: digest(observations[m] if key == OPEN else
                          observations[m]["click"] if key == CLICK else observations[m]["extra"]["cases"][key.removeprefix(EXTRA_PREFIX)])
                           for m in MODES}}
    ledger = []
    for key, definition in sorted(operations.items()):
        status = statuses.get(key, "MISSING")
        ledger.append({"key": key, **definition, "status": status, "evidence": passed.get(key)})
    missing_frozen = sorted(frozen.keys() - operations.keys())
    changed_frozen = sorted(k for k in frozen.keys() & operations.keys()
                            if frozen[k] != operations[k]["checks"])
    changed_definitions = sorted(k for k in frozen.keys() & operations.keys()
                                 if frozen_details is not None
                                 and frozen_details[k] != operations[k])
    frozen_pass = sum(k in frozen and k not in changed_frozen
                      and k not in changed_definitions for k in passed)
    # This additional metric does not replace or shrink the frozen denominator.
    nonexecuting = (["contract", "negative"], ["instruction-contract", "client-execution"])
    executable = {k for k, v in operations.items() if v["checks"] not in nonexecuting}
    executable_frozen = {k for k, v in frozen.items() if v not in nonexecuting}
    counts = dict(Counter(x["status"] for x in ledger))
    by_kind = {}
    for row in ledger:
        group = by_kind.setdefault(row["component"], Counter())
        group[row["status"]] += 1
    # Interface acceptance is separate, and never inherits an operation PASS.
    # A reviewed real-client adapter is required before any of these can pass.
    critical = {key: "MISSING" for key in (*CRITICAL, *STRUCTURAL_CRITICAL)}
    for key, verifier in INTERFACE_ADAPTERS.items():
        require(key in critical, "unknown critical interface adapter")
        try:
            critical[key] = "PASS" if verifier(observations, identity, run) else "MISSING"
        except (ValueError, KeyError, TypeError, AttributeError) as error:
            critical[key] = "FAIL"
            errors.append(key + ": " + str(error))
    report = {
        "schema": 1, "scope": "exact public-operation E2E; not ChatGPT release acceptance",
        "run": run, "identity": identity, "catalog_sha256": digest(operations),
        "frozen_source": FROZEN_SOURCE, "frozen_sha256": FROZEN_DIGEST,
        "current": {"total": len(operations), "pass": len(passed), "counts": counts,
                    "percent": round(100 * len(passed) / len(operations), 6),
                    "remaining_50": max(0, (len(operations) + 1) // 2 - len(passed))},
        "frozen": {"total": FROZEN_TOTAL, "pass": frozen_pass,
                   "percent": round(100 * frozen_pass / FROZEN_TOTAL, 6),
                   "remaining_50": max(0, (FROZEN_TOTAL + 1) // 2 - frozen_pass),
                   "removed": missing_frozen, "changed_requirements": changed_frozen,
                   "changed_definitions": changed_definitions,
                   "definition_sha256": digest(frozen_details) if frozen_details is not None else None},
        "executable_subset": {"current_total": len(executable),
                              "current_pass": len(executable & passed.keys()),
                              "frozen_total": len(executable_frozen),
                              "frozen_pass": sum(k in executable_frozen and k not in changed_frozen
                                                 and k not in changed_definitions for k in passed)},
        "by_kind": {k: dict(v) for k, v in by_kind.items()},
        "critical_interfaces": critical,
        "structural_regressions": {key: critical[key] for key in STRUCTURAL_CRITICAL},
        "actual_chatgpt_acceptance": critical["acceptance-chatgpt"],
        "blocked_reason": blocked, "evidence_errors": errors,
        "ledger_sha256": digest(ledger), "gate": "BLOCKED"}
    if (len(passed) == len(operations) and frozen_pass == FROZEN_TOTAL
            and not missing_frozen and not changed_frozen and not changed_definitions and not blocked and not errors
            and all(x == "PASS" for x in critical.values())
            and report["actual_chatgpt_acceptance"] == "PASS"):
        report["gate"] = "PASS"
    return report, ledger


def run_identity(engine):
    return {"source": git(REPO, "rev-parse", "HEAD"), "engine": engine,
            "run_id": os.environ.get("GITHUB_RUN_ID", "local"),
            "attempt": os.environ.get("GITHUB_RUN_ATTEMPT", "local")}


def measure(out, baseline, engine="chromium", selected_mode=None):
    require(selected_mode is None or selected_mode in MODES, "invalid dependency mode")
    modes = MODES if selected_mode is None else (selected_mode,)
    out.mkdir(parents=True, exist_ok=False)
    run = run_identity(engine)
    started = time.monotonic()
    events = []

    def checkpoint(stage, mode=None, operation=None):
        event = {"stage": stage, "mode": mode, "operation": operation,
                 "elapsed_ms": round((time.monotonic() - started) * 1000)}
        events.append(event)
        write_checkpoint(out / "diagnostic-progress.json", {
            "schema": 1, "certification": False, "run": run, "events": events})
        print("QA_PROGRESS " + json.dumps(event, sort_keys=True), flush=True)

    def save_partial():
        write_checkpoint(out / "diagnostic-observations.json", {
            "schema": 1, "certification": False, "run": run,
            "observations": observations})

    checkpoint("inventory-start")
    details = frozen_catalog(baseline)
    frozen = {k: v["checks"] for k, v in details.items()}
    operations = inventory(ROOT)
    checkpoint("inventory-returned")
    identity, blocked, observations = None, None, {}
    try:
        identity = package_identity()
    except (OSError, ValueError, KeyError, sp.SubprocessError) as error:
        blocked = "canonical distribution not qualified: " + type(error).__name__ + ": " + str(error)
    if identity:
        from qa_operational_browser import collect
        from qa_operational_actions import collect_batch
        for mode in modes:
            observations[mode] = {}
            checkpoint("open-click-start", mode)
            try:
                observations[mode].update(collect(identity, run, mode))
            except Exception as error:
                observations[mode]["open_error"] = safe_error(error)
            save_partial()
            checkpoint("open-click-returned", mode)
            extra = {"cases": {}, "errors": {}, "batches": {}}
            observations[mode]["extra"] = extra
            for names in operation_batches():
                label = ",".join(names)
                checkpoint("batch-start", mode, label)
                try:
                    batch = collect_batch(identity, run, mode, checkpoint=checkpoint, names=names)
                    merge_operation_batch(extra, names, batch)
                except Exception as error:
                    # Each batch has its own disposable profile and gateway.
                    # Never redispatch an uncertain case, even after timeout.
                    extra["errors"].update({name: safe_error(error) for name in names})
                save_partial()
                checkpoint("batch-returned", mode, label)
    checkpoint("summarize-start")
    report, ledger = summarize(operations, frozen, observations, identity, run, blocked, details)
    write(out / "frozen.json", frozen)
    write(out / "frozen-catalog.json", details)
    write(out / "observations.json", observations)
    write(out / "ledger.json", ledger)
    write(out / "report.json", report)
    checkpoint("report-written")
    print(json.dumps({k: report[k] for k in ("current", "frozen", "gate", "blocked_reason",
                                               "evidence_errors", "actual_chatgpt_acceptance")},
                     ensure_ascii=True), flush=True)
    return int(bool(blocked or report["evidence_errors"]))


def verify_report(out, expected_run, expected_mode=None, context=None):
    stored = read(out / "report.json")
    require(stored["run"] == expected_run and not stored["blocked_reason"],
            "missing exact hosted evidence or blocked run")
    identity, operations, details = context if context is not None else (
        package_identity(), inventory(ROOT), frozen_from_git())
    require(read(out / "frozen-catalog.json") == details, "frozen definitions differ from immutable source")
    observations = read(out / "observations.json")
    if expected_mode is not None:
        require(set(observations) == {expected_mode}, "wrong or missing dependency shard")
        extra = observations[expected_mode]["extra"]
        require(set(extra["cases"]) == set(EXTRA_DEFINITIONS) and not extra["errors"]
                and set(extra["batches"]) == set(EXTRA_DEFINITIONS), "incomplete operation shard")
    report, ledger = summarize(operations, read(out / "frozen.json"),
                               observations, identity, expected_run,
                               frozen_details=details)
    require(report == stored and ledger == read(out / "ledger.json"),
            "operational report or evidence differs from independent recomputation")
    return report


def gh_json(endpoint):
    return json.loads(sp.check_output(["gh", "api", endpoint], text=True, timeout=60))


def hosted(repo, source):
    require(re.fullmatch(r"[a-zA-Z0-9_.-]+/[a-zA-Z0-9_.-]+", repo), "invalid repo")
    require(source == git(REPO, "rev-parse", "HEAD"), "wrong delivery checkout")
    url = f"repos/{repo}/actions/workflows/qa-operational.yml/runs?head_sha={source}&per_page=100"
    def latest():
        runs = [r for r in gh_json(url)["workflow_runs"] if r["head_sha"] == source
                and r["head_branch"] == "RpConnectorSystem" and r["path"] == WORKFLOW
                and r["event"] in ("push", "workflow_dispatch")]
        require(runs, "no exact operational certification run")
        return max(runs, key=lambda x: x["id"])
    run = latest()
    require(run["status"] == "completed" and run["conclusion"] == "success",
            "latest operational certification run is not successful")
    base = f"repos/{repo}/actions/runs/{run['id']}"
    jobs = gh_json(base + "/jobs?filter=latest&per_page=100")
    expected_names = {f"{JOB} ({engine}, {mode})"
                      for engine in ("chromium", "edge") for mode in MODES}
    require(jobs["total_count"] == len(expected_names) and len(jobs["jobs"]) == len(expected_names)
            and {j["name"] for j in jobs["jobs"]} == expected_names
            and all(j["conclusion"] == "success" for j in jobs["jobs"]),
            "browser certification job failed, skipped or missing")
    metadata = gh_json(base + "/artifacts?per_page=100")
    reports = []
    identity, operations, details = package_identity(), inventory(ROOT), frozen_from_git()
    frozen = {k: v["checks"] for k, v in details.items()}
    for engine in ("chromium", "edge"):
        expected = {"source": source, "run_id": str(run["id"]), "attempt": str(run["run_attempt"]),
                    "engine": engine}
        observations = {}
        for mode in MODES:
            name = ARTIFACT + "-" + engine + "-" + mode
            artifacts = [a for a in metadata["artifacts"] if a["name"] == name and not a["expired"]]
            require(len(artifacts) == 1, "missing or ambiguous operational evidence artifact")
            with tempfile.TemporaryDirectory() as temp:
                sp.run(["gh", "run", "download", str(run["id"]), "--repo", repo, "--name", name,
                        "--dir", temp], check=True, timeout=120)
                directory = Path(temp)
                shard = verify_report(directory, expected, mode, (identity, operations, details))
                require(not shard["evidence_errors"], "shard contains evidence errors")
                observations[mode] = read(directory / "observations.json")[mode]
        report, _ = summarize(operations, frozen, observations, identity, expected, frozen_details=details)
        reports.append(report)
    current = latest()
    require((current["id"], current["run_attempt"], current["conclusion"]) ==
            (run["id"], run["run_attempt"], "success"), "run changed during verification")
    require(all(report["gate"] == "PASS" for report in reports), "operational release BLOCKED")
    print("OPERATIONAL_USABILITY_PASS", source)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="action", required=True)
    m = sub.add_parser("measure")
    m.add_argument("--out", type=Path, required=True)
    m.add_argument("--baseline", type=Path, required=True)
    m.add_argument("--engine", choices=("chromium", "edge"), default="chromium")
    m.add_argument("--mode", choices=MODES, help="Collect one dependency shard; never certify it alone")
    h = sub.add_parser("verify-hosted")
    h.add_argument("--repo", required=True)
    h.add_argument("--source", required=True)
    args = parser.parse_args()
    if args.action == "measure":
        return measure(args.out, args.baseline, args.engine, args.mode)
    hosted(args.repo, args.source)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
