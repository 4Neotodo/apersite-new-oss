# Backup manifest tool

`backup_manifest.py` records and verifies exact logical DB, media-manifest, and non-secret configuration-template artifacts.

```powershell
python tools/backup/backup_manifest.py create <required arguments> --out backup-manifest.json
python tools/backup/backup_manifest.py verify --manifest backup-manifest.json
```

The manifest is immutable, stores relative paths and SHA-256/size readback, and binds Git/app/schema/media-manifest identity, retention class, and restore instructions. It does not create or store production secrets. Database artifacts must be logical dumps, never a MariaDB datadir copy.
