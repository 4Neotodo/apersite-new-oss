#!/usr/bin/env python3
"""Collect and evaluate fail-closed G5 OCI/R2 validation evidence."""

from __future__ import annotations

import argparse
import hashlib
import ipaddress
import json
import math
import re
import socket
import ssl
import sys
import tempfile
import time
import uuid
from datetime import date, datetime, timedelta, timezone
from pathlib import Path
from typing import Any
from urllib.parse import urlsplit

REPO_ROOT = Path(__file__).resolve().parents[2]
if str(REPO_ROOT) not in sys.path:
    sys.path.insert(0, str(REPO_ROOT))

from tools.deployment import g5_contract  # noqa: E402

ENDPOINT_SCHEMA = "apersite-g5-endpoint-observation/1.0"
HOST_DAY_SCHEMA = "apersite-g5-host-day/1.0"
RECOVERY_SCHEMA = "apersite-g5-recovery/1.0"
REPORT_SCHEMA = "apersite-g5-candidate-gate/1.0"
MAX_RESPONSE_BYTES = 64 * 1024 * 1024

FIXED_RELEASE = {
    "git_tag": "p3-v0.1.0-rc.1",
    "git_sha": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
    "manifest_digest": "sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb",
}
CARRIERS = ("China Mobile", "China Telecom", "China Unicom")
REGION_GROUPS = {"south_china", "other"}
TIME_WINDOWS = {"morning", "afternoon", "peak"}
PAGE_ROLE = "page"
COMMENT_ROLES = {"comment_get", "comment_post"}
R2_ROLES = {"r2_thumbnail", "r2_viewer", "r2_large", "r2_poster", "r2_video_range"}
ROLES = {PAGE_ROLE, *COMMENT_ROLES, *R2_ROLES}
CACHE_MODES = {"NA", "MISS", "HIT"}
CACHE_RESULTS = {"NA", "MISS", "HIT", "UNKNOWN"}
ERROR_CLASSES = {None, "dns", "tcp", "tls", "http", "timeout", "protocol"}
SHA256_RE = re.compile(r"^[a-f0-9]{64}$")
UUID_RE = re.compile(r"^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$")
PROBE_ID_RE = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$")
SECRET_PATTERNS = (
    re.compile(r"-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----"),
    re.compile(r"gh[opsu]_[A-Za-z0-9_]{20,}"),
    re.compile(r"AKIA[0-9A-Z]{16}"),
    re.compile(r"\bBearer\s+[A-Za-z0-9._~-]{12,}", re.IGNORECASE),
)
ZERO_BOUNDARIES = {
    "datadir_copy": 0,
    "dns_production_changes": 0,
    "legacy_site_writes": 0,
    "production_cutover": 0,
    "production_writes": 0,
}
ENDPOINT_KEYS = {
    "observation_schema", "observation_id", "observed_at", "release", "probe",
    "target", "request", "result", "boundaries", "evidence_digest",
}


def canonical(value: Any) -> bytes:
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")


def digest(value: dict[str, Any]) -> str:
    unsigned = {key: item for key, item in value.items() if key != "evidence_digest"}
    return "sha256:" + hashlib.sha256(canonical(unsigned)).hexdigest()


def finalize(value: dict[str, Any]) -> dict[str, Any]:
    result = json.loads(json.dumps(value))
    result["evidence_digest"] = digest(result)
    return result


def digest_set(values: list[str]) -> str:
    return "sha256:" + hashlib.sha256(canonical(sorted(values))).hexdigest()


def report_digest(value: dict[str, Any]) -> str:
    unsigned = {key: item for key, item in value.items() if key != "report_digest"}
    return "sha256:" + hashlib.sha256(canonical(unsigned)).hexdigest()


def exact_keys(value: dict[str, Any], expected: set[str], label: str) -> None:
    if set(value) != expected:
        raise ValueError(f"{label} field set drift")


def mapping(value: Any, label: str) -> dict[str, Any]:
    if not isinstance(value, dict):
        raise ValueError(f"{label} must be an object")
    return value


def text(value: Any, label: str) -> str:
    if not isinstance(value, str) or not value.strip():
        raise ValueError(f"{label} must be a non-empty string")
    return value.strip()


def reject_secret_like(value: Any, path: tuple[str, ...] = ()) -> None:
    if isinstance(value, dict):
        for key, item in value.items():
            reject_secret_like(item, (*path, key))
    elif isinstance(value, list):
        for index, item in enumerate(value):
            reject_secret_like(item, (*path, str(index)))
    elif isinstance(value, str):
        for pattern in SECRET_PATTERNS:
            if pattern.search(value):
                raise ValueError(f"secret-looking value is forbidden: {'.'.join(path)}")


def validate_release(value: Any) -> dict[str, Any]:
    release = mapping(value, "release")
    exact_keys(release, set(FIXED_RELEASE), "release")
    if release != FIXED_RELEASE:
        raise ValueError("G5 fixed release identity drift")
    return release


def parse_observed_at(value: Any) -> datetime:
    raw = text(value, "observed_at")
    try:
        parsed = datetime.fromisoformat(raw.replace("Z", "+00:00"))
    except ValueError as error:
        raise ValueError("observed_at must be ISO-8601") from error
    if parsed.utcoffset() != timedelta(hours=8):
        raise ValueError("observed_at must use Asia/Shanghai +08:00 offset")
    return parsed


def classify_window(observed_at: datetime) -> str:
    minutes = observed_at.hour * 60 + observed_at.minute
    if 6 * 60 <= minutes < 12 * 60:
        return "morning"
    if 12 * 60 <= minutes < 20 * 60:
        return "afternoon"
    if 20 * 60 <= minutes <= 23 * 60 + 30:
        return "peak"
    raise ValueError("observation falls outside morning, afternoon, or peak windows")


def number(value: Any, label: str) -> float:
    if isinstance(value, bool) or not isinstance(value, (int, float)) or not math.isfinite(float(value)) or value < 0:
        raise ValueError(f"{label} must be a finite non-negative number")
    return float(value)


def validate_boundaries(value: Any, *, comment_write: bool = False) -> dict[str, Any]:
    boundaries = mapping(value, "boundaries")
    expected = {**ZERO_BOUNDARIES, "validation_comment_writes": 1 if comment_write else 0}
    if boundaries != expected:
        raise ValueError("observation boundary drift")
    return boundaries


def validate_endpoint(value: Any) -> dict[str, Any]:
    observation = mapping(value, "endpoint observation")
    reject_secret_like(observation)
    exact_keys(observation, ENDPOINT_KEYS, "endpoint observation")
    if observation.get("observation_schema") != ENDPOINT_SCHEMA or observation.get("evidence_digest") != digest(observation):
        raise ValueError("endpoint observation schema or digest mismatch")
    if not UUID_RE.fullmatch(text(observation.get("observation_id"), "observation_id")):
        raise ValueError("observation_id must be a lowercase UUID")
    observed_at = parse_observed_at(observation.get("observed_at"))
    validate_release(observation.get("release"))

    probe = mapping(observation.get("probe"), "probe")
    exact_keys(probe, {"probe_id", "carrier", "region", "region_group", "time_window"}, "probe")
    if not PROBE_ID_RE.fullmatch(text(probe.get("probe_id"), "probe.probe_id")):
        raise ValueError("probe.probe_id is invalid")
    if probe.get("carrier") not in CARRIERS or probe.get("region_group") not in REGION_GROUPS:
        raise ValueError("probe carrier or region group is invalid")
    text(probe.get("region"), "probe.region")
    if probe.get("time_window") not in TIME_WINDOWS or probe["time_window"] != classify_window(observed_at):
        raise ValueError("probe time window does not match observed_at")

    target = mapping(observation.get("target"), "target")
    exact_keys(target, {"role", "url"}, "target")
    role = target.get("role")
    if role not in ROLES:
        raise ValueError("target role is invalid")
    url = urlsplit(text(target.get("url"), "target.url"))
    if url.scheme != "https" or not url.hostname or url.username or url.password or url.fragment:
        raise ValueError("target.url must be a credential-free HTTPS URL")
    if url.port not in (None, 443):
        raise ValueError("target.url must use HTTPS port 443")

    request = mapping(observation.get("request"), "request")
    exact_keys(request, {"method", "cache_mode", "range_header", "payload_sha256", "authorization_record"}, "request")
    method, cache_mode = request.get("method"), request.get("cache_mode")
    if cache_mode not in CACHE_MODES:
        raise ValueError("request.cache_mode is invalid")
    comment_write = role == "comment_post"
    if comment_write:
        if method != "POST" or cache_mode != "NA" or request.get("range_header") is not None:
            raise ValueError("comment_post requires POST without cache/range")
        if not SHA256_RE.fullmatch(text(request.get("payload_sha256"), "request.payload_sha256")):
            raise ValueError("comment_post payload SHA-256 is invalid")
        text(request.get("authorization_record"), "request.authorization_record")
    else:
        if method != "GET" or request.get("payload_sha256") is not None or request.get("authorization_record") is not None:
            raise ValueError("read observation request contract drift")
    if role == "r2_video_range":
        if not isinstance(request.get("range_header"), str) or not request["range_header"].startswith("bytes="):
            raise ValueError("video Range observation requires a bytes Range header")
    elif request.get("range_header") is not None:
        raise ValueError("Range header is only valid for r2_video_range")
    if role in R2_ROLES and cache_mode not in {"MISS", "HIT"}:
        raise ValueError("R2 observation requires MISS or HIT cache mode")
    if role not in R2_ROLES and cache_mode != "NA":
        raise ValueError("non-R2 observation cache mode must be NA")

    result = mapping(observation.get("result"), "result")
    exact_keys(result, {"success", "http_status", "dns_ms", "tcp_ms", "tls_ms", "ttfb_ms", "total_ms", "bytes_received", "content_type", "cache_status", "error_class"}, "result")
    if type(result.get("success")) is not bool:
        raise ValueError("result.success must be boolean")
    timings = {name: number(result.get(name), f"result.{name}") for name in ("dns_ms", "tcp_ms", "tls_ms", "ttfb_ms", "total_ms")}
    if timings["total_ms"] + 0.5 < sum(timings[name] for name in ("dns_ms", "tcp_ms", "tls_ms", "ttfb_ms")):
        raise ValueError("result.total_ms is smaller than phase timings")
    if type(result.get("bytes_received")) is not int or result["bytes_received"] < 0:
        raise ValueError("result.bytes_received must be a non-negative integer")
    if result.get("error_class") not in ERROR_CLASSES:
        raise ValueError("result.error_class is invalid")
    status = result.get("http_status")
    if status is not None and (type(status) is not int or not 100 <= status <= 599):
        raise ValueError("result.http_status is invalid")
    if result["success"]:
        expected_status = 206 if role == "r2_video_range" else range(200, 300)
        if (role == "r2_video_range" and status != expected_status) or (role != "r2_video_range" and status not in expected_status):
            raise ValueError("successful observation has an unexpected HTTP status")
        if result.get("error_class") is not None:
            raise ValueError("successful observation cannot contain error_class")
    elif result.get("error_class") is None:
        raise ValueError("failed observation requires error_class")
    cache_status = result.get("cache_status")
    if cache_status not in CACHE_RESULTS:
        raise ValueError("result.cache_status is invalid")
    if role in R2_ROLES and result["success"] and cache_status != cache_mode:
        raise ValueError("successful R2 cache status does not match requested cache mode")
    if role in R2_ROLES and not result["success"] and cache_status not in {"MISS", "HIT", "UNKNOWN"}:
        raise ValueError("failed R2 observation cache status is invalid")
    if role not in R2_ROLES and cache_status != "NA":
        raise ValueError("non-R2 cache status must be NA")
    if result.get("content_type") is not None and not isinstance(result["content_type"], str):
        raise ValueError("result.content_type must be string or null")
    validate_boundaries(observation.get("boundaries"), comment_write=comment_write)
    return observation


def validate_host_day(value: Any) -> dict[str, Any]:
    record = mapping(value, "host day")
    reject_secret_like(record)
    exact_keys(record, {"observation_schema", "date", "created_at", "release", "target", "metrics", "checks", "boundaries", "evidence_digest"}, "host day")
    if record.get("observation_schema") != HOST_DAY_SCHEMA or record.get("evidence_digest") != digest(record):
        raise ValueError("host day schema or digest mismatch")
    try:
        recorded_date = date.fromisoformat(text(record.get("date"), "date"))
        created_at = datetime.fromisoformat(text(record.get("created_at"), "created_at").replace("Z", "+00:00"))
    except ValueError as error:
        raise ValueError("host day date/time is invalid") from error
    if created_at.utcoffset() != timedelta(hours=8) or created_at.date() != recorded_date:
        raise ValueError("host day created_at must use +08:00 and match date")
    validate_release(record.get("release"))
    target = mapping(record.get("target"), "target")
    if target != {"environment": "oci-amd-validation", "architecture": "linux/amd64"}:
        raise ValueError("host day target drift")
    metrics = mapping(record.get("metrics"), "metrics")
    exact_keys(metrics, {"samples", "oom_events", "unexpected_exits", "http_5xx", "sustained_5xx", "swap_normal_load", "peak_memory_percent", "max_disk_percent"}, "metrics")
    for name in ("samples", "oom_events", "unexpected_exits", "http_5xx"):
        if type(metrics.get(name)) is not int or metrics[name] < (1 if name == "samples" else 0):
            raise ValueError(f"metrics.{name} is invalid")
    if type(metrics.get("sustained_5xx")) is not bool or type(metrics.get("swap_normal_load")) is not bool:
        raise ValueError("host day boolean metric is invalid")
    for name in ("peak_memory_percent", "max_disk_percent"):
        measured = number(metrics.get(name), f"metrics.{name}")
        if measured > 100:
            raise ValueError(f"metrics.{name} exceeds 100")
    checks = mapping(record.get("checks"), "checks")
    exact_keys(checks, {"restart_recovery", "db_health", "comment_health", "resource_headroom"}, "checks")
    if any(type(item) is not bool for item in checks.values()):
        raise ValueError("host day checks must be boolean")
    if record.get("boundaries") != ZERO_BOUNDARIES:
        raise ValueError("host day boundary drift")
    return record


def validate_recovery(value: Any) -> dict[str, Any]:
    record = mapping(value, "recovery evidence")
    reject_secret_like(record)
    exact_keys(record, {"observation_schema", "created_at", "release", "checks", "boundaries", "evidence_digest"}, "recovery evidence")
    if record.get("observation_schema") != RECOVERY_SCHEMA or record.get("evidence_digest") != digest(record):
        raise ValueError("recovery schema or digest mismatch")
    try:
        created_at = datetime.fromisoformat(text(record.get("created_at"), "created_at").replace("Z", "+00:00"))
    except ValueError as error:
        raise ValueError("recovery created_at is invalid") from error
    if created_at.utcoffset() != timedelta(hours=8):
        raise ValueError("recovery created_at must use Asia/Shanghai +08:00 offset")
    validate_release(record.get("release"))
    checks = mapping(record.get("checks"), "checks")
    exact_keys(checks, {"db_logical_backup_restore", "config_restore", "media_restore", "r2_to_local_driver", "migration_rollback", "arm_same_release", "arm_architecture", "datadir_copy"}, "recovery checks")
    for name in ("db_logical_backup_restore", "config_restore", "media_restore", "r2_to_local_driver", "migration_rollback", "arm_same_release"):
        if type(checks.get(name)) is not bool:
            raise ValueError(f"recovery check must be boolean: {name}")
    if checks.get("arm_architecture") != "linux/arm64" or checks.get("datadir_copy") != 0:
        raise ValueError("recovery ARM/datadir boundary drift")
    if record.get("boundaries") != ZERO_BOUNDARIES:
        raise ValueError("recovery boundary drift")
    return record


def validate_report(value: Any) -> dict[str, Any]:
    report = mapping(value, "candidate gate report")
    reject_secret_like(report)
    exact_keys(report, {"report_schema", "result", "release", "period", "coverage", "metrics", "inputs", "boundaries", "report_digest"}, "candidate gate report")
    if report.get("report_schema") != REPORT_SCHEMA or report.get("result") != "PASS" or report.get("report_digest") != report_digest(report):
        raise ValueError("candidate gate report schema, result, or digest mismatch")
    validate_release(report.get("release"))
    period = mapping(report.get("period"), "period")
    exact_keys(period, {"start", "end", "continuous_days"}, "period")
    try:
        start, end = date.fromisoformat(period["start"]), date.fromisoformat(period["end"])
    except (KeyError, TypeError, ValueError) as error:
        raise ValueError("candidate gate period is invalid") from error
    if period.get("continuous_days") != 14 or end - start != timedelta(days=13):
        raise ValueError("candidate gate period is not 14 continuous days")
    coverage = mapping(report.get("coverage"), "coverage")
    exact_keys(coverage, {"endpoint_observations", "host_days", "carriers", "regions", "region_groups", "time_windows", "roles"}, "coverage")
    if coverage.get("host_days") != 14 or coverage.get("carriers") != list(CARRIERS) or coverage.get("region_groups") != sorted(REGION_GROUPS) or coverage.get("time_windows") != sorted(TIME_WINDOWS) or coverage.get("roles") != sorted(ROLES):
        raise ValueError("candidate gate coverage drift")
    if type(coverage.get("endpoint_observations")) is not int or coverage["endpoint_observations"] < 630 or not isinstance(coverage.get("regions"), list) or len(coverage["regions"]) != len(set(coverage["regions"])) or len(coverage["regions"]) < 2 or any(not isinstance(item, str) or not item for item in coverage["regions"]):
        raise ValueError("candidate gate observation/region coverage is invalid")
    inputs = mapping(report.get("inputs"), "inputs")
    exact_keys(inputs, {"contract_digest", "endpoint_count", "endpoint_set_digest", "host_day_count", "host_day_set_digest", "recovery_digest"}, "inputs")
    if inputs.get("endpoint_count") != coverage["endpoint_observations"] or inputs.get("host_day_count") != 14:
        raise ValueError("candidate gate input count drift")
    for name in ("contract_digest", "endpoint_set_digest", "host_day_set_digest", "recovery_digest"):
        if not isinstance(inputs.get(name), str) or not re.fullmatch(r"sha256:[a-f0-9]{64}", inputs[name]):
            raise ValueError(f"candidate gate {name} is invalid")
    metrics = mapping(report.get("metrics"), "metrics")
    exact_keys(metrics, {"overall_http_success_rate", "carrier_http_success_rate", "page_ttfb_p95_ms", "comment_ttfb_p95_ms", "thumbnail_total_p95_ms", "viewer_total_p95_ms", "oom_events", "unexpected_exits", "http_5xx_total", "host_peak_memory_percent_max", "host_disk_percent_max", "validation_comment_writes"}, "metrics")
    overall_rate = number(metrics.get("overall_http_success_rate"), "metrics.overall_http_success_rate")
    carrier_rates = mapping(metrics.get("carrier_http_success_rate"), "metrics.carrier_http_success_rate")
    if set(carrier_rates) != set(CARRIERS) or overall_rate > 1 or overall_rate < 0.99 or any(number(carrier_rates.get(carrier), f"metrics.carrier_http_success_rate.{carrier}") > 1 or carrier_rates[carrier] < 0.98 for carrier in CARRIERS):
        raise ValueError("candidate gate success-rate metric drift")
    if number(metrics.get("page_ttfb_p95_ms"), "metrics.page_ttfb_p95_ms") > 2000 or number(metrics.get("comment_ttfb_p95_ms"), "metrics.comment_ttfb_p95_ms") > 4000 or number(metrics.get("thumbnail_total_p95_ms"), "metrics.thumbnail_total_p95_ms") > 3000 or number(metrics.get("viewer_total_p95_ms"), "metrics.viewer_total_p95_ms") > 6000:
        raise ValueError("candidate gate P95 metric drift")
    if metrics.get("oom_events") != 0 or metrics.get("unexpected_exits") != 0 or type(metrics.get("http_5xx_total")) is not int or metrics["http_5xx_total"] < 0 or type(metrics.get("validation_comment_writes")) is not int or metrics["validation_comment_writes"] < 42:
        raise ValueError("candidate gate hard metrics drift")
    for name in ("host_peak_memory_percent_max", "host_disk_percent_max"):
        if number(metrics.get(name), f"metrics.{name}") > 100:
            raise ValueError(f"candidate gate {name} exceeds 100")
    if report.get("boundaries") != ZERO_BOUNDARIES:
        raise ValueError("candidate gate report boundary drift")
    return report


def percentile95(values: list[float]) -> float:
    if not values:
        raise ValueError("cannot calculate P95 for an empty sample set")
    ordered = sorted(values)
    return ordered[max(0, math.ceil(len(ordered) * 0.95) - 1)]


def success_rate(records: list[dict[str, Any]]) -> float:
    if not records:
        raise ValueError("success rate requires observations")
    return sum(1 for item in records if item["result"]["success"]) / len(records)


def validate_ready_contract(contract: dict[str, Any]) -> dict[str, Any]:
    ready = g5_contract.validate_contract(contract, require_ready=True)
    release = ready["release"]
    if {key: release.get(key) for key in FIXED_RELEASE} != FIXED_RELEASE:
        raise ValueError("READY environment contract release identity drift")
    return ready


def evaluate(endpoints: list[dict[str, Any]], host_days: list[dict[str, Any]], recovery: dict[str, Any], contract: dict[str, Any]) -> dict[str, Any]:
    ready = validate_ready_contract(contract)
    allowed_actions = set(ready["authorization"]["allowed_actions"])
    if not {"network_validation", "comment_validation_write"}.issubset(allowed_actions):
        raise ValueError("candidate evaluation requires network and comment validation authorization")
    observations = [validate_endpoint(item) for item in endpoints]
    hosts = [validate_host_day(item) for item in host_days]
    restored = validate_recovery(recovery)
    if not observations:
        raise ValueError("endpoint evidence is empty")
    ids = [item["observation_id"] for item in observations]
    if len(ids) != len(set(ids)):
        raise ValueError("duplicate endpoint observation_id")
    main_host = urlsplit(ready["target"]["public_base_url"]).hostname
    r2_host = urlsplit(ready["r2"]["custom_domain"]).hostname
    for item in observations:
        expected_host = r2_host if item["target"]["role"] in R2_ROLES else main_host
        if urlsplit(item["target"]["url"]).hostname != expected_host:
            raise ValueError("endpoint evidence host does not match READY contract")

    host_dates = [date.fromisoformat(item["date"]) for item in hosts]
    if len(host_dates) != 14 or len(set(host_dates)) != 14:
        raise ValueError("host evidence must contain exactly 14 unique days")
    ordered_dates = sorted(host_dates)
    if ordered_dates != [ordered_dates[0] + timedelta(days=index) for index in range(14)]:
        raise ValueError("host evidence must cover 14 continuous days")
    endpoint_dates = {parse_observed_at(item["observed_at"]).date() for item in observations}
    if endpoint_dates != set(ordered_dates):
        raise ValueError("endpoint and host evidence day sets differ")

    successful = [item for item in observations if item["result"]["success"]]
    regions = {item["probe"]["region"] for item in successful}
    region_groups = {item["probe"]["region_group"] for item in successful}
    if len(regions) < 2 or region_groups != REGION_GROUPS:
        raise ValueError("network evidence requires two regions including South China")
    for carrier in CARRIERS:
        carrier_groups = {item["probe"]["region_group"] for item in successful if item["probe"]["carrier"] == carrier}
        if carrier_groups != REGION_GROUPS:
            raise ValueError(f"carrier lacks both region groups: {carrier}")

    for sample_date in ordered_dates:
        for carrier in CARRIERS:
            scoped = [item for item in observations if parse_observed_at(item["observed_at"]).date() == sample_date and item["probe"]["carrier"] == carrier]
            page_windows = {item["probe"]["time_window"] for item in scoped if item["target"]["role"] == PAGE_ROLE and item["result"]["success"]}
            if page_windows != TIME_WINDOWS:
                raise ValueError(f"missing page time-window coverage: {sample_date} {carrier}")
            for role in COMMENT_ROLES:
                if not any(item["target"]["role"] == role and item["result"]["success"] for item in scoped):
                    raise ValueError(f"missing comment role coverage: {sample_date} {carrier} {role}")
            for role in R2_ROLES:
                cache_modes = {item["request"]["cache_mode"] for item in scoped if item["target"]["role"] == role and item["result"]["success"]}
                if cache_modes != {"MISS", "HIT"}:
                    raise ValueError(f"missing R2 MISS/HIT coverage: {sample_date} {carrier} {role}")

    overall_rate = success_rate(observations)
    if overall_rate < 0.99:
        raise ValueError("overall HTTP success rate is below 99%")
    carrier_rates = {carrier: success_rate([item for item in observations if item["probe"]["carrier"] == carrier]) for carrier in CARRIERS}
    if any(value < 0.98 for value in carrier_rates.values()):
        raise ValueError("carrier HTTP success rate is below 98%")
    if any(item["result"]["error_class"] in {"dns", "tls"} for item in observations):
        raise ValueError("DNS/TLS failures are not allowed")

    page_p95 = percentile95([item["result"]["ttfb_ms"] for item in observations if item["target"]["role"] == PAGE_ROLE and item["result"]["success"]])
    comment_p95 = percentile95([item["result"]["ttfb_ms"] for item in observations if item["target"]["role"] in COMMENT_ROLES and item["result"]["success"]])
    thumb_p95 = percentile95([item["result"]["total_ms"] for item in observations if item["target"]["role"] == "r2_thumbnail" and item["result"]["success"]])
    viewer_p95 = percentile95([item["result"]["total_ms"] for item in observations if item["target"]["role"] == "r2_viewer" and item["result"]["success"]])
    if page_p95 > 2000 or comment_p95 > 4000 or thumb_p95 > 3000 or viewer_p95 > 6000:
        raise ValueError("G5 P95 latency threshold failed")
    videos = [item for item in observations if item["target"]["role"] == "r2_video_range"]
    if not videos or any(not item["result"]["success"] or item["result"]["http_status"] != 206 for item in videos):
        raise ValueError("R2 video Range 206 is not stable")

    if any(item["metrics"]["oom_events"] != 0 for item in hosts):
        raise ValueError("OOM must remain zero")
    if any(item["metrics"]["unexpected_exits"] != 0 for item in hosts):
        raise ValueError("unexpected service exits must remain zero")
    if any(item["metrics"]["sustained_5xx"] or item["metrics"]["swap_normal_load"] for item in hosts):
        raise ValueError("sustained 5xx or normal-load swap is forbidden")
    if any(any(value is not True for value in item["checks"].values()) for item in hosts):
        raise ValueError("host daily health/resource checks must all pass")
    recovery_boolean_checks = ("db_logical_backup_restore", "config_restore", "media_restore", "r2_to_local_driver", "migration_rollback", "arm_same_release")
    if any(restored["checks"][name] is not True for name in recovery_boolean_checks):
        raise ValueError("recovery and ARM same-release checks must all pass")

    report: dict[str, Any] = {
        "report_schema": REPORT_SCHEMA,
        "result": "PASS",
        "release": FIXED_RELEASE,
        "period": {"start": ordered_dates[0].isoformat(), "end": ordered_dates[-1].isoformat(), "continuous_days": 14},
        "coverage": {
            "endpoint_observations": len(observations),
            "host_days": len(hosts),
            "carriers": list(CARRIERS),
            "regions": sorted(regions),
            "region_groups": sorted(region_groups),
            "time_windows": sorted(TIME_WINDOWS),
            "roles": sorted(ROLES),
        },
        "metrics": {
            "overall_http_success_rate": round(overall_rate, 6),
            "carrier_http_success_rate": {key: round(value, 6) for key, value in carrier_rates.items()},
            "page_ttfb_p95_ms": page_p95,
            "comment_ttfb_p95_ms": comment_p95,
            "thumbnail_total_p95_ms": thumb_p95,
            "viewer_total_p95_ms": viewer_p95,
            "oom_events": sum(item["metrics"]["oom_events"] for item in hosts),
            "unexpected_exits": sum(item["metrics"]["unexpected_exits"] for item in hosts),
            "http_5xx_total": sum(item["metrics"]["http_5xx"] for item in hosts),
            "host_peak_memory_percent_max": max(item["metrics"]["peak_memory_percent"] for item in hosts),
            "host_disk_percent_max": max(item["metrics"]["max_disk_percent"] for item in hosts),
            "validation_comment_writes": sum(item["boundaries"]["validation_comment_writes"] for item in observations),
        },
        "inputs": {
            "contract_digest": g5_contract.contract_digest(ready),
            "endpoint_count": len(observations),
            "endpoint_set_digest": digest_set([item["evidence_digest"] for item in observations]),
            "host_day_count": len(hosts),
            "host_day_set_digest": digest_set([item["evidence_digest"] for item in hosts]),
            "recovery_digest": restored["evidence_digest"],
        },
        "boundaries": ZERO_BOUNDARIES,
    }
    report["report_digest"] = report_digest(report)
    return validate_report(report)


def load_json(path: Path) -> dict[str, Any]:
    return json.loads(path.read_text(encoding="utf-8"))


def load_directory(path: Path) -> list[dict[str, Any]]:
    if not path.is_dir():
        raise ValueError(f"evidence directory is missing: {path}")
    entries = sorted(path.iterdir())
    if not entries:
        raise ValueError(f"evidence directory contains no JSON files: {path}")
    if any(item.is_symlink() or not item.is_file() or item.suffix.lower() != ".json" for item in entries):
        raise ValueError(f"evidence directory contains a non-JSON or non-regular entry: {path}")
    return [load_json(item) for item in entries]


def write_new(path: Path, value: dict[str, Any]) -> None:
    if path.exists():
        raise FileExistsError(f"refusing to overwrite: {path}")
    if not path.parent.is_dir():
        raise ValueError(f"output parent directory does not exist: {path.parent}")
    payload = json.dumps(value, ensure_ascii=False, indent=2, sort_keys=True) + "\n"
    with tempfile.NamedTemporaryFile("w", encoding="utf-8", newline="\n", dir=path.parent, delete=False) as handle:
        handle.write(payload)
        temporary = Path(handle.name)
    temporary.replace(path)


def validate_probe_policy(contract: dict[str, Any], role: str, method: str, url: str, *, allow_validation_write: bool) -> dict[str, Any]:
    ready = validate_ready_contract(contract)
    actions = set(ready["authorization"]["allowed_actions"])
    if "network_validation" not in actions:
        raise ValueError("READY contract lacks network_validation authorization")
    if role not in ROLES:
        raise ValueError("probe role is invalid")
    expected_method = "POST" if role == "comment_post" else "GET"
    if method != expected_method:
        raise ValueError(f"{role} requires {expected_method}")
    if method == "POST" and (not allow_validation_write or "comment_validation_write" not in actions):
        raise ValueError("comment POST requires explicit validation-write flag and authorization")
    parsed = urlsplit(url)
    if parsed.scheme != "https" or not parsed.hostname or parsed.username or parsed.password or parsed.fragment:
        raise ValueError("probe URL must be a credential-free HTTPS URL")
    if parsed.port not in (None, 443):
        raise ValueError("probe URL must use HTTPS port 443")
    expected_host = urlsplit(ready["r2"]["custom_domain"] if role in R2_ROLES else ready["target"]["public_base_url"]).hostname
    if parsed.hostname.lower() != (expected_host or "").lower():
        raise ValueError("probe URL host does not match the READY environment contract")
    return ready


def safe_public_addresses(host: str, port: int) -> tuple[list[tuple[Any, ...]], float]:
    started = time.perf_counter()
    addresses = socket.getaddrinfo(host, port, type=socket.SOCK_STREAM)
    elapsed = (time.perf_counter() - started) * 1000
    if not addresses:
        raise OSError("DNS returned no addresses")
    for item in addresses:
        address = ipaddress.ip_address(item[4][0])
        if address.is_private or address.is_loopback or address.is_link_local or address.is_multicast or address.is_unspecified:
            raise ValueError("probe target resolved to a non-public address")
    return addresses, elapsed


def raw_https_probe(url: str, method: str, payload: bytes, range_header: str | None, timeout_seconds: float) -> dict[str, Any]:
    parsed = urlsplit(url)
    host, port = parsed.hostname or "", parsed.port or 443
    overall_start = time.perf_counter()
    addresses, dns_ms = safe_public_addresses(host, port)
    connection: socket.socket | None = None
    tcp_ms = 0.0
    last_error: Exception | None = None
    for family, socktype, proto, _, sockaddr in addresses:
        attempt = socket.socket(family, socktype, proto)
        attempt.settimeout(timeout_seconds)
        tcp_start = time.perf_counter()
        try:
            attempt.connect(sockaddr)
            tcp_ms = (time.perf_counter() - tcp_start) * 1000
            connection = attempt
            break
        except OSError as error:
            attempt.close()
            last_error = error
    if connection is None:
        raise OSError(f"TCP connect failed: {last_error}")
    context = ssl.create_default_context()
    tls_start = time.perf_counter()
    secure = context.wrap_socket(connection, server_hostname=host)
    tls_ms = (time.perf_counter() - tls_start) * 1000
    path = parsed.path or "/"
    if parsed.query:
        path += "?" + parsed.query
    host_header = host if port == 443 else f"{host}:{port}"
    headers = [
        f"{method} {path} HTTP/1.1",
        f"Host: {host_header}",
        "User-Agent: apersite-g5-probe/1.0",
        "Accept: */*",
        "Connection: close",
    ]
    if range_header:
        headers.append(f"Range: {range_header}")
    if method == "POST":
        headers.extend(["Content-Type: application/json", f"Content-Length: {len(payload)}"])
    request = ("\r\n".join(headers) + "\r\n\r\n").encode("ascii") + payload
    secure.sendall(request)
    request_start = time.perf_counter()
    first = secure.recv(65536)
    ttfb_ms = (time.perf_counter() - request_start) * 1000
    response = bytearray(first)
    while b"\r\n\r\n" not in response:
        chunk = secure.recv(65536)
        if not chunk:
            break
        response.extend(chunk)
        if len(response) > 1024 * 1024:
            raise ValueError("response headers exceed 1 MiB")
    header_bytes, separator, body = bytes(response).partition(b"\r\n\r\n")
    if not separator:
        raise ValueError("HTTP response headers are incomplete")
    while True:
        chunk = secure.recv(65536)
        if not chunk:
            break
        body += chunk
        if len(body) > MAX_RESPONSE_BYTES:
            raise ValueError("HTTP response body exceeds 64 MiB")
    secure.close()
    total_ms = (time.perf_counter() - overall_start) * 1000
    lines = header_bytes.decode("iso-8859-1").split("\r\n")
    status_match = re.fullmatch(r"HTTP/\d(?:\.\d)?\s+(\d{3})(?:\s+.*)?", lines[0])
    if not status_match:
        raise ValueError("HTTP status line is invalid")
    status = int(status_match.group(1))
    response_headers: dict[str, str] = {}
    for line in lines[1:]:
        if ":" in line:
            name, header_value = line.split(":", 1)
            response_headers[name.strip().lower()] = header_value.strip()
    return {
        "http_status": status,
        "dns_ms": round(dns_ms, 3),
        "tcp_ms": round(tcp_ms, 3),
        "tls_ms": round(tls_ms, 3),
        "ttfb_ms": round(ttfb_ms, 3),
        "total_ms": round(total_ms, 3),
        "bytes_received": len(body),
        "content_type": response_headers.get("content-type"),
        "cache_status": response_headers.get("cf-cache-status", "NA").upper(),
    }


def command_validate(args: argparse.Namespace) -> None:
    value = load_json(Path(args.file))
    schema = value.get("observation_schema") or value.get("report_schema")
    if schema == ENDPOINT_SCHEMA:
        result = validate_endpoint(value)
    elif schema == HOST_DAY_SCHEMA:
        result = validate_host_day(value)
    elif schema == RECOVERY_SCHEMA:
        result = validate_recovery(value)
    elif schema == REPORT_SCHEMA:
        result = validate_report(value)
    else:
        raise ValueError("unsupported G5 observation schema")
    output_digest = result.get("evidence_digest") or result.get("report_digest")
    print(json.dumps({"validated": True, "schema": schema, "digest": output_digest}, separators=(",", ":")))


def command_evaluate(args: argparse.Namespace) -> None:
    report = evaluate(load_directory(Path(args.observations)), load_directory(Path(args.host_days)), load_json(Path(args.recovery)), load_json(Path(args.contract)))
    write_new(Path(args.out).resolve(), report)
    print(json.dumps({"evaluated": True, "result": report["result"], "report_digest": report["report_digest"], "out": str(Path(args.out).resolve())}, separators=(",", ":")))


def command_probe(args: argparse.Namespace) -> None:
    if not args.execute_network:
        raise ValueError("network probe is disabled; pass --execute-network only in an authorized G5 task")
    contract = load_json(Path(args.contract))
    ready = validate_probe_policy(contract, args.role, args.method, args.url, allow_validation_write=args.allow_validation_write)
    observed_at = datetime.now(timezone(timedelta(hours=8)))
    requested_window = classify_window(observed_at)
    if args.time_window != requested_window:
        raise ValueError(f"current time belongs to {requested_window}, not {args.time_window}")
    payload = b""
    if args.method == "POST":
        if not args.payload:
            raise ValueError("comment POST requires --payload")
        payload_path = Path(args.payload)
        payload = payload_path.read_bytes()
        if len(payload) == 0 or len(payload) > 65536:
            raise ValueError("comment POST payload must be 1..65536 bytes")
        reject_secret_like(payload.decode("utf-8"), ("payload",))
        json.loads(payload.decode("utf-8"))
    elif args.payload:
        raise ValueError("GET probe cannot include --payload")
    range_header = args.range_header if args.role == "r2_video_range" else None
    if args.role == "r2_video_range" and not range_header:
        raise ValueError("r2_video_range requires --range-header")
    failure_class: str | None = None
    probe_started = time.perf_counter()
    try:
        measured = raw_https_probe(args.url, args.method, payload, range_header, args.timeout_seconds)
        expected_status = 206 if args.role == "r2_video_range" else range(200, 300)
        success = measured["http_status"] == expected_status if args.role == "r2_video_range" else measured["http_status"] in expected_status
        if not success:
            failure_class = "http"
    except socket.gaierror:
        failure_class, success = "dns", False
        measured = {"http_status": None, "dns_ms": 0.0, "tcp_ms": 0.0, "tls_ms": 0.0, "ttfb_ms": 0.0, "total_ms": round((time.perf_counter() - probe_started) * 1000, 3), "bytes_received": 0, "content_type": None, "cache_status": "UNKNOWN" if args.role in R2_ROLES else "NA"}
    except ssl.SSLError:
        failure_class, success = "tls", False
        measured = {"http_status": None, "dns_ms": 0.0, "tcp_ms": 0.0, "tls_ms": 0.0, "ttfb_ms": 0.0, "total_ms": round((time.perf_counter() - probe_started) * 1000, 3), "bytes_received": 0, "content_type": None, "cache_status": "UNKNOWN" if args.role in R2_ROLES else "NA"}
    except (TimeoutError, socket.timeout):
        failure_class, success = "timeout", False
        measured = {"http_status": None, "dns_ms": 0.0, "tcp_ms": 0.0, "tls_ms": 0.0, "ttfb_ms": 0.0, "total_ms": round((time.perf_counter() - probe_started) * 1000, 3), "bytes_received": 0, "content_type": None, "cache_status": "UNKNOWN" if args.role in R2_ROLES else "NA"}
    except OSError:
        failure_class, success = "tcp", False
        measured = {"http_status": None, "dns_ms": 0.0, "tcp_ms": 0.0, "tls_ms": 0.0, "ttfb_ms": 0.0, "total_ms": round((time.perf_counter() - probe_started) * 1000, 3), "bytes_received": 0, "content_type": None, "cache_status": "UNKNOWN" if args.role in R2_ROLES else "NA"}
    except ValueError:
        failure_class, success = "protocol", False
        measured = {"http_status": None, "dns_ms": 0.0, "tcp_ms": 0.0, "tls_ms": 0.0, "ttfb_ms": 0.0, "total_ms": round((time.perf_counter() - probe_started) * 1000, 3), "bytes_received": 0, "content_type": None, "cache_status": "UNKNOWN" if args.role in R2_ROLES else "NA"}
    boundaries = {**ZERO_BOUNDARIES, "validation_comment_writes": 1 if args.method == "POST" else 0}
    observation = finalize({
        "observation_schema": ENDPOINT_SCHEMA,
        "observation_id": str(uuid.uuid4()),
        "observed_at": observed_at.isoformat(timespec="seconds"),
        "release": FIXED_RELEASE,
        "probe": {"probe_id": args.probe_id, "carrier": args.carrier, "region": args.region, "region_group": args.region_group, "time_window": args.time_window},
        "target": {"role": args.role, "url": args.url},
        "request": {
            "method": args.method,
            "cache_mode": args.cache_mode,
            "range_header": range_header,
            "payload_sha256": hashlib.sha256(payload).hexdigest() if payload else None,
            "authorization_record": ready["authorization"]["authorization_record"] if args.method == "POST" else None,
        },
        "result": {**measured, "success": success, "cache_status": measured["cache_status"] if args.role in R2_ROLES else "NA", "error_class": failure_class},
        "boundaries": boundaries,
    })
    validate_endpoint(observation)
    write_new(Path(args.out).resolve(), observation)
    print(json.dumps({"probed": True, "success": success, "observation_id": observation["observation_id"], "evidence_digest": observation["evidence_digest"], "out": str(Path(args.out).resolve())}, separators=(",", ":")))


def command_record_host_day(args: argparse.Namespace) -> None:
    record = finalize({
        "observation_schema": HOST_DAY_SCHEMA,
        "date": args.date,
        "created_at": args.created_at,
        "release": FIXED_RELEASE,
        "target": {"environment": "oci-amd-validation", "architecture": "linux/amd64"},
        "metrics": {
            "samples": args.samples,
            "oom_events": args.oom_events,
            "unexpected_exits": args.unexpected_exits,
            "http_5xx": args.http_5xx,
            "sustained_5xx": args.sustained_5xx,
            "swap_normal_load": args.swap_normal_load,
            "peak_memory_percent": args.peak_memory_percent,
            "max_disk_percent": args.max_disk_percent,
        },
        "checks": {
            "restart_recovery": args.restart_recovery,
            "db_health": args.db_health,
            "comment_health": args.comment_health,
            "resource_headroom": args.resource_headroom,
        },
        "boundaries": ZERO_BOUNDARIES,
    })
    validate_host_day(record)
    write_new(Path(args.out).resolve(), record)
    print(json.dumps({"recorded": True, "schema": HOST_DAY_SCHEMA, "date": args.date, "evidence_digest": record["evidence_digest"], "out": str(Path(args.out).resolve())}, separators=(",", ":")))


def command_record_recovery(args: argparse.Namespace) -> None:
    record = finalize({
        "observation_schema": RECOVERY_SCHEMA,
        "created_at": args.created_at,
        "release": FIXED_RELEASE,
        "checks": {
            "db_logical_backup_restore": args.db_logical_backup_restore,
            "config_restore": args.config_restore,
            "media_restore": args.media_restore,
            "r2_to_local_driver": args.r2_to_local_driver,
            "migration_rollback": args.migration_rollback,
            "arm_same_release": args.arm_same_release,
            "arm_architecture": "linux/arm64",
            "datadir_copy": 0,
        },
        "boundaries": ZERO_BOUNDARIES,
    })
    validate_recovery(record)
    write_new(Path(args.out).resolve(), record)
    print(json.dumps({"recorded": True, "schema": RECOVERY_SCHEMA, "evidence_digest": record["evidence_digest"], "out": str(Path(args.out).resolve())}, separators=(",", ":")))


def parser() -> argparse.ArgumentParser:
    root = argparse.ArgumentParser()
    commands = root.add_subparsers(dest="command", required=True)
    validate = commands.add_parser("validate")
    validate.add_argument("--file", required=True)
    validate.set_defaults(func=command_validate)
    evaluator = commands.add_parser("evaluate")
    evaluator.add_argument("--observations", required=True)
    evaluator.add_argument("--host-days", required=True)
    evaluator.add_argument("--recovery", required=True)
    evaluator.add_argument("--contract", required=True)
    evaluator.add_argument("--out", required=True)
    evaluator.set_defaults(func=command_evaluate)
    probe = commands.add_parser("probe")
    probe.add_argument("--contract", required=True)
    probe.add_argument("--role", choices=sorted(ROLES), required=True)
    probe.add_argument("--method", choices=("GET", "POST"), default="GET")
    probe.add_argument("--url", required=True)
    probe.add_argument("--probe-id", required=True)
    probe.add_argument("--carrier", choices=CARRIERS, required=True)
    probe.add_argument("--region", required=True)
    probe.add_argument("--region-group", choices=sorted(REGION_GROUPS), required=True)
    probe.add_argument("--time-window", choices=sorted(TIME_WINDOWS), required=True)
    probe.add_argument("--cache-mode", choices=sorted(CACHE_MODES), default="NA")
    probe.add_argument("--range-header")
    probe.add_argument("--payload")
    probe.add_argument("--timeout-seconds", type=float, default=15.0)
    probe.add_argument("--execute-network", action="store_true")
    probe.add_argument("--allow-validation-write", action="store_true")
    probe.add_argument("--out", required=True)
    probe.set_defaults(func=command_probe)
    host = commands.add_parser("record-host-day")
    host.add_argument("--date", required=True)
    host.add_argument("--created-at", required=True)
    for name in ("samples", "oom-events", "unexpected-exits", "http-5xx"):
        host.add_argument(f"--{name}", type=int, required=True)
    host.add_argument("--peak-memory-percent", type=float, required=True)
    host.add_argument("--max-disk-percent", type=float, required=True)
    host.add_argument("--sustained-5xx", action="store_true")
    host.add_argument("--swap-normal-load", action="store_true")
    host.add_argument("--restart-recovery", action="store_true")
    host.add_argument("--db-health", action="store_true")
    host.add_argument("--comment-health", action="store_true")
    host.add_argument("--resource-headroom", action="store_true")
    host.add_argument("--out", required=True)
    host.set_defaults(func=command_record_host_day)
    recovery_command = commands.add_parser("record-recovery")
    recovery_command.add_argument("--created-at", required=True)
    recovery_command.add_argument("--db-logical-backup-restore", action="store_true")
    recovery_command.add_argument("--config-restore", action="store_true")
    recovery_command.add_argument("--media-restore", action="store_true")
    recovery_command.add_argument("--r2-to-local-driver", action="store_true")
    recovery_command.add_argument("--migration-rollback", action="store_true")
    recovery_command.add_argument("--arm-same-release", action="store_true")
    recovery_command.add_argument("--out", required=True)
    recovery_command.set_defaults(func=command_record_recovery)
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
