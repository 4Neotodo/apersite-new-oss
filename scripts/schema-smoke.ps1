[CmdletBinding()]
param(
    [ValidateSet('local', 'amd64', 'arm64')]
    [string]$Platform = 'local'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$envFile = Join-Path $repoRoot '.env'
$fixturePath = '/workspace/tests/fixtures/g2-content-fixture.json'

function Invoke-WpCli {
    param(
        [string]$Label,
        [string[]]$WpArguments
    )

    $output = & docker compose @script:composeArgs --profile tools run --rm wp-cli @WpArguments
    if ($LASTEXITCODE -ne 0) {
        throw "$Label failed with exit code $LASTEXITCODE."
    }

    return @($output)
}

function Invoke-WpJson {
    param(
        [string]$Label,
        [string[]]$WpArguments
    )

    $lines = @(Invoke-WpCli -Label $Label -WpArguments $WpArguments)
    if ($lines.Count -eq 0) {
        throw "$Label returned no JSON."
    }

    try {
        return $lines[-1] | ConvertFrom-Json
    }
    catch {
        throw "$Label returned invalid JSON: $($lines[-1])"
    }
}

Push-Location $repoRoot
try {
    if (-not (Test-Path -LiteralPath $envFile)) {
        throw 'Missing .env. Run scripts/bootstrap-local.ps1 first.'
    }

    $script:composeArgs = @('--env-file', $envFile, '-f', 'compose.yml')
    if ($Platform -eq 'amd64') {
        $script:composeArgs += @('-f', 'infra/amd/compose.platform.yml')
    }
    elseif ($Platform -eq 'arm64') {
        $script:composeArgs += @('-f', 'infra/arm/compose.platform.yml')
    }

    docker compose @script:composeArgs up -d db wordpress nginx
    if ($LASTEXITCODE -ne 0) {
        throw 'Unable to start the local schema test stack.'
    }

    $originalTheme = (@(Invoke-WpCli -Label 'read-active-theme' -WpArguments @('option', 'get', 'stylesheet')))[-1].Trim()
    $auditId = 0
    try {
        $firstMigration = Invoke-WpJson -Label 'schema-migrate-first' -WpArguments @('aper', 'schema', 'migrate')
        $secondMigration = Invoke-WpJson -Label 'schema-migrate-second' -WpArguments @('aper', 'schema', 'migrate')
        if (
            $firstMigration.installed_version -ne '1.0.0' -or
            -not $firstMigration.audit_table_exists -or
            $firstMigration.applied_migrations.Count -ne 1 -or
            ($firstMigration.applied_migrations -join ',') -ne ($secondMigration.applied_migrations -join ',')
        ) {
            throw 'Schema migration is not idempotent.'
        }

        $validatorEval = @'
$valid = str_repeat("a", 64);
echo wp_json_encode(array(
    "valid_asset" => \Apersite\Core\Support\Validator::assetId($valid),
    "invalid_asset" => \Apersite\Core\Support\Validator::assetId("not-a-hash"),
    "valid_order" => \Apersite\Core\Support\Validator::canonicalAssetList(array($valid)),
    "duplicate_order" => \Apersite\Core\Support\Validator::canonicalAssetList(array($valid, $valid)),
    "valid_key" => \Apersite\Core\Support\Validator::storageKey("fixtures/aa/original.svg"),
    "traversal_key" => \Apersite\Core\Support\Validator::storageKey("fixtures/../secret"),
    "provider_url" => \Apersite\Core\Support\Validator::storageKey("https://provider.example/object")
));
'@
        $validator = Invoke-WpJson -Label 'validator-negative-cases' -WpArguments @('eval', $validatorEval)
        if (
            $validator.valid_asset -ne ('a' * 64) -or
            $validator.invalid_asset -ne '' -or
            $validator.valid_order -ne ('["' + ('a' * 64) + '"]') -or
            $validator.duplicate_order -ne '' -or
            $validator.valid_key -ne 'fixtures/aa/original.svg' -or
            $validator.traversal_key -ne '' -or
            $validator.provider_url -ne ''
        ) {
            throw 'Content model validator negative cases failed.'
        }

        $firstLoad = Invoke-WpJson -Label 'fixture-load-first' -WpArguments @('aper', 'fixture', 'load', "--file=$fixturePath")
        $secondLoad = Invoke-WpJson -Label 'fixture-load-second' -WpArguments @('aper', 'fixture', 'load', "--file=$fixturePath")
        if (
            -not $firstLoad.verified -or
            -not $secondLoad.verified -or
            $secondLoad.media -ne 3 -or
            $secondLoad.albums -ne 1 -or
            $secondLoad.comments -ne 3 -or
            $firstLoad.fixture_sha256 -ne $secondLoad.fixture_sha256
        ) {
            throw 'Fixture load is not deterministic and idempotent.'
        }

        Invoke-WpCli -Label 'activate-non-project-theme' -WpArguments @('theme', 'activate', 'twentytwentyfive') | Out-Null
        $albumType = (@(Invoke-WpCli -Label 'album-post-type' -WpArguments @('post-type', 'get', 'album', '--field=name')))[-1].Trim()
        $regionTaxonomy = (@(Invoke-WpCli -Label 'region-taxonomy' -WpArguments @('taxonomy', 'get', 'region', '--field=name')))[-1].Trim()
        $topicTaxonomy = (@(Invoke-WpCli -Label 'topic-taxonomy' -WpArguments @('taxonomy', 'get', 'album_category', '--field=name')))[-1].Trim()
        $themeVerify = Invoke-WpJson -Label 'fixture-verify-other-theme' -WpArguments @('aper', 'fixture', 'verify', "--file=$fixturePath")
        if ($albumType -ne 'album' -or $regionTaxonomy -ne 'region' -or $topicTaxonomy -ne 'album_category' -or -not $themeVerify.verified) {
            throw 'Content model or fixture disappeared after switching themes.'
        }

        $insertAudit = @'
global $wpdb;
$table = \Apersite\Core\Schema\Migrator::tableName();
$wpdb->insert($table, array(
    "comment_id" => 1,
    "action" => "schema-smoke",
    "before_status" => "visible",
    "after_status" => "visible",
    "reason" => "rollback fail-closed test",
    "actor_type" => "test",
    "actor_id" => null,
    "plan_id" => "p3-g2-schema-smoke",
    "occurred_at_gmt" => gmdate("Y-m-d H:i:s"),
    "details_json" => "{}"
));
echo (int) $wpdb->insert_id;
'@
        $auditId = [int](@(Invoke-WpCli -Label 'insert-audit-sentinel' -WpArguments @('eval', $insertAudit)))[-1]
        if ($auditId -le 0) {
            throw 'Unable to create the rollback fail-closed sentinel.'
        }

        $rollbackBlockedOutput = & docker compose @script:composeArgs --profile tools run --rm wp-cli aper schema rollback 2>&1
        if ($LASTEXITCODE -eq 0 -or ($rollbackBlockedOutput -join "`n") -notmatch 'contains rows') {
            throw 'Schema rollback did not fail closed for a non-empty audit table.'
        }

        $deleteAudit = 'global $wpdb; $table = \Apersite\Core\Schema\Migrator::tableName(); echo (int) $wpdb->delete($table, array("audit_id" => ' + $auditId + '), array("%d"));'
        $deleted = [int](@(Invoke-WpCli -Label 'delete-audit-sentinel' -WpArguments @('eval', $deleteAudit)))[-1]
        if ($deleted -ne 1) {
            throw 'Unable to remove the exact schema-smoke audit sentinel.'
        }
        $auditId = 0

        $rollback = Invoke-WpJson -Label 'schema-rollback' -WpArguments @('aper', 'schema', 'rollback')
        if ($rollback.installed_version -ne '0' -or $rollback.audit_table_exists -or $rollback.applied_migrations.Count -ne 0) {
            throw 'Schema rollback state is incorrect.'
        }

        $preserved = Invoke-WpJson -Label 'fixture-verify-after-rollback' -WpArguments @('aper', 'fixture', 'verify', "--file=$fixturePath", '--allow-unmigrated')
        if (-not $preserved.verified -or $preserved.schema_installed) {
            throw 'Rollback did not preserve fixture content or incorrectly retained schema state.'
        }

        $restored = Invoke-WpJson -Label 'schema-restore' -WpArguments @('aper', 'schema', 'migrate')
        $finalVerify = Invoke-WpJson -Label 'fixture-verify-restored' -WpArguments @('aper', 'fixture', 'verify', "--file=$fixturePath")
        if ($restored.installed_version -ne '1.0.0' -or -not $restored.audit_table_exists -or -not $finalVerify.verified) {
            throw 'Schema restore or final fixture verification failed.'
        }

        [pscustomobject]@{
            platform = $Platform
            schema_version = $restored.installed_version
            migration_id = $restored.migration_id
            migration_count = $restored.applied_migrations.Count
            fixture_sha256 = $finalVerify.fixture_sha256
            media = $finalVerify.media
            albums = $finalVerify.albums
            comments = $finalVerify.comments
            alternate_theme = 'twentytwentyfive'
            validator_negative_cases = $true
            rollback_fail_closed = $true
            rollback_preserved_content = $true
            restore_verified = $true
        } | ConvertTo-Json
        Write-Host 'SCHEMA SMOKE PASSED'
    }
    finally {
        if ($auditId -gt 0) {
            $cleanupAudit = 'global $wpdb; $table = \Apersite\Core\Schema\Migrator::tableName(); $wpdb->delete($table, array("audit_id" => ' + $auditId + '), array("%d"));'
            Invoke-WpCli -Label 'cleanup-audit-sentinel' -WpArguments @('eval', $cleanupAudit) | Out-Null
        }
        if ($originalTheme -and $originalTheme -ne 'twentytwentyfive') {
            Invoke-WpCli -Label 'restore-active-theme' -WpArguments @('theme', 'activate', $originalTheme) | Out-Null
        }
    }
}
finally {
    Pop-Location
}
