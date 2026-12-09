"""Read back requested filesystem effects from authorized paths."""

import hashlib
import json
import os
from pathlib import Path
import stat
import tempfile

from .fs_provider import file_write_bytes
from .path_policy import PathPolicyError

TRANSFER = frozenset(('local.fs.copy', 'local.fs.move', 'local.fs.rename'))
SUPPORTED = TRANSFER | {'local.fs.append', 'local.fs.cleanup_empty', 'local.fs.temp_workspace'}


def _manifest(fs, root, *, validate_writes=False):
    """Return kind and content digest by relative name, preserving denied entries."""
    records = {}

    def visit(path, ancestors):
        relative = path.relative_to(root).as_posix()
        try:
            resolved = fs._p(path, validate_writes)
        except PathPolicyError:
            records[relative] = ('denied', None)
            return
        mode = resolved.stat().st_mode
        if stat.S_ISDIR(mode):
            if resolved in ancestors:
                records[relative] = ('unsupported', None)
                return
            records[relative] = ('dir', None)
            for child in resolved.iterdir():
                visit(path / child.name, ancestors | {resolved})
        elif stat.S_ISREG(mode):
            records[relative] = ('file', fs.hash(resolved)['digest'])
        else:
            records[relative] = ('unsupported', None)

    visit(root, set())
    return records


def _digest(records):
    return hashlib.sha256(json.dumps(records, sort_keys=True, separators=(',', ':')).encode()).hexdigest()


def _reference_path(fs, args):
    requested = args.get('path', args.get('root', '.'))
    return requested, fs._p(requested, True)


def prepare(fs, action, args):
    if action in TRANSFER:
        source = fs._p(args['src'], action != 'local.fs.copy')
        destination = fs._p(args['dst'], True)
        records = _manifest(fs, source, validate_writes=action != 'local.fs.copy')
        if any(kind not in ('file', 'dir') for kind, _ in records.values()):
            return None
        return {'source': source, 'destination': destination, 'records': records}

    if action == 'local.fs.append':
        path = fs._p(args['path'], True)
        payload = file_write_bytes(args.get('data', ''), args.get('binary', False))
        digest = hashlib.sha256()
        size = 0
        try:
            stream = path.open('rb')
        except FileNotFoundError:
            pass
        else:
            with stream:
                before = os.fstat(stream.fileno())
                if not stat.S_ISREG(before.st_mode):
                    raise ValueError('append_requires_regular_file')
                for chunk in iter(lambda: stream.read(1024 * 1024), b''):
                    digest.update(chunk)
                    size += len(chunk)
                fs._confirm_file_version(path, stream, before)
        digest.update(payload)
        return {'path': path, 'before_size': size, 'payload_bytes': len(payload),
                'payload_sha256': hashlib.sha256(payload).hexdigest(), 'expected_sha256': digest.hexdigest()}

    if action == 'local.fs.cleanup_empty':
        requested, root = _reference_path(fs, args)
        before = _manifest(fs, root, validate_writes=True)
        if before['.'][0] != 'dir':
            raise NotADirectoryError(root)
        remaining = dict(before)
        remove_files = bool(args.get('remove_zero_byte_files', True))
        remove_dirs = bool(args.get('remove_empty_dirs', True))
        empty_digest = hashlib.sha256(b'').hexdigest()
        removed_files = {name for name, entry in before.items()
                         if remove_files and entry == ('file', empty_digest)}
        for name in removed_files:
            del remaining[name]
        removed_dirs = set()
        if remove_dirs:
            parents = {}
            for name in remaining:
                if name != '.':
                    parent = Path(name).parent.as_posix()
                    parents[parent] = parents.get(parent, 0) + 1
            dirs = (name for name, entry in remaining.items() if name != '.' and entry[0] == 'dir')
            for name in sorted(dirs, key=lambda value: value.count('/'), reverse=True):
                if not parents.get(name):
                    removed_dirs.add(name)
                    del remaining[name]
                    parent = Path(name).parent.as_posix()
                    parents[parent] -= 1
        return {'requested': requested, 'root': root, 'remaining': remaining,
                'removed_files': removed_files, 'removed_dirs': removed_dirs,
                'remove_zero_byte_files': remove_files, 'remove_empty_dirs': remove_dirs}

    base = fs.policy.roots[0] if fs.policy.roots and not fs.policy.full_access else Path(tempfile.gettempdir())
    return {'base': fs._p(base, True), 'prefix': args.get('prefix', 'rp-')}


def verify(fs, action, args, result, prepared):
    if action in TRANSFER:
        source = prepared['source']
        destination = prepared['destination']
        expected = prepared['records']
        moved = action != 'local.fs.copy'
        actual = _manifest(fs, destination)
        try:
            fs._p(source, moved).stat()
            source_present = True
        except FileNotFoundError:
            source_present = False
        if moved:
            matches = not source_present and actual == expected
        else:
            matches = source_present and _manifest(fs, source) == expected
            matches = matches and all(actual.get(name) == entry for name, entry in expected.items())
        kind, file_digest = expected['.']
        if not matches or result.get('path') != str(destination) or result.get('kind') != kind:
            return None
        if kind == 'file' and result.get('sha256') != file_digest:
            return None
        observed = {name: actual[name] for name in expected}
        return {'request_source': args['src'], 'request_destination': args['dst'],
                'destination': str(destination), 'kind': kind, 'file_sha256': file_digest,
                'expected_sha256': _digest(expected), 'observed_sha256': _digest(observed),
                'source_present': source_present, 'entries': len(expected)}

    if action == 'local.fs.append':
        path = prepared['path']
        observed = fs.stat(path)
        size = prepared['before_size'] + prepared['payload_bytes']
        if (result.get('path') != str(path) or result.get('size') != size or observed['size'] != size
                or result.get('sha256') != observed['sha256'] or observed['sha256'] != prepared['expected_sha256']):
            return None
        return {**prepared, 'path': str(path), 'request_path': args['path'],
                'size': size, 'observed_sha256': observed['sha256']}

    if action == 'local.fs.cleanup_empty':
        root = prepared['root']
        remaining = _manifest(fs, root, validate_writes=True)
        files = sorted(str(root / name) for name in prepared['removed_files'])
        dirs = sorted(str(root / name) for name in prepared['removed_dirs'])
        if (remaining != prepared['remaining'] or result.get('root') != str(root)
                or sorted(result.get('removed_zero_byte_files', ())) != files
                or sorted(result.get('removed_empty_directories', ())) != dirs
                or result.get('removed_count') != len(files) + len(dirs)):
            return None
        return {'request_path': prepared['requested'], 'root': str(root),
                'remove_zero_byte_files': prepared['remove_zero_byte_files'],
                'remove_empty_dirs': prepared['remove_empty_dirs'],
                'removed_files': len(files), 'removed_dirs': len(dirs),
                'expected_sha256': _digest(prepared['remaining']), 'observed_sha256': _digest(remaining)}

    path = fs._p(result['path'], True)
    if (path.parent != prepared['base'] or not path.name.startswith(prepared['prefix'])
            or not path.is_dir() or any(path.iterdir())):
        return None
    return {'prefix': prepared['prefix'], 'path': str(path), 'name': path.name,
            'base': str(prepared['base']), 'empty_directory': True}
