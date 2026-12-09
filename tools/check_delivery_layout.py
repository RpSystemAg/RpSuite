"""Verify the public installation layout without executing the payload."""
import argparse
from pathlib import Path
from zipfile import ZipFile

from release import CHATGPT_ARCHIVE, CHROME_STORE_PREFIX, chatgpt_files


ROOT_FILES = frozenset({
    ".gitattributes", "LICENSE", "README.md", "RpSuite-Local.exe",
    "RpSuite-WordPress.zip", CHATGPT_ARCHIVE, "Setup.exe",
})
ROOT_DIRECTORIES = frozenset({".github", "BrowserExtension", "Dipendenze"})
REQUIRED_FILES = (
    "BrowserExtension/manifest.json",
    "Dipendenze/Aggiorna-RpSuite-ProgramFiles.exe",
    "Dipendenze/INSTALLAZIONE.md",
    "Dipendenze/Configura-RpConnector-ChatGPT.cmd",
    "Dipendenze/configure_chatgpt.py",
    "Dipendenze/RELEASE-SOURCE.txt",
    "Dipendenze/SHA256SUMS.txt",
)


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
    store_archives = list((root / "Dipendenze").glob(f"{CHROME_STORE_PREFIX}*.zip"))
    if len(store_archives) != 1:
        raise ValueError("Expected one Chrome Web Store package in Dipendenze")
    with ZipFile(store_archives[0]) as archive:
        names = {path.relative_to(extension).as_posix() for path in extension.rglob("*") if path.is_file()}
        if len(archive.namelist()) != len(names) or set(archive.namelist()) != names:
            raise ValueError("The Chrome Web Store package must match BrowserExtension at archive root")
        for name in names:
            if archive.read(name) != (extension / name).read_bytes():
                raise ValueError(f"The Chrome Web Store package differs from BrowserExtension: {name}")
    expected = chatgpt_files()
    with ZipFile(root / CHATGPT_ARCHIVE) as archive:
        if len(archive.namelist()) != len(expected) or set(archive.namelist()) != expected.keys():
            raise ValueError("Unexpected ChatGPT package contents")
        for name, source in expected.items():
            if len(source) != archive.getinfo(name).file_size or archive.read(name) != source:
                raise ValueError(f"ChatGPT package differs from the verified source: {name}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("directory", type=Path)
    verify_layout(parser.parse_args().directory)
    print("Distribution layout and ChatGPT package match the source.")
