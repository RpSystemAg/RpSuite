"""Independent, read-only evidence for ZIP, TAR and 7z filesystem effects."""

from __future__ import annotations

from contextlib import nullcontext
import gzip
import hashlib
import json
import lzma
import os
from pathlib import PurePosixPath
import stat
import tarfile
import time
from . import sevenzip
import zipfile
import zlib


SUPPORTED = frozenset(('local.fs.archive', 'local.fs.extract'))
_FORMATS = frozenset(('zip', 'tar', 'tar.gz', 'tgz', '7z'))
_DEFAULT_LIMITS = (100_000, 2 * 1024**3, 512 * 1024**2)
_MAX_LIMITS = (200_000, 8 * 1024**3, 2 * 1024**3)
_LIMIT_KEYS = ('max_entries', 'max_total_bytes', 'max_file_bytes')
_CHUNK_SIZE = 1024**2
_MAX_METADATA_READ = 64 * 1024**2
_MAX_ARCHIVE_SIZE = _MAX_LIMITS[1] + 256 * 1024**2
_MAX_TAR_PADDING = 1024**2
_DIR = ('dir', 0, '')
_UNVERIFIABLE = (OSError, EOFError, ValueError, RuntimeError, TypeError, KeyError,
                 OverflowError, tarfile.TarError, zipfile.BadZipFile, zlib.error, lzma.LZMAError)


def _json_sha256(value):
    encoded = json.dumps(value, ensure_ascii=False, separators=(',', ':')).encode('utf-8')
    return hashlib.sha256(encoded).hexdigest()


class _BoundedArchiveReader:
    """Limit metadata allocations and seek distances in the archive readers."""

    def __init__(self, stream, end, *, known_size):
        self.stream = stream
        self.end = end
        self.known_size = known_size

    def tell(self):
        return self.stream.tell()

    def seek(self, offset, whence=os.SEEK_SET):
        if whence == os.SEEK_CUR:
            offset += self.tell()
        elif whence == os.SEEK_END and self.known_size:
            offset += self.end
        elif whence != os.SEEK_SET:
            raise ValueError('unsupported_archive_seek')
        if offset < 0:
            # Match file.seek() for ZIP64 readers which catch OSError
            # when probing before the beginning of a short valid archive.
            raise OSError('archive_seek_out_of_bounds')
        if offset > self.end:
            raise ValueError('archive_seek_out_of_bounds')
        return self.stream.seek(offset)

    def read(self, size=-1):
        if size < 0:
            if not self.known_size:
                raise ValueError('unbounded_archive_read')
            size = self.end - self.tell()
        if size > _MAX_METADATA_READ:
            raise ValueError('archive_metadata_limit')
        if not self.known_size and self.tell() + size > self.end:
            raise ValueError('archive_read_out_of_bounds')
        return self.stream.read(size)

    def seekable(self):
        return True


class _Manifest:
    def __init__(self, fs, limits):
        self.fs = fs
        self.max_entries, self.max_total_bytes, self.max_file_bytes = limits
        self.rows = {}
        self.names = set()
        self.total_bytes = 0

    def add(self, name, size, read_content=None):
        name = self.fs._validate_archive_member(name.rstrip('/'))
        if any(part == '.' or '\x00' in part for part in name.split('/')):
            raise ValueError('noncanonical_archive_member')
        key = os.path.normcase(name)
        if key in self.names:
            raise ValueError('duplicate_archive_member')
        if len(self.rows) >= self.max_entries or not 0 <= size <= self.max_file_bytes:
            raise ValueError('archive_manifest_limit')
        if self.total_bytes + size > self.max_total_bytes:
            raise ValueError('archive_manifest_byte_limit')
        self.rows[name] = ('file', size, read_content()) if read_content else _DIR
        self.names.add(key)
        self.total_bytes += size

    def required_directories(self):
        inferred = {
            parent.as_posix()
            for name in self.rows
            for parent in PurePosixPath(name).parents
            if parent != PurePosixPath('.')
        }
        explicit = {name for name, row in self.rows.items() if row == _DIR}
        all_nodes = inferred | self.rows.keys()
        if len({os.path.normcase(name) for name in all_nodes}) != len(all_nodes):
            raise ValueError('ambiguous_archive_member_parent')
        if inferred.intersection(self.rows.keys() - explicit):
            raise ValueError('archive_file_used_as_directory')
        return inferred | explicit

    def digest(self):
        return _json_sha256(sorted(self.rows.items()))


def _stream_digest(stream, size):
    digest = hashlib.sha256()
    remaining = size
    while remaining:
        chunk = stream.read(min(_CHUNK_SIZE, remaining))
        if not chunk:
            raise ValueError('incomplete_archive_member')
        digest.update(chunk)
        remaining -= len(chunk)
    if stream.read(1):
        raise ValueError('oversized_archive_member')
    return digest.hexdigest()


def _disk_digest(fs, path, size):
    with path.open('rb') as stream:
        snapshot = os.fstat(stream.fileno())
        if not stat.S_ISREG(snapshot.st_mode) or snapshot.st_size != size:
            raise ValueError('archive_file_size_or_type_changed')
        digest = _stream_digest(stream, size)
        fs._confirm_file_version(path, stream, snapshot)
    return digest


def _source_manifest(fs, args, destination):
    format = args.get('format', 'zip')
    paths = args['paths']
    if format not in _FORMATS or not isinstance(paths, list) or not paths:
        raise ValueError('unsupported_archive_request')
    if format == '7z' and not fs._seven_zip():
        raise ValueError('7zip_tool_unavailable')
    manifest = _Manifest(fs, _MAX_LIMITS)
    for raw in paths:
        source = fs._p(raw)
        if destination == source or not source.name:
            raise ValueError('archive_source_destination_overlap')
        metadata = source.stat()
        if stat.S_ISREG(metadata.st_mode):
            manifest.add(source.name, metadata.st_size,
                         lambda: _disk_digest(fs, source, metadata.st_size))
            continue
        if not stat.S_ISDIR(metadata.st_mode) or fs._within(destination, source):
            raise ValueError('unsupported_archive_source')
        for current, dirs, files in os.walk(source, followlinks=False, onerror=fs._raise_walk_error):
            current = fs._p(current)
            name = (PurePosixPath(source.name) / current.relative_to(source).as_posix()).as_posix()
            if format != 'zip' or (not dirs and not files):
                manifest.add(name, 0)
            for child in dirs:
                # The provider skips blocked children. Such a partial source cannot be certified.
                fs._p(current / child)
            for child in files:
                path = fs._p(current / child)
                metadata = path.stat()
                if not stat.S_ISREG(metadata.st_mode):
                    raise ValueError('unsupported_archive_source_item')
                member = PurePosixPath(source.name, path.relative_to(source).as_posix()).as_posix()
                manifest.add(member, metadata.st_size,
                             lambda: _disk_digest(fs, path, metadata.st_size))
    manifest.required_directories()
    return manifest


def _zip_members(reader, manifest):
    with zipfile.ZipFile(reader) as archive:
        for entry in archive.infolist():
            mode = stat.S_IFMT(entry.external_attr >> 16)
            if mode not in (0, stat.S_IFDIR, stat.S_IFREG) or entry.orig_filename != entry.filename:
                raise ValueError('unsupported_zip_member')
            if entry.is_dir():
                if entry.file_size or mode == stat.S_IFREG:
                    raise ValueError('inconsistent_zip_directory')
                # Read even zero-length directory entries to verify their local headers.
                with archive.open(entry) as stream:
                    _stream_digest(stream, 0)
                manifest.add(entry.filename, 0)
            else:
                if mode == stat.S_IFDIR:
                    raise ValueError('inconsistent_zip_file')

                def content():
                    with archive.open(entry) as stream:
                        return _stream_digest(stream, entry.file_size)

                manifest.add(entry.filename, entry.file_size, content)


def _tar_members(reader, manifest):
    with tarfile.open(fileobj=reader, mode='r:') as archive:
        for entry in archive:
            if entry.isdir() and entry.size == 0:
                manifest.add(entry.name, 0)
            elif entry.isfile() and entry.sparse is None:
                def content():
                    with archive.extractfile(entry) as stream:
                        return _stream_digest(stream, entry.size)

                manifest.add(entry.name, entry.size, content)
            else:
                raise ValueError('unsupported_tar_member')
        # tarfile can accept EOF after the last member, or stop at the first zero header.
        # Verify the full end marker and consume it through EOF (including the gzip trailer).
        reader.seek(archive.offset)
        padding = reader.read(_MAX_TAR_PADDING + 1)
        if (not 2 * tarfile.BLOCKSIZE <= len(padding) <= _MAX_TAR_PADDING
                or len(padding) % tarfile.BLOCKSIZE or padding.strip(b'\x00')):
            raise ValueError('incomplete_or_noncanonical_tar_ending')


def _archive_manifest(fs, path, limits):
    manifest = _Manifest(fs, limits)
    with path.open('rb') as stream:
        snapshot = os.fstat(stream.fileno())
        if not stat.S_ISREG(snapshot.st_mode) or not 0 < snapshot.st_size <= _MAX_ARCHIVE_SIZE:
            raise ValueError('unsupported_archive_file')
        reader = _BoundedArchiveReader(stream, snapshot.st_size, known_size=True)
        if reader.read(len(sevenzip.MAGIC)) == sevenzip.MAGIC:
            format = '7z'
            tool = fs._seven_zip()
            deadline = time.monotonic() + sevenzip.TIME_BUDGET
            for raw, name, is_dir, size in sevenzip.members(tool, path, limits, deadline=deadline):
                manifest.add(name, size, None if is_dir else lambda: sevenzip.read_member(
                    tool, path, raw, size, deadline=deadline))
        elif zipfile.is_zipfile(reader):
            format = 'zip'
            reader.seek(0)
            _zip_members(reader, manifest)
        else:
            reader.seek(0)
            compressed = reader.read(2) == b'\x1f\x8b'
            reader.seek(0)
            format = 'tar.gz' if compressed else 'tar'
            opened = gzip.GzipFile(fileobj=reader) if compressed else nullcontext(reader)
            with opened as data:
                uncompressed = _BoundedArchiveReader(data, limits[1] + 256 * 1024**2, known_size=False)
                _tar_members(uncompressed, manifest)
        stream.seek(0)
        archive_sha256 = _stream_digest(stream, snapshot.st_size)
        fs._confirm_file_version(path, stream, snapshot)
    manifest.required_directories()
    return format, manifest, archive_sha256, snapshot.st_size


def _extract_limits(args):
    return tuple(
        max(1, min(int(args.get(key, default)), cap))
        for key, default, cap in zip(_LIMIT_KEYS, _DEFAULT_LIMITS, _MAX_LIMITS)
    )


def _request_bindings(fs, action, args):
    request = {
        'method': 'local_exact_effect_v1',
        'action': action,
        'request_destination': args['destination'],
        'destination': str(fs._p(args['destination'], True)),
    }
    if action == 'local.fs.archive':
        return {**request, 'format': args.get('format', 'zip'),
                'request_paths_sha256': _json_sha256(args['paths'])}
    return {**request, 'request_archive': args['archive'], 'archive_path': str(fs._p(args['archive'])),
            **dict(zip(_LIMIT_KEYS, _extract_limits(args)))}


def _destination_shape(fs, destination):
    try:
        if not stat.S_ISDIR(destination.stat().st_mode):
            raise ValueError('unsupported_extract_destination')
    except FileNotFoundError:
        return {}
    shape = {}
    for current, dirs, files in os.walk(destination, followlinks=False, onerror=fs._raise_walk_error):
        for name in dirs + files:
            if len(shape) >= _MAX_LIMITS[0]:
                raise ValueError('extract_destination_manifest_limit')
            path = fs._p(os.path.join(current, name))
            relative = os.path.normcase(path.relative_to(destination).as_posix())
            if relative in shape:
                raise ValueError('ambiguous_extract_destination_path')
            mode = path.stat().st_mode
            if stat.S_ISDIR(mode):
                shape[relative] = 'dir'
            elif stat.S_ISREG(mode):
                shape[relative] = 'file'
            else:
                raise ValueError('unsupported_extract_destination_item')
    return shape

def prepare(fs, action, args):
    """Snapshot the expected effect without modifying the inputs or destination."""
    if action not in SUPPORTED:
        return None
    try:
        request = _request_bindings(fs, action, args)
        if action == 'local.fs.archive':
            manifest = _source_manifest(fs, args, fs._p(request['destination'], True))
            detail = {}
        else:
            format, manifest, archive_sha256, size = _archive_manifest(
                fs, fs._p(request['archive_path']), _extract_limits(args),
            )
            shape = _destination_shape(fs, fs._p(request['destination'], True))
            shape.update((os.path.normcase(name), 'dir') for name in manifest.required_directories())
            shape.update((os.path.normcase(name), row[0]) for name, row in manifest.rows.items())
            detail = {'format': format, 'archive_sha256': archive_sha256,
                      'archive_size': size, 'expected_shape': shape}
        return request, manifest, detail
    except _UNVERIFIABLE:
        pass
    return None


def _verify_extract(fs, result, destination, manifest, expected_shape):
    if (result.get('root') != str(destination) or not isinstance(result.get('truncated'), bool)
            or not isinstance(result.get('entries'), list) or not destination.is_dir()):
        raise ValueError('incomplete_extract_result')
    directories = manifest.required_directories()
    for name in directories:
        path = fs._p(destination / name)
        if not fs._within(path, destination) or not path.is_dir():
            raise ValueError('missing_extract_directory')
    observed = _Manifest(fs, (manifest.max_entries, manifest.max_total_bytes, manifest.max_file_bytes))
    for name, row in manifest.rows.items():
        path = fs._p(destination / name)
        if not fs._within(path, destination):
            raise ValueError('unexpected_extract_destination')
        if row == _DIR:
            observed.add(name, 0)
        else:
            observed.add(name, row[1], lambda: _disk_digest(fs, path, row[1]))
    if _destination_shape(fs, destination) != expected_shape:
        raise ValueError('unexpected_extract_destination_members')
    return observed.digest()


def verify(fs, action, args, result, prepared):
    """Return a compact proof only when a fresh read matches the prepared manifest."""
    if action not in SUPPORTED or not prepared or not isinstance(result, dict) or result.get('ok') is False:
        return None
    request, manifest, detail = prepared
    try:
        if _request_bindings(fs, action, args) != request:
            return None
        destination = fs._p(request['destination'], True)
        expected = manifest.digest()
        if action == 'local.fs.archive':
            if result.get('path') != str(destination) or result.get('kind') != 'file':
                return None
            format, current, archive_sha256, size = _archive_manifest(fs, destination, _MAX_LIMITS)
            if (format != ('tar.gz' if request['format'] == 'tgz' else request['format'])
                    or result.get('sha256') != archive_sha256 or result.get('size') != size):
                return None
            observed = current.digest()
        else:
            format = detail['format']
            archive_sha256 = detail['archive_sha256']
            observed = _verify_extract(fs, result, destination, manifest, detail['expected_shape'])
            if _disk_digest(fs, fs._p(request['archive_path']), detail['archive_size']) != archive_sha256:
                return None
        if observed != expected:
            return None
        return {**request, 'format': request.get('format', format), 'archive_sha256': archive_sha256,
                'expected_sha256': expected, 'observed_sha256': observed, 'entry_count': len(manifest.rows)}
    except _UNVERIFIABLE:
        return None
