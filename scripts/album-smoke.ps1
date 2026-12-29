[CmdletBinding()]
param(
    [ValidateSet('local', 'amd64')]
    [string]$Platform = 'local'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$envFile = Join-Path $repoRoot '.env'
$fixtureSha = '2acc94b8ac7df9a62ad3d3c109fadab796528b38ed7d2dbb5b18180a5242a979'
$imageAsset = '70f776cd4c2e2c9d038ad1403ab09dae136c614abf1b90a2b63b96af80be1cf0'
$videoAsset = '2ad90679aa8f34593e94fe6475aba17f09b2056e7d9256fe0a9b02029145f253'

if (-not (Test-Path -LiteralPath $envFile -PathType Leaf)) {
    throw 'Missing .env. Run scripts/bootstrap-local.ps1 first.'
}

Push-Location $repoRoot
try {
    $portLine = Get-Content -LiteralPath $envFile | Where-Object { $_ -match '^APER_HTTP_PORT=' } | Select-Object -First 1
    $httpPort = if ($portLine) { $portLine.Substring('APER_HTTP_PORT='.Length) } else { '8080' }
    $composeArgs = @('--env-file', $envFile, '-f', 'compose.yml')
    if ($Platform -eq 'amd64') {
        $composeArgs += @('-f', 'infra/amd/compose.platform.yml')
    }

    $fixtureOutput = docker compose @composeArgs --profile tools run --rm wp-cli aper fixture load --file=/workspace/tests/fixtures/g2-content-fixture.json
    if ($LASTEXITCODE -ne 0) {
        throw 'Canonical G2 fixture load failed.'
    }
    $fixture = ($fixtureOutput | Select-Object -Last 1) | ConvertFrom-Json
    if (-not $fixture.verified -or $fixture.fixture_sha256 -ne $fixtureSha) {
        throw 'Canonical G2 fixture readback failed.'
    }

    $visualOutput = docker compose @composeArgs --profile tools run --rm wp-cli eval-file /workspace/tests/fixtures/homepage-visual-setup.php
    if ($LASTEXITCODE -ne 0) {
        throw 'Local visual fixture setup failed.'
    }
    $visual = ($visualOutput | Select-Object -Last 1) | ConvertFrom-Json
    if ($visual.environment -ne 'local' -or -not $visual.installed.'fixture-video') {
        throw 'Video visual fixture readback failed.'
    }

    # The local bootstrap intentionally leaves WordPress on its default plain
    # permalink mode; use the canonical query form instead of assuming a
    # production rewrite structure that is not frozen yet.
    $albumUrl = "http://127.0.0.1:$httpPort/?album=fixture-album"
    $page = Invoke-WebRequest -Uri $albumUrl -TimeoutSec 15
    $body = [string] $page.Content
    if ($page.StatusCode -ne 200 -or $body -notmatch 'data-album-page') {
        throw 'Album marker or HTTP status failed.'
    }
    if ([regex]::Matches($body, 'data-album-card').Count -ne 2 -or [regex]::Matches($body, 'data-viewer-slide').Count -ne 2) {
        throw 'Album fixture must render exactly two ordered cards and viewer slides.'
    }
    if ($body.IndexOf($imageAsset, [StringComparison]::Ordinal) -lt 0 -or $body.IndexOf($videoAsset, [StringComparison]::Ordinal) -lt 0) {
        throw 'Album asset IDs are missing.'
    }
    if ($body.IndexOf($imageAsset, [StringComparison]::Ordinal) -gt $body.IndexOf($videoAsset, [StringComparison]::Ordinal)) {
        throw 'Album card order does not match the canonical manifest.'
    }
    foreach ($marker in @(
        'role="dialog"',
        'aria-modal="true"',
        'data-viewer-close',
        'data-viewer-autoplay',
        'data-viewer-fullscreen',
        'data-media-type="image"',
        'data-media-type="video"',
        'data-video',
        'preload="none"'
    )) {
        if (-not $body.Contains($marker)) {
            throw "Album contract marker is missing: $marker"
        }
    }

    $videoTag = [regex]::Match($body, '<video\b[^>]*>').Value
    if ($videoTag -eq '' -or $videoTag -notmatch '\bdata-src="[^"]+"' -or $videoTag -match '(?<!data-)\bsrc="') {
        throw 'Video must expose data-src without eagerly setting src.'
    }

    $assetPattern = 'https?://[^"'']+/wp-content/themes/apersite-theme/assets/js/album-viewer\.js\?ver=[^"'']+'
    $assetMatch = [regex]::Match($body, $assetPattern)
    if (-not $assetMatch.Success) {
        throw 'Album viewer asset is missing.'
    }
    $assetResponse = Invoke-WebRequest -Uri $assetMatch.Value -TimeoutSec 15
    if ($assetResponse.StatusCode -ne 200) {
        throw 'Album viewer asset request failed.'
    }

    $mediaUrls = [regex]::Matches($body, '(?:src|poster|data-src)="([^"]+/wp-content/uploads/[^"]+)"') |
        ForEach-Object { [System.Net.WebUtility]::HtmlDecode($_.Groups[1].Value) } |
        Select-Object -Unique
    if (@($mediaUrls).Count -lt 3) {
        throw 'Expected image, video poster and video fixture URLs.'
    }
    foreach ($mediaUrl in $mediaUrls) {
        $mediaResponse = Invoke-WebRequest -Uri $mediaUrl -TimeoutSec 15
        if ($mediaResponse.StatusCode -ne 200) {
            throw "Album media request failed: $mediaUrl"
        }
    }

    [pscustomobject]@{
        platform = $Platform
        url = $albumUrl
        fixture_sha256 = $fixture.fixture_sha256
        cards = [regex]::Matches($body, 'data-album-card').Count
        slides = [regex]::Matches($body, 'data-viewer-slide').Count
        media_requests = @($mediaUrls).Count
        video_lazy_source = $true
        production_writes = 0
    } | ConvertTo-Json
    Write-Host "ALBUM SMOKE PASSED ($Platform)"
}
finally {
    Pop-Location
}
