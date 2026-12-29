#!/usr/bin/env python3
"""Deterministic, exact-key media publication for local storage and Cloudflare R2."""

from __future__ import annotations

import argparse
import datetime as dt
import hashlib
import hmac
import json
import mimetypes
import os
import re
import shutil
import sys
import tempfile
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Any

SCHEMA = "apersite-media-manifest/1.0"
PLAN_SCHEMA = "apersite-media-plan/1.0"
LEDGER_SCHEMA = "apersite-media-ledger/1.0"
SHA_RE = re.compile(r"^[a-f0-9]{64}$")
KEY_RE = re.compile(r"^[A-Za-z0-9._/-]+$")


def canonical(value: Any) -> bytes:
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def safe_key(value: Any) -> str:
    if not isinstance(value, str) or not value or not KEY_RE.fullmatch(value) or value.startswith("/") or "\\" in value or "://" in value:
        raise ValueError(f"invalid object_key: {value!r}")
    if any(segment in ("", ".", "..") for segment in value.split("/")):
        raise ValueError(f"unsafe object_key segment: {value!r}")
    return value


def safe_source(root: Path, value: Any) -> Path:
    if not isinstance(value, str) or not value or Path(value).is_absolute():
        raise ValueError(f"source_path must be relative: {value!r}")
    resolved = (root / value).resolve()
    if not resolved.is_relative_to(root.resolve()) or not resolved.is_file():
        raise ValueError(f"source_path escapes the manifest root or is missing: {value!r}")
    return resolved


def load_json(path: Path) -> dict[str, Any]:
    value = json.loads(path.read_text(encoding="utf-8"))
    if not isinstance(value, dict):
        raise ValueError(f"JSON root must be an object: {path}")
    return value


def validate_manifest(path: Path) -> tuple[dict[str, Any], list[dict[str, Any]]]:
    manifest = load_json(path)
    if manifest.get("manifest_schema") != SCHEMA or not isinstance(manifest.get("assets"), list):
        raise ValueError(f"manifest_schema must be {SCHEMA}")
    root = path.resolve().parent
    assets_seen: set[str] = set()
    variants_seen: set[tuple[str, str]] = set()
    keys_seen: set[str] = set()
    objects: list[dict[str, Any]] = []
    for asset in manifest["assets"]:
        if not isinstance(asset, dict):
            raise ValueError("every asset must be an object")
        asset_id = asset.get("asset_id")
        if not isinstance(asset_id, str) or not SHA_RE.fullmatch(asset_id) or asset.get("source_sha256") != asset_id:
            raise ValueError("asset_id/source_sha256 must be the same lowercase SHA-256")
        if asset_id in assets_seen:
            raise ValueError(f"duplicate asset_id: {asset_id}")
        assets_seen.add(asset_id)
        source = safe_source(root, asset.get("source_path"))
        if sha256_file(source) != asset_id:
            raise ValueError(f"source bytes do not match asset_id: {asset_id}")
        variants = asset.get("variants")
        if not isinstance(variants, list) or not variants:
            raise ValueError(f"asset {asset_id} requires variants")
        for variant in variants:
            if not isinstance(variant, dict) or not isinstance(variant.get("variant"), str) or not variant["variant"]:
                raise ValueError("variant name is required")
            identity = (asset_id, variant["variant"])
            if identity in variants_seen:
                raise ValueError(f"duplicate variant: {identity}")
            variants_seen.add(identity)
            delivery = safe_source(root, variant.get("source_path"))
            delivery_sha = variant.get("delivery_sha256")
            if not isinstance(delivery_sha, str) or not SHA_RE.fullmatch(delivery_sha) or sha256_file(delivery) != delivery_sha:
                raise ValueError(f"delivery hash mismatch: {identity}")
            key = safe_key(variant.get("object_key"))
            if asset_id not in key or key in keys_seen:
                raise ValueError(f"object_key must be unique and contain asset_id: {key}")
            keys_seen.add(key)
            width, height = variant.get("width"), variant.get("height")
            if width is not None and (not isinstance(width, int) or width < 1):
                raise ValueError(f"invalid width: {identity}")
            if height is not None and (not isinstance(height, int) or height < 1):
                raise ValueError(f"invalid height: {identity}")
            objects.append({
                "asset_id": asset_id,
                "variant": variant["variant"],
                "source_path": str(delivery),
                "delivery_sha256": delivery_sha,
                "object_key": key,
                "size": delivery.stat().st_size,
                "mime_type": str(variant.get("mime_type") or mimetypes.guess_type(delivery.name)[0] or "application/octet-stream"),
                "format": str(variant.get("format") or ""),
                "width": width,
                "height": height,
                "cache_control": str(variant.get("cache_control") or "public, max-age=31536000, immutable"),
            })
    objects.sort(key=lambda item: item["object_key"])
    return manifest, objects


def plan_digest(plan: dict[str, Any]) -> str:
    unsigned = {key: value for key, value in plan.items() if key != "plan_digest"}
    return "sha256:" + hashlib.sha256(canonical(unsigned)).hexdigest()


def load_plan(path: Path) -> dict[str, Any]:
    plan = load_json(path)
    if plan.get("plan_schema") != PLAN_SCHEMA or plan.get("driver") not in ("local", "r2") or not isinstance(plan.get("objects"), list):
        raise ValueError("invalid media plan schema")
    if plan.get("expected_count") != len(plan["objects"]) or plan.get("plan_digest") != plan_digest(plan):
        raise ValueError("media plan digest/count mismatch")
    keys = [safe_key(item.get("object_key")) for item in plan["objects"]]
    if len(keys) != len(set(keys)):
        raise ValueError("media plan contains duplicate keys")
    for item in plan["objects"]:
        source = Path(str(item.get("source_path", "")))
        if not source.is_file() or sha256_file(source) != item.get("delivery_sha256"):
            raise ValueError(f"plan source drift: {source}")
    return plan


def write_new(path: Path, value: dict[str, Any]) -> None:
    if path.exists():
        raise FileExistsError(f"refusing to overwrite: {path}")
    path.parent.mkdir(parents=True, exist_ok=True)
    payload = json.dumps(value, ensure_ascii=False, indent=2, sort_keys=True) + "\n"
    with tempfile.NamedTemporaryFile("w", encoding="utf-8", newline="\n", dir=path.parent, delete=False) as handle:
        handle.write(payload)
        temporary = Path(handle.name)
    temporary.replace(path)


class LocalBackend:
    def __init__(self, root: Path):
        self.root = root.resolve()
        self.root.mkdir(parents=True, exist_ok=True)

    def target(self, key: str) -> Path:
        target = (self.root / safe_key(key)).resolve()
        if not target.is_relative_to(self.root):
            raise ValueError(f"target escapes local root: {key}")
        return target

    def head(self, key: str) -> dict[str, Any] | None:
        target = self.target(key)
        return None if not target.is_file() else {"sha256": sha256_file(target), "size": target.stat().st_size}

    def put(self, item: dict[str, Any]) -> str:
        target = self.target(item["object_key"])
        existing = self.head(item["object_key"])
        if existing:
            if existing["sha256"] != item["delivery_sha256"]:
                raise RuntimeError(f"refusing to overwrite different bytes: {item['object_key']}")
            return "reused"
        target.parent.mkdir(parents=True, exist_ok=True)
        with tempfile.NamedTemporaryFile("wb", dir=target.parent, delete=False) as handle:
            temporary = Path(handle.name)
        shutil.copyfile(item["source_path"], temporary)
        if sha256_file(temporary) != item["delivery_sha256"]:
            temporary.unlink(missing_ok=True)
            raise RuntimeError(f"copy hash mismatch: {item['object_key']}")
        temporary.replace(target)
        return "created"

    def delete(self, key: str) -> None:
        self.target(key).unlink()


class R2Backend:
    def __init__(self) -> None:
        self.endpoint = os.environ.get("APER_R2_ENDPOINT", "").rstrip("/")
        self.bucket = os.environ.get("APER_R2_BUCKET", "")
        self.access = os.environ.get("APER_R2_ACCESS_KEY_ID", "")
        self.secret = os.environ.get("APER_R2_SECRET_ACCESS_KEY", "")
        endpoint = urllib.parse.urlsplit(self.endpoint)
        if (endpoint.scheme != "https" or not endpoint.hostname or endpoint.username is not None or endpoint.password is not None or endpoint.path not in ("", "/") or endpoint.query or endpoint.fragment or not re.fullmatch(r"[A-Za-z0-9._-]+", self.bucket) or not self.access or not self.secret):
            raise RuntimeError("R2 requires HTTPS endpoint, safe bucket, access key ID, and secret from environment")

    def signed(self, method: str, key: str, payload_hash: str, headers: dict[str, str], now: dt.datetime | None = None) -> urllib.request.Request:
        now = now or dt.datetime.now(dt.timezone.utc)
        parsed = urllib.parse.urlsplit(self.endpoint)
        encoded_key = "/".join(urllib.parse.quote(segment, safe="~") for segment in safe_key(key).split("/"))
        uri = f"/{urllib.parse.quote(self.bucket, safe='')}/{encoded_key}"
        amz_date, date = now.strftime("%Y%m%dT%H%M%SZ"), now.strftime("%Y%m%d")
        normalized = {k.lower(): " ".join(v.strip().split()) for k, v in headers.items()}
        normalized.update({"host": parsed.netloc, "x-amz-content-sha256": payload_hash, "x-amz-date": amz_date})
        signed_headers = ";".join(sorted(normalized))
        canonical_headers = "".join(f"{key}:{normalized[key]}\n" for key in sorted(normalized))
        canonical_request = "\n".join((method, uri, "", canonical_headers, signed_headers, payload_hash))
        scope = f"{date}/auto/s3/aws4_request"
        string_to_sign = "AWS4-HMAC-SHA256\n" + amz_date + "\n" + scope + "\n" + hashlib.sha256(canonical_request.encode()).hexdigest()
        key_date = hmac.new(("AWS4" + self.secret).encode(), date.encode(), hashlib.sha256).digest()
        key_region = hmac.new(key_date, b"auto", hashlib.sha256).digest()
        key_service = hmac.new(key_region, b"s3", hashlib.sha256).digest()
        signing_key = hmac.new(key_service, b"aws4_request", hashlib.sha256).digest()
        signature = hmac.new(signing_key, string_to_sign.encode(), hashlib.sha256).hexdigest()
        normalized["authorization"] = f"AWS4-HMAC-SHA256 Credential={self.access}/{scope}, SignedHeaders={signed_headers}, Signature={signature}"
        return urllib.request.Request(self.endpoint + uri, method=method, headers=normalized)

    def head(self, key: str) -> dict[str, Any] | None:
        request = self.signed("HEAD", key, hashlib.sha256(b"").hexdigest(), {})
        try:
            with urllib.request.urlopen(request, timeout=30) as response:
                return {"sha256": response.headers.get("x-amz-meta-sha256", ""), "size": int(response.headers.get("Content-Length", "0"))}
        except urllib.error.HTTPError as error:
            if error.code == 404:
                return None
            raise

    def put(self, item: dict[str, Any]) -> str:
        existing = self.head(item["object_key"])
        if existing:
            if existing["sha256"] != item["delivery_sha256"]:
                raise RuntimeError(f"refusing to overwrite different R2 object: {item['object_key']}")
            return "reused"
        data = Path(item["source_path"]).read_bytes()
        headers = {"content-type": item["mime_type"], "cache-control": item["cache_control"], "x-amz-meta-sha256": item["delivery_sha256"]}
        request = self.signed("PUT", item["object_key"], hashlib.sha256(data).hexdigest(), headers)
        request.data = data
        with urllib.request.urlopen(request, timeout=120):
            pass
        return "created"

    def delete(self, key: str) -> None:
        request = self.signed("DELETE", key, hashlib.sha256(b"").hexdigest(), {})
        with urllib.request.urlopen(request, timeout=30):
            pass


def backend(plan: dict[str, Any], target_root: str | None):
    if plan["driver"] == "local":
        if not target_root:
            raise ValueError("--target-root is required for local driver")
        return LocalBackend(Path(target_root))
    return R2Backend()


def command_validate(args: argparse.Namespace) -> None:
    _, objects = validate_manifest(Path(args.manifest))
    print(json.dumps({"valid": True, "schema": SCHEMA, "objects": len(objects)}, separators=(",", ":")))


def command_plan(args: argparse.Namespace) -> None:
    path = Path(args.manifest).resolve()
    _, objects = validate_manifest(path)
    plan: dict[str, Any] = {
        "plan_schema": PLAN_SCHEMA,
        "created_at": dt.datetime.now(dt.timezone.utc).isoformat(),
        "driver": args.driver,
        "manifest_path": str(path),
        "manifest_sha256": sha256_file(path),
        "expected_count": len(objects),
        "objects": objects,
    }
    plan["plan_id"] = hashlib.sha256(canonical({"driver": args.driver, "manifest_sha256": plan["manifest_sha256"], "objects": objects})).hexdigest()
    plan["plan_digest"] = plan_digest(plan)
    write_new(Path(args.out), plan)
    print(json.dumps({"dry_run": True, "plan_id": plan["plan_id"], "objects": len(objects), "driver": args.driver}, separators=(",", ":")))


def command_apply(args: argparse.Namespace) -> None:
    plan = load_plan(Path(args.plan))
    if plan.get("driver") == "r2" and os.environ.get("APER_OSS_ENABLE_REAL_R2") != "1":
        raise RuntimeError("Real R2 operations disabled; set APER_OSS_ENABLE_REAL_R2=1 only for your own approved test bucket")
    store = backend(plan, args.target_root)
    preflight = [(item, store.head(item["object_key"])) for item in plan["objects"]]
    for item, state in preflight:
        if state and state.get("sha256") != item["delivery_sha256"]:
            raise RuntimeError(f"preflight found different bytes: {item['object_key']}")
    entries = []
    for item, _ in preflight:
        outcome = store.put(item)
        entries.append({"object_key": item["object_key"], "delivery_sha256": item["delivery_sha256"], "outcome": outcome})
    ledger = {"ledger_schema": LEDGER_SCHEMA, "plan_id": plan["plan_id"], "plan_digest": plan["plan_digest"], "driver": plan["driver"], "entries": entries}
    write_new(Path(args.ledger), ledger)
    print(json.dumps({"applied": len(entries), "created": sum(x["outcome"] == "created" for x in entries), "reused": sum(x["outcome"] == "reused" for x in entries)}, separators=(",", ":")))


def command_reconcile(args: argparse.Namespace) -> None:
    plan = load_plan(Path(args.plan))
    if plan.get("driver") == "r2" and os.environ.get("APER_OSS_ENABLE_REAL_R2") != "1":
        raise RuntimeError("Real R2 operations disabled; set APER_OSS_ENABLE_REAL_R2=1 only for your own approved test bucket")
    store = backend(plan, args.target_root)
    mismatches = []
    for item in plan["objects"]:
        state = store.head(item["object_key"])
        if not state or state.get("sha256") != item["delivery_sha256"] or state.get("size") != item["size"]:
            mismatches.append(item["object_key"])
    if mismatches:
        raise RuntimeError("reconcile mismatch: " + ",".join(mismatches))
    print(json.dumps({"reconciled": len(plan["objects"]), "mismatches": 0}, separators=(",", ":")))


def command_rollback(args: argparse.Namespace) -> None:
    plan = load_plan(Path(args.plan))
    ledger = load_json(Path(args.ledger))
    if ledger.get("ledger_schema") != LEDGER_SCHEMA or ledger.get("plan_id") != plan["plan_id"] or ledger.get("plan_digest") != plan["plan_digest"] or ledger.get("driver") != plan["driver"]:
        raise ValueError("ledger does not match the frozen plan")
    entries = ledger.get("entries")
    if not isinstance(entries, list) or len(entries) != plan["expected_count"]:
        raise ValueError("ledger entry count does not match the frozen plan")
    planned = {item["object_key"]: item["delivery_sha256"] for item in plan["objects"]}
    ledger_keys: set[str] = set()
    for entry in entries:
        if not isinstance(entry, dict):
            raise ValueError("ledger entries must be objects")
        key = safe_key(entry.get("object_key"))
        if key in ledger_keys or planned.get(key) != entry.get("delivery_sha256") or entry.get("outcome") not in ("created", "reused"):
            raise ValueError("ledger contains an unplanned, duplicate, or altered object")
        ledger_keys.add(key)
    if ledger_keys != set(planned):
        raise ValueError("ledger exact object set does not match the frozen plan")
    if plan.get("driver") == "r2" and os.environ.get("APER_OSS_ENABLE_REAL_R2") != "1":
        raise RuntimeError("Real R2 operations disabled; set APER_OSS_ENABLE_REAL_R2=1 only for your own approved test bucket")
    store = backend(plan, args.target_root)
    created = [entry for entry in entries if entry.get("outcome") == "created"]
    for entry in created:
        state = store.head(safe_key(entry.get("object_key")))
        if not state or state.get("sha256") != entry.get("delivery_sha256"):
            raise RuntimeError(f"rollback precondition failed: {entry.get('object_key')}")
    for entry in created:
        store.delete(entry["object_key"])
    print(json.dumps({"rolled_back": len(created), "preserved_reused": len(entries) - len(created)}, separators=(",", ":")))


def command_signing_fixture(args: argparse.Namespace) -> None:
    values = {"APER_R2_ENDPOINT": "https://example.r2.cloudflarestorage.com", "APER_R2_BUCKET": "fixture", "APER_R2_ACCESS_KEY_ID": "AKIDEXAMPLE", "APER_R2_SECRET_ACCESS_KEY": "secret-fixture"}
    previous = {key: os.environ.get(key) for key in values}
    try:
        os.environ.update(values)
        request = R2Backend().signed("PUT", "fixtures/aa/object.txt", hashlib.sha256(b"fixture").hexdigest(), {"content-type": "text/plain"}, dt.datetime(2026, 8, 20, tzinfo=dt.timezone.utc))
        auth = request.headers["Authorization"]
        print(json.dumps({"url": request.full_url, "authorization_sha256": hashlib.sha256(auth.encode()).hexdigest(), "signed_headers": auth.split("SignedHeaders=", 1)[1].split(",", 1)[0]}, separators=(",", ":")))
    finally:
        for key, value in previous.items():
            if value is None:
                os.environ.pop(key, None)
            else:
                os.environ[key] = value


def parser() -> argparse.ArgumentParser:
    root = argparse.ArgumentParser()
    commands = root.add_subparsers(dest="command", required=True)
    validate = commands.add_parser("validate"); validate.add_argument("--manifest", required=True); validate.set_defaults(func=command_validate)
    plan = commands.add_parser("plan"); plan.add_argument("--manifest", required=True); plan.add_argument("--driver", choices=("local", "r2"), required=True); plan.add_argument("--out", required=True); plan.set_defaults(func=command_plan)
    apply = commands.add_parser("apply"); apply.add_argument("--plan", required=True); apply.add_argument("--ledger", required=True); apply.add_argument("--target-root"); apply.set_defaults(func=command_apply)
    reconcile = commands.add_parser("reconcile"); reconcile.add_argument("--plan", required=True); reconcile.add_argument("--target-root"); reconcile.set_defaults(func=command_reconcile)
    rollback = commands.add_parser("rollback"); rollback.add_argument("--plan", required=True); rollback.add_argument("--ledger", required=True); rollback.add_argument("--target-root"); rollback.set_defaults(func=command_rollback)
    signing = commands.add_parser("signing-fixture"); signing.set_defaults(func=command_signing_fixture)
    return root


def main() -> int:
    try:
        args = parser().parse_args()
        args.func(args)
        return 0
    except Exception as error:  # CLI boundary
        print(f"ERROR: {error}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
