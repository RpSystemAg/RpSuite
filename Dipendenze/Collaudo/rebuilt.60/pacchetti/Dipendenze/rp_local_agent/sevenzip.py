"""Bounded 7-Zip CLI reads. Never let archive names select a filesystem output."""
from __future__ import annotations

import hashlib
import os
import re
import subprocess
import threading
import time

MAGIC = b'7z\xbc\xaf\x27\x1c'
MAX_LIST_BYTES = 64 * 1024**2
CHUNK = 1024**2
MAX_ENTRIES = 200_000
TIME_BUDGET = 3600


def is_7z(path):
    with path.open('rb') as stream:
        return stream.read(len(MAGIC)) == MAGIC


def member_name(raw):
    name = raw.replace('\\', '/')
    if not name or name.startswith(('/', '@')) or any(ord(c) < 32 or ord(c) == 127 for c in name):
        raise ValueError('unsafe_7z_member_name')
    for part in name.split('/'):
        if (not part or part in ('.', '..') or part.endswith((' ', '.'))
                or any(c in part for c in ':*?"<>|')
                or re.fullmatch(r'(?i)(CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³])(?:\..*)?', part)):
            raise ValueError('unsafe_7z_member_name')
    return name


def _bounded_output(tool, arguments, limit, consume, deadline):
    remaining = deadline - time.monotonic()
    if remaining <= 0:
        raise TimeoutError('7zip_time_budget_exceeded')
    # Separate the locally configured executable from archive/member arguments.
    # No shell is invoked; both call sites supply fixed switches and --.
    with subprocess.Popen([tool, *arguments], executable=tool, shell=False,
                          stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                          stderr=subprocess.DEVNULL,
                          creationflags=subprocess.CREATE_NO_WINDOW if os.name == 'nt' else 0) as proc:
        expired = threading.Event()

        def stop():
            expired.set()
            if proc.poll() is None:
                proc.kill()

        timer = threading.Timer(remaining, stop)
        timer.daemon = True
        timer.start()
        count = 0
        try:
            while True:
                data = proc.stdout.read(min(CHUNK, limit - count + 1))
                if not data:
                    break
                count += len(data)
                if count > limit:
                    raise ValueError('7zip_output_budget_exceeded')
                consume(data)
            if proc.wait() != 0 or expired.is_set():
                raise RuntimeError('7zip_failed_or_timed_out')
            return count
        finally:
            timer.cancel()
            if proc.poll() is None:
                proc.kill()
                proc.wait()


def listing(tool, archive, *, deadline=None, selected=None):
    if not tool:
        raise RuntimeError('7zip_tool_unavailable')
    data = bytearray()
    arguments = ['l', '-slt', '-ba', '-sccUTF-8', '-spd', '-ssc', '--', str(archive)]
    if selected is not None:
        member_name(selected)
        arguments.append(selected)
    _bounded_output(tool, arguments, MAX_LIST_BYTES, data.extend, deadline or time.monotonic() + 120)
    raw = data.decode('utf-8', errors='strict').replace('\r\n', '\n').strip('\n')
    if not raw:
        return []
    rows = []
    for block in raw.split('\n\n'):
        item = {}
        for line in block.split('\n'):
            if ' = ' not in line:
                raise ValueError('invalid_7zip_listing')
            k, v = line.split(' = ', 1)
            key = k.lower().replace(' ', '_')
            if not k or key in item or (not item and key != 'path'):
                raise ValueError('invalid_7zip_listing')
            item[key] = v
        if not item.get('path') or 'size' not in item:
            raise ValueError('invalid_7zip_listing')
        rows.append(item)
        if len(rows) > MAX_ENTRIES:
            raise ValueError('archive_entry_budget_exceeded')
    return rows


def members(tool, archive, limits, *, deadline=None, rows=None):
    if not is_7z(archive):
        raise ValueError('not_7z_archive')
    max_entries, max_total, max_file = limits
    rows = listing(tool, archive, deadline=deadline) if rows is None else rows
    if len(rows) > max_entries:
        raise ValueError('archive_entry_budget_exceeded')
    names = {}
    total = 0
    result = []
    for row in rows:
        raw = row['path']
        name = member_name(raw)
        key = name.casefold()
        if key in names:
            raise ValueError('duplicate_7z_member')
        # 7z Unix-mode attributes contain a separate POSIX mode field.
        attrs = row.get('attributes', '')
        modes = re.findall(r'(?:^|\s)([bcdlps-][rwxstST-]{9})(?:\s|$)', attrs)
        if (row.get('encrypted', '-') != '-' or row.get('symbolic_link') or row.get('hard_links')
                or row.get('hard_link') or row.get('alternate_stream') or row.get('anti') == '+'
                or row.get('reparse_point') or 'L' in attrs.split(' ', 1)[0]
                or any(m[0] not in ('d', '-') for m in modes)):
            raise ValueError('unsupported_7z_member')
        is_dir = row.get('folder') == '+' or attrs.startswith('D') or any(m[0] == 'd' for m in modes)
        size_text = row['size']
        if not re.fullmatch(r'[0-9]{1,20}', size_text):
            raise ValueError('invalid_7z_member_size')
        size = int(size_text)
        if is_dir and size:
            raise ValueError('invalid_7z_directory_size')
        if size > max_file or total + size > max_total:
            raise ValueError('archive_byte_budget_exceeded')
        total += size
        names[key] = (name, is_dir)
        result.append((raw, name, is_dir, size))
    for _, name, _, _ in result:
        parts = name.split('/')
        for i in range(1, len(parts)):
            parent = '/'.join(parts[:i])
            prior = names.get(parent.casefold())
            if prior is not None and prior != (parent, True):
                raise ValueError('ambiguous_7z_parent')
            names[parent.casefold()] = (parent, True)
    return result


def read_member(tool, archive, raw, size, *, target=None, deadline):
    member_name(raw)
    # 7-Zip returns success and zero bytes for unmatched names. Require exact
    # selection for empty members, where the output length alone cannot prove it.
    if size == 0:
        selected = listing(tool, archive, deadline=deadline, selected=raw)
        if len(selected) != 1 or selected[0]['path'] != raw or selected[0]['size'] != '0':
            raise ValueError('7zip_empty_member_not_found')
    digest = hashlib.sha256()

    def consume(data):
        digest.update(data)
        if target is not None:
            target.write(data)

    count = _bounded_output(tool, ['x', '-so', '-spd', '-ssc', '-y', '--', str(archive), raw],
                            size, consume, deadline)
    if count != size:
        raise ValueError('7zip_member_size_mismatch')
    return digest.hexdigest()
