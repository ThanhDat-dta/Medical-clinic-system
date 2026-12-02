# Phase 3 PostgreSQL Operator Runbook

**Current readiness: NOT READY.** Do not execute the integration commands
below yet. The HTTP harness is fail-closed pending independent API–DB binding.
The transaction suite and standalone worker are also unconditionally blocked
before connecting, because a verified run-bound worker lease and persistent,
target-bound quarantine are not implemented. This is a safety stop, not an
implementation of quarantine; restarting does not reconcile a target.
Transaction-harness preflight and cleanup changes have only offline validation;
the race and fault-injection PostgreSQL regression definitions and complete
HTTP race cleanup still require work. A separate approval is required for each
harness and is not supplied by this runbook.
The transaction target verifies address and database/schema OIDs but does not
bind its connections to an approved PostgreSQL system identifier. The
preflight and runtime connections are separate, so the operator's exclusive
window and instance identity are not independently proved by this harness.

## Source revision and evidence boundary

The current source target is **v28**: v25 adds the clinic-operation
`result_snapshot`, v27 extends its operation constraint for late-arrival
deferral, and v28 adds Chat request idempotency and token reservations. Both
setup drivers and the manifest order the 31 schema inputs through v28.
The target validator requires that last manifest entry and revision v28; the
digest is the custom `manifestDigest()` over ordered hashes and other bound
fields, not the raw JSON file hash.

These are source/configuration checks only. They do not prove any database
was upgraded or that a stamp is truthful. After separately approved synthetic
provisioning and independent catalog/identity verification, the
migration-operator preflight checks the singleton stamp against the target's
v28 revision and approved digest. The preflight does not establish system
identifier, API-to-connection binding, continuous exclusivity, or quarantine;
the hard stops remain. Previously issued approvals must not be reused after
any digest-bound input changes.

The commands and approval steps below are historical planning material, not
permission to provision, stamp, grant, or run a harness. Where older prose
mentions changing the manifest from BLOCKED, that transition has already
occurred in source and does not establish target approval. For the incomplete
API versus transaction-role privilege inventory, see
[Synthetic ACL requirements](docs/phase-3-synthetic-acl-requirements.md).

## Purpose and safety boundary

This runbook prepares an operator to provision a **new, disposable, synthetic**
PostgreSQL target for the Clinic Operations transaction-boundary integration
suite. The selected baseline is
`database/migrations/production_setup.sql`. Do not use `database/setup.sql`,
because it runs `database/seeds/seed.sql`.
Run the PHP commands with PHP 8.3 or newer, the Composer-required PHP
extensions enabled (including `mbstring` for PHPUnit), and the backend Composer
dependencies installed. Run the PowerShell commands from the specified
working directory. The interactive database preflight additionally requires a
POSIX-compatible terminal with `stty`; native Windows PowerShell alone does
not meet that requirement.

This runbook does not authorize access to an existing database. Never use
`clinic_booking`, production data, patient data, or a copy of an existing
database. Do not start the integration suite until every gate below is PASS.
The harness does not automatically drop a database or delete test rows.
The standalone operator package is in
`infrastructure/phase3-postgres-operator/`. It is not a Docker Compose stack.
Do not run `infrastructure/phase3-synthetic/docker-compose.yml` for this
transaction-boundary target; do not reuse `mcs_phase3_pgdata`, any
`mcs-verify` resource, or the existing `mcs-phase3-*` environment.

## Current source gate

The source manifest is `CONFIRMED` with no listed blockers. This is source
metadata, not evidence that a database exists or is approved. A separate
operator must independently verify a new synthetic target, its schema and
exclusive writer window, and approve the digest-bound target. The integration
target rejects an unconfirmed manifest or unresolved blockers.

The manifest digest includes each schema path/hash in execution order, setup
script paths/hashes, manifest status and blockers, and the selected baseline's
status/path/seed policy. It does not include descriptive migration notes,
fixtures, approval timestamps, or the external target. Changing the manifest
from `BLOCKED` to `CONFIRMED` and clearing blockers changes the digest. Obtain
the final digest only after that transition; any later change to a digest-bound
field invalidates the stamp and external approval.

## Provisioning package

The prepared files are:

- `infrastructure/phase3-postgres-operator/provision-new-target.psql`:
  fails closed unless the TCP server address, port, PostgreSQL system
  identifier, and database-name format match operator-supplied values; it
  checks `CREATEROLE` and `CREATEDB` before any writes, creates the three
  isolated roles and one new database, and does not change privileges on
  `postgres`, `template1`, or any other database. Existing role/database
  names cause an error rather than reuse.
- `infrastructure/phase3-postgres-operator/verify-baseline.sql`: read-only
  identity, required-table, v25-column, and baseline-row-count evidence.
- `infrastructure/phase3-postgres-operator/grant-runtime-access.psql`:
  applies the runtime table and sequence allowlist only when connected to the
  requested database as `schema_owner` with `public` as current schema.
- `infrastructure/phase3-postgres-operator/verify-runtime-access.sql`:
  read-only exact effective-ACL comparison for every table/view/sequence in
  the target schema, plus role, membership, database, schema, and ownership
  checks after grants.
- `infrastructure/phase3-postgres-operator/target.template.json`: exact
  `approval`/`target` shape consumed by
  `ClinicOperationsIntegrationTarget`; placeholders and pending approval are
  intentionally rejected until replaced and approved.

These are operator-run materials. None has been executed or validated against
PostgreSQL. They do not create Docker resources, install the schema stamp or
fault hook, run migrations, or clean up data.
Do not use `infrastructure/phase3-synthetic/manifest.template.json`; that
belongs to a separate harness and does not match this integration target.

## 1. Provision a new synthetic database

1. Use a dedicated, network-isolated PostgreSQL instance or isolated test
   cluster. Confirm through the provider/instance control plane that it is not
   production and has no route, replication, or shared credentials to a real
   clinic database. Do not use any existing Compose volume or network, in
   particular `mcs_phase3_pgdata`, `mcs-verify`, `clinic_booking`, or the
   existing `mcs-phase3-*` environment.
2. Choose a unique database name matching
   `mcs_txn_test_[a-z0-9_]{3,48}`. Do not use `clinic_booking`.
3. Use the isolated instance's approved provisioning administrator to create
   three independent roles and the empty database. The prepared script creates:
   - `schema_owner`: `NOLOGIN`, `NOSUPERUSER`, `NOCREATEDB`, and
     `NOCREATEROLE`. This role owns the synthetic database and schema objects.
   - `migration_operator`: login-enabled but `NOINHERIT`, `NOSUPERUSER`,
     `NOCREATEDB`, and `NOCREATEROLE`. Grant membership in `schema_owner` so
     this role can explicitly `SET ROLE schema_owner` in its provisioning
     session; grant it no other role memberships. Use this login only for
     provisioning/migration work on the synthetic target.
   - a separate login-enabled runtime test role with no membership in either
     `migration_operator` or `schema_owner`; define it as `NOINHERIT` and give
     it no database/schema ownership. Grant this role only the direct runtime
     privileges described in section 6.

   Do not grant the runtime role membership, inherited privileges, or
   credentials for either provisioning role. Protect login passwords using the
   approved secret manager or interactive secret entry; never put a password
   in shell history, a command argument, a repository file, or logs.

   From the repository root in PowerShell, provide the independently approved
   TCP endpoint, system identifier, and unique database name as non-secret
   psql variables. Run this only after confirming the connected instance
   identity through the provider control plane:

   ```powershell
   $pgHost = '<approved synthetic private IP>'
   $pgPort = '5432'
   $pgSystemIdentifier = '<approved PostgreSQL system identifier>'
   $syntheticDatabase = 'mcs_txn_test_<unique suffix>'
   $provisioningAdmin = '<approved provisioning administrator>'
   psql -X --password --host=$pgHost --port=$pgPort --username=$provisioningAdmin --dbname=postgres --set="approved_host_ip=$pgHost" --set="approved_port=$pgPort" --set="approved_system_identifier=$pgSystemIdentifier" --set="synthetic_database=$syntheticDatabase" --set="provisioning_admin=$provisioningAdmin" --file=infrastructure\phase3-postgres-operator\provision-new-target.psql
   ```

   The script checks `current_database() = 'postgres'`, the server address,
   port, system identifier, database-name format, and both required
   provisioning attributes before creating roles or the database. It does not
   change ACLs on `postgres`, `template1`, or any other existing database, and
   does not set passwords. To create the target with `schema_owner` as its
   owner, the script temporarily grants the provisioning principal membership
   in the newly created `schema_owner` role and revokes that membership
   immediately after successful database creation. Verify that no such
   membership remains. Set the migration login password in an interactive
   `psql` session using `\password migration_operator`; let `psql` prompt for
   the new value. Do not set the runtime password until the
   database-specific `pg_hba.conf` restriction in section 6 is installed and
   independently verified. Never put passwords in SQL, command arguments,
   process environment captured in logs, repository files, or shell history.
   Do not grant any role membership to `clinic_txn_runtime`.
4. Apply the baseline from the repository root by logging in as
   `migration_operator` and asking `psql` to `SET ROLE schema_owner`. First
   verify the login and effective role in a separate read-only command:

   ```powershell
   psql -X --password --host=$pgHost --port=$pgPort --username=migration_operator --role=schema_owner --dbname=$syntheticDatabase --command="SELECT session_user, current_user, current_role;"
   ```

   Proceed only when `session_user` is `migration_operator` and both
   `current_user` and `current_role` are `schema_owner`. The `--role` option
   issues `SET ROLE` after login; membership allows this explicit transition,
   while `NOINHERIT` prevents implicit use of owner privileges. Apply the
   baseline in a new psql session with the same login and role switch:

   `production_setup.sql` includes the 31 schema files in manifest order:

   1. `schema.sql`
   2. `schema_v2_additions.sql`
   3. `schema_v3_patient_profile.sql`
   4. `schema_v4_articles.sql`
   5. `schema_v5_doctor_portal.sql`
   6. `schema_v6_admin_portal.sql`
   7. `schema_v7_admin_portal_2.sql`
   8. `schema_v7_default_doctor_schedules.sql`
   9. `schema_v8_clinic_reviews.sql`
   10. `schema_v8_queue_jobs.sql`
   11. `schema_v9_article_images.sql`
   12. `schema_v10_admin_article_publishing.sql`
   13. `schema_v11_medication_inventory.sql`
   14. `schema_v12_email_verification_codes.sql`
   15. `schema_v13_schedule_status.sql`
   16. `schema_v14_appointment_cancellation_requests.sql`
   17. `schema_v15_appointment_waitlist.sql`
   18. `schema_v16_hybrid_queue.sql`
   19. `schema_v8_chat_knowledge.sql`
   20. `schema_v17_appointment_idempotency_and_overlap.sql`
   21. `schema_v18_auth_refresh_and_booking_outbox.sql`
   22. `schema_v19_doctor_schedule_exceptions.sql`
   23. `schema_v20_notification_queue_reliability.sql`
   24. `schema_v21_notification_delivery_reconciliation.sql`
   25. `schema_v22_patient_medical_history_provenance.sql`
   26. `schema_v23_reception_operations.sql`
   27. `schema_v24_phase3_supplementary_policies.sql`
   28. `schema_v25_patient_idempotency_snapshot.sql`
   29. `schema_v26_doctor_row_lock_function.sql`
   30. `schema_v27_late_arrival_defer_idempotency.sql`
   31. `schema_v28_chat_ai_idempotency_reservations.sql`

   The script's `\ir` includes use paths relative to
   `database/migrations/production_setup.sql`. From the repository root, an
   operator-approved invocation has this form (substitute only the synthetic
   host, port, and database name; allow the client to prompt for credentials):

   ```powershell
   psql -X --password --set=ON_ERROR_STOP=1 --host=$pgHost --port=$pgPort --username=migration_operator --role=schema_owner --dbname=$syntheticDatabase --file=database\migrations\production_setup.sql
   ```

   Do not run `database/setup.sql` or `database/seeds/seed.sql`. If a baseline
   step fails, stop and retain the target for review; do not retry blindly,
   switch baseline, or drop/recreate the database without a separate explicit
   operator decision. The authoritative execution order is the 31 `\ir`
   entries listed above and in `database/schema-manifest.json`; do not reorder,
   omit, or separately rerun a migration.

5. Capture source-level-independent baseline evidence using the read-only
   script. Keep the output with the operator provisioning record:

   ```powershell
   psql -X --password --set=ON_ERROR_STOP=1 --host=$pgHost --port=$pgPort --username=migration_operator --role=schema_owner --dbname=$syntheticDatabase --file=infrastructure\phase3-postgres-operator\verify-baseline.sql
   ```

   Confirm the identity matches the approved synthetic instance, login and
   effective roles are as expected, all listed tables and the v25
   `clinic_operation_idempotency.result_snapshot` column are present, and
   `baseline_users`, `baseline_patients`, `baseline_appointments`, and
   `other_database_sessions` are zero. Stop if any result differs; do not
   repair by copying data or rerunning a partially applied migration.

## 2. Review migration data effects

The no-demo-seed baseline is not an empty database. The selected migrations
still insert or update migration-defined application content and perform
conditional backfills:

- `schema_v2_additions.sql`: updates existing doctor profiles and inserts
  reviews based on rows present at that point.
- `schema_v4_articles.sql`: inserts fixed article examples; some doctor-authored
  examples depend on demo doctor accounts, while admin examples are inserted
  directly.
- `schema_v5_doctor_portal.sql`: fills missing schedule/profile room values.
- `schema_v6_admin_portal.sql`: updates inventory fields for matching medication
  names.
- `schema_v7_admin_portal_2.sql`: creates `clinic_settings` row 1 and conditionally
  adds demo schedules/qualifications and changes sample article statuses.
- `schema_v7_default_doctor_schedules.sql`: inserts weekday schedules for
  active doctors that already exist.
- `schema_v8_chat_knowledge.sql`: inserts clinic contact information derived
  from settings and fixed knowledge-base entries.
- `schema_v9_article_images.sql` and `schema_v10_admin_article_publishing.sql`:
  backfill article image and publication fields.
- `schema_v11_medication_inventory.sql`: backfills inventory values and creates
  opening stock movements for existing medications with positive stock.
- `schema_v14_appointment_cancellation_requests.sql`: backfills qualifying
  pending appointment cancellation timestamps.
- `schema_v20_notification_queue_reliability.sql` and
  `schema_v21_notification_delivery_reconciliation.sql`: update legacy queued
  job states and create delivery-attempt schema.
- `schema_v22_patient_medical_history_provenance.sql`: updates allergy
  verification state and rejects duplicate patient/allergen rows.
- `schema_v23_reception_operations.sql`: conditionally backfills legacy check-ins,
  queue entries/events, encounters, daily sequence values, and medical-record
  encounter/status links from qualifying appointments and records.

The source also contains data-dependent migration checks: v17 rejects
overlapping active appointments; v22 rejects duplicate allergy entries; v23
validates medical-record constraints after its conditional backfill. The
operator must inspect migration output and verify the resulting schema; source
hashes alone do not prove a successful database application.

## 3. Verify database identity and schema

Before granting runtime access, connect to the newly provisioned synthetic
database as `migration_operator` with `--role=schema_owner` and record the
results of read-only identity checks. Verify at minimum:

- `current_database()` equals the unique approved `mcs_txn_test_...` name.
- The database OID, server address, and server port are recorded.
- `current_user` and `current_role` are `schema_owner` in the migration
  session; the runtime login is independent and is not a member of either
  provisioning role.
- The selected schema is the intended schema (the harness requires the
  configured `current_schema()` and its OID to match; the normal target is
  `public`).
- Required v23-v25 and v28 tables, v17/v23/v24/v27/v28 constraints and indexes, and the
  append-only/immutability triggers are present.
- No migration execution error was ignored; do not infer v28 from a filename
  or a successful-looking partial output.

An operator may use a read-only identity query of this form from that
role-switched migration session:

```sql
SELECT current_database() AS database_name,
       (SELECT oid::text FROM pg_database WHERE datname = current_database()) AS database_oid,
       host(inet_server_addr()) AS server_address,
       inet_server_port() AS server_port,
       session_user AS login_role,
       current_user AS effective_role,
       current_role AS current_role,
       current_schema() AS schema_name,
       (SELECT oid::text FROM pg_namespace WHERE nspname = current_schema()) AS schema_oid;
```

Do not paste connection strings, passwords, or patient data into the run log.
The harness requires the target host to be a literal private or loopback IP,
and compares it with PostgreSQL's reported server address and port.

## 4. Confirm the source manifest and calculate the final digest

After provisioning and independently verifying the new database, provide the
repository owner with evidence of the database/schema identity, network
isolation, and exclusive-writer window. This is provisioning evidence for
closing the source blocker; it is **not** the digest-bound runtime approval.
The repository owner may then change the manifest to `CONFIRMED` and clear its
blockers. Do not mark it confirmed before the operator evidence is reviewed.

From the repository root, calculate the digest after that manifest change:

```powershell
php -r 'require ''backend/vendor/autoload.php''; require ''backend/tests/Support/ClinicOperationsIntegrationTarget.php''; $m = App\Test\Support\ClinicOperationsIntegrationTarget::verifySourceManifest(getcwd()); if ($m[''status''] !== ''CONFIRMED'' || $m[''blockers''] !== []) { fwrite(STDERR, ''Manifest is not confirmed.''); exit(1); } echo $m[''digest''], PHP_EOL;'
```

This command verifies source hashes/order and calculates the digest locally; it
does not read the target file, require database credentials, connect, or write
to a database. Freeze all digest-bound manifest fields before using its output.

## 5. Review and install the harness prerequisites

Review
`backend/tests/Support/clinic-operations-integration-prerequisites.sql`
line by line before using it. It is an operator-only template; the PHP harness
never executes it.

- Use the final custom digest calculated in this section and revision `v28`;
  the illustrative v27 stamp in the prerequisite SQL is historical and must
  not be copied as the current stamp.
- Review the stamp table's singleton constraint, digest and revision values,
  and operator attribution.
- Review the trigger function scope: within the database where installed, it
  fails audit inserts only when a session sets
  `clinic_txn_test.fail_audit=on` and its application name begins with
  `clinic_txn_it_`. The harness's test connection sets these values, but the
  application-name prefix is not authentication and can be spoofed by another
  database session. Network isolation and the exclusive-writer window remain
  required.
- Confirm the trigger is enabled on the intended `audit_logs` relation and
  that the hook does not alter other targets or sessions.
- Install the stamp and fault-injection hook manually, only on the newly
  verified synthetic database. Record who applied them and when.
- Use a new `psql` session authenticated as `migration_operator` with
  `--role=schema_owner`; verify `session_user`, `current_user`, and
  `current_role` before applying the prerequisite SQL. Never apply it as the
  runtime role.

The harness refuses a missing or mismatched singleton stamp, a missing/disabled
fault trigger, and any unapproved session. It expects exactly one enabled
`trg_clinic_txn_test_fail_audit` trigger on `audit_logs`.

## 6. Grant least-privilege runtime access

Apply migrations and the prerequisite template by logging in as
`migration_operator` and using `psql --role=schema_owner`, not as the runtime
role. Verify `current_user` and `current_role` are both `schema_owner` before
applying either file. After the stamp and trigger have been reviewed and
installed, run the prepared allowlist grant script from PowerShell:

```powershell
psql -X --password --set=ON_ERROR_STOP=1 --host=$pgHost --port=$pgPort --username=migration_operator --role=schema_owner --dbname=$syntheticDatabase --set="synthetic_database=$syntheticDatabase" --file=infrastructure\phase3-postgres-operator\grant-runtime-access.psql
```

Then capture the effective grants in a separate read-only session:

```powershell
psql -X --password --set=ON_ERROR_STOP=1 --host=$pgHost --port=$pgPort --username=migration_operator --role=schema_owner --dbname=$syntheticDatabase --set="synthetic_database=$syntheticDatabase" --file=infrastructure\phase3-postgres-operator\verify-runtime-access.sql
```

Confirm the verifier returns exactly one row with `status = PASS` and zero
table, column, and sequence ACL differences. Any SQL error exits nonzero; a
`BLOCKED` status is not a pass. The verifier checks every table/view/foreign
table/partition and sequence in the selected schema, effective privileges
(including inherited and `PUBLIC` privileges), column-level ACLs, schema and
target-database privileges, role attributes, membership edges, and ownership.
It does not inspect or modify ACLs on `postgres`, `template1`, or other
databases.

Because PostgreSQL's default connection ACL may allow `PUBLIC` to connect to
system databases, do not claim that SQL grants on the synthetic database
restrict access to those other databases. Before setting the runtime password,
configure and independently verify a database-specific `pg_hba.conf` policy
on the isolated instance that allows the runtime role only to the synthetic
database and rejects it for `postgres` and `template1`. Keep this target
network-isolated; the operator package never edits system-database ACLs.

The script requires the selected synthetic database, effective role
`schema_owner`, and `public` schema. It grants the runtime role only:

- connect to this synthetic database and use the selected schema;
- `SELECT`/`INSERT` on users, patients, specialties, doctors, schedules,
  late-arrival confirmations, and audit logs; `users` and `patients` receive
  no `UPDATE`;
- `SELECT`/`INSERT`/`UPDATE` on idempotency, appointments, medical records,
  check-ins, queue counters/entries, and encounters; `INSERT` only on queue
  events;
- `SELECT` only on doctor profiles, schedule exceptions, clinic settings, and
  medical-record addenda and the singleton schema stamp.
- `USAGE` only on serial sequences attached to explicitly allowlisted insert
  tables; no sequence `SELECT` or `UPDATE`.

It also grants Chat table privileges, including `DELETE` on `chat_knowledge`.
Other listed tables receive no `DELETE`; no `TRUNCATE`, schema create, table
ownership, or broad sequence access is intended. The runtime role has no role membership and is not the
database/schema owner. The source `ClinicOperationsService` and integration
test determine this allowlist; do not expand it to make a failed test pass.
- read only the database/session metadata required by the runtime identity and
  session checks. The current grant script also grants stamp `SELECT`,
  although the preflight reads it as migration operator.
  Schema-stamp and audit-trigger verification run as migration operator before
  each test creates its runtime connections. Do not grant broad `pg_read_all_stats` access
  just to bypass a failed session check.

Do not grant superuser, `CREATEDB`, `CREATEROLE`, broad cluster administration,
or access to unrelated databases to `migration_operator` or the runtime role.
The runtime role must be `NOINHERIT` and have no membership in
`migration_operator` or `schema_owner`; verify that it cannot connect to
`clinic_booking`. If the runtime role cannot prove the identity or
exclusive-session conditions, preflight is BLOCKED; do not work around the
check by weakening the harness or granting broad privileges without security
review.

## 7. External target and operator approval

Store the target JSON outside the repository and keep credentials in an
approved external secret mechanism. Copy
`infrastructure/phase3-postgres-operator/target.template.json` to an
operator-controlled directory outside the repository, such as a protected
directory under `%ProgramData%`. Replace every `REPLACE_...` value using
verified identity and the final digest; set `approval.status` to `APPROVED`
and both isolation flags to JSON `true` only after the operator has signed off.
The template's pending status and placeholders intentionally fail config
preflight. Set these environment variables only in the dedicated test
process/session:

- `CLINIC_TXN_TEST_TARGET_FILE`: absolute path to the external target JSON.
- `CLINIC_TXN_TEST_DB_USERNAME`: runtime role; must match target `username`.
- `CLINIC_TXN_TEST_DB_PASSWORD`: runtime password.
- `CLINIC_TXN_TEST_PREFLIGHT_PASSWORD`: migration-operator password for the
  mandatory in-process read-only preflight, injected by an approved secret
  manager into the dedicated test process only.
- `CLINIC_TXN_TEST_ENABLE`: set to `1` only for the explicitly approved
  integration run.

For example, the operator may copy the template without putting it in the
repository:

```powershell
$operatorConfig = Join-Path $env:ProgramData 'MCS\Phase3\synthetic-target.json'
Copy-Item infrastructure\phase3-postgres-operator\target.template.json $operatorConfig
$env:CLINIC_TXN_TEST_TARGET_FILE = $operatorConfig
```

Create the parent directory using the operator's approved access-control
process. Do not print the target JSON or secret environment values in logs.
Supply `CLINIC_TXN_TEST_DB_PASSWORD` directly from the approved secret manager
to the dedicated PHP process; do not place it in the JSON, a command line,
PowerShell history, or repository.

The external JSON must contain:

- `approval`: `status: "APPROVED"`, `approved_by`, `environment_id`,
  `approved_at`, future `expires_at`, `network_isolated: true`,
  `exclusive_writer_window: true`, and the final
  `schema_manifest_sha256`;
- `target`: `database_name`, `database_oid`, literal private/loopback
  `host_ip`, `port`, `username`, `schema_name`, `schema_oid`,
  `schema_revision: "v28"`, the same `schema_manifest_sha256`, and an
  `application_name_prefix` matching
  `clinic_txn_it_[a-z0-9_]{2,12}:`.

Use the digest produced by the final `CONFIRMED` source manifest. The target
file must be outside the repository. Never put passwords in that JSON or in
command-line arguments. The operator, not the test author or harness, supplies
the current runtime approval for the exact target and digest. Both approval
and target digests must match the source manifest;
`CLINIC_TXN_TEST_DB_USERNAME` must match the target's `username`.
The approval digest and target identity values are JSON strings (including
`database_oid`, `port`, and `schema_oid`); the isolation and writer-window
flags must be JSON booleans set to `true`.

The selected database name must match the harness `mcs_txn_test_...` pattern;
do not use `mcs_phase3_test_...` from the separate Compose environment. The
`username` must be `clinic_txn_runtime`, matching the prepared grant script,
and its password must be supplied externally. The target's
`schema_manifest_sha256` and approval's
`schema_manifest_sha256` must be identical to the final locally computed
manifest digest.

## 8. Preflight gates

The checks are separate:

1. **CONFIG PREFLIGHT** validates the source manifest, external target JSON,
   digest, and current operator approval without opening a database connection.
2. **DATABASE PREFLIGHT** opens one bounded connection as `migration_operator`,
   verifies a read-only transaction, and uses `SET LOCAL ROLE schema_owner`
   only within that transaction. It runs read-only identity/catalog/session
   `SELECT` queries and rolls back. It does not acquire the integration
   advisory lock or write database data.
3. **INTEGRATION TEST** runs only after both preflights pass and the operator
   explicitly authorizes the current exclusive-writer window. It performs
   synthetic fixture and workflow writes.

### CONFIG PREFLIGHT (does not connect)

Run from the repository root after the source manifest is `CONFIRMED` with no
blockers and external target/approval variables are provisioned:

```powershell
$env:CLINIC_TXN_TEST_TARGET_FILE = '<absolute-path-outside-repository>\target.json'
$env:CLINIC_TXN_TEST_DB_USERNAME = '<synthetic-runtime-role>'
# Inject CLINIC_TXN_TEST_DB_PASSWORD from the approved secret manager.
php -r "require 'backend/vendor/autoload.php'; require 'backend/tests/Support/ClinicOperationsIntegrationTarget.php'; App\Test\Support\ClinicOperationsIntegrationTarget::fromEnvironment(getcwd()); echo 'CONFIG_PREFLIGHT_PASS', PHP_EOL;"
```

This calls the target loader and checks source hashes/order, manifest status,
operator baseline decision, external config path, current approval, target
shape, manifest digest, and credential presence/user match. It **does not**
connect to PostgreSQL, verify database identity, or verify the stamp/hook.
The command uses the Composer autoloader at `backend/vendor/autoload.php` and
the target class at `backend/tests/Support/ClinicOperationsIntegrationTarget.php`;
run it from the repository root exactly as shown. It only reads local source,
the external JSON, and environment variables.

### DATABASE PREFLIGHT (opens one read-only connection)

From the `backend` directory in an interactive POSIX-compatible terminal with
working `stty`, run the dedicated CLI; native Windows PowerShell is not
sufficient for its echo control. This does not invoke PHPUnit or the suite:

```powershell
php bin/clinic-operations-postgres-preflight.php
```

The command revalidates CONFIG PREFLIGHT inputs without requiring the runtime
username or password. It prompts interactively for the `migration_operator`
password with terminal echo disabled, then connects to the exact external
target with a five-second connection timeout and a preflight-only application
name. Inside a read-only transaction it verifies `transaction_read_only = on`,
executes `SET LOCAL ROLE schema_owner`, and runs only `SELECT` statements to
verify database name/OID, server IP/port, `session_user = migration_operator`,
`current_user = schema_owner`, schema name/OID, exactly one matching singleton
stamp with revision `v28` and the approved manifest digest,
the exact enabled audit fault-injection trigger definition and function body
against the approved prerequisite contract, and that no other sessions are
connected to the database during the preflight. It begins
`BEGIN TRANSACTION READ ONLY`, requires PostgreSQL to report
`SHOW transaction_read_only = on`, then executes `SET LOCAL ROLE schema_owner`
before metadata queries. All SELECT checks run inside that transaction, which
is always rolled back. The role change is transaction-local and is reset by
`ROLLBACK`; it does not change persistent role membership or session-level
configuration. The preflight does not acquire an advisory lock, execute test
fixtures, or retry a connection or query. Insufficient metadata permissions,
ambiguous/missing metadata, target mismatch, read-only verification failure,
rollback failure, or connection timeout prints `DATABASE_PREFLIGHT_BLOCKED`
and exits nonzero. A successful result prints `DATABASE_PREFLIGHT_PASS`.

The CLI loads only Composer autoloading and the explicit test-support classes;
it does not load CakePHP application bootstrap or `.env`. Credentials remain
in the approved external process environment and are never printed. This
preflight verifies read access only; it does not prove that the runtime role
has sufficient write grants for the subsequent integration suite.

**PASS conditions before enabling the suite:**

1. CONFIG PREFLIGHT prints `CONFIG_PREFLIGHT_PASS`.
2. DATABASE PREFLIGHT prints `DATABASE_PREFLIGHT_PASS`.
3. The operator independently verified this is the new synthetic database and
   approved its v28 schema, exact OIDs, manifest digest, network isolation,
   and exclusive-writer window.
4. The external approval remains unexpired and binds the same target and
   digest; the runtime role has only reviewed least-privilege grants.
5. The stamp and fault-injection hook were reviewed and manually installed on
   this synthetic target only.
6. The manifest is `CONFIRMED` with an empty blocker list.

Any missing, expired, mismatched, ambiguous, or unverifiable item is **BLOCKED**.
The harness must not be bypassed. A successful source/config preflight is not a
database integration PASS.

## 9. Run integration only after approval

Only after both preflights pass, the approval is still current, and the
operator authorizes the exclusive-writer window, run the focused integration
suite from `backend`. Inject both runtime and preflight passwords through the
approved secret mechanism; do not put either in the command. The suite itself
runs the full read-only preflight before each test opens runtime connections.
The dedicated configuration stops on failure or error; direct PHPUnit
configurations do not guarantee this and must not be used.

```powershell
$env:CLINIC_TXN_TEST_ENABLE = '1'
php vendor/bin/phpunit --configuration phpunit.phase3-transactions.xml
```

The target opens connections and performs fixture writes. It checks database
name/OID, server address/port, user, schema name/OID, unapproved sessions,
and advisory lock before tests proceed. The separate preflight checks the
stamp and complete fault-trigger contract. If any check
fails, stop and preserve the error for operator review. Do not automatically
retry an uncertain transaction result.

The suite creates synthetic rows and does not automatically clean them up.
After a failure, timeout, malformed worker result or uncertain transaction,
stop the suite and do not infer server rollback from client termination. The
operator must verify no server-side work remains, independently re-identify
the target and inspect synthetic fixtures and audit/idempotency state before
explicitly approving any next action. Do not
drop the database or delete rows as automated recovery. Any disposal or manual
cleanup of the synthetic target requires a separate explicit operator decision
and independent confirmation of the exact target identity.

On contamination the transaction suite reports generated fixture suffixes.
For each suffix, inspect only matching synthetic `txn-actor-<suffix>`,
`txn-patient-<suffix>` and `txn-doctor-<suffix>` identifiers, the
`txn-<suffix>` specialty and their related doctors, schedules, appointments,
check-ins, queue entries/events, encounters, medical records, audit and
idempotency rows. A failed insert may leave only some of these rows. Treat the
suffix as a search aid, not proof of ownership; independently verify every
relationship before approving any cleanup.

The contamination flag blocks reuse only within the current PHP process. It
does not survive process termination and is not an operator-controlled,
target-bound persistent quarantine. Do not restart the suite on the same
target after uncertainty; the absence of a flag in a new process is not
clearance. Persistent quarantine and PostgreSQL validation remain blockers.

## Operator checklist

- [ ] Confirm the target is a brand-new isolated synthetic PostgreSQL database,
      not `clinic_booking`, `mcs-verify`, any `mcs_phase3_pgdata` volume, or
      copied from real data. Do not run the separate
      `infrastructure/phase3-synthetic/docker-compose.yml` stack.
- [ ] Create `schema_owner` as NOLOGIN and non-superuser, `migration_operator`
      as NOINHERIT login with only the membership needed to `SET ROLE
      schema_owner`, and an independent least-privilege runtime login with no
      membership in either provisioning role.
- [ ] Confirm the new database name follows `mcs_txn_test_...`; reject role or
      database name collisions instead of reusing them.
- [ ] Verify `current_user` and `current_role` are both `schema_owner`, then
      apply `production_setup.sql` by logging in as `migration_operator` with
      `psql --role=schema_owner`; do not run `setup.sql` or `seed.sql`.
- [ ] Verify database identity, schema identity, all 31 files/order, v28
      objects, empty baseline actor/patient/appointment counts, and successful
      migration completion. The existing read-only baseline verifier checks
      only its listed objects and v25 column; it does not prove v28 objects.
      Additional independently reviewed catalog evidence is required.
- [ ] Submit provisioning evidence; have the repository owner confirm the
      manifest and clear blockers only after review.
- [ ] Calculate the final digest, then review and manually install the schema
      stamp and audit fault-injection hook on that target only.
- [ ] Apply `grant-runtime-access.psql` as `migration_operator` after
      `SET ROLE schema_owner` only after a separate approval; compare its
      actual privileges, including `chat_knowledge` DELETE, with the reviewed
      role contract. Do not grant membership, ownership, truncate,
      schema-create, or broad sequence privileges.
- [ ] Confirm runtime permissions, database-specific `pg_hba.conf` restrictions
      to the synthetic database, network isolation, zero unexpected database
      sessions, and an exclusive-writer window. Network isolation and writer
      exclusivity require operator evidence; SQL cannot establish them alone.
- [ ] Use the final digest in the external target and approval JSON; obtain
      current runtime approval and verify the file is outside the repository.
- [ ] Run CONFIG PREFLIGHT; require `CONFIG_PREFLIGHT_PASS`.
- [ ] Run DATABASE PREFLIGHT from `backend`; require
      `DATABASE_PREFLIGHT_PASS`.
- [ ] Enable and run the integration suite only after every gate is PASS.
- [ ] On any failure or uncertain outcome, stop; preserve data and request
      operator reconciliation. Do not auto-retry, drop, or clean up.
