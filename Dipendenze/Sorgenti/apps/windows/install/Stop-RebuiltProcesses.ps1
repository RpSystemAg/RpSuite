param(
    [Parameter(Mandatory=$true)][string]$InstallDir,
    [switch]$LegacyUpgrade,
    [switch]$LegacyRepair,
    [switch]$ValidateOnly
)
$ErrorActionPreference = 'Stop'
try {
    Write-Output ('RpSuite preflight PowerShell 64-bit: ' + [Environment]::Is64BitProcess)
    $root = [IO.Path]::GetFullPath($InstallDir).TrimEnd('\')
    $runtime = Join-Path $root 'runtime\windows-x64-3.15.2'
    $launcher = Join-Path $root 'RpSuite-Local.exe'
    $natives = @(Join-Path $root 'native-host\RpSuite-NativeHost.exe')
    $python = @((Join-Path $runtime 'python.exe'), (Join-Path $runtime 'pythonw.exe'))
    if ($LegacyUpgrade) {
        $machineInstall = Join-Path $env:ProgramW6432 'RpSuite'
        if ($root -ne $machineInstall -or ((Get-Item -LiteralPath $root -Force).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
            throw 'The legacy update requires the existing RpSuite Program Files directory.'
        }
        $natives += (Join-Path $root 'native-host\rpsuite-browser-native-host-r76.exe')
    }
    $ownedPaths = @($launcher) + $natives + $python
    function Get-RpSuiteSha256([string]$path) {
        $stream = [IO.File]::OpenRead($path)
        try {
            $hasher = [Security.Cryptography.SHA256]::Create()
            try { [BitConverter]::ToString($hasher.ComputeHash($stream)).Replace('-', '') }
            finally { $hasher.Dispose() }
        } finally {
            $stream.Dispose()
        }
    }
    if ($LegacyRepair) {
        if (!$LegacyUpgrade) { throw 'Repair applies only to the Program Files installation.' }
        # A damaged installation can lack its uninstaller and manifest. Identify
        # it using the matched launcher and native host from a verified build.
        $identities = @{
            '603377120a7e95ea8a7ef9997cb66251d8a5094c97d3954f56569daff0ae93f9' = @{
                Name = 'rpsuite-browser-native-host-r76.exe'
                Sha256 = '596fdaf59c3d20aa690bf390bcbb9b0665575051e5624fa645620f92163b7bd2'
            }
            'b72a6cf8bb55ec0571f0d737c00b851ba6462c41812df76aa5d3e45257045743' = @{
                Name = 'RpSuite-NativeHost.exe'
                Sha256 = '7f446ffc6eeaa0a620b67406175be7b8f0b3e532c21414ae626794367a3927a9'
            }
            'f0f1de52e84c807fc0a13039bcc51ba660b3c0e0572b253641df06cc07066d3b' = @{
                Name = 'RpSuite-NativeHost.exe'
                Sha256 = '7f446ffc6eeaa0a620b67406175be7b8f0b3e532c21414ae626794367a3927a9'
            }
        }
        $directories = [Collections.Generic.Stack[string]]::new()
        $directories.Push($root)
        while ($directories.Count) {
            foreach ($entry in Get-ChildItem -LiteralPath $directories.Pop() -Force) {
                if ($entry.Attributes -band [IO.FileAttributes]::ReparsePoint) {
                    throw 'RpSuite repair found a reparse point inside the installation.'
                }
                if ($entry.PSIsContainer) { $directories.Push($entry.FullName) }
            }
        }
        $identity = $identities[(Get-RpSuiteSha256 $launcher)]
        if (!$identity -or
            (Get-RpSuiteSha256 (Join-Path $root ('native-host\' + $identity.Name))) -ne $identity.Sha256 -or
            (Get-RpSuiteSha256 $python[1]) -ne 'eec71feb5d41f43b707a1736e8c3a510bd667bc5e1062de924cc24a7713eace0') {
            throw 'The remaining RpSuite binaries do not match a verified installation.'
        }
        $hostManifest = Join-Path $root 'native-host\com.rpsuite.browser_bridge.json'
        $registered = $false
        foreach ($view in @([Microsoft.Win32.RegistryView]::Registry32, [Microsoft.Win32.RegistryView]::Registry64)) {
            $hive = [Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::CurrentUser, $view)
            try {
                foreach ($browser in @('Google\Chrome', 'Microsoft\Edge')) {
                    $key = $hive.OpenSubKey("Software\$browser\NativeMessagingHosts\com.rpsuite.browser_bridge")
                    if ($key) {
                        try { $registered = $registered -or ($key.GetValue('') -eq $hostManifest) }
                        finally { $key.Dispose() }
                    }
                }
            } finally { $hive.Dispose() }
        }
        if (!$registered) { throw 'RpSuite repair could not verify the Native Messaging registration.' }
        Write-Output 'RpSuite repair: protected path, known binaries and browser registration verified.'
    }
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
    if (!$owned.Count -and !$LegacyUpgrade) { exit 0 }
    # Never stop an unrelated installation or a different Python runtime.
    $manifestPath = Join-Path $root 'FILE-INTEGRITY.json'
    if (!$LegacyRepair) {
        if (!(Test-Path -LiteralPath $manifestPath -PathType Leaf) -or
            !(Test-Path -LiteralPath (Join-Path $root 'rp_local_agent\main.py') -PathType Leaf)) {
            throw 'Cannot establish RpSuite installation ownership.'
        }
        $manifest = Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json
        $version = [string]$manifest.version
        if ($LegacyUpgrade -and !$version -and $manifest.component -eq 'local') {
            $buildName = 'BUILD-INFO.json'
            $buildPath = Join-Path $root $buildName
            $buildRecord = $manifest.files.PSObject.Properties[$buildName].Value
            if (!$buildRecord -or (Get-RpSuiteSha256 $buildPath) -ne $buildRecord.sha256) {
                throw 'Legacy build metadata does not match the installation manifest.'
            }
            $version = [string](Get-Content -LiteralPath $buildPath -Raw | ConvertFrom-Json).installer_version
        }
        if ($version -notmatch '^3\.1\.0\.83(?:-rebuilt\.\d+)?$') {
            throw 'Unrecognized RpSuite installation manifest.'
        }
        if ($LegacyUpgrade) {
            foreach ($name in @('RpSuite-Local.exe', 'rp_local_agent/main.py')) {
                $record = $manifest.files.PSObject.Properties[$name].Value
                $path = Join-Path $root $name
                if (!$record -or (Get-RpSuiteSha256 $path) -ne $record.sha256) {
                    throw "Legacy installation file does not match its manifest: $name"
                }
            }
        }
    }
    if (@($owned | Where-Object { ($python -contains $_.ExecutablePath) -and !(Is-Agent $_) }).Count) {
        throw 'Another workload is using the embedded Python runtime. Close it before updating.'
    }
    if ($ValidateOnly) { exit 0 }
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
    foreach ($entry in @(Get-Owned | Where-Object { $natives -contains $_.ExecutablePath })) {
        $p = Get-Process -Id $entry.ProcessId -ErrorAction SilentlyContinue
        if ($p -and $p.Path -eq $entry.ExecutablePath) {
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
    [Console]::Error.WriteLine($_.Exception.Message)
    exit 1
}
