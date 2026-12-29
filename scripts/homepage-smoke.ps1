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
    if (-not $fixture.verified -or $fixture.fixture_sha256 -ne '2acc94b8ac7df9a62ad3d3c109fadab796528b38ed7d2dbb5b18180a5242a979') {
        throw 'Canonical G2 fixture readback failed.'
    }

    $visualOutput = docker compose @composeArgs --profile tools run --rm wp-cli eval-file /workspace/tests/fixtures/homepage-visual-setup.php
    if ($LASTEXITCODE -ne 0) {
        throw 'Local homepage visual fixture setup failed.'
    }
    $visual = ($visualOutput | Select-Object -Last 1) | ConvertFrom-Json
    if ($visual.environment -ne 'local' -or @($visual.album_ids).Count -ne 2) {
        throw 'Homepage visual fixture readback failed.'
    }

    $homeUrl = "http://127.0.0.1:$httpPort/"
    $page = Invoke-WebRequest -Uri $homeUrl -TimeoutSec 15
    $body = [string] $page.Content
    if ($page.StatusCode -ne 200 -or $body -notmatch 'data-apersite-home') {
        throw 'Homepage marker or HTTP status failed.'
    }
    if ([regex]::Matches($body, 'data-home-slide').Count -lt 3) {
        throw 'Homepage requires at least three synthetic slides for interaction smoke.'
    }
    foreach ($marker in @(
        'data-primary-nav',
        'data-nav-toggle',
        'data-gallery-previous',
        'data-gallery-next',
        'data-gallery-autoplay',
        'data-gallery-fullscreen',
        'aria-roledescription="carousel"',
        '>说两句<'
    )) {
        if (-not $body.Contains($marker)) {
            throw "Homepage contract marker is missing: $marker"
        }
    }
    if ($body -match 'cdn\.jsdelivr\.net|\?attachment_id=') {
        throw 'Homepage contains a forbidden CDN or attachment-page media fallback.'
    }

    $imageMatch = [regex]::Match($body, '<img[^>]+src="([^"]+/wp-content/uploads/[^"]+)"')
    if (-not $imageMatch.Success) {
        throw 'Homepage did not render a standard uploads image URL.'
    }
    $imageUrl = [System.Net.WebUtility]::HtmlDecode($imageMatch.Groups[1].Value)
    $image = Invoke-WebRequest -Uri $imageUrl -TimeoutSec 15
    if ($image.StatusCode -ne 200 -or $image.Headers['Content-Type'] -notmatch '^image/') {
        throw 'Homepage media request failed.'
    }

    foreach ($assetPattern in @(
        'https?://[^"'']+/wp-content/themes/apersite-theme/assets/js/navigation\.js\?ver=[^"'']+',
        'https?://[^"'']+/wp-content/themes/apersite-theme/assets/js/homepage\.js\?ver=[^"'']+',
        'https?://[^"'']+/wp-content/themes/apersite-theme/assets/styles/visual-tokens\.css\?ver=[^"'']+'
    )) {
        $assetMatch = [regex]::Match($body, $assetPattern)
        if (-not $assetMatch.Success) {
            throw "Expected theme asset is missing: $assetPattern"
        }
        $asset = Invoke-WebRequest -Uri $assetMatch.Value -TimeoutSec 15
        if ($asset.StatusCode -ne 200) {
            throw "Theme asset request failed: $($assetMatch.Value)"
        }
    }

    [pscustomobject]@{
        platform = $Platform
        url = $homeUrl
        fixture_sha256 = $fixture.fixture_sha256
        visual_fixture_id = $visual.visual_fixture_id
        slides = [regex]::Matches($body, 'data-home-slide').Count
        media_status = $image.StatusCode
        media_type = [string] $image.Headers['Content-Type']
        production_writes = 0
    } | ConvertTo-Json
    Write-Host "HOMEPAGE SMOKE PASSED ($Platform)"
}
finally {
    Pop-Location
}
