param([Parameter(Mandatory=$true)][string]$InstallDir)
$ErrorActionPreference = 'Stop'
$expected = [IO.Path]::GetFullPath((Join-Path $(if($env:ProgramW6432){$env:ProgramW6432}else{$env:ProgramFiles}) 'RpSuite')).TrimEnd('\')
$actual = [IO.Path]::GetFullPath($InstallDir).TrimEnd('\')
if ($actual -ine $expected) { throw "M11 uninstall root non riconosciuta: $actual" }
foreach($marker in @('BUILD-INFO.json','rp_local_agent\main.py','native-host\rpsuite-browser-native-host-r76.exe')) {
    if (!(Test-Path -LiteralPath (Join-Path $actual $marker) -PathType Leaf)) {
        throw "M11 root identity mismatch: $marker"
    }
}
$prefix=$expected+'\'
$launcher=(Join-Path $expected 'Start-RpSuite-M11.ps1')
$processes=@(Get-CimInstance Win32_Process -ErrorAction Stop | Where-Object {
    $name=[string]$_.Name
    $exe=[string]$_.ExecutablePath
    $command=[string]$_.CommandLine
    $exactOwnedExe=$exe.StartsWith($prefix,[StringComparison]::OrdinalIgnoreCase) -and
       ($name -in @('python.exe','pythonw.exe','RpSuite-Local.exe','rpsuite-browser-native-host.exe','rpsuite-browser-native-host-r55.exe','rpsuite-browser-native-host-r56.exe','rpsuite-browser-native-host-r57.exe','rpsuite-browser-native-host-r58.exe','rpsuite-browser-native-host-r59.exe','rpsuite-browser-native-host-r60.exe','rpsuite-browser-native-host-r61.exe','rpsuite-browser-native-host-r68.exe','rpsuite-browser-native-host-r76.exe'))
    $exactOwnedLauncher=$name -eq 'powershell.exe' -and
       ($command.IndexOf($launcher,[StringComparison]::OrdinalIgnoreCase) -ge 0) -and
       ($command.IndexOf('Start-RpSuite-M11.ps1',[StringComparison]::OrdinalIgnoreCase) -ge 0)
    $exactOwnedExe -or $exactOwnedLauncher
})
# Terminate only exact M11 process IDs, not all Python or PowerShell processes.
foreach($process in ($processes|Sort-Object ProcessId -Descending)) {
    $live=Get-CimInstance Win32_Process -Filter ("ProcessId="+$process.ProcessId) -ErrorAction SilentlyContinue
    if (!$live) { continue }
    $name=[string]$live.Name; $exe=[string]$live.ExecutablePath
    $cmd=[string]$live.CommandLine
    $owned=($exe.StartsWith($prefix,[StringComparison]::OrdinalIgnoreCase) -and
       ($name -in @('python.exe','pythonw.exe','RpSuite-Local.exe','rpsuite-browser-native-host.exe','rpsuite-browser-native-host-r55.exe','rpsuite-browser-native-host-r56.exe','rpsuite-browser-native-host-r57.exe','rpsuite-browser-native-host-r58.exe','rpsuite-browser-native-host-r59.exe','rpsuite-browser-native-host-r60.exe','rpsuite-browser-native-host-r61.exe','rpsuite-browser-native-host-r68.exe','rpsuite-browser-native-host-r76.exe'))) -or
       ($name -eq 'powershell.exe' -and ($cmd.IndexOf($launcher,[StringComparison]::OrdinalIgnoreCase) -ge 0))
    if (!$owned) { throw "PID ownership changed: "+$process.ProcessId }
    Stop-Process -Id $process.ProcessId -Force -ErrorAction Stop
}
for($i=0;$i -lt 32;$i++){
   $remaining=@(Get-CimInstance Win32_Process -ErrorAction SilentlyContinue | Where-Object {
        $exe=[string]$_.ExecutablePath
        $exe.StartsWith($prefix,[StringComparison]::OrdinalIgnoreCase) -and
          $_.Name -in @('python.exe','pythonw.exe','RpSuite-Local.exe','rpsuite-browser-native-host.exe','rpsuite-browser-native-host-r55.exe','rpsuite-browser-native-host-r56.exe','rpsuite-browser-native-host-r57.exe','rpsuite-browser-native-host-r58.exe','rpsuite-browser-native-host-r59.exe','rpsuite-browser-native-host-r60.exe','rpsuite-browser-native-host-r61.exe','rpsuite-browser-native-host-r68.exe','rpsuite-browser-native-host-r76.exe')
   })
   if($remaining.Count -eq 0){break}
   Start-Sleep -Milliseconds 250
}
if($remaining.Count -gt 0){throw "Processi M11 ancora attivi: "+($remaining.ProcessId -join ',')}
$listener=Get-NetTCPConnection -LocalPort 19487 -State Listen -ErrorAction SilentlyContinue
foreach($endpoint in @($listener)) {
   if ($null -eq $endpoint) { continue }
   $own=Get-CimInstance Win32_Process -Filter ('ProcessId='+$endpoint.OwningProcess) -ErrorAction SilentlyContinue
   if($own -and ([string]$own.ExecutablePath).StartsWith($prefix,[StringComparison]::OrdinalIgnoreCase)){
      throw "Local M11 ancora in ascolto sulla 19487, PID "+$endpoint.OwningProcess
   }
}
Write-Output ('RPSUITE_PROCESSES_STOPPED='+$processes.Count)
