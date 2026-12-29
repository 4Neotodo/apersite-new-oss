#!/usr/bin/env python3
"""Create and verify an immutable, secret-free backup manifest."""

from __future__ import annotations

import argparse
import datetime as dt
import hashlib
import json
import re
import sys
import tempfile
from pathlib import Path
from typing import Any

SCHEMA = "apersite-backup-manifest/1.0"
SHA_RE = re.compile(r"^[a-f0-9]{40}$|^[a-f0-9]{64}$")
RETENTION = {"daily", "weekly", "monthly", "pre-release", "media-batch", "restore-drill"}


def canonical(value: Any) -> bytes:
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def safe_artifact(root: Path, value: str) -> Path:
    candidate = Path(value)
    path = candidate.resolve() if candidate.is_absolute() else (root / candidate).resolve()
    if not path.is_file() or not path.is_relative_to(root.resolve()):
        raise ValueError(f"backup artifact must be a file inside the manifest directory: {value}")
    return path


def artifact(root: Path, value: str) -> dict[str, Any]:
    path = safe_artifact(root, value)
    return {"path": path.relative_to(root).as_posix(), "sha256": sha256_file(path), "size": path.stat().st_size}


def digest(manifest: dict[str, Any]) -> str:
    unsigned = {key: value for key, value in manifest.items() if key != "manifest_digest"}
    return "sha256:" + hashlib.sha256(canonical(unsigned)).hexdigest()


def write_new(path: Path, value: dict[str, Any]) -> None:
    if path.exists():
        raise FileExistsError(f"refusing to overwrite: {path}")
    path.parent.mkdir(parents=True, exist_ok=True)
    payload = json.dumps(value, ensure_ascii=False, indent=2, sort_keys=True) + "\n"
    with tempfile.NamedTemporaryFile("w", encoding="utf-8", newline="\n", dir=path.parent, delete=False) as handle:
        handle.write(payload)
        temporary = Path(handle.name)
    temporary.replace(path)


def verify(path: Path) -> dict[str, Any]:
    manifest = json.loads(path.read_text(encoding="utf-8"))
    if not isinstance(manifest, dict) or manifest.get("backup_schema") != SCHEMA or manifest.get("manifest_digest") != digest(manifest):
        raise ValueError("backup manifest schema or digest mismatch")
    if manifest.get("retention_class") not in RETENTION or not isinstance(manifest.get("restore_instructions"), str) or not manifest["restore_instructions"].strip():
        raise ValueError("backup retention or restore instructions are invalid")
    if any(not isinstance(manifest.get(key), str) or not manifest[key].strip() for key in ("app_version", "schema_version", "media_manifest_schema", "created_at")):
        raise ValueError("backup version and creation metadata are required")
    if not isinstance(manifest.get("git_sha"), str) or not SHA_RE.fullmatch(manifest["git_sha"]):
        raise ValueError("git_sha must be a 40 or 64 character lowercase hex value")
    root = path.resolve().parent
    for name in ("db_dump", "media_manifest", "config_template"):
        entry = manifest.get("artifacts", {}).get(name)
        if not isinstance(entry, dict) or set(entry) != {"path", "sha256", "size"}:
            raise ValueError(f"backup artifact entry is invalid: {name}")
        artifact_path = safe_artifact(root, entry["path"])
        if entry["sha256"] != sha256_file(artifact_path) or entry["size"] != artifact_path.stat().st_size:
            raise ValueError(f"backup artifact drift: {name}")
    if manifest.get("contains_secrets") is not False or manifest.get("verified") is not True:
        raise ValueError("backup manifest must be explicitly verified and secret-free")
    return manifest


def command_create(args: argparse.Namespace) -> None:
    output = Path(args.out).resolve()
    root = output.parent
    if args.retention not in RETENTION:
        raise ValueError(f"unsupported retention class: {args.retention}")
    if not SHA_RE.fullmatch(args.git_sha):
        raise ValueError("git_sha must be a 40 or 64 character lowercase hex value")
    manifest: dict[str, Any] = {
        "backup_schema": SCHEMA,
        "created_at": args.created_at or dt.datetime.now(dt.timezone.utc).isoformat(),
        "retention_class": args.retention,
        "git_sha": args.git_sha,
        "app_version": args.app_version,
        "schema_version": args.schema_version,
        "media_manifest_schema": args.media_manifest_schema,
        "restore_instructions": args.restore_instructions,
        "contains_secrets": False,
        "verified": True,
        "artifacts": {
            "db_dump": artifact(root, args.db_dump),
            "media_manifest": artifact(root, args.media_manifest),
            "config_template": artifact(root, args.config_template),
        },
    }
    manifest["manifest_digest"] = digest(manifest)
    write_new(output, manifest)
    print(json.dumps({"created": True, "manifest_digest": manifest["manifest_digest"], "db_sha256": manifest["artifacts"]["db_dump"]["sha256"], "retention_class": manifest["retention_class"]}, separators=(",", ":")))


def command_verify(args: argparse.Namespace) -> None:
    manifest = verify(Path(args.manifest))
    print(json.dumps({"verified": True, "manifest_digest": manifest["manifest_digest"], "artifacts": len(manifest["artifacts"]), "retention_class": manifest["retention_class"]}, separators=(",", ":")))


def parser() -> argparse.ArgumentParser:
    root = argparse.ArgumentParser()
    commands = root.add_subparsers(dest="command", required=True)
    create = commands.add_parser("create")
    for name in ("db-dump", "media-manifest", "config-template", "git-sha", "app-version", "schema-version", "media-manifest-schema", "retention", "restore-instructions", "out"):
        create.add_argument(f"--{name}", required=True)
    create.add_argument("--created-at")
    create.set_defaults(func=command_create)
    verify_command = commands.add_parser("verify"); verify_command.add_argument("--manifest", required=True); verify_command.set_defaults(func=command_verify)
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
