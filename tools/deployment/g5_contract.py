#!/usr/bin/env python3
"""Validate a secret-free G5 environment contract and render a non-executing plan."""

from __future__ import annotations

import argparse
import hashlib
import json
import re
import sys
import tempfile
from datetime import datetime
from pathlib import Path
from typing import Any
from urllib.parse import urlsplit

SCHEMA = "apersite-g5-environment/1.0"
PLAN_SCHEMA = "apersite-g5-deployment-plan/1.0"
STATUSES = {"BLOCKED", "READY"}
TAG_RE = re.compile(r"^p3-v\d+\.\d+\.\d+-rc\.\d+$")
SHA_RE = re.compile(r"^[a-f0-9]{40}$")
DIGEST_RE = re.compile(r"^sha256:[a-f0-9]{64}$")
HOST_KEY_RE = re.compile(r"^SHA256:[A-Za-z0-9+/]{20,}={0,2}$")
HOST_ALIAS_RE = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$")
SSH_USER_RE = re.compile(r"^[a-z_][a-z0-9_-]{0,31}$")
DNS_NAME_RE = re.compile(r"^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$")
BUCKET_ALIAS_RE = re.compile(r"^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$")
VARIABLE_RE = re.compile(r"^[A-Z][A-Z0-9_]+$")
PLACEHOLDER_RE = re.compile(r"^(?:<[^>]+>|TODO(?:[_ -].*)?|TBD|PENDING)$", re.IGNORECASE)
SECRET_VALUE_PATTERNS = (
    re.compile(r"-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----"),
    re.compile(r"gh[opsu]_[A-Za-z0-9_]{20,}"),
    re.compile(r"AKIA[0-9A-Z]{16}"),
    re.compile(r"\bBearer\s+[A-Za-z0-9._~-]{12,}", re.IGNORECASE),
)
ENVIRONMENT_NAME_FIELD = "required_environment_variable_names"
FORBIDDEN_KEY_RE = re.compile(r"(?:password|private[_-]?key|secret|token|credential[_-]?value)", re.IGNORECASE)
EXPECTED_BOUNDARIES = {
    "datadir_copy": 0,
    "dns_production_changes": 0,
    "legacy_site_writes": 0,
    "production_cutover": 0,
    "production_writes": 0,
}
REQUIRED_ACTIONS = {"oci_amd_validation_deploy", "r2_validation"}
REQUIRED_VARIABLES = {
    "APER_MEDIA_DRIVER",
    "APER_MEDIA_PUBLIC_BASE_URL",
    "APER_R2_ACCESS_KEY_ID",
    "APER_R2_BUCKET",
    "APER_R2_ENDPOINT",
    "APER_R2_SECRET_ACCESS_KEY",
    "MARIADB_DATABASE",
    "MARIADB_PASSWORD",
    "MARIADB_ROOT_PASSWORD",
    "MARIADB_USER",
    "WP_ADMIN_EMAIL",
    "WP_ADMIN_PASSWORD",
    "WP_ADMIN_USER",
    "WP_HOME",
    "WP_SITEURL",
    "WP_SITE_TITLE",
}


def canonical(value: Any) -> bytes:
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")


def contract_digest(contract: dict[str, Any]) -> str:
    return "sha256:" + hashlib.sha256(canonical(contract)).hexdigest()


def required_mapping(value: Any, label: str) -> dict[str, Any]:
    if not isinstance(value, dict):
        raise ValueError(f"{label} must be an object")
    return value


def exact_keys(value: dict[str, Any], expected: set[str], label: str) -> None:
    if set(value) != expected:
        raise ValueError(f"{label} field set drift")


def required_text(value: Any, label: str, *, ready: bool = False) -> str:
    if not isinstance(value, str) or not value.strip():
        raise ValueError(f"{label} must be a non-empty string")
    text = value.strip()
    if ready and PLACEHOLDER_RE.fullmatch(text):
        raise ValueError(f"READY contract contains placeholder: {label}")
    return text


def https_url(value: Any, label: str, *, host: str | None = None, ready: bool = False) -> str:
    text = required_text(value, label, ready=ready)
    if not ready and PLACEHOLDER_RE.fullmatch(text):
        return text
    parts = urlsplit(text)
    if parts.scheme != "https" or not parts.hostname or parts.username or parts.password or parts.query or parts.fragment:
        raise ValueError(f"{label} must be a credential-free HTTPS URL")
    if host and parts.hostname.lower() != host:
        raise ValueError(f"{label} must use {host}")
    return text


def reject_sensitive_values(value: Any, path: tuple[str, ...] = ()) -> None:
    if isinstance(value, dict):
        for key, item in value.items():
            if key != ENVIRONMENT_NAME_FIELD and FORBIDDEN_KEY_RE.search(key):
                raise ValueError(f"secret-bearing field names are forbidden: {'.'.join((*path, key))}")
            reject_sensitive_values(item, (*path, key))
    elif isinstance(value, list):
        for index, item in enumerate(value):
            reject_sensitive_values(item, (*path, str(index)))
    elif isinstance(value, str):
        for pattern in SECRET_VALUE_PATTERNS:
            if pattern.search(value):
                raise ValueError(f"secret-looking value is forbidden: {'.'.join(path)}")


def validate_contract(contract: Any, *, require_ready: bool = False) -> dict[str, Any]:
    value = required_mapping(contract, "contract")
    reject_sensitive_values(value)
    exact_keys(
        value,
        {
            "environment_contract_schema", "status", "issued_at", "remote_write_gate",
            "contains_sensitive_values", "authorization", "release", "target", "dns", "r2",
            ENVIRONMENT_NAME_FIELD, "required_ports", "rollback", "network_acceptance", "boundaries",
        },
        "contract",
    )
    if value.get("environment_contract_schema") != SCHEMA:
        raise ValueError("environment contract schema mismatch")
    status = value.get("status")
    if status not in STATUSES:
        raise ValueError("status must be BLOCKED or READY")
    ready = status == "READY"
    if require_ready and not ready:
        raise ValueError("remote action requires a READY environment contract")
    if value.get("contains_sensitive_values") is not False:
        raise ValueError("contract must declare contains_sensitive_values=false")
    if value.get("boundaries") != EXPECTED_BOUNDARIES:
        raise ValueError("G5 boundary contract drift")
    if value.get("remote_write_gate") != ("OPEN" if ready else "CLOSED_PENDING_P3_003B_REPORT"):
        raise ValueError("remote write gate does not match contract status")

    issued_at = value.get("issued_at")
    if ready:
        try:
            datetime.fromisoformat(required_text(issued_at, "issued_at", ready=True).replace("Z", "+00:00"))
        except ValueError as error:
            raise ValueError("READY contract issued_at must be ISO-8601") from error
    elif issued_at is not None:
        raise ValueError("BLOCKED contract issued_at must be null")

    release = required_mapping(value.get("release"), "release")
    exact_keys(release, {"git_tag", "git_sha", "manifest_digest", "platform"}, "release")
    if not TAG_RE.fullmatch(required_text(release.get("git_tag"), "release.git_tag")):
        raise ValueError("release.git_tag is invalid")
    if not SHA_RE.fullmatch(required_text(release.get("git_sha"), "release.git_sha")):
        raise ValueError("release.git_sha is invalid")
    if not DIGEST_RE.fullmatch(required_text(release.get("manifest_digest"), "release.manifest_digest")):
        raise ValueError("release.manifest_digest is invalid")
    if release.get("platform") != "linux/amd64":
        raise ValueError("G5 primary target must be linux/amd64")

    approval = required_mapping(value.get("authorization"), "authorization")
    exact_keys(approval, {"approved", "scope_limited", "authorization_record", "allowed_actions"}, "authorization")
    actions = approval.get("allowed_actions")
    if not isinstance(actions, list) or len(actions) != len(set(actions)) or any(not isinstance(item, str) for item in actions):
        raise ValueError("authorization.allowed_actions must be a string list")
    if ready:
        if approval.get("approved") is not True or approval.get("scope_limited") is not True:
            raise ValueError("READY contract requires explicit scope-limited approval")
        required_text(approval.get("authorization_record"), "authorization.authorization_record", ready=True)
        if not REQUIRED_ACTIONS.issubset(set(actions)):
            raise ValueError("READY contract lacks required G5 actions")
        if {"production_cutover", "legacy_site_write", "production_dns_change"}.intersection(actions):
            raise ValueError("READY contract contains forbidden production actions")
    elif approval.get("approved") is not False or actions:
        raise ValueError("BLOCKED contract cannot contain approval or allowed actions")

    target = required_mapping(value.get("target"), "target")
    exact_keys(target, {"environment", "architecture", "public_base_url", "health_url", "ssh_port", "ssh_host_alias", "ssh_user", "host_key_sha256", "deploy_root"}, "target")
    if target.get("environment") != "oci-amd-validation" or target.get("architecture") != "linux/amd64":
        raise ValueError("target environment or architecture drift")
    public_base = https_url(target.get("public_base_url"), "target.public_base_url", host="photos.example.test", ready=ready)
    health_url = https_url(target.get("health_url"), "target.health_url", host="photos.example.test", ready=ready)
    if ready and urlsplit(public_base).path not in ("", "/"):
        raise ValueError("target.public_base_url must not contain a path")
    if ready and urlsplit(health_url).path != "/healthz":
        raise ValueError("target.health_url must use /healthz")
    if type(target.get("ssh_port")) is not int or not 1 <= target["ssh_port"] <= 65535:
        raise ValueError("target.ssh_port is invalid")
    ssh_host_alias = required_text(target.get("ssh_host_alias"), "target.ssh_host_alias", ready=ready)
    ssh_user = required_text(target.get("ssh_user"), "target.ssh_user", ready=ready)
    if ready and not HOST_ALIAS_RE.fullmatch(ssh_host_alias):
        raise ValueError("target.ssh_host_alias is invalid")
    if ready and not SSH_USER_RE.fullmatch(ssh_user):
        raise ValueError("target.ssh_user is invalid")
    host_key = required_text(target.get("host_key_sha256"), "target.host_key_sha256", ready=ready)
    if ready and not HOST_KEY_RE.fullmatch(host_key):
        raise ValueError("target.host_key_sha256 must be an SSH SHA256 fingerprint")
    deploy_root = required_text(target.get("deploy_root"), "target.deploy_root", ready=ready)
    if ready and (not deploy_root.startswith("/") or ".." in deploy_root.split("/")):
        raise ValueError("target.deploy_root must be an absolute safe path")

    dns = required_mapping(value.get("dns"), "dns")
    exact_keys(dns, {"validation_record", "media_record", "production_records_unchanged"}, "dns")
    if dns.get("validation_record") != "photos.example.test" or dns.get("production_records_unchanged") is not True:
        raise ValueError("DNS validation/production boundary drift")
    media_record = required_text(dns.get("media_record"), "dns.media_record", ready=ready)
    if ready and not DNS_NAME_RE.fullmatch(media_record):
        raise ValueError("dns.media_record must be a DNS name")
    if ready and media_record in {"example.test", "www.example.test", "photos.example.test"}:
        raise ValueError("R2 media record must be an independent validation domain")

    r2 = required_mapping(value.get("r2"), "r2")
    exact_keys(r2, {"enabled", "r2_dev_allowed", "bucket_alias", "endpoint", "custom_domain", "object_prefix"}, "r2")
    if r2.get("enabled") is not True or r2.get("r2_dev_allowed") is not False:
        raise ValueError("R2 validation must be enabled and r2.dev forbidden")
    bucket_alias = required_text(r2.get("bucket_alias"), "r2.bucket_alias", ready=ready)
    endpoint = https_url(r2.get("endpoint"), "r2.endpoint", ready=ready)
    custom_domain = https_url(r2.get("custom_domain"), "r2.custom_domain", ready=ready)
    if ready and not BUCKET_ALIAS_RE.fullmatch(bucket_alias):
        raise ValueError("r2.bucket_alias is invalid")
    if ready and not (urlsplit(endpoint).hostname or "").endswith(".r2.cloudflarestorage.com"):
        raise ValueError("r2.endpoint must be a Cloudflare R2 HTTPS endpoint")
    if ready and urlsplit(endpoint).path not in ("", "/"):
        raise ValueError("r2.endpoint must not contain a path")
    if ready and (urlsplit(custom_domain).hostname or "").endswith(".r2.dev"):
        raise ValueError("R2 Custom Domain cannot use r2.dev")
    if ready and (urlsplit(custom_domain).hostname or "").lower() != media_record.lower():
        raise ValueError("r2.custom_domain must match dns.media_record")
    prefix = required_text(r2.get("object_prefix"), "r2.object_prefix", ready=ready)
    if ready and (prefix.startswith("/") or ".." in prefix.split("/") or not prefix.endswith("/")):
        raise ValueError("r2.object_prefix must be a safe relative prefix ending in slash")

    variables = value.get(ENVIRONMENT_NAME_FIELD)
    if not isinstance(variables, list) or len(variables) != len(set(variables)) or set(variables) != REQUIRED_VARIABLES or any(not VARIABLE_RE.fullmatch(item) for item in variables):
        raise ValueError("required environment variable name set drift")
    ports = value.get("required_ports")
    if not isinstance(ports, list) or len(ports) != len(set(ports)) or not {22, 80, 443}.issubset(set(ports)) or any(type(item) is not int or not 1 <= item <= 65535 for item in ports):
        raise ValueError("required_ports must include 22, 80, and 443")

    rollback = required_mapping(value.get("rollback"), "rollback")
    exact_keys(rollback, {"approved", "backup_manifest_required", "before_backup_required", "fallback_action", "restore_drill_required"}, "rollback")
    for key in ("before_backup_required", "backup_manifest_required", "restore_drill_required"):
        if rollback.get(key) is not True:
            raise ValueError(f"rollback.{key} must be true")
    required_text(rollback.get("fallback_action"), "rollback.fallback_action", ready=ready)
    if rollback.get("approved") is not ready:
        raise ValueError("rollback approval must match contract status")

    network = required_mapping(value.get("network_acceptance"), "network_acceptance")
    expected_network = {
        "carriers": ["China Mobile", "China Telecom", "China Unicom"],
        "regions_minimum": 2,
        "continuous_days": 14,
        "peak_window": "20:00-23:30 Asia/Shanghai",
        "http_success_rate_minimum": 0.99,
        "carrier_success_rate_minimum": 0.98,
        "page_ttfb_p95_seconds_maximum": 2,
        "comment_p95_seconds_maximum": 4,
        "oom_maximum": 0,
        "video_range_status": 206,
    }
    if network != expected_network:
        raise ValueError("network acceptance threshold drift")
    return value


def deployment_plan(contract: dict[str, Any]) -> dict[str, Any]:
    value = validate_contract(contract, require_ready=True)
    target, release, r2 = value["target"], value["release"], value["r2"]
    return {
        "deployment_plan_schema": PLAN_SCHEMA,
        "execution_enabled": False,
        "contract_digest": contract_digest(value),
        "release": release,
        "target": {
            "environment": target["environment"],
            "ssh_host_alias": target["ssh_host_alias"],
            "ssh_user": target["ssh_user"],
            "ssh_port": target["ssh_port"],
            "host_key_sha256": target["host_key_sha256"],
            "deploy_root": target["deploy_root"],
            "public_base_url": target["public_base_url"],
            "health_url": target["health_url"],
            "r2_custom_domain": r2["custom_domain"],
            "r2_object_prefix": r2["object_prefix"],
        },
        "steps": [
            {"id": "verify-identity", "action": "verify tag, SHA, manifest digest, checksums, host fingerprint, and linux/amd64", "mutation": False},
            {"id": "backup-before", "action": "create and verify logical DB, media, and non-secret config backup manifest", "mutation": True},
            {"id": "stage-release", "action": "stage the immutable source archive in a new release directory", "mutation": True},
            {"id": "start-validation-stack", "action": "start isolated apersite-new validation services from the staged release", "mutation": True},
            {"id": "migrate", "action": "run schema preflight then the reversible migration", "mutation": True},
            {"id": "verify-public-entry", "action": "verify approved validation DNS, TLS, /healthz, and the independent R2 Custom Domain", "mutation": False},
            {"id": "smoke", "action": "run health, L1/L2/L3, comments, R2 Range, restart, and restore checks", "mutation": False},
            {"id": "observe", "action": "begin 14-day AMD, R2, carrier, peak-window, OOM, and 5xx evidence collection", "mutation": False},
        ],
        "rollback": value["rollback"],
        "boundaries": value["boundaries"],
        "note": "This artifact is a reviewed plan only. It contains no secret values and executes no remote command.",
    }


def write_new(path: Path, value: dict[str, Any]) -> None:
    if path.exists():
        raise FileExistsError(f"refusing to overwrite: {path}")
    path.parent.mkdir(parents=True, exist_ok=True)
    payload = json.dumps(value, ensure_ascii=False, indent=2, sort_keys=True) + "\n"
    with tempfile.NamedTemporaryFile("w", encoding="utf-8", newline="\n", dir=path.parent, delete=False) as handle:
        handle.write(payload)
        temporary = Path(handle.name)
    temporary.replace(path)


def load(path: str) -> dict[str, Any]:
    return json.loads(Path(path).read_text(encoding="utf-8"))


def command_validate(args: argparse.Namespace) -> None:
    value = validate_contract(load(args.contract), require_ready=args.require_ready)
    print(json.dumps({"validated": True, "status": value["status"], "remote_write_gate": value["remote_write_gate"], "contract_digest": contract_digest(value)}, separators=(",", ":")))


def command_render(args: argparse.Namespace) -> None:
    plan = deployment_plan(load(args.contract))
    write_new(Path(args.out).resolve(), plan)
    print(json.dumps({"rendered": True, "execution_enabled": False, "contract_digest": plan["contract_digest"], "out": str(Path(args.out).resolve())}, separators=(",", ":")))


def parser() -> argparse.ArgumentParser:
    root = argparse.ArgumentParser()
    commands = root.add_subparsers(dest="command", required=True)
    validate = commands.add_parser("validate")
    validate.add_argument("--contract", required=True)
    validate.add_argument("--require-ready", action="store_true")
    validate.set_defaults(func=command_validate)
    render = commands.add_parser("render-plan")
    render.add_argument("--contract", required=True)
    render.add_argument("--out", required=True)
    render.set_defaults(func=command_render)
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
