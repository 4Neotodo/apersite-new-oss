[CmdletBinding()]
param([switch]$Runtime)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$envFile = Join-Path $repoRoot '.env.example'
$composeFile = Join-Path $repoRoot 'compose.yml'

function Invoke-Checked {
    param([string]$Label, [scriptblock]$Command)
    & $Command
    if ($LASTEXITCODE -ne 0) {
        throw "$Label failed with exit code $LASTEXITCODE."
    }
    Write-Host "PASS $Label"
}

Push-Location $repoRoot
try {
    Invoke-Checked 'compose-default' {
        docker compose --env-file $envFile -f $composeFile config --quiet
    }
    Invoke-Checked 'compose-linux-amd64' {
        docker compose --env-file $envFile -f $composeFile -f 'infra/amd/compose.platform.yml' config --quiet
    }
    Invoke-Checked 'compose-linux-arm64' {
        docker compose --env-file $envFile -f $composeFile -f 'infra/arm/compose.platform.yml' config --quiet
    }

    $jsonFiles = @(rg --files -g '*.json')
    foreach ($jsonFile in $jsonFiles) {
        Get-Content -LiteralPath $jsonFile -Raw | ConvertFrom-Json | Out-Null
    }
    Write-Host "PASS json-parse ($($jsonFiles.Count) files)"

    $releaseTemplate = Get-Content -LiteralPath 'infra/release/release-manifest.template.json' -Raw | ConvertFrom-Json
    if (
        $releaseTemplate.manifest_schema -ne 'apersite-release/1.0' -or
        @($releaseTemplate.platforms.PSObject.Properties.Name | Sort-Object) -join ',' -ne 'linux/amd64,linux/arm64' -or
        @($releaseTemplate.boundaries.PSObject.Properties.Value | Where-Object { $_ -ne 0 }).Count -ne 0
    ) {
        throw 'Release manifest v1 template contract is invalid.'
    }
    Write-Host 'PASS release-manifest-template-v1'

    $g5ContractValidation = & python 'tools/deployment/g5_contract.py' validate --contract 'infra/deployment/g5-environment-contract.example.json'
    $g5ContractResult = $g5ContractValidation | Select-Object -Last 1 | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or $g5ContractResult.status -ne 'BLOCKED' -or $g5ContractResult.remote_write_gate -ne 'CLOSED_PENDING_P3_003B_REPORT') {
        throw 'G5 blocked environment contract validation failed.'
    }
    Write-Host 'PASS g5-environment-contract-v1 (remote gate closed)'

    Invoke-Checked 'g5-contract-unit' {
        python -m unittest tools.deployment.test_g5_contract
    }

    Invoke-Checked 'g5-deployment-session-unit' {
        python -m unittest tools.deployment.test_g5_session
    }

    Invoke-Checked 'g5-observation-gate-unit' {
        python -m unittest tools.validation.test_g5_observation
    }

    $manifest = Get-Content -LiteralPath 'tests/fixtures/media-manifest.json' -Raw | ConvertFrom-Json
    $image = @($manifest.assets | Where-Object fixture_ref -eq 'fixture-image')
    $video = @($manifest.assets | Where-Object fixture_ref -eq 'fixture-video')
    if ($image.Count -ne 1 -or $video.Count -ne 1) {
        throw 'Fixture manifest must contain exactly one image and one video placeholder.'
    }
    $imageHash = (Get-FileHash -Algorithm SHA256 -LiteralPath 'tests/fixtures/media/image-placeholder.svg').Hash.ToLowerInvariant()
    if ($imageHash -ne $image[0].source_sha256 -or $imageHash -ne $image[0].asset_id) {
        throw 'Fixture image hash does not match asset_id/source_sha256.'
    }
    $posterHash = (Get-FileHash -Algorithm SHA256 -LiteralPath 'tests/fixtures/media/video-poster-placeholder.svg').Hash.ToLowerInvariant()
    if ($posterHash -ne $video[0].poster_sha256) {
        throw 'Fixture video poster hash does not match poster_sha256.'
    }
    Write-Host 'PASS fixture-hashes (image + video poster)'

    $g2Fixture = Get-Content -LiteralPath 'tests/fixtures/g2-content-fixture.json' -Raw | ConvertFrom-Json
    $g2Assets = @{}
    $g2Refs = @{}
    foreach ($asset in $g2Fixture.media) {
        if ($asset.asset_id -notmatch '^[a-f0-9]{64}$' -or $g2Assets.ContainsKey($asset.asset_id)) {
            throw "Invalid or duplicate G2 asset_id: $($asset.asset_id)"
        }
        if (-not $asset.fixture_ref -or $g2Refs.ContainsKey($asset.fixture_ref)) {
            throw "Invalid or duplicate G2 fixture_ref: $($asset.fixture_ref)"
        }
        $sourcePath = Join-Path 'tests/fixtures' $asset.source_path
        if (-not (Test-Path -LiteralPath $sourcePath -PathType Leaf)) {
            throw "Missing G2 fixture source: $sourcePath"
        }
        $sourceHash = (Get-FileHash -Algorithm SHA256 -LiteralPath $sourcePath).Hash.ToLowerInvariant()
        if ($sourceHash -ne $asset.asset_id -or $sourceHash -ne $asset.source_sha256) {
            throw "G2 fixture source hash mismatch: $($asset.fixture_ref)"
        }
        if ($asset.delivery_sha256 -notmatch '^[a-f0-9]{64}$') {
            throw "Invalid G2 delivery hash: $($asset.fixture_ref)"
        }
        $keySegments = @([string]$asset.storage_key -split '/')
        if (
            -not $asset.storage_key -or
            $asset.storage_key -match '://|\\' -or
            $asset.storage_key.StartsWith('/') -or
            $asset.storage_key -notmatch '^[A-Za-z0-9._/-]+$' -or
            @($keySegments | Where-Object { $_ -in @('', '.', '..') }).Count -gt 0
        ) {
            throw "Invalid G2 storage key: $($asset.fixture_ref)"
        }
        $g2Assets[$asset.asset_id] = $asset
        $g2Refs[$asset.fixture_ref] = $true
    }
    foreach ($asset in $g2Fixture.media) {
        if ($asset.poster_asset_id -and -not $g2Assets.ContainsKey($asset.poster_asset_id)) {
            throw "Unknown G2 poster asset: $($asset.fixture_ref)"
        }
    }
    foreach ($album in $g2Fixture.albums) {
        $ordered = @($album.ordered_asset_ids)
        if (-not $g2Assets.ContainsKey($album.cover_asset_id) -or @($ordered | Select-Object -Unique).Count -ne $ordered.Count) {
            throw "Invalid G2 album cover or duplicate order: $($album.fixture_ref)"
        }
        foreach ($assetId in $ordered) {
            if (-not $g2Assets.ContainsKey($assetId)) {
                throw "Unknown G2 ordered asset: $assetId"
            }
        }
    }
    foreach ($comment in $g2Fixture.comments) {
        if ($comment.scope -eq 'media' -and (-not $comment.asset_id -or -not $g2Assets.ContainsKey($comment.asset_id))) {
            throw "Invalid G2 media comment asset: $($comment.fixture_ref)"
        }
        if ($comment.scope -eq 'site' -and $comment.asset_id) {
            throw "G2 site comment must not contain asset_id: $($comment.fixture_ref)"
        }
        if ($comment.scope -notin @('media', 'site')) {
            throw "Invalid G2 comment scope: $($comment.fixture_ref)"
        }
    }
    Write-Host "PASS g2-fixture-contract ($($g2Fixture.media.Count) media, $($g2Fixture.albums.Count) album, $($g2Fixture.comments.Count) comments)"

    $mediaPublishValidation = & python 'tools/media-publish/media_publish.py' validate --manifest 'tests/fixtures/media-publish-manifest-v1.json'
    if ($LASTEXITCODE -ne 0 -or ($mediaPublishValidation | Select-Object -Last 1 | ConvertFrom-Json).objects -ne 3) {
        throw 'Media publish manifest v1 validation failed.'
    }
    Write-Host 'PASS media-publish-manifest-v1 (3 objects)'

    $migrationValidation = & python 'tools/migration/migration.py' validate --package 'tests/fixtures/migration-v1'
    $migrationResult = $migrationValidation | Select-Object -Last 1 | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0 -or $migrationResult.assets -ne 3 -or $migrationResult.albums -ne 1 -or $migrationResult.routes -ne 2) {
        throw 'Migration package v1 validation failed.'
    }
    Write-Host 'PASS migration-package-v1 (3 assets, 1 album, 2 routes)'

    $forbiddenFiles = @(
        @('wp-config.php', 'app/wordpress', 'app/wp-content/uploads') |
            Where-Object { Test-Path -LiteralPath $_ }
    )
    if ($forbiddenFiles.Count -gt 0) {
        throw "Forbidden runtime paths found: $($forbiddenFiles -join ', ')"
    }
    Write-Host 'PASS forbidden-runtime-paths'

    $secretPatterns = '-----BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY-----|gh[opsu]_[A-Za-z0-9_]{20,}|AKIA[0-9A-Z]{16}'
    & rg --hidden --glob '!.git/**' --glob '!.env' --regexp $secretPatterns .
    if ($LASTEXITCODE -eq 0) {
        throw 'Potential secret material detected.'
    }
    if ($LASTEXITCODE -ne 1) {
        throw "Secret scan failed with exit code $LASTEXITCODE."
    }
    Write-Host 'PASS secret-scan'

    if ($Runtime) {
        Invoke-Checked 'docker-daemon' { docker info --format '{{.ServerVersion}}' }
        Invoke-Checked 'php-lint' {
            docker compose --env-file $envFile --profile tools run --rm --no-deps --entrypoint sh test-tools -lc "find /workspace -type f -name '*.php' -print0 | xargs -0 -n1 php -l"
        }
    }

    $global:LASTEXITCODE = 0
    Write-Host 'QUALITY PASSED'
}
finally {
    Pop-Location
}
