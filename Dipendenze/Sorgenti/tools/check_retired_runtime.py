"""Fail-closed inventory audit for the removed workstation execution plane."""
import argparse
import gzip
import io
from pathlib import Path, PurePosixPath
import re
import subprocess
import zipfile

LIMIT = 64 * 1024 * 1024
PATH = re.compile(r'(?:^|/)(?:rp_local_agent|native-host|apps/windows|local-core-operations|playwright-driver)(?:/|$)|(?:^|/)(?:local-core-transport|rp-playwright-extension-bridge|playwright-official-lane)\.js$|(?:^|/)(?:local_core_commands|local_core_services|mcp_tools_local_core)(?:/|$)|\.(?:exe|msi)$', re.I)
PHYSICAL_PATH = re.compile(r'(?:^|/)(?:rp_local_agent|native-host|apps/windows|local-core-operations|playwright-driver)(?:/|$)|(?:^|/)(?:local-core-transport|rp-playwright-extension-bridge|playwright-official-lane)\.js$|\.(?:exe|msi)$', re.I)
TEXT = re.compile(rb'\b(?:rp_local_agent|local_core|local_core_native|local_core_running|local_agent|local_playwright|local_database|local_filesystem|local_wp_cli|local_wp_cli_bridge|local_process_state|local_core_commands|local_core_services|mcp_tools_local_core|single_local_static_authority|rpsg_exact_local_status|nativeMessaging|connectNative|sendNativeMessage|prstudioLocalCoreConfig)\b|\b(?:Local Core|RP Local Agent|RpSuite-Local|RpSuite-NativeHost)\b|com\.rpsuite\.browser_bridge|\b(?:localhost|127\.0\.0\.1):(?:19487|18777|18887)\b|\blocal\.(?:fs|process|playwright|skill|workflow|subtask|shell|status|analysis|command)\b|/playwright/(?:status|execute|verify)\b', re.I)
TEXT_SUFFIXES = {'.js', '.mjs', '.cjs', '.php', '.py', '.ps1', '.cmd', '.bat', '.sh', '.json', '.jsonl', '.yaml', '.yml', '.md', '.txt', '.html', '.xml', '.ini', '.toml', '.css'}
EXCLUDED_NAMES = {'check_retired_runtime.py', 'test_retired_runtime_audit.py', 'retired-native-transport.test.mjs', 'REGISTRO-LAVORO.md', 'CHANGELOG.md', 'LICENSE', 'THIRD-PARTY-NOTICES.md'}


def excluded(path):
    p = PurePosixPath(path)
    return p.name in EXCLUDED_NAMES or 'THIRD-PARTY-LICENSES' in p.parts or path.startswith('Dipendenze/QA/')


def inspect_payload(name, data, depth=0):
    """Return exact diagnostic findings, including compressed registry/ZIP members."""
    hits = []
    if PATH.search(name):
        hits.append((name, 'retired path or executable'))
    if excluded(name.split('!/')[-1]):
        return hits
    if depth > 3 or len(data) > LIMIT:
        return hits + [(name, 'inspection limit exceeded')]
    try:
        if name.lower().endswith('.zip'):
            with zipfile.ZipFile(io.BytesIO(data)) as archive:
                seen = set()
                for member in archive.infolist():
                    if member.is_dir():
                        continue
                    path = PurePosixPath(member.filename)
                    label = name + '!/' + member.filename
                    if path.is_absolute() or '..' in path.parts or '\\' in member.filename or member.filename.casefold() in seen:
                        hits.append((label, 'unsafe or duplicate archive member'))
                        continue
                    seen.add(member.filename.casefold())
                    if member.file_size > LIMIT:
                        hits.append((label, 'inspection limit exceeded'))
                        continue
                    hits.extend(inspect_payload(label, archive.read(member), depth + 1))
        elif name.lower().endswith('.gz'):
            with gzip.GzipFile(fileobj=io.BytesIO(data)) as stream:
                raw = stream.read(LIMIT + 1)
            hits.extend(inspect_payload(name[:-3], raw, depth + 1))
        elif PurePosixPath(name).suffix.lower() in TEXT_SUFFIXES:
            first = {}
            for match in TEXT.finditer(data):
                first.setdefault(match.group().lower(), match.start())
            for marker, start in first.items():
                hits.append((name, f'line {data.count(bytes([10]), 0, start) + 1}: {marker.decode("ascii", errors="replace")}'))
    except (OSError, EOFError, RuntimeError, zipfile.BadZipFile) as exc:
        hits.append((name, f'unreadable archive: {exc}'))
    return hits


def audit_tree(root, paths):
    hits = []
    for name in paths:
        if excluded(name):
            continue
        path = root / name
        if path.is_symlink() or not path.is_file():
            hits.append((name, 'missing or non-regular tracked file'))
            continue
        if PATH.search(name) or path.suffix.lower() in TEXT_SUFFIXES | {'.gz', '.zip'}:
            if path.stat().st_size > LIMIT:
                hits.append((name, 'inspection limit exceeded'))
                continue
            hits.extend(inspect_payload(name, path.read_bytes()))
    return hits


def finding_scope(name):
    """Attribute diagnostics to owners without excluding any finding."""
    outer = name.split('!/', 1)[0]
    if outer.startswith(('BrowserExtension/', 'Dipendenze/Sorgenti/apps/chrome/')) or outer.startswith('Dipendenze/RpSuite-Chrome-'):
        return 'chrome'
    if outer == 'RpSuite-WordPress.zip' or outer.startswith('Dipendenze/Sorgenti/apps/wordpress/'):
        return 'wordpress'
    if outer == 'RpConnector-ChatGPT.zip' or outer.startswith('Dipendenze/Sorgenti/integrations/chatgpt/'):
        return 'connector'
    if outer.startswith('Dipendenze/Sorgenti/tests/'):
        return 'shared-tests'
    return 'shared-other'


def summarize_findings(hits):
    scopes = {}
    for name, message in hits:
        scope = scopes.setdefault(finding_scope(name), {'findings': 0, 'paths': set()})
        scope['findings'] += 1
        scope['paths'].add(name)
    return {name: {'findings': item['findings'], 'paths': len(item['paths'])}
            for name, item in sorted(scopes.items())}


def physical_findings(hits):
    """Distinguish actual executable/module paths from catalog/text references."""
    paths = {name for name, message in hits
             if message == 'retired path or executable' and PHYSICAL_PATH.search(name)}
    errors = {name for name, message in hits
              if message != 'retired path or executable' and not message.startswith('line ')}
    return sorted(paths), sorted(errors)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('repository', type=Path)
    args = parser.parse_args()
    root = args.repository.resolve()
    raw = subprocess.check_output(['git', 'ls-files', '-z'], cwd=root)
    paths = [name.decode('utf-8') for name in raw.split(b'\0') if name]
    hits = audit_tree(root, paths)
    # Print every common finding, not merely the first 200 paths (usually Chrome).
    # All findings, including the protected component findings, still fail the gate.
    for scope, item in summarize_findings(hits).items():
        print(f'RETIRED_RUNTIME_SCOPE {scope}: {item["findings"]} findings, {item["paths"]} affected paths.')
    physical, errors = physical_findings(hits)
    print(f'RETIRED_RUNTIME_PHYSICAL: {len(physical)} retired executable/module paths in audited files and archives.')
    print(f'RETIRED_RUNTIME_INSPECTION_ERRORS: {len(errors)} paths with incomplete or invalid inspection.')
    for name in physical:
        print(f'RETIRED_RUNTIME_PHYSICAL_PATH {name}')
    for name in errors:
        print(f'RETIRED_RUNTIME_INSPECTION_ERROR_PATH {name}')
    shared = [(name, message) for name, message in hits if finding_scope(name).startswith('shared-')]
    protected = [(name, message) for name, message in hits if not finding_scope(name).startswith('shared-')]
    for name, message in shared + protected[:200]:
        print(f'{name}: {message}')
    print(f'RETIRED_RUNTIME_AUDIT: {len(hits)} findings, {len(set(name for name, _ in hits))} affected paths; {len(paths)} tracked files enumerated.')
    return int(bool(hits))


if __name__ == '__main__':
    raise SystemExit(main())
