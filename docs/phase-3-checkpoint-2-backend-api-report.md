# Phase 3 — Checkpoint 2: Backend API Verification

## Overall result

**PARTIAL — Backend API implementation and exercised acceptance criteria passed.** The final PHPUnit suite had no failures, but three notification reliability tests were skipped because the isolated Mailpit notification environment was not started. Reception Frontend, Doctor Workspace, and Queue Display remain out of scope and were not tested.

No migration file was changed. The API was exercised against a new, isolated PostgreSQL 16 database initialized through `database/setup.sql` (including migration v23). Synthetic records only were used. The stack was on a Docker internal network; no worker, persistent volume, `clinic_booking` database, production database, or real email provider was used.

## Result summary

| Area | Result | Evidence |
|---|---|---|
| Patient search and accountless patient creation | PASS | API integration coverage for create, code/date search, duplicate suggestions, and validation |
| Appointment check-in and appointment-free walk-in | PASS | API integration coverage; duplicate check-in race produced one `201` and one `409` |
| Clinic-wide daily queue numbers | PASS | Concurrent walk-ins received distinct numbers; sequence advanced atomically |
| Queue transitions | PASS | Call, skip, requeue with a new number, withdraw, end-of-shift no-show, and readmission exercised |
| Idempotency | PASS | Walk-in and readmission replays returned the original resources; dispatch replay returned the same Encounter; reused keys with changed requests were rejected |
| Doctor queue and Encounter lifecycle | PASS | Doctor assignment checks, concurrent acceptance, medical-record creation, completion, abandonment, and audit records exercised |
| Role and ownership checks | PASS | Patient/receptionist/doctor/admin access paths exercised, including cross-doctor and cross-patient attempts |
| Receptionist clinical-data restriction | PASS | Medical-record API denied; appointment response omitted medical records and redacted notes |
| Patient Encounter history | PASS | Own completed Encounter and published result visible; another patient's Encounter excluded; legacy appointment-only results remain supported |
| PHPUnit | PASS with skipped tests | 31 tests, 286 assertions, 0 failures, 3 skipped |
| PHP syntax lint | PASS | All 13 changed PHP source, route, and test files linted |
| `git diff --check` | PASS | No whitespace errors |
| Notification reliability integration | BLOCKED / NOT RUN | Three tests require `PHASE1_NOTIFICATION_INTEGRATION=1` and an isolated notification test DB/Mailpit; no worker or Mailpit was started |
| Frontend and browser E2E | NOT TESTED | Explicitly excluded from Checkpoint 2 |
| Docker Compose build/config and deployment worker behavior | NOT TESTED | Not part of this backend API checkpoint |

### Skipped PHPUnit tests

All three skipped tests are in `QueueReliabilityIntegrationTest`; PHPUnit reported the reason: `Set PHASE1_NOTIFICATION_INTEGRATION=1 on the isolated notification test DB to run.`

1. `testOutboxDedupeFreshnessLeaseRecoveryAndRetryAgainstMailpit`
2. `testSmtpAcceptanceBeforeDatabaseCommitRequiresManualReconciliation`
3. `testExplicitSmtpRejectionIsRetriedWithoutCreatingANewEvent`

These are Phase 1 notification tests, not Phase 3 API tests. Their behavior is not claimed as re-verified here.

## Implemented API

### Patient and reception operations

- `GET /api/admin/patients` — search/filter and paginated administrative patient list.
- `POST /api/admin/patients` — create an accountless patient with an idempotency key; returns possible duplicate suggestions without merging records.
- `GET /api/admin/patients/{id}` and `PATCH /api/admin/patients/{id}` — administrative profile access/update.
- `POST /api/admin/operations/check-ins` — check in an eligible Appointment.
- `POST /api/admin/operations/walk-ins` — create a check-in and queue entry without an Appointment.
- `POST /api/admin/operations/check-ins/{id}/readmission` — create a new intake and queue number for a returning patient.
- `GET /api/admin/operations/queue` — view and filter queue entries.
- `PATCH /api/admin/operations/queue-entries/{id}/call`
- `PATCH /api/admin/operations/queue-entries/{id}/skip`
- `PATCH /api/admin/operations/queue-entries/{id}/requeue`
- `PATCH /api/admin/operations/queue-entries/{id}/withdraw`
- `PATCH /api/admin/operations/queue-entries/{id}/no-show`

### Doctor operations

- `GET /api/doctor/queue` — queue limited to the logged-in Doctor.
- `POST /api/doctor/queue-entries/{id}/accept` — accept a called entry and create its Encounter.
- `POST /api/doctor/queue/dispatch` — accept the next eligible entry.
- `GET /api/doctor/encounters/{id}`
- `PATCH /api/doctor/encounters/{id}/complete`
- `PATCH /api/doctor/encounters/{id}/abandon`

`POST /api/doctor/queue/dispatch` now requires `Idempotency-Key`; calls without it receive `422`. Clients must preserve and reuse the same key when retrying the same dispatch.

Related existing surfaces were adapted: Appointment check-in/walk-in/queue routes, medical-record creation for an Encounter, and patient Encounter history. Patient history returns completed Encounters and retains visibility of eligible legacy completed Appointment records where no Encounter exists.

## Database and concurrency safeguards

Migration v23 was left unchanged. The fresh test database confirmed use of these existing constraints/indexes:

- `queue_daily_sequences_pkey(service_date)` and atomic `INSERT ... ON CONFLICT ... RETURNING` for clinic-wide daily numbering.
- `uq_queue_entries_daily_number(service_date, queue_number)`.
- `uq_check_ins_active_appointment(appointment_id)` for one active Appointment check-in.
- `uq_check_ins_new_patient_active(patient_id)` for one active non-legacy check-in per patient.
- `uq_clinic_operation_idempotency(actor_user_id, operation, idempotency_key)`.
- `encounters_queue_entry_id_key`, `encounters_check_in_id_key`, and `uq_encounters_doctor_in_progress(doctor_id)`.

Queue/Encounter changes use transactions and row locks. Doctor acceptance serializes on the Doctor row and queue entry, while the unique active-Encounter index remains a database-level race guard. Queue state changes append `queue_entry_events`; important operations also write audit records within their transaction.

## Defects found and corrected

1. The approved flow permits `waiting → skipped`, but the application state machine rejected it. The transition and its unit test now match the approved policy.
2. Idempotent walk-in/readmission replay only returned the Queue Entry ID; the response had a missing Check-in ID. Responses now derive Check-in ID, source, and current status from the persisted Queue Entry.
3. Doctor “dispatch next” selected a new Queue Entry before checking an existing idempotency result. Selection and acceptance are now serialized under a Doctor lock; replay resolves the original Encounter, while a changed dispatch date/key payload is rejected.
4. The patient Encounter endpoint previously omitted completed legacy Appointment records with published results. It now includes those records only when no Encounter is linked, and exposes clinical results only when published.

## Changed files

- `backend/config/routes.php`
- `backend/src/Controller/Api/Admin/ClinicOperationsController.php` (new)
- `backend/src/Controller/Api/Admin/PatientsController.php` (new)
- `backend/src/Controller/Api/Admin/AppointmentsController.php`
- `backend/src/Controller/Api/AppointmentsController.php`
- `backend/src/Controller/Api/Doctor/ClinicOperationsController.php` (new)
- `backend/src/Controller/Api/MedicalRecordsController.php`
- `backend/src/Controller/Api/PatientsController.php`
- `backend/src/Service/ClinicOperationsService.php` (new)
- `backend/src/Service/ClinicOperationsStateMachine.php` (new)
- `backend/tests/TestCase/Service/ClinicOperationsStateMachineTest.php` (new)
- `backend/tests/TestCase/Integration/Phase2PatientIntegrationTest.php` (new)
- `backend/tests/TestCase/Integration/Phase3OperationsIntegrationTest.php` (new)

No frontend files or migration files were changed.

## Remaining work and limits

- Configure the separate isolated notification integration environment (including Mailpit and its dedicated test database) to run the three skipped Phase 1 notification tests. No claims are made about those tests in this report.
- Run browser E2E and frontend integration after the later Reception/Doctor UI checkpoints are authorized.
- Phase 3 as a whole remains in progress; this report covers Backend API Checkpoint 2 only.
