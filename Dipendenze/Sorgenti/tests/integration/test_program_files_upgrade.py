"""Exercise the machine-wide setup against a legacy-shaped Windows fixture."""
import ast
from hashlib import sha256
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
from tempfile import TemporaryDirectory
from time import monotonic, sleep
from urllib.error import URLError
from urllib.request import urlopen

sys.dont_write_bytecode = True
from test_windows_setup import check_payload, registrations

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tools"))
from build_windows_rebuilt import VERSION, compile_installer

KEY = r"Software\Microsoft\Windows\CurrentVersion\Uninstall\{2AFB069B-1D23-599C-B3AF-ED4F3C5498D6}_is1"
FLAGS = ("/VERYSILENT", "/SUPPRESSMSGBOXES", "/NORESTART")


def manifest(directory):
    return {file.relative_to(directory).as_posix(): {"size": file.stat().st_size,
                                                   "sha256": sha256(file.read_bytes()).hexdigest()}
            for file in directory.rglob("*") if file.is_file()}


def portable_release(delivery):
    module = ast.parse((delivery / "Dipendenze/rp_local_agent/__init__.py").read_bytes())
    release, = (node.value for node in module.body if isinstance(node, ast.Assign)
                and any(isinstance(target, ast.Name) and target.id == "__release__" for target in node.targets))
    value = ast.literal_eval(release)
    assert isinstance(value, str) and value, value
    return value


def copy_payload(delivery, payload):
    dependencies = delivery / "Dipendenze"
    shutil.copytree(delivery / "BrowserExtension", payload / "BrowserExtension")
    for folder in ("runtime", "native-host", "rp_local_agent"):
        shutil.copytree(dependencies / folder, payload / folder)
    for file in ("McpLink.py", "RpSuite.ico"):
        shutil.copyfile(dependencies / file, payload / file)
    shutil.copyfile(delivery / "RpSuite-Local.exe", payload / "RpSuite-Local.exe")
    (payload / "Resources").mkdir()
    shutil.copyfile(delivery / "RpSuite-WordPress.zip", payload / "Resources/RpSuite-WordPress.zip")
    (payload / "FILE-INTEGRITY.json").write_text(
        json.dumps({"version": portable_release(delivery), "files": manifest(payload)}), encoding="utf-8")


def test_upgrade(delivery, setup, payload, scratch):
    import winreg

    install = Path(os.environ["ProgramW6432"]) / "RpSuite"
    state = Path(os.environ["LOCALAPPDATA"]) / "RpSuite/M11-Isolated/state"
    assert not install.exists() and not state.exists()
    assert not any(value for _, _, value in registrations())

    def run_setup(label, *args, error=None):
        log = scratch / f"setup-{label}.log"
        result = subprocess.run([setup, *FLAGS, f"/LOG={log}", *args], timeout=180)
        if error is None and result.returncode == 0:
            return
        output = log.read_text(encoding="utf-8-sig", errors="replace") if log.is_file() else ""
        if error is not None and result.returncode != 0 and error in output:
            return
        print("\n".join(output.splitlines()[-60:]), flush=True)
        raise AssertionError(f"Unexpected setup outcome for {label}: exit {result.returncode}")

    run_setup("missing", error="registration was not found")
    assert not install.exists(), "An update-only installer created a new machine-wide installation"

    shutil.copytree(payload, install)
    native = install / "native-host/com.rpsuite.browser_bridge.json"
    legacy_host = native.with_name("rpsuite-browser-native-host-r76.exe")
    shutil.copyfile(native.with_name("RpSuite-NativeHost.exe"), legacy_host)
    host_metadata = json.loads(native.read_bytes())
    host_metadata["path"] = str(legacy_host)
    native.write_text(json.dumps(host_metadata), encoding="utf-8")
    build = install / "BUILD-INFO.json"
    build.write_text('{"installer_version":"3.1.0.83"}', encoding="utf-8")
    config = install / "agent-config.json"
    config.write_text('{"fixture":true}', encoding="utf-8")
    inventory = {name: row for name, row in manifest(install).items() if name != "FILE-INTEGRITY.json"}
    (install / "FILE-INTEGRITY.json").write_text(json.dumps({"component": "local", "files": inventory}), encoding="utf-8")
    with winreg.CreateKeyEx(winreg.HKEY_LOCAL_MACHINE, KEY, 0, winreg.KEY_WRITE | winreg.KEY_WOW64_64KEY) as key:
        winreg.SetValueEx(key, "InstallLocation", 0, winreg.REG_SZ, str(install) + "\\")
    browser_host_key = r"Software\Google\Chrome\NativeMessagingHosts\com.rpsuite.browser_bridge"
    with winreg.CreateKeyEx(winreg.HKEY_CURRENT_USER, browser_host_key, 0, winreg.KEY_WRITE | winreg.KEY_WOW64_32KEY) as key:
        winreg.SetValueEx(key, "", 0, winreg.REG_SZ, str(native))
    before_registrations = list(registrations())
    config_bytes = config.read_bytes()
    build_bytes = build.read_bytes()
    wrong = scratch / "wrong-installation"
    run_setup("wrong-directory", f"/DIR={wrong}", error="destination differs")
    assert not wrong.exists()
    build.write_bytes(b'{"installer_version":"3.1.0.84"}')
    run_setup("tampered-build", error="Legacy build metadata does not match")
    build.write_bytes(build_bytes)
    assert config.read_bytes() == config_bytes and list(registrations()) == before_registrations

    env = dict(os.environ, RPSUITE_PORT="19487", RPSUITE_STATE_ROOT=str(state),
               RPSUITE_ALLOWED_ROOT=str(state.parent / "workspace"))
    python = install / "runtime/windows-x64-3.15.2/python.exe"
    command = "import os,sys;sys.path.insert(0,os.getcwd());from rp_local_agent.main import run;raise SystemExit(run())"

    def wait_for_health(process):
        until = monotonic() + 40
        while True:
            try:
                with urlopen("http://127.0.0.1:19487/health", timeout=3) as response:
                    health = json.load(response)
                    assert health["component"] == "rp_local_agent"
                    return health
            except URLError:
                if process.poll() is not None or monotonic() >= until:
                    raise
                sleep(0.5)

    proc = subprocess.Popen([python, "-B", "-c", command], env=env, cwd=install)
    try:
        wait_for_health(proc)
        secret = state / "native-host-secret.txt"
        identity = sha256(secret.read_bytes()).digest()
        run_setup("upgrade")
        assert proc.wait(timeout=25) == 0
        check_payload(install, delivery)
        run_setup("reinstall")
        check_payload(install, delivery)
        assert config.read_bytes() == config_bytes
        assert sha256(secret.read_bytes()).digest() == identity
        assert list(registrations()) == before_registrations
        with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, KEY, 0, winreg.KEY_READ | winreg.KEY_WOW64_64KEY) as key:
            assert Path(winreg.QueryValueEx(key, "InstallLocation")[0]) == install
        assert len(list(install.glob("unins*.exe"))) == 1
        proc = subprocess.Popen([python, "-B", "-c", command], env=env, cwd=install)
        assert wait_for_health(proc)["release_version"] == portable_release(delivery)
        subprocess.run([sys.executable, Path(__file__).with_name("test_rebuilt_native_host.py"), install],
                       check=True, timeout=75)
        assert sha256(secret.read_bytes()).digest() == identity

        # Model the incomplete machine-wide install with a live agent and a
        # browser registration whose manifest was removed by an earlier teardown.
        winreg.DeleteKeyEx(winreg.HKEY_LOCAL_MACHINE, KEY, winreg.KEY_WOW64_64KEY, 0)
        (install / "FILE-INTEGRITY.json").unlink()
        (install / "rp_local_agent/main.py").unlink()
        native.unlink()
        for file in install.glob("unins*"):
            file.unlink()
        executable = native.with_name("RpSuite-NativeHost.exe")
        original_native = executable.read_bytes()
        try:
            executable.write_bytes(b"invalid fixture")
            run_setup("unrecognized-repair", error="remaining RpSuite binaries do not match")
            assert proc.poll() is None
            assert not native.exists()
        finally:
            executable.write_bytes(original_native)

        run_setup("repair")
        assert proc.wait(timeout=25) == 0
        check_payload(install, delivery)
        assert config.read_bytes() == config_bytes
        assert sha256(secret.read_bytes()).digest() == identity
        assert list(registrations()) == before_registrations
        with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, KEY, 0, winreg.KEY_READ | winreg.KEY_WOW64_64KEY) as key:
            assert Path(winreg.QueryValueEx(key, "InstallLocation")[0]) == install
        proc = subprocess.Popen([python, "-B", "-c", command], env=env, cwd=install)
        assert wait_for_health(proc)["release_version"] == portable_release(delivery)
        subprocess.run([sys.executable, Path(__file__).with_name("test_rebuilt_native_host.py"), install],
                       check=True, timeout=75)
        print("Verified repair of an incomplete Program Files installation with retained identity", flush=True)
    finally:
        if proc.poll() is None:
            (state / "controller-stop.request").touch()
            proc.wait(timeout=25)


def main():
    if os.name != "nt" or os.environ.get("RUNNER_ENVIRONMENT") != "github-hosted":
        raise SystemExit("Run this fixture on a disposable GitHub-hosted Windows runner")
    delivery, iscc = (Path(arg).resolve() for arg in sys.argv[1:])
    with TemporaryDirectory() as temporary:
        scratch = Path(temporary)
        payload = scratch / "payload"
        copy_payload(delivery, payload)
        compile_installer(iscc, payload, scratch, legacy_upgrade=True)
        setup = scratch / f"RpSuite-Upgrade-ProgramFiles-{VERSION}.exe"
        test_upgrade(delivery, setup, payload, scratch)
    print("Program Files fixture passed: update-only guard, wrong root, damaged baseline, running-agent upgrade, reinstallation and retained identity")


if __name__ == "__main__":
    main()
