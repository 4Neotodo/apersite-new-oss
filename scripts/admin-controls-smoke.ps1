[CmdletBinding()]
param(
    [ValidateSet('local', 'amd64')]
    [string]$Platform = 'local'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$envFile = Join-Path $repoRoot '.env'

if (-not (Test-Path -LiteralPath $envFile -PathType Leaf)) {
    throw 'Missing .env. Run scripts/bootstrap-local.ps1 first.'
}

Push-Location $repoRoot
try {
    $composeArgs = @('--env-file', $envFile, '-f', 'compose.yml')
    if ($Platform -eq 'amd64') {
        $composeArgs += @('-f', 'infra/amd/compose.platform.yml')
    }
    $output = docker compose @composeArgs --profile tools run --rm wp-cli eval-file /workspace/tests/fixtures/p3-admin-controls-smoke.php
    if ($LASTEXITCODE -ne 0) {
        throw 'P3 admin controls runtime smoke failed.'
    }
    $evidence = ($output | Select-Object -Last 1) | ConvertFrom-Json
    if (($evidence.environment -ne 'local') `
        -or ($evidence.album_media_rows -lt 15) `
        -or ($evidence.album_selected_rows -ne 15) `
        -or ($evidence.homepage_media_rows -lt 15) `
        -or ($evidence.homepage_selected_rows -ne 6) `
        -or (-not $evidence.video_poster_control) `
        -or (-not $evidence.asset_identity_control) `
        -or ($evidence.writes -ne 0)) {
        throw 'P3 admin controls readback differs from its runtime contract.'
    }
    $evidence | ConvertTo-Json -Compress
    Write-Host "ADMIN CONTROLS SMOKE PASSED ($Platform)"
}
finally {
    Pop-Location
}
