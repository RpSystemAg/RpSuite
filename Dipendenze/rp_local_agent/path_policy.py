from __future__ import annotations
import os, stat
from dataclasses import dataclass, field
from pathlib import Path

class PathPolicyError(PermissionError): pass

FILE_ATTRIBUTE_REPARSE_POINT = 0x400

def _is_reparse(st) -> bool:
    attrs = getattr(st, 'st_file_attributes', 0)
    return bool(attrs & FILE_ATTRIBUTE_REPARSE_POINT)

def _lexical_abs(path: Path) -> Path:
    return Path(os.path.abspath(os.path.normpath(os.fspath(path))))

@dataclass(frozen=True)
class RootPolicy:
    roots: tuple[Path, ...]
    full_access: bool = False
    follow_symlinks: bool = False
    _canonical_roots: tuple[Path, ...] = field(init=False, repr=False, compare=False)

    def __post_init__(self):
        roots = tuple(_lexical_abs(Path(root)) for root in self.roots)
        object.__setattr__(self, 'roots', roots)
        # Pin the canonical namespace at policy creation, not after an
        # operation's reparse check; a later root redirect must not expand it.
        object.__setattr__(self, '_canonical_roots',
                           tuple(Path(os.path.realpath(root)) for root in roots))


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

    def _within_root(self, p: Path) -> bool:
        return self.full_access or any(self._contains(root, p) for root in self.roots)

    def _within_canonical_root(self, lexical: Path, real: Path) -> bool:
        # Called only after checking every existing component for reparse
        # points. Match the same lexical root, then compare in the same
        # canonical namespace (Windows 8.3 aliases versus long paths).
        # Never grant a new lexical root or follow a reparse point here.
        return self.full_access or any(
            self._contains(root, lexical)
            and self._contains(canonical, real)
            for root, canonical in zip(self.roots, self._canonical_roots)
        )

    def resolve(self, raw: str | os.PathLike[str], *, for_write=False) -> Path:
        p = _lexical_abs(Path(raw))
        if not self._within_root(p): raise PathPolicyError(f'path_outside_allowed_roots:{p}')
        if self.follow_symlinks:
            resolved = Path(os.path.realpath(p))
            if not self._within_root(resolved): raise PathPolicyError(f'symlink_escape:{p}->{resolved}')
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
            if not self._within_canonical_root(existing, real): raise PathPolicyError(f'canonical_escape:{existing}->{real}')
        return p
