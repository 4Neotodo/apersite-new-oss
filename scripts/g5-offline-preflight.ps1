[CmdletBinding()]
param(
    [Parameter(Mandatory)]
    [string]$Contract,
    [Parameter(Mandatory)]
    [string]$ReleaseManifest,
    [Parameter(Mandatory)]
    [string]$OutFile,
    [string]$PlanOutFile
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$contractPath = [IO.Path]::GetFullPath($Contract, $repoRoot)
$manifestPath = [IO.Path]::GetFullPath($ReleaseManifest, $repoRoot)
$outputPath = [IO.Path]::GetFullPath($OutFile, $repoRoot)
$planPath = if ($PlanOutFile) { [IO.Path]::GetFullPath($PlanOutFile, $repoRoot) } else { $null }

foreach ($source in @($contractPath, $manifestPath)) {
    if (-not (Test-Path -LiteralPath $source -PathType Leaf)) { throw "Missing G5 preflight input: $source" }
}
foreach ($destination in @($outputPath, $planPath) | Where-Object { $_ }) {
    if (Test-Path -LiteralPath $destination) { throw "Refusing to overwrite G5 preflight output: $destination" }
    $parent = Split-Path -Parent $destination
    if (-not (Test-Path -LiteralPath $parent -PathType Container)) { throw "G5 preflight output parent does not exist: $parent" }
}

Push-Location $repoRoot
try {
    $contractResult = & python 'tools/deployment/g5_contract.py' validate --contract $contractPath
    if ($LASTEXITCODE -ne 0) { throw 'G5 environment contract validation failed.' }
    $contractEvidence = $contractResult | Select-Object -Last 1 | ConvertFrom-Json

    $releaseResult = & python 'tools/release/release_manifest.py' verify --repo . --manifest $manifestPath
    if ($LASTEXITCODE -ne 0) { throw 'G5 release manifest verification failed.' }
    $releaseEvidence = $releaseResult | Select-Object -Last 1 | ConvertFrom-Json

    $contractValue = Get-Content -LiteralPath $contractPath -Raw | ConvertFrom-Json
    if (
        $contractValue.release.git_tag -ne $releaseEvidence.git_tag -or
        $contractValue.release.git_sha -ne $releaseEvidence.git_sha -or
        $contractValue.release.manifest_digest -ne $releaseEvidence.manifest_digest -or
        $contractValue.release.platform -ne 'linux/amd64'
    ) {
        throw 'G5 contract and immutable release identity do not match.'
    }

    if ($planPath) {
        if ($contractValue.status -ne 'READY') { throw 'Deployment plan output requires a READY environment contract.' }
        & python 'tools/deployment/g5_contract.py' render-plan --contract $contractPath --out $planPath
        if ($LASTEXITCODE -ne 0) { throw 'G5 deployment plan rendering failed.' }
    }

    [ordered]@{
        evidence_schema = 'apersite-g5-offline-preflight/1.0'
        created_at = [DateTimeOffset]::UtcNow.ToString('o')
        contract_digest = $contractEvidence.contract_digest
        contract_status = $contractEvidence.status
        remote_write_gate = $contractEvidence.remote_write_gate
        release = [ordered]@{
            git_tag = $releaseEvidence.git_tag
            git_sha = $releaseEvidence.git_sha
            manifest_digest = $releaseEvidence.manifest_digest
            platforms = @($releaseEvidence.platforms)
        }
        checks = [ordered]@{
            environment_contract = $true
            immutable_release = $true
            release_identity_match = $true
            secret_values_in_contract = 0
            remote_actions = 0
            public_network_probes = 0
            deployment_commands_executed = 0
        }
        ready_for_remote_actions = ($contractValue.status -eq 'READY' -and $contractValue.remote_write_gate -eq 'OPEN')
        plan_rendered = [bool]$planPath
    } | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath $outputPath -Encoding UTF8
    Write-Host "G5 OFFLINE PREFLIGHT PASSED (status=$($contractValue.status); remote_actions=0; evidence=$outputPath)"
}
finally {
    Pop-Location
}
