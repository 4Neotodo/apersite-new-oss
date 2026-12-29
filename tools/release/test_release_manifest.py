#!/usr/bin/env python3
"""End-to-end tests for the immutable release artifact chain."""

from __future__ import annotations

import hashlib
import json
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

from tools.release import release_manifest as release_tool


def run(*args: str, cwd: Path, expect: int = 0) -> subprocess.CompletedProcess[str]:
    result = subprocess.run(args, cwd=cwd, capture_output=True, text=True, encoding="utf-8")
    if result.returncode != expect:
        raise AssertionError(f"command returned {result.returncode}, expected {expect}: {' '.join(args)}\n{result.stdout}\n{result.stderr}")
    return result


def write_json(path: Path, value: dict) -> None:
    path.write_text(json.dumps(value, indent=2, sort_keys=True) + "\n", encoding="utf-8")


class ReleaseArtifactChainTest(unittest.TestCase):
    def test_build_verify_and_fail_closed(self) -> None:
        source = Path(__file__).resolve().parents[2]
        powershell = shutil.which("pwsh")
        self.assertIsNotNone(powershell, "pwsh is required")
        with tempfile.TemporaryDirectory(prefix="apersite-release-test-") as directory:
            root = Path(directory)
            repo = root / "repo"
            run("git", "clone", "--quiet", "--no-hardlinks", str(source), str(repo), cwd=root)
            tag = "p3-v0.0.0-rc.999"
            run("git", "tag", tag, cwd=repo)
            git_sha = run("git", "rev-parse", "HEAD", cwd=repo).stdout.strip()

            def evidence(platform: str, host: str, mode: str) -> dict:
                architecture = platform.split("/", 1)[1]
                return {
                    "evidence_schema": release_tool.EVIDENCE_SCHEMA,
                    "created_at": "2026-08-20T00:00:00Z",
                    "git_sha": git_sha,
                    "git_tag": tag,
                    "platform": platform,
                    "expected_architecture": architecture,
                    "host_architecture": host,
                    "execution_mode": mode,
                    "runtime_architectures": {name: architecture for name in ("db", "wordpress", "nginx", "wp-cli")},
                    "checks": {
                        "base": True,
                        "schema_migration_rollback_restore": True,
                        "logical_backup_isolated_restore": True,
                        "media_driver_switch_and_rollback": True,
                    },
                    "datadir_copy": 0,
                    "production_writes": 0,
                }

            amd64 = root / "amd64.json"
            arm64 = root / "arm64.json"
            write_json(amd64, evidence("linux/amd64", "amd64", "native"))
            write_json(arm64, evidence("linux/arm64", "amd64", "emulated"))
            release = root / "release"
            run(
                powershell,
                "-NoProfile",
                "-File",
                str(repo / "scripts" / "build-release.ps1"),
                "-GitTag",
                tag,
                "-Amd64Evidence",
                str(amd64),
                "-Arm64Evidence",
                str(arm64),
                "-OutDirectory",
                str(release),
                cwd=repo,
            )
            self.assertEqual(
                {"checksums.txt", "release-manifest.json", "smoke-linux-amd64.json", "smoke-linux-arm64.json", "source.tar.gz"},
                {path.name for path in release.iterdir()},
            )
            run("python", "tools/release/release_manifest.py", "verify", "--repo", ".", "--manifest", str(release / "release-manifest.json"), cwd=repo)

            overwrite = subprocess.run(
                [powershell, "-NoProfile", "-File", str(repo / "scripts" / "build-release.ps1"), "-GitTag", tag, "-Amd64Evidence", str(amd64), "-Arm64Evidence", str(arm64), "-OutDirectory", str(release)],
                cwd=repo,
                capture_output=True,
                text=True,
                encoding="utf-8",
            )
            self.assertNotEqual(0, overwrite.returncode)
            self.assertIn("Refusing to overwrite", overwrite.stdout + overwrite.stderr)

            manifest_path = release / "release-manifest.json"
            original = json.loads(manifest_path.read_text(encoding="utf-8"))
            drifted = json.loads(json.dumps(original))
            drifted["boundaries"]["ocl_writes"] = 1
            drifted["manifest_digest"] = release_tool.manifest_digest(drifted)
            write_json(manifest_path, drifted)
            boundary = subprocess.run(["python", "tools/release/release_manifest.py", "verify", "--repo", ".", "--manifest", str(manifest_path)], cwd=repo, capture_output=True, text=True, encoding="utf-8")
            self.assertNotEqual(0, boundary.returncode)
            self.assertIn("boundary contract drift", boundary.stderr)

            write_json(manifest_path, original)
            arm_target = release / "smoke-linux-arm64.json"
            invalid_evidence = json.loads(arm_target.read_text(encoding="utf-8"))
            invalid_evidence["git_sha"] = "0" * 40
            write_json(arm_target, invalid_evidence)
            identity = json.loads(json.dumps(original))
            identity["platforms"]["linux/arm64"]["sha256"] = hashlib.sha256(arm_target.read_bytes()).hexdigest()
            identity["platforms"]["linux/arm64"]["size"] = arm_target.stat().st_size
            identity["manifest_digest"] = release_tool.manifest_digest(identity)
            write_json(manifest_path, identity)
            mismatch = subprocess.run(["python", "tools/release/release_manifest.py", "verify", "--repo", ".", "--manifest", str(manifest_path)], cwd=repo, capture_output=True, text=True, encoding="utf-8")
            self.assertNotEqual(0, mismatch.returncode)
            self.assertIn("evidence identity mismatch", mismatch.stderr)


if __name__ == "__main__":
    unittest.main()
