# Phase 3 — Checkpoint 2 Supplementary Review

## Scope and method

**Review only.** No source, migration, or database changes were made, and no test suite, worker, or service was started for this review. Findings below come from the current source, integration-test definitions, and the Checkpoint 2 verification report.

The repository does not contain `phase-3-business-policy-and-technical-decisions.md` or another document enumerating all 18 approved decisions. This review evaluates the four decisions and requirements explicitly described in the review request, and uses `docs/business-workflow-design.md`, `docs/security-and-booking.md`, the Phase 3 audit, and the implementation as available evidence. The absence of the decision record limits verification of exact policy wording.

## Decision 04 — Late Arrival

**Classification: PARTIALLY IMPLEMENTED**

### Findings

- The new check-in service permits an Appointment in `confirmed` or `late` status, requires its scheduled date to be today, and resolves its doctor schedule. It does not calculate whether the arrival is 15 or 20 minutes late, return a late-arrival warning, offer an explicit receptionist disposition, or require/audit a late-arrival exception reason. See `ClinicOperationsService::checkInAppointment()` in `backend/src/Service/ClinicOperationsService.php` and `POST /api/admin/operations/check-ins` in `backend/src/Controller/Api/Admin/ClinicOperationsController.php`.
- A separate legacy service defines `LATE_GRACE_MINUTES = 10` and changes `confirmed` appointments to `late` after that interval. It calls this mutation from both `queueForDoctor()` and `dispatchNext()`, so those operations have a side effect. See `ClinicQueueService::queueForDoctor()`, `dispatchNext()`, and `markMissedAppointmentsLate()` in `backend/src/Service/ClinicQueueService.php`.
- No call site for `ClinicQueueService` was found in the current API controllers/routes; current doctor and admin queue handlers use `ClinicOperationsService`. Therefore, the legacy ten-minute behavior is present in source but is not evidenced as the current Phase 3 API behavior. The separately defined service is nevertheless a conflicting/stale policy source.
- No matching 15-minute or 20-minute late threshold, late-arrival warning contract, receptionist disposition API, or late-exception test was found. The “20 minutes” match in the Phase 3 integration test is a synthetic appointment-slot duration, not a late threshold.
- `Phase3OperationsIntegrationTest` tests check-in eligibility and queue operations, but does not test late thresholds, warnings, flexibility choices, or exception-reason auditing.

### Impact and recommendation

Current Phase 3 check-in does not implement the requested 15/20-minute decision. The old 10-minute mutation may produce inconsistent status if its service is reconnected or reused. Approve one source of truth for the thresholds and grace behavior; then expose an explicit late-arrival warning/disposition flow, persist an exception reason and actor in the audit trail, remove or delegate the legacy threshold, and test just-before/at/after each threshold through the backend API.

## Decision 18 — Doctor Room Assignment

**Classification: PARTIALLY IMPLEMENTED**

### Findings

- Doctor schedules contain a `room`; `ClinicOperationsService::resolveSchedule()` selects an active, approved schedule for the doctor and service date/time, optionally constrained by schedule ID, and rejects missing rooms or blocked schedules.
- Appointment check-in resolves using the appointment's `doctor_schedule_id` and scheduled time. Walk-in resolves using the current time and optional supplied schedule ID. In both paths, the created Queue Entry stores the resolved `doctor_schedule_id` and a `room_snapshot`. Appointment check-in also writes the selected schedule ID and room to the Appointment row.
- `Phase3OperationsIntegrationTest::testReceptionPatientWalkInQueueTransitionsAndAuthorization()` asserts that the walk-in queue entry has a non-empty `room_snapshot`. This proves a room is assigned for the test fixture, but does not prove selection among multiple eligible schedules, Appointment room assignment, or future-room-change behavior.
- `Admin/SchedulesController::edit()` allows changing the room on an existing schedule. Its future Appointment guard checks whether time changes still cover the Appointment; it does not block or separately reconcile a room-only change. The Appointment remains linked by schedule ID, while check-in resolves the current room and writes a new room snapshot. Thus the booking itself is not deleted or rescheduled by a room-only edit, but its eventual check-in room is not guaranteed to remain the room that was present when it was confirmed.
- No test changes a schedule room after creating a confirmed future Appointment and then checks the Appointment, check-in, and Queue Entry room values.

### Impact and recommendation

Room assignment exists at check-in and queue-entry creation, but the approved meaning of “preserve confirmed Appointment” across a future room change is not demonstrated. Specify whether the original room must be immutable or whether a room change intentionally updates the booking's eventual room. Add a regression test that edits a schedule's room after confirming an Appointment and verifies that the Appointment stays valid and that the agreed room value flows consistently to check-in and Queue Entry.

## Decision 17 — No-show

**Classification: PARTIALLY IMPLEMENTED**

### Findings

- `PATCH /api/admin/operations/queue-entries/{id}/no-show` calls `ClinicOperationsService::confirmNoShow()`. `Admin/ClinicOperationsController::beforeFilter()` restricts this controller to `admin` and `receptionist`; a Patient or Doctor cannot use this endpoint.
- The service locks the Queue Entry and requires its status to be `skipped`, requires an Appointment-backed Check-in, and calls `assertShiftEnded()`. That method loads the assigned schedule's `end_time`, constructs the end of the service-date shift in `Asia/Ho_Chi_Minh`, and rejects the action while the shift has not ended. An early request therefore cannot succeed through this API.
- On success, the queue transition records actor and event time; the Check-in is closed with `closed_by`, `closed_at`, and a reason; and an audit event is written. A reason is required.
- `Phase3OperationsIntegrationTest::testAppointmentCheckInRaceAndEndOfShiftNoShow()` exercises the early rejection and successful confirmation after moving the test schedule's end time into the past. This is backend/API evidence.
- The method does not perform an explicit patient-wide check for a later active Check-in or Encounter before marking this Queue Entry no-show. Supported readmission from the same Check-in changes the old skipped Queue Entry to withdrawn, which normally prevents no-show on that same entry, and the current-state check prevents no-show after that same Queue Entry is accepted. However, the test does not cover readmission or another active patient intake racing with no-show, and the service does not assert that the Check-in close update affected one active row.

### Impact and recommendation

The end-of-shift guard, allowed roles, reason, actor, and timestamp are implemented and tested. The return/active-intake exclusion is only indirect through the queue state machine and is not explicitly verified. Add a transaction-level patient/Check-in guard (and verify affected-row count) if policy requires no-show to be impossible once a patient has returned or has another active Encounter; test readmission/no-show races and ensure audit attribution remains complete.

## Decision 12 — Admin Clinical Access

**Classification: PARTIALLY IMPLEMENTED**

### Findings

- `docs/security-and-booking.md` states that Admin access to Medical Records is denied by default.
- `MedicalRecordsController::view()` allows only `patient` and `doctor`. For every other role, including Admin, it records a denied `view_medical_record` access event before returning `403`. Successful patient/doctor reads and failed ownership/assignment reads are also logged through `AppController::logSensitiveAccess()`.
- There is no separate clinical-access entitlement or Admin override checked by this endpoint. The available `SettingsController::permissions()` only returns role descriptions and account counts; it does not store or grant per-user clinical permissions. Consequently, an Admin with an additional approved professional role/entitlement cannot be granted read access through a separate permission mechanism in the reviewed implementation.
- Phase 3 integration tests assert that a Receptionist receives `403` for a MedicalRecord and that Receptionist appointment responses do not include records. They do not test Admin denied access, an Admin with a clinical grant, a grant-check path, or Admin clinical-access audit behavior.

### Impact and recommendation

Default-deny behavior is implemented in the MedicalRecord API, but the requested separate professional permission and positive authorized-Admin path are not implemented. Audit logging exists for denied access through the record endpoint, but there is no successful Admin read path to audit. If an Admin clinical exception is intended, define a dedicated persisted permission/entitlement and narrow authorization check; audit both allowed and denied reads; test Admin without the grant, with the grant, and attempts outside the granted scope. Otherwise, explicitly retain Admin-deny-only policy and remove the expectation of a grant path from the decision.

## Notification regression tests

**Classification: NOT TESTED / BLOCKED on the required isolated test environment.**

The three tests remain gated in `backend/tests/TestCase/Integration/QueueReliabilityIntegrationTest.php` by `PHASE1_NOTIFICATION_INTEGRATION=1`. Their setup also bootstraps the application and therefore requires the test runner's configured default PostgreSQL connection to point to a dedicated synthetic notification test database. `mailpitCount()` requires the test runner to reach `http://mcs-phase1-notification-mailpit:8025/api/v1/messages`; the test code starts bounded worker subprocesses for its scenarios and overrides SMTP hosts for rejection/acceptance simulations.

Required conditions to run safely:

1. Enable `PHASE1_NOTIFICATION_INTEGRATION=1` only in the isolated notification test runner.
2. Configure the application's database connection to a disposable, isolated test database containing the expected Phase 1 fixtures/schema; never use `clinic_booking`.
3. Provide the test-only Mailpit service at the hostname/port expected by the tests and verify the runner can reach its API.
4. Ensure the test worker subprocesses use the test SMTP endpoints only; do not point SMTP settings to a real provider and do not start a legacy/deployment worker.

No notification test or worker was started during this review. Outcomes remain unverified.

## Compatibility review — Appointment and MedicalRecord APIs

**Classification: PARTIALLY IMPLEMENTED; core paths remain present, but not every legacy operation is runtime-verified.**

- Existing patient Appointment routes remain registered in `backend/config/routes.php`, including create/list/view/reschedule/cancel and the legacy check-in and complete actions. The legacy `AppointmentsController::checkIn()` delegates to `ClinicOperationsService::checkInAppointment()` and retains an idempotency fallback for callers without a key. The Phase 1 integration test covers booking, replay, ownership denial, rescheduling, cancellation, and subsequent read. The Phase 3 integration test covers receptionist Appointment read/redaction, new check-in API behavior, and Encounter completion; it does not call the old Appointment check-in/complete routes directly.
- The existing patient MedicalRecord read routes and `/api/doctor/medical-records` create/publish routes remain registered. `MedicalRecordsController::add()` accepts either an `appointment_id` or `encounter_id`, but rejects requests supplying both. The Phase 3 integration test exercises creation using `encounter_id`, publication, and patient visibility. It does not exercise the legacy `appointment_id` create path or the Admin access matrix.
- The Controller code preserves the compatibility interfaces, and the Checkpoint 2 report records Phase 1/2 regression coverage. However, this review found no direct test evidence for the old Appointment check-in/complete actions or Appointment-bound MedicalRecord creation after the Encounter changes. Do not treat those specific compatibility cases as newly verified.

### Recommendation

Add targeted compatibility tests for legacy Appointment check-in/complete and doctor MedicalRecord creation using `appointment_id`, verifying their expected transitions, authorization, idempotency, and patient publication behavior. Keep the existing route adapters until those tests pass against the isolated API stack.

## Summary

| Area | Classification | Key gap |
|---|---|---|
| Decision 04 — Late Arrival | PARTIALLY IMPLEMENTED | Requested 15/20-minute policy, warning/disposition, and reason audit absent; legacy code has a 10-minute side effect |
| Decision 18 — Doctor Room Assignment | PARTIALLY IMPLEMENTED | Room is resolved and snapshotted at intake, but confirmed-booking behavior after a future room edit is undefined and untested |
| Decision 17 — No-show | PARTIALLY IMPLEMENTED | End-of-shift and role checks are tested; patient-wide return/active-Encounter exclusion is not explicit or tested |
| Decision 12 — Admin Clinical Access | PARTIALLY IMPLEMENTED | Default deny and access logging exist; separate grant path and Admin permission tests do not |
| Notification reliability regression | NOT TESTED / BLOCKED | Requires opt-in, isolated PostgreSQL test DB, and test-only Mailpit endpoint |
| Appointment/MedicalRecord compatibility | PARTIALLY IMPLEMENTED | Routes/adapters remain; some legacy request paths lack direct runtime evidence |

No code changes are proposed as part of this review. The highest-priority follow-up is to resolve the late-arrival and Admin clinical-access policies explicitly, then add focused tests for the room-change and no-show return scenarios before declaring these decisions complete.
