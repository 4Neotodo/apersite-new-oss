#!/usr/bin/env python3
"""Offline acceptance tests for the G5 deployment session controller."""

from __future__ import annotations

import copy
import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from uuid import UUID

from tools.deployment import g5_contract, g5_session
from tools.deployment.test_g5_contract import ready_contract
from tools.release import release_manifest


def session_input() -> dict:
    return {
        "session_input_schema": g5_session.INPUT_SCHEMA,
        "session_id": "12345678-1234-4234-8234-1234567890ab",
        "requested_at": "2026-08-20T10:00:00+08:00",
        "deployment_mode": "fresh-isolated-validation",
        "server_paths": {
            "secret_env_file": "/etc/photo-site-demo/g5-validation.env",
            "release_root": "/opt/photo-site-demo/releases",
            "staging_root": "/opt/photo-site-demo/incoming",
            "backup_root": "/opt/photo-site-demo/backups",
        },
        "boundaries": copy.deepcopy(g5_session.BOUNDARIES),
    }


def artifact(path: Path, payload: bytes) -> dict:
    path.write_bytes(payload)
    return {"path": path.name, "sha256": g5_session.sha256_file(path), "size": path.stat().st_size}


def release_bundle(root: Path, contract: dict) -> dict:
    manifest = {
        "manifest_schema": release_manifest.SCHEMA,
        "git_tag": contract["release"]["git_tag"],
        "git_sha": contract["release"]["git_sha"],
        "source_archive": artifact(root / "source.tar.gz", b"synthetic-source-archive"),
        "platforms": {
            "linux/amd64": artifact(root / "smoke-linux-amd64.json", b'{"synthetic":"amd64"}'),
            "linux/arm64": artifact(root / "smoke-linux-arm64.json", b'{"synthetic":"arm64"}'),
        },
    }
    manifest["manifest_digest"] = release_manifest.manifest_digest(manifest)
    contract["release"]["manifest_digest"] = manifest["manifest_digest"]
    return manifest


class G5DeploymentSessionTest(unittest.TestCase):
    def make_plan(self, root: Path) -> dict:
        contract = ready_contract()
        manifest = release_bundle(root, contract)
        return g5_session.build_plan(contract, manifest, root, session_input())

    def test_direct_cli_entrypoint_loads_package(self) -> None:
        script = Path(__file__).with_name("g5_session.py")
        result = subprocess.run([sys.executable, str(script), "--help"], check=False, capture_output=True, text=True, encoding="utf-8")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("validate-report", result.stdout)

    def test_blocked_contract_cannot_create_session(self) -> None:
        example = Path(__file__).resolve().parents[2] / "infra" / "deployment" / "g5-environment-contract.example.json"
        contract = json.loads(example.read_text(encoding="utf-8"))
        with tempfile.TemporaryDirectory(prefix="apersite-g5-session-") as directory:
            root = Path(directory)
            manifest = release_bundle(root, contract)
            with self.assertRaisesRegex(ValueError, "requires a READY"):
                g5_session.build_plan(contract, manifest, root, session_input())

    def test_ready_plan_binds_inputs_and_never_enables_execution(self) -> None:
        with tempfile.TemporaryDirectory(prefix="apersite-g5-session-") as directory:
            root = Path(directory)
            contract = ready_contract()
            manifest = release_bundle(root, contract)
            session = session_input()
            plan = g5_session.build_plan(contract, manifest, root, session)
            self.assertFalse(plan["execution_enabled"])
            self.assertEqual(0, plan["remote_actions"])
            self.assertTrue(plan["requires_explicit_execute_remote"])
            self.assertEqual(g5_contract.contract_digest(contract), plan["inputs"]["environment_contract_digest"])
            self.assertEqual(manifest["manifest_digest"], plan["inputs"]["release_manifest_digest"])
            self.assertEqual(list(g5_session.PHASE_IDS), [item["phase_id"] for item in plan["steps"]])
            self.assertEqual(plan, g5_session.validate_plan(plan))
            target = root / "plan.json"
            g5_session.write_new(target, plan)
            with self.assertRaises(FileExistsError):
                g5_session.write_new(target, plan)

    def test_path_release_and_plan_drift_fail_closed(self) -> None:
        with tempfile.TemporaryDirectory(prefix="apersite-g5-session-") as directory:
            root = Path(directory)
            contract = ready_contract()
            manifest = release_bundle(root, contract)
            bad_path = session_input()
            bad_path["server_paths"]["backup_root"] = "/var/backups/apersite"
            with self.assertRaisesRegex(ValueError, "below the approved deploy_root"):
                g5_session.build_plan(contract, manifest, root, bad_path)
            overlapping = session_input()
            overlapping["server_paths"]["backup_root"] = "/opt/photo-site-demo/releases/backups"
            with self.assertRaisesRegex(ValueError, "must be disjoint"):
                g5_session.build_plan(contract, manifest, root, overlapping)
            (root / "source.tar.gz").write_bytes(b"drift")
            with self.assertRaisesRegex(ValueError, "artifact drift"):
                g5_session.build_plan(contract, manifest, root, session_input())

            manifest = release_bundle(root, contract)
            plan = g5_session.build_plan(contract, manifest, root, session_input())
            plan["remote_actions"] = 1
            with self.assertRaisesRegex(ValueError, "boundary drift"):
                g5_session.validate_plan(plan)

            plan = g5_session.build_plan(contract, manifest, root, session_input())
            plan["steps"][0]["mutation"] = True
            plan["plan_digest"] = g5_session.digest({key: item for key, item in plan.items() if key != "plan_digest"})
            with self.assertRaisesRegex(ValueError, "phase contract drift"):
                g5_session.validate_plan(plan)

    def test_phase_records_are_ordered_immutable_and_fail_closed(self) -> None:
        with tempfile.TemporaryDirectory(prefix="apersite-g5-session-") as directory:
            root = Path(directory)
            plan = self.make_plan(root)
            evidence = root / "evidence"
            with self.assertRaisesRegex(ValueError, "exactly once in order"):
                g5_session.build_phase_record(
                    plan, evidence, "remote-preflight", "PASS", "2026-08-20T10:00:00+08:00",
                    "2026-08-20T10:00:01+08:00", 0, "sha256:" + "1" * 64, "sha256:" + "2" * 64, "out of order",
                )
            first = g5_session.build_phase_record(
                plan, evidence, g5_session.PHASE_IDS[0], "PASS", "2026-08-20T10:00:00+08:00",
                "2026-08-20T10:00:01+08:00", 0, "sha256:" + "1" * 64, "sha256:" + "2" * 64, "offline release verified",
            )
            g5_session.write_new(evidence / "01-verify-local-release.json", first)
            failed = g5_session.build_phase_record(
                plan, evidence, g5_session.PHASE_IDS[1], "FAIL", "2026-08-20T10:01:00+08:00",
                "2026-08-20T10:01:01+08:00", 23, "sha256:" + "3" * 64, "sha256:" + "4" * 64, "fingerprint did not match",
            )
            g5_session.write_new(evidence / "02-verify-ssh-host.json", failed)
            with self.assertRaisesRegex(ValueError, "cannot continue after a failed"):
                g5_session.build_phase_record(
                    plan, evidence, g5_session.PHASE_IDS[2], "PASS", "2026-08-20T10:02:00+08:00",
                    "2026-08-20T10:02:01+08:00", 0, "sha256:" + "5" * 64, "sha256:" + "6" * 64, "must not continue",
                )
            with self.assertRaisesRegex(ValueError, "incomplete or out of order"):
                g5_session.evaluate(plan, evidence)

    def test_complete_session_evaluates_and_detects_digest_drift(self) -> None:
        with tempfile.TemporaryDirectory(prefix="apersite-g5-session-") as directory:
            root = Path(directory)
            plan = self.make_plan(root)
            evidence = root / "evidence"
            for ordinal, phase_id in enumerate(g5_session.PHASE_IDS, 1):
                record = g5_session.build_phase_record(
                    plan, evidence, phase_id, "PASS", f"2026-08-20T10:{ordinal:02d}:00+08:00",
                    f"2026-08-20T10:{ordinal:02d}:01+08:00", 0,
                    "sha256:" + f"{ordinal:x}" * 64, "sha256:" + f"{ordinal + 1:x}" * 64,
                    f"synthetic PASS evidence for {phase_id}",
                )
                g5_session.write_new(evidence / f"{ordinal:02d}-{phase_id}.json", record)
            report = g5_session.evaluate(plan, evidence)
            self.assertEqual("PASS", report["result"])
            self.assertTrue(report["rollback_ready"])
            self.assertEqual(len(g5_session.PHASES), report["phase_count"])
            self.assertRegex(report["report_digest"], r"^sha256:[a-f0-9]{64}$")
            self.assertEqual(report, g5_session.validate_report(report, plan, evidence))

            forged = copy.deepcopy(report)
            forged["target_environment"] = "unapproved-target"
            forged["report_digest"] = g5_session.digest({key: item for key, item in forged.items() if key != "report_digest"})
            with self.assertRaisesRegex(ValueError, "input binding drift"):
                g5_session.validate_report(forged, plan, evidence)

            target = evidence / "06-activate-stack.json"
            changed = json.loads(target.read_text(encoding="utf-8"))
            changed["note"] = "tampered"
            target.write_text(json.dumps(changed), encoding="utf-8")
            with self.assertRaisesRegex(ValueError, "record digest mismatch"):
                g5_session.evaluate(plan, evidence)


if __name__ == "__main__":
    unittest.main()
