[CmdletBinding()]
param(
    [Parameter(Mandatory)]
    [string]$GitTag,
    [Parameter(Mandatory)]
    [string]$Amd64Evidence,
    [Parameter(Mandatory)]
    [string]$Arm64Evidence,
    [Parameter(Mandatory)]
    [string]$OutDirectory
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$amd64Source = [IO.Path]::GetFullPath($Amd64Evidence, $repoRoot)
$arm64Source = [IO.Path]::GetFullPath($Arm64Evidence, $repoRoot)
$outputPath = [IO.Path]::GetFullPath($OutDirectory, $repoRoot)

if ($GitTag -notmatch '^p3-v\d+\.\d+\.\d+-rc\.\d+$') { throw 'GitTag must match p3-v<semver>-rc.<n>.' }
foreach ($source in @($amd64Source, $arm64Source)) {
    if (-not (Test-Path -LiteralPath $source -PathType Leaf)) { throw "Missing release smoke evidence: $source" }
}
if (Test-Path -LiteralPath $outputPath) { throw "Refusing to overwrite release directory: $outputPath" }
$outputParent = Split-Path -Parent $outputPath
if (-not (Test-Path -LiteralPath $outputParent -PathType Container)) { throw "Release parent directory does not exist: $outputParent" }
$outputName = Split-Path -Leaf $outputPath
if (-not $outputName) { throw 'Release output must be a named child directory.' }
$stagingPath = Join-Path $outputParent ".$outputName.staging-$([Guid]::NewGuid().ToString('N'))"
$stagingCreated = $false
$buildCompleted = $false

Push-Location $repoRoot
try {
    $gitSha = (git rev-parse HEAD).Trim()
    $tagOutput = @(git rev-list -n 1 $GitTag 2>$null)
    if ($LASTEXITCODE -ne 0 -or $tagOutput.Count -eq 0) { throw 'Release tag must exist and point to the current HEAD.' }
    $tagSha = ([string]$tagOutput[-1]).Trim()
    if ($tagSha -ne $gitSha) { throw 'Release tag must exist and point to the current HEAD.' }
    if (git status --porcelain) { throw 'Release build requires a clean worktree.' }

    New-Item -ItemType Directory -Path $stagingPath | Out-Null
    $stagingCreated = $true
    $amd64Target = Join-Path $stagingPath 'smoke-linux-amd64.json'
    $arm64Target = Join-Path $stagingPath 'smoke-linux-arm64.json'
    $archive = Join-Path $stagingPath 'source.tar.gz'
    $manifest = Join-Path $stagingPath 'release-manifest.json'
    $checksums = Join-Path $stagingPath 'checksums.txt'
    Copy-Item -LiteralPath $amd64Source -Destination $amd64Target
    Copy-Item -LiteralPath $arm64Source -Destination $arm64Target

    git archive --format=tar.gz --prefix="apersite-new-$GitTag/" --output=$archive $GitTag
    if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $archive -PathType Leaf)) { throw 'git archive failed.' }

    & python 'tools/release/release_manifest.py' create --repo . --git-tag $GitTag --archive $archive --amd64-evidence $amd64Target --arm64-evidence $arm64Target --out $manifest
    if ($LASTEXITCODE -ne 0) { throw 'Release manifest creation failed.' }
    & python 'tools/release/release_manifest.py' verify --repo . --manifest $manifest
    if ($LASTEXITCODE -ne 0) { throw 'Release manifest verification failed.' }

    $artifactNames = @('release-manifest.json', 'smoke-linux-amd64.json', 'smoke-linux-arm64.json', 'source.tar.gz')
    $checksumLines = foreach ($name in $artifactNames | Sort-Object) {
        $hash = (Get-FileHash -Algorithm SHA256 -LiteralPath (Join-Path $stagingPath $name)).Hash.ToLowerInvariant()
        "$hash  $name"
    }
    $checksumLines | Set-Content -LiteralPath $checksums -Encoding UTF8
    foreach ($line in Get-Content -LiteralPath $checksums) {
        if ($line -notmatch '^([a-f0-9]{64})  (.+)$') { throw "Invalid checksum line: $line" }
        $actual = (Get-FileHash -Algorithm SHA256 -LiteralPath (Join-Path $stagingPath $Matches[2])).Hash.ToLowerInvariant()
        if ($actual -ne $Matches[1]) { throw "Checksum verification failed: $($Matches[2])" }
    }

    Move-Item -LiteralPath $stagingPath -Destination $outputPath
    $buildCompleted = $true
    Write-Host "RELEASE BUILD PASSED (tag=$GitTag; sha=$gitSha; directory=$outputPath)"
}
finally {
    if ($stagingCreated -and -not $buildCompleted -and (Test-Path -LiteralPath $stagingPath -PathType Container)) {
        $stagingItem = Get-Item -LiteralPath $stagingPath -Force
        $expectedPrefix = ".$outputName.staging-"
        if (
            $stagingItem.Parent.FullName -eq (Get-Item -LiteralPath $outputParent).FullName -and
            $stagingItem.Name.StartsWith($expectedPrefix, [StringComparison]::Ordinal) -and
            -not ($stagingItem.Attributes -band [IO.FileAttributes]::ReparsePoint)
        ) {
            Remove-Item -LiteralPath $stagingPath -Recurse -Force
        }
    }
    Pop-Location
}
