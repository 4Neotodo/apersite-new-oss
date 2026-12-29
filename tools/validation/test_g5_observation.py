#!/usr/bin/env python3
"""Synthetic acceptance and negative tests for the G5 observation gate."""

from __future__ import annotations

import contextlib
import io
import json
import tempfile
import types
import unittest
import uuid
from datetime import date, datetime, time, timedelta, timezone
from pathlib import Path

from tools.validation import g5_observation as gate


WINDOW_TIMES = {
    "morning": time(8, 0),
    "afternoon": time(14, 0),
    "peak": time(21, 0),
}


def observed(sample_date: date, window: str, second: int = 0) -> str:
    return datetime.combine(sample_date, WINDOW_TIMES[window], tzinfo=timezone(timedelta(hours=8))).replace(second=second % 60).isoformat()


def endpoint(sample_date: date, carrier: str, role: str, window: str, cache_mode: str = "NA", index: int = 0) -> dict:
    is_r2 = role in gate.R2_ROLES
    is_post = role == "comment_post"
    is_video = role == "r2_video_range"
    region_group = "other" if window == "afternoon" else "south_china"
    region = "Shanghai" if region_group == "other" else "Guangzhou"
    status = 206 if is_video else 200
    ttfb, total = 100.0, 250.0
    return gate.finalize({
        "observation_schema": gate.ENDPOINT_SCHEMA,
        "observation_id": str(uuid.uuid5(uuid.NAMESPACE_URL, f"{sample_date}-{carrier}-{role}-{window}-{cache_mode}-{index}")),
        "observed_at": observed(sample_date, window, index),
        "release": gate.FIXED_RELEASE,
        "probe": {
            "probe_id": f"probe-{carrier.lower().replace(' ', '-')}",
            "carrier": carrier,
            "region": region,
            "region_group": region_group,
            "time_window": window,
        },
        "target": {
            "role": role,
            "url": f"https://media.example.test/{role}.bin" if is_r2 else f"https://photos.example.test/{role}",
        },
        "request": {
            "method": "POST" if is_post else "GET",
            "cache_mode": cache_mode,
            "range_header": "bytes=0-1048575" if is_video else None,
            "payload_sha256": "a" * 64 if is_post else None,
            "authorization_record": "P3 synthetic validation authorization" if is_post else None,
        },
        "result": {
            "success": True,
            "http_status": status,
            "dns_ms": 10.0,
            "tcp_ms": 20.0,
            "tls_ms": 30.0,
            "ttfb_ms": ttfb,
            "total_ms": total,
            "bytes_received": 1024,
            "content_type": "application/octet-stream" if is_r2 else "text/html",
            "cache_status": cache_mode if is_r2 else "NA",
            "error_class": None,
        },
        "boundaries": {**gate.ZERO_BOUNDARIES, "validation_comment_writes": 1 if is_post else 0},
    })


def host_day(sample_date: date) -> dict:
    return gate.finalize({
        "observation_schema": gate.HOST_DAY_SCHEMA,
        "date": sample_date.isoformat(),
        "created_at": f"{sample_date.isoformat()}T23:55:00+08:00",
        "release": gate.FIXED_RELEASE,
        "target": {"environment": "oci-amd-validation", "architecture": "linux/amd64"},
        "metrics": {
            "samples": 288,
            "oom_events": 0,
            "unexpected_exits": 0,
            "http_5xx": 0,
            "sustained_5xx": False,
            "swap_normal_load": False,
            "peak_memory_percent": 62.5,
            "max_disk_percent": 41.0,
        },
        "checks": {"restart_recovery": True, "db_health": True, "comment_health": True, "resource_headroom": True},
        "boundaries": gate.ZERO_BOUNDARIES,
    })


def recovery() -> dict:
    return gate.finalize({
        "observation_schema": gate.RECOVERY_SCHEMA,
        "created_at": "2026-08-15T00:00:00+08:00",
        "release": gate.FIXED_RELEASE,
        "checks": {
            "db_logical_backup_restore": True,
            "config_restore": True,
            "media_restore": True,
            "r2_to_local_driver": True,
            "migration_rollback": True,
            "arm_same_release": True,
            "arm_architecture": "linux/arm64",
            "datadir_copy": 0,
        },
        "boundaries": gate.ZERO_BOUNDARIES,
    })


def evidence_set() -> tuple[list[dict], list[dict], dict]:
    start = date(2026, 8, 1)
    endpoints: list[dict] = []
    hosts: list[dict] = []
    counter = 0
    for day_index in range(14):
        sample_date = start + timedelta(days=day_index)
        hosts.append(host_day(sample_date))
        for carrier in gate.CARRIERS:
            for window in sorted(gate.TIME_WINDOWS):
                counter += 1
                endpoints.append(endpoint(sample_date, carrier, gate.PAGE_ROLE, window, index=counter))
            for role in sorted(gate.COMMENT_ROLES):
                counter += 1
                endpoints.append(endpoint(sample_date, carrier, role, "morning", index=counter))
            for role in sorted(gate.R2_ROLES):
                for cache_mode in ("MISS", "HIT"):
                    counter += 1
                    endpoints.append(endpoint(sample_date, carrier, role, "peak", cache_mode=cache_mode, index=counter))
    return endpoints, hosts, recovery()


def ready_contract() -> dict:
    path = Path(__file__).resolve().parents[2] / "infra" / "deployment" / "g5-environment-contract.example.json"
    value = json.loads(path.read_text(encoding="utf-8"))
    value["status"] = "READY"
    value["issued_at"] = "2026-08-20T00:00:00Z"
    value["remote_write_gate"] = "OPEN"
    value["authorization"] = {
        "approved": True,
        "scope_limited": True,
        "authorization_record": "P3-003B synthetic readiness / Owner authorization",
        "allowed_actions": [
            "oci_amd_validation_deploy",
            "r2_validation",
            "network_validation",
            "comment_validation_write",
        ],
    }
    value["target"].update({
        "ssh_host_alias": "example-photos-validation",
        "ssh_user": "deploy",
        "host_key_sha256": "SHA256:abcdefghijklmnopqrstuvwxyzABCDE1234567890=",
        "deploy_root": "/opt/photo-site-demo",
    })
    value["dns"]["media_record"] = "media.example.test"
    value["r2"].update({
        "bucket_alias": "apersite-validation",
        "endpoint": "https://account.example.r2.cloudflarestorage.com",
        "custom_domain": "https://media.example.test",
        "object_prefix": "p3-validation/",
    })
    value["rollback"].update({
        "approved": True,
        "fallback_action": "stop validation stack, restore verified before-backup, leave legacy unchanged",
    })
    return value


class G5ObservationGateTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.endpoints, cls.hosts, cls.recovery_record = evidence_set()

    def test_complete_synthetic_evidence_passes(self) -> None:
        report = gate.evaluate(self.endpoints, self.hosts, self.recovery_record, ready_contract())
        self.assertEqual("PASS", report["result"])
        self.assertEqual(14, report["period"]["continuous_days"])
        self.assertEqual(630, report["coverage"]["endpoint_observations"])
        self.assertEqual(0, report["metrics"]["oom_events"])
        self.assertEqual(gate.ZERO_BOUNDARIES, report["boundaries"])
        self.assertEqual(42, report["metrics"]["validation_comment_writes"])
        self.assertEqual(report["report_digest"], gate.validate_report(report)["report_digest"])

        tampered = json.loads(json.dumps(report))
        tampered["inputs"]["endpoint_count"] -= 1
        with self.assertRaisesRegex(ValueError, "digest mismatch"):
            gate.validate_report(tampered)

        forged = json.loads(json.dumps(report))
        forged["metrics"]["overall_http_success_rate"] = 0.5
        forged["report_digest"] = gate.report_digest(forged)
        with self.assertRaisesRegex(ValueError, "success-rate metric drift"):
            gate.validate_report(forged)

    def test_missing_peak_latency_oom_and_release_drift_fail_closed(self) -> None:
        missing = [item for item in self.endpoints if not (
            item["observed_at"].startswith("2026-08-01")
            and item["probe"]["carrier"] == "China Mobile"
            and item["target"]["role"] == gate.PAGE_ROLE
            and item["probe"]["time_window"] == "peak"
        )]
        with self.assertRaisesRegex(ValueError, "missing page time-window coverage"):
            gate.evaluate(missing, self.hosts, self.recovery_record, ready_contract())

        failed_cache = json.loads(json.dumps(self.endpoints))
        failed_item = next(item for item in failed_cache if item["observed_at"].startswith("2026-08-01") and item["probe"]["carrier"] == "China Mobile" and item["target"]["role"] == "r2_thumbnail" and item["request"]["cache_mode"] == "MISS")
        failed_item["result"].update({"success": False, "http_status": 503, "cache_status": "MISS", "error_class": "http"})
        failed_item["evidence_digest"] = gate.digest(failed_item)
        with self.assertRaisesRegex(ValueError, "missing R2 MISS/HIT coverage"):
            gate.evaluate(failed_cache, self.hosts, self.recovery_record, ready_contract())

        slow = json.loads(json.dumps(self.endpoints))
        for item in slow:
            if item["target"]["role"] == gate.PAGE_ROLE:
                item["result"]["ttfb_ms"] = 2100.0
                item["result"]["total_ms"] = 2200.0
                item["evidence_digest"] = gate.digest(item)
        with self.assertRaisesRegex(ValueError, "P95 latency"):
            gate.evaluate(slow, self.hosts, self.recovery_record, ready_contract())

        oom = json.loads(json.dumps(self.hosts))
        oom[0]["metrics"]["oom_events"] = 1
        oom[0]["evidence_digest"] = gate.digest(oom[0])
        with self.assertRaisesRegex(ValueError, "OOM must remain zero"):
            gate.evaluate(self.endpoints, oom, self.recovery_record, ready_contract())

        drift = json.loads(json.dumps(self.endpoints[0]))
        drift["release"]["git_sha"] = "0" * 40
        drift["evidence_digest"] = gate.digest(drift)
        with self.assertRaisesRegex(ValueError, "fixed release identity drift"):
            gate.validate_endpoint(drift)

        host_drift = json.loads(json.dumps(self.endpoints))
        host_drift[0]["target"]["url"] = "https://example.com/page"
        host_drift[0]["evidence_digest"] = gate.digest(host_drift[0])
        with self.assertRaisesRegex(ValueError, "host does not match READY contract"):
            gate.evaluate(host_drift, self.hosts, self.recovery_record, ready_contract())

        contract_drift = ready_contract()
        contract_drift["release"]["git_sha"] = "1" * 40
        with self.assertRaisesRegex(ValueError, "environment contract release identity drift"):
            gate.evaluate(self.endpoints, self.hosts, self.recovery_record, contract_drift)

    def test_unknown_fields_digest_and_impossible_timings_fail(self) -> None:
        unknown = json.loads(json.dumps(self.endpoints[0]))
        unknown["unreviewed"] = True
        unknown["evidence_digest"] = gate.digest(unknown)
        with self.assertRaisesRegex(ValueError, "field set drift"):
            gate.validate_endpoint(unknown)

        digest_drift = json.loads(json.dumps(self.endpoints[0]))
        digest_drift["probe"]["region"] = "Changed"
        with self.assertRaisesRegex(ValueError, "digest mismatch"):
            gate.validate_endpoint(digest_drift)

        impossible = json.loads(json.dumps(self.endpoints[0]))
        impossible["result"]["total_ms"] = 1.0
        impossible["evidence_digest"] = gate.digest(impossible)
        with self.assertRaisesRegex(ValueError, "smaller than phase"):
            gate.validate_endpoint(impossible)

        failed = json.loads(json.dumps(next(item for item in self.endpoints if item["target"]["role"] == "r2_thumbnail")))
        failed["result"].update({
            "success": False,
            "http_status": None,
            "dns_ms": 0.0,
            "tcp_ms": 0.0,
            "tls_ms": 0.0,
            "ttfb_ms": 0.0,
            "total_ms": 50.0,
            "bytes_received": 0,
            "content_type": None,
            "cache_status": "UNKNOWN",
            "error_class": "dns",
        })
        failed["evidence_digest"] = gate.digest(failed)
        self.assertFalse(gate.validate_endpoint(failed)["result"]["success"])

    def test_probe_requires_ready_contract_network_and_comment_authorization(self) -> None:
        blocked_path = Path(__file__).resolve().parents[2] / "infra" / "deployment" / "g5-environment-contract.example.json"
        blocked = json.loads(blocked_path.read_text(encoding="utf-8"))
        with self.assertRaisesRegex(ValueError, "requires a READY"):
            gate.validate_probe_policy(blocked, "page", "GET", "https://photos.example.test/", allow_validation_write=False)
        with self.assertRaisesRegex(ValueError, "requires a READY"):
            gate.evaluate(self.endpoints, self.hosts, self.recovery_record, blocked)

        ready = ready_contract()
        validated = gate.validate_probe_policy(ready, "page", "GET", "https://photos.example.test/", allow_validation_write=False)
        self.assertEqual("READY", validated["status"])
        with self.assertRaisesRegex(ValueError, "explicit validation-write"):
            gate.validate_probe_policy(ready, "comment_post", "POST", "https://photos.example.test/wp-json/apersite/v1/comments", allow_validation_write=False)
        self.assertEqual(
            "READY",
            gate.validate_probe_policy(ready, "comment_post", "POST", "https://photos.example.test/wp-json/apersite/v1/comments", allow_validation_write=True)["status"],
        )
        with self.assertRaisesRegex(ValueError, "does not match"):
            gate.validate_probe_policy(ready, "page", "GET", "https://example.com/", allow_validation_write=False)

        args = types.SimpleNamespace(execute_network=False)
        with self.assertRaisesRegex(ValueError, "network probe is disabled"):
            gate.command_probe(args)

    def test_file_based_evaluator_writes_once_and_report_validates(self) -> None:
        with tempfile.TemporaryDirectory(prefix="apersite-g5-evidence-") as directory:
            root = Path(directory)
            endpoint_dir, host_dir = root / "endpoints", root / "host-days"
            endpoint_dir.mkdir(); host_dir.mkdir()
            for index, item in enumerate(self.endpoints):
                (endpoint_dir / f"endpoint-{index:04d}.json").write_text(json.dumps(item), encoding="utf-8")
            for index, item in enumerate(self.hosts):
                (host_dir / f"host-{index:02d}.json").write_text(json.dumps(item), encoding="utf-8")
            recovery_path, contract_path, report_path = root / "recovery.json", root / "contract.json", root / "candidate-report.json"
            recovery_path.write_text(json.dumps(self.recovery_record), encoding="utf-8")
            contract_path.write_text(json.dumps(ready_contract()), encoding="utf-8")
            args = types.SimpleNamespace(observations=str(endpoint_dir), host_days=str(host_dir), recovery=str(recovery_path), contract=str(contract_path), out=str(report_path))
            with contextlib.redirect_stdout(io.StringIO()):
                gate.command_evaluate(args)
            self.assertEqual("PASS", gate.validate_report(json.loads(report_path.read_text(encoding="utf-8")))["result"])
            with self.assertRaisesRegex(FileExistsError, "refusing to overwrite"):
                with contextlib.redirect_stdout(io.StringIO()):
                    gate.command_evaluate(args)
            (endpoint_dir / "ignored.txt").write_text("must fail", encoding="utf-8")
            with self.assertRaisesRegex(ValueError, "non-JSON"):
                gate.load_directory(endpoint_dir)

    def test_failed_host_and_recovery_checks_are_recordable_but_gate_fails(self) -> None:
        failed_hosts = json.loads(json.dumps(self.hosts))
        failed_hosts[0]["checks"]["resource_headroom"] = False
        failed_hosts[0]["evidence_digest"] = gate.digest(failed_hosts[0])
        self.assertFalse(gate.validate_host_day(failed_hosts[0])["checks"]["resource_headroom"])
        with self.assertRaisesRegex(ValueError, "daily health/resource"):
            gate.evaluate(self.endpoints, failed_hosts, self.recovery_record, ready_contract())

        failed_recovery = json.loads(json.dumps(self.recovery_record))
        failed_recovery["checks"]["media_restore"] = False
        failed_recovery["evidence_digest"] = gate.digest(failed_recovery)
        self.assertFalse(gate.validate_recovery(failed_recovery)["checks"]["media_restore"])
        with self.assertRaisesRegex(ValueError, "recovery and ARM"):
            gate.evaluate(self.endpoints, self.hosts, failed_recovery, ready_contract())

    def test_host_and_recovery_record_commands_create_valid_evidence(self) -> None:
        with tempfile.TemporaryDirectory(prefix="apersite-g5-record-") as directory:
            root = Path(directory)
            host_path, recovery_path = root / "host.json", root / "recovery.json"
            host_args = types.SimpleNamespace(
                date="2026-08-01",
                created_at="2026-08-01T23:55:00+08:00",
                samples=288,
                oom_events=0,
                unexpected_exits=0,
                http_5xx=0,
                sustained_5xx=False,
                swap_normal_load=False,
                peak_memory_percent=62.5,
                max_disk_percent=41.0,
                restart_recovery=True,
                db_health=True,
                comment_health=True,
                resource_headroom=True,
                out=str(host_path),
            )
            recovery_args = types.SimpleNamespace(
                created_at="2026-08-15T00:00:00+08:00",
                db_logical_backup_restore=True,
                config_restore=True,
                media_restore=True,
                r2_to_local_driver=True,
                migration_rollback=True,
                arm_same_release=True,
                out=str(recovery_path),
            )
            with contextlib.redirect_stdout(io.StringIO()):
                gate.command_record_host_day(host_args)
                gate.command_record_recovery(recovery_args)
            self.assertEqual("2026-08-01", gate.validate_host_day(json.loads(host_path.read_text(encoding="utf-8")))["date"])
            self.assertTrue(gate.validate_recovery(json.loads(recovery_path.read_text(encoding="utf-8")))["checks"]["arm_same_release"])


if __name__ == "__main__":
    unittest.main()
