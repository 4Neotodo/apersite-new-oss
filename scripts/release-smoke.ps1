[CmdletBinding()]
param(
    [Parameter(Mandatory)]
    [ValidateSet('amd64', 'arm64')]
    [string]$Platform,
    [Parameter(Mandatory)]
    [string]$GitTag,
    [Parameter(Mandatory)]
    [string]$OutFile
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$outputPath = [IO.Path]::GetFullPath($OutFile, $repoRoot)

if ($GitTag -notmatch '^p3-v\d+\.\d+\.\d+-rc\.\d+$') { throw 'GitTag must match p3-v<semver>-rc.<n>.' }
if (Test-Path -LiteralPath $outputPath) { throw "Refusing to overwrite release smoke evidence: $outputPath" }

Push-Location $repoRoot
try {
    $gitSha = (git rev-parse HEAD).Trim()
    $tagOutput = @(git rev-list -n 1 $GitTag 2>$null)
    if ($LASTEXITCODE -ne 0 -or $tagOutput.Count -eq 0) { throw 'Release tag must exist and point to the current HEAD.' }
    $tagSha = ([string]$tagOutput[-1]).Trim()
    if ($tagSha -ne $gitSha) { throw 'Release tag must exist and point to the current HEAD.' }
    if (git status --porcelain) { throw 'Release smoke requires a clean worktree.' }

    & (Join-Path $PSScriptRoot 'bootstrap-local.ps1') -Platform $Platform
    & (Join-Path $PSScriptRoot 'smoke.ps1') -Platform $Platform
    & (Join-Path $PSScriptRoot 'schema-smoke.ps1') -Platform $Platform
    & (Join-Path $PSScriptRoot 'migration-backup-smoke.ps1') -Platform $Platform
    & (Join-Path $PSScriptRoot 'media-publish-smoke.ps1') -Platform $Platform

    $platformDirectory = if ($Platform -eq 'amd64') { 'amd' } else { 'arm' }
    $composeArgs = @('--env-file', '.env', '-f', 'compose.yml', '-f', "infra/$platformDirectory/compose.platform.yml")
    function Normalize-Architecture {
        param([string]$Value)
        $normalized = $Value.Trim().ToLowerInvariant()
        if ($normalized -in @('x86_64', 'x86-64')) { return 'amd64' }
        if ($normalized -in @('aarch64', 'arm64v8')) { return 'arm64' }
        return $normalized
    }
    $architectures = [ordered]@{}
    foreach ($service in @('db', 'wordpress', 'nginx')) {
        $probe = @(& docker compose @composeArgs exec -T $service uname -m)
        if ($LASTEXITCODE -ne 0 -or $probe.Count -eq 0) { throw "Unable to probe runtime architecture: $service" }
        $architecture = Normalize-Architecture ([string]$probe[-1])
        if ($architecture -ne $Platform) { throw "$service architecture is $architecture, expected $Platform." }
        $architectures[$service] = $architecture
    }
    $wpCliProbe = @(& docker compose @composeArgs --profile tools run --rm --entrypoint uname wp-cli -m)
    if ($LASTEXITCODE -ne 0 -or $wpCliProbe.Count -eq 0) { throw 'Unable to probe runtime architecture: wp-cli' }
    $architectures['wp-cli'] = Normalize-Architecture ([string]$wpCliProbe[-1])
    if ($architectures['wp-cli'] -ne $Platform) { throw "wp-cli architecture is $($architectures['wp-cli']), expected $Platform." }
    $hostArchitecture = Normalize-Architecture (docker info --format '{{.Architecture}}')

    $parent = Split-Path -Parent $outputPath
    if ($parent -and -not (Test-Path -LiteralPath $parent)) { New-Item -ItemType Directory -Path $parent | Out-Null }
    [ordered]@{
        evidence_schema = 'apersite-release-smoke/1.0'
        created_at = [DateTimeOffset]::UtcNow.ToString('o')
        git_sha = $gitSha
        git_tag = $GitTag
        platform = "linux/$Platform"
        expected_architecture = $Platform
        host_architecture = $hostArchitecture
        execution_mode = if ($hostArchitecture -eq $Platform) { 'native' } else { 'emulated' }
        runtime_architectures = $architectures
        checks = [ordered]@{
            base = $true
            schema_migration_rollback_restore = $true
            logical_backup_isolated_restore = $true
            media_driver_switch_and_rollback = $true
        }
        datadir_copy = 0
        production_writes = 0
    } | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath $outputPath -Encoding UTF8
    Write-Host "RELEASE SMOKE PASSED (linux/$Platform; evidence=$outputPath)"
}
finally {
    Pop-Location
}
