# Migration package tool

`migration.py` handles only neutral, read-only-exported package data. It never connects to the legacy site and never writes WordPress directly.

```powershell
python tools/migration/migration.py validate --package tests/fixtures/migration-v1
python tools/migration/migration.py plan --package <package> --backup <verified-backup.json> --out <plan.json> --fixture-out <content-fixture.json>
docker compose --profile tools run --rm wp-cli aper fixture load --file=<mounted-content-fixture.json>
python tools/migration/migration.py reconcile --plan <plan.json> --fixture <content-fixture.json> --observed <wp-cli-readback.json>
```

The plan and generated fixture are immutable outputs. Apply requires a verified pre-import logical backup. Rollback means restoring that backup in an isolated, controlled workflow; the tool does not broad-delete rows.
