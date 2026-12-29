# G5 deployment preparation tools

`g5_contract.py` validates the non-secret environment handoff from P3-003B. A `BLOCKED` contract may contain explicit placeholders and keeps the remote-write gate closed. A `READY` contract must contain concrete non-sensitive target values, an Owner authorization record, approved rollback, the fixed release identity, and zero production/legacy boundaries.

```powershell
python tools/deployment/g5_contract.py validate --contract infra/deployment/g5-environment-contract.example.json
python tools/deployment/g5_contract.py validate --contract <ready-contract.json> --require-ready
python tools/deployment/g5_contract.py render-plan --contract <ready-contract.json> --out <new-plan.json>
./scripts/g5-offline-preflight.ps1 -Contract <contract.json> -ReleaseManifest <release-manifest.json> -OutFile <new-evidence.json>
```

The rendered plan always has `execution_enabled=false`; it never opens SSH, uploads artifacts, changes DNS, writes R2, restarts services, or applies migrations. Those actions require a later task with a validated `READY` contract and specific remote authorization. Secret values remain in the human-controlled/server-side secret store and must never be added to the contract.

`g5_session.py` is the next control layer. It binds a READY contract, the exact
release manifest and local release artifacts, and the non-sensitive server path
profile into an immutable nine-phase session plan. The plan still performs zero
remote actions. During an authorized execution, the caller records the digest
of each exact command and redacted output in order; evaluation refuses missing,
failed, reordered, overwritten, boundary-drifted, or digest-drifted evidence.

```powershell
python tools/deployment/g5_session.py plan `
  --contract <ready-contract.json> `
  --release-manifest <release-dir/release-manifest.json> `
  --release-dir <release-dir> `
  --session-input <session-input.json> `
  --out <new-session-plan.json>

python tools/deployment/g5_session.py record-phase `
  --plan <session-plan.json> --evidence-dir <new-evidence-dir> `
  --phase verify-local-release --status PASS --exit-code 0 `
  --started-at <ISO-8601> --finished-at <ISO-8601> `
  --command-digest sha256:<digest> --output-digest sha256:<digest> `
  --note <redacted-note>

python tools/deployment/g5_session.py evaluate `
  --plan <session-plan.json> --evidence-dir <evidence-dir> `
  --out <new-session-report.json>

python tools/deployment/g5_session.py validate-report `
  --report <session-report.json> --plan <session-plan.json> `
  --evidence-dir <evidence-dir>
```

`record-phase` records evidence; it does not execute the command. The actual
remote command may only be run by an authorized task after its exact target,
command, rollback, and host fingerprint have been reviewed.
