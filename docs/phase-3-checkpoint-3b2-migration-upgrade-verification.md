# Checkpoint 3B.2 — Migration v25 Upgrade Verification

**Date:** 2026-11-05  
**Status:** **PASS** for the isolated v24-to-v25 migration, replay compatibility, rerun and focused API regressions. Rollback was not attempted because no safe down migration is provided.

## Environment and synthetic v24 baseline

- Disposable PostgreSQL 16.15 database `clinic_test`, initialized through migration v24 using `production_setup.sql` with only the v25 include omitted.
- Synthetic data before migration: 3 `create_patient` idempotency rows (2 with valid Patient resource references, 1 incomplete with NULL resource), 3 Patient rows, and 3 related audit rows.
- The complete historical key had a valid 64-character request hash matching its create payload. All fixture data was synthetic.
- The v24 database container used tmpfs for PostgreSQL data. No Docker volume was created or removed.

## Migration and preservation results

| Check | Result |
|---|---|
| Before v25 | 3 create keys; 2 resource-linked keys; 3 patients; 3 audit rows; `result_snapshot` column absent. |
| First application of v25 | PASS. Column exists as nullable `JSONB`. All 3 old idempotency rows have NULL snapshots. |
| After first migration | PASS. Historical keys, request hashes, resource types/IDs, patient codes/data and audit rows remained unchanged: 3 keys, 2 linked, 3 patients, 3 audit rows. |
| First migration rerun | PASS. `ADD COLUMN IF NOT EXISTS` emitted the expected notice; counts and legacy NULL snapshots were unchanged. |
| Rerun after new snapshot creation | PASS. Existing JSONB warning snapshot was retained; all old NULL snapshots remained NULL. Final counts were 4 create keys, 4 patients, 4 create audit rows and 3 NULL snapshots. |
| Setup registry comparison | PASS. `setup.sql` and `production_setup.sql` contain 27 migration includes each, in the same order, ending with v25. |

## Historical idempotency replay

Before v25, the synthetic row `legacy-key-verified` referred to Patient ID 1 and had a valid request hash. After migration:

- Exact actor/key/payload replay returned HTTP `200` and Patient ID `1`.
- Response reported `warning_snapshot_available: false` and `possible_duplicates: []`; the service did not recompute the historical warning list.
- Patient count remained 3, and Patient 1 retained exactly one create audit event.
- Reusing the key with a changed address returned HTTP `409`.
- After the first replay, a synthetic patient was changed to match Patient 1 by full name and DOB. Replaying the legacy key again still returned `warning_snapshot_available: false` and an empty warning list, while the duplicate candidate existed. This directly verified that replay does not recompute warnings.

The initial source inspection found that the API lacked an availability marker. After approval, the minimal source change added that marker; the legacy replay behavior above was then exercised against the upgraded database.

## New idempotency key and replay

- Creating `new-key-snapshot` returned HTTP `201`, Patient ID `4`, and `warning_snapshot_available: true`. `possible_duplicates` included the synthetic source Patient ID `3`.
- Database inspection confirmed `result_snapshot` contains that warning in JSONB.
- Exact replay returned HTTP `200`, the same Patient ID, `warning_snapshot_available: true`, and the same warning snapshot.
- Changed payload with the same key returned HTTP `409`.
- Final database state: 4 patients, 4 create audit events, and 4 create keys. Patient ID 4 had exactly one create audit event.

## Rollback

No separate v25 down migration or rollback script exists. The migration adds a column that can contain new warning snapshots; dropping it would destroy those snapshots. No destructive rollback was attempted. If rollback is required, restore a verified pre-v25 backup/snapshot, or use a separately reviewed forward migration; do not drop the column on a database containing snapshots.

## Commands and test results

- Created isolated PostgreSQL container with `--tmpfs /var/lib/postgresql/data:rw,size=1g`; applied a v24-only copy of `production_setup.sql`.
- Applied migration with `psql -v ON_ERROR_STOP=1 -f schema_v25_patient_idempotency_snapshot.sql`; verified column metadata and row counts.
- Reapplied the same SQL twice (once before and once after creating a new snapshot); both runs completed without error and preserved data.
- Compared ordered migration include lists from `database/setup.sql` and `database/migrations/production_setup.sql`; 27/27 entries matched.
- Ran focused PHPUnit suites with the disposable suite API and database: `php vendor/bin/phpunit tests/TestCase/Integration/ReceptionPatientManagementIntegrationTest.php tests/TestCase/Integration/PatientDuplicateDetectionIntegrationTest.php tests/TestCase/Integration/Phase2PatientIntegrationTest.php` — **14 tests, 329 assertions, all passed**.
- PHP 8.3 syntax lint passed for the changed controller, service and integration test files.
- `git diff --check` passed after removing trailing whitespace from this report.

## Files changed

- `backend/src/Service/ClinicOperationsService.php` — exposes whether a replay has a stored warning snapshot; does not recalculate historical warnings.
- `backend/src/Controller/Api/Admin/PatientsController.php` — returns `warning_snapshot_available`.
- `backend/tests/TestCase/Integration/ReceptionPatientManagementIntegrationTest.php` — tests legacy-null snapshot response and create/audit non-duplication.
- `backend/tests/TestCase/Integration/PatientDuplicateDetectionIntegrationTest.php` — asserts availability for newly stored and replayed snapshots.
- `docs/phase-3-checkpoint-3b2-duplicate-detection-report.md` — updated test totals.
- `docs/phase-3-checkpoint-3b2-migration-upgrade-verification.md` — this report.

## Safety and scope

Only synthetic data and named disposable containers/network were used. No access to `clinic_booking` or production occurred. No migration or schema outside approved v25 was changed; no frontend work, queue worker or Checkpoint 3B.3 work was performed. The disposable containers and network were removed after verification; no volumes were removed.
