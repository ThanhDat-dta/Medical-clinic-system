# Phase 3 synthetic environment — operator runbook

Status: **files prepared only. Nothing in this directory has been executed or validated.**
**HTTP integration is NOT READY:** the runner, bootstrap and suite fail closed
before database access because an API instance's actual PostgreSQL binding
has not been independently proven. The resource names in this historical
example are not approved for the current task; do not execute its provisioning,
service, runner, UAT or teardown commands. HTTP and transaction harnesses
require separate target-specific operator approvals.

Future readiness requires trustworthy, fresh, independently verified evidence
binding the specific API process and its actual database connection to the
approved PostgreSQL `system_identifier`, database OID and v28 schema stamp.
Protect any attestation against spoofing and replay, and reconcile it with
independently obtained target evidence. A manifest `instance_id`, configured
host, IP, database name or observed session address alone is insufficient.
The operator must also prove no timed-out server request remains active before
reconciling or cleaning synthetic fixtures; client timeout is not rollback.
The HTTP suite reports its synthetic fixture marker when it detects
contamination. Inspect marker-owned users, patients, doctors and schedules and
their related appointments, check-ins, queue entries/events, encounters,
medical records, audit and idempotency rows. Reconfirm ownership of every row;
do not delete or restore them automatically. The in-process contamination flag
does not survive restart or provide persistent target quarantine. Do not reuse
the target after uncertainty until separately authorized operator reconciliation.

The commands below are historical planning examples, not current authorization.
Future commands require separate operator approval against newly approved resources.
Never run Compose from the repository root for this environment, never reuse `pgdata`, `edge`, `backend`,
`postgres_admin`, ports 5433/8080/5173, or the images `medical-clinic-*:development`.

## Why this layout
- `runner`, `api`, `postgres` and optional UAT frontend share one **internal** Docker network (`mcs-phase3-net`, 10.77.29.0/24).
  PostgreSQL and API have no published ports; the UAT frontend is bound only to host loopback on port 4174 and proxies `/api/`
  only to the synthetic API. The network has no route to the existing stack.
- The runner must run **inside** that network. The runner compares `inet_server_addr()`/`inet_server_port()` with the
  manifest. Through a Docker published port PostgreSQL reports the container-side address/port, so a host-side runner
  would fail closed (safe but unusable). This reasoning is from PostgreSQL/Docker behaviour and is not yet observed here.
- API URL `http://10.77.29.11:80` satisfies the runner rules (IP host, explicit port, not 5173/8080).
- Before first use confirm 10.77.29.0/24 is not used by another Docker network (read-only: `docker network ls` then
  `docker network inspect` per network).

## Gate B — database provisioning
Set variables in the operator shell only (never in a repo file): `PHASE3_PG_BOOTSTRAP_USER`,
`PHASE3_PG_BOOTSTRAP_PASSWORD`, `PHASE3_DB_NAME` (`mcs_phase3_test_<id>`), `PHASE3_DB_USER`, `PHASE3_DB_PASSWORD`,
`PHASE3_JWT_SECRET`, `PHASE3_SECURITY_SALT`, `PHASE3_MANIFEST_DIR`. Use new random values, not values from `.env`.

1. `docker compose -f infrastructure/phase3-synthetic/docker-compose.yml up -d postgres`
   Evidence: `docker inspect mcs-phase3-postgres` shows only network `mcs-phase3-net`, IP 10.77.29.10, volume
   `mcs_phase3_pgdata`, no published ports.
2. Create a **non-superuser** application role and the database owned by it (bootstrap role is used only here):
   `CREATE ROLE <app> LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE PASSWORD ...;` and
   `CREATE DATABASE <PHASE3_DB_NAME> OWNER <app>;`
   (feed the SQL on stdin to `psql` inside the container with `-v` variables so the password never appears in a process list).
3. As `<app>`, apply the fresh-install driver once: `psql -v ON_ERROR_STOP=1 -U <app> -d <db> -f /migrations/production_setup.sql`.
   Never `database/setup.sql`. `pgcrypto` and `unaccent` are trusted extensions in PostgreSQL 13+, so the database owner
   should be able to create them; if not, stop and report (do not make the app role a superuser).
4. Baseline specialty: `psql -v ON_ERROR_STOP=1 -U <app> -d <db> -f /phase3/specialty-baseline.sql`.
5. Verify (read-only SQL): `SELECT count(*) FROM specialties WHERE is_active` is at least 1;
   `SELECT late_arrival_first_threshold_minutes, late_arrival_second_threshold_minutes FROM clinic_settings ORDER BY id LIMIT 1` is `15, 20`;
   `SELECT count(*) FROM patients`, `users`, `appointments` are all 0 (no real patient data);
   `SELECT current_database(), (SELECT oid FROM pg_database WHERE datname=current_database()), (SELECT system_identifier FROM pg_control_system()), inet_server_addr(), inet_server_port()`
   run as `<app>` over TCP (`-h 10.77.29.10`) — this also proves the app role may call `pg_control_system()`.
   If it is denied, grant only `GRANT EXECUTE ON FUNCTION pg_control_system() TO <app>;` — never SUPERUSER.
6. Record the identity values for the manifest.

## Gate C — API–DB binding
1. `docker compose -f infrastructure/phase3-synthetic/docker-compose.yml --profile api up -d --build api`
   (builds `mcs-phase3-backend:synthetic`; it does not touch `medical-clinic-backend:development`).
2. Evidence from deployment config: `docker inspect mcs-phase3-api` — env `DB_HOST=10.77.29.10`, `DB_DATABASE` equals the
   synthetic name, `APP_ENV=test`, `PHASE3_TEST_CLOCK_ENABLED=1`, only network `mcs-phase3-net`.
3. Evidence of no path to production: `docker network inspect mcs-phase3-net` lists exactly the three `mcs-phase3-*`
   containers, `Internal: true`.
4. Evidence from the database: after the operator's own harmless request to the synthetic API,
   `SELECT datname, client_addr FROM pg_stat_activity WHERE datname = '<db>'` shows `client_addr = 10.77.29.11`.
5. Operator attests no other process writes to this database during the run (the queue-sequence assertion needs it).
These observations are not independent API–DB binding proof; the runner remains blocked.

## Gate D — manifest
Copy `manifest.template.json` to `<PHASE3_MANIFEST_DIR>/manifest.json` (outside the repository), fill every field,
set `approval.status` to `APPROVED` only after gates B and C, and give it a short expiry.
The template ships as `PENDING_OPERATOR_APPROVAL`, which the runner rejects.

## Gate E — runner validation
`docker compose -f infrastructure/phase3-synthetic/docker-compose.yml --profile runner run --rm runner php tests/Support/run-phase3-isolated.php --validate-only`
(compares configuration to the manifest; no DB access, no PHPUnit).

## Gate F — runtime authorization
The command is currently blocked even if B–E have recorded evidence and the
operator signs off; it is shown only as a historical example:
`docker compose -f infrastructure/phase3-synthetic/docker-compose.yml --profile runner run --rm runner`
(runs `composer test:phase3-isolated`). The image contains the test code as of the last `--build`; rebuild after test changes.
Do not run PHPUnit directly. Do not run any other integration test against this environment.

## Browser UAT
After Phase 3 integration passes, start only the synthetic frontend:
`docker compose -f infrastructure/phase3-synthetic/docker-compose.yml --profile api --profile uat up -d frontend`
The browser URL is `http://127.0.0.1:4174`; only this loopback port is published. Nginx serves the frontend and proxies
`/api/` to `http://10.77.29.11:80/api/` on the internal network. Do not use the project frontend, ports 5173/8080,
or any production API. Use only synthetic accounts and records.

## Teardown (only for this environment)
`docker compose -f infrastructure/phase3-synthetic/docker-compose.yml --profile api --profile runner down`
removes only the `mcs-phase3-*` containers and network. Remove the volume only by name
(`docker volume rm mcs_phase3_pgdata`) after confirming with `docker volume inspect` it is this environment's volume.
Never use `down -v` at the repository root.
