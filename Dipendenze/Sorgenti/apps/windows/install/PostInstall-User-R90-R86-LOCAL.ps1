param(
 [ValidateSet('Preflight','SetupOnly','Launch')][string]$Mode='Preflight',
 [string]$InstallDir='C:\Program Files\RpSuite'
)
$ErrorActionPreference='Stop'
$expected=[IO.Path]::GetFullPath((Join-Path $(if($env:ProgramW6432){$env:ProgramW6432}else{$env:ProgramFiles}) 'RpSuite')).TrimEnd('\')
$actual=[IO.Path]::GetFullPath($InstallDir).TrimEnd('\')
if($actual -ine $expected){throw 'INSTALL_ROOT_NOT_PROGRAM_FILES'}
$native=Join-Path $actual 'native-host\com.rpsuite.browser_bridge.json'
$hostExe=Join-Path $actual 'native-host\rpsuite-browser-native-host-r76.exe'
$launcher=Join-Path $actual 'RpSuite-Local.exe'
$identity=Join-Path $actual 'native-extension-id.txt'
if(!(Test-Path $native) -or !(Test-Path $hostExe) -or !(Test-Path $launcher) -or !(Test-Path $identity)){throw 'MISSING_NATIVE_HOST_ASSET'}
if((Get-Item $launcher).VersionInfo.FileVersion -ne '3.1.0.83'){throw 'R52_PAYLOAD_VERSION_MISMATCH'}
$id=(Get-Content -Raw $identity).Trim()
if($id -cnotmatch '^[a-p]{32}$'){throw 'BAD_EXTENSION_ID'}
$manifest=Get-Content -Raw $native|ConvertFrom-Json
if($manifest.name -cne 'com.rpsuite.browser_bridge' -or $manifest.path -ine $hostExe -or $manifest.allowed_origins.Count -ne 1 -or $manifest.allowed_origins[0] -cne ('chrome-extension://'+$id+'/')){throw 'NATIVE_HOST_ORIGIN_OR_PATH_BAD'}
$oldRoot=Join-Path $env:LOCALAPPDATA 'RpSuite\M11-Local-Agent\app'
$oldManifest=Join-Path $oldRoot 'native-host\com.rpsuite.browser_bridge.json'
$oldLauncher=Join-Path $oldRoot 'RpSuite-Local.exe'
$regPaths=@(
 'HKCU:\Software\Google\Chrome\NativeMessagingHosts\com.rpsuite.browser_bridge',
 'HKCU:\Software\Microsoft\Edge\NativeMessagingHosts\com.rpsuite.browser_bridge'
)
$runKey='HKCU:\Software\Microsoft\Windows\CurrentVersion\Run'
$prior=@()
foreach($key in $regPaths){
 $value=''
 if(Test-Path $key){$value=[string](Get-Item -LiteralPath $key).GetValue('')}
 if($value -and $value -ine $oldManifest -and $value -ine $native){throw ('FOREIGN_NATIVE_HOST_OWNERSHIP:'+ $key)}
 $prior+=@([pscustomobject]@{key=$key;value=$value})
}
$oldRun=[string](Get-ItemProperty -Path $runKey -Name 'RpSuiteM11Local' -ErrorAction SilentlyContinue).RpSuiteM11Local
$oldExpected='"'+$oldLauncher+'"'
$newRun='"'+$launcher+'"'
if($oldRun -and $oldRun -ine $oldExpected -and $oldRun -ine $newRun){throw 'FOREIGN_AUTORUN_VALUE'}
$state=Join-Path $env:LOCALAPPDATA 'RpSuite\M11-Isolated\state'
$backup=Join-Path $state 'r52-installer-previous-user-registration.json'
if($Mode -eq 'Preflight'){
 Write-Output 'R52_USER_REGISTRY_PREFLIGHT_OK=True'
 Write-Output ('R52_OLD_LAUNCHER_PRESENT='+(Test-Path $oldLauncher))
 exit 0
}
if(!(Test-Path $state)){New-Item -ItemType Directory -Path $state -Force|Out-Null}
if($Mode -eq 'SetupOnly'){
 if(!(Test-Path $backup)){
  [IO.File]::WriteAllText($backup,(@{keys=$prior;autorun=$oldRun;date=(Get-Date).ToUniversalTime().ToString('o')}|ConvertTo-Json -Depth 6),(New-Object Text.UTF8Encoding($false)))
 }
 try {
  foreach($key in $regPaths) {
   if(!(Test-Path $key)){New-Item -Path $key -Force|Out-Null}
   Set-Item -LiteralPath $key -Value $native
   if(([string](Get-Item $key).GetValue('')) -ine $native){throw 'NATIVE_REGISTRATION_READBACK_FAILED'}
  }
  Set-ItemProperty -Path $runKey -Name RpSuiteM11Local -Value $newRun
  if(([string](Get-ItemProperty -Path $runKey -Name RpSuiteM11Local).RpSuiteM11Local) -ine $newRun){throw 'AUTORUN_READBACK_FAILED'}
 } catch{
  $priorSource=Get-Content -Raw $backup | ConvertFrom-Json
  foreach($row in $priorSource.keys){
   if($row.value){Set-Item -LiteralPath $row.key -Value $row.value}
   elseif(Test-Path $row.key){Remove-Item -LiteralPath $row.key -Force}
  }
  if($priorSource.autorun){Set-ItemProperty -Path $runKey -Name RpSuiteM11Local -Value $priorSource.autorun}
  else{Remove-ItemProperty -Path $runKey -Name RpSuiteM11Local -ErrorAction SilentlyContinue}
  throw
 }
 # The all-users desktop shortcut is the only visible RpSuite launcher.
 # Remove only older shortcuts that target this product's verified AppData installation.
 $desktop=[Environment]::GetFolderPath('Desktop')
 $public=[Environment]::GetFolderPath('CommonDesktopDirectory')
 $publicLink=Join-Path $public 'RpSuite.lnk'
 $shell=New-Object -ComObject WScript.Shell
 if(!(Test-Path $publicLink) -or $shell.CreateShortcut($publicLink).TargetPath -ine $launcher){throw 'NEW_DESKTOP_SHORTCUT_UNVERIFIED'}
 $userLinkBackups=Join-Path $state 'r53-legacy-desktop-shortcut-backup'
 foreach($name in @('RpSuite.lnk','RpSuite M11 Local Agent.lnk')){
   $item=Join-Path $desktop $name
   if(!(Test-Path $item)){continue}
   $target=$shell.CreateShortcut($item).TargetPath
   if($target -ine $oldLauncher){continue}
   if(!(Test-Path $userLinkBackups)){New-Item -ItemType Directory -Force -Path $userLinkBackups|Out-Null}
   $backupItem=Join-Path $userLinkBackups $name
   if(!(Test-Path $backupItem)){
     Copy-Item -LiteralPath $item -Destination $backupItem -ErrorAction Stop
     if((Get-FileHash $item -Algorithm SHA256).Hash -ne (Get-FileHash $backupItem -Algorithm SHA256).Hash){throw 'DESKTOP_LINK_BACKUP_FAILED'}
   }
   Remove-Item -LiteralPath $item -ErrorAction Stop
 }
 Write-Output 'R53_USER_NATIVE_HOST_AND_AUTORUN_REGISTERED=True'
 exit 0
}
if($Mode -eq 'Launch') {
 foreach($key in $regPaths){
  $current=[string](Get-Item $key).GetValue('')
  if($current -ine $native){throw ('R52_USER_NATIVE_HOST_NOT_READY:'+ $key)}
 }
 $priorOld=@(Get-CimInstance Win32_Process |Where-Object {$_.ExecutablePath -and ([string]$_.ExecutablePath).StartsWith(($oldRoot+'\'),[StringComparison]::OrdinalIgnoreCase)})
 foreach($proc in $priorOld) {
  if($proc.Name -notin @('python.exe','RpSuite-Local.exe','rpsuite-browser-native-host.exe')){throw ('UNKNOWN_OLD_PROCESS:'+ $proc.Name)}
 }
 if($priorOld.Count) {
  foreach($proc in $priorOld){Stop-Process -Id $proc.ProcessId -ErrorAction Stop}
  Start-Sleep -Seconds 1
 }
 $p=Start-Process -FilePath $launcher -PassThru -ErrorAction Stop
 Start-Sleep -Seconds 2
 if(!$p -or $p.HasExited){throw 'NEW_RPSUITE_LAUNCHER_DID_NOT_REMAIN_RUNNING'}
 Write-Output ('R52_STARTED_NEW_RPSUITE_PID='+$p.Id)
}
