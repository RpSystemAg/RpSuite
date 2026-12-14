"""Verify the canonical browser, WordPress and ChatGPT distribution against exact sources."""
import argparse
from pathlib import Path
from zipfile import ZipFile

from check_retired_runtime import inspect_payload
from release import (
    ROOT, CHATGPT_ARCHIVE, CHROME_STORE_PREFIX, RESIDENT_GATEWAY_ARCHIVE,
    chatgpt_files, load_component, resident_gateway_files,
)


ROOT_FILES = frozenset({
    ".gitattributes", "AGENTS.md", "LICENSE", "README.md",
    "RpSuite-WordPress.zip", CHATGPT_ARCHIVE,
})
ROOT_DIRECTORIES = frozenset({".github", "BrowserExtension", "Dipendenze"})
REQUIRED_FILES = (
    "BrowserExtension/manifest.json",
    "Dipendenze/INSTALLAZIONE.md",
    "Dipendenze/Configura-RpConnector-ChatGPT.cmd",
    "Dipendenze/configure_chatgpt.py",
    "Dipendenze/RELEASE-SOURCE.txt",
    "Dipendenze/SHA256SUMS.txt",
)


def verify_archive(path, expected):
    if not path.is_file() or path.is_symlink():
        raise ValueError(f"Missing regular archive: {path}")
    findings = inspect_payload(path.name, path.read_bytes())
    if findings:
        raise ValueError(f"Retired runtime or invalid archive: {findings[:5]}")
    with ZipFile(path) as archive:
        names = archive.namelist()
        if len(names) != len(expected) or set(names) != set(expected):
            raise ValueError(f"Unexpected archive inventory: {path}")
        for name, data in expected.items():
            if archive.getinfo(name).file_size != len(data) or archive.read(name) != data:
                raise ValueError(f"Archive differs from exact source: {path.name}!/{name}")


def verify_layout(directory):
    root = Path(directory)
    entries = {item.name: item for item in root.iterdir() if item.name != ".git"}
    expected_names = ROOT_FILES | ROOT_DIRECTORIES
    if set(entries) != expected_names:
        raise ValueError(f"Distribution root changed: missing {sorted(expected_names - entries.keys())}, "
                         f"unexpected {sorted(entries.keys() - expected_names)}")
    for name in ROOT_FILES:
        if not entries[name].is_file() or entries[name].is_symlink():
            raise ValueError(f"Distribution entry must be a regular file: {name}")
    for name in ROOT_DIRECTORIES:
        if not entries[name].is_dir() or entries[name].is_symlink():
            raise ValueError(f"Distribution entry must be a directory: {name}")
    for name in REQUIRED_FILES:
        file = root / name
        if not file.is_file() or file.is_symlink():
            raise ValueError(f"Distribution file missing: {name}")
    extension = root / "BrowserExtension"
    chrome, version = load_component(ROOT / "apps/chrome", "COMPONENT-MANIFEST.json", is_chrome=True)
    wp, _ = load_component(ROOT / "apps/wordpress/rpsuite-unified-control", "MANIFEST.json")
    actual = {}
    for path in extension.rglob("*"):
        if path.is_symlink():
            raise ValueError(f"Unexpected symbolic link: {path}")
        if path.is_file():
            actual[path.relative_to(extension).as_posix()] = path.read_bytes()
    if actual != chrome:
        raise ValueError("BrowserExtension differs from exact source")
    for name, data in actual.items():
        findings = inspect_payload("BrowserExtension/" + name, data)
        if findings:
            raise ValueError(f"Retired runtime in BrowserExtension: {findings[:5]}")
    dependencies = root / "Dipendenze"
    chrome_archives = list(dependencies.glob("RpSuite-Chrome-[0-9]*.zip"))
    store_archives = list(dependencies.glob(f"{CHROME_STORE_PREFIX}*.zip"))
    expected_chrome = dependencies / f"RpSuite-Chrome-{version}.zip"
    expected_store = dependencies / f"{CHROME_STORE_PREFIX}{version}.zip"
    if chrome_archives != [expected_chrome]:
        raise ValueError("Expected one exact-version Chrome package")
    if store_archives != [expected_store]:
        raise ValueError("Expected one exact-version Chrome Web Store package")
    verify_archive(expected_chrome, {"BrowserExtension/" + name: data for name, data in chrome.items()})
    verify_archive(expected_store, chrome)
    verify_archive(root / "RpSuite-WordPress.zip",
                   {"rpsuite-unified-control/" + name: data for name, data in wp.items()})
    verify_archive(root / CHATGPT_ARCHIVE, chatgpt_files())
    verify_archive(dependencies / RESIDENT_GATEWAY_ARCHIVE, resident_gateway_files(wp))


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("directory", type=Path)
    verify_layout(parser.parse_args().directory)
    print("Distribution and component packages match the exact sources.")
