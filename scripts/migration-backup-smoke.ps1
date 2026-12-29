[CmdletBinding()]
param(
    [ValidateSet('local', 'amd64', 'arm64')]
    [string]$Platform = 'local'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$envFile = Join-Path $repoRoot '.env'
$id = [Guid]::NewGuid().ToString('N').ToLowerInvariant()
$tempRoot = Join-Path ([IO.Path]::GetTempPath()) "apersite-p3-006f-$id"
$containerDump = "/tmp/apersite-p3-006f-$id.sql"
$restoreDb = "apersite_restore_$id"
$restoreCreated = $false
$stackStarted = $false

function Assert-Contract {
    param([bool]$Condition, [string]$Message)
    if (-not $Condition) { throw $Message }
}

function Invoke-WpJson {
    param([string[]]$Arguments)
    $output = & docker compose @script:composeArgs --profile tools run --rm wp-cli @Arguments
    if ($LASTEXITCODE -ne 0 -or @($output).Count -eq 0) { throw "WP-CLI failed: $($Arguments -join ' ')" }
    return (@($output)[-1] | ConvertFrom-Json)
}

function Invoke-DbShell {
    param([string]$Command)
    $output = & docker compose @script:composeArgs exec -T db sh -lc $Command
    if ($LASTEXITCODE -ne 0) { throw 'MariaDB shell command failed.' }
    return @($output)
}

function Update-PackageHash {
    param([string]$PackageRoot, [string]$Member)
    $metadataPath = Join-Path $PackageRoot 'package.json'
    $metadata = Get-Content -LiteralPath $metadataPath -Raw | ConvertFrom-Json
    $metadata.files.$Member = (Get-FileHash -Algorithm SHA256 -LiteralPath (Join-Path $PackageRoot $Member)).Hash.ToLowerInvariant()
    $metadata | ConvertTo-Json -Depth 12 | Set-Content -LiteralPath $metadataPath -Encoding UTF8
}

Push-Location $repoRoot
try {
    if (-not (Test-Path -LiteralPath $envFile)) { throw 'Missing .env. Run scripts/bootstrap-local.ps1 first.' }
    New-Item -ItemType Directory -Path $tempRoot -ErrorAction Stop | Out-Null
    $script:composeArgs = @('--env-file', $envFile, '-f', 'compose.yml')
    if ($Platform -eq 'amd64') { $script:composeArgs += @('-f', 'infra/amd/compose.platform.yml') }
    elseif ($Platform -eq 'arm64') { $script:composeArgs += @('-f', 'infra/arm/compose.platform.yml') }

    docker compose @script:composeArgs up -d db wordpress nginx
    if ($LASTEXITCODE -ne 0) { throw 'Unable to start migration/backup smoke stack.' }
    $stackStarted = $true
    $schema = Invoke-WpJson @('aper', 'schema', 'migrate')
    $null = Invoke-WpJson @('aper', 'fixture', 'load', '--file=/workspace/tests/fixtures/g2-content-fixture.json')

    $countSql = 'SELECT (SELECT COUNT(*) FROM wp_posts WHERE post_type=0x616c62756d),(SELECT COUNT(*) FROM wp_posts WHERE post_type=0x6174746163686d656e74),(SELECT COUNT(*) FROM wp_comments WHERE comment_type IN (0x617065725f6d656469615f636f6d6d656e74,0x617065725f736974655f636f6d6d656e74)),(SELECT COUNT(*) FROM wp_aper_comment_audit);'
    $sourceCounts = (@(Invoke-DbShell ('MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot --batch --skip-column-names "$MARIADB_DATABASE" -e ' + "'$countSql'"))[-1]).Trim()
    Assert-Contract ($sourceCounts -match '^\d+\s+\d+\s+\d+\s+\d+$') 'Source database count readback is invalid.'

    $dumpCommand = 'set -eu; umask 077; MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb-dump --single-transaction --skip-comments -uroot "$MARIADB_DATABASE" > ' + "'$containerDump'"
    Invoke-DbShell $dumpCommand | Out-Null
    $dbDump = Join-Path $tempRoot 'database.sql'
    docker compose @script:composeArgs cp "db:$containerDump" $dbDump
    if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $dbDump)) { throw 'Unable to copy logical database dump.' }

    $mediaManifest = Join-Path $tempRoot 'media-manifest.json'
    $configTemplate = Join-Path $tempRoot 'env.example'
    Copy-Item -LiteralPath 'tests/fixtures/media-publish-manifest-v1.json' -Destination $mediaManifest
    Copy-Item -LiteralPath '.env.example' -Destination $configTemplate
    $backupManifest = Join-Path $tempRoot 'backup-manifest.json'
    $gitSha = (git rev-parse HEAD).Trim()
    $backupCreate = & python tools/backup/backup_manifest.py create --db-dump $dbDump --media-manifest $mediaManifest --config-template $configTemplate --git-sha $gitSha --app-version '0.4.0' --schema-version $schema.installed_version --media-manifest-schema 'apersite-media-manifest/1.0' --retention 'restore-drill' --restore-instructions 'Create an isolated empty stack; restore logical SQL; mount exact media keys; migrate schema; reconcile counts, hashes, relationships, routes, and critical pages.' --created-at '2026-08-20T00:00:00Z' --out $backupManifest
    if ($LASTEXITCODE -ne 0) { throw 'Backup manifest creation failed.' }
    $backup = (@($backupCreate)[-1] | ConvertFrom-Json)
    $backupVerify = & python tools/backup/backup_manifest.py verify --manifest $backupManifest
    if ($LASTEXITCODE -ne 0 -or -not ((@($backupVerify)[-1] | ConvertFrom-Json).verified)) { throw 'Backup manifest verification failed.' }
    & python tools/backup/backup_manifest.py create --db-dump $dbDump --media-manifest $mediaManifest --config-template $configTemplate --git-sha $gitSha --app-version '0.4.0' --schema-version $schema.installed_version --media-manifest-schema 'apersite-media-manifest/1.0' --retention 'restore-drill' --restore-instructions 'must refuse overwrite' --out $backupManifest 2>$null | Out-Null
    Assert-Contract ($LASTEXITCODE -ne 0) 'Backup manifest overwrite must be refused.'
    Add-Content -LiteralPath $mediaManifest -Value 'tamper'
    & python tools/backup/backup_manifest.py verify --manifest $backupManifest 2>$null | Out-Null
    Assert-Contract ($LASTEXITCODE -ne 0) 'Backup artifact drift must fail verification.'
    Copy-Item -LiteralPath 'tests/fixtures/media-publish-manifest-v1.json' -Destination $mediaManifest -Force

    $packageRoot = Join-Path $tempRoot 'package'
    Copy-Item -LiteralPath 'tests/fixtures/migration-v1' -Destination $packageRoot -Recurse
    $plan = Join-Path $tempRoot 'migration-plan.json'
    $generatedFixture = Join-Path $packageRoot 'generated-content-fixture.json'
    $planOutput = & python tools/migration/migration.py plan --package $packageRoot --backup $backupManifest --out $plan --fixture-out $generatedFixture
    if ($LASTEXITCODE -ne 0) { throw 'Migration plan generation failed.' }
    $planned = (@($planOutput)[-1] | ConvertFrom-Json)
    $expectedFixture = Join-Path $packageRoot 'expected-content-fixture.json'
    Assert-Contract ((Get-FileHash -Algorithm SHA256 -LiteralPath $generatedFixture).Hash -eq (Get-FileHash -Algorithm SHA256 -LiteralPath $expectedFixture).Hash) 'Generated fixture is not deterministic.'
    $plan2 = Join-Path $tempRoot 'migration-plan-2.json'
    $fixture2 = Join-Path $packageRoot 'generated-content-fixture-2.json'
    & python tools/migration/migration.py plan --package $packageRoot --backup $backupManifest --out $plan2 --fixture-out $fixture2 | Out-Null
    Assert-Contract ($LASTEXITCODE -eq 0 -and (Get-FileHash $plan).Hash -eq (Get-FileHash $plan2).Hash -and (Get-FileHash $generatedFixture).Hash -eq (Get-FileHash $fixture2).Hash) 'Repeated plan/fixture generation drifted.'
    & python tools/migration/migration.py plan --package $packageRoot --backup $backupManifest --out $plan --fixture-out $generatedFixture 2>$null | Out-Null
    Assert-Contract ($LASTEXITCODE -ne 0) 'Migration plan/fixture overwrite must be refused.'

    $badPathRoot = Join-Path $tempRoot 'bad-path'
    Copy-Item -LiteralPath 'tests/fixtures/migration-v1' -Destination $badPathRoot -Recurse
    $badAssets = Join-Path $badPathRoot 'assets.jsonl'
    (Get-Content -LiteralPath $badAssets -Raw).Replace('"source_path":"media/image-placeholder.svg"', '"source_path":"../escape.svg"') | Set-Content -LiteralPath $badAssets -Encoding UTF8 -NoNewline
    Update-PackageHash $badPathRoot 'assets.jsonl'
    & python tools/migration/migration.py validate --package $badPathRoot 2>$null | Out-Null
    Assert-Contract ($LASTEXITCODE -ne 0) 'Migration source traversal must fail validation.'

    $badOrderRoot = Join-Path $tempRoot 'bad-order'
    Copy-Item -LiteralPath 'tests/fixtures/migration-v1' -Destination $badOrderRoot -Recurse
    $badAlbumPath = Join-Path $badOrderRoot 'albums.jsonl'
    $badAlbum = Get-Content -LiteralPath $badAlbumPath -Raw | ConvertFrom-Json
    $badAlbum.ordered_asset_ids = @($badAlbum.ordered_asset_ids[0], $badAlbum.ordered_asset_ids[0])
    $badAlbum | ConvertTo-Json -Compress -Depth 12 | Set-Content -LiteralPath $badAlbumPath -Encoding UTF8
    Update-PackageHash $badOrderRoot 'albums.jsonl'
    & python tools/migration/migration.py validate --package $badOrderRoot 2>$null | Out-Null
    Assert-Contract ($LASTEXITCODE -ne 0) 'Duplicate album order must fail validation.'

    $badRouteRoot = Join-Path $tempRoot 'bad-route'
    Copy-Item -LiteralPath 'tests/fixtures/migration-v1' -Destination $badRouteRoot -Recurse
    $badRoutes = Join-Path $badRouteRoot 'routes.csv'
    (Get-Content -LiteralPath $badRoutes -Raw).Replace('/legacy/migration-fixture-album/', '/legacy/%2e%2e/escape/') | Set-Content -LiteralPath $badRoutes -Encoding UTF8 -NoNewline
    Update-PackageHash $badRouteRoot 'routes.csv'
    & python tools/migration/migration.py validate --package $badRouteRoot 2>$null | Out-Null
    Assert-Contract ($LASTEXITCODE -ne 0) 'Route traversal must fail validation.'

    $fixturePath = '/workspace/tests/fixtures/migration-v1/expected-content-fixture.json'
    $firstLoad = Invoke-WpJson @('aper', 'fixture', 'load', "--file=$fixturePath")
    $secondLoad = Invoke-WpJson @('aper', 'fixture', 'load', "--file=$fixturePath")
    Assert-Contract ($firstLoad.verified -and $secondLoad.verified -and $secondLoad.media -eq 3 -and $secondLoad.albums -eq 1 -and $secondLoad.comments -eq 0 -and $firstLoad.fixture_sha256 -eq $secondLoad.fixture_sha256) 'Migration fixture apply is not idempotent.'
    $observedPath = Join-Path $tempRoot 'observed.json'
    $secondLoad | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath $observedPath -Encoding UTF8
    $reconcileOutput = & python tools/migration/migration.py reconcile --plan $plan --fixture $expectedFixture --observed $observedPath
    if ($LASTEXITCODE -ne 0) { throw 'Migration reconcile failed.' }
    $reconciled = (@($reconcileOutput)[-1] | ConvertFrom-Json)
    $badObservedPath = Join-Path $tempRoot 'observed-bad.json'
    $badObserved = $secondLoad | ConvertTo-Json -Depth 8 | ConvertFrom-Json
    $badObserved.media = 4
    $badObserved | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath $badObservedPath -Encoding UTF8
    & python tools/migration/migration.py reconcile --plan $plan --fixture $expectedFixture --observed $badObservedPath 2>$null | Out-Null
    Assert-Contract ($LASTEXITCODE -ne 0) 'Observed count drift must fail reconcile.'

    $createSql = "CREATE DATABASE ``$restoreDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    Invoke-DbShell ('MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot -e ' + "'$createSql'") | Out-Null
    $restoreCreated = $true
    Invoke-DbShell ('MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot ' + "'$restoreDb'" + ' < ' + "'$containerDump'") | Out-Null
    $restoredCounts = (@(Invoke-DbShell ('MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot --batch --skip-column-names ' + "'$restoreDb'" + ' -e ' + "'$countSql'"))[-1]).Trim()
    Assert-Contract ($restoredCounts -eq $sourceCounts) 'Isolated logical restore counts do not match the dump source.'

    [pscustomobject]@{
        platform = $Platform
        package_digest = $planned.package_digest
        assets = $reconciled.assets
        albums = $reconciled.albums
        routes = $reconciled.routes
        repeat_apply_idempotent = $true
        negative_path_order_route_and_count = $true
        backup_manifest_digest = $backup.manifest_digest
        db_dump_sha256 = $backup.db_sha256
        isolated_restore_counts = $restoredCounts
        datadir_copy = 0
        production_writes = 0
    } | ConvertTo-Json
    Write-Host "MIGRATION BACKUP SMOKE PASSED ($Platform)"
}
finally {
    if ($stackStarted -and $restoreCreated -and $restoreDb -match '^apersite_restore_[a-f0-9]{32}$') {
        $dropSql = "DROP DATABASE IF EXISTS ``$restoreDb``;"
        Invoke-DbShell ('MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot -e ' + "'$dropSql'") | Out-Null
    }
    if ($stackStarted -and $containerDump -match '^/tmp/apersite-p3-006f-[a-f0-9]{32}\.sql$') {
        Invoke-DbShell ("rm -f -- '$containerDump'") | Out-Null
    }
    if (Test-Path -LiteralPath $tempRoot) {
        $resolved = (Resolve-Path -LiteralPath $tempRoot -ErrorAction Stop).Path
        $prefix = Join-Path ([IO.Path]::GetTempPath()) 'apersite-p3-006f-'
        $item = Get-Item -LiteralPath $resolved -Force
        if (-not $resolved.StartsWith($prefix, [StringComparison]::OrdinalIgnoreCase) -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw "Refusing unsafe temp cleanup: $resolved" }
        Remove-Item -LiteralPath $resolved -Recurse -Force -ErrorAction Stop
    }
    Pop-Location
}
