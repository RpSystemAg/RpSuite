param(
    [Parameter(Mandatory)][string]$Distribution,
    [Parameter(Mandatory)][string]$Output
)

$ErrorActionPreference = 'Stop'
if ($env:RUNNER_ENVIRONMENT -ne 'github-hosted' -or $env:RUNNER_OS -ne 'Windows') {
    throw 'This entry point provisions dependencies on a GitHub-hosted Windows runner.'
}
$dist = (Resolve-Path -LiteralPath $Distribution).Path
$scratch = Join-Path $env:RUNNER_TEMP 'rpsuite-system-tools'
New-Item -ItemType Directory -Path $scratch | Out-Null
$fixtures = @(
    @{Name='wordpress'; Url='https://wordpress.org/wordpress-7.2.zip'; Hash='1c2cc8b25bf47aedc0bf5efcdd3188280cadab326ef40f2f90f84940517889a7'},
    @{Name='woo'; Url='https://downloads.wordpress.org/plugin/woocommerce.11.3.2.zip'; Hash='fc14c4f29b37ce23074bddd243784dcffdd4f991cfe87c24c2a5ff3278881455'},
    @{Name='maria'; Url='https://archive.mariadb.org/mariadb-11.8.8/winx64-packages/mariadb-11.8.8-winx64.zip'; Hash='20871a79964e1819ddaad9247b676b9d08c958c345e5e3d4748242b2b2965ff1'},
    @{Name='php'; Url='https://downloads.php.net/~windows/releases/archives/php-8.5.13-nts-Win32-vs17-x64.zip'; Hash='4ae6c72bc0ca4f6b8f3e9b107874bae0135699f3aabe6c26a1f6103d040eea97'}
)
foreach ($fixture in $fixtures) {
    $zip = Join-Path $scratch "$($fixture.Name).zip"
    Invoke-WebRequest -UseBasicParsing -Uri $fixture.Url -OutFile $zip -TimeoutSec 120 -MaximumRetryCount 2
    if ((Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash -ine $fixture.Hash) {
        throw "Fixture checksum failed for $($fixture.Name)."
    }
    Expand-Archive -LiteralPath $zip -DestinationPath (Join-Path $scratch $fixture.Name)
}

$runtime = @(Get-ChildItem -LiteralPath (Join-Path $dist 'Dipendenze/runtime') -Directory -Filter 'windows-x64-*')
if ($runtime.Count -ne 1) { throw 'Expected one distributed Windows runtime.' }
$embedded = Join-Path $runtime[0].FullName 'python.exe'
$env:PLAYWRIGHT_BROWSERS_PATH = Join-Path $scratch 'playwright'
& $embedded -I -B -m playwright install chromium --no-shell
if ($LASTEXITCODE) { exit $LASTEXITCODE }
$chromium = & $embedded -I -B -c 'from playwright.sync_api import sync_playwright; p=sync_playwright().start(); print(p.chromium.executable_path); p.stop()'
if ($LASTEXITCODE -or -not (Test-Path -LiteralPath $chromium -PathType Leaf)) { throw 'Chromium executable unavailable.' }
$versionFile = Join-Path $PSScriptRoot '../build_windows_rebuilt.py'
$versionMatch = [regex]::Match((Get-Content -Raw -LiteralPath $versionFile), '(?m)^VERSION = "([^"]+)"')
if (-not $versionMatch.Success) { throw 'Expected Local release identity is missing.' }

python -B (Join-Path $PSScriptRoot 'run.py') --distribution $dist --output $Output `
    --wordpress (Join-Path $scratch 'wordpress/wordpress') `
    --woocommerce (Join-Path $scratch 'woo/woocommerce') `
    --php (Join-Path $scratch 'php/php.exe') `
    --mariadb (Join-Path $scratch 'maria/mariadb-11.8.8-winx64/bin') `
    --chromium $chromium --expect-local ($versionMatch.Groups[1].Value) --expect-source $env:GITHUB_SHA
if ($LASTEXITCODE) { exit $LASTEXITCODE }
# Exercise the exact packaged recovery implementation in a separate disposable WP.
$recoveryScratch = Join-Path $scratch 'admin-recovery'
python -B (Join-Path $PSScriptRoot 'admin_recovery.py') --output $recoveryScratch `
    --wordpress (Join-Path $scratch 'wordpress/wordpress') `
    --woocommerce (Join-Path $scratch 'woo/woocommerce') `
    --php (Join-Path $scratch 'php/php.exe') `
    --mariadb (Join-Path $scratch 'maria/mariadb-11.8.8-winx64/bin') `
    --plugin-archive (Join-Path $dist 'RpSuite-WordPress.zip')
$recoveryExit = $LASTEXITCODE
$recoveryEvidence = Join-Path $Output 'admin-recovery'
New-Item -ItemType Directory -Force -Path $recoveryEvidence | Out-Null
if (Test-Path -LiteralPath $recoveryScratch) {
    $runs = @(Get-ChildItem -LiteralPath $recoveryScratch -Directory -Filter 'integration-*')
    if ($runs.Count -eq 1) {
        $logs = @('wp-install.log','recovery-integration.log','lifecycle-lock-holder.log','concurrent-original-owner.log','concurrent-1.log','concurrent-2.log','independent-readback.log')
        $logs += @(Get-ChildItem -LiteralPath $runs[0].FullName -File -Filter 'nonfile-*.log' | Select-Object -ExpandProperty Name)
        foreach ($name in $logs) {
            $log = Join-Path $runs[0].FullName $name
            if (Test-Path -LiteralPath $log) { Copy-Item -LiteralPath $log -Destination $recoveryEvidence }
        }
    }
}
exit $recoveryExit
