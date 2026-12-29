[CmdletBinding()]
param(
    [ValidateSet('local', 'amd64', 'arm64')]
    [string]$Platform = 'local'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$envFile = Join-Path $repoRoot '.env'
$pluginBootstrap = Join-Path $repoRoot 'app/wp-content/plugins/apersite-core/apersite-core.php'
$versionMatch = [regex]::Match((Get-Content -LiteralPath $pluginBootstrap -Raw), "define\('APERSITE_CORE_VERSION',\s*'([^']+)'\)")
if (-not $versionMatch.Success) { throw 'Unable to read the expected core plugin version.' }
$expectedCoreVersion = $versionMatch.Groups[1].Value

Push-Location $repoRoot
try {
    if (-not (Test-Path -LiteralPath $envFile)) {
        throw 'Missing .env. Run scripts/bootstrap-local.ps1 first.'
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

    if ($Platform -ne 'local') {
        $expectedArchitecture = $Platform
        foreach ($service in @('db', 'wordpress', 'nginx')) {
            $probe = @(docker compose @composeArgs exec -T $service uname -m)
            if ($LASTEXITCODE -ne 0 -or $probe.Count -eq 0) { throw "Unable to probe runtime architecture: $service" }
            $architecture = ([string]$probe[-1]).Trim().ToLowerInvariant()
            if ($architecture -in @('x86_64', 'x86-64')) { $architecture = 'amd64' }
            elseif ($architecture -in @('aarch64', 'arm64v8')) { $architecture = 'arm64' }
            if ($architecture -ne $expectedArchitecture) {
                throw "$service uses $architecture, expected $expectedArchitecture."
            }
        }
    }

    $health = Invoke-WebRequest -Uri "http://127.0.0.1:$httpPort/healthz" -TimeoutSec 10
    $healthBody = if ($health.Content -is [byte[]]) {
        [System.Text.Encoding]::UTF8.GetString($health.Content)
    }
    else {
        [string]$health.Content
    }
    if ($health.StatusCode -ne 200 -or $healthBody.Trim() -ne 'ok') {
        throw 'Nginx health response did not match the contract.'
    }

    $page = Invoke-WebRequest -Uri "http://127.0.0.1:$httpPort/" -TimeoutSec 15
    $pageBody = if ($page.Content -is [byte[]]) {
        [System.Text.Encoding]::UTF8.GetString($page.Content)
    }
    else {
        [string]$page.Content
    }
    if ($page.StatusCode -ne 200 -or $pageBody -notmatch 'data-apersite-home') {
        throw 'WordPress page did not render the expected G3 homepage marker.'
    }

    $pluginStatus = docker compose @composeArgs --profile tools run --rm wp-cli plugin get apersite-core --field=status
    if ($LASTEXITCODE -ne 0 -or $pluginStatus.Trim() -ne 'active') {
        throw 'apersite-core is not active.'
    }
    $themeStatus = docker compose @composeArgs --profile tools run --rm wp-cli theme get apersite-theme --field=status
    if ($LASTEXITCODE -ne 0 -or $themeStatus.Trim() -ne 'active') {
        throw 'apersite-theme is not active.'
    }
    $coreVersion = docker compose @composeArgs --profile tools run --rm wp-cli option get apersite_core_version
    if ($LASTEXITCODE -ne 0 -or $coreVersion.Trim() -ne $expectedCoreVersion) {
        throw 'apersite-core version readback failed.'
    }
    $schemaStatus = docker compose @composeArgs --profile tools run --rm wp-cli aper schema status
    if ($LASTEXITCODE -ne 0) {
        throw 'apersite-core schema status failed.'
    }
    $schema = $schemaStatus | ConvertFrom-Json
    if ($schema.installed_version -ne '1.0.0' -or -not $schema.audit_table_exists) {
        throw 'apersite-core schema readback failed.'
    }
    $uploadScript = '$upload = wp_upload_dir(); if (! empty($upload["error"])) { fwrite(STDERR, $upload["error"]); exit(1); } echo "writable";'
    $uploadStatus = docker compose @composeArgs --profile tools run --rm wp-cli eval $uploadScript
    if ($LASTEXITCODE -ne 0 -or $uploadStatus.Trim() -ne 'writable') {
        throw 'WordPress uploads path is not writable by the shared runtime identity.'
    }

    [pscustomobject]@{
        platform = $Platform
        web = "http://127.0.0.1:$httpPort/"
        health = 'ok'
        plugin = $pluginStatus.Trim()
        theme = $themeStatus.Trim()
        core_version = $coreVersion.Trim()
        schema_version = $schema.installed_version
        uploads = $uploadStatus.Trim()
    } | ConvertTo-Json
    Write-Host 'SMOKE PASSED'
}
finally {
    Pop-Location
}
