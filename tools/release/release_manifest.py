#!/usr/bin/env python3
"""Create and verify an immutable Apersite release manifest."""

from __future__ import annotations

import argparse
import hashlib
import json
import re
import subprocess
import sys
import tempfile
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

SCHEMA = "apersite-release/1.0"
EVIDENCE_SCHEMA = "apersite-release-smoke/1.0"
TAG_RE = re.compile(r"^p3-v\d+\.\d+\.\d+-rc\.\d+$")
SHA_RE = re.compile(r"^[a-f0-9]{40}$")
LOCK_PATHS = (
    ".env.example",
    "compose.yml",
    "infra/amd/compose.platform.yml",
    "infra/arm/compose.platform.yml",
    "infra/nginx/default.conf",
    "infra/php/apersite.ini",
)
EXPECTED_COMMANDS = {
    "migration": "docker compose --profile tools run --rm wp-cli aper schema migrate",
    "rollback": "deploy previous immutable artifact; restore verified before-backup when required",
    "backup_restore": "./scripts/migration-backup-smoke.ps1 -Platform <amd64|arm64>",
    "smoke": "./scripts/release-smoke.ps1 -Platform <amd64|arm64> -GitTag <tag> -OutFile <evidence.json>",
}
EXPECTED_BOUNDARIES = {"datadir_copy": 0, "legacy_site_writes": 0, "ocl_writes": 0, "r2_writes": 0, "production_writes": 0}


def canonical(value: Any) -> bytes:
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def run_git(repo: Path, *args: str) -> str:
    result = subprocess.run(["git", "-C", str(repo), *args], check=True, capture_output=True, text=True, encoding="utf-8")
    return result.stdout.strip()


def git_file(repo: Path, revision: str, path: str) -> str:
    return run_git(repo, "show", f"{revision}:{path}")


def match(pattern: str, value: str, label: str) -> str:
    found = re.search(pattern, value, re.MULTILINE)
    if not found:
        raise ValueError(f"unable to read {label}")
    return found.group(1)


def artifact(root: Path, path: Path) -> dict[str, Any]:
    resolved = path.resolve()
    if not resolved.is_file() or not resolved.is_relative_to(root.resolve()):
        raise ValueError(f"release artifact must be inside the release directory: {path}")
    return {"path": resolved.relative_to(root.resolve()).as_posix(), "sha256": sha256_file(resolved), "size": resolved.stat().st_size}


def dependency_identity(repo: Path, revision: str) -> dict[str, Any]:
    blobs = {path: run_git(repo, "rev-parse", f"{revision}:{path}") for path in LOCK_PATHS}
    compose = git_file(repo, revision, "compose.yml")
    images: dict[str, str] = {}
    current_service: str | None = None
    in_services = False
    for line in compose.splitlines():
        if line == "services:":
            in_services = True
            continue
        if in_services and line and not line.startswith(" "):
            in_services = False
        service = re.fullmatch(r"  ([a-z0-9-]+):", line) if in_services else None
        if service:
            current_service = service.group(1)
            continue
        image = re.fullmatch(r"    image:\s*([^\s]+@sha256:[a-f0-9]{64})\s*", line) if current_service else None
        if image:
            images[current_service] = image.group(1)
    if set(images) != {"db", "wordpress", "nginx", "wp-cli", "test-tools"}:
        raise ValueError("compose.yml must pin manifest digests for all five release services")
    identity = {"blobs": blobs, "images": images}
    identity["digest"] = "sha256:" + hashlib.sha256(canonical(identity)).hexdigest()
    return identity


def component_versions(repo: Path, revision: str) -> dict[str, str]:
    plugin = git_file(repo, revision, "app/wp-content/plugins/apersite-core/apersite-core.php")
    theme = git_file(repo, revision, "app/wp-content/themes/apersite-theme/style.css")
    media = git_file(repo, revision, "tools/media-publish/media_publish.py")
    migration = git_file(repo, revision, "tools/migration/migration.py")
    backup = git_file(repo, revision, "tools/backup/backup_manifest.py")
    return {
        "core_plugin": match(r"APERSITE_CORE_VERSION',\s*'([^']+)'", plugin, "core version"),
        "theme": match(r"^Version:\s*([^\s]+)", theme, "theme version"),
        "schema": match(r"APERSITE_CORE_SCHEMA_VERSION',\s*'([^']+)'", plugin, "schema version"),
        "media_manifest": match(r'^SCHEMA = "([^"]+)"', media, "media manifest schema"),
        "migration_package": match(r'^PACKAGE_SCHEMA = "([^"]+)"', migration, "migration package schema"),
        "backup_manifest": match(r'^SCHEMA = "([^"]+)"', backup, "backup manifest schema"),
    }


def change_list(repo: Path, revision: str) -> list[dict[str, str]]:
    changes = []
    for line in run_git(repo, "log", "--first-parent", "--reverse", "--format=%H%x09%s", revision).splitlines():
        commit, subject = line.split("\t", 1)
        changes.append({"commit": commit, "subject": subject})
    return changes


def load_evidence(path: Path, expected_platform: str, git_sha: str, git_tag: str) -> dict[str, Any]:
    value = json.loads(path.read_text(encoding="utf-8"))
    expected_arch = expected_platform.split("/", 1)[1]
    if not isinstance(value, dict) or value.get("evidence_schema") != EVIDENCE_SCHEMA or value.get("git_sha") != git_sha or value.get("git_tag") != git_tag or value.get("platform") != expected_platform or value.get("expected_architecture") != expected_arch:
        raise ValueError(f"release smoke evidence identity mismatch: {path}")
    architectures = value.get("runtime_architectures")
    if not isinstance(architectures, dict) or set(architectures) != {"db", "wordpress", "nginx", "wp-cli"} or any(item != expected_arch for item in architectures.values()):
        raise ValueError(f"runtime architecture mismatch: {path}")
    checks = value.get("checks")
    if not isinstance(checks, dict) or set(checks) != {"base", "schema_migration_rollback_restore", "logical_backup_isolated_restore", "media_driver_switch_and_rollback"} or any(item is not True for item in checks.values()):
        raise ValueError(f"release checks are incomplete: {path}")
    if value.get("execution_mode") not in ("native", "emulated") or value.get("datadir_copy") != 0 or value.get("production_writes") != 0:
        raise ValueError(f"release evidence boundary mismatch: {path}")
    return value


def manifest_digest(manifest: dict[str, Any]) -> str:
    unsigned = {key: value for key, value in manifest.items() if key != "manifest_digest"}
    return "sha256:" + hashlib.sha256(canonical(unsigned)).hexdigest()


def write_new(path: Path, value: dict[str, Any]) -> None:
    if path.exists():
        raise FileExistsError(f"refusing to overwrite: {path}")
    payload = json.dumps(value, ensure_ascii=False, indent=2, sort_keys=True) + "\n"
    with tempfile.NamedTemporaryFile("w", encoding="utf-8", newline="\n", dir=path.parent, delete=False) as handle:
        handle.write(payload)
        temporary = Path(handle.name)
    temporary.replace(path)


def release_identity(repo: Path, tag: str) -> tuple[str, str]:
    if not TAG_RE.fullmatch(tag):
        raise ValueError("release tag must match p3-v<semver>-rc.<n>")
    git_sha = run_git(repo, "rev-list", "-n", "1", tag)
    if not SHA_RE.fullmatch(git_sha):
        raise ValueError("release tag does not resolve to a commit")
    return git_sha, run_git(repo, "rev-parse", f"{git_sha}^{{tree}}")


def command_create(args: argparse.Namespace) -> None:
    repo, output = Path(args.repo).resolve(), Path(args.out).resolve()
    root = output.parent
    git_sha, git_tree = release_identity(repo, args.git_tag)
    archive = artifact(root, Path(args.archive))
    evidence: dict[str, Any] = {}
    for platform, source in (("linux/amd64", Path(args.amd64_evidence)), ("linux/arm64", Path(args.arm64_evidence))):
        loaded = load_evidence(source, platform, git_sha, args.git_tag)
        evidence[platform] = {**artifact(root, source), "host_architecture": loaded["host_architecture"], "execution_mode": loaded["execution_mode"], "runtime_architectures": loaded["runtime_architectures"], "checks": loaded["checks"]}
    manifest: dict[str, Any] = {
        "manifest_schema": SCHEMA,
        "created_at": datetime.now(timezone.utc).isoformat().replace("+00:00", "Z"),
        "git_sha": git_sha,
        "git_tag": args.git_tag,
        "git_tree": git_tree,
        "source_archive": archive,
        "versions": component_versions(repo, git_sha),
        "dependency_lock": dependency_identity(repo, git_sha),
        "platforms": evidence,
        "change_list": change_list(repo, git_sha),
        "commands": EXPECTED_COMMANDS,
        "boundaries": EXPECTED_BOUNDARIES,
    }
    manifest["manifest_digest"] = manifest_digest(manifest)
    write_new(output, manifest)
    print(json.dumps({"created": True, "git_sha": git_sha, "git_tag": args.git_tag, "manifest_digest": manifest["manifest_digest"], "archive_sha256": archive["sha256"]}, separators=(",", ":")))


def command_verify(args: argparse.Namespace) -> None:
    repo, path = Path(args.repo).resolve(), Path(args.manifest).resolve()
    manifest = json.loads(path.read_text(encoding="utf-8"))
    if not isinstance(manifest, dict) or manifest.get("manifest_schema") != SCHEMA or manifest.get("manifest_digest") != manifest_digest(manifest):
        raise ValueError("release manifest schema or digest mismatch")
    git_sha, git_tree = release_identity(repo, manifest["git_tag"])
    try:
        datetime.fromisoformat(manifest["created_at"].replace("Z", "+00:00"))
    except (KeyError, TypeError, ValueError) as error:
        raise ValueError("release creation time is invalid") from error
    if set(manifest.get("platforms", {})) != {"linux/amd64", "linux/arm64"}:
        raise ValueError("release platform set is invalid")
    if manifest.get("commands") != EXPECTED_COMMANDS or manifest.get("boundaries") != EXPECTED_BOUNDARIES:
        raise ValueError("release command or boundary contract drift")
    if manifest.get("change_list") != change_list(repo, git_sha):
        raise ValueError("release change list drift")
    if manifest.get("git_sha") != git_sha or manifest.get("git_tree") != git_tree or manifest.get("versions") != component_versions(repo, git_sha) or manifest.get("dependency_lock") != dependency_identity(repo, git_sha):
        raise ValueError("release source or dependency identity drift")
    root = path.parent
    for entry in (manifest["source_archive"], *manifest["platforms"].values()):
        target = (root / entry["path"]).resolve()
        if not target.is_relative_to(root) or not target.is_file() or entry["sha256"] != sha256_file(target) or entry["size"] != target.stat().st_size:
            raise ValueError(f"release artifact drift: {entry.get('path')}")
    for platform, entry in manifest["platforms"].items():
        load_evidence(root / entry["path"], platform, git_sha, manifest["git_tag"])
    with tempfile.TemporaryDirectory(prefix="apersite-release-verify-") as directory:
        regenerated = Path(directory) / "source.tar.gz"
        run_git(repo, "archive", "--format=tar.gz", f"--prefix=apersite-new-{manifest['git_tag']}/", f"--output={regenerated}", manifest["git_tag"])
        if sha256_file(regenerated) != manifest["source_archive"]["sha256"]:
            raise ValueError("source archive is not reproducible from the release tag")
    print(json.dumps({"verified": True, "git_sha": git_sha, "git_tag": manifest["git_tag"], "manifest_digest": manifest["manifest_digest"], "platforms": sorted(manifest["platforms"])}, separators=(",", ":")))


def parser() -> argparse.ArgumentParser:
    root = argparse.ArgumentParser()
    commands = root.add_subparsers(dest="command", required=True)
    create = commands.add_parser("create")
    for name in ("repo", "git-tag", "archive", "amd64-evidence", "arm64-evidence", "out"):
        create.add_argument(f"--{name}", required=True)
    create.set_defaults(func=command_create)
    verify = commands.add_parser("verify"); verify.add_argument("--repo", required=True); verify.add_argument("--manifest", required=True); verify.set_defaults(func=command_verify)
    return root


def main() -> int:
    try:
        args = parser().parse_args()
        args.func(args)
        return 0
    except Exception as error:
        print(f"ERROR: {error}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
