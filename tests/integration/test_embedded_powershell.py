"""Check the real RpSuite executable and PowerShell runspace on Windows."""
import json
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory
from time import sleep, monotonic


def test_embedded_powershell(installation):
    executable = Path(installation) / "RpSuite-Local.exe"
    flags = dict(encoding="utf-8", capture_output=True, timeout=25, creationflags=subprocess.CREATE_NO_WINDOW)
    script = """@{
        engine = $PSVersionTable.PSVersion.ToString()
        process = [Diagnostics.Process]::GetCurrentProcess().ProcessName
        message = 'Caffè Ω'
    } | ConvertTo-Json -Compress"""
    with TemporaryDirectory() as folder:
        process = subprocess.Popen([executable, "--embedded-powershell"], cwd=folder, stdin=subprocess.PIPE,
                                   stdout=subprocess.PIPE, stderr=subprocess.PIPE, encoding="utf-8",
                                   creationflags=subprocess.CREATE_NO_WINDOW)
        out, errors = process.communicate(script, timeout=25)
        assert process.returncode == 0, errors
        result = json.loads(out)
        assert result["process"].casefold() == "rpsuite-local" and result["message"] == "Caffè Ω", result
        command = "[IO.File]::WriteAllText((Join-Path $PWD 'test.txt'), 'test Ω'); Get-Content -Raw -Encoding UTF8 -LiteralPath test.txt"
        one_shot = subprocess.run([executable, "--embedded-powershell-command", command], cwd=folder, **flags)
        assert one_shot.returncode == 0 and one_shot.stdout.strip() == "test Ω", one_shot
        session = subprocess.run([executable, "--embedded-powershell-session"], cwd=folder,
                                 input="$sample = 41\nfunction Compute {\n  $sample + 1\n}\nCompute\nexit\n", **flags)
        assert session.returncode == 0 and session.stdout.strip() == "42", session
        failure = subprocess.run([executable, "--embedded-powershell"], input="throw 'fixture failure'", **flags)
        assert failure.returncode and "fixture failure" in failure.stderr
        uia = subprocess.run([executable, "--embedded-powershell"], **flags, input=(
            "Add-Type -AssemblyName UIAutomationClient; "
            "[System.Windows.Automation.AutomationElement].FullName"))
        assert uia.returncode == 0 and "System.Windows.Automation.AutomationElement" in uia.stdout, uia
    print(f"PowerShell {result['engine']} hosted inside RpSuite-Local.exe. UTF-8, files, session, errors and UIA passed.")


def test_agent_shell(installation):
    dependencies = Path(installation) / "Dipendenze"
    sys.path.insert(0, str(dependencies if dependencies.is_dir() else installation))
    from rp_local_agent.db import Database
    from rp_local_agent.desktop_provider import DesktopProvider
    from rp_local_agent.dispatcher import Dispatcher
    from rp_local_agent.process_provider import ProcessProvider

    with TemporaryDirectory() as folder:
        root = Path(folder)
        db = Database(root / "state.sqlite3")
        desktop = DesktopProvider(root / "desktop")
        dispatcher = Dispatcher(None, ProcessProvider(db, root / "logs"), None, desktop)
        process_id = None
        try:
            assert desktop._ps_json("[Diagnostics.Process]::GetCurrentProcess().ProcessName") == "RpSuite-Local"
            result = dispatcher.execute('local.shell.exec', {'shell_name':'powershell',
                'command':'[Diagnostics.Process]::GetCurrentProcess().ProcessName', 'cwd':folder})
            assert result['ok'] and result['stdout'].strip() == "RpSuite-Local", result
            process = dispatcher.execute('local.process.start', {'shell_name':'powershell', 'cwd':folder})
            process_id = process['process_id']
            dispatcher.execute('local.process.write', {'process_id':process_id, 'data':"$sample = 41\n$sample + 1\nexit\n"})
            until = monotonic() + 20
            while dispatcher.proc.status(process_id)['status'] == 'running' and monotonic() < until:
                sleep(0.1)
            output = dispatcher.execute('local.process.read', {'process_id':process_id})
            assert output['text'].strip() == '42', output
        finally:
            try:
                if process_id and dispatcher.proc.status(process_id)['status'] == 'running':
                    dispatcher.proc.kill(process_id, force=True)
                dispatcher.proc.list()
            finally:
                db.close_all()
    print("Local dispatcher and desktop provider executed inside RpSuite-Local.exe.")


if __name__ == "__main__":
    installation = Path(sys.argv[1]).resolve()
    test_embedded_powershell(installation)
    if "--agent" in sys.argv:
        test_agent_shell(installation)
