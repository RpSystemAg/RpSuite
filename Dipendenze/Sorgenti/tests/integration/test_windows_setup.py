"""Exercise the distributed installer using the current user on a disposable Windows runner."""
from hashlib import sha256
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import sys
from tempfile import TemporaryDirectory
from time import monotonic, sleep
from urllib.error import URLError
from urllib.request import urlopen
from zipfile import ZipFile

sys.dont_write_bytecode = True
from test_embedded_powershell import test_agent_shell, test_embedded_powershell


def registrations():
    import winreg
    for browser in ("Google\\Chrome", "Microsoft\\Edge"):
        name = rf"Software\{browser}\NativeMessagingHosts\com.rpsuite.browser_bridge"
        for view in (winreg.KEY_WOW64_32KEY, winreg.KEY_WOW64_64KEY):
            try:
                with winreg.OpenKey(winreg.HKEY_CURRENT_USER, name, 0, winreg.KEY_READ | view) as key:
                    value, _ = winreg.QueryValueEx(key, "")
            except FileNotFoundError:
                value = None
            yield browser, view, value


def verify_official_metadata(delivery, name):
    """Verify administrative bytes against the exact checked-out official Git object."""
    prefix = ["git", "-C", str(delivery)]
    head_blob = subprocess.check_output(prefix + ["rev-parse", "HEAD:" + name], text=True).strip()
    actual_blob = subprocess.check_output(prefix + ["hash-object", "--no-filters", str(delivery / name)], text=True).strip()
    assert actual_blob == head_blob, name


def verify_delivery(delivery, source=None, official=False):
    source = Path(source).resolve() if source is not None else Path(__file__).resolve().parents[2]
    sys.path.insert(0, str(source / "tools"))
    from build_windows_rebuilt import DISTRIBUTION_REPOSITORY_FILES, VERSION
    from check_delivery_layout import verify_layout
    from release import load_component

    verify_layout(delivery)
    if official:
        branch = subprocess.check_output(["git", "-C", str(delivery), "branch", "--show-current"], text=True).strip()
        head = subprocess.check_output(["git", "-C", str(delivery), "rev-parse", "HEAD"], text=True).strip()
        assert branch == "RpConnectorSystem" or (
            os.environ.get("GITHUB_ACTIONS") == "true"
            and os.environ.get("GITHUB_REF") == "refs/heads/RpConnectorSystem"
            and os.environ.get("GITHUB_SHA") == head), "not an exact official checkout"
    dependencies = delivery / "Dipendenze"
    commit = subprocess.check_output(["git", "-C", source, "rev-parse", "HEAD"], text=True).strip()
    assert (dependencies / "RELEASE-SOURCE.txt").read_text(encoding="ascii").strip() == commit
    if official:
        verify_official_metadata(delivery, "Dipendenze/INSTALLAZIONE.md")
    else:
        assert (dependencies / "INSTALLAZIONE.md").read_bytes() == (source / "docs/prima-di-installare.md").read_bytes()
    for name in DISTRIBUTION_REPOSITORY_FILES:
        if official and name == ".github/workflows/distribution.yml":
            # Official repository governance may advance after a binary build.
            # Bind the actual workflow to the checked-out official commit,
            # while retaining the historical workflow in the exact source ZIP.
            verify_official_metadata(delivery, name)
        else:
            assert (delivery / name).read_bytes() == (source / name).read_bytes(), name
    archive, = dependencies.glob("RpSuite-sorgenti-*.zip")
    tracked = subprocess.check_output(["git", "-C", source, "ls-files", "-z"]).decode().split("\0")[:-1]
    with ZipFile(archive) as bundle:
        assert len(bundle.namelist()) == len(tracked)
        for name in tracked:
            assert bundle.read(f"RpSuite/{name}") == (source / name).read_bytes(), name
    sums = delivery / "Dipendenze/SHA256SUMS.txt"
    listed = set()
    for line in sums.read_text(encoding="utf-8").splitlines():
        expected, name = line.split("  ", 1)
        assert name not in listed
        listed.add(name)
        path = (delivery / name).resolve()
        assert path.is_relative_to(delivery) and sha256(path.read_bytes()).hexdigest() == expected, name
    actual = {p.relative_to(delivery).as_posix() for p in delivery.rglob("*")
              if p.is_file() and ".git" not in p.relative_to(delivery).parts and p != sums}
    assert actual == listed

    wordpress, _ = load_component(source / "apps/wordpress/rpsuite-unified-control", "MANIFEST.json")
    check_component_archive(delivery / "RpSuite-WordPress.zip", "rpsuite-unified-control", wordpress)

    chrome, _ = load_component(source / "apps/chrome", "COMPONENT-MANIFEST.json", is_chrome=True)
    chrome_archive, = dependencies.glob("RpSuite-Chrome-[0-9]*.zip")
    check_component_archive(chrome_archive, "BrowserExtension", chrome)
    browser = delivery / "BrowserExtension"
    assert {file.relative_to(browser).as_posix() for file in browser.rglob("*") if file.is_file()} == set(chrome)
    for name, expected in chrome.items():
        assert (browser / name).read_bytes() == expected, name

    agent_source = source / "apps/windows/agent/rp_local_agent"
    agent_delivery = dependencies / "rp_local_agent"
    agent_files = {file.relative_to(agent_source).as_posix() for file in agent_source.rglob("*")
                   if file.is_file() and "__pycache__" not in file.parts and file.suffix != ".pyc"}
    assert {file.relative_to(agent_delivery).as_posix() for file in agent_delivery.rglob("*") if file.is_file()} == agent_files
    for name in sorted(agent_files):
        expected = (agent_source / name).read_bytes()
        if name == "__init__.py":
            expected = expected.replace(b"\r\n", b"\n")
            assert expected.count(b"__release__ = __version__") == 1
            expected = expected.replace(b"__release__ = __version__", f"__release__ = {VERSION!r}".encode("ascii"))
        assert (agent_delivery / name).read_bytes() == expected, name
    print(f"Delivery verified: {len(tracked)} source files, {len(listed)} distribution hashes", flush=True)
    print(f"Components match source {commit}: {len(wordpress)} WordPress, {len(chrome)} Chrome, {len(agent_files)} Local files", flush=True)


def check_component_archive(path, prefix, files):
    with ZipFile(path) as archive:
        expected_names = {f"{prefix}/{name}" for name in files}
        assert len(archive.namelist()) == len(expected_names) and set(archive.namelist()) == expected_names, path
        for name, expected in files.items():
            assert archive.read(f"{prefix}/{name}") == expected, (path, name)


def check_payload(install, delivery):
    records = json.loads((install / "FILE-INTEGRITY.json").read_bytes())["files"]
    for name, expected in records.items():
        installed = (install / name).resolve()
        assert installed.is_relative_to(install)
        data = installed.read_bytes()
        assert len(data) == expected["size"] and sha256(data).hexdigest() == expected["sha256"], name
        if name == "Resources/RpSuite-WordPress.zip":
            portable = delivery / "RpSuite-WordPress.zip"
        elif name == "RpSuite-Local.exe" or name.startswith("BrowserExtension/"):
            portable = delivery / name
        else:
            portable = delivery / "Dipendenze" / name
        assert portable.read_bytes() == data, name
    print(f"Installed payload verified against the portable files: {len(records)}", flush=True)


def verify_installer_branding(delivery):
    update = delivery / "Dipendenze/Aggiorna-RpSuite-ProgramFiles.exe"
    script = """
Add-Type -AssemblyName System.Drawing
foreach ($file in @('Setup.exe', 'Dipendenze/Aggiorna-RpSuite-ProgramFiles.exe')) {
    $item = Get-Item -LiteralPath $file
    if ($item.VersionInfo.CompanyName.Trim() -cne 'RpSystem') { throw "Wrong publisher: $file" }
    $icon = [Drawing.Icon]::ExtractAssociatedIcon($item.FullName)
    if (!$icon) { throw "Missing executable icon: $file" }
    $icon.Dispose()
}
"""
    assert update.is_file()
    subprocess.run(["powershell.exe", "-NoProfile", "-NonInteractive", "-Command", script],
                   cwd=delivery, check=True, timeout=30)


def verify_playwright_on_long_path(install, delivery):
    from build_windows_rebuilt import PLAYWRIGHT_VERSION, windows_extended_path

    original = delivery / "Dipendenze/runtime/windows-x64-3.15.2"
    with TemporaryDirectory(prefix="rpsuite-path-") as directory:
        scratch = windows_extended_path(Path(directory))
        # Keep the executable itself under MAX_PATH and cross it at the native wheel.
        runtime_tail = Path("agent-caffè") / original.name
        padding = 225 - len(str(Path(directory) / runtime_tail / "python.exe")) - 1
        assert 1 <= padding <= 255
        target = scratch / ("a" * padding)
        runtime = target / runtime_tail
        try:
            shutil.copytree(windows_extended_path(original), runtime)
            native, = (runtime / "Lib/site-packages/greenlet").glob("_greenlet*.pyd")
            assert len(str(native)) - 4 >= 260
            script = """
import sys
import json
from tempfile import TemporaryDirectory
from pathlib import Path
from zipfile import ZipFile
from playwright.sync_api import sync_playwright
sys.path.insert(0, sys.argv[1])
from rp_local_agent.browser_provider import BrowserProvider

with TemporaryDirectory() as state:
    provider = BrowserProvider(Path(state))
    try:
        status = provider.status()
        assert status["configured"] and status["browser_executable"], status
        assert status["playwright_version"] == sys.argv[2], status
    finally:
        provider.shutdown()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=status["browser_executable"], headless=True)
        try:
            page = browser.new_page()
            page.set_content('<input aria-label="Termine">')
            field = page.get_by_role("textbox", name="Termine")
            field.fill("caffè 測試")
            assert field.input_value() == "caffè 測試"
            assert page.screenshot(type="jpeg").startswith(bytes((255, 216)))
            trace = Path(state) / "trace.zip"
            context = page.context
            context.tracing.start(snapshots=True)
            image = ("data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0l"
                     "EQVR42mP8/x8AAwMCAO+jf5sAAAAASUVORK5CYII=")
            fixture = ('<link rel="stylesheet" href="data:text/plain,rpsuite_trace_fixture">'
                       f'<img alt="Fixture" src="{image}"><input aria-label="Termine" value="Pronto">')
            page.route("https://rpsuite.invalid/fixture",
                       lambda route: route.fulfill(content_type="text/html", body=fixture))
            page.goto("https://rpsuite.invalid/fixture")
            assert page.get_by_role("textbox").input_value() == "Pronto"
            binding_name = 'Campo "<>&/\\u2028\\u2029"'
            context.expose_binding(binding_name, lambda source: "binding con Unicode")
            page.reload()
            assert page.evaluate("(name) => window[name]()", binding_name) == "binding con Unicode"
            context.tracing.stop(path=trace)
            with ZipFile(trace) as archive:
                snapshots = [
                    record["snapshot"]["html"]
                    for name in archive.namelist() if name.endswith(".trace")
                    for line in archive.read(name).splitlines()
                    if (record := json.loads(line)).get("type") == "frame-snapshot"
                ]
            snapshot_html = json.dumps(snapshots)
            assert image in snapshot_html
            assert "data:text/plain,rpsuite_trace_fixture" not in snapshot_html
        finally:
            browser.close()
"""
            # Use the launcher's ordinary Win32 path. Only the module loader needs the extended path.
            python = str(runtime / "python.exe").removeprefix("\\\\?\\")
            cli = subprocess.run([python, "-I", "-B", "-m", "playwright", "--version"],
                                 capture_output=True, encoding="utf-8", errors="replace", timeout=30,
                                 creationflags=subprocess.CREATE_NO_WINDOW)
            assert cli.returncode == 0 and cli.stdout.startswith("Version "), (cli.stdout, cli.stderr)
            result = subprocess.run([python, "-I", "-B", "-c", script, install, PLAYWRIGHT_VERSION],
                                    capture_output=True, encoding="utf-8", errors="replace", timeout=60,
                                    creationflags=subprocess.CREATE_NO_WINDOW)
            assert result.returncode == 0, (result.returncode, result.stdout, result.stderr)
        finally:
            if target.is_dir():
                shutil.rmtree(target)
    print("Portable Playwright passed Chromium input, JPEG and trace URL policy over MAX_PATH", flush=True)


def autorun_value():
    import winreg
    try:
        with winreg.OpenKey(winreg.HKEY_CURRENT_USER, r"Software\Microsoft\Windows\CurrentVersion\Run",
                            0, winreg.KEY_READ | winreg.KEY_WOW64_64KEY) as key:
            return winreg.QueryValueEx(key, "RpSuiteM11Local")[0]
    except FileNotFoundError:
        return None


def set_autorun_fixture(value):
    import winreg
    # Called only by main(), whose disposable-runner guard is mandatory.
    with winreg.CreateKeyEx(winreg.HKEY_CURRENT_USER, r"Software\Microsoft\Windows\CurrentVersion\Run",
                           0, winreg.KEY_SET_VALUE | winreg.KEY_WOW64_64KEY) as key:
        if value is None:
            try:
                winreg.DeleteValue(key, "RpSuiteM11Local")
            except FileNotFoundError:
                pass
        else:
            winreg.SetValueEx(key, "RpSuiteM11Local", 0, winreg.REG_SZ, value)


def main():
    import argparse
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("delivery", type=Path)
    parser.add_argument("--source", type=Path)
    parser.add_argument("--official", action="store_true")
    parser.add_argument("--verify-only", action="store_true")
    args = parser.parse_args()
    delivery = args.delivery.resolve()
    verify_delivery(delivery, args.source, args.official)
    if args.verify_only:
        return
    import winreg
    if os.name != "nt" or os.environ.get("RUNNER_ENVIRONMENT") != "github-hosted":
        raise SystemExit("Run this installer test on a disposable GitHub-hosted Windows runner")
    verify_installer_branding(delivery)
    local = Path(os.environ["LOCALAPPDATA"])
    install = (local / "Programs/RpSuite Local").resolve()
    suite_state = local / "RpSuite/M11-Isolated"
    assert not install.exists() and not suite_state.exists()
    assert not any(value for _, _, value in registrations())
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 19487))
    flags = ["/VERYSILENT", "/SUPPRESSMSGBOXES", "/NORESTART"]
    expected_autorun = f'"{install / "RpSuite-Local.exe"}"'
    assert autorun_value() is None
    # Reproduce the observed migration failure: the old Program Files launcher
    # no longer exists, but its exact startup registration survived.
    stale_path = Path(os.environ["ProgramFiles"]) / "RpSuite/RpSuite-Local.exe"
    assert not stale_path.exists()
    foreign = f'"{Path(os.environ["SystemRoot"]) / "System32/notepad.exe"}"'
    set_autorun_fixture(foreign)
    try:
        rejected = subprocess.run([delivery / "Setup.exe", *flags], timeout=180)
        assert rejected.returncode != 0 and autorun_value() == foreign
        assert not (install / "RpSuite-Local.exe").exists() and not (install / "FILE-INTEGRITY.json").exists()
    finally:
        set_autorun_fixture(None)
    set_autorun_fixture(f'"{stale_path}"')
    subprocess.run([delivery / "Setup.exe", *flags], check=True, timeout=180)
    assert autorun_value() == expected_autorun
    print("Stale legacy startup repaired; foreign startup protected", flush=True)
    check_payload(install, delivery)
    assert autorun_value() == expected_autorun
    verify_playwright_on_long_path(install, delivery)
    expected_release = json.loads((install / "FILE-INTEGRITY.json").read_bytes())["version"]
    test_embedded_powershell(install)
    test_agent_shell(install)
    from build_windows_rebuilt import SEVENZIP_HASHES
    bundled_7zip = install / "runtime/tools/7zip/7za.exe"
    assert sha256(bundled_7zip.read_bytes()).hexdigest() == SEVENZIP_HASHES["7za.exe"]
    assert sha256((bundled_7zip.parent / "7z2606-src.7z").read_bytes()).hexdigest() == SEVENZIP_HASHES["7z2606-src.7z"]
    assert (bundled_7zip.parent / "License.txt").is_file()
    manifest = install / "native-host/com.rpsuite.browser_bridge.json"
    assert all(Path(value) == manifest for _, view, value in registrations() if view == winreg.KEY_WOW64_32KEY)
    env = dict(os.environ, RPSUITE_PORT="19487", RPSUITE_STATE_ROOT=str(suite_state / "state"),
               RPSUITE_ALLOWED_ROOT=str(suite_state / "workspace"))
    python = install / "runtime/windows-x64-3.15.2/python.exe"
    subprocess.run([python, "-B", "-c",
        "import sys,unittest;sys.path[:0]=sys.argv[1:3];"
        "suite=unittest.defaultTestLoader.loadTestsFromNames(['test_document_reader','test_path_policy','test_workflow_receipts','test_wordpress_worker','test_archive_effect']);"
        "raise SystemExit(not unittest.TextTestRunner(verbosity=2).run(suite).wasSuccessful())",
        str(install), str(Path(__file__).resolve().parents[1] / "windows")],
        env=dict(os.environ, RPSUITE_7ZIP=str(bundled_7zip)), check=True, timeout=180)
    command = "import os,sys;sys.path.insert(0,os.getcwd());from rp_local_agent.main import run;raise SystemExit(run())"
    proc = subprocess.Popen([python, "-B", "-c", command], env=env, cwd=install)
    try:
        until = monotonic() + 45
        while True:
            try:
                with urlopen("http://127.0.0.1:19487/health", timeout=4) as response:
                    health = json.load(response)
                    assert health["component"] == "rp_local_agent"
                    assert health["release_version"] == expected_release
                break
            except URLError:
                if proc.poll() is not None or monotonic() >= until:
                    raise
                sleep(0.5)
        subprocess.run([install / "RpSuite-Local.exe", "--probe"], check=True, timeout=15)
        native_test = Path(__file__).with_name("test_rebuilt_native_host.py")
        subprocess.run([python, "-B", native_test, install],
                       check=True, timeout=75)
        if os.environ.get("RPSUITE_TEST_CHROMIUM") == "1":
            subprocess.run([python, "-I", "-B", "-m", "playwright", "install", "chromium", "--no-shell"],
                           check=True, timeout=180)
            subprocess.run([python, "-B", native_test, install, "--fresh-chromium"],
                           check=True, timeout=240)
        # Regression: update while the real embedded interpreter owns the DLLs.
        secret_file = suite_state / "state/native-host-secret.txt"
        previous_secret_hash = sha256(secret_file.read_bytes()).digest()
        assert proc.poll() is None
        subprocess.run([delivery / "Setup.exe", *flags], check=True, timeout=180)
        assert proc.wait(timeout=30) == 0
        check_payload(install, delivery)
        assert autorun_value() == expected_autorun
        assert sha256(secret_file.read_bytes()).digest() == previous_secret_hash
        print("Running-agent upgrade passed with retained identity", flush=True)
    finally:
        if proc.poll() is None:
            (suite_state / "state/controller-stop.request").touch()
            try:
                proc.wait(timeout=15)
            except subprocess.TimeoutExpired:
                proc.kill()
                proc.wait(timeout=10)
    secret_file = suite_state / "state/native-host-secret.txt"
    previous_secret_hash = sha256(secret_file.read_bytes()).digest()
    subprocess.run([delivery / "Setup.exe", *flags], check=True, timeout=180)
    check_payload(install, delivery)
    assert autorun_value() == expected_autorun
    assert sha256(secret_file.read_bytes()).digest() == previous_secret_hash
    assert all(Path(value) == manifest for _, view, value in registrations() if view == winreg.KEY_WOW64_32KEY)
    def wait_live(process):
        until = monotonic() + 45
        while monotonic() < until:
            if process.poll() is not None:
                raise AssertionError(f"Local agent exited early: {process.returncode}")
            try:
                with urlopen("http://127.0.0.1:19487/health", timeout=3) as response:
                    observed = json.load(response)
                assert observed["component"] == "rp_local_agent"
                assert observed["release_version"] == expected_release
                return
            except URLError:
                sleep(.25)
        raise AssertionError("Local agent did not become ready")

    def assert_released(process=None, *, clean_files=True, expected_startup=None):
        if process is not None:
            process.wait(timeout=45)
        if clean_files:
            until = monotonic() + 25
            while install.exists() and monotonic() < until:
                sleep(.5)
            if install.exists():
                raise AssertionError("Uninstall left installed paths: " + ", ".join(
                    p.relative_to(install).as_posix() for p in list(install.rglob("*"))[:12]))
            assert not any(value for _, _, value in registrations())
            assert autorun_value() == expected_startup
        with socket.socket() as probe:
            probe.bind(("127.0.0.1", 19487))
        assert not (suite_state / "state/controller-stop.request").exists()

    # Real uninstallation while the actual embedded agent owns the listening
    # socket and DLLs. A system Python process must not be stopped.
    unrelated = subprocess.Popen([sys.executable, "-c", "import time;time.sleep(1200)"])
    proc = subprocess.Popen([python, "-B", "-c", command], env=env, cwd=install)
    try:
        wait_live(proc)
        # No dependency on an installed script that might already be missing.
        (install / "Stop-LocalLifecycle.ps1").unlink()
        uninstall, = install.glob("unins*.exe")
        subprocess.run([uninstall, *flags], check=True, timeout=180)
        assert_released(proc)
        assert proc.returncode == 0, proc.returncode
        assert unrelated.poll() is None
        assert sha256(secret_file.read_bytes()).digest() == previous_secret_hash
        print("Uninstall while the real Local agent was active passed; unrelated Python survived", flush=True)

        # Reproduce old releases' partial uninstall: the live embedded agent
        # keeps its interpreter/DLLs open while the launcher and manifest
        # have already been removed. The new installer must recover.
        subprocess.run([delivery / "Setup.exe", *flags], check=True, timeout=180)
        check_payload(install, delivery)
        assert autorun_value() == expected_autorun
        proc = subprocess.Popen([python, "-B", "-c", command], env=env, cwd=install)
        wait_live(proc)
        (install / "FILE-INTEGRITY.json").unlink()
        (install / "RpSuite-Local.exe").unlink()
        (install / "rp_local_agent/main.py").unlink()
        assert proc.poll() is None
        subprocess.run([delivery / "Setup.exe", *flags], check=True, timeout=180)
        assert_released(proc, clean_files=False)
        check_payload(install, delivery)
        assert autorun_value() == expected_autorun
        assert unrelated.poll() is None
        print("Setup recovered a real orphan with launcher, main.py and manifest removed", flush=True)

        # An application-owned embedded interpreter with no Local listener
        # can retain runtime DLLs. The fallback must stop it, without
        # terminating the unrelated system Python sentinel.
        orphan = subprocess.Popen([python, "-B", "-c",
            "import ctypes,time; ctypes.CDLL('libffi-8.dll'); time.sleep(1200)"],
            cwd=python.parent, env=env)
        try:
            sleep(1)
            assert orphan.poll() is None
            subprocess.run([delivery / "Setup.exe", *flags], check=True, timeout=180)
            orphan.wait(timeout=30)
            assert unrelated.poll() is None
            check_payload(install, delivery)
            assert autorun_value() == expected_autorun
        finally:
            if orphan.poll() is None:
                orphan.kill()
                orphan.wait(timeout=10)

        # Explicit full state removal never removes the user's workspace.
        (suite_state / "workspace").mkdir(exist_ok=True)
        user_file = suite_state / "workspace/user-fixture.txt"
        user_file.write_text("user data", encoding="ascii")
        proc = subprocess.Popen([python, "-B", "-c", command], env=env, cwd=install)
        wait_live(proc)
        uninstall, = install.glob("unins*.exe")
        subprocess.run([uninstall, *flags, "/PURGELOCALSTATE"], check=True, timeout=180)
        assert_released(proc)
        assert not (suite_state / "state").exists()
        assert user_file.read_text(encoding="ascii") == "user data"
        assert unrelated.poll() is None

        # Clean reinstall after full uninstall and state purge.
        subprocess.run([delivery / "Setup.exe", *flags], check=True, timeout=180)
        check_payload(install, delivery)
        assert autorun_value() == expected_autorun
        proc = subprocess.Popen([python, "-B", "-c", command], env=env, cwd=install)
        wait_live(proc)
        uninstall, = install.glob("unins*.exe")
        # An independently replaced startup value must survive uninstall.
        set_autorun_fixture(foreign)
        try:
            subprocess.run([uninstall, *flags], check=True, timeout=180)
            assert_released(proc, expected_startup=foreign)
        finally:
            set_autorun_fixture(None)
        assert (suite_state / "state/native-host-secret.txt").is_file()
        assert unrelated.poll() is None
    finally:
        if proc.poll() is None:
            proc.kill()
            proc.wait(timeout=10)
        if unrelated.poll() is None:
            unrelated.terminate()
            unrelated.wait(timeout=10)
    print("Clean install, running-agent update, active uninstall, partial-orphan recovery, full state purge and reinstall passed")


if __name__ == "__main__":
    main()
