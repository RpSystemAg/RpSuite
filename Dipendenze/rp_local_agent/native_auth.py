from __future__ import annotations
import os,secrets
from pathlib import Path
from .util import atomic_write

def ensure_native_host_secret(state_dir:Path)->str:
    path=Path(state_dir)/'native-host-secret.txt'
    if path.exists():
        value=path.read_text(encoding='utf-8').strip()
        if len(value)>=48:return value
    value=secrets.token_urlsafe(48)
    atomic_write(path,(value+'\n').encode('utf-8'))
    try:os.chmod(path,0o600)
    except Exception:pass
    return value
