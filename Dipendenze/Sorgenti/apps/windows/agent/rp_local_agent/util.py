from __future__ import annotations
import base64, hashlib, json, os, secrets, time
from functools import lru_cache
from importlib.metadata import PackageNotFoundError, version
from pathlib import Path
from typing import Any


@lru_cache(maxsize=1)
def playwright_version() -> str | None:
    try:
        return version("playwright")
    except PackageNotFoundError:
        return None

def utc_ts() -> int:
    return int(time.time())

def json_dumps(value: Any) -> str:
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":"))

def canonical_hash(*parts: Any) -> str:
    h = hashlib.sha256()
    for part in parts:
        if not isinstance(part, str):
            part = json_dumps(part)
        b = part.encode("utf-8", "surrogatepass")
        h.update(len(b).to_bytes(8, "big")); h.update(b)
    return h.hexdigest()

def sha256_file(path: os.PathLike[str] | str, chunk: int = 1024 * 1024) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as f:
        while True:
            b = f.read(chunk)
            if not b: break
            h.update(b)
    return h.hexdigest()

def token(nbytes: int = 32) -> str:
    return secrets.token_urlsafe(nbytes)

def pairing_code() -> str:
    raw = base64.b32encode(secrets.token_bytes(5)).decode().rstrip("=")
    return f"{raw[:4]}-{raw[4:8]}"

def atomic_write(path: Path, data: bytes) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_name(path.name + f".tmp-{os.getpid()}-{secrets.token_hex(4)}")
    created = False
    try:
        with open(tmp, "xb") as f:
            created = True
            f.write(data); f.flush(); os.fsync(f.fileno())
        os.replace(tmp, path)
    finally:
        if created:
            try:
                tmp.unlink(missing_ok=True)
            except OSError:
                # Do not obscure the original write/replace error.
                pass
