param([Parameter(Mandatory=$true)][string]$InstallDir)
$ErrorActionPreference = 'Stop'
try {
    Write-Output ('RpSuite preflight PowerShell 64-bit: ' + [Environment]::Is64BitProcess)
    $root = [IO.Path]::GetFullPath($InstallDir).TrimEnd('\')
    $runtime = Join-Path $root 'runtime\windows-x64-3.15.2'
    $launcher = Join-Path $root 'RpSuite-Local.exe'
    $native = Join-Path $root 'native-host\RpSuite-NativeHost.exe'
    $python = @((Join-Path $runtime 'python.exe'), (Join-Path $runtime 'pythonw.exe'))
    $ownedPaths = @($launcher, $native) + $python
    function Get-Owned {
        @(Get-CimInstance Win32_Process | Where-Object {
            $_.ExecutablePath -and $ownedPaths -contains $_.ExecutablePath
        })
    }
    function Is-Agent($p) {
        ($python -contains $p.ExecutablePath) -and
          ([string]$p.CommandLine -match 'rp_local_agent\.main')
    }
    function Wait-Owned([int]$seconds) {
        $deadline = [DateTime]::UtcNow.AddSeconds($seconds)
        do {
            $remaining = @(Get-Owned)
            if (!$remaining.Count) { return }
            Start-Sleep -Milliseconds 250
        } while ([DateTime]::UtcNow -lt $deadline)
    }
    $owned = @(Get-Owned)
    if (!$owned.Count) { exit 0 }
    # Never stop an unrelated installation or a different Python runtime.
    $manifestPath = Join-Path $root 'FILE-INTEGRITY.json'
    if (!(Test-Path -LiteralPath $manifestPath -PathType Leaf) -or
        !(Test-Path -LiteralPath (Join-Path $root 'rp_local_agent\main.py') -PathType Leaf)) {
        throw 'Cannot establish RpSuite installation ownership.'
    }
    $manifest = Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json
    if ([string]$manifest.version -notmatch '^3\.1\.0\.83(?:-rebuilt\.\d+)?$') {
        throw 'Unrecognized RpSuite installation manifest.'
    }
    if (@($owned | Where-Object { ($python -contains $_.ExecutablePath) -and !(Is-Agent $_) }).Count) {
        throw 'Another workload is using the embedded Python runtime. Close it before updating.'
    }
    # Close the GUI first: otherwise its health loop could relaunch the service.
    foreach ($entry in @($owned | Where-Object ExecutablePath -eq $launcher)) {
        $p = Get-Process -Id $entry.ProcessId -ErrorAction SilentlyContinue
        if ($p -and $p.Path -eq $launcher) {
            [void]$p.CloseMainWindow()
        }
    }
    $deadline = [DateTime]::UtcNow.AddSeconds(8)
    while (@(Get-Owned | Where-Object ExecutablePath -eq $launcher).Count -and [DateTime]::UtcNow -lt $deadline) {
        Start-Sleep -Milliseconds 250
    }
    if (@(Get-Owned | Where-Object ExecutablePath -eq $launcher).Count) {
        throw 'RpSuite launcher did not close. Update stopped before replacing files.'
    }
    $agents = @(Get-Owned | Where-Object { Is-Agent $_ })
    if ($agents.Count) {
        # The installed and portable launchers share state. Only signal when
        # the known installed agent actually owns the Local listening socket.
        $listener = @(Get-NetTCPConnection -LocalPort 19487 -State Listen -ErrorAction SilentlyContinue |
            Where-Object LocalAddress -eq '127.0.0.1')
        if ($agents.Count -ne 1 -or $listener.Count -ne 1 -or
            $listener[0].OwningProcess -ne $agents[0].ProcessId) {
            throw 'Cannot safely identify the installed Local listener.'
        }
        $state = Join-Path $env:LOCALAPPDATA 'RpSuite\M11-Isolated\state'
        if (!(Test-Path -LiteralPath $state -PathType Container)) {
            throw 'Local state directory not found.'
        }
        $marker = Join-Path $state 'controller-stop.request'
        if (!(Test-Path -LiteralPath $marker)) {
            New-Item -ItemType File -Path $marker -ErrorAction Stop | Out-Null
        }
        $deadline = [DateTime]::UtcNow.AddSeconds(25)
        while (@(Get-Owned | Where-Object { Is-Agent $_ }).Count -and [DateTime]::UtcNow -lt $deadline) {
            Start-Sleep -Milliseconds 250
        }
        if (@(Get-Owned | Where-Object { Is-Agent $_ }).Count) {
            throw 'Local did not finish its cooperative shutdown. No files replaced.'
        }
    }
    # Only the native host in this exact installation may be stopped; the
    # browser itself and any portable native host remain untouched.
    foreach ($entry in @(Get-Owned | Where-Object ExecutablePath -eq $native)) {
        $p = Get-Process -Id $entry.ProcessId -ErrorAction SilentlyContinue
        if ($p -and $p.Path -eq $native) {
            Stop-Process -Id $p.Id -ErrorAction Stop
        }
    }
    Wait-Owned 10
    if (@(Get-Owned).Count) { throw 'Installed RpSuite processes are still active.' }
    $dll = Join-Path $runtime 'libffi-8.dll'
    if (Test-Path -LiteralPath $dll -PathType Leaf) {
        $handle = [IO.File]::Open($dll, [IO.FileMode]::Open, [IO.FileAccess]::ReadWrite, [IO.FileShare]::None)
        $handle.Dispose()
    }
    Write-Output 'RpSuite update preflight: installed processes stopped, DLL writable.'
    exit 0
} catch {
    Write-Error $_.Exception.Message -ErrorAction Continue
    exit 1
}
