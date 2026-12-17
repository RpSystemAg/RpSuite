"""Short lived independent observations of the disposable QA profile."""
from pathlib import Path
import json
import os
import shutil
import subprocess
import time
import tempfile

from qa_operational import require


class BrowserObserver:
    """Playwright auto-attaches to pages. Disconnect before dispatching any input."""

    def __init__(self, pw, profile, extension, engine):
        executable = pw.chromium.executable_path
        if engine == "edge":
            executable = shutil.which("microsoft-edge") or shutil.which("microsoft-edge-stable")
            if os.name == "nt":
                executable = next((str(p) for key in ("PROGRAMFILES(X86)", "PROGRAMFILES", "LOCALAPPDATA")
                                   if os.getenv(key) and (p := Path(os.environ[key]) / "Microsoft/Edge/Application/msedge.exe").is_file()), None)
        require(executable, "requested browser executable unavailable")
        worker = json.loads((extension / "manifest.json").read_bytes())["background"]["service_worker"]
        self.worker_path = "/" + worker.lstrip("/")
        profile.mkdir()
        self.pw = pw
        self.browser = None
        with tempfile.TemporaryFile() as diagnostics:
            self.process = subprocess.Popen([
                executable, f"--user-data-dir={profile}",
                "--remote-debugging-address=127.0.0.1", "--remote-debugging-port=0",
                f"--disable-extensions-except={extension}", f"--load-extension={extension}",
                "--no-first-run", "--no-default-browser-check", "--disable-background-mode",
                # Keep the isolated renderer schedulable when a different test window
                # covers it, just as Playwright does when it launches Chromium itself.
                "--disable-backgrounding-occluded-windows",
                "--disable-background-networking", "--window-size=1280,900", "about:blank"],
                stdout=subprocess.DEVNULL, stderr=diagnostics)
            try:
                active = profile / "DevToolsActivePort"
                deadline = time.monotonic() + 30
                while self.process.poll() is None and time.monotonic() < deadline:
                    lines = active.read_text().splitlines() if active.is_file() else []
                    if len(lines) >= 2 and lines[0].isdigit() and lines[1].startswith("/devtools/browser/"):
                        self.endpoint = f"ws://127.0.0.1:{int(lines[0])}{lines[1]}"
                        return
                    time.sleep(.1)
                diagnostics.seek(0)
                startup = diagnostics.read(16384).lower()
                reason = "timeout" if self.process.poll() is None else "exit=" + str(self.process.returncode)
                for marker, category in ((b"no usable sandbox", "sandbox"), (b"failed to move to new namespace", "namespace"),
                                         (b"missing x server", "display"), (b"error while loading shared libraries", "library")):
                    if marker in startup:
                        reason += " " + category
                        break
                require(False, "isolated browser startup failed: " + reason)
            except BaseException:
                self.stop()
                raise

    def stop(self):
        if self.process.poll() is None:
            self.process.terminate()
            try:
                self.process.wait(timeout=10)
            except subprocess.TimeoutExpired:
                self.process.kill()
                self.process.wait(timeout=5)

    @property
    def context(self):
        if self.browser is None:
            self.browser = self.pw.chromium.connect_over_cdp(self.endpoint, no_defaults=True, timeout=15000)
            require(len(self.browser.contexts) == 1, "ambiguous QA browser context")
        return self.browser.contexts[0]

    def worker(self):
        def match(worker):
            return worker.url.startswith("chrome-extension://") and worker.url.endswith(self.worker_path)
        workers = [w for w in self.context.service_workers if match(w)]
        require(len(workers) <= 1, "multiple matching extension workers")
        return workers[0] if workers else self.context.wait_for_event("serviceworker", predicate=match, timeout=30000)

    def release(self):
        if self.browser is not None:
            self.browser.close()
            self.browser = None

    @staticmethod
    def foreground(page):
        page.bring_to_front()
        # A covered window may not receive animation frames. Poll through the
        # observer without adding an animation loop to the document being measured.
        deadline = time.monotonic() + 8
        while page.evaluate("() => document.visibilityState") != "visible":
            require(time.monotonic() < deadline, "fixture tab did not become visible before dispatch")
            time.sleep(.1)

    @staticmethod
    def settled_viewport(page, expected=None):
        deadline = time.monotonic() + 15
        previous = None
        stable_since = None
        while True:
            size = page.evaluate("() => [innerWidth, innerHeight]")
            now = time.monotonic()
            if size != previous:
                previous, stable_since = size, now
            elif now - stable_since >= 1 and (expected is None or size == expected):
                return size
            require(now < deadline, "viewport did not stabilize: expected " + str(expected) + ", observed " + str(size))
            time.sleep(.2)

    @staticmethod
    def target(page):
        session = page.context.new_cdp_session(page)
        try:
            return session.send("Target.getTargetInfo")["targetInfo"]["targetId"]
        finally:
            session.detach()

    def find(self, target):
        for page in self.context.pages:
            if not page.is_closed() and self.target(page) == target:
                return page
        # A stale Playwright list cannot on its own prove a successful close.
        session = self.browser.new_browser_cdp_session()
        try:
            targets = session.send("Target.getTargets")["targetInfos"]
            require(all(t["targetId"] != target for t in targets), "live target missing from observer")
        finally:
            session.detach()
        return None

    def close(self):
        try:
            if self.process.poll() is None:
                self.context
                self.browser.new_browser_cdp_session().send("Browser.close")
                self.process.wait(timeout=10)
        finally:
            self.stop()
