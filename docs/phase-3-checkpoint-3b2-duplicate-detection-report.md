# Phase 3 — Checkpoint 3B.2 Verification Report

**Date:** 2026-11-05  
**Scope:** Receptionist duplicate detection, identity review, concurrency protection and idempotent warning snapshots.  
**Status:** **PASS for the executed backend/API scope; awaiting user acceptance.** Do not begin Checkpoint 3B.3 before acceptance.

## Summary

Implemented Receptionist `POST /admin/patients/search`, while preserving the Admin legacy `GET /admin/patients` contract. Both paths use the shared patient search service with role-specific authorization and response handling. Receptionist create now requires a valid, actor-bound review token, complete candidate acknowledgements and identity attestation; the candidate set is rechecked under transaction-scoped PostgreSQL advisory locks before insertion.

An approved additive migration (v25) adds nullable `result_snapshot JSONB` to `clinic_operation_idempotency`. New patient creates persist the original `possible_duplicates` warning snapshot in the idempotency transaction. Replays return the same patient and snapshot without a second create audit; same-key/different-payload requests conflict. Historical rows with a null snapshot retain the approved legacy empty-warning behavior.

Create responses now include `warning_snapshot_available`: `true` for a stored snapshot (including an empty snapshot) and `false` for historical rows with no snapshot. Historical replay does not recompute duplicate warnings.

## Verification environment and safety

- Disposable Docker API container: PHP 8.3.35; disposable PostgreSQL 16.15 database `clinic_test`, backed by tmpfs.
- Applied `database/setup.sql`, including migration v25, and verified `result_snapshot` is nullable JSONB.
- Tests called the API from inside the isolated API container because host port publishing was unavailable.
- Used only synthetic data. Did not access `clinic_booking`, production, or any real patient data.
- Did not start a queue worker or remove/create Docker volumes. No frontend or database outside this disposable test stack was used.

## Results

| Status | Check | Actual result |
|---|---|---|
| PASS | `PatientDuplicateDetectionIntegrationTest.php` | 5 tests, 85 assertions; all passed. |
| PASS | `ReceptionPatientManagementIntegrationTest.php` + `Phase2PatientIntegrationTest.php` | Included in the combined final run; all passed. |
| PASS | Combined 3B.1, 3B.2 and Phase 2 patient API/regression suites | 14 tests, 329 assertions; no skips in the final run. |
| PASS | 3B.2 behaviors | POST search is read-only; Admin GET remains available; role boundaries, validation, exact optional `patient_code`, Unicode/name-DOB matching and literal wildcard behavior passed. |
| PASS | Review/create safeguards | Invalid, expired, wrong-actor and tampered review tokens; incomplete candidate acknowledgement; stale candidate set; excessive candidate set; representative attestation; and idempotency payload mismatch were exercised. |
| PASS | Concurrency and replay | Two Receptionists concurrently creating the same reviewed identity produced one `201` and one `409`; concurrent same-key retries returned one created resource and one replay without duplicate creation. |
| PASS | Snapshot/compatibility | New warning snapshots persist and replay; 3B.1 Admin replay and Phase 2 patient regressions passed. |
| PASS | Authentication/authorization | Missing token returned `401`; wrong-role access returned `403` in the focused integration coverage. |
| NOT TESTED | Existing-v24-data upgrade retention / rollback | The migration was applied via fresh synthetic setup. No pre-v25 database upgrade-retention or rollback exercise was run. |
| NOT TESTED | Full backend PHPUnit suite, frontend lint/build, browser E2E | Only the focused 3B.2, 3B.1 and Phase 2 patient suites were run. Frontend UI work belongs to later 3B checkpoints. |
| NOT TESTED | Production-scale / multi-instance contention and operational log pipeline | Concurrency was verified against the disposable single PostgreSQL instance; production deployment behavior was not tested. |

The test container initially had root-owned application log files, preventing the API from returning its normal JSON authentication error during an unauthenticated request. Ownership was corrected only inside the disposable container, then the focused tests passed. No repository logging rule was disabled or bypassed.

## Behavior verified

- `POST /admin/patients/search` accepts the supported criteria, rejects invalid/unsupported input and does not mutate patient rows.
- Receptionist cannot use the Admin GET directory route; Admin cannot use the Receptionist POST search route.
- `patient_code` is optional and exact when supplied; generic search wildcards are treated literally.
- Review tokens expire after 10 minutes and bind the actor, normalized criteria, complete candidate IDs and candidate fingerprints. Candidate sets above 100 are rejected rather than truncated.
- Create rechecks candidate IDs and fingerprints after acquiring sorted transaction advisory locks. A changed candidate set produces a conflict and no partial patient/idempotency insert.
- Search/audit metadata assertions confirmed tested request values such as names, phone, email and DOB were not written to the patient-directory audit metadata.
- JSONB object key order is not stable. Replay tests compare warning objects semantically while preserving the order of the warning list.

## Files changed for 3B.2

- `backend/config/routes.php`
- `backend/src/Controller/Api/Admin/PatientsController.php`
- `backend/src/Service/ClinicOperationsService.php`
- `backend/src/Service/PatientSearchService.php` (new)
- `backend/src/Service/PatientIdentityReviewTokenService.php` (new)
- `backend/tests/TestCase/Integration/PatientDuplicateDetectionIntegrationTest.php` (new)
- `backend/tests/TestCase/Integration/ReceptionPatientManagementIntegrationTest.php`
- `backend/tests/TestCase/Integration/Phase2PatientIntegrationTest.php`
- `database/migrations/schema_v25_patient_idempotency_snapshot.sql` (new)
- `database/setup.sql`
- `database/migrations/production_setup.sql`
- `docs/phase-3-checkpoint-3b-patient-management-technical-design.md`
- `docs/implementation-roadmap.md`
- `docs/phase-3-checkpoint-3b2-duplicate-detection-report.md` (this report)

No Receptionist frontend screens were implemented. Checkpoint 3B.3 remains unstarted. Database changes were limited to the approved additive migration v25 on the disposable verification database; no production or `clinic_booking` database was changed.
