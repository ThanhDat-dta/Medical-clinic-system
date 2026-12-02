# Phase 3 — Checkpoint 1: Database & Domain

## Status

**Checkpoint 1: PASS for database and domain scope. Phase 3 overall remains IN PROGRESS.**

No API, frontend, worker, or end-to-end behavior is claimed as complete by this checkpoint. Work stopped before Checkpoint 2.

## Scope delivered

Migration v23 separates clinic operations from appointments:

- **Appointment** remains the scheduled booking. It may now retain a doctor-schedule reference and room snapshot.
- **Check-in** records arrival independently, identifies appointment or walk-in source, tracks its own status, and preserves the actor and timestamps. Walk-ins can have no appointment.
- **Queue Entry** is a distinct, dated queue position with a clinic-wide daily sequence, schedule/room snapshot, lifecycle status, and version. Composite foreign keys keep its doctor and schedule aligned.
- **Queue Entry Events** preserve queue history as append-only records.
- **Encounter** is distinct from both appointment and queue entry and is associated with its check-in, queue entry, doctor, and patient. A partial unique index allows at most one `in_progress` encounter per doctor.
- **Medical Records** can link to an encounter without an appointment. Confirmed records are protected from overwrite/deletion; corrections use append-only addenda.
- **Medical Images** can optionally link to an encounter. A composite foreign key ensures the image and encounter belong to the same patient.
- **Clinic-operation idempotency** stores actor, operation, request hash, and resulting resource under a unique actor/operation/key constraint.
- Patient accounts are optional, patient contact fields and normalized lookup indexes are available, and appointment schedule/room data can be retained without changing existing patient identity links. New check-ins are unique per patient while active; active appointment check-ins are also unique per appointment.

The migration backfills legacy appointments in checked-in, in-progress, or completed states into check-in, queue, and (where appropriate) encounter history. Existing appointment queue numbers are not overwritten. New queue numbers are clinic-wide per service date. Legacy room snapshots and event timestamps remain null when the historical data cannot establish them; the migration does not invent those facts.

The transition rules are centralized in `ClinicOperationsStateMachine`: check-in `active → closed|voided`; queue `waiting → called|withdrawn`, `called → accepted|skipped|withdrawn`, `skipped → waiting|withdrawn|no_show`; encounter `in_progress → completed|abandoned`. Terminal/out-of-order transitions are rejected by the domain service. API integration and transactionally persisting these transitions are not part of this checkpoint.

## Schema and setup integration

Added migration `database/migrations/schema_v23_reception_operations.sql` and connected it to both `database/setup.sql` and `database/migrations/production_setup.sql`.

The migration is designed to be re-runnable. It is **forward-only**: a lossless rollback is not provided because the migration creates operational history and backfills records, and reversing that history would risk data loss. No production or `clinic_booking` database was used.

## Files changed for this checkpoint

**Added**

- `database/migrations/schema_v23_reception_operations.sql`
- `backend/src/Service/ClinicOperationsStateMachine.php`
- `backend/tests/TestCase/Service/ClinicOperationsStateMachineTest.php`
- `backend/src/Model/Table/CheckInsTable.php`
- `backend/src/Model/Table/QueueEntriesTable.php`
- `backend/src/Model/Table/QueueEntryEventsTable.php`
- `backend/src/Model/Table/EncountersTable.php`
- `backend/src/Model/Table/QueueDailySequencesTable.php`
- `backend/src/Model/Table/ClinicOperationIdempotencyTable.php`
- `backend/src/Model/Table/MedicalRecordAddendaTable.php`
- `docs/phase-3-checkpoint-1-database-domain-report.md`

**Updated**

- `database/setup.sql`
- `database/migrations/production_setup.sql`
- `backend/src/Model/Table/PatientsTable.php`
- `backend/src/Model/Table/AppointmentsTable.php`
- `backend/src/Model/Table/DoctorSchedulesTable.php`
- `backend/src/Model/Table/MedicalRecordsTable.php`
- `backend/src/Model/Table/MedicalImagesTable.php`

## Verification results

Tests ran against the isolated PostgreSQL 16 container `mcs-p3-cp1-20261104-pg`, with no network or persistent volume; no existing or production database was used. The task-owned container was removed after testing.

| Check | Result | Evidence |
|---|---|---|
| Fresh schema setup through v23 | **PASS** | Final migration source completed on `phase3_fresh_final2`. |
| Upgrade from v22 with synthetic legacy data | **PASS** | Final migration completed on `phase3_upgrade_final2`. Four appointments and two medical records were retained. Backfill produced four check-ins, four queue entries, four queue events, two encounters, and two linked medical records. |
| Migration re-run | **PASS** | Final migration re-ran successfully on both `phase3_fresh_final2` and `phase3_upgrade_final2`. |
| Walk-in data model | **PASS — SQL/schema only** | Created a synthetic accountless patient, check-in, and waiting queue entry without an appointment; allocated the next clinic-wide daily number and retained the room snapshot. This does not verify an API or UI flow. |
| Duplicate check-in and schedule ownership constraints | **PASS** | A second active check-in for the same new patient was rejected; a queue entry with a doctor/schedule mismatch was rejected. |
| Encounter/image patient integrity | **PASS** | A matching patient/encounter attachment was accepted; a patient mismatch was rejected by the database foreign key. |
| Idempotency and immutable history constraints | **PASS** | Duplicate operation key was rejected; queue event update and confirmed medical-record overwrite were rejected. |
| State-machine unit tests | **PASS** | PHPUnit: 3 tests, 23 assertions, 0 failures, 0 skipped. |
| PHP syntax lint | **PASS** | All 14 new or directly related PHP files linted under PHP 8.3.36. |
| Rollback | **NOT TESTED** | Migration is intentionally forward-only; no safe lossless rollback is supplied. |

## Not tested / remaining risks

- API authorization, patient ownership, receptionist/doctor workflows, and audit-log behavior.
- Multi-request concurrency for check-in, queue numbering, idempotency, or doctor acceptance. Database uniqueness constraints are present, but application transactions and contention behavior must be implemented and exercised in Checkpoint 2.
- Browser UI/E2E, queue display, and regression tests for Phases 1 and 2.
- Migration rollback.
- Direct database updates can bypass the PHP transition state machine; operational APIs must route state changes through the domain rules and database transactions.
- Legacy rows without reliable room or event-time data intentionally retain null snapshots/timestamps.
- Migration stops if it finds multiple active legacy encounters for one doctor. Such data must be reconciled explicitly before migration; the migration will not choose or discard a visit.

## Checkpoint conclusion

**Reusable:** existing patient, doctor, schedule, appointment, medical-record, and audit foundations; existing appointment/patient identity links; the v22 migration chain.

**Built in this checkpoint:** independent check-in, queue-entry/history, encounter, daily queue sequence, idempotency, addendum persistence, and their domain transition rules.

**Must be addressed before operational acceptance:** wire API services to these models and state transitions; implement transaction, authorization/ownership, audit, idempotent retry, and concurrency handling; then verify the real frontend/API flow with synthetic data.

**Recommended next step:** begin Checkpoint 2 only after reviewing and accepting this report. No Checkpoint 2 work has been started.
