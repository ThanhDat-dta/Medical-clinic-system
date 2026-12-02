# Phase 3 — Checkpoint 2 Stabilization & Final Verification

## Overall result

**CHECKPOINT 2 — PASS.**

The JWT rejection was traced to small wall-clock skew: Firebase JWT raised `BeforeValidException` because an issued `iat` was ahead of the decoder's validation time. A five-second decoder leeway now tolerates that skew while a regression test confirms expired tokens remain rejected. Five consecutive Phase 3 API runs and a full-suite run with Phase 3 HTTP tests enabled passed.

All 10 tests skipped by the combined full-suite invocation were run separately against their required isolated stacks: seven Phase 1/2 API regressions and three notification reliability tests. An interim notification rerun failed while Phase 3 runs were active; a later clean, sequential run on a fresh isolated database passed all three. This transient failure is recorded below rather than omitted.

No authentication or authorization checks were disabled or weakened. No production or `clinic_booking` database was used, no frontend or Checkpoint 3 work was started, no legacy worker was started, and no Docker volume was deleted.

## Verification results

| Area | Result | Evidence |
|---|---|---|
| Phase 3 integration repeatability | **PASS** | Five consecutive fresh-database runs after the JWT fix passed; each completed 9 tests / 198 assertions with exit code 0. Durations: 3:43.401, 4:01.668, 3:36.240, 3:35.478, and 3:35.686. |
| Full backend PHPUnit | **PASS, with isolated-stack skips** | `php vendor/bin/phpunit --display-skipped` with `PHASE3_API_BASE_URL` set: 38 tests, 254 assertions, 10 skipped, exit code 0. The 10 gated tests were executed in their respective isolated stacks below. |
| Phase 1 API regressions | **PASS** | 3 tests / 55 assertions on an isolated seeded API. |
| Phase 2 API regressions | **PASS** | 4 tests / 83 assertions on an isolated synthetic API. |
| Late-arrival HTTP boundaries | **PASS** | `testLateArrivalHttpBoundariesUseGuardedTestClock`: 1 test / 25 assertions; covers 14:59, 15:00, 15:01, 19:59, 20:00, and 20:01. No sleep or real-time waiting. |
| Notification reliability tests | **PASS, final sequential run** | All three named tests passed on a fresh isolated PostgreSQL database and private-network Mailpit: 3 tests / 162 assertions. SMTP was test-only; worker subprocesses were test-owned. An earlier run during concurrent Phase 3 verification failed and is disclosed below. |
| Migration v24 consistency | **PASS** | Isolated fresh setup, v23 upgrade, rerun, data-retention marker, constraints/indexes, and idempotency validation passed. Fresh and upgraded schema dumps had no drift. The 26 migration entries in `setup.sql` and `production_setup.sql` match in order. Final SHA-256: `9800D85F76DEEB53B4D532D3CA53F6C47082D28F873E0549C7F3E04816BAADA1` (unchanged). |
| JWT unit tests | **PASS** | 3 tests / 5 assertions, including future-`iat` skew tolerance and rejection of expired tokens. |
| PHP syntax lint | **PASS** | All seven changed backend PHP files passed `php -l` under PHP 8.3. |
| `git diff --check` | **PASS** | No whitespace errors; Git emitted only line-ending conversion warnings. |
| Frontend build/lint | **N/A** | No frontend files were changed. |

### JWT 401 investigation

- **Failing method:** `testDoctorQueueOwnershipConcurrentAcceptAndEncounterCompletion`; an Admin clinical-record request expected `200` and received `401` at `backend/tests/TestCase/Integration/Phase3OperationsIntegrationTest.php:1128`.
- **Sanitized diagnostic:** `JwtService::decode()` raised `Firebase\JWT\BeforeValidException`. Diagnostics recorded only the exception class and request correlation ID, never a JWT, secret, refresh token, exception message, or patient data.
- The service issues `iat` and `exp` in HS256 tokens and does not issue `nbf`; the failing decode occurred before refresh-session, role, or clinical-grant authorization checks. `JWT::$timestamp` was `null`.
- Synthetic notification-attempt timestamps demonstrated non-monotonic wall-clock ordering during the affected environment. This supports a clock rollback/skew: token `iat` was marginally in the future at decode. The exact host-level source of that clock movement was not identified.
- `JwtService` now applies five seconds of Firebase decode leeway and restores the previous global leeway in `finally`. The new unit test verifies that future-`iat` skew is accepted but expiration beyond the same tolerance is still rejected.
- After the change, there were no unexplained `401`s in the five consecutive Phase 3 runs or the full-suite run with Phase 3 HTTP tests enabled.
- **Classification:** environment clock skew surfaced as JWT validation sensitivity; validation-layer cause confirmed, underlying clock-adjustment source not isolated.

### Ten tests skipped by the combined full-suite invocation

The combined suite intentionally did not share one database/API configuration across isolated Phase 1, Phase 2, Phase 3, and notification stacks. Each gated test was run separately with its required test-only environment:

| Test | Combined-suite skip reason | Separate result |
|---|---|---|
| `testRoleAuthorizationForScheduleManagement` | `PHASE1_API_BASE_URL` not set in the Phase 3 runner. | PASS; Phase 1 suite, 55 assertions total |
| `testDoctorExceptionApprovalFiltersAvailabilityAndEnforcesOwnership` | Same Phase 1 API gate. | PASS; Phase 1 suite, 55 assertions total |
| `testBookingIdempotencyOwnershipRescheduleAndCancellation` | Same Phase 1 API gate. | PASS; Phase 1 suite, 55 assertions total |
| `testPatientCanMaintainOnlyUnverifiedSelfReportedHistoryAndAllergies` | `PHASE2_API_BASE_URL` not set in the Phase 3 runner. | PASS; Phase 2 suite, 83 assertions total |
| `testPatientDirectoryIsPagedAndLimitedToAdministrativeFields` | Same Phase 2 API gate. | PASS; Phase 2 suite, 83 assertions total |
| `testDoctorPatientAccessRequiresAnActiveScopedAppointment` | Same Phase 2 API gate. | PASS; Phase 2 suite, 83 assertions total |
| `testPatientEncountersExposeOnlyTheirCompletedVisitsAndPublishedResults` | Same Phase 2 API gate. | PASS; Phase 2 suite, 83 assertions total |
| `testOutboxDedupeFreshnessLeaseRecoveryAndRetryAgainstMailpit` | `PHASE1_NOTIFICATION_INTEGRATION=1` not set in the Phase 3 runner. | PASS in final isolated run; part of 162 assertions |
| `testSmtpAcceptanceBeforeDatabaseCommitRequiresManualReconciliation` | Same notification integration gate. | PASS in final isolated run; part of 162 assertions |
| `testExplicitSmtpRejectionIsRetriedWithoutCreatingANewEvent` | Same notification integration gate. | PASS in final isolated run; part of 162 assertions |

One interim notification run during the Phase 3 repeat loop failed all three tests (3 tests / 60 assertions), including an unavailable-job claim and unexpected queued statuses. After the Phase 3 loop ended, the notification database was recreated from the isolated v24 fixture and the three tests passed sequentially (3 tests / 162 assertions). The transient run's exact trigger was not independently established; do not interpret it as a pass.

## Migration v24 evidence

- Fresh setup and the v23-to-v24 upgrade used isolated databases and synthetic data.
- Existing seed counts and a pre-existing idempotency row were preserved; the new `late_arrival_reschedule` operation was accepted.
- The v24 migration reran successfully, and its operation constraint rejected an unapproved operation.
- Fresh and upgraded schema dumps matched after normalizing the nondeterministic `pg_dump` `\restrict` token.
- `database/setup.sql` and `database/migrations/production_setup.sql` list the same 26 migrations in the same order.
- The migration file checksum remains unchanged. No migration ran against production or `clinic_booking`.

## Files changed for this stabilization

- `backend/src/Service/Auth/JwtService.php` — five-second JWT clock-skew tolerance and test-only, non-sensitive diagnostic logging.
- `backend/src/Controller/AppController.php` — passes request correlation ID into JWT decode diagnostics.
- `backend/tests/TestCase/Service/Auth/JwtServiceTest.php` — verifies skew tolerance without weakening expiration validation.
- `backend/src/Service/QueueService.php` — orders delivery history by monotonic attempt number and ID rather than wall-clock timestamps.
- `backend/src/Controller/Api/Admin/ClinicOperationsController.php` — guarded, test-only HTTP clock; invalid test time returns `422`.
- `backend/src/Service/ClinicOperationsService.php` — optional assessment time input while preserving the real clock by default.
- `backend/tests/TestCase/Integration/Phase3OperationsIntegrationTest.php` — deterministic late-arrival boundaries and Phase 3 API regression coverage.
- `docs/phase-3-checkpoint-2-supplementary-implementation-report.md` — final results, skip accounting, and remaining limitations.

## Remaining limitations

1. The exact host-level cause of the observed wall-clock rollback was not isolated. The decoder now tolerates up to five seconds of skew; larger clock errors remain outside this fix.
2. The combined full-suite invocation reports 10 environment-gated skips by design. Each was run separately on its isolated stack and passed; the individual results are listed above.
3. One interim notification run failed during concurrent verification before a clean sequential rerun passed. Its exact trigger remains unproven.
4. Frontend behavior and Checkpoint 3 are outside this verification.

**Conclusion: CHECKPOINT 2 — PASS.** This verifies the requested Checkpoint 2 scope only. No Checkpoint 3 work has started; await user approval before proceeding.
