param(
    [Parameter(Mandatory=$true)][string]$InstallDir,
    [ValidateSet('Install','Uninstall')][string]$Mode = 'Install',
    [switch]$ValidateOnly,
    [switch]$PurgeLocalState
)
# The per-user installer must also recover an orphan left by older uninstallers.
# Never identify a process by its name alone, never stop a system/user Python or Chrome.
$ErrorActionPreference = 'Stop'
$root = [IO.Path]::GetFullPath($InstallDir).TrimEnd('\')
$defaultRoot = [IO.Path]::GetFullPath((Join-Path $env:LOCALAPPDATA 'Programs\RpSuite Local')).TrimEnd('\')
$state = Join-Path $env:LOCALAPPDATA 'RpSuite\M11-Isolated\state'
$ownSid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
$marker = Join-Path $state 'controller-stop.request'
$ownedMarker = $false
$registryBackup = @()
function In-Root([string]$path,[string]$base) {
    return $path -and $path.StartsWith($base + '\',[StringComparison]::OrdinalIgnoreCase)
}
function Assert-NoReparse([string]$path) {
    $current = $path
    while ($current) {
        if ((Test-Path -LiteralPath $current) -and ((Get-Item -LiteralPath $current -Force).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
            throw "RpSuite lifecycle: reparse point at $current"
        }
        $parent = Split-Path -Parent $current
        if (!$parent -or $parent -eq $current) { break }
        $current = $parent
    }
}
function Is-RecognizedRoot([string]$base) {
    $m = Join-Path $base 'FILE-INTEGRITY.json'
    if (!(Test-Path -LiteralPath $m -PathType Leaf)) { return $false }
    try {
        $j = Get-Content -LiteralPath $m -Raw | ConvertFrom-Json
        return ([string]$j.version -match '^3\.1\.0\.83(?:-rebuilt\.\d+)?$') -and
               $null -ne $j.files.PSObject.Properties['RpSuite-Local.exe'] -and
               $null -ne $j.files.PSObject.Properties['rp_local_agent/main.py']
    } catch { return $false }
}
function Get-OwnerSid($p) {
    try { return (Invoke-CimMethod -InputObject $p -MethodName GetOwnerSid -ErrorAction Stop).Sid }
    catch {
        if (!(Get-CimInstance Win32_Process -Filter ('ProcessId='+$p.ProcessId) -ErrorAction SilentlyContinue)) { return $null }
        throw "RpSuite lifecycle: cannot verify owner of PID $($p.ProcessId)"
    }
}
function Is-Agent($p) {
    return ($p.Name -in @('python.exe','pythonw.exe')) -and
           ([string]$p.CommandLine -match '(?i)\brp_local_agent\.main\b')
}
function Get-InstalledRole($p) {
    $path = [string]$p.ExecutablePath
    if (!(In-Root $path $root)) { return $null }
    $rel = $path.Substring($root.Length+1)
    if ($rel -ieq 'RpSuite-Local.exe') { return 'launcher' }
    if ($rel -match '^(?i:native-host\\(?:RpSuite-NativeHost|rpsuite-browser-native-host(?:-r\d+)?)\.exe)$') { return 'native' }
    if ($rel -match '^(?i:runtime\\windows-x64-[0-9.]+\\pythonw?\.exe)$') {
        if (Is-Agent $p) { return 'agent' }
        return 'runtime'
    }
    if ($rel -match '^(?i:runtime\\windows-x64-[0-9.]+\\Lib\\site-packages\\playwright\\driver\\node\.exe|runtime\\tools\\7zip\\7za\.exe)$') { return 'runtime' }
    return $null
}
function Get-PortableBase($p) {
    # A portable launcher uses the same Local singleton. Only stop a verified
    # RpSuite GUI (or its own agent); do not remove its distribution or browser host.
    $path = [string]$p.ExecutablePath
    $base = $null
    if ($p.Name -ieq 'RpSuite-Local.exe') {
        $base = Split-Path -Parent $path
    } elseif (Is-Agent $p) {
        if ($path -match '^(.*)\\Dipendenze\\runtime\\windows-x64-[0-9.]+\\pythonw?\.exe$') { $base = $Matches[1] }
    }
    if (!$base -or $base -ieq $root) { return $null }
    $launch = Join-Path $base 'RpSuite-Local.exe'
    $dep = Join-Path $base 'Dipendenze'
    if (!(Test-Path -LiteralPath $launch -PathType Leaf) -or
        !(Test-Path -LiteralPath (Join-Path $dep 'rp_local_agent\main.py') -PathType Leaf) -or
        !(Test-Path -LiteralPath (Join-Path $dep 'native-host\com.rpsuite.browser_bridge.json') -PathType Leaf)) { return $null }
    if ((Get-Item -LiteralPath $launch).VersionInfo.FileVersion -notmatch '^3\.1\.0\.83') { return $null }
    try {
        $h = Get-Content -LiteralPath (Join-Path $dep 'native-host\com.rpsuite.browser_bridge.json') -Raw | ConvertFrom-Json
        if ($h.name -ne 'com.rpsuite.browser_bridge' -or 'chrome-extension://ocpopmjnfhmpbijhghggejdohfakfkpg/' -notin @($h.allowed_origins)) { return $null }
        Assert-NoReparse $base
    } catch { return $null }
    return $base
}
function Get-Owned {
    $list = @()
    foreach ($p in @(Get-CimInstance Win32_Process -ErrorAction Stop)) {
        if (!$p.ExecutablePath) { continue }
        $role = Get-InstalledRole $p
        if ($role) {
            $sid=Get-OwnerSid $p
            if (!$sid) { continue }
            if ($sid -ne $ownSid) { throw "RpSuite lifecycle: installation PID $($p.ProcessId) belongs to another user" }
            $list += [pscustomobject]@{ Process=$p; Role=$role; Portable=$false }
            continue
        }
        if ($p.Name -ieq 'RpSuite-Local.exe' -or (Is-Agent $p)) {
            $portable = Get-PortableBase $p
            if ($portable -and (Get-OwnerSid $p) -eq $ownSid) {
                $list += [pscustomobject]@{ Process=$p; Role=$(if(Is-Agent $p){'agent'}else{'launcher'}); Portable=$true }
            }
        }
        # The legacy launcher can leave a PowerShell wrapper outside the app root.
        if ($p.Name -ieq 'powershell.exe' -and ([string]$p.CommandLine).IndexOf((Join-Path $root 'Start-RpSuite-M11.ps1'),[StringComparison]::OrdinalIgnoreCase) -ge 0 -and (Get-OwnerSid $p) -eq $ownSid) {
            $list += [pscustomobject]@{ Process=$p; Role='launcher'; Portable=$false }
        }
    }
    return $list
}
function Get-SameProcess($entry) {
    $p = $entry.Process
    $current = Get-CimInstance Win32_Process -Filter ('ProcessId='+$p.ProcessId) -ErrorAction SilentlyContinue
    if (!$current) { return $null }
    if ($current.CreationDate -ne $p.CreationDate -or $current.ExecutablePath -ine $p.ExecutablePath -or
        (Get-OwnerSid $current) -ne $ownSid) { return $null }
    return $current
}
function Stop-Exact($entry,[bool]$force) {
    $p = Get-SameProcess $entry
    if (!$p) { return }
    $handle = Get-Process -Id $p.ProcessId -ErrorAction SilentlyContinue
    if (!$handle) { return }
    try {
        if ($handle.Path -ine $p.ExecutablePath -or [Math]::Abs(($handle.StartTime - $p.CreationDate).TotalSeconds) -gt 1) { return }
        if ($force) {
            Write-Output ("RpSuite lifecycle: terminating verified {0} PID {1}" -f $entry.Role,$p.ProcessId)
            Stop-Process -InputObject $handle -Force -ErrorAction Stop
        } else {
            [void]$handle.CloseMainWindow()
        }
    } catch {
        if (!$handle.HasExited) { throw }
    } finally { $handle.Dispose() }
}
function Wait-Role([string]$role,[int]$seconds) {
    $deadline=[DateTime]::UtcNow.AddSeconds($seconds)
    do {
        $pending=@(Get-Owned | Where-Object Role -eq $role)
        if (!$pending.Count) { return }
        Start-Sleep -Milliseconds 250
    } while ([DateTime]::UtcNow -lt $deadline)
}
function Remove-OwnedRegistration {
    $manifest = Join-Path $root 'native-host\com.rpsuite.browser_bridge.json'
    foreach ($view in @([Microsoft.Win32.RegistryView]::Registry32,[Microsoft.Win32.RegistryView]::Registry64)) {
        $hive=[Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::CurrentUser,$view)
        try {
            foreach ($browser in @('Google\Chrome','Microsoft\Edge')) {
                $name="Software\$browser\NativeMessagingHosts\com.rpsuite.browser_bridge"
                $key=$hive.OpenSubKey($name,$true)
                if (!$key) { continue }
                $empty=$false
                try {
                    $value=[string]$key.GetValue('')
                    if ($value -ieq $manifest) {
                        $script:registryBackup+= [pscustomobject]@{ View=$view; Key=$name; Value=$value }
                        $key.DeleteValue('', $false)
                        $empty=($key.ValueCount -eq 0 -and $key.SubKeyCount -eq 0)
                        Write-Output "RpSuite lifecycle: removed owned Native Messaging value ($view $browser)"
                    }
                } finally { $key.Dispose() }
                if ($empty) { $hive.DeleteSubKey($name,$false) }
            }
        } finally { $hive.Dispose() }
    }
}
function Restore-OwnedRegistration {
    foreach ($entry in $script:registryBackup) {
        $hive=[Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::CurrentUser,$entry.View)
        try {
            $key=$hive.CreateSubKey($entry.Key)
            try {
                # Do not overwrite a registration that another process changed.
                if (![string]$key.GetValue('')) { $key.SetValue('',$entry.Value,[Microsoft.Win32.RegistryValueKind]::String) }
            } finally { $key.Dispose() }
        } finally { $hive.Dispose() }
    }
}
try {
    if (!$root -or $root -ieq [IO.Path]::GetPathRoot($root).TrimEnd('\')) { throw 'RpSuite lifecycle: invalid install directory' }
    Assert-NoReparse $root
    $owned=@(Get-Owned)
    $installed=@($owned | Where-Object { !$_.Portable })
    $knownRoot=Is-RecognizedRoot $root
    if ($installed.Count -and !$knownRoot) {
        # Old uninstaller removes FILE-INTEGRITY.json and main.py while the agent
        # and Python DLLs remain locked. The default per-user location plus exact
        # runtime path, owner SID and agent import is sufficient to recover this
        # case without trusting arbitrary executable names. For a custom location
        # require a verified orphan runtime or existing install identity.
        $orphan=@($installed | Where-Object Role -eq 'agent')
        if ($root -ine $defaultRoot -and !$orphan.Count) { throw 'RpSuite lifecycle: cannot identify incomplete custom installation' }
        if (!$orphan.Count -and $installed.Count -and $root -ine $defaultRoot) { throw 'RpSuite lifecycle: unverified installation' }
        foreach ($entry in $orphan) {
            Assert-NoReparse $entry.Process.ExecutablePath
            if (!(Test-Path -LiteralPath $entry.Process.ExecutablePath -PathType Leaf)) {
                if ($root -ine $defaultRoot) { throw 'RpSuite lifecycle: orphan runtime missing outside standard location' }
                continue
            }
            if ($root -ine $defaultRoot -and $entry.Process.Name -ieq 'pythonw.exe' -and
                (Get-FileHash -LiteralPath $entry.Process.ExecutablePath -Algorithm SHA256).Hash -ine 'eec71feb5d41f43b707a1736e8c3a510bd667bc5e1062de924cc24a7713eace0') {
                throw 'RpSuite lifecycle: custom orphan runtime does not match verified Python'
            }
        }
        Write-Output 'RpSuite lifecycle: recovering incomplete per-user installation (manifest no longer present).'
    }
    Write-Output ("RpSuite lifecycle: mode={0} installed={1} portable={2}" -f $Mode,$installed.Count,(@($owned | Where-Object Portable).Count))
    if ($PurgeLocalState -and $Mode -ne 'Uninstall') { throw 'Local state purge is allowed only during uninstall' }
    if ($ValidateOnly) { exit 0 }
    # Removing only the exact old registration prevents Chrome from respawning
    # the native host during teardown. Other/portable registrations are preserved.
    Remove-OwnedRegistration
    foreach ($entry in @($owned | Where-Object Role -eq 'launcher')) { Stop-Exact $entry $false }
    Wait-Role launcher 5
    foreach ($entry in @(Get-Owned | Where-Object Role -eq 'launcher')) { Stop-Exact $entry $true }
    # Ask the known Local owner to shut down gracefully and release its SQLite
    # and Playwright resources. An orphan without a socket must still be recoverable.
    $agents=@(Get-Owned | Where-Object Role -eq 'agent')
    if ($agents.Count) {
        $listener=@(Get-NetTCPConnection -LocalPort 19487 -State Listen -ErrorAction SilentlyContinue |
                    Where-Object LocalAddress -eq '127.0.0.1')
        $agentIds=@($agents | ForEach-Object {$_.Process.ProcessId})
        if (@($listener | Where-Object {$_.OwningProcess -in $agentIds}).Count -eq 1 -and
            (Test-Path -LiteralPath $state -PathType Container)) {
            Assert-NoReparse $state
            if (!(Test-Path -LiteralPath $marker)) {
                New-Item -ItemType File -Path $marker -ErrorAction Stop | Out-Null
                $ownedMarker=$true
            }
            Wait-Role agent 25
        }
        foreach ($entry in @(Get-Owned | Where-Object Role -eq 'agent')) { Stop-Exact $entry $true }
    }
    # Handles may be retained by other embedded runtime processes (not just the
    # agent). Sweep the exact installed paths and recheck identity on every stop.
    $quiet=0
    for ($i=0;$i -lt 24;$i++) {
        $pending=@(Get-Owned)
        if (!$pending.Count) {
            $quiet++
            if ($quiet -ge 3) { break }
        } else {
            $quiet=0
            foreach ($entry in $pending) { Stop-Exact $entry $true }
        }
        Start-Sleep -Milliseconds 300
    }
    if (@(Get-Owned).Count) { throw 'RpSuite lifecycle: verified processes are still active' }
    # Remove a stale stop marker only after the agent has gone, so the next
    # legitimate launch is not immediately stopped by an abandoned request.
    if (Test-Path -LiteralPath $marker -PathType Leaf) {
        Assert-NoReparse $marker
        Remove-Item -LiteralPath $marker -Force
    }
    if (Test-Path -LiteralPath (Join-Path $root 'runtime') -PathType Container) {
        foreach ($dll in @(Get-ChildItem -LiteralPath (Join-Path $root 'runtime') -Directory | ForEach-Object {
            Join-Path $_.FullName 'libffi-8.dll'
        })) {
            if (Test-Path -LiteralPath $dll -PathType Leaf) {
                Assert-NoReparse $dll
                $f=[IO.File]::Open($dll,[IO.FileMode]::Open,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
                $f.Dispose()
            }
        }
    }
    if ($PurgeLocalState -and (Test-Path -LiteralPath $state -PathType Container)) {
        Assert-NoReparse $state
        $dirs=[Collections.Generic.Stack[string]]::new()
        $dirs.Push($state)
        while ($dirs.Count) {
            foreach ($item in Get-ChildItem -LiteralPath $dirs.Pop() -Force) {
                if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'RpSuite lifecycle: state contains a reparse point; purge refused' }
                if ($item.PSIsContainer) { $dirs.Push($item.FullName) }
            }
        }
        Remove-Item -LiteralPath $state -Recurse -Force
        if (Test-Path -LiteralPath $state) { throw 'RpSuite lifecycle: Local state purge incomplete' }
        Write-Output 'RpSuite lifecycle: Local state removed; user workspace preserved.'
    }
    Write-Output 'RpSuite lifecycle: owned processes stopped and runtime lock released.'
    exit 0
} catch {
    [Console]::Error.WriteLine($_.Exception.Message)
    try { Restore-OwnedRegistration } catch { [Console]::Error.WriteLine('Could not restore the owned Native Messaging registration.') }
    if ($ownedMarker -and (Test-Path -LiteralPath $marker -PathType Leaf)) {
        try { Remove-Item -LiteralPath $marker -Force -ErrorAction Stop } catch {}
    }
    exit 1
}
