# Release manifest tool

After the implementation PR is merged, tag a clean `main`, run `scripts/release-smoke.ps1` for AMD64 and ARM64, then build the immutable release directory:

```powershell
./scripts/build-release.ps1 -GitTag p3-v0.1.0-rc.1 -Amd64Evidence <amd64.json> -Arm64Evidence <arm64.json> -OutDirectory <release-dir>
python tools/release/release_manifest.py verify --repo . --manifest <release-dir>/release-manifest.json
python -m unittest tools.release.test_release_manifest
```

The release directory contains the source archive, both architecture evidence files, the manifest, and `checksums.txt`. It contains no database, uploads, secret, or environment-specific configuration.
