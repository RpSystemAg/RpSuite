"""Build the RpSuite Windows installer and payload from source and upstream dependencies."""
import argparse
import base64
import csv
from hashlib import sha256
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
from tempfile import TemporaryDirectory
from zipfile import ZipFile

from release import ROOT, digest, integrity_records


WINDOWS = ROOT / "apps/windows"
VERSION = "3.1.0.83-rebuilt.4"
PLAYWRIGHT_VERSION = "1.65.2"
PYTHON_HASH = "d012f3aa29cf07436dae8aea1fec0fd195c2612a0b059b1f915ae0afb9ad1f62"


def run(*command):
    subprocess.run(command, check=True)


def compile_binaries(csc, payload):
    framework = Path(os.environ["WINDIR"]) / "Microsoft.NET/Framework64/v4.0.30319"
    common = (csc, "/nologo", "/noconfig", "/optimize+", f"/lib:{framework}")
    run(*common, "/target:winexe", "/platform:anycpu",
        "/r:System.dll", "/r:System.Core.dll", "/r:System.Drawing.dll",
        "/r:System.Web.Extensions.dll", "/r:System.Windows.Forms.dll",
        f"/out:{payload / 'RpSuite-Local.exe'}",
        f"/win32icon:{WINDOWS / 'launcher/app.ico'}",
        WINDOWS / "launcher/Program.cs",
        WINDOWS / "launcher/Properties/AssemblyInfo.cs")
    run(*common, "/target:exe", "/platform:anycpu",
        "/r:System.dll", "/r:System.Net.Http.dll", "/r:System.Web.Extensions.dll",
        f"/out:{payload / 'native-host/RpSuite-NativeHost.exe'}",
        WINDOWS / "native-host/Program.cs")


def copy_browser_payload(release, payload):
    chrome_zip, = release.glob("RpSuite-Chrome-*.zip")
    wordpress_zip, = release.glob("RpSuite-WordPress-*.zip")
    with ZipFile(chrome_zip) as chrome:
        chrome.extractall(payload)
    resources = payload / "Resources"
    resources.mkdir()
    shutil.copyfile(wordpress_zip, resources / "RpSuite-WordPress.zip")
    manifest = json.loads((payload / "BrowserExtension/manifest.json").read_bytes())
    key = base64.b64decode(manifest["key"], validate=True)
    extension = sha256(key).hexdigest()[:32].translate(str.maketrans("0123456789abcdef", "abcdefghijklmnop"))
    native = payload / "native-host"
    native.mkdir()
    native_manifest = json.loads((WINDOWS / "native-host/com.rpsuite.browser_bridge.json").read_bytes())
    expected_origin = f"chrome-extension://{extension}/"
    if (native_manifest["allowed_origins"] != [expected_origin] or
            f'ExtensionId = "{extension}"' not in (WINDOWS / "native-host/Program.cs").read_text()):
        raise ValueError("Native Host and extension IDs differ")
    native_manifest["path"] = "RpSuite-NativeHost.exe"
    (native / "com.rpsuite.browser_bridge.json").write_text(
        json.dumps(native_manifest, indent=2) + "\n", encoding="utf-8")


def bundle_python(archive, wheels, payload):
    if digest(archive.read_bytes()) != PYTHON_HASH:
        raise ValueError("Python archive does not match the published SHA-256")
    runtime = payload / "runtime/windows-x64-3.15.2"
    runtime.mkdir(parents=True)
    with ZipFile(archive) as python_zip:
        python_zip.extractall(runtime)
    (runtime / "python315._pth").write_text("python315.zip\n.\nLib/site-packages\n", encoding="ascii")
    run(sys.executable, "-m", "pip", "install", "--no-index", "--no-compile",
        "--only-binary=:all:", "--find-links", wheels, "--target", runtime / "Lib/site-packages",
        "--platform", "win_amd64", "--python-version", "3.15", "--abi", "cp315",
        "--implementation", "cp", f"playwright=={PLAYWRIGHT_VERSION}", "greenlet==3.5.6")
    normalize_pip_target(runtime)
    run(runtime / "python.exe", "-B", "-c", "import playwright.sync_api, greenlet")
    run(runtime / "python.exe", "-B", "-m", "playwright", "--version")


def normalize_pip_target(runtime):
    # pip's generated executable points at the Python that invoked pip.
    packages = runtime / "Lib/site-packages"
    launcher = packages / "bin/playwright.exe"
    launcher.unlink(missing_ok=True)
    for name in (f"playwright-{PLAYWRIGHT_VERSION}", "greenlet-3.5.6"):
        record = packages / f"{name}.dist-info/RECORD"
        with record.open(encoding="utf-8", newline="") as stream:
            rows = [row for row in csv.reader(stream) if row[0] != "../../bin/playwright.exe"]
        for row in rows:
            if row[0].startswith("../../include/") and (packages / row[0][6:]).is_file():
                row[0] = row[0][6:]
        with record.open("w", encoding="utf-8", newline="") as stream:
            csv.writer(stream).writerows(rows)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for option in ("csc", "iscc", "python-zip", "wheels", "output", "staging"):
        parser.add_argument("--" + option, type=lambda s: Path(s).resolve(), required=True)
    args = parser.parse_args()
    args.output.mkdir(parents=True, exist_ok=True)
    args.staging.mkdir(parents=True, exist_ok=True)
    with TemporaryDirectory(dir=args.staging) as folder:
        release = Path(folder) / "release"
        payload = args.staging / "payload"
        payload.mkdir()
        run(sys.executable, ROOT / "tools/release.py", "--output", release)
        copy_browser_payload(release, payload)
        shutil.copytree(WINDOWS / "agent/rp_local_agent", payload / "rp_local_agent",
                        ignore=shutil.ignore_patterns("__pycache__", "*.pyc"))
        for name in ("McpLink.py", "RpSuite.ico"):
            shutil.copyfile(WINDOWS / "install" / name, payload / name)
        bundle_python(args.python_zip, args.wheels, payload)
        compile_binaries(args.csc, payload)
        records = integrity_records({
            file.relative_to(payload).as_posix(): file.read_bytes()
            for file in payload.rglob("*") if file.is_file()
        })
        (payload / "FILE-INTEGRITY.json").write_text(
            json.dumps({"version": VERSION, "files": records}, indent=2) + "\n", encoding="utf-8")
        run(args.iscc, "/Qp", f"/DPayloadDir={payload}", f"/O{args.output}",
            WINDOWS / "install/RpSuite-Rebuilt.iss")


if __name__ == "__main__":
    main()
