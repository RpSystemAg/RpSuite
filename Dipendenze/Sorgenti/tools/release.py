"""Build matching WordPress, Chrome, ChatGPT archives."""
import argparse
import json
from pathlib import Path
import re
import subprocess

from check_retired_runtime import inspect_payload

from configure_chatgpt import CHATGPT_ARCHIVE, CONNECTED_ARCHIVE, check_names, digest, encode, mcp_connection, write_archive

ROOT = Path(__file__).resolve().parents[1]
REPOSITORY_ROOT = ROOT.parents[1]
CHROME_STORE_PREFIX = 'RpSuite-Chrome-WebStore-'


def manifest_payload(path, inventory):
    check_names(inventory)
    return {name: (path / name).read_bytes() for name in inventory}


def load_component(root, manifest_name, is_chrome=False):
    baseline = json.loads((root / manifest_name).read_bytes())
    names = [entry['path'] for entry in baseline['files']]
    files = manifest_payload(root, names)
    excluded = set(baseline['integrity_exclusions'])
    present = {path.relative_to(root).as_posix() for path in root.rglob('*') if path.is_file()}
    present = {name for name in present if not name.startswith('tests/')}
    if present != set(files) | excluded:
        raise ValueError(f'Source inventory mismatch in {root}: {sorted(present ^ (set(files) | excluded))}')
    rows = [{'path': name, 'bytes': len(value), 'sha256': digest(value)} for name, value in sorted(files.items())]
    tree = ''.join(f"{row['path']}\0{row['bytes']}\0{row['sha256']}\n" for row in rows).encode()
    baseline.update(files=rows, file_count=len(rows), tree_digest=digest(tree))
    files[manifest_name] = encode(baseline)
    if is_chrome:
        integrity = json.loads((root / 'FILE-INTEGRITY.json').read_bytes())
        integrity['files'] = integrity_records(files)
        files['FILE-INTEGRITY.json'] = encode(integrity)
        chrome = json.loads(files['manifest.json'])
        if chrome['version'] != baseline['version'] or chrome['manifest_version'] != 3 or chrome['background']['service_worker'] not in files:
            raise ValueError('Chrome version or worker does not match the release manifest')
    else:
        files['FILE-INTEGRITY.json'] = files[manifest_name]
        header = files['prstudio-unified-control.php'].decode('utf-8-sig')[:8192]
        version = re.search(r'^\s*\*?\s*Version:[ \t]*([^\r\n]+)', header, re.MULTILINE)
        if version is None or version[1].strip() != baseline['version']:
            raise ValueError('WordPress plugin header does not match the release manifest')
        if 'standalone-gateway/index.php' not in files:
            raise ValueError('Standalone gateway missing from WordPress build')
    return files, baseline['version']


def integrity_records(files):
    return {name: {'size': len(data), 'sha256': digest(data)} for name, data in sorted(files.items())}


def chatgpt_files(mcp_url=None):
    root = ROOT / 'integrations/chatgpt'
    connector = root / 'rpconnector'
    files = {
        'plugin.json': (connector / 'plugin.json').read_bytes(),
        'assets/logo.png': (root / 'assets/logo.png').read_bytes(),
        'README.md': (root / 'INSTALLAZIONE-WEB.md').read_bytes(),
    }
    if mcp_url is not None:
        files['mcp.json'] = encode(mcp_connection(mcp_url))
    for package in (connector, root / 'rpsuite-personal'):
        for skill in sorted(package.glob('skills/*/SKILL.md')):
            path = skill.relative_to(package).as_posix()
            if path in files:
                raise ValueError(f'Duplicate ChatGPT skill {path}')
            files[path] = skill.read_bytes()
    return files


def publish_canonical(wp, chrome, chrome_version, connector):
    branch = subprocess.check_output(
        ['git', 'branch', '--show-current'], cwd=REPOSITORY_ROOT, text=True,
    ).strip()
    if branch != 'RpConnectorSystem':
        raise ValueError(f'Canonical delivery is allowed only on RpConnectorSystem, not {branch!r}')
    if subprocess.check_output(
        ['git', 'status', '--porcelain', '--untracked-files=normal'],
        cwd=REPOSITORY_ROOT, text=True,
    ).strip():
        raise ValueError('Canonical delivery requires a clean official branch checkout')

    extension = REPOSITORY_ROOT / 'BrowserExtension'
    expected_names = set(chrome)
    tracked = set(subprocess.check_output(
        ['git', 'ls-files', '-z', '--', 'BrowserExtension'], cwd=REPOSITORY_ROOT,
    ).decode().split('\0')) - {''}
    tracked = {name.removeprefix('BrowserExtension/') for name in tracked}
    tracked_all = set(subprocess.check_output(
        ['git', 'ls-files', '-z'], cwd=REPOSITORY_ROOT,
    ).decode().split('\0')) - {''}
    existing = {}
    if extension.exists() and (extension.is_symlink() or not extension.is_dir()):
        raise ValueError('Canonical BrowserExtension path must be a regular directory')
    if extension.exists():
        for path in extension.rglob('*'):
            if path.is_symlink():
                raise ValueError(f'Unexpected symbolic link in canonical extension: {path}')
            if path.is_file():
                existing[path.relative_to(extension).as_posix()] = path
    stale = set(existing) - expected_names
    if not stale <= tracked:
        raise ValueError(f'Untracked files would be removed from BrowserExtension: {sorted(stale - tracked)}')

    dependencies = REPOSITORY_ROOT / 'Dipendenze'
    expected_chrome = dependencies / f'RpSuite-Chrome-{chrome_version}.zip'
    expected_store = dependencies / f'{CHROME_STORE_PREFIX}{chrome_version}.zip'
    canonical_files = (
        REPOSITORY_ROOT / 'RpSuite-WordPress.zip',
        REPOSITORY_ROOT / CHATGPT_ARCHIVE,
        expected_chrome,
        expected_store,
    )
    if any(path.is_symlink() for path in canonical_files):
        raise ValueError('Canonical package paths cannot be symbolic links')
    stale_archives = [
        path for path in (
            *dependencies.glob('RpSuite-Chrome-[0-9]*.zip'),
            *dependencies.glob(f'{CHROME_STORE_PREFIX}*.zip'),
        ) if path not in (expected_chrome, expected_store)
    ]
    untracked_archives = [path for path in stale_archives
                          if path.is_symlink() or path.relative_to(REPOSITORY_ROOT).as_posix() not in tracked_all]
    if untracked_archives:
        raise ValueError(f'Untracked archives would be removed: {untracked_archives}')

    write_archive(canonical_files[0],
                  {'rpsuite-unified-control/' + name: data for name, data in wp.items()})
    write_archive(expected_chrome,
                  {'BrowserExtension/' + name: data for name, data in chrome.items()})
    write_archive(expected_store, chrome)
    write_archive(canonical_files[1], connector)

    for name in stale:
        existing[name].unlink()
    for path in stale_archives:
        path.unlink()
    for name, data in chrome.items():
        target = extension / name
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_bytes(data)
    for path in sorted(extension.rglob('*'), key=lambda item: len(item.parts), reverse=True):
        if path.is_dir() and not any(path.iterdir()):
            path.rmdir()
    actual = {
        path.relative_to(extension).as_posix(): path.read_bytes()
        for path in extension.rglob('*') if path.is_file()
    }
    if actual != chrome:
        raise ValueError('Canonical BrowserExtension differs from exact source')

    source_sha = subprocess.check_output(
        ['git', 'rev-parse', 'HEAD'], cwd=REPOSITORY_ROOT, text=True,
    ).strip()
    (dependencies / 'RELEASE-SOURCE.txt').write_text(source_sha + '\n', encoding='ascii')
    tracked_paths = subprocess.check_output(
        ['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard'], cwd=REPOSITORY_ROOT,
    ).decode().split('\0')
    sums = []
    for name in sorted(path for path in tracked_paths if path and path != 'Dipendenze/SHA256SUMS.txt'):
        path = REPOSITORY_ROOT / name
        if path.is_file():
            sums.append(f'{digest(path.read_bytes())}  {name}\n')
    (dependencies / 'SHA256SUMS.txt').write_text(''.join(sums), encoding='utf-8', newline='\n')
    print(f'Canonical distribution synchronized from {source_sha}; Chrome {chrome_version}.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--chatgpt-mcp-url', help="Build a separate connector ZIP for this site's HTTPS MCP URL")
    parser.add_argument('--canonical', action='store_true',
                        help='Synchronize the current official branch distribution in place')
    options = parser.parse_args()
    if options.canonical and options.output.resolve() != REPOSITORY_ROOT.resolve():
        parser.error('--canonical requires --output to be the repository root')
    if options.canonical and options.chatgpt_mcp_url is not None:
        parser.error('--canonical cannot publish a site-specific connector package')
    if options.chatgpt_mcp_url is not None and (options.output / CONNECTED_ARCHIVE).exists():
        parser.error('Lo ZIP configurato esiste già. Spostalo prima di generarne un altro.')
    connected = chatgpt_files(options.chatgpt_mcp_url) if options.chatgpt_mcp_url is not None else None
    options.output.mkdir(parents=True, exist_ok=True)
    plugin_root = ROOT / 'apps/wordpress/rpsuite-unified-control'
    extension_root = ROOT / 'apps/chrome'
    wp, wp_version = load_component(plugin_root, 'MANIFEST.json')
    chrome, chrome_version = load_component(extension_root, 'COMPONENT-MANIFEST.json', is_chrome=True)
    for root, name, files in ((plugin_root, 'MANIFEST.json', wp),
                              (extension_root, 'COMPONENT-MANIFEST.json', chrome)):
        for manifest in (name, 'FILE-INTEGRITY.json'):
            if (root / manifest).read_bytes() != files[manifest]:
                raise ValueError(f'Stale release manifest: {(root / manifest).relative_to(ROOT)}')
    connector = chatgpt_files()
    defensive = []
    findings = [(name, reason) for prefix, component in (
        ('apps/wordpress/rpsuite-unified-control/', wp), ('apps/chrome/', chrome),
        ('integrations/chatgpt/', connector), ('integrations/chatgpt/', connected or {}))
        for path, data in component.items() for name, reason in inspect_payload(prefix + path, data, defensive=defensive)]
    print(f'Retirement audit: {len(defensive)} reviewed defensive lines; {len(findings)} blocking findings.')
    if findings:
        sample = '; '.join(f'{name}: {reason}' for name, reason in findings[:10])
        raise ValueError(f'Retired workstation runtime present: {len(findings)} findings; {sample}')
    if options.canonical:
        publish_canonical(wp, chrome, chrome_version, connector)
        return
    wp_archive = options.output / f'RpSuite-WordPress-{wp_version}.zip'
    chrome_archive = options.output / f'RpSuite-Chrome-{chrome_version}.zip'
    store_archive = options.output / f'{CHROME_STORE_PREFIX}{chrome_version}.zip'
    chatgpt_archive = options.output / CHATGPT_ARCHIVE
    write_archive(wp_archive, {'rpsuite-unified-control/' + name: value for name, value in wp.items()})
    write_archive(chrome_archive, {'BrowserExtension/' + name: value for name, value in chrome.items()})
    write_archive(store_archive, chrome)
    write_archive(chatgpt_archive, connector)
    output = [wp_archive, chrome_archive, store_archive, chatgpt_archive]
    if connected is not None:
        connected_archive = options.output / CONNECTED_ARCHIVE
        write_archive(connected_archive, connected, exclusive=True)
        output.append(connected_archive)
    checksums = ''.join(f'{digest(path.read_bytes())}  {path.name}\n' for path in output)
    (options.output / 'SHA256SUMS.txt').write_text(checksums, encoding='utf-8', newline='\n')
    print(checksums, end='')


if __name__ == '__main__':
    main()
