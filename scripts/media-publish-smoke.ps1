[CmdletBinding()]
param(
    [ValidateSet('local', 'amd64', 'arm64')]
    [string]$Platform = 'local'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$envFile = Join-Path $repoRoot '.env'
$pythonTool = Join-Path $repoRoot 'tools/media-publish/media_publish.py'
$manifest = Join-Path $repoRoot 'tests/fixtures/media-publish-manifest-v1.json'
$tempRoot = Join-Path ([IO.Path]::GetTempPath()) ('apersite-p3-006e-' + [guid]::NewGuid().ToString('N'))
$targetRoot = Join-Path $tempRoot 'objects'
$planPath = Join-Path $tempRoot 'plan.json'
$ledgerPath = Join-Path $tempRoot 'ledger.json'
$ledgerReusePath = Join-Path $tempRoot 'ledger-reuse.json'

function Assert-Contract([bool]$Condition, [string]$Message) {
    if (-not $Condition) { throw $Message }
}

function Invoke-Publisher([string[]]$Arguments) {
    $output = & python $pythonTool @Arguments
    if ($LASTEXITCODE -ne 0) { throw "media_publish failed: $($Arguments -join ' ')" }
    return @($output)
}

Push-Location $repoRoot
try {
    New-Item -ItemType Directory -Path $tempRoot -ErrorAction Stop | Out-Null
    $validation = (Invoke-Publisher @('validate', '--manifest', $manifest) | Select-Object -Last 1) | ConvertFrom-Json
    Assert-Contract ($validation.valid -and $validation.objects -eq 3) 'Manifest validation failed.'

    $plan = (Invoke-Publisher @('plan', '--manifest', $manifest, '--driver', 'local', '--out', $planPath) | Select-Object -Last 1) | ConvertFrom-Json
    Assert-Contract ($plan.dry_run -and $plan.objects -eq 3 -and $plan.driver -eq 'local') 'Dry-run plan failed.'
    $apply = (Invoke-Publisher @('apply', '--plan', $planPath, '--ledger', $ledgerPath, '--target-root', $targetRoot) | Select-Object -Last 1) | ConvertFrom-Json
    Assert-Contract ($apply.applied -eq 3 -and $apply.created -eq 3 -and $apply.reused -eq 0) 'First apply must create three exact objects.'
    $reconcile = (Invoke-Publisher @('reconcile', '--plan', $planPath, '--target-root', $targetRoot) | Select-Object -Last 1) | ConvertFrom-Json
    Assert-Contract ($reconcile.reconciled -eq 3 -and $reconcile.mismatches -eq 0) 'Reconcile failed.'

    $reuse = (Invoke-Publisher @('apply', '--plan', $planPath, '--ledger', $ledgerReusePath, '--target-root', $targetRoot) | Select-Object -Last 1) | ConvertFrom-Json
    Assert-Contract ($reuse.created -eq 0 -and $reuse.reused -eq 3) 'Idempotent apply must reuse all objects.'
    $reuseRollback = (Invoke-Publisher @('rollback', '--plan', $planPath, '--ledger', $ledgerReusePath, '--target-root', $targetRoot) | Select-Object -Last 1) | ConvertFrom-Json
    Assert-Contract ($reuseRollback.rolled_back -eq 0 -and $reuseRollback.preserved_reused -eq 3) 'Rollback must preserve reused objects.'

    $badLedger = Get-Content -LiteralPath $ledgerReusePath -Raw | ConvertFrom-Json
    $badLedger.entries[0].object_key = '../escape'
    $badLedgerPath = Join-Path $tempRoot 'bad-ledger.json'
    $badLedger | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $badLedgerPath -Encoding utf8
    & python $pythonTool rollback --plan $planPath --ledger $badLedgerPath --target-root $targetRoot 2>$null | Out-Null
    Assert-Contract ($LASTEXITCODE -ne 0) 'Rollback must reject altered or unplanned ledger keys.'

    $planJson = Get-Content -LiteralPath $planPath -Raw | ConvertFrom-Json
    $first = $planJson.objects | Select-Object -First 1
    $firstTarget = Join-Path $targetRoot ([string]$first.object_key).Replace('/', [IO.Path]::DirectorySeparatorChar)
    Add-Content -LiteralPath $firstTarget -Value 'drift' -NoNewline
    & python $pythonTool rollback --plan $planPath --ledger $ledgerPath --target-root $targetRoot 2>$null | Out-Null
    Assert-Contract ($LASTEXITCODE -ne 0) 'Rollback must fail closed when an exact object hash drifts.'
    Copy-Item -LiteralPath ([string]$first.source_path) -Destination $firstTarget -Force
    $rollback = (Invoke-Publisher @('rollback', '--plan', $planPath, '--ledger', $ledgerPath, '--target-root', $targetRoot) | Select-Object -Last 1) | ConvertFrom-Json
    Assert-Contract ($rollback.rolled_back -eq 3) 'Exact rollback did not remove all created objects.'
    Assert-Contract (@(Get-ChildItem -LiteralPath $targetRoot -Recurse -File -ErrorAction SilentlyContinue).Count -eq 0) 'Rollback left published files.'

    $bad = Get-Content -LiteralPath $manifest -Raw | ConvertFrom-Json
    $bad.assets[0].variants[0].object_key = '../escape'
    $badPath = Join-Path $tempRoot 'bad-manifest.json'
    $bad | ConvertTo-Json -Depth 12 | Set-Content -LiteralPath $badPath -Encoding utf8
    & python $pythonTool validate --manifest $badPath 2>$null | Out-Null
    Assert-Contract ($LASTEXITCODE -ne 0) 'Traversal object key must fail validation.'

    $signing = (Invoke-Publisher @('signing-fixture') | Select-Object -Last 1) | ConvertFrom-Json
    Assert-Contract ($signing.authorization_sha256 -eq 'b2f16ca448d73d8da2d21145c061e8a4d4eb2015939b41b0b71ff157fd42db77') 'R2 SigV4 fixture drifted.'

    $composeArgs = @('--env-file', $envFile, '-f', 'compose.yml')
    if ($Platform -eq 'amd64') { $composeArgs += @('-f', 'infra/amd/compose.platform.yml') }
    elseif ($Platform -eq 'arm64') { $composeArgs += @('-f', 'infra/arm/compose.platform.yml') }
    $localStatus = docker compose @composeArgs --profile tools run --rm -e APER_MEDIA_DRIVER=local -e APER_MEDIA_PUBLIC_BASE_URL=https://media.example.test wp-cli aper media status
    $local = ($localStatus | Select-Object -Last 1) | ConvertFrom-Json
    Assert-Contract ($local.driver -eq 'local' -and $local.ready) 'Local runtime driver status failed.'
    $r2BadStatus = docker compose @composeArgs --profile tools run --rm -e APER_MEDIA_DRIVER=r2 -e APER_MEDIA_PUBLIC_BASE_URL=https://preview.r2.dev wp-cli aper media status
    $r2Bad = ($r2BadStatus | Select-Object -Last 1) | ConvertFrom-Json
    Assert-Contract ($r2Bad.driver -eq 'r2' -and -not $r2Bad.ready -and $r2Bad.native_url_fallback) 'r2.dev must fail closed.'
    $invalidDriverStatus = docker compose @composeArgs --profile tools run --rm -e APER_MEDIA_DRIVER=typo -e APER_MEDIA_PUBLIC_BASE_URL=https://media.example.test wp-cli aper media status
    $invalidDriver = ($invalidDriverStatus | Select-Object -Last 1) | ConvertFrom-Json
    Assert-Contract ($invalidDriver.driver -eq 'typo' -and -not $invalidDriver.ready -and $invalidDriver.native_url_fallback) 'Unknown media driver must fail closed.'
    $r2PathStatus = docker compose @composeArgs --profile tools run --rm -e APER_MEDIA_DRIVER=r2 -e APER_MEDIA_PUBLIC_BASE_URL=https://media.example.test/prefix wp-cli aper media status
    $r2Path = ($r2PathStatus | Select-Object -Last 1) | ConvertFrom-Json
    Assert-Contract (-not $r2Path.ready -and $r2Path.native_url_fallback) 'R2 public base URL path must fail closed.'
    $resolved = docker compose @composeArgs --profile tools run --rm -e APER_MEDIA_DRIVER=r2 -e APER_MEDIA_PUBLIC_BASE_URL=https://media.example.test wp-cli aper media resolve fixtures/aa/hash/file.jpg --native=https://native.example.test/file.jpg
    Assert-Contract (($resolved | Select-Object -Last 1) -eq 'https://media.example.test/fixtures/aa/hash/file.jpg') 'R2 Custom Domain URL resolution failed.'
    $attachmentEval = '$ids=get_posts(array("post_type"=>"attachment","post_status"=>"any","fields"=>"ids","posts_per_page"=>1,"meta_key"=>"_aper_asset_id","meta_value"=>"70f776cd4c2e2c9d038ad1403ab09dae136c614abf1b90a2b63b96af80be1cf0")); echo wp_get_attachment_url((int)$ids[0]);'
    $attachmentUrl = docker compose @composeArgs --profile tools run --rm -e APER_MEDIA_DRIVER=r2 -e APER_MEDIA_PUBLIC_BASE_URL=https://media.example.test wp-cli eval $attachmentEval
    Assert-Contract (($attachmentUrl | Select-Object -Last 1) -eq 'https://media.example.test/fixtures/70/f7/70f776cd4c2e2c9d038ad1403ab09dae136c614abf1b90a2b63b96af80be1cf0/original.svg') 'Attachment URL filter did not resolve the canonical storage key.'

    [pscustomobject]@{
        platform = $Platform
        manifest_schema = $validation.schema
        objects = 3
        local_create_reuse_reconcile_rollback = $true
        rollback_hash_drift_fail_closed = $true
        r2_signing_fixture = $signing.authorization_sha256
        r2_dev_rejected = $true
        production_writes = 0
    } | ConvertTo-Json
    Write-Host "MEDIA PUBLISH SMOKE PASSED ($Platform)"
}
finally {
    Pop-Location
    if (Test-Path -LiteralPath $tempRoot) {
        $resolved = (Resolve-Path -LiteralPath $tempRoot -ErrorAction Stop).Path
        $expectedPrefix = Join-Path ([IO.Path]::GetTempPath()) 'apersite-p3-006e-'
        $item = Get-Item -LiteralPath $resolved -Force
        if (-not $resolved.StartsWith($expectedPrefix, [StringComparison]::OrdinalIgnoreCase) -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) {
            throw "Refusing unsafe temp cleanup: $resolved"
        }
        Remove-Item -LiteralPath $resolved -Recurse -Force -ErrorAction Stop
    }
}
