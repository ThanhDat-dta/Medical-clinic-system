# Phase 1 — Doctor Schedule & Appointment Verification

**Date:** 2026-11-02  
**Overall status:** **PASS WITH ACCEPTED LIMITATION** — Appointment/schedule behavior and the delivery-uncertainty controls passed isolated verification. Standard SMTP still cannot guarantee exactly-once delivery; ambiguous outcomes are quarantined for manual reconciliation, and an explicitly authorized retry can still duplicate a message.

## 1. Isolation and data safety

- Browser E2E used the current frontend at `http://127.0.0.1:25174` and a dedicated API container at `http://127.0.0.1:28082`, connected only to the synthetic database `phase1_verification_20261102`.
- The isolated Mailpit container exposed UI `28026` and SMTP `21026`; the backend's SMTP host was `mailpit`. Synthetic email addresses used `example.com`.
- API health returned 200 and browser CORS preflight returned 204. The initial `ERR_CONNECTION_REFUSED` was caused by using the wrong published API port (`28081`); the old P0 API on `28080` also used stale source and failed login. The current-source API on `28082` was reachable from the browser. No CORS source change was needed.
- No request was sent to `clinic_booking` or production. No migration, reset, seed, or volume operation was run against those databases. The old stack's queue worker was not started.
- Only a bounded `queue_worker --max-runs=1` command was run in the dedicated test API container, with the synthetic database and Mailpit.

## 2. Browser E2E and API results

The browser used the real UI and live API; no mock API was used.

| Flow | Result | Evidence |
|---|---|---|
| Admin creates and edits doctor schedule | **PASS** | `POST /api/admin/schedules` returned 201; `PATCH /api/admin/schedules/105` returned 200. Database row 105 persisted the edited `07:20–12:00` Sunday schedule. |
| Doctor requests leave and blocked time | **PASS** | Two real form submissions returned 201; exception rows 4 and 5 persisted as `leave` and `blocked`. |
| Admin approves/rejects requests | **PASS** | Approve and reject endpoints returned 200. Row 4 is `approved`, row 5 `rejected`, both reviewed by admin ID 1. The approved interval hid the 08:00 slot; the rejected interval did not hide 10:00. |
| Patient views availability and books | **PASS** | Patient saw availability from the API, submitted booking (201; appointment 7), and saw the resulting appointment in the patient list. The booking form blocked progression when symptoms were missing. |
| Patient views, reschedules, and cancels | **PASS** | Appointment list returned 200; reschedule returned 200 and cancellation returned 200. The UI reflected the updated/cancelled state. Appointment 7 ended `cancelled` at the rescheduled 09:20 time. |
| Role access and validation | **PASS** | Patient navigation to `/admin/schedules` redirected away from the admin UI. Existing API role/ownership tests returned the expected 401/403 for unauthorized and foreign-owner access. An overlapping schedule batch returned 409 and showed a conflict error. |
| Waitlist data loaded in booking flow | **PASS after fix** | The browser initially reproduced `GET /api/waitlist` 500. After qualifying the sort column, the same live request returned 200. |

### Persistence and transaction checks

- Schedule 105 and its create/update audit events persisted; the update audit entry records the prior `07:00` and final `07:20` start times.
- Schedule exception rows 4 and 5 persisted with their final decisions and reviewer.
- Appointment 7 persisted the reschedule and cancellation. Audit entries 31 and 32 record old/new times and cancellation status.
- The test database had zero active appointments and zero exceptions before this browser run because earlier synthetic appointment tests had cancelled their appointments and the earlier synthetic exception had been explicitly deleted. After this run it has seven appointments, zero active appointments, and two retained exceptions. No test data was deleted to make the final counts appear clean.
- A deliberately conflicting multi-day schedule request returned 409. Database verification showed no partial Sunday insert and the pre-existing Monday schedule remained unchanged.

## 3. Notification queue verification

### Initial queued jobs

The 14 jobs present before browser E2E were classified from their stored type, state, and payload:

| Job type | Count |
|---|---:|
| `appointment_booking_notifications` | 5 |
| `email_appointment_confirmation` | 4 |
| `email_appointment_cancellation` | 5 |
| **Total** | **14** |

All referenced synthetic appointments. No job was deleted or edited to clean the queue.

### Isolated worker execution

- The original 14 jobs and three jobs produced by browser E2E were processed in bounded one-shot runs. Regression tests later produced three more jobs. The valid jobs completed, and Mailpit contained 13 messages before the explicit SMTP retry test.
- Job 18 was a deliberately malformed synthetic confirmation payload with `max_attempts=2`. It was requeued after attempt 1 and reached `failed` at attempt 2. It remains in the test database with its error recorded.
- Job 22 was a valid synthetic email job. With only this worker invocation's SMTP host overridden to `127.0.0.1:1025`, the local connection was refused and the job was requeued at attempt 1. After backoff, the normal Mailpit configuration delivered it successfully. It ended `completed` at attempt 1 of 2. Mailpit then contained 14 messages.
- Final queue state: 21 `completed`, 1 intentionally malformed job `failed`, 0 `queued`, 0 `running`. No email was sent to an external SMTP provider.

### Issues observed before notification reliability remediation

The following defects were reproduced in the initial acceptance run and were subsequently addressed in section 7:

1. **Stale confirmation can be delivered after cancellation/reschedule.** The confirmation job contains an appointment snapshot. In the isolated run, appointment 7's confirmation snapshot was queued while it was confirmed at 09:20; the appointment was cancelled before the worker ran. The worker nevertheless sent that confirmation along with the later cancellation email. `QueueService` does not re-check current appointment status/time before sending.
2. **Email confirmation/cancellation enqueue is not deduplicated.** The booking-notification jobs have stable dedupe keys, but the tested confirmation/cancellation email jobs had null `dedupe_key`. A duplicate enqueue can therefore produce duplicate email delivery. Exactly-once email delivery was not demonstrated.
3. **Worker timeout and recovery are not implemented/verified.** `defaultTimeoutSeconds` is configured in `backend/config/app.php` but has no consumer in backend source. The worker marks claimed jobs `running`; no code was found to reclaim a job left in that state after process termination. No destructive process-kill test was attempted.

The initial run confirmed these were application defects, not environment blocks. The remediation and fresh isolated verification are recorded in section 7.

## 4. Regression results

| Check | Result | Evidence |
|---|---|---|
| PHPUnit | **PASS** | Final full suite with isolated API and notification test environment: 20 tests, 249 assertions, 0 skipped. |
| PHP syntax lint | **PASS** | 131 application-owned PHP files parsed successfully with PHP 8.3. |
| Frontend ESLint | **PASS** | `npm run lint`. |
| Frontend build | **PASS** | `npm run build` (TypeScript and Vite production build). |
| API integration and permissions | **PASS** | 3 live API tests are included in the 20-test suite; JWT, role/ownership boundaries, schedule exceptions, booking/idempotency, reschedule, cancellation, and foreign-owner access. |
| Notification integration | **PASS** | 3 integration tests are included in the final suite; SMTP acceptance/rejection, dedupe, retry, lease recovery, reconciliation, attempt history, and max attempts. |
| Browser E2E | **PASS (prior run)** | Real React frontend and live API: patient booked, viewed, rescheduled, and cancelled an appointment; UI states and role redirection were verified. Browser E2E was not repeated for this backend-only delivery-state change. |
| Concurrent booking | **PASS** | Two simultaneous requests from separate synthetic patient accounts for one slot returned one 201 and one slot-contention 409; database retained one confirmed appointment in that slot. |
| Transaction rollback | **PASS** | Conflicting schedule batch returned 409 with no partial row. |
| `git diff --check` | **PASS** | Exit code 0; Git reported line-ending normalization warnings only. |

### PHPUnit skip analysis

The previously reported four skips were conditional integration-test setup gates, not missing dependencies:

| Test(s) | Previous skip reason | Phase 1 relevance | Current result |
|---|---|---|---|
| `Phase1ApiIntegrationTest::testRoleAuthorizationForScheduleManagement` | `PHASE1_API_BASE_URL` was unset. | Admin/patient role boundaries for schedule management. | **PASS**, live isolated API. |
| `Phase1ApiIntegrationTest::testDoctorExceptionApprovalFiltersAvailabilityAndEnforcesOwnership` | `PHASE1_API_BASE_URL` was unset. | Doctor ownership, approval, and availability filtering. | **PASS**, live isolated API. |
| `Phase1ApiIntegrationTest::testBookingIdempotencyOwnershipRescheduleAndCancellation` | `PHASE1_API_BASE_URL` was unset. | Appointment creation, ownership, reschedule, cancellation. | **PASS**, live isolated API. |
| `QueueReliabilityIntegrationTest::testOutboxDedupeFreshnessLeaseRecoveryAndRetryAgainstMailpit` | `PHASE1_NOTIFICATION_INTEGRATION` was not `1`. | Notification delivery and queue reliability. | **PASS**, isolated PostgreSQL and Mailpit. |

The added crash-window and SMTP-rejection tests use the same notification integration gate. With both required variables set to isolated test services, the final complete suite ran 20 tests / 249 assertions with no skips. No test guard was weakened.

## 5. Defect found and source change in this verification pass

- `backend/src/Service/WaitlistService.php`: qualified the `created_at` sort as `AppointmentWaitlist.created_at`. Before the change the joined query failed with an ambiguous-column SQL error and the browser received 500; after the change the same live request returned 200.
- Notification reliability remediation and verification are recorded in section 7.

Earlier Phase 1 implementation changes remain as recorded in the preceding report: authentication timestamp binding, queue timestamp binding, schedule exception timestamp binding, schedule closing-boundary handling, schedule conflict handling, appointment audit timestamps, related API/UI work, migration/setup files, and PHPUnit coverage.

## 6. Acceptance decision and remaining work

**Phase 1 verification: PASS WITH ACCEPTED LIMITATION. Do not start Phase 2.**

Schedule/appointment browser flows passed in the prior real-browser run; final live API/PHPUnit regression and notification delivery-state tests passed on isolated services. Unknown SMTP outcomes are not automatically retried and are auditable/reconcilable. Exactly-once delivery is not claimed. No production or legacy database was changed.

Not tested in this remediation: external SMTP vendor behavior and a repeat of the browser UI flow. Earlier browser evidence remains documented in section 2.

### Files changed in the previous browser acceptance pass

- `backend/src/Service/WaitlistService.php`

## 7. Notification delivery-state remediation

### Architecture and schema

- `queued_jobs` remains the outbox. Migration v21 does not add a competing queue or notification API; it adds `retry_wait`, `delivery_unknown`, and `reconciled_sent`, `active_attempt_id`, the `queued_job_attempts` history table, and indexes for history and unknown-delivery review.
- Each attempt records event/dedupe key, attempt number, worker ID, SMTP response, RFC `Message-ID`, optional provider message ID, timestamps, result reason, and reconciliation reviewer/reason. History rows are protected by a foreign key with `ON DELETE RESTRICT`.
- SMTP provides no provider message ID in this implementation. The deterministic RFC `Message-ID` is saved separately; `provider_message_id` remains null and is not treated as an idempotency receipt.
- SMTP attempt evidence is written through a separate database connection from the appointment/outbox transaction. In the crash injection, the acceptance response remained durable even after the worker's appointment transaction was terminated.
- Existing v20 appointment versioning, unique dedupe index, stale-event checks, `FOR UPDATE SKIP LOCKED`, and fencing tokens remain in place. Retries reuse the original job row/key; manual reconciliation also retains the original event.

### State transitions and operator policy

| Transition | Policy |
|---|---|
| `queued` / `retry_wait` → `running` | Worker claims under row lock, increments attempts, sets lease/fencing token, and writes an attempt-history row. |
| `running` → `completed` | Successful delivery/job completion. Non-email completion and its attempt outcome are committed together. |
| `running` → `retry_wait` → `running` | Explicit SMTP rejection before acceptance or a known retryable failure, with bounded exponential backoff and `max_attempts`. |
| `running` → `failed` | Retry limit reached; error and terminal attempt outcome remain recorded. |
| `running` → `superseded` | Appointment changed before delivery; event history is retained. |
| `running` → `delivery_unknown` | Email result is ambiguous or its lease expires. The job is not claimable and is never automatically resent. An accepted SMTP response is preserved as `accepted`; otherwise the attempt is recorded as `unknown`. |
| `delivery_unknown` → `reconciled_sent` | Operator records that delivery occurred, with mandatory reason and reviewer. |
| `delivery_unknown` → `retry_wait` | Requires an explicit operator reason/reviewer and `--authorize-duplicate-risk`; a recorded SMTP acceptance cannot be retried. This path can still duplicate a message when acceptance was not durably observed. |

Manual inspection is available with `php bin/cake.php queue_reconcile --job-id=<id>`. A sent decision requires `--decision=sent --reason=... --reviewed-by=...`; a retry additionally requires `--authorize-duplicate-risk`. No automatic policy retries `delivery_unknown`.

### Isolated test results

The final full suite ran against `phase1_delivery_v21_acceptance_20261102`, the live API used its dedicated synthetic `phase1_notification_api_regression` database, and email was delivered only to isolated Mailpit. A separate populated v20/v21 test database was used for upgrade/history-preservation checks. No worker from the old stack ran; no `clinic_booking` or production database was migrated or modified; no volume was removed.

| Scenario | Result |
|---|---|
| Booking confirmation; cancel/reschedule before worker; duplicate confirmation/cancellation enqueue | **PASS** — Mailpit counted actual messages; stale events remained `superseded`; each event retained one unique dedupe row. |
| Two simultaneous workers | **PASS** — one worker claimed the job and Mailpit received one message. |
| SMTP unavailable / explicit 550 rejection before DATA acceptance | **PASS** — history captured the rejection, job entered `retry_wait`, and the original event delivered once after SMTP recovered. |
| Worker dies after SMTP `250` but before database completion | **PASS** — first acceptance and response stayed in attempt history; lease recovery moved the job to `delivery_unknown`; no automatic second send occurred. Retry was rejected because acceptance was recorded; manual `sent` reconciliation produced `reconciled_sent`. |
| Lease expires before SMTP acceptance can be established | **PASS** — job was quarantined as `delivery_unknown`; the test authorized a retry with a recorded duplicate-risk reason, reused the same dedupe key, and received one actual Mailpit message. |
| SMTP retry and `max_attempts` | **PASS** — a refused connection retried after service recovery; a malformed synthetic email failed at attempt 2/2. |
| Attempt-history terminal states | **PASS** — non-email success/failure recorded as `completed`/`failed`; final database had 0 attempts stuck at `started` or `sending`. |
| Dedupe integrity and final isolated database state | **PASS** — 0 duplicate non-null dedupe keys; 10 completed, 2 synthetic failed, 1 reconciled-sent, 2 superseded; no `queued`, `running`, or `delivery_unknown` job remained. |
| Actual Mailpit receipt count | **PASS** — Mailpit total was 45 synthetic messages across five successful isolated test executions; the final full-suite run added 9. No external SMTP destination was used. |
| Final PHPUnit | **PASS** — 20 tests, 249 assertions, 0 skipped; includes API authorization/booking regression and all 3 notification integration tests. |

### Migration v21

- **PASS, fresh:** `database/setup.sql` completed through v21 on a newly created isolated PostgreSQL database; the attempt table, all audit columns, and queue status constraint were verified.
- **PASS, simulated v20 upgrade:** v21 preserved all 16 synthetic appointments and all 27 queued-job identities/payloads/dedupe keys. One legacy `queued` job with prior attempts moved into explicit `retry_wait` state.
- **PASS, populated history upgrade/idempotency:** reapplying the updated v21 migration to an isolated database with 18 existing attempt-history rows preserved all 18 rows and installed the expanded terminal-outcome constraint.
- An initial final-run attempt exposed that the attempt-history constraint did not yet admit the new non-email `completed`/`failed` outcomes. The v21 migration now replaces that constraint idempotently; the fresh full suite then passed **20 tests / 249 assertions**.
- **SAFETY PASS:** migrations were run only on newly created or explicitly isolated synthetic databases. The legacy `clinic_booking` database and its volume were not accessed.

### SMTP guarantee and accepted limitation

Exactly-once email delivery is **not claimed**. SMTP and PostgreSQL do not share a transaction, and plain SMTP does not honor the local `Message-ID` as an idempotency key. The tested design prevents automatic resend of ambiguous or acceptance-recorded jobs and preserves evidence for review. A crash in the narrow interval after SMTP acceptance but before the audit response commits remains `delivery_unknown`; an operator-authorized retry in that case can still produce a duplicate. A provider with idempotency keys and delivery receipts is required to remove that residual risk.

### Final classification

| Area | Classification | Evidence / limitation |
|---|---|---|
| Schedule/appointment browser flow and API permissions | **PASS** | Earlier real-browser run plus current live API/PHPUnit regression. Browser UI was not rerun for this backend-only delivery-state change. |
| Delivery unknown, no automatic retry, durable attempt history, and manual reconciliation | **PASS** | Fault-injected SMTP acceptance/crash; recovery, inspection CLI, sent reconciliation, and controlled retry all exercised. |
| Migration v21 fresh, upgrade, and populated-history preservation | **PASS** | Fresh setup and isolated upgrade runs; no appointment/job/attempt history loss. |
| SMTP exactly-once and provider-issued receipt | **ACCEPTED LIMITATION** | Not supported by standard SMTP; explicit retry of an unconfirmed outcome can duplicate a message. |
| External SMTP vendor behavior | **NOT TESTED** | Only synthetic SMTP protocol servers and isolated Mailpit were used. |
| Production/legacy database safety | **PASS** | No connection or migration to `clinic_booking` or production; old worker was not started. |

No phase transition was performed.

### Files changed for this remediation

- `backend/config/app.php`
- `backend/src/Integration/Email/ObservedSmtpTransport.php`
- `backend/src/Integration/Email/SmtpEmailProvider.php`
- `backend/src/Service/QueueService.php`
- `backend/src/Command/QueueReconcileCommand.php`
- `backend/tests/TestCase/Integration/QueueReliabilityIntegrationTest.php`
- `database/migrations/schema_v21_notification_delivery_reconciliation.sql`
- `database/migrations/production_setup.sql`
- `database/setup.sql`
- `docs/phase-1-doctor-schedule-appointment-report.md`
