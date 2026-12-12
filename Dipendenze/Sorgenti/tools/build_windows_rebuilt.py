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

from release import CHATGPT_ARCHIVE, CHROME_STORE_PREFIX, ROOT, digest, integrity_records, write_archive
from check_delivery_layout import verify_layout


WINDOWS = ROOT / "apps/windows"
VERSION = "3.1.0.83-rebuilt.60"
PLAYWRIGHT_VERSION = "1.65.3"
PYTHON_HASH = "d012f3aa29cf07436dae8aea1fec0fd195c2612a0b059b1f915ae0afb9ad1f62"
SEVENZIP_VERSION = "26.06"
SEVENZIP_HASHES = {
    "7zr.exe": "e80db2dad715a6c5adabe292d31ed54e11f4e9b99ca349827b50573b175891bc",
    "7z2606-extra.7z": "396c180f12d2247c24b0b1fcd482c6fc2a2700f61211ffede1061dd971f5e104",
    "7z2606-src.7z": "e0364d39e8208557d939472c9a12d02ed1c12f45ca402e3b408bcaa63b36dd93",
    "7za.exe": "dd3757f31c97e33776f2590317d4fb12f2da075db3dbb1e3f94d0f2a01d84ffa",
}
DISTRIBUTION_REPOSITORY_FILES = (
    ".gitattributes", ".github/dependabot.yml", ".github/SECURITY.md", ".github/workflows/distribution.yml",
)


def run(*command):
    subprocess.run(command, check=True)


def compile_binaries(csc, payload):
    framework = Path(os.environ["WINDIR"]) / "Microsoft.NET/Framework64/v4.0.30319"
    powershell = framework.parent.parent / (
        "assembly/GAC_MSIL/System.Management.Automation/"
        "v4.0_3.0.0.0__31bf3856ad364e35/System.Management.Automation.dll")
    if not powershell.is_file():
        raise ValueError("Windows PowerShell engine reference is missing from the Windows build host")
    common = (csc, "/nologo", "/noconfig", "/optimize+", "/deterministic+", f"/lib:{framework}")
    run(*common, "/target:winexe", "/platform:anycpu",
        "/r:System.dll", "/r:System.Core.dll", "/r:System.Drawing.dll",
        "/r:System.Web.Extensions.dll", "/r:System.Windows.Forms.dll",
        f"/r:{powershell}",
        f"/out:{payload / 'RpSuite-Local.exe'}",
        f"/win32icon:{WINDOWS / 'launcher/app.ico'}",
        WINDOWS / "launcher/Program.cs", WINDOWS / "launcher/EmbeddedPowerShell.cs",
        WINDOWS / "launcher/Properties/AssemblyInfo.cs")
    run(*common, "/target:exe", "/platform:anycpu",
        "/r:System.dll", "/r:System.Net.Http.dll", "/r:System.Web.Extensions.dll",
        f"/out:{payload / 'native-host/RpSuite-NativeHost.exe'}",
        WINDOWS / "native-host/Program.cs")


def copy_browser_payload(release, payload):
    chrome_zip, = release.glob("RpSuite-Chrome-[0-9]*.zip")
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


def bundle_sevenzip(upstream, payload):
    """Bundle the pinned upstream standalone tool, original notices and source."""
    for name in ("7zr.exe", "7z2606-extra.7z", "7z2606-src.7z"):
        if digest((upstream / name).read_bytes()) != SEVENZIP_HASHES[name]:
            raise ValueError(f"7-Zip upstream SHA-256 mismatch: {name}")
    target = payload / "runtime/tools/7zip"
    target.mkdir(parents=True)
    with TemporaryDirectory() as folder:
        extracted = Path(folder)
        run(upstream / "7zr.exe", "x", f"-o{extracted}", "-y", "--", upstream / "7z2606-extra.7z")
        binary = extracted / "x64/7za.exe"
        if digest(binary.read_bytes()) != SEVENZIP_HASHES["7za.exe"]:
            raise ValueError("Unexpected extracted 7za.exe")
        shutil.copyfile(binary, target / "7za.exe")
        for name in ("License.txt", "readme.txt"):
            shutil.copyfile(extracted / name, target / name)
    shutil.copyfile(upstream / "7z2606-src.7z", target / "7z2606-src.7z")
    (target / "UPSTREAM.json").write_text(json.dumps({
        "version": SEVENZIP_VERSION,
        "release": "https://github.com/ip7z/7zip/releases/tag/26.06",
        "sha256": SEVENZIP_HASHES,
        "distribution": "Unmodified standalone upstream executable and corresponding source; see License.txt."
    }, indent=2) + "\n", encoding="utf-8")
    run(target / "7za.exe", "i")


def bundle_python(archive, wheels, payload):
    if digest(archive.read_bytes()) != PYTHON_HASH:
        raise ValueError("Python archive does not match the published SHA-256")
    runtime = payload / "runtime/windows-x64-3.15.2"
    runtime.mkdir(parents=True)
    with ZipFile(archive) as python_zip:
        python_zip.extractall(runtime)
    (runtime / "python315._pth").write_text("python315.zip\n.\nLib/site-packages\nimport site\n", encoding="ascii")
    shutil.copyfile(WINDOWS / "install/sitecustomize.py", runtime / "sitecustomize.py")
    run(sys.executable, "-m", "pip", "--isolated", "install", "--no-index", "--no-compile", "--require-hashes",
        "--only-binary=:all:", "--find-links", wheels, "--target", runtime / "Lib/site-packages",
        "--platform", "win_amd64", "--python-version", "3.15", "--abi", "cp315",
        "--implementation", "cp", "-r", WINDOWS / "install/requirements-win-x64.txt")
    normalize_pip_target(runtime)
    playwright = runtime / "Lib/site-packages/playwright"
    driver = playwright / "driver/package/lib/utilsBundle.js"
    node = playwright / "driver/node.exe"
    core = driver.with_name("coreBundle.js")
    run(node, ROOT / "tools/playwright-driver/build.cjs", driver)
    run(node, ROOT / "tools/playwright-driver/harden-bundles.cjs", core)
    run(node, "--check", core)
    run(node, ROOT / "tests/integration/test_playwright_ini.cjs", core)
    patched_launchers = patch_playwright_windows_launch(playwright)
    update_driver_record(runtime, core, driver, driver.with_suffix(".js.LICENSE"), *patched_launchers)
    run(runtime / "python.exe", "-B", "-c", "import playwright.sync_api, greenlet, pypdf, openpyxl, defusedxml")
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


def patch_playwright_windows_launch(playwright):
    # CreateProcessW requires an explicit application name when its executable
    # is too long to infer from the command line.
    edits = (
        ("_impl/transport.py", b"                    startupinfo=startupinfo,",
         b"                    startupinfo=startupinfo,\n"
         b"                    executable=(executable_path if executable_path.startswith('\\\\\\\\?\\\\') else None),"),
        ("__main__.py", b"                [driver_executable, driver_cli, *sys.argv[1:]], env=get_driver_env()",
         b"                [driver_executable, driver_cli, *sys.argv[1:]], env=get_driver_env(),\n"
         b"                executable=(driver_executable if driver_executable.startswith('\\\\\\\\?\\\\') else None),"),
    )
    updated = []
    for name, old, new in edits:
        path = playwright / name
        data = path.read_bytes()
        if data.count(old) != 1:
            raise ValueError(f"Unexpected Playwright launch code in {name}")
        path.write_bytes(data.replace(old, new))
        updated.append(path)
    return updated


def update_driver_record(runtime, *files):
    packages = runtime / "Lib/site-packages"
    record = packages / f"playwright-{PLAYWRIGHT_VERSION}.dist-info/RECORD"
    updated = {path.relative_to(packages).as_posix(): path.read_bytes() for path in files}
    with record.open(encoding="utf-8", newline="") as stream:
        rows = list(csv.reader(stream))
    for row in rows:
        if row[0] in updated:
            data = updated.pop(row[0])
            digest64 = base64.urlsafe_b64encode(sha256(data).digest()).decode().rstrip("=")
            row[1:] = [f"sha256={digest64}", str(len(data))]
    if updated:
        raise ValueError("The Playwright wheel does not enumerate every rebuilt file")
    with record.open("w", encoding="utf-8", newline="") as stream:
        csv.writer(stream).writerows(rows)


def windows_extended_path(path):
    """Use Win32 long-path syntax locally, without changing machine policy."""
    path = Path(path)
    if os.name != "nt":
        return path
    raw = str(path.absolute())
    prefix = "\\\\?\\"
    if raw.startswith(prefix):
        return path
    if raw.startswith("\\\\"):
        return Path(prefix + "UNC\\" + raw[2:])
    return Path(prefix + raw)


def build_portable(destination, payload, installer, legacy_installer, release):
    """Assemble the five-item Desktop distribution from this exact Windows build."""
    if destination.exists() or destination.is_relative_to(ROOT):
        raise ValueError("Portable output must be a new directory outside the checkout")
    git = ["git", "-C", ROOT]
    repo = Path(subprocess.check_output([*git, "rev-parse", "--show-toplevel"], text=True).strip()).resolve()
    if ROOT not in (repo, repo / "Dipendenze/Sorgenti"):
        raise ValueError("Portable builds require the canonical tracked source checkout")
    if ROOT != repo:
        branch = subprocess.check_output([*git, "branch", "--show-current"], text=True).strip()
        # GitHub Actions uses a detached exact SHA; validate the triggering ref instead.
        if branch != "RpConnectorSystem" and not (os.environ.get("GITHUB_ACTIONS") == "true" and os.environ.get("GITHUB_REF") == "refs/heads/RpConnectorSystem"):
            raise ValueError("Portable builds require the official branch")
    if subprocess.check_output([*git, "status", "--porcelain", "--untracked-files=all", "--", "."]).strip():
        raise ValueError("Commit the source changes before packaging a portable release")
    paths = subprocess.check_output([*git, "ls-files", "-z"]).decode("utf-8").split("\0")
    source_commit = subprocess.check_output([*git, "rev-parse", "HEAD"], text=True).strip()
    destination, payload, installer, legacy_installer, release = map(
        windows_extended_path, (destination, payload, installer, legacy_installer, release))
    destination.parent.mkdir(parents=True, exist_ok=True)
    with TemporaryDirectory(dir=destination.parent) as temporary:
        staged = Path(temporary) / "RpConnectorSystem"
        dependencies = staged / "Dipendenze"
        dependencies.mkdir(parents=True)
        shutil.copyfile(installer, staged / "Setup.exe")
        shutil.copyfile(legacy_installer, dependencies / "Aggiorna-RpSuite-ProgramFiles.exe")
        shutil.copyfile(payload / "RpSuite-Local.exe", staged / "RpSuite-Local.exe")
        shutil.copyfile(payload / "Resources/RpSuite-WordPress.zip", staged / "RpSuite-WordPress.zip")
        shutil.copyfile(release / CHATGPT_ARCHIVE, staged / CHATGPT_ARCHIVE)
        shutil.copyfile(ROOT / "docs/prima-di-installare.md", staged / "README.md")
        shutil.copyfile(ROOT / "LICENSE", staged / "LICENSE")
        shutil.copytree(payload / "BrowserExtension", staged / "BrowserExtension")
        for name in ("native-host", "rp_local_agent", "runtime"):
            shutil.copytree(payload / name, dependencies / name)
        for name in ("McpLink.py", "RpSuite.ico", "Stop-LocalLifecycle.ps1"):
            shutil.copyfile(payload / name, dependencies / name)
        shutil.copyfile(payload / "LICENSE", dependencies / "LICENSE")
        chrome_archive, = release.glob("RpSuite-Chrome-[0-9]*.zip")
        store_archive, = release.glob(f"{CHROME_STORE_PREFIX}*.zip")
        for archive in (chrome_archive, store_archive):
            shutil.copyfile(archive, dependencies / archive.name)
        revision = VERSION.split("-", 1)[1]
        write_archive(dependencies / f"RpSuite-sorgenti-{revision}.zip",
                      {f"RpSuite/{name}": (ROOT / name).read_bytes() for name in paths if name})
        shutil.copyfile(ROOT / "docs/prima-di-installare.md", dependencies / "INSTALLAZIONE.md")
        shutil.copyfile(ROOT / "tools/configure_chatgpt.py", dependencies / "configure_chatgpt.py")
        shutil.copyfile(ROOT / "tools/Configura-RpConnector-ChatGPT.cmd",
                        dependencies / "Configura-RpConnector-ChatGPT.cmd")
        (dependencies / "RELEASE-SOURCE.txt").write_text(source_commit + "\n", encoding="ascii", newline="\n")
        for name in DISTRIBUTION_REPOSITORY_FILES:
            target = staged / name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(ROOT / name, target)
        files = {file.relative_to(staged).as_posix(): digest(file.read_bytes())
                 for file in staged.rglob("*") if file.is_file()}
        (dependencies / "SHA256SUMS.txt").write_text(
            "".join(f"{value}  {name}\n" for name, value in sorted(files.items())),
            encoding="utf-8", newline="\n")
        verify_layout(staged)
        staged.rename(destination)


def verify_repair_identity(payload):
    # A missing entry first becomes visible on the second repair of a damaged
    # installation. Require an explicitly reviewed binary pair before packaging.
    import re
    launcher = digest((payload / "RpSuite-Local.exe").read_bytes())
    host = digest((payload / "native-host/RpSuite-NativeHost.exe").read_bytes())
    policy = (WINDOWS / "install/Stop-RebuiltProcesses.ps1").read_text(encoding="utf-8-sig")
    pairs = re.findall(r"'([0-9a-f]{64})'\s*=\s*@\{\s*Name\s*=\s*'RpSuite-NativeHost\.exe'\s*"
                       r"Sha256\s*=\s*'([0-9a-f]{64})'\s*\}", policy)
    if pairs.count((launcher, host)) != 1:
        raise ValueError(f"Program Files repair does not recognize this build: launcher={launcher}, host={host}")


def compile_installer(iscc, payload, output, *, legacy_upgrade=False, sign_command=None):
    common = [iscc, "/Qp", f"/DPayloadDir={payload}", f"/O{output}"]
    if sign_command:
        common.extend(("/DSignedRelease=1", f"/SRpSuiteSign={sign_command}"))
    if legacy_upgrade:
        verify_repair_identity(payload)
        common.append("/DLegacyUpgrade=1")
    script = WINDOWS / "install/RpSuite-Rebuilt.iss"
    if legacy_upgrade:
        run(*common, script)
        return
    # Inno Setup cannot extract a dontcopy file from the uninstaller. Embed
    # the exact PowerShell source in the compiled Pascal script so uninstall
    # still works when the installed helper is missing or damaged.
    source = (WINDOWS / "install/Stop-LocalLifecycle.ps1").read_text(encoding="ascii")
    pascal = ["function EmbeddedLocalLifecycle: AnsiString;", "begin", "  Result := '';"]
    for line in source.splitlines():
        for offset in range(0, len(line), 120):
            chunk = line[offset:offset + 120].replace("'", "''")
            pascal.append(f"  Result := Result + '{chunk}';")
        pascal.append("  Result := Result + #13#10;")
    pascal.append("end;")
    with TemporaryDirectory(prefix="rpsuite-iss-") as folder:
        include = Path(folder) / "RpSuiteLocalLifecycle.inc"
        include.write_text("\n".join(pascal) + "\n", encoding="ascii", newline="\n")
        run(*common, f"/I{folder}", script)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for option in ("csc", "iscc", "python-zip", "sevenzip", "wheels", "output", "staging"):
        parser.add_argument("--" + option, type=lambda s: Path(s).resolve(), required=True)
    parser.add_argument("--portable", type=lambda s: Path(s).resolve(),
                        help="Also create the five-item Desktop distribution from a clean Git checkout")
    parser.add_argument("--sign-command", help="Inno Setup Sign Tool command with a $f file placeholder")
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
        version_file = payload / "rp_local_agent/__init__.py"
        source = version_file.read_text(encoding="utf-8")
        version_file.write_text(source.replace("__release__ = __version__", f"__release__ = {VERSION!r}"),
                                encoding="utf-8", newline="\n")
        for name in ("McpLink.py", "RpSuite.ico", "Stop-LocalLifecycle.ps1"):
            shutil.copyfile(WINDOWS / "install" / name, payload / name)
        shutil.copyfile(ROOT / "LICENSE", payload / "LICENSE")
        bundle_python(args.python_zip, args.wheels, payload)
        bundle_sevenzip(args.sevenzip, payload)
        compile_binaries(args.csc, payload)
        records = integrity_records({
            file.relative_to(payload).as_posix(): file.read_bytes()
            for file in payload.rglob("*") if file.is_file()
        })
        (payload / "FILE-INTEGRITY.json").write_text(
            json.dumps({"version": VERSION, "files": records}, indent=2) + "\n", encoding="utf-8")
        compile_installer(args.iscc, payload, args.output, sign_command=args.sign_command)
        compile_installer(args.iscc, payload, args.output, legacy_upgrade=True, sign_command=args.sign_command)
        if args.portable:
            build_portable(args.portable, payload, args.output / f"RpSuite-Setup-{VERSION}.exe",
                           args.output / f"RpSuite-Upgrade-ProgramFiles-{VERSION}.exe", release)


if __name__ == "__main__":
    main()
