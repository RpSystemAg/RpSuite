param([Parameter(Mandatory=$true)][string]$InstallDir)
$ErrorActionPreference='Stop'
$expected=[IO.Path]::GetFullPath((Join-Path $(if($env:ProgramW6432){$env:ProgramW6432}else{$env:ProgramFiles}) 'RpSuite')).TrimEnd('\')
$actual=[IO.Path]::GetFullPath($InstallDir).TrimEnd('\')
if($actual -ine $expected){throw 'unexpected_program_files_install_root'}
$manifest=Join-Path $actual 'native-host\com.rpsuite.browser_bridge.json'
$manifestData=Get-Content -LiteralPath $manifest -Raw -ErrorAction Stop | ConvertFrom-Json -ErrorAction Stop
$nativeName=[System.IO.Path]::GetFileName([string]$manifestData.path)
if ($nativeName -notmatch '^rpsuite-browser-native-host-r[0-9]+\.exe$') { throw 'INVALID_PACKAGED_NATIVE_HOST' }
$native=Join-Path $actual ('native-host\'+$nativeName)
$extensionId=Join-Path $actual 'native-extension-id.txt'
if(!(Test-Path $native) -or !(Test-Path $manifest) -or !(Test-Path $extensionId)){throw 'incomplete_native_host'}
$id=[IO.File]::ReadAllText($extensionId).Trim()
if($id -cnotmatch '^[a-p]{32}$'){throw 'invalid_extension_id'}
$j=Get-Content -LiteralPath $manifest -Raw|ConvertFrom-Json
if($j.name -cne 'com.rpsuite.browser_bridge' -or @($j.allowed_origins).Count -ne 1 -or $j.allowed_origins[0] -cne ('chrome-extension://'+$id+'/')){throw 'native_host_origin_mismatch'}
$j.path=$native
[IO.File]::WriteAllText($manifest,($j|ConvertTo-Json -Depth 8)+[Environment]::NewLine,(New-Object Text.UTF8Encoding($false)))
if((Get-Content -Raw $manifest|ConvertFrom-Json).path -cne $native){throw 'native_host_manifest_readback_failed'}
Write-Output 'RPSUITE_PROGRAM_FILES_NATIVE_HOST_PREPARED=True'
