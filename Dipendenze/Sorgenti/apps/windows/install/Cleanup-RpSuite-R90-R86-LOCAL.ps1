param(
 [ValidateSet('Audit','Uninstall')][string]$Mode='Audit',
 [Parameter(Mandatory=$true)][string]$InstallDir
)
$ErrorActionPreference='Stop'
$expected=[IO.Path]::GetFullPath((Join-Path $(if($env:ProgramW6432){$env:ProgramW6432}else{$env:ProgramFiles}) 'RpSuite')).TrimEnd('\')
$actual=[IO.Path]::GetFullPath($InstallDir).TrimEnd('\')
if($actual -ine $expected){throw 'R68_INSTALL_ROOT_MISMATCH'}
$manifest=Join-Path $actual 'native-host\com.rpsuite.browser_bridge.json'
$launcher=Join-Path $actual 'RpSuite-Local.exe'
foreach($p in @($manifest,$launcher,(Join-Path $actual 'BUILD-INFO.json'))){
 if(!(Test-Path $p -PathType Leaf)){throw 'R68_APP_IDENTITY_NOT_VERIFIED'}
}
if((Get-Item $launcher).VersionInfo.FileVersion -ne '3.1.0.83'){throw 'R68_INSTALLED_VERSION_NOT_EXPECTED'}
$m=Get-Content -Raw $manifest |ConvertFrom-Json
if($m.name -cne 'com.rpsuite.browser_bridge' -or @($m.allowed_origins).Count -ne 1){throw 'R68_HOST_MANIFEST_INVALID'}
$extensionId=(Get-Content -Raw (Join-Path $actual 'native-extension-id.txt')).Trim()
if($extensionId -cnotmatch '^[a-p]{32}$' -or $m.allowed_origins[0] -cne ('chrome-extension://'+$extensionId+'/')){throw 'R68_HOST_EXTENSION_ID_MISMATCH'}
# No user profile of another administrator may be changed silently.
$currentSid=[Security.Principal.WindowsIdentity]::GetCurrent().User.Value
$explorers=@(Get-CimInstance Win32_Process -Filter "Name='explorer.exe'" -ErrorAction Stop)
$interactiveSids=@($explorers|ForEach-Object{try{(Invoke-CimMethod -InputObject $_ -MethodName GetOwnerSid -ErrorAction Stop).Sid}catch{$null}}|Where-Object{$_}|Select-Object -Unique)
if($interactiveSids.Count -gt 0 -and $currentSid -notin $interactiveSids){throw 'R68_UNINSTALL_REQUIRES_INTERACTIVE_USER_OR_OWNER'}
$oldManifest=Join-Path $env:LOCALAPPDATA 'RpSuite\M11-Local-Agent\app\native-host\com.rpsuite.browser_bridge.json'
$oldLauncher=Join-Path $env:LOCALAPPDATA 'RpSuite\M11-Local-Agent\app\RpSuite-Local.exe'
$regPaths=@()
foreach($browser in @('Google\Chrome','Microsoft\Edge')){
 foreach($scope in @('HKCU:','HKLM:')){
  $regPaths+=($scope+'\Software\'+$browser+'\NativeMessagingHosts\com.rpsuite.browser_bridge')
 }
}
$managedPaths=@($manifest,$oldManifest)
foreach($key in $regPaths){
 if(Test-Path $key){
  $current=[string](Get-Item -LiteralPath $key).GetValue('')
  if($current -and $current -notin $managedPaths){throw ('R68_FOREIGN_NATIVE_HOST_REGISTRY:'+ $key)}
 }
}
$runKey='HKCU:\Software\Microsoft\Windows\CurrentVersion\Run'
$run=[string](Get-ItemProperty -Path $runKey -Name RpSuiteM11Local -ErrorAction SilentlyContinue).RpSuiteM11Local
if($run -and $run -notin @(('"'+$launcher+'"'),('"'+$oldLauncher+'"'))){throw 'R68_FOREIGN_STARTUP_REGISTRY'}
$roots=@(
 ($actual+'\'),
 ((Join-Path $env:LOCALAPPDATA 'RpSuite')+'\'),
 ((Join-Path $env:USERPROFILE 'Desktop\RpConnector 2\Local')+'\')
)
$names=@('rpsuite-browser-native-host.exe','rpsuite-browser-native-host-r55.exe',
 'rpsuite-browser-native-host-r56.exe','rpsuite-browser-native-host-r57.exe','rpsuite-browser-native-host-r58.exe','rpsuite-browser-native-host-r59.exe','rpsuite-browser-native-host-r60.exe','rpsuite-browser-native-host-r68.exe','rpsuite-browser-native-host-r76.exe','RpSuite-Local.exe','python.exe','pythonw.exe')
function Get-OwnedRpProcesses {
 @(
  Get-CimInstance Win32_Process -ErrorAction Stop|Where-Object {
   $path=[string]$_.ExecutablePath
   $name=[string]$_.Name
   $command=[string]$_.CommandLine
   $byPath=($name -in $names -and (@($roots|Where-Object{$path.StartsWith($_,[StringComparison]::OrdinalIgnoreCase)}).Count -gt 0))
   $byLauncher=($name -eq 'powershell.exe' -and $command.IndexOf((Join-Path $actual 'Start-RpSuite-M11.ps1'),[StringComparison]::OrdinalIgnoreCase) -ge 0)
   $byPath -or $byLauncher
  }
 )
}
$existing=@(Get-OwnedRpProcesses)
Write-Output ('R68_AUDIT_OWNED_PROCESS_COUNT='+$existing.Count)
Write-Output ('R68_AUDIT_REGISTRATION_COUNT='+@($regPaths|Where-Object {Test-Path $_}).Count)
if($Mode -eq 'Audit'){Write-Output 'R68_UNINSTALL_PREFLIGHT_PASS=True';exit 0}
# Remove browser discovery first so reconnecting Chrome cannot spawn the old host.
foreach($key in $regPaths){
 if(Test-Path $key){
  $value=[string](Get-Item -LiteralPath $key).GetValue('')
  if($value -in $managedPaths){Remove-Item -LiteralPath $key -Recurse -Force -ErrorAction Stop}
 }
}
if($run){Remove-ItemProperty -Path $runKey -Name RpSuiteM11Local -ErrorAction Stop}
$stopped=@()
for($round=0;$round -lt 12;$round++){
 $running=@(Get-OwnedRpProcesses)
 if($running.Count -eq 0){Start-Sleep -Milliseconds 400; if(@(Get-OwnedRpProcesses).Count -eq 0){break};continue}
 foreach($proc in $running){
  $check=Get-CimInstance Win32_Process -Filter ('ProcessId='+$proc.ProcessId) -ErrorAction SilentlyContinue
  if(!$check){continue}
  $path=[string]$check.ExecutablePath
  if(!($check.Name -in $names -and @($roots|Where-Object{$path.StartsWith($_,[StringComparison]::OrdinalIgnoreCase)}).Count -gt 0) -and
     !($check.Name -eq 'powershell.exe' -and ([string]$check.CommandLine).IndexOf((Join-Path $actual 'Start-RpSuite-M11.ps1'),[StringComparison]::OrdinalIgnoreCase) -ge 0)){
   throw 'R68_PROCESS_IDENTITY_CHANGED'
  }
  Stop-Process -Id $proc.ProcessId -Force -ErrorAction Stop
  $stopped+= $proc.ProcessId
 }
 Start-Sleep -Milliseconds 350
}
if(@(Get-OwnedRpProcesses).Count -gt 0){throw 'R68_PROCESSES_STILL_RUNNING'}
$port=@(Get-NetTCPConnection -State Listen -LocalPort 19487 -ErrorAction SilentlyContinue)
if($port.Count -gt 0){throw 'R68_LOCAL_PORT_STILL_LISTENING'}
# Remove user shortcuts only when they target RpSuite itself.
$shell=New-Object -ComObject WScript.Shell
foreach($name in @('RpSuite.lnk','RpSuite M11 Local Agent.lnk')){
 $file=Join-Path ([Environment]::GetFolderPath('Desktop')) $name
 if(Test-Path $file){
  $target=$shell.CreateShortcut($file).TargetPath
  if($target -in @($launcher,$oldLauncher)){Remove-Item -LiteralPath $file -Force -ErrorAction Stop}
 }
}
# Remove legacy per-user uninstaller entry only if it belongs to our verified R50 path.
$legacyKey='HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\RpSuiteM11Local'
if(Test-Path $legacyKey){
 $entry=Get-ItemProperty -LiteralPath $legacyKey
 $oldInstall=Join-Path $env:LOCALAPPDATA 'RpSuite\M11-Local-Agent\app'
 if($entry.DisplayName -cne 'RpSuite Local Agent M11' -or
   [IO.Path]::GetFullPath(([string]$entry.InstallLocation).TrimEnd('\')).TrimEnd('\') -ine $oldInstall){
  throw 'R68_FOREIGN_LEGACY_UNINSTALL_RECORD'
 }
 Remove-Item -LiteralPath $legacyKey -Recurse -Force -ErrorAction Stop
}
# Remove the suite's user profile only after Native Messaging and processes are gone.
foreach($owned in @((Join-Path $env:LOCALAPPDATA 'RpSuite'),(Join-Path $env:APPDATA 'RpSuite'))){
 if(Test-Path -LiteralPath $owned){
  $item=Get-Item -LiteralPath $owned
  if($item.Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'R68_USER_DATA_REPARSE_POINT'}
  if($item.Name -cne 'RpSuite'){throw 'R68_USER_DATA_ROOT_MISMATCH'}
  Remove-Item -LiteralPath $owned -Recurse -Force -ErrorAction Stop
 }
}
Write-Output ('R68_NATIVE_AND_LOCAL_PROCESSES_STOPPED='+$stopped.Count)
Write-Output 'R68_RPSUITE_REGISTRATIONS_REMOVED=True'
Write-Output 'R68_USER_DATA_REMOVED=True'
Write-Output 'R68_UNINSTALL_PREDELETE_COMPLETE=True'
