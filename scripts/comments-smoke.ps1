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
$createdIds = [System.Collections.Generic.List[int]]::new()

function Assert-Contract([bool]$Condition, [string]$Message) {
    if (-not $Condition) { throw $Message }
}

function Invoke-CommentApi {
    param(
        [ValidateSet('GET', 'POST')][string]$Method,
        [string]$Route,
        [hashtable]$Body = @{},
        [string]$Agent = 'Apersite-G3D-Smoke'
    )
    $uri = "http://127.0.0.1:$script:httpPort/index.php?rest_route=$Route"
    $request = @{
        Uri = $uri
        Method = $Method
        Headers = @{ 'User-Agent' = $Agent }
        TimeoutSec = 15
        SkipHttpErrorCheck = $true
    }
    if ($Method -eq 'POST') {
        $request.ContentType = 'application/json; charset=utf-8'
        $request.Body = $Body | ConvertTo-Json -Depth 5
    }
    $response = Invoke-WebRequest @request
    $payload = if ([string]::IsNullOrWhiteSpace([string]$response.Content)) { $null } else { $response.Content | ConvertFrom-Json }
    [pscustomobject]@{ Status = [int]$response.StatusCode; Payload = $payload; Raw = [string]$response.Content }
}

function New-CommentBody([string]$Name, [string]$Comment, [int]$ReplyTo = 0) {
    @{
        name = $Name
        comment = $Comment
        reply_to_comment_id = $ReplyTo
        form_started_at = [DateTimeOffset]::UtcNow.ToUnixTimeSeconds() - 5
        website = ''
    }
}

if (-not (Test-Path -LiteralPath $envFile -PathType Leaf)) {
    throw 'Missing .env. Run scripts/bootstrap-local.ps1 first.'
}

Push-Location $repoRoot
try {
    $portLine = Get-Content -LiteralPath $envFile | Where-Object { $_ -match '^APER_HTTP_PORT=' } | Select-Object -First 1
    $script:httpPort = if ($portLine) { $portLine.Substring('APER_HTTP_PORT='.Length) } else { '8080' }
    $composeArgs = @('--env-file', $envFile, '-f', 'compose.yml')
    if ($Platform -eq 'amd64') { $composeArgs += @('-f', 'infra/amd/compose.platform.yml') }

    $fixtureOutput = docker compose @composeArgs --profile tools run --rm wp-cli aper fixture load --file=/workspace/tests/fixtures/g2-content-fixture.json
    Assert-Contract ($LASTEXITCODE -eq 0) 'Canonical fixture load failed.'
    $fixture = ($fixtureOutput | Select-Object -Last 1) | ConvertFrom-Json
    Assert-Contract ($fixture.verified -and $fixture.fixture_sha256 -eq $fixtureSha) 'Canonical fixture readback failed.'

    $aggregate = Invoke-CommentApi -Method GET -Route '/aper/v1/comments&per_page=100'
    $fixtureAggregate = @($aggregate.Payload.comments | Where-Object { $_.name -in @('访客甲', '访客乙', '访客丙') })
    Assert-Contract ($aggregate.Status -eq 200 -and $fixtureAggregate.Count -eq 3) 'Aggregate GET must include exactly the three deterministic fixture comments without requiring a clean database.'
    $aggregateIds = @($aggregate.Payload.comments | ForEach-Object { [int]$_.comment_id })
    $fixtureSite = $fixtureAggregate | Where-Object { $_.name -eq '访客丙' } | Select-Object -First 1
    $fixtureReply = $fixtureAggregate | Where-Object { $_.name -eq '访客乙' } | Select-Object -First 1
    $fixtureRoot = $fixtureAggregate | Where-Object { $_.name -eq '访客甲' } | Select-Object -First 1
    $siteIndex = [Array]::IndexOf($aggregateIds, [int]$fixtureSite.comment_id)
    $replyIndex = [Array]::IndexOf($aggregateIds, [int]$fixtureReply.comment_id)
    $rootIndex = [Array]::IndexOf($aggregateIds, [int]$fixtureRoot.comment_id)
    Assert-Contract ($siteIndex -ge 0 -and $siteIndex -lt $replyIndex -and $replyIndex -lt $rootIndex) 'Fixture comments must remain newest first across both scopes.'
    Assert-Contract ([string]$fixtureReply.image_jump_link -like "*#asset-$imageAsset") 'Media comment jump link must target the canonical asset fragment.'

    $media = Invoke-CommentApi -Method GET -Route "/aper/v1/media/$imageAsset/comments&per_page=100"
    $fixtureMedia = @($media.Payload.comments | Where-Object { $_.name -in @('访客甲', '访客乙') })
    Assert-Contract ($media.Status -eq 200 -and $fixtureMedia.Count -eq 2) 'Media GET must include the deterministic fixture root and reply without requiring a clean database.'
    $root = $fixtureMedia | Where-Object { [int]$_.reply_to_comment_id -eq 0 } | Select-Object -First 1
    $reply = $fixtureMedia | Where-Object { [int]$_.reply_to_comment_id -gt 0 } | Select-Object -First 1
    Assert-Contract ($null -ne $root -and $null -ne $reply) 'Media fixture must expose root and reply relationships.'

    $page = Invoke-WebRequest -Uri "http://127.0.0.1:$script:httpPort/comments/" -TimeoutSec 15
    Assert-Contract ($page.StatusCode -eq 200 -and $page.Content.Contains('data-comments-page') -and $page.Content.Contains('comments.js')) '/comments/ route or assets failed.'
    $album = Invoke-WebRequest -Uri "http://127.0.0.1:$script:httpPort/?album=fixture-album" -TimeoutSec 15
    Assert-Contract ($album.Content.Contains('data-comment-panel') -and [regex]::Matches($album.Content, 'data-comments-open').Count -eq 1) 'Only the image slide may expose the L3 comment entry.'

    $fast = New-CommentBody '过快' '过快提交'
    $fast.form_started_at = [DateTimeOffset]::UtcNow.ToUnixTimeSeconds()
    Assert-Contract ((Invoke-CommentApi -Method POST -Route '/aper/v1/comments' -Body $fast -Agent 'G3D-fast').Status -eq 400) 'Minimum submit time must reject fast submissions.'
    $html = New-CommentBody 'HTML' '<strong>not allowed</strong>'
    Assert-Contract ((Invoke-CommentApi -Method POST -Route '/aper/v1/comments' -Body $html -Agent 'G3D-html').Status -eq 400) 'HTML must be rejected.'
    $trap = New-CommentBody '蜜罐' '不可保存'
    $trap.website = 'filled'
    Assert-Contract ((Invoke-CommentApi -Method POST -Route '/aper/v1/comments' -Body $trap -Agent 'G3D-trap').Status -eq 400) 'Honeypot must reject submissions.'

    $run = [guid]::NewGuid().ToString('N')
    $siteBody = New-CommentBody '本地验收' "纯文本与 emoji 😊 $run"
    $site = Invoke-CommentApi -Method POST -Route '/aper/v1/comments' -Body $siteBody -Agent "G3D-site-$run"
    Assert-Contract ($site.Status -eq 201 -and $site.Payload.status -eq 'visible' -and $site.Payload.comment.scope -eq 'site') 'Site comment creation failed.'
    $siteId = [int]$site.Payload.comment.comment_id
    $createdIds.Add($siteId)
    Assert-Contract ($site.Raw -match '"created_at":"[^"]+(Z|\+00:00)"') 'Server timestamp must include its UTC offset.'
    $siteBody.form_started_at = [DateTimeOffset]::UtcNow.ToUnixTimeSeconds() - 5
    Assert-Contract ((Invoke-CommentApi -Method POST -Route '/aper/v1/comments' -Body $siteBody -Agent "G3D-site-$run").Status -eq 409) 'Duplicate fingerprint must reject a repeated payload.'

    $mediaReplyBody = New-CommentBody '媒体引用' "引用根评论 $run" ([int]$root.comment_id)
    $mediaReply = Invoke-CommentApi -Method POST -Route '/aper/v1/comments' -Body $mediaReplyBody -Agent "G3D-media-$run"
    Assert-Contract ($mediaReply.Status -eq 201 -and $mediaReply.Payload.comment.scope -eq 'media' -and $mediaReply.Payload.comment.asset_id -eq $imageAsset) 'Aggregate reply must inherit media scope and asset.'
    $createdIds.Add([int]$mediaReply.Payload.comment.comment_id)

    $nestedBody = New-CommentBody '单层引用' "引用回复但归根 $run" ([int]$reply.comment_id)
    $nested = Invoke-CommentApi -Method POST -Route '/aper/v1/comments' -Body $nestedBody -Agent "G3D-nested-$run"
    Assert-Contract ($nested.Status -eq 201 -and [int]$nested.Payload.comment.reply_to_comment_id -eq [int]$reply.comment_id) 'Exact reply target must be preserved.'
    $nestedId = [int]$nested.Payload.comment.comment_id
    $createdIds.Add($nestedId)
    $parent = docker compose @composeArgs --profile tools run --rm wp-cli comment get $nestedId --field=comment_parent
    Assert-Contract ([int]($parent | Select-Object -Last 1) -eq [int]$root.comment_id) 'Nested reply must flatten to the root comment_parent.'

    $rateAgent = "G3D-rate-$run"
    for ($index = 1; $index -le 3; $index++) {
        $rate = Invoke-CommentApi -Method POST -Route '/aper/v1/comments' -Body (New-CommentBody '限流验收' "限流样例 $index $run") -Agent $rateAgent
        Assert-Contract ($rate.Status -eq 201) "Rate-limit setup comment $index failed."
        $createdIds.Add([int]$rate.Payload.comment.comment_id)
    }
    $limited = Invoke-CommentApi -Method POST -Route '/aper/v1/comments' -Body (New-CommentBody '限流验收' "第四条 $run") -Agent $rateAgent
    Assert-Contract ($limited.Status -eq 429) 'The fourth comment in 60 seconds must be rate limited.'

    $managedId = $createdIds[$createdIds.Count - 1]
    $management = @'
set -eu
wp aper comments plan --ids=__ID__ --action=trash --reason=manual --file=/tmp/g3d-plan.json
wp aper comments apply --file=/tmp/g3d-plan.json
test "$(wp comment get __ID__ --field=comment_approved)" = "trash"
table="$(wp db prefix)aper_comment_audit"
test "$(wp db query "SELECT COUNT(*) FROM ${table} WHERE comment_id=__ID__ AND action='trash' AND before_status='1' AND after_status='trash' AND reason='manual'" --skip-column-names)" = "1"
wp db query "DELETE FROM ${table} WHERE comment_id=__ID__"
'@
    $management = $management.Replace('__ID__', [string]$managedId)
    docker compose @composeArgs --profile tools run --rm --entrypoint sh wp-cli -lc $management
    Assert-Contract ($LASTEXITCODE -eq 0) 'Exact-ID plan/apply/reconcile/audit chain failed.'

    $idCsv = ($createdIds | ForEach-Object { [string]$_ }) -join ','
    $identity = docker compose @composeArgs --profile tools run --rm wp-cli eval "`$ids=array_map('intval',explode(',','$idCsv')); foreach(`$ids as `$id){`$c=get_comment(`$id); if(!`$c || `$c->comment_author_IP!=='' || `$c->comment_author_email!=='' || `$c->comment_author_url!==''){throw new RuntimeException('identity-field violation');}} echo 'identity-ok';"
    Assert-Contract (($identity | Select-Object -Last 1) -eq 'identity-ok') 'Public comments must not persist IP/email/URL identity fields.'

    [pscustomobject]@{
        platform = $Platform
        fixture_sha256 = $fixture.fixture_sha256
        aggregate_fixture_comments = $fixtureAggregate.Count
        aggregate_existing_comments = $aggregate.Payload.total
        media_fixture_comments = $fixtureMedia.Count
        media_existing_comments = $media.Payload.total
        created_and_exactly_cleaned = $createdIds.Count
        protections = @('utf8/plain-text/length', 'honeypot', 'minimum-time', 'duplicate-fingerprint', 'hmac-rate-limit')
        moderation = 'search-plan-freeze-apply-reconcile-audit'
        production_writes = 0
    } | ConvertTo-Json -Depth 4
    Write-Host "COMMENTS SMOKE PASSED ($Platform)"
}
finally {
    if ($createdIds.Count -gt 0) {
        $deleteArgs = @('compose') + $composeArgs + @('--profile', 'tools', 'run', '--rm', 'wp-cli', 'comment', 'delete') + @($createdIds | ForEach-Object { [string]$_ }) + @('--force')
        & docker @deleteArgs | Out-Null
        if ($LASTEXITCODE -ne 0) { Write-Warning 'Exact synthetic comment cleanup reported a failure.' }
    }
    Pop-Location
}
