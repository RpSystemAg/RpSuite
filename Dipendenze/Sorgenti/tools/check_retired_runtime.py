"""Fail-closed inventory audit for the removed workstation execution plane."""
import argparse
import gzip
import hashlib
import io
from pathlib import Path, PurePosixPath
import re
import subprocess
import zipfile

LIMIT = 64 * 1024 * 1024
PATH = re.compile(r'(?:^|/)(?:rp_local_agent|native-host|apps/windows|local-core-operations|playwright-driver)(?:/|$)|(?:^|/)(?:local-core-transport|rp-playwright-extension-bridge|playwright-official-lane)\.js$|(?:^|/)(?:local_core_commands|local_core_services|mcp_tools_local_core)(?:/|$)|\.(?:exe|msi)$', re.I)
PHYSICAL_PATH = re.compile(r'(?:^|/)(?:rp_local_agent|native-host|apps/windows|local-core-operations|playwright-driver)(?:/|$)|(?:^|/)(?:local-core-transport|rp-playwright-extension-bridge|playwright-official-lane)\.js$|\.(?:exe|msi)$', re.I)
TEXT = re.compile(rb'\b(?:rp_local_agent|local_core|local_core_native|local_core_running|local_agent|local_playwright|local_database|local_filesystem|local_wp_cli|local_wp_cli_bridge|local_process_state|local_core_commands|local_core_services|mcp_tools_local_core|single_local_static_authority|rpsg_exact_local_status|nativeMessaging|connectNative|sendNativeMessage|prstudioLocalCoreConfig)\b|\b(?:Local Core|RP Local Agent|RpSuite-Local|RpSuite-NativeHost)\b|com\.rpsuite\.browser_bridge|\b(?:localhost|127\.0\.0\.1):(?:19487|18777|18887)\b|\blocal\.(?:fs|process|playwright|skill|workflow|subtask|shell|status|analysis|command)\b|/playwright/(?:status|execute|verify)\b', re.I)
TEXT = re.compile(TEXT.pattern + rb"|\b(?:rpLocalAgent|localTaskExecutor|delegatedByLocalAgent|prstudioLocalCoreWordPressLinkV1|local_task_status|official_playwright_compat|local_core_command|local_core_service|rp-playwright-extension-bridge|local-core-transport|playwright-official-lane)\b", re.I)
TEXT = re.compile(TEXT.pattern + rb"|\b(?:Local[ -]Studio|local-core|Local Agent|Local Playwright)\b", re.I)
TEXT_SUFFIXES = {'.js', '.mjs', '.cjs', '.php', '.py', '.ps1', '.cmd', '.bat', '.sh', '.json', '.jsonl', '.yaml', '.yml', '.md', '.txt', '.html', '.xml', '.ini', '.toml', '.css'}
EXCLUDED_NAMES = {'check_retired_runtime.py', 'test_retired_runtime_audit.py', 'retired-native-transport.test.mjs', 'REGISTRO-LAVORO.md', 'CHANGELOG.md', 'LICENSE', 'THIRD-PARTY-NOTICES.md'}


# Reviewed non-operational lines only; any change must be reviewed again.
DEFENSIVE_LINES = {'apps/chrome/service-worker.js': {'98b292b54a7818921a41e517140e5a9bb271190090bed583089817e2763f2b41': 'delete obsolete storage key'}, 'apps/wordpress/rpsuite-unified-control/includes/class-prstudio-uc-capability-registry.php': {'4d0180488a5a73dd1a417d9404a0d3b4c597346c44194d56768ab3742c0091f5': 'reject obsolete capability routing'}, 'apps/wordpress/rpsuite-unified-control/includes/class-prstudio-uc-command-compiler.php': {'ca7b5d2d50dff1188bb0e96950ddb9bdf6780d6d665d6e212792a10861944bf9': 'reject obsolete execution domains', '4024a0e1e254154087b372049a4b54ce0a8e3a9be70ab5c06ea1ee1244ae0929': 'reject obsolete execution domains', '0d1e349030bc8c74abd4c7b0f2cb98b0e76d311a591218b939645d189b0ad020': 'reject obsolete execution domains'}, 'apps/wordpress/rpsuite-unified-control/includes/class-prstudio-uc-complete-runtime-registry.php': {'560cec71ad6b221fe50c20ed50ce11df0c5e32b7de060450505e9dbae3ae26f5': 'reject obsolete registry categories and lanes', '2aadee11b2b2950ddc3481709810189cb3f38e0ab6dd6fc5f15da70c069e0c0f': 'reject obsolete registry categories and lanes', '03f06e38af6bb7d411234ab290d1e537cdbef2d4aaa0a76e6f936101b52d3e40': 'reject obsolete registry categories and lanes', '1bc5ff788e39a6c2dc1ac2fea874a7935aa23b265e5feacd7f0145da6e2bbbe8': 'reject obsolete registry categories and lanes'}, 'apps/wordpress/rpsuite-unified-control/includes/class-prstudio-uc-store.php': {'df371601ee13dc9206bcdc8a33976e19eed1d2725f40e4bc9c269d7fceed121e': 'reject obsolete device identity'}, 'apps/wordpress/rpsuite-unified-control/includes/class-prstudio-uc-admin.php': {'25c188a28f7cf6009c081e16429f2653e8d688c396bb54423dd35682333cc9a1': 'remove obsolete browser pairing key'}, 'apps/wordpress/rpsuite-unified-control/includes/class-prstudio-uc-rest.php': {'ada7fce917c4e9aaec5b2e58c298e14a7d6c372d85b6dad57cd086be89b4fd75': 'deny pairing escalation and preserve authenticated immutable identity', '1ad4ff72f4f99f127e82aa0b89070faa05b79c26d8f9b52b8aa150f159dd90a6': 'deny pairing escalation and preserve authenticated immutable identity', 'ebb0d553462383d93d1abdbd604edd8db390985ed9a9b33f601c71a1b8a51aac': 'deny pairing escalation and preserve authenticated immutable identity', '4295c3f334ab3049d21db95e4eb724841cdd1e0c83fdb857a72c9f80398a1616': 'deny pairing escalation and preserve authenticated immutable identity', '407717b53d9eaaafab59fb8733abeb7e82c090d7de6884adbb361b6550f69b0f': 'deny pairing escalation and preserve authenticated immutable identity', '6f47c2df451eff036871ba6c37533c5be91301591d2132571f5b6098ab494600': 'deny pairing escalation and preserve authenticated immutable identity', '76d13c9b9319a5118a34551c1bb04599b6b10946d917cbe1b820eb1f4e00d022': 'deny pairing escalation and preserve authenticated immutable identity', '579cf10cc1c81d6300d9c266a7b47877a102b020f2e5dcc84ca372e94eed6054': 'deny pairing escalation and preserve authenticated immutable identity'}, 'apps/chrome/tests/session05-bridge-reconnect.test.mjs': {'3c9f3bcc00570759994f012b455874487cf308129814fe42e169d839ad8ba494': 'test fake native API must never be invoked'}, 'apps/chrome/tests/session09-orchestration-state-properties.test.mjs': {'7bed644da1bd23a906339c64c97f832f5f503f6f22fc230722000c467fb8fbdd': 'negative cross-owner replay regression'}, 'apps/chrome/tests/m08-bridge-cdp-security.test.mjs': {'741f2498c8de6f8fa729b28c8e6fdc4e9ce12180961e6888db8ec1264d33b3f0': 'negative absent native permission and API test', 'd091b6c43db0d941d42193afbbe0e84bc5012ca8931a5e555006500cec4156fa': 'negative absent native permission and API test'}, 'apps/chrome/tests/cdp-only-e2e.cjs': {'02820173a439d3b2fb85ec48940af9529948b8f76ce6534c5ec4a7071b8bc903': 'assert native permission absent from live manifest'}, 'apps/chrome/tests/cdp-first-engine.test.mjs': {'741f2498c8de6f8fa729b28c8e6fdc4e9ce12180961e6888db8ec1264d33b3f0': 'assert removed module and permission absent', '9022bf7b112e0a872946d25d0c9d3372136c123aa1d66b3067291fbb696d336f': 'assert removed module and permission absent'}, 'apps/chrome/tests/retired-executor-absence.test.mjs': {'8265b94ea91799f7fb13ac64391fd1681c4db9496ef3e1e1ff748a1a1f6b0aff': 'assert retired lane and module rejected', 'c1a81eff96a02971ecdaa1974a55c0723708e82fc986d9681acd34afec72efe9': 'assert retired lane and module rejected'}, 'tests/integration/test-gateway-worker.php': {'328b21a85d5dc58c1c58596da604bf83a0ea61d2192710624f28d6a2ebec96a9': 'negative retired route authorization regression', '0150423e7fa1ee4b22fdef833d2f9eae8c37ef2667173f401ef1a690b20ebe26': 'negative retired route authorization regression', 'e40f6f12720c15fbf483143427b167f0801389b27df112f05e82c2b7db6be65e': 'negative retired route authorization regression'}, 'tests/integration/test-retired-compiler.php': {'241f35a4329616e3dc890110257d98cce0242e9c5ad53ee38fb1b998d344dbd3': 'negative retired route and contract regression', '6f67104d0d4f6dd535c5a490a5972d0db29b633466faec3f079d7a1ebbf64f65': 'negative retired route and contract regression', 'be4a879f2ac4834af90a6eeac43d503a1d43b8d18ff3836b8df976a8e5895dd9': 'negative retired route and contract regression', 'c190284671c53066dc445d1959260aa56bea3c0cacd5ff2c40cb1ed3e143f35e': 'negative retired route and contract regression', 'a76b352b0b002ad460e745e3668c41a402ad865e0e302bf041b284133bfc051f': 'negative retired route and contract regression', '13514b4b77965637b4f93883310015801680cbabe4e02584e0a780b8745c029d': 'negative retired route and contract regression'}, 'tests/integration/test-gateway-continuity.php': {'25bcaa36a1242976cd5065048602f3b9146ead7be867c9f9892218b6e9856af9': 'historical terminal receipt; no redispatch'}, 'tests/integration/test-compound-routing.php': {'f24225abd1512164b7b52d9ace25252dbf9710270c8e4e7a111634f25ac50aa1': 'negative retired operation regression', 'aed3f1a6ba9faad072896ab91d3fa3e783c6c5b9e1f3104e1920af67be0c9924': 'negative retired operation regression', 'a18208e1db63faf638f1eb3484805bb47d5bccda3ee5aed18f80c9a730631281': 'negative retired operation regression', '67b2371e531c2e59e06b1251e8502a1d97df73e64749614e09e730a718985dca': 'negative retired operation regression', '01d9fc674b377f779b72122b23eef36b36d252237c9d6a3be868f7d5fbfed1ce': 'negative retired operation regression', '6b6c043e478b9950cbf65103edb338018aabbd4050dff3bfc70796792fdce331': 'negative retired operation regression', '50fd3946d81390270d1da53484d2a63c7cc90e32353d048ba22ee57406a049dc': 'negative retired operation regression', '1068767903d4c6e8dd445800c41db85dd6b596f02ebfa46bbe1c5b5a9cf275f5': 'negative retired operation regression'}, 'tests/integration/test-capability-inventory.php': {'180f9c6539e143ab8abff6d7926eb19a6fc58de1ff8821caa174a0734e504891': 'assert retired domains absent'}, 'tests/integration/test-playwright-route.php': {'153947efebee66de550186d5f39fa6ade8fcbf2ebc3172358cef6057c215482e': 'negative retired operation and identity regression', 'b27bebf0323dbc7285be07631ecd28726694a0cf435e93f0ce19612f15bd6fd0': 'negative retired operation and identity regression', '3fd4c8230d2cdb00b03c854ba68b90b2e8a37e7765c1bb12fdedc2c3320e2407': 'negative retired operation and identity regression'}}

def canonical_source_path(name):
    if name.startswith('Dipendenze/Sorgenti/'):
        return name[len('Dipendenze/Sorgenti/'):]
    if name.startswith('BrowserExtension/'):
        return 'apps/chrome/' + name[len('BrowserExtension/'):]
    if '!/' in name:
        outer, member = name.split('!/', 1)
        if '!/' in member:
            return name
        archive = PurePosixPath(outer).name
        if re.fullmatch(r'RpSuite-WordPress(?:-[0-9.]+)?\.zip', archive) and member.startswith('rpsuite-unified-control/'):
            return 'apps/wordpress/' + member
        if re.fullmatch(r'RpSuite-Chrome-[0-9.]+\.zip', archive) and member.startswith('BrowserExtension/'):
            return 'apps/chrome/' + member[len('BrowserExtension/'):]
        if re.fullmatch(r'RpSuite-Chrome-WebStore-[0-9.]+\.zip', archive):
            return 'apps/chrome/' + member
    return name


def excluded(path):
    p = PurePosixPath(path)
    return p.name in EXCLUDED_NAMES or 'THIRD-PARTY-LICENSES' in p.parts or path.startswith('Dipendenze/QA/')


def inspect_payload(name, data, depth=0, defensive=None):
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
                    hits.extend(inspect_payload(label, archive.read(member), depth + 1, defensive))
        elif name.lower().endswith('.gz'):
            with gzip.GzipFile(fileobj=io.BytesIO(data)) as stream:
                raw = stream.read(LIMIT + 1)
            hits.extend(inspect_payload(name[:-3], raw, depth + 1, defensive))
        elif PurePosixPath(name).suffix.lower() in TEXT_SUFFIXES:
            reviewed = DEFENSIVE_LINES.get(canonical_source_path(name), {})
            seen_defensive = set()
            for lineno, line in enumerate(data.splitlines(), 1):
                markers = {match.group().lower() for match in TEXT.finditer(line)}
                if not markers:
                    continue
                fingerprint = hashlib.sha256(line.strip()).hexdigest()
                if fingerprint in reviewed and fingerprint not in seen_defensive:
                    seen_defensive.add(fingerprint)
                    if defensive is not None:
                        defensive.append((name, f'line {lineno}: {reviewed[fingerprint]} [{fingerprint}]'))
                    continue
                for marker in sorted(markers):
                    hits.append((name, f'line {lineno}: {marker.decode("ascii", errors="replace")}'))
    except (OSError, EOFError, RuntimeError, zipfile.BadZipFile) as exc:
        hits.append((name, f'unreadable archive: {exc}'))
    return hits


def audit_tree(root, paths, defensive=None):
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
            hits.extend(inspect_payload(name, path.read_bytes(), defensive=defensive))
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
    defensive = []
    hits = audit_tree(root, paths, defensive)
    print(f"RETIRED_RUNTIME_DEFENSIVE: {len(defensive)} reviewed non-operational lines.")
    for name, message in defensive:
        print(f"RETIRED_RUNTIME_DEFENSIVE_LINE {name}: {message}")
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
