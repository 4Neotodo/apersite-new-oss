#!/usr/bin/env python3
"""Validate and freeze a provider-neutral Apersite migration package."""

from __future__ import annotations

import argparse
import csv
import hashlib
import json
import re
import sys
import tempfile
import urllib.parse
from pathlib import Path
from typing import Any

PACKAGE_SCHEMA = "apersite-migration-package/1.0"
PLAN_SCHEMA = "apersite-migration-plan/1.0"
FIXTURE_SCHEMA = "apersite-content-fixture/1.0"
BACKUP_SCHEMA = "apersite-backup-manifest/1.0"
SHA_RE = re.compile(r"^[a-f0-9]{64}$")
TOKEN_RE = re.compile(r"^[a-z0-9][a-z0-9._-]*$")
KEY_RE = re.compile(r"^[A-Za-z0-9._/-]+$")
MEMBERS = ("assets.jsonl", "albums.jsonl", "routes.csv")


def canonical(value: Any) -> bytes:
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def load_json(path: Path) -> dict[str, Any]:
    value = json.loads(path.read_text(encoding="utf-8"))
    if not isinstance(value, dict):
        raise ValueError(f"JSON root must be an object: {path}")
    return value


def load_jsonl(path: Path) -> list[dict[str, Any]]:
    rows: list[dict[str, Any]] = []
    for line_number, line in enumerate(path.read_text(encoding="utf-8").splitlines(), 1):
        if not line.strip():
            raise ValueError(f"blank JSONL row: {path.name}:{line_number}")
        value = json.loads(line)
        if not isinstance(value, dict):
            raise ValueError(f"JSONL row must be an object: {path.name}:{line_number}")
        rows.append(value)
    return rows


def safe_relative(root: Path, value: Any) -> Path:
    if not isinstance(value, str) or not value or Path(value).is_absolute() or "\\" in value or ":" in value or any(ord(character) < 32 for character in value):
        raise ValueError(f"path must be a relative POSIX path: {value!r}")
    if any(part in ("", ".", "..") for part in value.split("/")):
        raise ValueError(f"unsafe path segment: {value!r}")
    resolved = (root / value).resolve()
    if not resolved.is_relative_to(root.resolve()) or not resolved.is_file():
        raise ValueError(f"path escapes package or is missing: {value!r}")
    return resolved


def safe_key(value: Any) -> str:
    if not isinstance(value, str) or not value or not KEY_RE.fullmatch(value) or value.startswith("/") or "\\" in value or "://" in value:
        raise ValueError(f"invalid storage key: {value!r}")
    if any(part in ("", ".", "..") for part in value.split("/")):
        raise ValueError(f"unsafe storage key segment: {value!r}")
    return value


def safe_route(value: Any) -> str:
    if not isinstance(value, str) or not value.startswith("/") or value.startswith("//") or "\\" in value or any(character.isspace() or ord(character) < 32 for character in value):
        raise ValueError(f"route must be a site-absolute path: {value!r}")
    parsed = urllib.parse.urlsplit(value)
    decoded_path = urllib.parse.unquote(parsed.path)
    if parsed.scheme or parsed.netloc or parsed.fragment or "\\" in decoded_path or any(part in (".", "..") for part in decoded_path.split("/")):
        raise ValueError(f"unsafe route: {value!r}")
    return value


def write_new(path: Path, value: dict[str, Any]) -> None:
    if path.exists():
        raise FileExistsError(f"refusing to overwrite: {path}")
    path.parent.mkdir(parents=True, exist_ok=True)
    payload = json.dumps(value, ensure_ascii=False, indent=2, sort_keys=True) + "\n"
    with tempfile.NamedTemporaryFile("w", encoding="utf-8", newline="\n", dir=path.parent, delete=False) as handle:
        handle.write(payload)
        temporary = Path(handle.name)
    temporary.replace(path)


def package_digest(metadata: dict[str, Any]) -> str:
    identity = {
        "migration_schema": metadata["migration_schema"],
        "package_id": metadata["package_id"],
        "source_identity": metadata["source_identity"],
        "exported_at": metadata["exported_at"],
        "taxonomies": metadata["taxonomies"],
        "files": metadata["files"],
    }
    return "sha256:" + hashlib.sha256(canonical(identity)).hexdigest()


def validate_package(root: Path) -> dict[str, Any]:
    root = root.resolve()
    metadata = load_json(root / "package.json")
    package_id = metadata.get("package_id")
    if metadata.get("migration_schema") != PACKAGE_SCHEMA or not isinstance(package_id, str) or not TOKEN_RE.fullmatch(package_id):
        raise ValueError("invalid migration schema or package_id")
    if not isinstance(metadata.get("source_identity"), str) or not metadata["source_identity"].strip() or not isinstance(metadata.get("exported_at"), str):
        raise ValueError("source_identity and exported_at are required")
    files = metadata.get("files")
    if not isinstance(files, dict) or set(files) != set(MEMBERS):
        raise ValueError("package files must be the exact required member set")
    for name in MEMBERS:
        member = safe_relative(root, name)
        if files[name] != sha256_file(member):
            raise ValueError(f"package member hash mismatch: {name}")

    taxonomies = metadata.get("taxonomies")
    if not isinstance(taxonomies, dict) or set(taxonomies) != {"regions", "topics"}:
        raise ValueError("taxonomies must contain regions and topics")
    known_terms: dict[str, set[str]] = {}
    for group in ("regions", "topics"):
        rows = taxonomies[group]
        if not isinstance(rows, list):
            raise ValueError(f"taxonomy {group} must be a list")
        slugs: set[str] = set()
        for row in rows:
            if not isinstance(row, dict) or not isinstance(row.get("slug"), str) or not TOKEN_RE.fullmatch(row["slug"]) or not isinstance(row.get("title"), str) or not row["title"].strip() or row["slug"] in slugs:
                raise ValueError(f"invalid or duplicate taxonomy term in {group}")
            slugs.add(row["slug"])
        known_terms[group] = slugs

    assets = load_jsonl(root / "assets.jsonl")
    if not assets:
        raise ValueError("migration package requires at least one asset")
    asset_ids: set[str] = set()
    refs: set[str] = set()
    fixture_media: list[dict[str, Any]] = []
    poster_links: list[tuple[str, str]] = []
    for row in assets:
        asset_id, ref = row.get("asset_id"), row.get("fixture_ref")
        if not isinstance(asset_id, str) or not SHA_RE.fullmatch(asset_id) or row.get("source_sha256") != asset_id or asset_id in asset_ids:
            raise ValueError("asset_id/source_sha256 must be a unique lowercase SHA-256")
        if not isinstance(ref, str) or not TOKEN_RE.fullmatch(ref) or ref in refs:
            raise ValueError("asset fixture_ref must be unique and safe")
        source_path = str(row.get("source_path", ""))
        source = safe_relative(root, source_path)
        if sha256_file(source) != asset_id:
            raise ValueError(f"source hash mismatch: {ref}")
        delivery_path = str(row.get("delivery_path", ""))
        delivery = safe_relative(root, delivery_path)
        delivery_sha = row.get("delivery_sha256")
        if not isinstance(delivery_sha, str) or not SHA_RE.fullmatch(delivery_sha) or sha256_file(delivery) != delivery_sha:
            raise ValueError(f"delivery hash mismatch: {ref}")
        storage_key = safe_key(row.get("storage_key"))
        if asset_id not in storage_key:
            raise ValueError(f"storage key must contain asset_id: {ref}")
        media_type = row.get("media_type")
        if media_type not in ("image", "video"):
            raise ValueError(f"invalid media_type: {ref}")
        width, height = row.get("width"), row.get("height")
        if not isinstance(width, int) or width < 1 or not isinstance(height, int) or height < 1:
            raise ValueError(f"invalid dimensions: {ref}")
        poster = row.get("poster_asset_id")
        if poster is not None:
            if not isinstance(poster, str) or not SHA_RE.fullmatch(poster):
                raise ValueError(f"invalid poster identity: {ref}")
            poster_links.append((ref, poster))
        asset_ids.add(asset_id)
        refs.add(ref)
        fixture_media.append({
            "fixture_ref": ref,
            "source_path": source_path,
            "asset_id": asset_id,
            "source_filename": str(row.get("source_filename") or source.name),
            "source_sha256": asset_id,
            "delivery_sha256": delivery_sha,
            "media_type": media_type,
            "mime_type": str(row.get("mime_type") or "application/octet-stream"),
            "width": width,
            "height": height,
            "format": str(row.get("format") or ""),
            "title": str(row.get("title") or ""),
            "caption": str(row.get("caption") or ""),
            "alt": str(row.get("alt") or ""),
            "poster_asset_id": poster,
            "storage_key": storage_key,
        })
    for ref, poster in poster_links:
        if poster not in asset_ids:
            raise ValueError(f"unknown poster asset: {ref}")

    albums = load_jsonl(root / "albums.jsonl")
    slugs: set[str] = set()
    album_refs: set[str] = set()
    fixture_albums: list[dict[str, Any]] = []
    for row in albums:
        slug, ref = row.get("slug"), row.get("fixture_ref")
        if not isinstance(slug, str) or not TOKEN_RE.fullmatch(slug) or slug in slugs or not isinstance(ref, str) or not TOKEN_RE.fullmatch(ref) or ref in album_refs:
            raise ValueError("album slug and fixture_ref must be unique and safe")
        ordered = row.get("ordered_asset_ids")
        if not isinstance(ordered, list) or len(ordered) != len(set(ordered)) or any(asset not in asset_ids for asset in ordered):
            raise ValueError(f"album has duplicate or unknown ordered assets: {ref}")
        cover = row.get("cover_asset_id")
        if cover not in asset_ids:
            raise ValueError(f"album cover is unknown: {ref}")
        regions, topics = row.get("region_slugs"), row.get("topic_slugs")
        if not isinstance(regions, list) or not isinstance(topics, list) or any(item not in known_terms["regions"] for item in regions) or any(item not in known_terms["topics"] for item in topics):
            raise ValueError(f"album taxonomy relation is unknown: {ref}")
        if row.get("status") not in ("publish", "draft", "private"):
            raise ValueError(f"album status is invalid: {ref}")
        slugs.add(slug)
        album_refs.add(ref)
        fixture_album = {key: row.get(key) for key in ("fixture_ref", "slug", "title", "description", "cover_asset_id", "region_slugs", "topic_slugs", "ordered_asset_ids")}
        fixture_album["status"] = "draft"
        fixture_albums.append(fixture_album)

    routes: list[dict[str, Any]] = []
    legacy_seen: set[str] = set()
    with (root / "routes.csv").open("r", encoding="utf-8", newline="") as handle:
        reader = csv.DictReader(handle)
        required = ["legacy_url", "target_route", "status_code", "canonical", "notes"]
        if reader.fieldnames != required:
            raise ValueError("routes.csv header does not match the contract")
        for row in reader:
            legacy, target = safe_route(row["legacy_url"]), safe_route(row["target_route"])
            if legacy in legacy_seen or row["status_code"] not in ("301", "308") or row["canonical"] not in ("true", "false"):
                raise ValueError("route identity, status, or canonical value is invalid")
            legacy_seen.add(legacy)
            routes.append({**row, "legacy_url": legacy, "target_route": target})

    fixture = {
        "fixture_schema": FIXTURE_SCHEMA,
        "fixture_id": package_id,
        "notice": "Synthetic migration fixture only; no production identities or media.",
        "taxonomies": taxonomies,
        "media": fixture_media,
        "albums": fixture_albums,
        "comments": [],
    }
    return {
        "metadata": metadata,
        "package_digest": package_digest(metadata),
        "assets": assets,
        "albums": albums,
        "routes": routes,
        "fixture": fixture,
    }


def validate_backup(path: Path) -> dict[str, Any]:
    backup = load_json(path)
    unsigned = {key: value for key, value in backup.items() if key != "manifest_digest"}
    expected_digest = "sha256:" + hashlib.sha256(canonical(unsigned)).hexdigest()
    if backup.get("backup_schema") != BACKUP_SCHEMA or backup.get("verified") is not True or backup.get("contains_secrets") is not False or backup.get("manifest_digest") != expected_digest:
        raise ValueError("apply plan requires a verified backup manifest")
    root = path.resolve().parent
    artifacts = backup.get("artifacts")
    if not isinstance(artifacts, dict) or set(artifacts) != {"db_dump", "media_manifest", "config_template"}:
        raise ValueError("backup artifact set does not match the migration contract")
    for name, entry in artifacts.items():
        if not isinstance(entry, dict) or set(entry) != {"path", "sha256", "size"}:
            raise ValueError(f"invalid backup artifact entry: {name}")
        artifact_path = safe_relative(root, entry["path"])
        if entry["sha256"] != sha256_file(artifact_path) or entry["size"] != artifact_path.stat().st_size:
            raise ValueError(f"backup artifact drift: {name}")
    return backup


def plan_digest(plan: dict[str, Any]) -> str:
    return "sha256:" + hashlib.sha256(canonical({key: value for key, value in plan.items() if key != "plan_digest"})).hexdigest()


def load_plan(path: Path) -> dict[str, Any]:
    plan = load_json(path)
    if plan.get("plan_schema") != PLAN_SCHEMA or plan.get("plan_digest") != plan_digest(plan):
        raise ValueError("migration plan schema or digest mismatch")
    return plan


def command_validate(args: argparse.Namespace) -> None:
    package = validate_package(Path(args.package))
    print(json.dumps({"valid": True, "package_digest": package["package_digest"], "assets": len(package["assets"]), "albums": len(package["albums"]), "routes": len(package["routes"])}, separators=(",", ":")))


def command_plan(args: argparse.Namespace) -> None:
    output_path = Path(args.out)
    fixture_output_path = Path(args.fixture_out)
    if output_path.exists() or fixture_output_path.exists():
        raise FileExistsError("refusing to overwrite migration plan or generated fixture")
    package = validate_package(Path(args.package))
    backup_path = Path(args.backup).resolve()
    backup = validate_backup(backup_path)
    fixture = package["fixture"]
    fixture_sha = hashlib.sha256((json.dumps(fixture, ensure_ascii=False, indent=2, sort_keys=True) + "\n").encode("utf-8")).hexdigest()
    plan: dict[str, Any] = {
        "plan_schema": PLAN_SCHEMA,
        "package_id": package["metadata"]["package_id"],
        "package_digest": package["package_digest"],
        "backup_manifest_path": str(backup_path),
        "backup_manifest_digest": backup["manifest_digest"],
        "expected": {"assets": len(package["assets"]), "albums": len(package["albums"]), "comments": 0, "routes": len(package["routes"])},
        "asset_ids": sorted(row["asset_id"] for row in package["assets"]),
        "album_slugs": sorted(row["slug"] for row in package["albums"]),
        "target_album_statuses": {row["slug"]: row["status"] for row in sorted(package["albums"], key=lambda item: item["slug"])},
        "legacy_routes": sorted(row["legacy_url"] for row in package["routes"]),
        "fixture_sha256": fixture_sha,
        "rollback": "Restore the verified pre-apply logical backup; do not approximate-delete imported rows.",
    }
    plan["plan_id"] = hashlib.sha256(canonical(plan)).hexdigest()
    plan["plan_digest"] = plan_digest(plan)
    write_new(output_path, plan)
    write_new(fixture_output_path, fixture)
    print(json.dumps({"plan_id": plan["plan_id"], "package_digest": plan["package_digest"], "fixture_sha256": fixture_sha, **plan["expected"]}, separators=(",", ":")))


def command_reconcile(args: argparse.Namespace) -> None:
    plan = load_plan(Path(args.plan))
    fixture_path = Path(args.fixture)
    observed = load_json(Path(args.observed))
    expected = plan["expected"]
    if sha256_file(fixture_path) != plan["fixture_sha256"] or observed.get("fixture_sha256") != plan["fixture_sha256"] or observed.get("verified") is not True:
        raise ValueError("fixture or observed digest does not match the frozen plan")
    actual = {"assets": observed.get("media"), "albums": observed.get("albums"), "comments": observed.get("comments")}
    if any(actual[key] != expected[key] for key in actual):
        raise ValueError(f"migration count mismatch: expected={expected}, observed={actual}")
    print(json.dumps({"reconciled": True, "plan_id": plan["plan_id"], **actual, "routes": expected["routes"]}, separators=(",", ":")))


def parser() -> argparse.ArgumentParser:
    root = argparse.ArgumentParser()
    commands = root.add_subparsers(dest="command", required=True)
    validate = commands.add_parser("validate"); validate.add_argument("--package", required=True); validate.set_defaults(func=command_validate)
    plan = commands.add_parser("plan"); plan.add_argument("--package", required=True); plan.add_argument("--backup", required=True); plan.add_argument("--out", required=True); plan.add_argument("--fixture-out", required=True); plan.set_defaults(func=command_plan)
    reconcile = commands.add_parser("reconcile"); reconcile.add_argument("--plan", required=True); reconcile.add_argument("--fixture", required=True); reconcile.add_argument("--observed", required=True); reconcile.set_defaults(func=command_reconcile)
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
