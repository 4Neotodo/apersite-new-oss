[CmdletBinding()]
param(
    [ValidateSet('local', 'amd64', 'arm64')]
    [string]$Platform = 'local'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$envFile = Join-Path $repoRoot '.env'

Push-Location $repoRoot
try {
    if (-not (Test-Path -LiteralPath $envFile)) {
        Copy-Item -LiteralPath '.env.example' -Destination $envFile
        Write-Host 'Created local .env from .env.example.'
    }
    $portLine = Get-Content -LiteralPath $envFile | Where-Object { $_ -match '^APER_HTTP_PORT=' } | Select-Object -First 1
    $httpPort = if ($portLine) { $portLine.Substring('APER_HTTP_PORT='.Length) } else { '8080' }
    $composeArgs = @('--env-file', $envFile, '-f', 'compose.yml')
    if ($Platform -eq 'amd64') {
        $composeArgs += @('-f', 'infra/amd/compose.platform.yml')
    }
    elseif ($Platform -eq 'arm64') {
        $composeArgs += @('-f', 'infra/arm/compose.platform.yml')
    }

    docker info --format '{{.ServerVersion}}' | Out-Null
    if ($LASTEXITCODE -ne 0) {
        throw 'Docker daemon is unavailable.'
    }

    docker compose @composeArgs up -d db wordpress nginx
    if ($LASTEXITCODE -ne 0) {
        throw "docker compose up failed with exit code $LASTEXITCODE."
    }

    $ready = $false
    for ($attempt = 1; $attempt -le 60; $attempt++) {
        try {
            $response = Invoke-WebRequest -Uri "http://127.0.0.1:$httpPort/healthz" -TimeoutSec 2
            if ($response.StatusCode -eq 200) {
                $ready = $true
                break
            }
        }
        catch {
            Start-Sleep -Seconds 2
        }
    }
    if (-not $ready) {
        docker compose @composeArgs ps
        throw 'Local Nginx health endpoint did not become ready in 120 seconds.'
    }

    $install = @'
set -eu
if ! wp core is-installed; then
  wp core install --url="$WP_HOME" --title="$WP_SITE_TITLE" --admin_user="$WP_ADMIN_USER" --admin_password="$WP_ADMIN_PASSWORD" --admin_email="$WP_ADMIN_EMAIL" --skip-email
fi
wp plugin activate apersite-core
wp aper schema migrate
wp theme activate apersite-theme
wp option get apersite_core_version
'@
    docker compose @composeArgs --profile tools run --rm --entrypoint sh wp-cli -lc $install
    if ($LASTEXITCODE -ne 0) {
        throw "WordPress initialization failed with exit code $LASTEXITCODE."
    }

    Write-Host "LOCAL BOOTSTRAP PASSED ($Platform)"
}
finally {
    Pop-Location
}
