"""Smoke-test an installed RpSuite bridge against a running, unpaired Local agent."""
import argparse
import json
from pathlib import Path
import struct
import subprocess
from tempfile import TemporaryDirectory
import time
from urllib.request import urlopen
from uuid import uuid4


EXTENSION_ID = "ocpopmjnfhmpbijhghggejdohfakfkpg"
ORIGIN = f"chrome-extension://{EXTENSION_ID}/"


def frame(value):
    raw = json.dumps(value).encode()
    return struct.pack("<I", len(raw)) + raw


def replies(payload):
    while payload:
        length, = struct.unpack_from("<I", payload)
        assert len(payload) >= 4 + length
        yield json.loads(payload[4:4 + length])
        payload = payload[4 + length:]


def health():
    with urlopen("http://127.0.0.1:19487/health", timeout=4) as response:
        return json.load(response)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("install", type=Path)
    parser.add_argument("--chrome", type=Path)
    parser.add_argument("--profile", type=Path)
    parser.add_argument("--fresh-chromium", action="store_true")
    args = parser.parse_args()
    status = health()
    assert status["component"] == "rp_local_agent" and not status["wordpress_paired"]
    assert status["browser"]["standalone_browser_ready"]
    dependencies = args.install / "Dipendenze"
    if not dependencies.is_dir():
        dependencies = args.install
    host = dependencies / "native-host/RpSuite-NativeHost.exe"
    invalid_origin = subprocess.run([host, "chrome-extension://" + "a" * 32 + "/"],
                                    input=b"", capture_output=True, timeout=5)
    assert invalid_origin.returncode == 2 and not invalid_origin.stdout
    oversized = subprocess.run([host, ORIGIN], input=struct.pack("<I", 16385),
                               capture_output=True, timeout=5)
    assert oversized.returncode == 3 and not oversized.stdout
    bootstrap = {"type": "bootstrap", "hello_ack_version": 1, "extension_id": EXTENSION_ID,
                 "profile_instance_id": str(uuid4()), "browser_family": "chrome"}
    result = subprocess.run([host, ORIGIN], input=frame({}) + frame(bootstrap) + frame(bootstrap),
                            capture_output=True, timeout=20, check=True)
    denied, first, second = replies(result.stdout)
    assert denied == {"ok": False, "code": "native_invalid_bootstrap"}
    for reply in (first, second):
        assert reply["ok"] and reply["protocol_version"] == 2
        assert reply["extension_ws_url"].startswith("ws://127.0.0.1:19487/browser-bridge/extension/")
        assert reply["identity"] and "cdp_ws_url" not in reply
    assert first["browser_session_id"] == second["browser_session_id"]
    assert first["extension_ws_url"] != second["extension_ws_url"]
    print("Native Messaging: invalid origin, framing, bootstrap and token rotation passed")

    if args.chrome or args.fresh_chromium:
        from playwright.sync_api import sync_playwright

        extension = (args.install / "BrowserExtension").resolve()
        manifest = json.loads((extension / "manifest.json").read_bytes())
        with TemporaryDirectory(prefix="rpsuite-chrome-test-") as fresh, sync_playwright() as playwright:
            profile = args.profile if args.profile is not None else Path(fresh)
            chrome = args.chrome if args.chrome is not None else playwright.chromium.executable_path
            previous_worker = None
            for attempt in range(2):
                with playwright.chromium.launch_persistent_context(
                    profile, executable_path=chrome, headless=True,
                    args=[f"--disable-extensions-except={extension}", f"--load-extension={extension}"]
                ) as context:
                    worker = next(iter(context.service_workers), None)
                    if worker is None:
                        worker = context.wait_for_event("serviceworker", timeout=15000)
                    assert worker.url.startswith(ORIGIN)
                    deadline = time.monotonic() + 20
                    while time.monotonic() < deadline:
                        sessions = health()["browser_bridge"]["sessions"]
                        matching = [session for session in sessions
                                    if session["connected"] and session["extension_id"] == EXTENSION_ID
                                    and session["extension_version"] == manifest["version"]
                                    and session["worker_instance_id"] != previous_worker]
                        if len(matching) == 1:
                            previous_worker = matching[0]["worker_instance_id"]
                            break
                        time.sleep(0.5)
                    else:
                        raise AssertionError("Chrome did not establish its Native Messaging session")
                print(f"Chrome bootstrap passed, launch {attempt + 1}")


if __name__ == "__main__":
    main()
