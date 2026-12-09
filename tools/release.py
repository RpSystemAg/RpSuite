"""Build matching WordPress, Chrome, ChatGPT and optional Windows archives."""
import argparse
import base64
from hashlib import sha256
import json
from pathlib import Path, PurePosixPath
import re
from tempfile import NamedTemporaryFile
from urllib.parse import parse_qsl, urlsplit
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo

ROOT = Path(__file__).resolve().parents[1]
CHATGPT_ARCHIVE = 'RpConnector-ChatGPT.zip'
CHROME_STORE_PREFIX = 'RpSuite-Chrome-WebStore-'
WINDOWS_BASE_MANIFEST_SHA256 = '56385e69a0384a171c30853e3f3117753305ca997aa13fb1a6e6e2e3fde2c501'


def digest(data):
    return sha256(data).hexdigest()


def encode(data):
    return (json.dumps(data, ensure_ascii=False, indent=2) + '\n').encode()


def check_names(names):
    seen = set()
    for name in names:
        path = PurePosixPath(name)
        folded = name.casefold()
        if (not name or path.is_absolute() or path.as_posix() != name or '..' in path.parts
                or '\\' in name or ':' in name or folded in seen):
            raise ValueError(f'Invalid or duplicate archive member: {name!r}')
        seen.add(folded)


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
    manifest = json.loads((connector / 'plugin.json').read_bytes())
    manifest['name'] = 'rpconnector'
    manifest['license'] = 'MIT'
    manifest['repository'] = 'https://github.com/RpSystemAg/RpSuite'
    openai = manifest['extensions']['com.openai']
    del openai['apps']
    manifest.pop('author', None)
    description = 'Collega WordPress, WooCommerce, Browser e RpSuite Local tramite il gateway MCP OAuth.'
    manifest['description'] = description
    openai['interface'] = {
        'displayName': 'RpConnector',
        'shortDescription': 'Operazioni WordPress via MCP',
        'longDescription': description,
        'category': 'Business & Operations',
        'websiteURL': manifest['repository'],
        'supportURL': manifest['repository'] + '/issues',
        'logo': './assets/logo.png',
        'composerIcon': './assets/logo.png',
    }
    files = {
        'plugin.json': encode(manifest),
        'assets/logo.png': (ROOT / 'apps/windows/install/RpSuite-Wizard.png').read_bytes(),
        'README.md': (root / 'INSTALLAZIONE-WEB.md').read_bytes(),
    }
    if mcp_url is not None:
        endpoint = urlsplit(mcp_url)
        if (endpoint.scheme != 'https' or not endpoint.hostname or endpoint.username is not None
                or endpoint.fragment or not endpoint.path.startswith('/') or '#' in mcp_url
                or any(char.isspace() or char in '\\\\<>"' for char in mcp_url)):
            raise ValueError('Specify an HTTPS MCP endpoint without URL credentials or a fragment')
        if endpoint.port == 0 or '%' in endpoint.netloc:
            raise ValueError('Specify a valid HTTPS MCP authority')
        if endpoint.query and parse_qsl(endpoint.query, keep_blank_values=True) != [
            ('rest_route', '/prstudio-unified/v1/mcp')
        ]:
            raise ValueError('Only the standard WordPress REST route query is supported in a portable ZIP')
        mcp = json.loads((connector / 'mcp.json').read_bytes())
        server = mcp['mcpServers']['rpconnector']
        server['url'] = mcp_url
        files['mcp.json'] = encode(mcp)
    for package in (connector, root / 'rpsuite-personal'):
        for skill in sorted(package.glob('skills/*/SKILL.md')):
            path = skill.relative_to(package).as_posix()
            if path in files:
                raise ValueError(f'Duplicate ChatGPT skill {path}')
            files[path] = skill.read_bytes()
    return files


def write_archive(target, files):
    check_names(files)
    with NamedTemporaryFile(dir=target.parent, suffix='.tmp', delete=False) as stream:
        staged = Path(stream.name)
    try:
        with ZipFile(staged, 'w', compression=ZIP_DEFLATED) as archive:
            for name, source in sorted(files.items()):
                info = ZipInfo(name)
                info.external_attr = 0o100644 << 16
                archive.writestr(info, source, compress_type=ZIP_DEFLATED, compresslevel=6)
        with ZipFile(staged) as archive:
            if len(archive.namelist()) != len(files) or set(archive.namelist()) != set(files):
                raise ValueError(f'Archive inventory mismatch: {target.name}')
            for name, source in files.items():
                if digest(archive.read(name)) != digest(source):
                    raise ValueError(f'Archive content mismatch: {target.name}/{name}')
        staged.replace(target)
    finally:
        staged.unlink(missing_ok=True)


def windows_files(base, chrome, wordpress_zip):
    with ZipFile(base) as archive:
        check_names(archive.namelist())
        manifest = archive.read('FILE-INTEGRITY.json')
        if digest(manifest) != WINDOWS_BASE_MANIFEST_SHA256:
            raise ValueError('Windows base manifest is outside the approved release baseline')
        metadata = json.loads(manifest)
        if set(archive.namelist()) != set(metadata['files']) | {'FILE-INTEGRITY.json'}:
            raise ValueError('Windows base archive differs from its manifest')
        files = {name: archive.read(name) for name in metadata['files']}
        if integrity_records(files) != metadata['files']:
            raise ValueError('Windows base failed SHA-256 verification')

    ext_names = {name for name in files if name.startswith('BrowserExtension/')}
    if ext_names != {'BrowserExtension/' + name for name in chrome}:
        raise ValueError('Chrome package inventory is inconsistent with this Windows base')
    files.update({'BrowserExtension/' + name: content for name, content in chrome.items()})
    windows = ROOT / 'apps/windows'
    for name in files.copy():
        if name.startswith('rp_local_agent/'):
            files[name] = (windows / 'agent' / name).read_bytes()
    for file in (windows / 'install').iterdir():
        installed = 'agent-config.json' if file.name == 'agent-config.example.json' else file.name
        if installed in files:
            files[installed] = file.read_bytes()
    native_name = 'native-host/com.rpsuite.browser_bridge.json'
    files[native_name] = (windows / native_name).read_bytes()
    extension_key = base64.b64decode(json.loads(chrome['manifest.json'])['key'], validate=True)
    extension_id = digest(extension_key)[:32].translate(str.maketrans('0123456789abcdef', 'abcdefghijklmnop'))
    native = json.loads(files[native_name])
    if (native['allowed_origins'] != [f'chrome-extension://{extension_id}/']
            or files['native-extension-id.txt'].decode('utf-8-sig').strip() != extension_id):
        raise ValueError('Native Messaging and Chrome extension IDs differ')
    files['Resources/RpSuite-WordPress.zip'] = wordpress_zip
    build = json.loads(files['BUILD-INFO.json'])
    build['wordpress_candidate_sha256'] = digest(wordpress_zip)
    files['BUILD-INFO.json'] = encode(build)
    metadata['files'] = integrity_records(files)
    files['FILE-INTEGRITY.json'] = encode(metadata)
    return files, build['installer_version']


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--windows-base', type=Path, help='Verified Windows payload archive')
    parser.add_argument('--chatgpt-mcp-url', help="Build a separate connector ZIP for this site's HTTPS MCP URL")
    options = parser.parse_args()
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
    wp_archive = options.output / f'RpSuite-WordPress-{wp_version}.zip'
    chrome_archive = options.output / f'RpSuite-Chrome-{chrome_version}.zip'
    store_archive = options.output / f'{CHROME_STORE_PREFIX}{chrome_version}.zip'
    chatgpt_archive = options.output / CHATGPT_ARCHIVE
    write_archive(wp_archive, {'rpsuite-unified-control/' + name: value for name, value in wp.items()})
    write_archive(chrome_archive, {'BrowserExtension/' + name: value for name, value in chrome.items()})
    write_archive(store_archive, chrome)
    write_archive(chatgpt_archive, chatgpt_files())
    output = [wp_archive, chrome_archive, store_archive, chatgpt_archive]
    if connected is not None:
        connected_archive = options.output / 'RpConnector-ChatGPT-Collegato.zip'
        write_archive(connected_archive, connected)
        output.append(connected_archive)
    if options.windows_base:
        files, version = windows_files(options.windows_base, chrome, wp_archive.read_bytes())
        target = options.output / f'RpSuite-Local-{version}-Payload.zip'
        write_archive(target, files)
        output.append(target)
    checksums = ''.join(f'{digest(path.read_bytes())}  {path.name}\n' for path in output)
    (options.output / 'SHA256SUMS.txt').write_text(checksums, encoding='utf-8', newline='\n')
    print(checksums, end='')


if __name__ == '__main__':
    main()
