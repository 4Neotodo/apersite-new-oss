#!/usr/bin/env python3
"""Build and evaluate fail-closed G5 deployment session evidence.

This module deliberately does not open SSH or execute a remote command.  It
binds the exact READY contract and immutable release bundle before execution,
then records externally executed phases as immutable, ordered evidence.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import re
import sys
import tempfile
from datetime import datetime
from pathlib import Path, PurePosixPath
from typing import Any
from uuid import UUID

REPO_ROOT = Path(__file__).resolve().parents[2]
if str(REPO_ROOT) not in sys.path:
    sys.path.insert(0, str(REPO_ROOT))

from tools.deployment import g5_contract  # noqa: E402
from tools.release import release_manifest  # noqa: E402

INPUT_SCHEMA = "apersite-g5-deployment-session-input/1.0"
PLAN_SCHEMA = "apersite-g5-deployment-session-plan/1.0"
PHASE_SCHEMA = "apersite-g5-deployment-phase/1.0"
REPORT_SCHEMA = "apersite-g5-deployment-session-report/1.0"
DIGEST_RE = re.compile(r"^sha256:[a-f0-9]{64}$")
SAFE_NOTE_RE = re.compile(r"^[^\x00-\x08\x0b\x0c\x0e-\x1f]{1,500}$")
SECRET_PATTERNS = (
    re.compile(r"-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----"),
    re.compile(r"gh[opsu]_[A-Za-z0-9_]{20,}"),
    re.compile(r"\bBearer\s+[A-Za-z0-9._~-]{12,}", re.IGNORECASE),
    re.compile(r"AKIA[0-9A-Z]{16}"),
)
BOUNDARIES = {
    "datadir_copy": 0,
    "dns_production_changes": 0,
    "legacy_site_writes": 0,
    "production_cutover": 0,
    "production_writes": 0,
}
PHASES = (
    ("verify-local-release", False, ("release_manifest", "source_archive", "amd64_smoke")),
    ("verify-ssh-host", False, ("host_fingerprint", "known_hosts")),
    ("remote-preflight", False, ("linux_amd64", "docker_compose", "secret_names", "path_inventory")),
    ("before-backup", True, ("backup_manifest", "backup_verification", "pre_deploy_inventory")),
    ("stage-release", True, ("remote_archive_sha256", "staged_manifest_digest")),
    ("activate-stack", True, ("compose_project", "service_state", "container_architectures")),
    ("migrate", True, ("schema_before", "migration_result", "schema_after")),
    ("readback", False, ("release_identity", "health", "service_state", "public_entry")),
    ("rollback-ready", False, ("rollback_commands", "backup_restore_reference", "previous_release_reference")),
)
PHASE_IDS = tuple(item[0] for item in PHASES)


def canonical(value: Any) -> bytes:
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode("utf-8")


def digest(value: Any) -> str:
    return "sha256:" + hashlib.sha256(canonical(value)).hexdigest()


def sha256_file(path: Path) -> str:
    value = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            value.update(chunk)
    return value.hexdigest()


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
    result = value.strip()
    for pattern in SECRET_PATTERNS:
        if pattern.search(result):
            raise ValueError(f"{label} contains secret-looking material")
    return result


def timestamp(value: Any, label: str) -> datetime:
    raw = text(value, label)
    try:
        parsed = datetime.fromisoformat(raw.replace("Z", "+00:00"))
    except ValueError as error:
        raise ValueError(f"{label} must be ISO-8601") from error
    if parsed.tzinfo is None:
        raise ValueError(f"{label} must include an offset")
    return parsed


def posix_path(value: Any, label: str) -> str:
    raw = text(value, label)
    path = PurePosixPath(raw)
    if not path.is_absolute() or ".." in path.parts or raw == "/" or "//" in raw:
        raise ValueError(f"{label} must be a safe absolute POSIX path")
    return raw.rstrip("/")


def is_under(child: str, parent: str) -> bool:
    child_path, parent_path = PurePosixPath(child), PurePosixPath(parent)
    return child_path != parent_path and parent_path in child_path.parents


def validate_session_input(value: Any, contract: dict[str, Any]) -> dict[str, Any]:
    session = mapping(value, "session input")
    exact_keys(
        session,
        {"session_input_schema", "session_id", "requested_at", "deployment_mode", "server_paths", "boundaries"},
        "session input",
    )
    if session.get("session_input_schema") != INPUT_SCHEMA:
        raise ValueError("session input schema mismatch")
    try:
        session_id = UUID(text(session.get("session_id"), "session_id"))
    except ValueError as error:
        raise ValueError("session_id must be a UUID") from error
    if str(session_id) != session["session_id"].lower():
        raise ValueError("session_id must use canonical lowercase UUID form")
    timestamp(session.get("requested_at"), "requested_at")
    if session.get("deployment_mode") != "fresh-isolated-validation":
        raise ValueError("only fresh-isolated-validation deployment mode is approved")
    if session.get("boundaries") != BOUNDARIES:
        raise ValueError("session boundary drift")

    paths = mapping(session.get("server_paths"), "server_paths")
    exact_keys(paths, {"secret_env_file", "release_root", "staging_root", "backup_root"}, "server_paths")
    normalized = {name: posix_path(paths.get(name), f"server_paths.{name}") for name in paths}
    deploy_root = contract["target"]["deploy_root"].rstrip("/")
    for name in ("release_root", "staging_root", "backup_root"):
        if not is_under(normalized[name], deploy_root):
            raise ValueError(f"server_paths.{name} must be below the approved deploy_root")
    roots = [PurePosixPath(normalized[name]) for name in ("release_root", "staging_root", "backup_root")]
    if any(left == right or left in right.parents or right in left.parents for index, left in enumerate(roots) for right in roots[index + 1 :]):
        raise ValueError("release, staging, and backup roots must be disjoint")
    if any(PurePosixPath(normalized["secret_env_file"]) == root or root in PurePosixPath(normalized["secret_env_file"]).parents for root in roots):
        raise ValueError("secret env file must not be stored under release, staging, or backup roots")
    return session


def resolve_artifact(root: Path, entry: Any, label: str) -> Path:
    item = mapping(entry, label)
    if not {"path", "sha256", "size"}.issubset(item):
        raise ValueError(f"{label} is incomplete")
    relative = Path(text(item.get("path"), f"{label}.path"))
    target = (root / relative).resolve()
    if relative.is_absolute() or not target.is_relative_to(root.resolve()) or not target.is_file():
        raise ValueError(f"{label} must resolve inside the release directory")
    if not re.fullmatch(r"[a-f0-9]{64}", str(item.get("sha256", ""))):
        raise ValueError(f"{label}.sha256 is invalid")
    if type(item.get("size")) is not int or item["size"] < 1:
        raise ValueError(f"{label}.size is invalid")
    if sha256_file(target) != item["sha256"] or target.stat().st_size != item["size"]:
        raise ValueError(f"{label} artifact drift")
    return target


def validate_release_bundle(value: Any, release_root: Path, contract: dict[str, Any]) -> dict[str, Any]:
    manifest = mapping(value, "release manifest")
    if manifest.get("manifest_schema") != release_manifest.SCHEMA:
        raise ValueError("release manifest schema mismatch")
    if manifest.get("manifest_digest") != release_manifest.manifest_digest(manifest):
        raise ValueError("release manifest digest mismatch")
    expected = contract["release"]
    if manifest.get("git_tag") != expected["git_tag"] or manifest.get("git_sha") != expected["git_sha"] or manifest.get("manifest_digest") != expected["manifest_digest"]:
        raise ValueError("release manifest identity drift from READY contract")
    resolve_artifact(release_root, manifest.get("source_archive"), "source_archive")
    platforms = mapping(manifest.get("platforms"), "release platforms")
    if "linux/amd64" not in platforms or "linux/arm64" not in platforms:
        raise ValueError("release bundle must contain amd64 and arm64 evidence")
    resolve_artifact(release_root, platforms["linux/amd64"], "linux/amd64 evidence")
    resolve_artifact(release_root, platforms["linux/arm64"], "linux/arm64 evidence")
    return manifest


def build_plan(contract_value: Any, manifest_value: Any, release_root: Path, session_value: Any) -> dict[str, Any]:
    contract = g5_contract.validate_contract(contract_value, require_ready=True)
    if "oci_amd_validation_deploy" not in contract["authorization"]["allowed_actions"]:
        raise ValueError("READY contract lacks OCI AMD validation deployment authorization")
    session = validate_session_input(session_value, contract)
    manifest = validate_release_bundle(manifest_value, release_root, contract)
    paths = session["server_paths"]
    release = contract["release"]
    release_id = f"{release['git_tag']}-{release['git_sha'][:12]}"
    session_id = session["session_id"]
    target_paths = {
        "secret_env_file": paths["secret_env_file"],
        "release_directory": f"{paths['release_root'].rstrip('/')}/{release_id}",
        "staging_directory": f"{paths['staging_root'].rstrip('/')}/{session_id}",
        "backup_directory": f"{paths['backup_root'].rstrip('/')}/{session_id}",
    }
    steps = []
    for ordinal, (phase_id, mutation, outputs) in enumerate(PHASES, 1):
        steps.append({
            "ordinal": ordinal,
            "phase_id": phase_id,
            "mutation": mutation,
            "required_outputs": list(outputs),
        })
    plan: dict[str, Any] = {
        "deployment_session_plan_schema": PLAN_SCHEMA,
        "execution_enabled": False,
        "requires_explicit_execute_remote": True,
        "session_id": session_id,
        "created_at": session["requested_at"],
        "inputs": {
            "environment_contract_digest": g5_contract.contract_digest(contract),
            "release_manifest_digest": manifest["manifest_digest"],
            "session_input_digest": digest(session),
        },
        "release": release,
        "target": {
            "environment": contract["target"]["environment"],
            "ssh_host_alias": contract["target"]["ssh_host_alias"],
            "ssh_user": contract["target"]["ssh_user"],
            "ssh_port": contract["target"]["ssh_port"],
            "host_key_sha256": contract["target"]["host_key_sha256"],
            "public_base_url": contract["target"]["public_base_url"],
            "health_url": contract["target"]["health_url"],
            "paths": target_paths,
        },
        "steps": steps,
        "rollback": contract["rollback"],
        "boundaries": BOUNDARIES,
        "remote_actions": 0,
        "note": "Plan only. No SSH, upload, migration, service restart, R2 write, DNS change, or rollback was executed.",
    }
    plan["plan_digest"] = digest(plan)
    return plan


def validate_plan(value: Any) -> dict[str, Any]:
    plan = mapping(value, "plan")
    expected = {
        "deployment_session_plan_schema", "execution_enabled", "requires_explicit_execute_remote", "session_id",
        "created_at", "inputs", "release", "target", "steps", "rollback", "boundaries", "remote_actions", "note", "plan_digest",
    }
    exact_keys(plan, expected, "plan")
    if plan.get("deployment_session_plan_schema") != PLAN_SCHEMA or plan.get("execution_enabled") is not False or plan.get("requires_explicit_execute_remote") is not True:
        raise ValueError("deployment plan execution gate drift")
    if plan.get("boundaries") != BOUNDARIES or plan.get("remote_actions") != 0:
        raise ValueError("deployment plan boundary drift")
    if plan.get("note") != "Plan only. No SSH, upload, migration, service restart, R2 write, DNS change, or rollback was executed.":
        raise ValueError("deployment plan non-execution statement drift")
    if plan.get("plan_digest") != digest({key: item for key, item in plan.items() if key != "plan_digest"}):
        raise ValueError("deployment plan digest mismatch")
    inputs = mapping(plan.get("inputs"), "plan inputs")
    exact_keys(inputs, {"environment_contract_digest", "release_manifest_digest", "session_input_digest"}, "plan inputs")
    if any(not DIGEST_RE.fullmatch(str(item)) for item in inputs.values()):
        raise ValueError("deployment plan input digest drift")
    release = mapping(plan.get("release"), "plan release")
    exact_keys(release, {"git_tag", "git_sha", "manifest_digest", "platform"}, "plan release")
    if not g5_contract.TAG_RE.fullmatch(str(release.get("git_tag", ""))) or not g5_contract.SHA_RE.fullmatch(str(release.get("git_sha", ""))) or not DIGEST_RE.fullmatch(str(release.get("manifest_digest", ""))) or release.get("platform") != "linux/amd64":
        raise ValueError("deployment plan release identity drift")
    target = mapping(plan.get("target"), "plan target")
    exact_keys(target, {"environment", "ssh_host_alias", "ssh_user", "ssh_port", "host_key_sha256", "public_base_url", "health_url", "paths"}, "plan target")
    if target.get("environment") != "oci-amd-validation" or not g5_contract.HOST_KEY_RE.fullmatch(str(target.get("host_key_sha256", ""))):
        raise ValueError("deployment plan target identity drift")
    target_paths = mapping(target.get("paths"), "plan target paths")
    exact_keys(target_paths, {"secret_env_file", "release_directory", "staging_directory", "backup_directory"}, "plan target paths")
    for name, item in target_paths.items():
        posix_path(item, f"plan target paths.{name}")
    rollback = mapping(plan.get("rollback"), "plan rollback")
    exact_keys(rollback, {"approved", "backup_manifest_required", "before_backup_required", "fallback_action", "restore_drill_required"}, "plan rollback")
    if rollback.get("approved") is not True or any(rollback.get(name) is not True for name in ("backup_manifest_required", "before_backup_required", "restore_drill_required")):
        raise ValueError("deployment plan rollback approval drift")
    text(rollback.get("fallback_action"), "plan rollback fallback_action")
    expected_steps = [
        {"ordinal": ordinal, "phase_id": phase_id, "mutation": mutation, "required_outputs": list(outputs)}
        for ordinal, (phase_id, mutation, outputs) in enumerate(PHASES, 1)
    ]
    if plan.get("steps") != expected_steps:
        raise ValueError("deployment plan phase contract drift")
    return plan


def build_phase_record(plan_value: Any, evidence_dir: Path, phase_id: str, status: str, started_at: str, finished_at: str, exit_code: int, command_digest: str, output_digest: str, note: str) -> dict[str, Any]:
    plan = validate_plan(plan_value)
    if phase_id not in PHASE_IDS:
        raise ValueError("unknown deployment phase")
    evidence_dir.mkdir(parents=True, exist_ok=True)
    entries = sorted(item for item in evidence_dir.iterdir() if item.is_file())
    if any(item.suffix.lower() != ".json" for item in entries) or any(not item.is_file() for item in evidence_dir.iterdir()):
        raise ValueError("deployment evidence directory may contain JSON files only")
    prior = [validate_phase_record(json.loads(item.read_text(encoding="utf-8")), plan) for item in entries]
    expected_index = len(prior)
    if expected_index >= len(PHASES) or phase_id != PHASE_IDS[expected_index]:
        raise ValueError("deployment phases must be recorded exactly once in order")
    if any(item["status"] != "PASS" for item in prior):
        raise ValueError("cannot continue after a failed deployment phase")
    if status not in {"PASS", "FAIL"}:
        raise ValueError("phase status must be PASS or FAIL")
    if type(exit_code) is not int or (status == "PASS") != (exit_code == 0):
        raise ValueError("phase status and exit code disagree")
    started, finished = timestamp(started_at, "started_at"), timestamp(finished_at, "finished_at")
    if finished < started:
        raise ValueError("phase finished_at precedes started_at")
    if not DIGEST_RE.fullmatch(command_digest) or not DIGEST_RE.fullmatch(output_digest):
        raise ValueError("phase command/output digest is invalid")
    safe_note = text(note, "note")
    if not SAFE_NOTE_RE.fullmatch(safe_note):
        raise ValueError("phase note contains unsupported control characters or is too long")
    ordinal = expected_index + 1
    record: dict[str, Any] = {
        "deployment_phase_schema": PHASE_SCHEMA,
        "plan_digest": plan["plan_digest"],
        "session_id": plan["session_id"],
        "phase_id": phase_id,
        "ordinal": ordinal,
        "status": status,
        "started_at": started_at,
        "finished_at": finished_at,
        "exit_code": exit_code,
        "command_digest": command_digest,
        "output_digest": output_digest,
        "required_outputs": plan["steps"][expected_index]["required_outputs"],
        "note": safe_note,
        "boundaries": BOUNDARIES,
    }
    record["record_digest"] = digest(record)
    return record


def validate_phase_record(value: Any, plan: dict[str, Any]) -> dict[str, Any]:
    record = mapping(value, "phase record")
    expected = {
        "deployment_phase_schema", "plan_digest", "session_id", "phase_id", "ordinal", "status", "started_at", "finished_at",
        "exit_code", "command_digest", "output_digest", "required_outputs", "note", "boundaries", "record_digest",
    }
    exact_keys(record, expected, "phase record")
    if record.get("deployment_phase_schema") != PHASE_SCHEMA or record.get("plan_digest") != plan["plan_digest"] or record.get("session_id") != plan["session_id"]:
        raise ValueError("phase record identity drift")
    ordinal = record.get("ordinal")
    if type(ordinal) is not int or not 1 <= ordinal <= len(PHASES) or record.get("phase_id") != PHASE_IDS[ordinal - 1]:
        raise ValueError("phase record order drift")
    if record.get("required_outputs") != plan["steps"][ordinal - 1]["required_outputs"]:
        raise ValueError("phase required output set drift")
    if record.get("status") not in {"PASS", "FAIL"} or type(record.get("exit_code")) is not int or (record["status"] == "PASS") != (record["exit_code"] == 0):
        raise ValueError("phase status/exit code drift")
    if record.get("boundaries") != BOUNDARIES:
        raise ValueError("phase boundary drift")
    if not DIGEST_RE.fullmatch(str(record.get("command_digest", ""))) or not DIGEST_RE.fullmatch(str(record.get("output_digest", ""))):
        raise ValueError("phase command/output digest drift")
    if timestamp(record.get("finished_at"), "finished_at") < timestamp(record.get("started_at"), "started_at"):
        raise ValueError("phase timestamp order drift")
    text(record.get("note"), "note")
    if record.get("record_digest") != digest({key: item for key, item in record.items() if key != "record_digest"}):
        raise ValueError("phase record digest mismatch")
    return record


def evaluate(plan_value: Any, evidence_dir: Path) -> dict[str, Any]:
    plan = validate_plan(plan_value)
    if not evidence_dir.is_dir():
        raise ValueError("deployment evidence directory does not exist")
    entries = sorted(evidence_dir.iterdir())
    if any(not item.is_file() or item.suffix.lower() != ".json" for item in entries):
        raise ValueError("deployment evidence directory may contain JSON files only")
    records = [validate_phase_record(json.loads(item.read_text(encoding="utf-8")), plan) for item in entries]
    if len(records) != len(PHASES) or [item["ordinal"] for item in records] != list(range(1, len(PHASES) + 1)):
        raise ValueError("deployment evidence is incomplete or out of order")
    if any(item["status"] != "PASS" or item["exit_code"] != 0 for item in records):
        raise ValueError("deployment evidence contains a failed phase")
    report: dict[str, Any] = {
        "deployment_session_report_schema": REPORT_SCHEMA,
        "result": "PASS",
        "session_id": plan["session_id"],
        "plan_digest": plan["plan_digest"],
        "release": plan["release"],
        "target_environment": plan["target"]["environment"],
        "phase_record_digests": [item["record_digest"] for item in records],
        "phase_count": len(records),
        "rollback_ready": records[-1]["phase_id"] == "rollback-ready",
        "boundaries": BOUNDARIES,
    }
    report["report_digest"] = digest(report)
    return report


def validate_report(value: Any, plan_value: Any, evidence_dir: Path) -> dict[str, Any]:
    report = mapping(value, "deployment session report")
    expected_keys = {
        "deployment_session_report_schema", "result", "session_id", "plan_digest", "release", "target_environment",
        "phase_record_digests", "phase_count", "rollback_ready", "boundaries", "report_digest",
    }
    exact_keys(report, expected_keys, "deployment session report")
    if report.get("deployment_session_report_schema") != REPORT_SCHEMA or report.get("result") != "PASS":
        raise ValueError("deployment session report result drift")
    if report.get("report_digest") != digest({key: item for key, item in report.items() if key != "report_digest"}):
        raise ValueError("deployment session report digest mismatch")
    expected = evaluate(plan_value, evidence_dir)
    if report != expected:
        raise ValueError("deployment session report input binding drift")
    return report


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


def command_plan(args: argparse.Namespace) -> None:
    plan = build_plan(load(args.contract), load(args.release_manifest), Path(args.release_dir).resolve(), load(args.session_input))
    write_new(Path(args.out).resolve(), plan)
    print(json.dumps({"planned": True, "execution_enabled": False, "remote_actions": 0, "plan_digest": plan["plan_digest"], "out": str(Path(args.out).resolve())}, separators=(",", ":")))


def command_record(args: argparse.Namespace) -> None:
    record = build_phase_record(load(args.plan), Path(args.evidence_dir).resolve(), args.phase, args.status, args.started_at, args.finished_at, args.exit_code, args.command_digest, args.output_digest, args.note)
    target = Path(args.evidence_dir).resolve() / f"{record['ordinal']:02d}-{record['phase_id']}.json"
    write_new(target, record)
    print(json.dumps({"recorded": True, "phase": record["phase_id"], "status": record["status"], "record_digest": record["record_digest"], "out": str(target)}, separators=(",", ":")))


def command_evaluate(args: argparse.Namespace) -> None:
    report = evaluate(load(args.plan), Path(args.evidence_dir).resolve())
    write_new(Path(args.out).resolve(), report)
    print(json.dumps({"evaluated": True, "result": "PASS", "rollback_ready": True, "report_digest": report["report_digest"], "out": str(Path(args.out).resolve())}, separators=(",", ":")))


def command_validate_report(args: argparse.Namespace) -> None:
    report = validate_report(load(args.report), load(args.plan), Path(args.evidence_dir).resolve())
    print(json.dumps({"validated": True, "result": report["result"], "rollback_ready": report["rollback_ready"], "report_digest": report["report_digest"]}, separators=(",", ":")))


def parser() -> argparse.ArgumentParser:
    root = argparse.ArgumentParser()
    commands = root.add_subparsers(dest="command", required=True)
    plan = commands.add_parser("plan")
    for name in ("contract", "release-manifest", "release-dir", "session-input", "out"):
        plan.add_argument(f"--{name}", required=True)
    plan.set_defaults(func=command_plan)
    record = commands.add_parser("record-phase")
    for name in ("plan", "evidence-dir", "phase", "status", "started-at", "finished-at", "command-digest", "output-digest", "note"):
        record.add_argument(f"--{name}", required=True)
    record.add_argument("--exit-code", required=True, type=int)
    record.set_defaults(func=command_record)
    evaluate_command = commands.add_parser("evaluate")
    for name in ("plan", "evidence-dir", "out"):
        evaluate_command.add_argument(f"--{name}", required=True)
    evaluate_command.set_defaults(func=command_evaluate)
    validate_report_command = commands.add_parser("validate-report")
    for name in ("report", "plan", "evidence-dir"):
        validate_report_command.add_argument(f"--{name}", required=True)
    validate_report_command.set_defaults(func=command_validate_report)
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
