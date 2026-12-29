# G5 observation and candidate gate

`g5_observation.py` validates immutable endpoint, host-day, and recovery evidence and evaluates the complete OCI AMD + R2 production-candidate gate.

```powershell
python tools/validation/g5_observation.py validate --file <observation.json>
python tools/validation/g5_observation.py record-host-day <required metrics/check flags> --out <new-host-day.json>
python tools/validation/g5_observation.py record-recovery <completed check flags> --out <new-recovery.json>
python tools/validation/g5_observation.py evaluate --observations <endpoint-dir> --host-days <host-day-dir> --recovery <recovery.json> --contract <ready-contract.json> --out <new-gate-report.json>
python -m unittest tools.validation.test_g5_observation
```

The evaluator requires a READY environment contract with network/comment validation authorization, and rejects endpoint hosts that differ from its approved main/R2 domains. It then requires exactly 14 continuous Asia/Shanghai days; China Mobile, China Telecom, and China Unicom; at least two regions including South China; morning, afternoon, and `20:00–23:30` page samples; daily comment GET/POST; daily R2 thumbnail/viewer/large/poster/video MISS and HIT samples; stable video `206`; latency/success thresholds; OOM and unexpected exits equal to zero; daily resource headroom; restart/restore; `linux/arm64` same-release evidence; and zero production/legacy boundaries. The final report binds the contract plus exact endpoint/host-day digest sets and recovery evidence.

## Guarded online probe

The probe does nothing unless `--execute-network` is present. It additionally requires a validated `READY` G5 environment contract containing `network_validation`; comment POST also requires `comment_validation_write`, `--allow-validation-write`, and a small JSON payload. URL hosts must match the approved main or R2 Custom Domain. Private, loopback, link-local, multicast, and unspecified resolved addresses are rejected. Real DNS/TCP/TLS/HTTP failures are written as immutable failed observations for diagnosis; policy/authorization errors fail before networking.

```powershell
python tools/validation/g5_observation.py probe --contract <ready-contract.json> --role page --method GET --url https://photos.example.test/ --probe-id <id> --carrier "China Mobile" --region Guangzhou --region-group south_china --time-window peak --cache-mode NA --execute-network --out <new-observation.json>
```

P3-008B itself runs only synthetic/local validation. The command above is not an authorization to contact or mutate remote hosts, object storage, DNS, or any live site.
