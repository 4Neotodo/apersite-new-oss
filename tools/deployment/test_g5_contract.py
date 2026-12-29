#!/usr/bin/env python3
"""Fail-closed tests for the G5 environment contract."""

from __future__ import annotations

import json
import tempfile
import unittest
from pathlib import Path

from tools.deployment import g5_contract


def ready_contract() -> dict:
    example = Path(__file__).resolve().parents[2] / "infra" / "deployment" / "g5-environment-contract.example.json"
    value = json.loads(example.read_text(encoding="utf-8"))
    value["status"] = "READY"
    value["issued_at"] = "2026-08-20T00:00:00Z"
    value["remote_write_gate"] = "OPEN"
    value["authorization"] = {
        "approved": True,
        "scope_limited": True,
        "authorization_record": "Synthetic test approval record",
        "allowed_actions": ["oci_amd_validation_deploy", "r2_validation"],
    }
    value["target"].update(
        {
            "ssh_host_alias": "example-photos-validation",
            "ssh_user": "deploy",
            "host_key_sha256": "SHA256:abcdefghijklmnopqrstuvwxyzABCDE1234567890=",
            "deploy_root": "/opt/photo-site-demo",
        }
    )
    value["dns"]["media_record"] = "media.example.test"
    value["r2"].update(
        {
            "bucket_alias": "apersite-validation",
            "endpoint": "https://account.example.r2.cloudflarestorage.com",
            "custom_domain": "https://media.example.test",
            "object_prefix": "p3-validation/",
        }
    )
    value["rollback"].update(
        {
            "approved": True,
            "fallback_action": "stop the isolated validation stack, restore the verified before-backup, and leave the legacy site unchanged",
        }
    )
    return value


class G5ContractTest(unittest.TestCase):
    def test_blocked_example_validates_but_cannot_render(self) -> None:
        path = Path(__file__).resolve().parents[2] / "infra" / "deployment" / "g5-environment-contract.example.json"
        value = json.loads(path.read_text(encoding="utf-8"))
        self.assertEqual("BLOCKED", g5_contract.validate_contract(value)["status"])
        with self.assertRaisesRegex(ValueError, "requires a READY"):
            g5_contract.deployment_plan(value)

    def test_ready_contract_renders_non_executing_plan(self) -> None:
        value = ready_contract()
        validated = g5_contract.validate_contract(value, require_ready=True)
        plan = g5_contract.deployment_plan(validated)
        self.assertFalse(plan["execution_enabled"])
        self.assertEqual(g5_contract.contract_digest(value), plan["contract_digest"])
        self.assertEqual(g5_contract.EXPECTED_BOUNDARIES, plan["boundaries"])
        self.assertEqual(8, len(plan["steps"]))

    def test_negative_boundaries_placeholders_secrets_and_r2_dev(self) -> None:
        cases: list[tuple[str, dict, str]] = []
        boundary = ready_contract(); boundary["boundaries"]["production_cutover"] = 1
        cases.append(("boundary", boundary, "boundary contract drift"))
        placeholder = ready_contract(); placeholder["target"]["ssh_user"] = "<P3-003B_REQUIRED>"
        cases.append(("placeholder", placeholder, "placeholder"))
        secret_field = ready_contract(); secret_field["authorization"]["api_token"] = "not-even-a-real-token"
        cases.append(("secret-field", secret_field, "secret-bearing field"))
        secret_value = ready_contract(); secret_value["authorization"]["authorization_record"] = "Bearer synthetic-contract-negative"
        cases.append(("secret-value", secret_value, "secret-looking value"))
        r2_dev = ready_contract(); r2_dev["r2"]["custom_domain"] = "https://preview.r2.dev"
        cases.append(("r2-dev", r2_dev, "cannot use r2.dev"))
        production_action = ready_contract(); production_action["authorization"]["allowed_actions"].append("production_cutover")
        cases.append(("production-action", production_action, "forbidden production actions"))
        unknown = ready_contract(); unknown["target"]["unreviewed_mode"] = "write"
        cases.append(("unknown-field", unknown, "target field set drift"))
        for name, value, message in cases:
            with self.subTest(name=name), self.assertRaisesRegex(ValueError, message):
                g5_contract.validate_contract(value, require_ready=True)

    def test_render_refuses_overwrite(self) -> None:
        with tempfile.TemporaryDirectory(prefix="apersite-g5-contract-") as directory:
            target = Path(directory) / "plan.json"
            plan = g5_contract.deployment_plan(ready_contract())
            g5_contract.write_new(target, plan)
            with self.assertRaises(FileExistsError):
                g5_contract.write_new(target, plan)


if __name__ == "__main__":
    unittest.main()
