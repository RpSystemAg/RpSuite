"""Configure a portable RpConnector ZIP for a specific WordPress site."""
import argparse
from hashlib import sha256
import json
import os
import stat
from pathlib import Path, PurePosixPath
import re
from tempfile import NamedTemporaryFile
from urllib.error import HTTPError
from urllib.parse import parse_qsl, urlsplit, urlunsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener
from zipfile import BadZipFile, ZIP_DEFLATED, ZipFile, ZipInfo


CHATGPT_ARCHIVE = 'RpConnector-ChatGPT.zip'
CONNECTED_ARCHIVE = 'RpConnector-ChatGPT-Collegato.zip'
DEFAULT_SCOPES = ('prstudio.read', 'prstudio.write')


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


def write_archive(target, files, *, exclusive=False):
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
        if exclusive:
            # Atomically publish verified bytes without replacing an archive
            # created by another process during OAuth discovery. Fail closed
            # on filesystems that do not support atomic hard links.
            os.link(staged, target)
        else:
            staged.replace(target)
    finally:
        staged.unlink(missing_ok=True)


def https_url(value):
    if (not isinstance(value, str) or '#' in value
            or any(char.isspace() or ord(char) < 32 or char in '\\<>"' for char in value)):
        raise ValueError('Usa un indirizzo HTTPS valido senza credenziali o frammenti.')
    url = urlsplit(value)
    if (url.scheme != 'https' or not url.hostname or url.username is not None
            or url.port == 0 or '%' in url.netloc):
        raise ValueError('Usa un indirizzo HTTPS valido senza credenziali o frammenti.')
    return url


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def read_json(opener, url):
    with opener.open(url, timeout=12) as response:
        payload = response.read(131073)
    if len(payload) > 131072:
        raise ValueError('Metadati OAuth troppo grandi.')
    metadata = json.loads(payload)
    if not isinstance(metadata, dict):
        raise ValueError('Il server non ha restituito un oggetto JSON di metadati OAuth.')
    return metadata


def read_oauth_discovery(endpoint):
    opener = build_opener(NoRedirect())
    request = Request(endpoint, data=b'{"jsonrpc":"2.0","id":1,"method":"tools/list"}',
                      headers={'Content-Type': 'application/json',
                               'Accept': 'application/json, text/event-stream'})
    try:
        with opener.open(request, timeout=12):
            raise ValueError('Il server MCP non ha richiesto OAuth. Usa Copia indirizzo in WordPress.')
    except HTTPError as error:
        with error:
            challenge = error.headers.get('WWW-Authenticate', '')
            scheme, _, params = challenge.strip().partition(' ')
            match = re.search(r'(?:^|,)\s*resource_metadata\s*=\s*"([^"]+)"', params, re.IGNORECASE)
            if scheme.casefold() != 'bearer':
                match = None
            if error.code != 401 or not match:
                raise ValueError('Il server MCP non ha pubblicato i metadati OAuth.') from error
    metadata_url = match[1]
    https_url(metadata_url)
    resource = read_json(opener, metadata_url)
    servers = resource.get('authorization_servers')
    if resource.get('resource') != endpoint or not isinstance(servers, list) or len(servers) != 1:
        raise ValueError('I metadati OAuth non corrispondono al server MCP indicato.')
    issuer = https_url(servers[0])
    if issuer.query:
        raise ValueError('L’indirizzo dell’issuer OAuth contiene una query.')
    well_known = '/.well-known/oauth-authorization-server'
    issuer_path = issuer.path.rstrip('/')
    discovery = urlunsplit((issuer.scheme, issuer.netloc, well_known + issuer_path, '', ''))
    try:
        oauth = read_json(opener, discovery)
    except HTTPError as error:
        with error:
            if error.code != 404 or not issuer_path:
                raise
        # RpSuite WordPress also publishes this route at the origin root.
        oauth = read_json(opener, urlunsplit((issuer.scheme, issuer.netloc, well_known, '', '')))
    challenges = oauth.get('code_challenge_methods_supported')
    if oauth.get('issuer') != servers[0] or not isinstance(challenges, list) or 'S256' not in challenges:
        raise ValueError('La configurazione del server OAuth non corrisponde all’issuer o manca PKCE S256.')
    # Older deployments can omit optional metadata. Never build a DCR package
    # when the advertised capabilities explicitly exclude our OAuth profile.
    for field, required in (('grant_types_supported', 'authorization_code'),
                            ('response_types_supported', 'code'),
                            ('token_endpoint_auth_methods_supported', 'none')):
        if field in oauth and (not isinstance(oauth[field], list) or required not in oauth[field]):
            raise ValueError(f'Profilo OAuth RpConnector incompatibile con {field}.')
    return oauth


def mcp_connection(endpoint):
    url = https_url(endpoint)
    if not url.path.startswith('/') or (url.query and parse_qsl(url.query, keep_blank_values=True) != [
        ('rest_route', '/prstudio-unified/v1/mcp')
    ]):
        raise ValueError('Incolla il collegamento MCP copiato da WordPress.')
    oauth = read_oauth_discovery(endpoint)
    endpoints = {key: oauth.get(source) for key, source in (
        ('authorizationUrl', 'authorization_endpoint'), ('tokenUrl', 'token_endpoint'),
        ('registrationUrl', 'registration_endpoint'),
    )}
    for address in endpoints.values():
        https_url(address)
    return {
        '$schema': 'https://agent-plugins.org/schemas/1.0.0/mcp.schema.json',
        'mcpServers': {
            'rpconnector': {
                'type': 'streamable-http',
                'url': endpoint,
                'extensions': {
                    'com.openai': {
                        'auth': {
                            'type': 'oauth',
                            **endpoints,
                            'client': {'mode': 'dcr'},
                            'resource': endpoint,
                            'baseScopes': [DEFAULT_SCOPES[0]],
                            'defaultScopes': list(DEFAULT_SCOPES),
                        }
                    }
                },
            }
        },
    }


def portable_files(bundle):
    """Validate the public connector layout before any network interaction."""
    names=bundle.namelist()
    check_names(names)
    required={'plugin.json','README.md','assets/logo.png',
              'skills/rpconnector-setup/SKILL.md',
              'skills/rpconnector-job-continuity/SKILL.md',
              'skills/rpsuite-continuity/SKILL.md',
              'skills/rpsuite-control-plane/SKILL.md',
              'skills/rpsuite-distribution-lifecycle/SKILL.md'}
    if not required<=set(names) or len(names)>256:
        raise ValueError('Archivio RpConnector incompleto o non valido.')
    if any(n not in required and not re.fullmatch(r'skills/[a-z0-9][a-z0-9-]{0,63}/SKILL\.md',n) for n in names):
        raise ValueError('Archivio RpConnector contiene file inattesi.')
    total=0
    for info in bundle.infolist():
        mode=stat.S_IFMT(info.external_attr>>16)
        if info.is_dir() or mode not in (0,stat.S_IFREG) or info.flag_bits&1:
            raise ValueError('Elemento ZIP non regolare o cifrato.')
        total+=info.file_size
        if not 0<info.file_size<=8*1024*1024 or total>32*1024*1024:
            raise ValueError('Archivio RpConnector troppo grande o vuoto.')
    files={name:bundle.read(name) for name in names}
    manifest=json.loads(files['plugin.json'])
    if not isinstance(manifest,dict):
        raise ValueError('Manifest RpConnector non valido.')
    extensions=manifest.get('extensions')
    if not isinstance(extensions,dict):
        raise ValueError('Estensioni manifest RpConnector non valide.')
    openai=extensions.get('com.openai',{})
    interface=openai.get('interface',{}) if isinstance(openai,dict) else {}
    if (manifest.get('name')!='rpconnector' or 'apps' in manifest or 'mcpServers' in manifest
        or not isinstance(openai,dict) or 'apps' in openai
        or not isinstance(interface,dict)
        or openai.get('onboardingSkill')!='./skills/rpconnector-setup/SKILL.md'
        or interface.get('logo')!='./assets/logo.png'
        or interface.get('composerIcon')!='./assets/logo.png'):
        raise ValueError(f'Seleziona lo ZIP generico {CHATGPT_ARCHIVE} della distribuzione.')
    if not files['assets/logo.png'].startswith(b'\x89PNG\r\n\x1a\n'):
        raise ValueError('Logo RpConnector non valido.')
    for name,value in files.items():
        if name.endswith('/SKILL.md'):
            front=value.decode('utf-8').splitlines()
            if not front or front[0]!='---':
                raise ValueError('Skill senza metadati: '+name)
            try:end=front.index('---',1)
            except ValueError:raise ValueError('Metadati skill non chiusi: '+name)
            expected=PurePosixPath(name).parent.name
            declared=[line.split(':',1)[1].strip() for line in front[1:end] if line.startswith('name:')]
            if declared!=[expected] or not any(line.startswith('description:') and line.split(':',1)[1].strip() for line in front[1:end]) or not any(line.strip() for line in front[end+1:]):
                raise ValueError('Skill incompleta o con identita diversa: '+name)
    return files


def configure_archive(source, target, endpoint):
    if target.exists():
        raise FileExistsError('Lo ZIP configurato esiste già. Spostalo prima di generarne un altro.')
    with ZipFile(source) as bundle:
        files = portable_files(bundle)
    files['mcp.json'] = encode(mcp_connection(endpoint))
    write_archive(target, files, exclusive=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('archive', type=Path)
    parser.add_argument('--endpoint', help='Indirizzo MCP HTTPS copiato da WordPress')
    args = parser.parse_args()
    target = args.archive.with_name(CONNECTED_ARCHIVE)
    try:
        endpoint = args.endpoint or input('Incolla l’indirizzo MCP copiato da WordPress: ').strip()
        configure_archive(args.archive, target, endpoint)
    except (OSError, EOFError, ValueError, BadZipFile, KeyError) as error:
        parser.exit(1, f'RpConnector: {error}\nConsulta la sezione ChatGPT del README.\n')
    print(f'ZIP da caricare in ChatGPT: {target}')


if __name__ == '__main__':
    main()
