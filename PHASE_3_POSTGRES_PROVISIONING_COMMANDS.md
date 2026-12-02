# Phase 3 — Fresh PostgreSQL Synthetic Provisioning

**HISTORICAL / NOT READY:** Do not execute this procedure or its commands.
The source manifest now lists 31 schema files through v28 and is marked
`CONFIRMED`; that metadata is not target approval or proof of deployed schema.
The steps below predate v26-v28, the current ACL, and unresolved identity,
binding, fencing and persistent-quarantine gates. They must be independently
reviewed and updated before any separate provisioning approval.

This is an operator procedure, not authorization to run it now. It creates a
new PostgreSQL 16 instance, Compose project, named volume, and internal network.
It publishes no port. Never point it at `clinic_booking`, `mcs-verify`,
`mcs-phase3-postgres`, `mcs_phase3_pgdata`, any existing database, or copied
data. Run in Windows PowerShell from the repository root. Stop at the first
nonzero exit code or any unexpected output; do not retry or continue.

The source manifest is still `BLOCKED`. Provision the empty schema and collect
baseline evidence first. Do not install the schema stamp/fault hook or runtime
grants until the project owner has reviewed the evidence, confirmed the
manifest, and supplied the resulting digest. Do not generate an approval as
part of this procedure.

## 1. Prepare an external bootstrap secret and unique Compose project

Use the approved secret manager to create a strong bootstrap password file
outside the repository, with access limited to the operator and Docker host.
Do not type the password into PowerShell, a command argument, shell history,
or a repository file. The Compose file mounts that external file as a Docker
secret for PostgreSQL initialization; it is never included in this repository.

Create a separate external settings file containing only these non-secret
values (use the actual absolute secret-file path):

```text
PHASE3_PROVISIONING_ADMIN=phase3_provisioning_admin
PHASE3_BOOTSTRAP_SECRET_FILE=C:\ProgramData\MCS\Phase3\pg-bootstrap-password.txt
```

In the current PowerShell session, set paths and generate a unique project
name. Do not use the project name if either derived resource already exists.

```powershell
$ErrorActionPreference = 'Stop'
$repo = 'D:\medical-clinic-system\medical-clinic-system'
$settings = 'C:\ProgramData\MCS\Phase3\phase3-compose-settings.env'
$bootstrapSecret = 'C:\ProgramData\MCS\Phase3\pg-bootstrap-password.txt'
$compose = Join-Path $repo 'infrastructure\phase3-postgres-operator\docker-compose.fresh-synthetic.yml'
$project = 'mcs-phase3-synth-' + [guid]::NewGuid().ToString('N').Substring(0, 10)
$admin = 'phase3_provisioning_admin'
$database = 'mcs_txn_test_' + [guid]::NewGuid().ToString('N').Substring(0, 12)
$evidence = 'C:\ProgramData\MCS\Phase3\evidence-' + $project
$evidenceRecord = Join-Path $evidence 'operator-record.txt'

if (-not (Test-Path $settings) -or -not (Test-Path $bootstrapSecret) -or -not (Test-Path $compose)) { throw 'Required external settings, bootstrap secret, or Compose file is missing.' }
New-Item -ItemType Directory -Path $evidence | Out-Null
$null = New-Item -ItemType File -Path $evidenceRecord
$volumeName = "${project}_pgdata"
$networkName = "${project}_phase3_internal"
function Get-Phase3DockerNames([string[]]$DockerArgs) {
    $names = & docker @DockerArgs
    if ($LASTEXITCODE -ne 0) { throw "Docker preflight failed (exit $LASTEXITCODE); stop." }
    return $names
}
if ((Get-Phase3DockerNames @('volume', 'ls', '--format', '{{.Name}}')) -contains $volumeName) { throw 'The derived volume already exists; choose a different project name.' }
if ((Get-Phase3DockerNames @('network', 'ls', '--format', '{{.Name}}')) -contains $networkName) { throw 'The derived network already exists; choose a different project name.' }
if ($database -notmatch '^mcs_txn_test_[a-z0-9_]{3,48}$' -or $database -eq 'clinic_booking') { throw 'Database name is not an allowed fresh synthetic name.' }

function Invoke-Phase3Compose([string[]]$ComposeArgs) {
    & docker compose --env-file $settings --project-name $project --file $compose @ComposeArgs
    if ($LASTEXITCODE -ne 0) { throw "Docker Compose failed (exit $LASTEXITCODE); stop and preserve the target." }
}

function Invoke-Phase3Psql([string]$Db, [string]$Login, [string[]]$PsqlArgs) {
    $composeArgs = @('exec', 'db', 'psql', '-X', '-W', '--host=127.0.0.1', '--port=5432', "--username=$Login", "--dbname=$Db") + $PsqlArgs
    Invoke-Phase3Compose $composeArgs
    if ($LASTEXITCODE -ne 0) { throw "psql failed (exit $LASTEXITCODE); stop and preserve the target." }
}

function Open-Phase3Psql([string]$Db, [string]$Login = $admin) {
    $composeArgs = @('exec', 'db', 'psql', '-X', '-W', '--host=127.0.0.1', '--port=5432', "--username=$Login", "--dbname=$Db")
    Invoke-Phase3Compose $composeArgs
    if ($LASTEXITCODE -ne 0) { throw "Interactive psql failed (exit $LASTEXITCODE); stop." }
}
```

`docker-compose.fresh-synthetic.yml` uses only `postgres:16`, an internal
network, one fresh project-scoped volume, and no `ports` mapping. It mounts
only `database\migrations` and this operator package into the container,
read-only. `-W` prompts for passwords interactively. Never add a password to
the commands.

The source-to-container paths used by `psql --file` are:

| Host source (relative to the Compose file) | Container path |
|---|---|
| `..\..\database\migrations\` | `/phase3/migrations/` |
| `.\` (operator package only) | `/phase3/operator/` |
| Reviewed external prerequisite SQL, copied after approval | `/tmp/clinic-operations-prerequisites.sql` |

`production_setup.sql` uses `\ir` for sibling migration files. Since the entry
file is `/phase3/migrations/production_setup.sql`, `psql` resolves each `\ir`
under `/phase3/migrations/`; all 28 sibling SQL files are present in that
read-only mount. No repository root or `.env` is mounted. The unique bootstrap
password file is exposed only as the Compose secret at
`/run/secrets/pg_bootstrap_password`.

## 2. Create and verify the isolated PostgreSQL 16 instance

```powershell
Invoke-Phase3Compose @('config', '--quiet')
Invoke-Phase3Compose @('up', '--detach', 'db')
Invoke-Phase3Compose @('ps', '--all')
```

Continue only when service `db` is healthy. Then confirm the connected server
identity and bootstrap role capabilities; save this output outside the
repository:

```powershell
Invoke-Phase3Psql 'postgres' $admin @('--tuples-only', '--no-align', '--command', "SELECT current_database(), current_user, current_setting('server_version_num'), host(inet_server_addr()), inet_server_port(), system_identifier, rolsuper, rolcreaterole, rolcreatedb FROM pg_control_system() CROSS JOIN pg_roles WHERE rolname = current_user;")
```

Require database `postgres`, the expected provisioning admin, version number
in the PostgreSQL 16 range (`160000` through `169999`), address `127.0.0.1`,
port `5432`, and `rolsuper`, `rolcreaterole`, `rolcreatedb` all true. The
bootstrap admin is superuser only on this new disposable isolated
instance so the script can inspect the PostgreSQL system identifier. Record
the reported `system_identifier`; do not infer or substitute it.

## 3. Preflight and create the database/roles

Run the identity-and-capability preflight in the provisioning script before
any role/database creation:

```powershell
$systemIdentifier = '<copy the verified system_identifier>'
Invoke-Phase3Psql 'postgres' $admin @(
    "--set=approved_host_ip=127.0.0.1",
    '--set=approved_port=5432',
    "--set=approved_system_identifier=$systemIdentifier",
    "--set=synthetic_database=$database",
    "--set=provisioning_admin=$admin",
    '--file=/phase3/operator/provision-new-target.psql'
)
if ($LASTEXITCODE -ne 0) { throw 'Provisioning failed; stop. Do not rerun or continue.' }
```

This creates `schema_owner` (`NOLOGIN`), `migration_operator` (separate
`NOINHERIT` login), and `clinic_txn_runtime` (independent `NOINHERIT` login),
then the new database owned by `schema_owner`. The bootstrap admin's temporary
membership in `schema_owner` is revoked by the script. It does not modify
other databases. Set the migration login password in an interactive `psql` session. Enter
`\password migration_operator`, wait for both prompts, then enter `\q`:

```powershell
Open-Phase3Psql 'postgres' $admin
```

Do not set the runtime password yet. Credentials must remain in the approved
secret manager; do not print them, put them in environment variables, or save
them in the evidence directory.

## 4. Apply the no-seed baseline and capture pre-confirmation evidence

Verify the role transition before applying schema:

```powershell
Invoke-Phase3Psql $database 'migration_operator' @('--role=schema_owner', '--command=SELECT session_user, current_user, current_role;')
if ($LASTEXITCODE -ne 0) { throw 'Role verification failed; stop.' }
```

Require `migration_operator` / `schema_owner` / `schema_owner`. Apply exactly
the 28 schema files in manifest order through the selected no-seed baseline;
do not apply `database/setup.sql` or `database/seeds/seed.sql`.

The order executed by `production_setup.sql` is:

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

```powershell
Invoke-Phase3Psql $database 'migration_operator' @('--role=schema_owner', '--set=ON_ERROR_STOP=1', '--file=/phase3/migrations/production_setup.sql')
if ($LASTEXITCODE -ne 0) { throw 'Baseline failed; stop and preserve the database. Do not rerun.' }
Invoke-Phase3Psql $database 'migration_operator' @('--role=schema_owner', '--set=ON_ERROR_STOP=1', '--file=/phase3/operator/verify-baseline.sql')
if ($LASTEXITCODE -ne 0) { throw 'Baseline verification failed; stop.' }
```

Require all expected relations and the v25 `result_snapshot` column, zero
baseline users/patients/appointments, the approved database identity, and
zero unexpected sessions. Save verifier output and migration exit status in
the external evidence directory. Include the project/volume/network names,
PostgreSQL version and system identifier, observed database/schema OIDs,
baseline verification output, and operator evidence for network isolation
and the exclusive-writer window. Do not include passwords or patient data.

**Stop here.** Send the evidence to the project owner for review. The manifest
must remain `BLOCKED` until that review and source confirmation are complete.
Do not create a digest, stamp, approval, or runtime target before confirmation.

## 5. After manifest confirmation: stamp, fault hook, grants, and final evidence

Only after the project owner confirms the manifest, calculate the digest:

```powershell
php -r 'require ''backend/vendor/autoload.php''; require ''backend/tests/Support/ClinicOperationsIntegrationTarget.php''; $m = App\Test\Support\ClinicOperationsIntegrationTarget::verifySourceManifest(getcwd()); if ($m[''status''] !== ''CONFIRMED'' || $m[''blockers''] !== []) { fwrite(STDERR, ''Manifest is not confirmed.''); exit(1); } echo $m[''digest''], PHP_EOL;'
if ($LASTEXITCODE -ne 0) { throw 'Manifest verification failed; stop.' }
```

Do not run this command while the manifest is `BLOCKED`. Copy
`backend\tests\Support\clinic-operations-integration-prerequisites.sql` to a
reviewed temporary SQL file outside the repository. Replace the digest with
the confirmed value, set the attribution fields, and uncomment exactly the
singleton stamp insert. Review the copied file; do not modify the source
template. Then apply it as `schema_owner`:

```powershell
$prerequisiteSql = 'C:\ProgramData\MCS\Phase3\clinic-operations-prerequisites.sql'
& docker compose --env-file $settings --project-name $project --file $compose cp $prerequisiteSql 'db:/tmp/clinic-operations-prerequisites.sql'
if ($LASTEXITCODE -ne 0) { throw 'Copying reviewed prerequisite SQL failed; stop.' }
Invoke-Phase3Psql $database 'migration_operator' @('--role=schema_owner', '--set=ON_ERROR_STOP=1', '--file=/tmp/clinic-operations-prerequisites.sql')
if ($LASTEXITCODE -ne 0) { throw 'Prerequisite install failed; stop and preserve the database.' }
```

Set the runtime password in an interactive `psql` session only after operator
review of the synthetic-only `pg_hba.conf` policy and network isolation.
Enter `\password clinic_txn_runtime`, wait for both prompts, then enter `\q`:

```powershell
Open-Phase3Psql 'postgres' $admin
```

Apply runtime grants and run the complete ACL verifier:

```powershell
Invoke-Phase3Psql $database 'migration_operator' @('--role=schema_owner', '--set=ON_ERROR_STOP=1', "--set=synthetic_database=$database", '--file=/phase3/operator/grant-runtime-access.psql')
if ($LASTEXITCODE -ne 0) { throw 'Runtime grants failed; stop.' }
Invoke-Phase3Psql $database 'migration_operator' @('--role=schema_owner', '--set=ON_ERROR_STOP=1', "--set=synthetic_database=$database", '--file=/phase3/operator/verify-runtime-access.sql')
if ($LASTEXITCODE -ne 0) { throw 'Runtime ACL verification failed; stop.' }
```

After grants, rerun the baseline verifier and then the runtime ACL verifier.
Require the baseline identity/v25/count checks to match and runtime verifier
`status = PASS` with all ACL difference counts zero:

```powershell
Invoke-Phase3Psql $database 'migration_operator' @('--role=schema_owner', '--set=ON_ERROR_STOP=1', '--file=/phase3/operator/verify-baseline.sql')
if ($LASTEXITCODE -ne 0) { throw 'Final baseline verification failed; stop.' }
Invoke-Phase3Psql $database 'migration_operator' @('--role=schema_owner', '--set=ON_ERROR_STOP=1', "--set=synthetic_database=$database", '--file=/phase3/operator/verify-runtime-access.sql')
if ($LASTEXITCODE -ne 0) { throw 'Runtime ACL verification failed; stop.' }
```

Capture final identity, schema OID, revision, and digest as read-only evidence:

```powershell
Invoke-Phase3Psql $database 'migration_operator' @('--role=schema_owner', '--set=ON_ERROR_STOP=1', '--command=SELECT current_database(), d.oid AS database_oid, host(inet_server_addr()), inet_server_port(), current_schema(), n.oid AS schema_oid, s.schema_revision, s.manifest_sha256 FROM pg_database d CROSS JOIN pg_namespace n CROSS JOIN clinic_txn_test_schema_manifest s WHERE d.datname = current_database() AND n.nspname = current_schema() AND s.singleton;')
if ($LASTEXITCODE -ne 0) { throw 'Final evidence query failed; stop.' }
```

Store command output, the operator-record file, manifest confirmation, and
network-isolation/exclusive-writer evidence under `$evidence`, outside the
repository. Do not use a PowerShell transcript for password-entry sessions.
Record the Compose project/resource names, instance identity, successful
schema and ACL verifier outcomes, database/schema OIDs, v25 revision, final
manifest digest (only after confirmation), and evidence references. Do not
record passwords or patient data. Edit the record using the approved operator
process, then provide the evidence directory contents to the project owner.
Provisioning
does not authorize PostgreSQL integration;
integration remains blocked until source/config preflights and a separate
current operator approval pass.
