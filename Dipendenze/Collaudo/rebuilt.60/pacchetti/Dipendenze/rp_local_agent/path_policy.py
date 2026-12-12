from __future__ import annotations
import os, stat, re
from dataclasses import dataclass, field
from pathlib import Path

class PathPolicyError(PermissionError): pass

FILE_ATTRIBUTE_REPARSE_POINT = 0x400

def _is_reparse(st) -> bool:
    attrs = getattr(st, 'st_file_attributes', 0)
    return bool(attrs & FILE_ATTRIBUTE_REPARSE_POINT)

def _validate_windows_path(path: Path) -> None:
    if os.name != 'nt':
        return
    # Win32 device paths, streams and ambiguous component aliases are not
    # ordinary filesystem names. Reject them before normalization or I/O.
    if path.drive.startswith(('\\\\?\\', '\\\\.\\')):
        raise PathPolicyError('windows_device_namespace_forbidden')
    for part in path.parts[1:] if path.anchor else path.parts:
        if part in ('.','..'):
            continue
        if (part.endswith((' ', '.')) or any(c in '<>:"|?*' or ord(c)<32 for c in part)
                or re.fullmatch(r'(?i)(CON|PRN|AUX|NUL|CONIN\$|CONOUT\$|COM[1-9\u00b9\u00b2\u00b3]|LPT[1-9\u00b9\u00b2\u00b3])(?:\..*)?',part)):
            raise PathPolicyError('windows_ambiguous_path_component')

def _lexical_abs(path: Path) -> Path:
    _validate_windows_path(path)
    normalized = Path(os.path.abspath(os.path.normpath(os.fspath(path))))
    _validate_windows_path(normalized)
    return normalized

def _local_volume_roots() -> tuple[Path, ...]:
    # The roots are selected from the local machine, never from a remote
    # request's drive or UNC authority. Explicit configured shares are allowed.
    if os.name == 'nt':
        return tuple(Path(drive) for drive in os.listdrives())
    return (Path('/'),)


def _confined_path(raw, roots: tuple[Path, ...]) -> Path:
    p = _lexical_abs(Path(raw))
    for root in roots:
        try:
            relative = p.relative_to(root)
        except ValueError:
            continue
        # Re-anchor to the trusted spelling of the configured root. Check the
        # normalized full name with a component delimiter, not a bare prefix.
        root_text = os.fspath(root)
        candidate = os.path.normpath(os.path.join(root_text, os.fspath(relative)))
        if candidate == root_text:
            return root
        prefix = root_text if root_text.endswith(os.sep) else root_text + os.sep
        if candidate.startswith(prefix):
            return Path(candidate)
    raise PathPolicyError(f'path_outside_allowed_roots:{p}')


@dataclass(frozen=True)
class RootPolicy:
    roots: tuple[Path, ...]
    full_access: bool = False
    follow_symlinks: bool = False
    _canonical_roots: tuple[Path, ...] = field(init=False, repr=False, compare=False)
    _access_roots: tuple[Path, ...] = field(init=False, repr=False, compare=False)

    def __post_init__(self):
        roots = tuple(_lexical_abs(Path(root)) for root in self.roots)
        object.__setattr__(self, 'roots', roots)
        access = tuple(dict.fromkeys((*roots, *(_local_volume_roots() if self.full_access else ()))))
        object.__setattr__(self, '_access_roots', access)
        # Pin the canonical namespace at policy creation, not after an
        # operation's reparse check; a later root redirect must not expand it.
        object.__setattr__(self, '_canonical_roots',
                           tuple(Path(os.path.realpath(root)) for root in access))


    @classmethod
    def from_paths(cls, roots=(), *, full_access=False, follow_symlinks=False):
        return cls(tuple(_lexical_abs(Path(x)) for x in roots), full_access, follow_symlinks)

    @staticmethod
    def _contains(root: Path, p: Path) -> bool:
        root_name = os.path.normcase(os.fspath(root))
        path_name = os.path.normcase(os.fspath(p))
        try:
            return os.path.commonpath([root_name, path_name]) == root_name
        except ValueError:
            return False

    def _within_canonical_root(self, lexical: Path, real: Path) -> bool:
        # Called only after checking every existing component for reparse
        # points. Match the same lexical root, then compare in the same
        # canonical namespace (Windows 8.3 aliases versus long paths).
        # Never grant a new lexical root or follow a reparse point here.
        return any(
            self._contains(root, lexical)
            and self._contains(canonical, real)
            for root, canonical in zip(self._access_roots, self._canonical_roots)
        )

    def _reject_multi_link_file(self, path: Path) -> None:
        # In a restricted namespace a hard link can refer to an object also
        # named outside the allowed roots; realpath cannot detect that alias.
        # Full access is an explicit local configuration, not a request option.
        if self.full_access:
            return
        try:
            st = path.stat()
        except FileNotFoundError:
            return
        if stat.S_ISREG(st.st_mode) and st.st_nlink > 1:
            raise PathPolicyError('multiply_linked_file_forbidden')

    def resolve(self, raw: str | os.PathLike[str], *, for_write=False) -> Path:
        p = _confined_path(raw,self._access_roots)
        if self.follow_symlinks:
            resolved = Path(os.path.realpath(p))
            try:
                # The canonical roots are pinned at configuration time;
                # a subsequent root redirect cannot expand the namespace.
                resolved = _confined_path(resolved,self._canonical_roots)
            except PathPolicyError as error:
                raise PathPolicyError(f'symlink_escape:{p}->{resolved}') from error
            self._reject_multi_link_file(resolved)
            return resolved
        # Fail closed on symlinks, junctions and other reparse points in every existing component.
        cur = Path(p.anchor)
        parts = p.parts[1:] if p.anchor else p.parts
        for part in parts:
            cur = cur / part
            try: st = os.lstat(cur)
            except FileNotFoundError: continue
            if stat.S_ISLNK(st.st_mode) or _is_reparse(st): raise PathPolicyError(f'symlink_or_reparse_forbidden:{cur}')
        # realpath check catches races/aliases that already exist at validation time.
        existing = p
        while not existing.exists() and existing != existing.parent: existing = existing.parent
        if existing.exists():
            real = Path(os.path.realpath(existing))
            # Compare the intended path in the pinned canonical namespace,
            # including the suffix that does not exist yet. An ancestor of
            # a not-yet-created configured root is not itself an allowed root.
            intended = real / p.relative_to(existing)
            if not self._within_canonical_root(p, intended): raise PathPolicyError(f'canonical_escape:{p}->{intended}')
        self._reject_multi_link_file(p)
        return p
