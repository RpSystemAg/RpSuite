param([ValidateRange(1024,65535)][int]$Port = 19487)
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $MyInvocation.MyCommand.Path
$python = Join-Path $root 'runtime\windows-x64-3.15.2\python.exe'
if (!(Test-Path -LiteralPath $python)) { throw 'Embedded M11 Python runtime missing' }
$busy = Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue
if ($busy) { throw "Port $Port already in use: stopping to protect existing Local Agent" }
$own = Join-Path $env:LOCALAPPDATA 'RpSuite\M11-Isolated'
$state = Join-Path $own 'state'
$workspace = Join-Path $own 'workspace'
New-Item -ItemType Directory -Force -Path $state,$workspace | Out-Null
$env:RPSUITE_PORT = [string]$Port
$env:RPSUITE_STATE_ROOT = $state
$env:RPSUITE_ALLOWED_ROOT = $workspace
$pycode = 'import os,sys; sys.path.insert(0,os.getcwd()); from rp_local_agent.main import run; raise SystemExit(run())'
Push-Location $root
try { & $python -c $pycode; exit $LASTEXITCODE }
finally { Pop-Location }
