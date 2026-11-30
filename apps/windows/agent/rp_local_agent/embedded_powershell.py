"""Locate the RpSuite launcher that hosts the Windows PowerShell runspace."""
from pathlib import Path


def executable() -> str:
    runtime_root = Path(__file__).resolve().parent.parent
    installation = runtime_root.parent if runtime_root.name.casefold() == "dipendenze" else runtime_root
    host = installation / "RpSuite-Local.exe"
    if not host.is_file():
        raise RuntimeError("rpsuite_embedded_powershell_host_missing")
    return str(host)
