# Phase 3 — Reception and Clinic Operations Report

**Overall Phase 3 status:** **PARTIAL**
**Scope:** Reception patient management, check-in/walk-in, clinic-wide queue, Doctor Queue/Accept, active Encounter restoration, and role boundaries.

This report combines the existing Phase 3 checkpoint documents with the Reception intake source audit and verification. It does not merge checkpoint statuses or replace their detailed test evidence.

## Checkpoint summary

| Checkpoint | Status | Evidence and limitations |
|---|---|---|
| 3B.1 — receptionist patient API | **PASS** | Existing report records 9 tests / 230 assertions for allowlisted DTOs, role/validation and Phase 2 regression. |
| 3B.2 — duplicate detection | **PASS** | Existing report records 14 tests / 329 assertions combined; focused duplicate test records 5 / 85. |
| 3B.3 — receptionist patient list/detail | **PASS WITH ACCEPTED LIMITATION** | Isolated browser/API report covers list/detail, role boundaries and privacy. UI-specific 401/403 text was not independently forced; page-size 100 not exercised. |
| 3B.4 — patient create/edit | **PARTIAL** | Existing report records 5 tests / 157 assertions and substantial browser/API coverage; safe PATCH 409 trigger was unavailable and exhaustive create validation was not tested. |
| 3B.5 — patient management integration / Admin grant | **PARTIAL** | Main PHPUnit method failed before grant assertions on walk-in HTTP 422. Supplemental live API report records 9 reads / 66 checks for grant boundaries, but proposes rather than independently establishing overall checkpoint acceptance. |
| 3C.1 — operations audit/design | **PARTIAL** | Source/design document explicitly says no runtime tests were run. |
| 3C.2A-R — provenance/reproducibility | **INCONCLUSIVE in this review** | The next checkpoint prompt reports PASS, but this review did not revalidate the prior manifest or its run artifacts. |
| 3C.2B.1 — Doctor Queue integration | **PASS (historical isolated backend verification); current rerun BLOCKED by stale approval/manifest.** | The approved synthetic PostgreSQL run ultimately passed 12 tests / 475 assertions. The earlier 12 tests / 388 assertions run failed before fixes. Browser E2E/UAT remains BLOCKED / NOT RUN; Phase 3 overall remains PARTIAL. |
| Reception queue and intake UI — current verification | **PARTIAL** | Source audit found and corrected two frontend issues: 202 recommendation handling and stale queue display after refresh error. Frontend lint/type/build checks pass. Runtime API/browser/database verification was blocked by the non-isolated environment. |

### 3C.2B.1 — historical evidence and current limits

- **Late-arrival test-clock:** `testLateArrivalHttpBoundariesUseGuardedTestClock` — 1 test / 25 assertions, PASS in the historical verification.
- **Doctor queue / clinical record:** `BeforeValidException` was identified as JWT clock skew. After a 5-second JWT leeway was added, the report records five consecutive Phase 3 API runs and a full-suite run with Phase 3 HTTP tests PASS.
- **Synthetic PostgreSQL integration:** the last approved historical run recorded 12 tests / 475 assertions, 0 skipped, 0 failures, 0 errors, exit 0. The earlier 12 tests / 388 assertions run failed on late-arrival test-clock and race tests before fixes; it remains part of the test history.
- **Current rerun: BLOCKED.** The historical approval/manifest no longer matches the API instance. The current HTTP harness also remains fail-closed pending independent API–DB binding evidence; a new approval alone does not establish readiness.
- **Browser E2E/UAT: BLOCKED / NOT RUN.** The historical backend PASS does not certify browser behavior or complete Phase 3.

## Existing Phase 3 backend contract observed in source

Routes in `backend/config/routes.php` and implementation in `backend/src/Controller/Api/Admin/ClinicOperationsController.php` support:

- `GET /api/admin/operations/queue`
- `POST /api/admin/operations/check-ins`
- `POST /api/admin/operations/walk-ins`
- `POST /api/admin/operations/check-ins/{id}/readmission`
- `PATCH /api/admin/operations/queue-entries/{id}/call`
- `PATCH .../skip`, `.../requeue`, `.../withdraw`, and `.../no-show`

The controller permits Admin and Receptionist roles. The queue service returns identifiers, clinic-wide queue number, Doctor ID, room snapshot, appointment/walk-in source, patient name/code, status, and encounter summary. Reasoned mutations accept an idempotency key and validate business transitions in the service. Source review confirms readmission creates a new walk-in check-in and queue entry; it does not prove which migrations are applied to a running database.

## Reception UI implementation

Changed:

- `frontend/src/pages/reception/Dashboard.tsx`: keeps the existing queue display/actions and mounts the new intake panel. Doctor names use the existing public directory with an ID fallback.
- `frontend/src/pages/reception/ReceptionIntakePanel.tsx`: adds appointment check-in and walk-in registration with search, patient selection, doctor/specialty selection, validation, loading/error/success states, queue refresh, and explicit handling of the HTTP 202 late-arrival recommendation.
- `frontend/src/pages/reception/PatientCreateDialog.tsx`: reused without changing its duplicate-review and identity-confirmation workflow; successful creation selects the resulting patient for a separately confirmed walk-in.
- `frontend/src/services/api.ts`: existing stable-key POST helper is reused; no API helper changes were required for this implementation.

Behavior safeguards:

- Check-in uses `POST /api/admin/operations/check-ins`, body `{ appointment_id }`; the optional backend fields are `late_arrival_disposition` and `late_arrival_reason`. The UI only lists today's `confirmed` or `late` appointments without a pending cancellation. The backend additionally enforces status, clinic date, lateness policy, cancellation state, and schedule resolution.
- Walk-in uses `POST /api/admin/operations/walk-ins`, body `{ patient_id, doctor_id }`; the optional `doctor_schedule_id` is omitted so the backend resolves the current approved schedule, room, and queue number. The backend requires an active doctor and valid patient, and owns queue allocation and duplicate-active-intake conflict handling.
- Both operations require `Idempotency-Key`; the existing `postWithStableIdempotencyKey` helper is used to reuse a key for the same operation/payload on uncertain network/server failures. Payload fingerprints distinguish changes, operation names partition otherwise identical requests, and successful responses clear pending keys. The UI disables submit while pending, displays the returned queue number/doctor/room, and refetches the Reception dashboard after an actual intake. No queue entry is synthesized if the response is invalid.
- The check-in API permits only Admin/Receptionist and returns a queue entry with HTTP 201 (new) or 200 (idempotent replay); the UI now validates those response statuses and identifies replay. Late-arrival reschedule recommendations return HTTP 202 without changing appointment status or creating a queue entry. The UI treats 202 as a recommendation only, keeps the appointment selected/listed, blocks repeating that recommendation in the current panel session, and allows a different backend-permitted outcome if the patient proceeds. Required late-arrival choices/reasons are collected only when the API returns its assessment; the backend remains authoritative, including its doctor-confirmation requirement.
- The walk-in API permits only Admin/Receptionist and returns `check_in` plus `queue_entry` with HTTP 201 (new) or 200 (replay). Queue number and room are read from that response, not guessed on the client.
- Patient search uses existing `GET /api/admin/appointments/patients?search=...`; only name, patient code, and phone are displayed. Creating a patient invokes the existing Reception patient review flow, which requires duplicate review and identity confirmation. No automatic duplicate merge is performed.
- New-ticket readmission is used for a returning skipped patient; backend transitions/closes the prior active check-in as appropriate while retaining its queue/event history, then creates a linked new walk-in queue entry through the existing API.
- No-show is a deliberate action with a reason, shown only for appointment-backed skipped entries; the backend remains responsible for confirming end-of-shift eligibility.
- Skip is not automatically converted to no-show.
- All reasoned actions require non-empty reason (maximum 500 characters); mutation errors are surfaced and queue data is invalidated/refetched. Every queue action, including no-show, is disabled when the queue has not been verified after a failed refresh.
- On refresh failure with cached data, the dashboard now preserves and labels the last loaded data instead of replacing it with a full-page error. Intake and queue mutations remain blocked until a refresh succeeds.
- The UI does not display date of birth or clinical data even though the current backend DTO includes DOB and encounter status.

## Source audit findings

The following is a source review only; it is not evidence that the endpoint or UI was exercised at runtime.

| Area | Result | Finding | Source locations |
|---|---|---|---|
| Appointment eligibility | **PASS (source)** | Dashboard requests appointments for the clinic-local current date; the intake parser allows only `confirmed`/`late` and excludes non-null `cancellation_requested_at`. Backend additionally checks today, allowed state, cancellation pending, and lateness policy. | `frontend/src/pages/reception/Dashboard.tsx:179-183`; `frontend/src/pages/reception/ReceptionIntakePanel.tsx:100-129,265-275`; `backend/src/Service/ClinicOperationsService.php:182-250` |
| Duplicate appointment intake | **PASS (source)** | A successful 200/201 check-in hides the appointment locally; server serializes/idempotently protects check-in. Concurrency behavior remains **NOT VERIFIED** at runtime. | `frontend/src/pages/reception/ReceptionIntakePanel.tsx:336-354`; `backend/src/Service/ClinicOperationsService.php:182-323` |
| 200 / 201 / 202 response handling | **ISSUE FOUND, FIXED** | Previous code treated any response with a queue entry as success and removed the appointment on 202. Now 200/201 require a valid queue entry, replay is labeled, and exact 202 recommendation shape is informational only; appointment is retained and no queue number is shown. | `frontend/src/pages/reception/ReceptionIntakePanel.tsx:319-354`; backend response branches `backend/src/Controller/Api/Admin/ClinicOperationsController.php:30-68` |
| Late-arrival decisions | **PASS (source)** | UI consumes backend `allowed_dispositions`, requires a reason, suppresses repeating a recorded reschedule recommendation in the current panel session, and explains that doctor confirmation must already exist for that option. Server remains authoritative. | `frontend/src/pages/reception/ReceptionIntakePanel.tsx:321-373,542-578`; `backend/src/Service/ClinicOperationsService.php:1567-1688` |
| Walk-in patient / doctor validation | **PASS (source)** | Submit requires a selected patient and doctor; doctor list is from the public active-doctor endpoint and backend validates active doctor/patient. Backend resolves schedule/room/number. Conflict errors are shown from API response. Runtime conflicts are **NOT VERIFIED**. | `frontend/src/pages/reception/ReceptionIntakePanel.tsx:132-177,292-300,378-414`; `backend/src/Service/ClinicOperationsService.php:435-506` |
| Patient search / create | **PASS (source)** | Search uses the existing Reception/Admin appointment patient lookup; new patient creation reuses the Reception review token, duplicate candidate review, identity attestation, and idempotent create dialog. No auto-merge path is added. | `frontend/src/pages/reception/ReceptionIntakePanel.tsx:292-300,442-456`; `frontend/src/pages/reception/PatientCreateDialog.tsx:292-358`; `frontend/src/pages/reception/Patients.tsx:165-180` |
| Intake idempotency | **PASS (source), runtime NOT VERIFIED** | Helper namespaces by operation and URL/body fingerprint, retains keys for transport/5xx uncertainty, and clears on success or 4xx. Server `runIdempotent` checks request hash and replays its saved resource. Timeout/replay behavior was not run. | `frontend/src/services/api.ts:255-318`; `backend/src/Service/ClinicOperationsService.php:1946-2045` |
| Queue refresh and stale data | **ISSUE FOUND, FIXED** | Previous Dashboard replaced all content on any query error and allowed the no-show action while queue refresh was unverified. It now preserves cached queue data, labels it stale, and blocks intake plus all queue writes until refresh succeeds. This state was not browser-tested. | `frontend/src/pages/reception/Dashboard.tsx:222-245,333-403,529-691`; `frontend/src/pages/reception/ReceptionIntakePanel.tsx:461-464` |
| Call / Skip / Withdraw / No-show / Readmission | **PASS (source)** | Existing API calls remain; reasoned actions require trimmed non-empty reason up to 500 characters. No-show is explicit for appointment-backed skipped entries; readmission closes/transitions the prior active intake when appropriate, retains its event history, and creates a linked new entry. Server transition/shift checks are not runtime-verified here. | `frontend/src/pages/reception/Dashboard.tsx:249-279,281-303,318-321,565-587,656-691`; `backend/src/Service/ClinicOperationsService.php:509-639,830-908` |
| Authorization and actual DB/API wiring | **NOT VERIFIED** | Source restricts ClinicOperations endpoints to Admin/Receptionist, but no role/API test was executed in this checkpoint. | `backend/src/Controller/Api/Admin/ClinicOperationsController.php:20-27`; `backend/config/routes.php:173-182` |
| Browser behavior and responsive layout | **NOT VERIFIED** | No isolated browser endpoint/test harness is configured in the frontend package scripts. | `frontend/package.json:scripts`; no browser test command is defined. |

## Test-environment safety review

- `backend/phpunit.xml` bootstraps only `vendor/autoload.php`; it has no test database override or isolated environment declaration.
- `backend/config/app.php` defaults non-production database configuration to `clinic_booking`. The existing `backend/.env` sets `DB_DATABASE=clinic_booking` (only the database name was inspected; credential values were not read or reported).
- `PHASE3_API_BASE_URL` was unset in the current PowerShell process. The Phase 3 integration test requires this URL, then creates a PDO connection and writes synthetic fixtures; its own fallback DB name is `clinic_test`. Other integration tests use `PHASE1_API_BASE_URL`, `PHASE2_API_BASE_URL`, `PHASE3B1_API_BASE_URL`, DB environment variables, or Cake’s configured default. PHPUnit XML does not isolate those connections.
- The test sources use HTTP requests against a configurable API host, direct database writes, and seeded test accounts. No API target, Docker stack, or synthetic database was verified as independent from the existing stack.
- `frontend/package.json` defines lint/build/dev/preview only; there is no frontend unit, browser, or E2E test command.
- **Decision: do not run PHPUnit integration tests, API tests, migrations, browser requests, or start any service.** The available configuration cannot establish a test DB/API independent of `clinic_booking`. No such commands or connections were attempted.

## Technical checks from the Reception source-verification task

- Repository remained on branch `main`, HEAD `3c577fd6b73c41df78f4117412609d5e85e308c0`. The worktree was already broadly modified and contained untracked Reception/docs directories before this task; no existing changes were reset, removed, committed, or overwritten.
- During the preceding Reception source-verification work, no backend business/API/authentication/permission/schema changes or database, Docker, or worker actions were made. This harness task changes test infrastructure only.
- `npm run lint` — **PASS**, exit code 0, after the intake UI changes.
- `npx tsc -b` — **PASS**, exit code 0.
- `npm run build` — **PASS**, exit code 0; TypeScript project build and Vite production bundle completed.
- `git diff --check` — **PASS**, exit code 0. Git printed existing LF/CRLF conversion warnings on already-modified files; no whitespace error was reported.
- A separate trailing-whitespace scan covered the untracked Reception component and report because `git diff --check` does not include untracked files; no trailing whitespace was found.
- `frontend/tsconfig.tsbuildinfo` was already modified in the initial worktree status. TypeScript validation may refresh this generated cache; it was not reverted or otherwise manipulated.
- During the preceding Reception source-verification work, PHP syntax lint was **NOT RUN** because no backend files were changed at that time. The harness task's PHP files are linted in the verification section below.
- PHPUnit integration, API integration, and Browser E2E — **BLOCKED / NOT RUN** for the test-isolation reasons above. No browser request, live API, or existing Docker stack was accessed.
- Database/migration — **NOT RUN**; no database was accessed or changed.

## Open items and conclusion

Phase 3 remains **PARTIAL**. The Reception source-verification task did not certify runtime behavior; the separate, approved historical 3C.2B.1 backend integration run later passed as recorded above. A current rerun remains **BLOCKED** by the stale approval/manifest and the fail-closed API–DB binding gate; Browser E2E/UAT remains **BLOCKED / NOT RUN**. Future verification requires independently confirmed isolation, an approved target and a separate browser E2E suite. Include valid/invalid and concurrent check-in, replay/timeout, late-arrival 202 and follow-up decision, walk-in duplicate-active conflict, patient create/review, queue refresh failure, queue transitions, and role denial. Do not run these against `clinic_booking` or the existing Docker stack. Do not accept Phase 3 based on frontend checks or the historical backend run alone.

## Phase 3 isolated test harness

### Test infrastructure audit

| Test group | DB connection | API/service target | Writes data | Existing isolation |
|---|---|---|---|---|
| Service tests (`tests/TestCase/Service/*`, 5 files) | None found in source audit | None found | No external writes found | Unit-level source only; not selected by the isolated integration runner |
| Phase 1 API (`Phase1ApiIntegrationTest`) | None directly | `PHASE1_API_BASE_URL` | Yes, through HTTP endpoints | No host allowlist or isolated PHPUnit configuration |
| Phase 2 patient (`Phase2PatientIntegrationTest`) | Optional direct PDO when generic `DB_*` values are set | `PHASE2_API_BASE_URL` | Yes, through HTTP and direct SQL inserts for appointments/medical records | No target identity check; test may skip without API URL |
| Phase 3 operations (`Phase3OperationsIntegrationTest`) | Direct PDO; previously defaulted to `postgres:5432` / `clinic_test` and sample credentials | `PHASE3_API_BASE_URL` | Yes, direct SQL and HTTP, including setup schedule writes | Previously unsafe defaults; now requires the dedicated runner and explicit DB variables |
| Reception patient management (`ReceptionPatientManagementIntegrationTest`) | Direct PDO | `PHASE3B1_API_BASE_URL` | Yes, direct SQL and HTTP | Database-name heuristic only; no server/DB identity validation |
| Patient duplicate detection (`PatientDuplicateDetectionIntegrationTest`) | Direct PDO | `PHASE3B2_API_BASE_URL` | Yes, inserts a user during setup and writes through HTTP | Database-name heuristic only; host/port can default |
| Queue reliability (`QueueReliabilityIntegrationTest`) | CakePHP `default` connection after `config/bootstrap.php` loads `.env` and app config | Mailpit at a fixed service URL; invokes queue-processing code | Yes; appointment/outbox/queue mutations and worker subprocesses | Opt-in flag only; no DB identity confirmation |

The test tree contains 11 original PHP test files (5 service and 6 integration); no separate fixtures/factories directory was found. Integration tests depend on seeded synthetic accounts/doctors and create additional data directly or via HTTP. The frontend defines no unit/E2E test command, and neither frontend nor backend lockfiles declare Playwright/Cypress.

`backend/.env.example` was inspected only for variable names; no `.env` values or credentials were read for this harness task. The harness deliberately does not load `.env`.

### Isolation configuration and fail-closed behavior

The following describes the earlier harness design and its historical checks. The current HTTP runner and bootstrap fail closed before database access pending independent API–DB binding; the historical instructions below are not authorization to run.

Added:

- `backend/phpunit.phase3-isolated.xml` selects only `Phase3OperationsIntegrationTest.php`; it does not bootstrap CakePHP or load application datasource configuration.
- `backend/tests/Support/run-phase3-isolated.php` is invoked by `composer test:phase3-isolated`. It requires an operator-approved manifest outside the repository and explicit `PHASE3_TEST_*` environment variables. There are no default host, port, DB name, credentials, API URL, migration, service-start, or database-create/reset behaviors.
- `backend/tests/Support/phase3-isolated-bootstrap.php` repeats the DB identity check inside PHPUnit and retains that verified PDO connection; the Phase 3 test reuses it instead of opening a second connection after preflight.
- `backend/tests/Support/phase3-isolation.example.json` is an unapproved, credential-free template. It cannot authorize execution as checked in.
- `backend/tests/Support/phase3-test-database.php` contains the shared read-only identity check.
- The Phase 3 test now refuses to run unless called through this runner; it no longer has fallback host, database name, username, or password.

Before PHPUnit starts, the runner checks the exact approved API URL and DB IP/port/name, rejects `clinic_booking` and non-`mcs_phase3_test_*` DB names, and performs only a read-only PostgreSQL identity query. It compares `current_database()`, database OID, PostgreSQL system identifier, server IP, and server port to the approved manifest. The PHPUnit bootstrap repeats this check and the suite reuses that verified connection, so test writes do not rely on opening an unchecked second connection. If either identity check is unavailable or any value differs, it exits before test methods run. The test DB credential must be able to read `pg_control_system()`; otherwise the runner intentionally refuses to proceed. API port 5173 and 8080 are explicitly rejected.

The runner itself makes no API request and starts no server. After preflight succeeds, the selected PHPUnit tests perform their existing HTTP/database writes. The manifest's API `instance_id` and approval are operator attestations: because the runner must not call the API, an authorized operator must verify that the exact IP/port serves the isolated synthetic API and that it is configured for the same isolated test environment before approving the manifest. This is not a cryptographic API identity check.

To run later, an authorized operator must provision the disposable DB/API out-of-band, create a manifest from the example outside the repository with `approval.status=APPROVED`, and set the following variables explicitly in the test process (do not source the application's `.env`):

- `PHASE3_TEST_ISOLATION_MANIFEST`
- `PHASE3_TEST_API_BASE_URL`
- `PHASE3_TEST_DB_HOST`, `PHASE3_TEST_DB_PORT`, `PHASE3_TEST_DB_DATABASE`
- `PHASE3_TEST_DB_USERNAME`, `PHASE3_TEST_DB_PASSWORD`

Then run from `backend`: `composer test:phase3-isolated`. The runner maps only the validated test values into the generic DB/API variables needed by the existing test class. It does not create/drop/reset a database, run migrations, or start Docker/backend/queue workers.

### Browser E2E strategy

No browser-test framework or script is present; no dependency was installed and no lockfile was changed. A follow-up Playwright proposal should add a pinned `@playwright/test` dev dependency (version to be selected and approved before installation), update `frontend/package-lock.json`, and use an explicitly isolated frontend/API deployment on attested IPs and non-5173/non-8080 ports. The browser runner should fail closed on missing approved origin and must not auto-start services. Its test plan should cover:

1. Appointment search and eligible appointment selection.
2. Successful check-in and queue refresh.
3. HTTP 202 late-arrival recommendation without false success, followed by a separately confirmed final decision.
4. Walk-in for an existing patient and a patient created through the review workflow.
5. Idempotent replay/double-submit behavior and queue-action states.
6. API/queue refresh errors and role denial.

### Verification and decision

- `php -l tests/Support/run-phase3-isolated.php` — **PASS**, no syntax errors.
- `php -l tests/TestCase/Integration/Phase3OperationsIntegrationTest.php` — **PASS**, no syntax errors.
- PowerShell XML/JSON parsing — **PASS** for the isolated PHPUnit config, Composer manifest, and unapproved example manifest.
- Runner missing-configuration simulation — **PASS (fail-closed behavior)**: exited 2 naming the missing manifest before any DB/API access.
- Runner synthetic `--validate-only` simulation — **PASS (configuration validation only)** with documentation IPs and fake values; output explicitly stated that DB identity was not checked and PHPUnit was not run.
- Runner prohibited-port simulation — **PASS (fail-closed behavior)**: rejected port 8080 with exit 2 before any network/database access.
- Runner database-name simulation — **PASS (fail-closed behavior)**: rejected `clinic_booking` with exit 2 before any network/database access.
- `git diff --check` — **PASS**, exit code 0; Git emitted existing LF/CRLF conversion warnings. A separate trailing-whitespace scan of new/updated deliverable files found none.
- These static checks do not prove an actual DB/API identity or integration behavior.
- PHPUnit, API/integration, browser, migration, Docker, worker, and database tests remain **NOT RUN**. No DB/API connection was made while preparing the harness.
- The modified Phase 3 test code and runner are infrastructure only; no Reception business behavior was changed.
- **Decision:** There is enough information to begin operator-led provisioning of a disposable synthetic environment using the checklist above. There is **not yet enough evidence to run tests**: no approved external manifest, verified isolated database identity, or operator-attested API target has been provided. Keep integration and browser verification blocked until those prerequisites are independently confirmed.

## Synthetic fixture isolation follow-up

The Phase 3 operations integration test fixtures were tightened without changing application behavior:

- Removed setup-time schedule writes against seeded doctor IDs. Tests that need doctors now create marker-owned synthetic doctor users and doctor rows, using an active specialty already present in the isolated test database.
- Doctor selectors now join to `users` and require the current per-test marker. Synthetic doctor, patient, and schedule ownership guards reject fixture mutations that target records outside that marker.
- Appointment fixture writes now require a synthetic patient, doctor, and doctor-owned schedule. Legacy active-encounter fixtures use one synthetic doctor consistently for the check-in, schedule, queue entry, and encounter.
- Legacy queue fixture numbers are allocated by the same atomic `queue_daily_sequences` increment used by the production service. The fixture no longer derives a number from `MAX(queue_number)`.
- Locking, deactivation, patient-grant, and legacy encounter cleanup writes now verify their synthetic fixture ownership before mutation. The invalid walk-in test uses zero IDs and remains an invalid-payload case rather than relying on seeded records.

Static-only verification for this follow-up:

- `php -l backend/tests/TestCase/Integration/Phase3OperationsIntegrationTest.php` — **PASS**, no syntax errors.
- `git diff --check` — **PASS**, exit code 0. The test source is currently untracked, so it was separately checked for trailing whitespace — **PASS**, none found.
- Source search found no hard-coded positive doctor IDs in this test's fixture selectors or writes; the remaining doctor selectors are marker-scoped. This is a source audit, not proof of runtime isolation.
- PHPUnit, API/integration, database, Docker, and browser tests — **NOT RUN**. No database/API connection, migration, or service startup was performed for this follow-up.

Second hardening pass (static only):

- `specialties.is_active` is defined in `database/migrations/schema.sql` and no migration drops it, so `createSyntheticDoctor()` keeps its active-specialty query.
- `closeSyntheticCheckIn()` now requires `legacy_imported = TRUE`, a marker-owned patient, and a marker-owned doctor account with role `doctor` before the UPDATE; otherwise it throws.
- The row-lock probe helpers now assert synthetic ownership before taking `FOR UPDATE NOWAIT`.
- Remaining non-marker-owned write: the shared `queue_daily_sequences` row for the service date is increment-only (same as production). It is acceptable only in a disposable database.
- Seed accounts (receptionist, admin, patient1, bs.tranvanb) are used for login and as FK references (`recorded_by`, `admin_user_id`); API-side effects such as last-login updates are not controlled by the test.
- Source audit result: **SOURCE AUDIT PARTIAL** (runtime not verified).

Third hardening pass (static only) — seed account dependency:

- Login side effects (from `AuthController::login`): `users.last_login_at` UPDATE and an `auth_refresh_sessions` INSERT per login; no audit-log write. Seed accounts (`receptionist@clinic.local`, `admin@clinic.local`, `patient1@example.com`, `bs.tranvanb@clinic.local`) were therefore mutated by every login.
- All four seed accounts were replaced. Per-test synthetic `admin` and `receptionist` users are created by `syntheticStaff()` (marker email `<marker>-<role>@example.test`, bcrypt-compatible hash, role-matched, lazily created, cached per test). Synthetic patients use `createLinkedSyntheticPatient()`, and synthetic doctors use `createSyntheticDoctor()`.
- FK actors now use synthetic users: `check_ins.recorded_by`/`closed_by` (receptionist) and `admin_clinical_record_grants.admin_user_id`/`granted_by` (admin).
- Seed references remaining in the test: none (`clinic.local`, `patient1@`, `bs.tranvanb` return 0 matches). `GET /medical-records/1` as a receptionist stays as a role check; the controller returns 403 on role before any record lookup.
- Not controlled by the test: server-side effects of the app on synthetic users (e.g. last login). Production auth unchanged; no token forging.
- `queue_daily_sequences`: the shared per-date row is an accepted conditional limitation, not an eliminated risk. The fixture uses the same atomic increment UPSERT as production, and performs no reset or cleanup. Safety relies on the isolated runner rejecting `clinic_booking` and non-`mcs_phase3_test_*` databases and on verified DB identity.
- Result: **SOURCE AUDIT PARTIAL** — runtime and DB/API identity are still unverified.

Fourth pass (static only) — fixture lifecycle:

- Each test method gets a fresh `cp2-<12 hex>` marker in `setUp()`; users, doctors (email and license), patients and idempotency keys are marker-scoped, so re-runs and tests do not collide. Synthetic rows are intentionally never deleted; leftovers from failed runs are inert because the marker changes.
- Issue found and fixed: the verified PDO is shared across tests and there was no `tearDown()`. Lock-probe code opens a transaction before its `try` block, so a failure there could leave the shared connection in a transaction and break later fixtures. `tearDown()` now rolls back only an open transaction on that connection. No bulk cleanup was added.
- Existing `catch` blocks roll back and rethrow; none swallow errors.
- `queue_daily_sequences`: the fixture only increments (atomic UPSERT matching production); there is no reset/DELETE. Queue assertions are relative (`assertGreaterThan`, `before + 2`, uniqueness); none assume a start at 1. The `before + 2` check assumes no other writer is using the isolated API during the run.
- `GET /medical-records/1` was replaced with a practically unassignable BIGINT ID. `MedicalRecordsController::view` rejects receptionists (403) before any lookup, so a 403 proves role-first enforcement and no seed record is read or referenced in the denial audit row.
- Runner/bootstrap source review: external APPROVED manifest with expiry, exact API URL match, IP/port only, ports 5173/8080 rejected, DB name/OID/system identifier/IP/port verified twice (runner and bootstrap), no `.env` read, no DB create/reset/migrate, no API call. Operator-required conditions remain: the API must use the same synthetic DB (not provable by the runner), and the API test clock (`APP_ENV=test`, `PHASE3_TEST_CLOCK_ENABLED=1`) must be enabled. With seed accounts removed, an API wired to a different DB fails at login instead of touching seed users.
- Result: **SOURCE AUDIT PARTIAL** (runtime and API/DB identity unverified).

The synthetic fixture changes are therefore **not runtime-verified**. Keep isolated integration execution blocked until the operator-approved database and API identity prerequisites above are independently established.

## Synthetic environment provisioning plan (plan only; nothing executed)

Architecture: a separate Compose project (distinct project name) with its own PostgreSQL 16 container, named volume, internal network and a single API container built from `infrastructure/docker/backend.dev.Dockerfile`. No Redis (no `Redis` reference in `backend/src`), no queue worker/scheduler, no frontend, no mailpit/ollama. The existing stack uses host ports 5433 (PostgreSQL) and 8080 (API), network names `edge`/`backend`/`postgres_admin`, and volumes `pgdata`/`redisdata`/`ollama_data`; none of these may be reused. The API container must receive `DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD` explicitly (the config falls back to `localhost`/`clinic_booking` when unset), `APP_ENV=test` and `PHASE3_TEST_CLOCK_ENABLED=1` (read by `ClinicOperationsController::assessmentTime`), and must not use `env_file: backend/.env`.

Run gates (separate statuses, never merged):

| Gate | Evidence | Source |
|---|---|---|
| A. SOURCE AUDIT | Static audits | PARTIAL (this report) |
| B. DATABASE PROVISIONING | DB name `mcs_phase3_test_*`, OID, system identifier, server IP/port, volume and container identity | Database + operator |
| C. API-DB BINDING | API container env DB host/port/name; DB `pg_stat_activity` shows API connections only in the synthetic DB; no proxy | Deployment config + operator (not provable by the runner) |
| D. MANIFEST APPROVAL | APPROVED, unexpired manifest outside the repository | Operator |
| E. RUNNER VALIDATION | `--validate-only` succeeds | Runner |
| F. RUNTIME TEST AUTHORIZATION | Explicit operator sign-off after A–E | Operator |

Migration baseline: `schema.sql` plus v2–v25 in order. v23 (reception operations), v24 (supplementary policies) and v25 (patient idempotency snapshot) are required by Phase 3 and must not be assumed applied anywhere; apply them only to the synthetic DB. `production_setup.sql` and `database/setup.sql` must not be used.

Operational caveat: the bootstrap cannot stop someone with environment control from running PHPUnit directly; operations must permit execution only through `composer test:phase3-isolated`.

### Synthetic database prerequisites audit (static source audit; nothing executed)

Correction to the plan above: the migration order is **not** simply v2..v25 numerically. The authoritative order is the `\ir` list in `database/migrations/production_setup.sql` (28 entries, identical to the migration section of `database/setup.sql`): `schema`, v2, v3, v4, v5, v6, v7_admin_portal_2, v7_default_doctor_schedules, v8_clinic_reviews, v8_queue_jobs, v9..v16, **v8_chat_knowledge**, v17..v25. `backend/config/Migrations` does not exist, and there is no migration ledger (`docs/deployment.md`); versions are applied manually.

| File | Kind | Applied directly? | Note |
|---|---|---|---|
| `database/setup.sql` | Fresh-install driver (base schema + `seeds/seed.sql` + all migrations) | Dev only | Loads demo accounts (`*@clinic.local`) and demo data; unsuitable for the synthetic DB |
| `database/migrations/production_setup.sql` | Fresh-install driver (schema + all migrations, no seed) | Yes, on an empty DB | Documented as new-empty-DB only; uses `\ir` and `ON_ERROR_STOP` |
| `database/migrations/schema.sql` | Base schema | Via driver | Creates `pgcrypto`, `specialties`, `users`, ... |
| `schema_v2`..`schema_v25` (incl. v7/v8 variants) | Incremental migrations | Via driver | v8_chat_knowledge creates `unaccent` and static knowledge rows |
| `database/seeds/seed.sql` | Dev/demo seed | No | Contains the only official `specialties` rows (lines 8-14: six rows) |

Data supplied by migrations alone (no seed): `clinic_settings` row `id = 1` (v7_admin_portal_2:40) with the late-arrival defaults 15/20 minutes (v23:62-63), which the test asserts (test lines 735-745). The demo inserts in v2, v4, v5, v6, v7 and v7_default_doctor_schedules are `SELECT`/`CROSS JOIN` over existing doctors, patients or medications and are therefore no-ops on an empty database (read from source; not executed). v4 and v8_chat_knowledge insert static admin articles/knowledge text, not patient data.

`specialties`: required columns `name` and `slug` (UNIQUE); `is_active` defaults to TRUE; `doctors.primary_specialty_id` is a nullable FK. No migration inserts specialties, so a `production_setup.sql`-only database has **zero** rows and `createSyntheticDoctor()` would throw "no active specialty exists". The test needs only **one** active specialty (`ORDER BY id LIMIT 1`, used by every synthetic doctor). The only official specialty data is `seeds/seed.sql` lines 8-14; the operator may load just that `INSERT INTO specialties` statement. No specialty or ID is invented here.

Other pre-existing data the test or services read: `clinic_settings` (above; the service throws `CLINIC_SETTINGS_NOT_FOUND` if absent). Everything else (users, doctors, schedules, patients, appointments, check-ins, queue, encounters, records, grants) is created by the test or through the API. Synthetic doctors have no `doctor_profiles` row, so `same_specialty_doctor_suggestions` (INNER JOIN `doctor_profiles`, `ClinicOperationsService.php:1594-1600`) is always empty; the test contains no assertion on suggestions (no match for `same_specialty`/`suggestion`), so this is not a blocker but suggestion behaviour is not covered.

Not proven by source: (1) `production_setup.sql` succeeding on a fresh PostgreSQL 16 (an earlier report records an isolated fresh-setup run for v24 only; not repeated); (2) the runner's DB role being allowed to run `pg_control_system()` and read `pg_database`/`pg_stat_activity` (the identity check and lock tests depend on them); (3) `pgcrypto`/`unaccent` creation privilege for the migration role; (4) the API's DB binding. Status: **SYNTHETIC DATABASE PREREQUISITES PARTIAL**.

### Package A deliverable: synthetic environment files (prepared, not executed)

`infrastructure/phase3-synthetic/` contains `docker-compose.yml` (own project `mcs-phase3-synthetic`, internal network `mcs-phase3-net` 172.29.77.0/24 with fixed IPs, own volume `mcs_phase3_pgdata`, own image tag, no published ports, no `env_file`, no Redis/worker/frontend), `specialty-baseline.sql` (one specialty row copied from `seeds/seed.sql`), `manifest.template.json` (status `PENDING_OPERATOR_APPROVAL`, rejected by the runner until edited) and `README.md` (gate-by-gate operator runbook with required evidence). Offline checks only: JSON and YAML parse, whitespace, `git diff --check`; Docker was not run.

New finding: a host-side runner through a Docker published port would see a different `inet_server_addr()/port` than the manifest and fail closed. The compose therefore runs the runner as a container inside the synthetic network. This is reasoned from PostgreSQL/Docker behaviour and is unverified until the operator runs gate E/F.

## Gói C — Reception UI và Doctor Queue (rà soát nguồn)

- Phạm vi đọc: `Dashboard.tsx`, `ReceptionIntakePanel.tsx`, helper idempotency trong `api.ts`, route/controller `ClinicOperationsController`.
- Kết quả đối chiếu: URL, payload và Idempotency-Key khớp API contract; không phát hiện lỗi chức năng cần sửa, không đổi source frontend.
- Đã xác nhận trong source: giữ cache + khóa thao tác khi làm mới lỗi (`queueUnverified`); key idempotency được giữ khi mất phản hồi/5xx, chỉ xóa khi có phản hồi <500; HTTP 202 chỉ là đề xuất đổi lịch; chống submit đôi bằng `isPending`; không hiển thị ngày sinh/dữ liệu lâm sàng ở màn hình tiếp nhận.
- Chưa rà soát lại sâu `TodayAppointments.tsx` (Doctor Queue) trong lượt này; đã kiểm tra ở vòng trước.
- Lệnh đã chạy (frontend): `npm run lint` → exit 0; `npm run build` (tsc -b + vite build) → exit 0.
- Không có unit test frontend (không có test runner) → NOT RUN. Browser E2E → NOT RUN. Tiến độ giữ 73%.
- Việc tiếp theo: operator chạy cổng B–F theo `infrastructure/phase3-synthetic/README.md`, hoặc Gói D (security matrix).

## Gói D — Security Review (tĩnh)

- Phạm vi: authorization, mass assignment/validation, dữ liệu bệnh nhân, idempotency/toàn vẹn nghiệp vụ, audit/error handling, cấu hình (không đọc `.env`, không chạy app/API/DB/Docker).
- SOURCE REVIEW: security-review agent rà soát read-only và không báo phát hiện nào có bằng chứng khai thác. Kết quả này chỉ là kết luận tĩnh, không phải bằng chứng bảo mật.
- Lệnh đã chạy: `npm audit --audit-level=high` (frontend) → 0 vulnerabilities, exit 0; `composer audit` (backend) → exit 1, 2 advisory: `symfony/config` PKSA-9myg-zzdn-22rg (XXE trong XmlUtils::parse), `symfony/filesystem` PKSA-g499-cm4q-v35y (xử lý path). Chưa cập nhật dependency (ngoài phạm vi gói D); cần xác định có thuộc runtime production không và nâng phiên bản có kiểm soát.
- Không sửa source. SECURITY TEST (IDOR, authorization, CSRF, concurrency, idempotency): NOT RUN; RUNTIME SECURITY: chưa xác minh, phụ thuộc môi trường synthetic (cổng B–F).
- Tiến độ giữ 73%.

## Gói D.1 — Phân tích Symfony advisories (read-only)

Đã chạy: `composer show --locked`, `composer why --locked [--tree]`, `composer audit --locked --format=json`, đọc advisory GitHub. Không đổi `composer.json`/`composer.lock`, không update, không Docker, không `.env`. (Ghi chú: lượt trước ghi mã `PKSA-...`; liên kết GHSA tương ứng ở dưới.)

| Package | Khóa trong lock | Nhóm | Cách vào | Advisory | Bị ảnh hưởng | Bản vá |
|---|---|---|---|---|---|---|
| symfony/config | v7.4.14 | `packages` (production) | gián tiếp: `cakephp/migrations 4.9.7` → `robmorgan/phinx 0.16.10` → `symfony/config` | GHSA-5jff-8h8q-r5qx: `XmlUtils::parse()` đặt `validateOnParse=true` nên entity `file://` bị đọc trước khi từ chối doctype (XXE đọc file / dò file tồn tại / DoS); tác giả đánh giá mức thấp | 7.4.x < 7.4.23 | >= 7.4.23 |
| symfony/filesystem | v7.4.21 | `packages` (production) | gián tiếp: `symfony/config`; `aws/aws-sdk-php` (qua `league/flysystem-aws-s3-v3`); `composer/composer` (dev, qua `debug_kit`) | GHSA-6prc-h956-hxjq: `Path::split()` coi mọi tiền tố trước `://` là root, nên `isBasePath()`/`canonicalize()` có thể bị vượt (path traversal) khi path từ input người dùng được kiểm tra rồi mở; AssetMapper `importmap:require` có thể ghi file ngoài thư mục | 7.4.x < 7.4.23 | >= 7.4.23 |

Triển khai: `backend.prod.Dockerfile` dùng `composer install --no-dev` nên cả hai package vẫn có mặt trong image production (vì `cakephp/migrations` nằm trong `require`). Compose hiện tại dùng `backend.dev.Dockerfile` (`composer install`, gồm dev).

Ảnh hưởng tới ứng dụng (dựa trên grep source): không có tham chiếu nào tới `XmlUtils`, `Symfony\Component\Filesystem`, `Path::`, `Symfony\Component\Config` trong `backend/src`, `backend/config`. `symfony/config` chỉ do Phinx dùng cho CLI migration (cấu hình do dev cung cấp, không nhận XML từ người dùng); AssetMapper không dùng. Do đó chưa có bằng chứng đường khai thác qua request người dùng. Đây là kết luận từ source, chưa có kiểm thử runtime; chưa kiểm tra mã trong `vendor` của AWS SDK/Phinx có gọi `Path::` với input không tin cậy hay không.

Phương án sửa (chưa thực hiện, chờ phê duyệt): ràng buộc hiện tại cho phép vá (`phinx` yêu cầu `symfony/config ^4..^7`; `symfony/config 7.4.x` yêu cầu `filesystem ^7.1|^8.0`), nên nâng patch trong nhánh 7.4 là tương thích; rủi ro breaking thấp. Lệnh đề xuất:
1. `composer update symfony/config symfony/filesystem --with-dependencies --dry-run` (xem thay đổi trước)
2. Nếu chỉ đổi hai package (và chỉ patch 7.4.x): `composer update symfony/config symfony/filesystem --with-dependencies`
3. Sau đó: `composer audit`, `composer validate`, `php -l`, PHPUnit unit-test an toàn (không DB), rebuild image khi được phép.
Nếu bản >= 7.4.23 chưa có trong repository mirror, kiểm tra lại sau khi `composer update` thật sự chạy; chưa xác minh được.

Quyết định: LÊN KẾ HOẠCH SỬA (ưu tiên thấp–trung bình, không phải sửa khẩn). Không có bằng chứng khai thác; vẫn nên vá trong bản phát hành kế tiếp vì package có trong image production. Không tuyên bố Security PASS. Trạng thái: dependency chưa cập nhật, `composer audit` vẫn exit 1.

### Gói D.1 — Dry-run cập nhật Symfony: BLOCKED (môi trường)

- Lệnh đã chạy trong `backend`: `composer update symfony/config symfony/filesystem --with-dependencies --dry-run --no-interaction` → exit code 2 (không resolve được).
- Nguyên nhân: PHP CLI cục bộ là 8.2.12 (`D:\xampp\php`) trong khi `composer.json` yêu cầu `php >=8.3`; thiếu `ext-zip` (`phpoffice/phpspreadsheet 2.4.8`). Không phải xung đột giữa các package Symfony.
- Chưa có phiên bản dự kiến, danh sách package thay đổi hay xác nhận giữ nhánh 7.4.x: chưa xác minh.
- Toàn vẹn: SHA-256 của `composer.json` và `composer.lock` giống hệt trước/sau; `git diff --stat` trước và sau giống nhau (các thay đổi chưa commit có từ trước). Không có thay đổi nào do dry-run.
- Không dùng `--ignore-platform-req(s)` vì sẽ làm resolver chạy trên nền tảng khác môi trường thật, kết quả có thể sai lệch. Cách chạy lại: dùng PHP 8.3 có `ext-zip` (ví dụ container backend dev đã build, cần phê duyệt riêng vì liên quan Docker) rồi chạy lại đúng lệnh trên.

### Gói D.1 — Dry-run trong container PHP 8.3: PASS (chỉ dry-run)

- Môi trường: container tách biệt `php:8.3-cli` (PHP 8.3.36), Composer 2.11.1, bridge mặc định, không dùng compose/network/volume của dự án, không có Docker socket. Đã bật `ext-zip`, `ext-intl`, `ext-gd` (thêm `pdo_pgsql`, `bcmath`) trong container tạm; không dùng `--ignore-platform-req(s)`. Lần chạy đầu thiếu `intl`/`gd` nên resolve lỗi (exit 2) và đã được khắc phục bằng cách cài extension thật.
- Mount: chỉ `composer.json` và `composer.lock`, read-only (kiểm tra ghi vào `composer.lock` bị từ chối). Không mount cả `backend` để tránh đưa `.env` vào container (chặt hơn yêu cầu); không có `vendor`, nên phần "Installing 102 packages" trong output chỉ là nhiễu do thiếu vendor, không phải thay đổi thật.
- Lệnh: `composer update symfony/config symfony/filesystem --with-dependencies --dry-run --no-interaction --no-ansi --no-scripts` → exit code 0. (Có thêm `--no-scripts`, `--no-interaction`, `--no-ansi`.)
- Lock file operations: 0 installs, 3 updates, 0 removals:
  - symfony/config v7.4.14 → v7.4.23
  - symfony/filesystem v7.4.21 → v7.4.23
  - symfony/deprecation-contracts v3.7.1 → v3.8.1 (minor, ngoài hai package mục tiêu; là dependency của Symfony)
- Giữ nhánh Symfony 7.4.x: có cho config/filesystem. Không có xung đột. Không có nâng major.
- Toàn vẹn: SHA-256 `composer.json`/`composer.lock` giống nhau trước/sau. Container dùng `--rm`, thư mục tạm đã xóa.
- Chưa thực hiện cập nhật thật. Chưa chạy test sau cập nhật. Chờ phê duyệt riêng.

## Gói D (hoàn tất phần kiểm chứng được) và chuẩn bị Gói E

### D.1 — Cập nhật Symfony: HOÀN TẤT (dependency)
- Trạng thái trước: lock giữ nguyên như lúc dry-run (SHA-256 `composer.json` không đổi). Cập nhật chạy trong **bản sao tạm** (`composer.json` + `composer.lock`) trong container PHP 8.3.36 biệt lập, rồi chép `composer.lock` về `backend/` chỉ sau khi xác nhận lock gốc chưa đổi.
- Lệnh: `composer update symfony/config symfony/filesystem --with-dependencies --no-install --no-scripts --no-interaction --no-ansi` → exit 0. Thay đổi (so lock cũ bằng script JSON): config v7.4.14→v7.4.23, filesystem v7.4.21→v7.4.23, deprecation-contracts v3.7.1→v3.8.1; không package nào khác đổi; `content-hash` không đổi; `composer.json` không bị sửa.
- `composer validate`: hợp lệ. `composer audit --locked`: "No security vulnerability advisories found." (trước đó 2 advisory). `npm audit --audit-level=high`: 0 (lượt trước).
- Giới hạn: `vendor` trong `backend/` chưa được cài lại (vẫn bản cũ); image/stack đang chạy chưa rebuild, nên advisory vẫn tồn tại trong runtime hiện tại cho đến khi operator rebuild. `composer.lock` còn các thay đổi chưa commit có từ trước.

### PHPUnit biệt lập — Nhóm A: PASS
- Môi trường: container PHP 8.3.36 `--network none`, bản sao `src/config/tests/composer.*/phpunit.xml` (loại `.env`, `app_local.php`), `composer install --no-scripts` (exit 0, không `--ignore-platform-reqs`).
- Lệnh: `phpunit --no-configuration --bootstrap vendor/autoload.php tests/TestCase/Service` → exit 0: **19 tests, 56 assertions, 0 failures, 0 errors, 0 skipped** (AppointmentService, ClinicOperationsStateMachine, DoctorScheduleExceptionService, MedicalKnowledgeBase, JwtService).
- Nhóm B — KHÔNG chạy: 6 test trong `tests/TestCase/Integration/` (PatientDuplicateDetection, Phase1Api, Phase2Patient, Phase3Operations, QueueReliability, ReceptionPatientManagement) vì cần DB/API đã xác minh synthetic.

### Trạng thái Gói D theo nhóm
| Nhóm | Trạng thái |
|---|---|
| Dependency security (composer/npm) | PASS (audit sạch trên lock; chưa áp dụng vào image chạy) |
| Source-code security review | PARTIAL (một lượt agent tĩnh, không có phát hiện; không phải bằng chứng) |
| Authorization / IDOR | NOT RUN (test nằm ở Nhóm B) |
| Input validation | PARTIAL (chỉ unit test service; chưa có test endpoint) |
| CSRF / CORS | NOT RUN |
| Idempotency / concurrency | NOT RUN (cần DB synthetic) |
| Runtime security | BLOCKED (chưa có môi trường synthetic được xác minh) |
| Secret/configuration exposure | PARTIAL (không đọc `.env`; chưa quét toàn diện) |
Không tuyên bố Security PASS.

### Gói E — UAT: chuẩn bị checklist (chưa chạy runtime — BLOCKED bởi môi trường synthetic)
Điều kiện: chỉ chạy trên stack synthetic (`infrastructure/phase3-synthetic/README.md`, cổng B–F), bệnh nhân synthetic, không dùng `clinic_booking`.

| ID | Luồng | Bước / Kết quả mong đợi |
|---|---|---|
| R-01 | Tra cứu bệnh nhân | Tìm ≥2 ký tự theo tên/mã/SĐT; không hiện ngày sinh/thông tin lâm sàng |
| R-02 | Xác minh danh tính + tạo hồ sơ không cần tài khoản | Tạo hồ sơ mới không cần đăng nhập; Idempotency-Key giữ khi retry |
| R-03 | Phát hiện trùng | Hồ sơ trùng bị cảnh báo, không tự gộp, cần xác minh |
| R-04 | Check-in lịch hẹn đúng giờ | Tạo lượt queue; hiện số thứ tự, bác sĩ, phòng |
| R-05 | Đến muộn | Bắt buộc chọn phương án + lý do; `reschedule` trả 202 = chỉ ghi đề xuất, chưa có queue |
| R-06 | Walk-in | Chọn bệnh nhân + bác sĩ → lượt mới; gửi lại cùng key không tạo trùng (200) |
| R-07 | Gọi lượt | waiting→called; lượt không còn hợp lệ → 409 |
| R-08 | Bỏ lượt | called→skipped (không tự thành no_show); cần lý do |
| R-09 | Tiếp nhận lại | Số mới cuối hàng, lượt cũ giữ lịch sử, có lý do |
| R-10 | Rút khỏi hàng đợi | Bắt buộc lý do, lưu operator/thời điểm |
| R-11 | No-show | Chỉ sau khi ca kết thúc; sớm hơn → bị từ chối |
| R-12 | Lỗi mạng/5xx | Retry dùng lại cùng Idempotency-Key; không tạo bản ghi trùng |
| R-13 | Làm mới thất bại | Giữ dữ liệu cũ, báo stale, khóa mọi thao tác ghi |
| D-01 | Hàng đợi bác sĩ | Chỉ thấy lượt của mình; hiển thị waiting/called/skipped |
| D-02 | Nhận lượt → khám | accept tạo encounter; không nhận được lượt của bác sĩ khác |
| D-03 | Hồi quy Phase 1/2 | Đặt/hủy/đổi lịch, hồ sơ bệnh nhân không bị hỏng |
| A-01 | Phân quyền | Patient/doctor gọi `/admin/operations/*` → 403; lễ tân không đọc `/medical-records/{id}` (403) |
| A-02 | Nhật ký thao tác | Mỗi thao tác queue có operator, thời điểm, lý do |
| A-03 | Nhất quán | Trạng thái giống nhau ở màn lễ tân, bác sĩ, admin |
Kết quả UAT: NOT RUN. Các case chỉ được chạy trên synthetic; hiện host/browser không truy cập được frontend dù service khỏe mạnh nội bộ. Cần quyết định cách cấp kết nối trình duyệt mà vẫn giữ network `internal`.

## Gói A — Synthetic runtime provisioning (gates B–D; historical)

| Gate | Trạng thái | Bằng chứng |
|---|---|---|
| A — Source audit | PARTIAL (kết quả lịch sử; không lặp lại) | Runner/API-DB binding chỉ được xác minh vận hành ở Gate C dưới đây; source không ngăn chạy PHPUnit trực tiếp với biến môi trường tự đặt. |
| B — Database provisioning | PASS | PostgreSQL 16 synthetic, container `mcs-phase3-postgres`, network/volume riêng; database `mcs_phase3_test_e85634dba7`, OID `16389`, system identifier được xác minh; server `10.77.29.10:5432`; role `mcs_phase3_app` không SUPERUSER/CREATEDB/CREATEROLE. 28 migration theo đúng thứ tự `production_setup.sql` chạy xong; một specialty active; clinic_settings id=1 với ngưỡng 15/20; patients/users/appointments = 0. |
| C — API-DB binding | PASS | API instance hiện tại `2e348f457ae2...`, `APP_ENV=test`, test clock `1`, DB host/name/user tường minh; chỉ network internal `mcs-phase3-net` (`10.77.29.0/24`), không published port. API `/api/specialties` trả specialty synthetic; `pg_stat_activity` quan sát `mcs_phase3_test_e85634dba7` / `mcs_phase3_app` / client `10.77.29.11`. PostgreSQL synthetic không có kết nối tới `clinic_booking`. |
| D — Manifest approval | BLOCKED (cũ đã stale) | Manifest từng được phê duyệt đến `2026-11-09T11:30:00+07:00` cho API instance cũ. Compose đã tạo lại API; instance ID hiện tại khác manifest nên không được tái sử dụng approval cũ. Cần manifest cập nhật và phê duyệt mới trước lần runner tiếp theo. |
| E — Runner validation | PASS (instance cũ; hiện stale) | `--validate-only` đã exit 0 trước khi API được tạo lại. Không chạy lại sau khi instance ID đổi vì manifest không còn khớp. |
| F — Runtime authorization | PASS (lần chạy đã hoàn tất) | Người dùng đã phê duyệt rõ ràng chạy `composer test:phase3-isolated` và xác nhận không có writer bên ngoài trong thời gian test. |
| Phase 3 PHPUnit | PASS (lần chạy lịch sử đã phê duyệt) | Lần chạy cuối: 12 tests, 475 assertions, 0 skipped, 0 failures, 0 errors; 27.117 giây; exit 0. Chỉ chạy runner chuyên biệt trong network synthetic; rerun hiện tại BLOCKED. |

**Sửa cấu hình synthetic:** subnet ban đầu `172.29.77.0/24` xung đột với Docker network hiện hữu `172.29.0.0/16`; không có container DB tạo được trong lần đầu. Chọn `10.77.29.0/24` sau khi xác minh không trùng các Docker network/route; cập nhật compose, runbook, manifest template. Thêm `backend.synthetic.Dockerfile` riêng vì `backend.dev.Dockerfile` chạy Composer post-install script `App\\Console\\Installer::postInstall` nhưng class đó không có trong source; Dockerfile synthetic dùng `composer install --no-scripts`, không đổi Dockerfile dùng chung.

**Lệnh đã chạy:** Compose `config --quiet` exit 0; `up -d postgres` exit 0; schema `psql -f /migrations/production_setup.sql` exit 0; specialty seed exit 0; API image build/`up` exit 0; health request và identity/role/data checks exit 0; runner `--validate-only` exit 0 (trước khi API instance đổi); runner PHPUnit exit 0. Không đọc `.env`, không dùng compose root, không gọi API production, không chạy worker/mailer.

**Runtime tại thời điểm Gate B/C:** chỉ PostgreSQL và API synthetic đang chạy; network internal, không publish port. Sau đó frontend synthetic được thêm cho UAT (trạng thái hiện tại ghi riêng bên dưới). Secret values không được ghi vào báo cáo. Không dùng `database/setup.sql`.

### Kết quả runtime cuối và Browser UAT

| Gate | Trạng thái | Bằng chứng mới |
|---|---|---|
| D — Manifest approval hiện tại | BLOCKED | Approval/manifest gắn với API instance cũ `6d127cf0...`; API hiện tại là `2e348f457ae2...`. Không dùng lại manifest cũ; cần cấp manifest đúng identity và approval mới cho runner kế tiếp. |
| E — Runner validation hiện tại | BLOCKED | Validation trước đó đạt, nhưng chưa chạy lại cho API instance mới do manifest chưa được cập nhật/phê duyệt. |
| F — Runtime authorization và PHPUnit | PASS cho lần chạy đã phê duyệt | 12 tests, 475 assertions, 0 skipped/failures/errors; 27.117 giây; exit 0. Hai lần đầu thất bại do fixture: thiếu lịch/phòng khám cho doctor và ticket gọi thua còn trong FIFO. Chỉ sửa fixture test: thêm lịch synthetic hợp lệ; rút ticket thua qua API sau khi xác nhận trạng thái. Sửa helper test để chuẩn hóa địa chỉ PostgreSQL qua `host(inet_server_addr())` vì PDO trả CIDR `/32`. Không sửa business logic production. |
| Frontend synthetic | PARTIAL | Image build thành công; smoke trong container xác nhận SPA HTML và proxy `/api/specialties` HTTP 200 trả dữ liệu synthetic. Frontend/API/PostgreSQL chỉ ở `mcs-phase3-net` internal. |
| Gateway loopback tạm thời | BLOCKED; đã dọn | Theo phê duyệt giới hạn, tạo container tạm chỉ trên `mcs-phase3-net` với HostConfig bind `127.0.0.1:4175`; internal SPA và API proxy hoạt động. Docker không tạo active port binding (`80/tcp: []`), host `curl` exit 7. Gateway đã được stop/xóa; không tìm cách vượt qua hạn chế Docker. |
| Browser E2E/UAT | BLOCKED / NOT RUN | Host `curl` tới cả `127.0.0.1:4174` và gateway `127.0.0.1:4175` đều exit 7 (connection refused); browser không truy cập được host port hoặc IP nội bộ. Không thay đổi network topology/độ cô lập để vượt qua lỗi. |

Tại thời điểm ghi nhận lịch sử này, ba container synthetic (PostgreSQL, API, frontend) chạy duy nhất trên network internal `mcs-phase3-net`; DB/API không có host port. Frontend container khỏe mạnh nội bộ nhưng host binding không hoạt động. PostgreSQL synthetic xác nhận không có kết nối `clinic_booking`; dữ liệu fixture Phase 3 được giữ lại trong DB synthetic, không xóa. Gateway tạm đã được dọn; Browser UAT chưa chạy. Đoạn này không xác nhận trạng thái container hiện tại.

**Việc cần phê duyệt tiếp:** chọn phương án an toàn để browser truy cập frontend synthetic. Không gắn network synthetic vào stack hiện có, không bỏ `internal: true`, và không mở port ra ngoài loopback khi chưa có đánh giá/phê duyệt riêng.

`git diff --check` exit 0; kiểm tra whitespace trực tiếp trên báo cáo (untracked) cũng exit 0. Worktree có nhiều thay đổi sẵn có; không revert hoặc dọn dẹp các file đó.

## Phase 3 — Browser E2E nội bộ: thiết kế trước phê duyệt runtime

**Trạng thái lúc hoàn tất thiết kế:** static design **PARTIAL** (đã đối chiếu cấu hình và source); Browser E2E/UAT **NOT RUN**. Không tạo fixture, build hoặc chạy container, hay đổi network trong lượt thiết kế. Các bước chuẩn bị sau phê duyệt và kết quả mới nhất được ghi ở cuối mục này. Không kết luận Phase 3 hoàn thành.

### Topology và file dự kiến

- Network hiện tại `mcs-phase3-net`, `internal: true`, subnet `10.77.29.0/24`; các service hiện có: `postgres` / `mcs-phase3-postgres` `10.77.29.10:5432`, `api` / `mcs-phase3-api` `10.77.29.11:80`, `frontend` / `mcs-phase3-frontend` `10.77.29.13:80`. Frontend build dùng `/api`; Nginx trong image thực tế proxy `/api/` tới `http://10.77.29.11:80/api/`. File `nginx.synthetic.conf` không được Dockerfile hiện tại COPY; cấu hình thực tế nằm trong `frontend.synthetic.Dockerfile`.
- Docker inspect read-only cho thấy network đang internal, ba container khỏe mạnh. API/DB không cấu hình hoặc publish port. Frontend hiện tại có **cấu hình** bind `127.0.0.1:4174`, nhưng active port binding đang rỗng; không thể bảo đảm cấu hình đó tiếp tục không có hiệu lực nếu container được tạo lại. Không thay đổi hoặc restart container này.
- Đề xuất sau phê duyệt: build **frontend UAT riêng tạm thời** kế thừa image frontend synthetic, thay Nginx config chỉ trong image mới để `listen 10.77.29.14:80` thay vì listen wildcard; healthcheck mới dùng `10.77.29.14`. Tạo container mới với IP cố định `.14` sau khi xác minh IP còn trống, không `-p`, không bind mount, chỉ tham gia `mcs-phase3-net`. Chromium truy cập `http://10.77.29.14:80`, các request `/api/...` đi qua frontend UAT tới API synthetic `.11`. Runner không lắng nghe port; cả hai container tạm không có port mapping, không Docker socket, không network thứ hai và không thay đổi container hiện có. API/DB không publish; preflight dừng nếu bất kỳ frontend/API/DB nào có active published port hoặc topology không khớp. Không coi cấu hình loopback chưa active là bằng chứng frontend hiện tại không có cấu hình publish.
- Runner dự kiến dùng image `mcr.microsoft.com/playwright:v1.52.0-noble` và `@playwright/test` **1.52.0** chính xác, Chromium đi kèm image tương ứng. Pin image theo digest sau khi xác minh nguồn; kiểm tra phiên bản và browser revision khớp trước khi chạy. Các phiên bản/availability và build **chưa được kiểm chứng**. `pg` và `bcryptjs` dự kiến dùng cho fixture với phiên bản chính xác trong manifest/lock riêng; chốt phiên bản và kiểm tra tính tương thích khi triển khai, không sửa dependency frontend/backend.
- Dự kiến tạo trong `infrastructure/phase3-synthetic/browser-e2e/`: `package.json`, `package-lock.json`, `Dockerfile`, `frontend.Dockerfile`, `nginx.conf`, `playwright.config.ts`, `fixtures.ts`, các file test Reception/Doctor/authorization và helper preflight. Cập nhật runbook `infrastructure/phase3-synthetic/README.md` và báo cáo này khi triển khai. Chưa tạo/sửa những file runner đó; không cần đổi Compose hiện hữu. Image build chỉ dùng context runner không chứa `.env`, secrets, backend hay dữ liệu người dùng; tải dependency ở build stage, không phải network runtime synthetic.
- Khởi chạy bằng container riêng sau phê duyệt, **không dùng `compose up`**, không `depends_on`, không Docker socket hoặc host/network namespace; không tự tạo/restart/chỉnh container hiện có. Cấu hình allowlist cho browser, redirects, WebSocket và HTTP client chỉ tới frontend/API synthetic và tài nguyên cần thiết, chặn mọi endpoint khác; không coi allowlist của Playwright là thay thế network isolation. Runner không mở cổng nghe.

### Preflight và kiểm soát ghi

1. Operator kiểm tra read-only Docker container IDs, đúng image, đúng network duy nhất `internal`, IP, trạng thái port, không có service lạ, không có worker; không in environment/secrets. Nếu danh tính/topology khác dự kiến hoặc có published port active, dừng. Không dựa vào `/health` đơn độc.
2. Manifest ngoài repo phải được cập nhật theo API instance hiện tại và phê duyệt mới có hạn, bao gồm cả frontend UAT mới và phạm vi Browser UAT; manifest cũ đã stale và hết hạn. Runner không có Docker socket nên **không tự xác minh được instance ID**: operator phải kiểm tra bên ngoài, xác nhận lại ngay trước runtime và theo dõi nếu container thay thế; dừng khi identity thay đổi. Lần `--validate-only` PHPUnit cũ không chứng minh binding cho instance mới.
3. Fixture helper kết nối chỉ `10.77.29.10:5432`, DB tên chính xác `mcs_phase3_test_e85634dba7`; trước mọi ghi phải kiểm tra `current_database()`, OID `16389`, system identifier `7706005511347847202`, server address/port so với manifest mới, quyền role non-superuser và approval chưa hết hạn. Từ API config được lọc và PostgreSQL synthetic `pg_stat_activity`, chứng minh request đọc `/api/specialties` từ API IP `.11` vào DB trên; kiểm tra `clinic_booking` connections = 0 **chỉ trên instance PostgreSQL synthetic**. Không truy vấn DB `clinic_booking`. Nếu không quan sát được binding, dừng.
4. Mỗi test có marker ngẫu nhiên duy nhất; fixture tạo mới user/role receptionist, admin, doctor, patient khi cần, doctor schedule/room, appointment và medical record liên quan. Dùng synthetic domain `.invalid` hoặc `.test`, password ngẫu nhiên chỉ trong bộ nhớ; không dùng seed accounts/patients. Chỉ đọc specialty baseline dùng chung; trước cập nhật hoặc thao tác theo ID phải xác nhận marker/quan hệ ownership, kể cả doctor và schedule. Không cập nhật hoặc xóa fixture lịch sử. Ghi qua UI/API hoặc fixture setup chỉ xảy ra sau các gate và approval; log, idempotency, phiên đăng nhập/refresh, queue sequence và audit có thể tạo/ghi trạng thái phụ trợ dùng chung. Không xóa để che lỗi.
5. Test một worker, không tự retry test ghi, không dispatch lượt cũ không thuộc test; doctor/appointment/ticket tách riêng theo case. Cần xác nhận không có writer khác trong suốt lượt chạy. Dừng nếu ngày clinic đổi hoặc identity/approval hết hạn. `X-Clinic-Test-Now` hiện chỉ tác động endpoint đánh giá late-arrival; `checkIn()` dùng thời gian thực. Không giả định có thể cố định thời gian check-in bằng header: chọn fixture cùng ngày phù hợp với giờ thực và dừng nếu không thể tái lập band an toàn.
6. Credentials chỉ cấp trong tệp operator ngoài repo quyền hạn chế hoặc secret mount read-only; không in giá trị, không ghi vào image, test output hay Git. Fixture chỉ kết nối DB sau xác minh identity; không dùng `.env`, API thật, worker, email/SMS thật hoặc migration.

### Test dự kiến — chưa chạy

| Case | Thao tác và expected results | Ghi |
|---|---|---|
| B-01 Search/create | Tạo fixture riêng, đăng nhập receptionist; tìm theo marker/mã, kiểm tra dữ liệu tìm kiếm không lộ trường lâm sàng; qua dialog review và xác minh danh tính tạo patient không có tài khoản; thiếu xác minh bị chặn. | Có: fixture, login/session, patient tạo qua UI. |
| B-02 Duplicate | Tạo candidate marker, review hồ sơ trùng; yêu cầu xem/xác minh trước khi tiếp tục; chứng minh không tự merge, candidate còn nguyên và không có patient mới nếu chưa xác nhận. | Có: fixture/login; chỉ tạo thêm patient nếu chủ động xác nhận trong case. |
| B-03 Check-in | Lịch confirmed thuộc marker, chọn qua Reception; HTTP 201, queue number/doctor/room tương ứng và một lượt duy nhất. | Có: fixture, appointment, check-in/queue/audit. |
| B-04 Late 202 | Lịch trễ trên ngưỡng cuối; chọn reschedule và lý do. Xác nhận HTTP 202 `recommendation_recorded`, UI nói chưa check-in, lịch còn confirmed và không có queue/check-in của lịch đó. | Có: fixture và bản ghi đề xuất/audit; không kỳ vọng check-in. |
| B-05 Walk-in/replay/double submit | Dùng patient/doctor riêng, nhấn submit nhanh; xác nhận không tạo lượt trùng. Kiểm tra retry cùng key sau lỗi và replay cùng key trả cùng ID; so sánh trạng thái thực qua DB/API chỉ đọc. Replay bằng API được ghi riêng, không giả làm tương tác UI. | Có: fixture, walk-in/queue/idempotency/audit. |
| B-06 Queue transitions | Với các lượt riêng, call → skip với lý do → readmission tạo số mới cuối hàng và giữ lịch sử; case khác call/withdraw với lý do; kiểm tra operator, thời điểm, lý do. | Có: fixture, check-in/queue/readmission/audit. |
| B-07 Stale | Sau khi có dữ liệu queue thật, chặn riêng request refresh bằng Playwright, xác nhận dữ liệu cũ, cảnh báo stale và mọi thao tác ghi liên quan bị khóa; khôi phục request và xác nhận được mở khóa sau refresh thành công. | Có fixture/login; lỗi refresh là network fault injection trong browser, không phải lỗi thật của API. |
| B-08 Doctor | Hai doctor và lượt riêng: queue chỉ hiện lượt đúng doctor; called → accept qua UI tạo encounter, bác sĩ khác bị từ chối truy cập lượt không thuộc quyền; không dispatch ticket lịch sử. | Có: fixture, walk-in/call/accept/encounter/audit. |
| B-09 Role/IDOR | Tài khoản patient/doctor/receptionist/admin riêng; role denial API và UI, patient chỉ đọc hồ sơ của mình; ID tồn tại nhưng không thuộc quyền bị từ chối, doctor không được đọc dữ liệu ngoài phạm vi chính sách. Đối chiếu status mong đợi theo từng endpoint, không yêu cầu mặc định mọi denial là 403. | Có: fixture user/patient/medical record/quan hệ, login/session; request kiểm tra quyền chỉ đọc. |

Case R-11 no-show, D-03 Phase 1/2 regression và các case không được thực thi thực tế vẫn **NOT RUN**. Không chạy Phase 1/2 integration hoặc Queue Reliability theo yêu cầu. Test API hỗ trợ kiểm tra state/role không được báo là Browser E2E nếu UI chưa thực sự được tương tác.

### Evidence và giới hạn

- Mặc định không lưu screenshot, video, trace, HAR, storage state, network headers/body hoặc credentials; giao diện queue có thể chứa fixture lịch sử. Báo cáo machine-readable chỉ chứa case ID, trạng thái, thời gian, số lượng, mã lỗi đã redacted và marker/hash an toàn; tránh in response body hoặc thông tin bệnh nhân. Không bật trace chỉ vì test fail.
- Nếu cần screenshot/trace để điều tra phải xin approval riêng, chỉ trên dữ liệu synthetic, kiểm soát che thông tin/token và quyền thư mục ngoài repo; giới hạn dung lượng/thời gian lưu và xóa từng artifact theo phê duyệt. Mặc định output tạm trong container; chỉ xuất báo cáo đã redacted sang thư mục operator ngoài repo nếu được cấu hình an toàn; không mount cả repository hay thư mục người dùng.
- Build, preflight runtime, fixture creation và tất cả Browser E2E **chưa chạy**. Chờ phê duyệt runtime riêng trước khi tạo container/frontend UAT, kết nối DB, tạo dữ liệu hoặc chạy browser. Không hứa PASS cho luồng chưa chạy.

### Cập nhật sau phê duyệt — dừng vì hết hạn

- Runtime được `operator-01` phê duyệt đến **2026-11-09T12:30:00+07:00**, kèm xác nhận không có writer khác. Đồng hồ máy sau bước chuẩn bị đã vượt thời hạn; không tạo manifest mới, không chạy preflight DB, không tạo fixture và không chạy browser. Cần phê duyệt có thời hạn mới trước runtime.
- Đã tạo bộ khung riêng `infrastructure/phase3-synthetic/browser-e2e/`: manifest npm/lock pin `@playwright/test` 1.52.0, `pg` 8.16.0, `bcryptjs` 3.0.2; Dockerfiles, cấu hình Nginx listen IP `.14`, cấu hình Playwright, reporter và phần helper preflight. Chưa có file test B-01–B-09; preflight cố ý từ chối chạy vì harness/gate chưa hoàn chỉnh. Không coi bộ khung là runner an toàn để sử dụng.
- `npm install --package-lock-only --ignore-scripts --no-audit --no-fund` exit 0. Build image frontend UAT sau khi sửa đường dẫn context exit 0; image chưa được khởi động hoặc kiểm thử runtime.
- Pull image Playwright chính thức MCR thất bại hai lần (Docker exit 1, EOF). Node 20 Bookworm image chính thức pull thành công; thử build runner từ image này với cùng Playwright 1.52.0 và Chromium do Playwright cài. Build bị chủ động dừng khi nhận thấy approval hết hạn, **không có kết quả build hoàn chỉnh**; không đánh dấu PASS hay FAIL cho image runner. Đây là thay đổi base image so với thiết kế MCR ban đầu, cần đánh giá và xác minh trước khi tiếp tục.
- Source `PatientCreateDialog` gọi `window.crypto.randomUUID()`; URL HTTP theo thiết kế có thể không cung cấp API secure-context này trên Chromium. Đây là **rủi ro tĩnh chưa kiểm thử**, không phải Browser FAIL; không bật cờ bỏ qua chính sách secure context để làm test vượt qua.
- Sau bước chuẩn bị: Browser runner build **INCOMPLETE**, Browser E2E **NOT RUN**, B-01–B-09 **NOT RUN**. Không đổi business logic, container hiện có hay network; không truy cập DB, dữ liệu fixture hoặc `clinic_booking` trong bước sau phê duyệt.

### Cập nhật sau gia hạn đến 14:00

- Người dùng gia hạn runtime đến `2026-11-09T14:00:00+07:00` và xác nhận không có writer khác; chấp thuận image Node Bookworm thay thế MCR. Image runner pin Node digest và Playwright 1.52.0 build exit 0; Chromium 136.0.7103.25 / revision 1169 đã tải trong image. Build thành công không chứng minh E2E PASS.
- Đã tạo frontend UAT riêng `mcs-phase3-browser-frontend`, IP `10.77.29.14`, duy nhất trên `mcs-phase3-net`, không có HostConfig port binding hay published port. Internal `/health` và proxy `/api/specialties` exit 0. Sau đó container UAT tạm đã được dừng và xóa theo đúng container ID; network trở lại ba thành viên synthetic ban đầu. Container hiện có không bị sửa hoặc restart.
- Kiểm tra read-only DB synthetic: tên `mcs_phase3_test_e85634dba7`, OID `16389`, system identifier `7706005511347847202`, role `mcs_phase3_app` không SUPERUSER/CREATEDB/CREATEROLE; không có connection `clinic_booking` trên PostgreSQL synthetic. Quan sát `pg_stat_activity` thấy `mcs_phase3_app` từ API IP `10.77.29.11` vào DB synthetic khi gọi proxy từ frontend UAT.
- Đã chuẩn bị 9 browser specs B-01–B-09; `playwright test --list --reporter=list` trong runner network synthetic exit 0, liệt kê 9 test. Đây chỉ là discovery, không chạy test. Sau khi đổi output sang `/tmp` và cập nhật reporter, image runner được build lại thành công exit 0 (`sha256:499b54683cb168caedfcc8c7e9f2900a2cd62df1537d32d341476e157b0cb567`). Lần kiểm tra fail-closed mới với filesystem read-only, không mount manifest/credentials, exit 1 và báo harness chưa hoàn chỉnh; không còn lỗi ghi `test-results`. Đây chỉ là kiểm tra chốt từ chối mặc định, không xác minh toàn bộ safety gates. Kiểm tra cú pháp JavaScript exit 0; `git diff --check` exit 0 nhưng không bao phủ các file untracked.
- **Chưa chạy Browser E2E; chưa tạo fixture UAT.** Người dùng xác nhận không có hoặc không biết đường dẫn file credentials synthetic ngoài repo. Không đọc `.env`, không trích xuất credentials từ container và không in credentials. Browser E2E **BLOCKED** cho đến khi có cơ chế credentials synthetic được operator cung cấp/phê duyệt an toàn, manifest và phê duyệt runtime mới, cùng preflight và giám sát identity đầy đủ. Không dùng approval/manifest cũ đã stale. B-01–B-09 và UAT runtime đều **NOT RUN**; Phase 3 chưa thể kết luận hoàn thành.

### Chuẩn bị source an toàn sau 14:30

- Đã sửa `browser-e2e/preflight.js`; thêm `approval-policy.js`, `tests/approval-policy.test.js`, `manifest.template.json` và `README.md` trong cùng thư mục. Credentials chỉ được thiết kế để đọc từ file operator cố định ngoài repository, mount read-only; không lấy từ `.env`, biến môi trường hay cấu hình container. Chưa có file credentials thật hoặc mount thật để xác minh cơ chế này.
- Policy kiểm tra trạng thái, operator, thời gian/expiry, URL, ID theo định dạng, DB identity và các attestation; helper DB có kiểm tra identity, role và một tập quyền bảng/sequence bằng truy vấn chỉ đọc. **PARTIAL**: attestation chỉ là lời khai, không chứng minh container/network thực tế; truy vấn quyền chưa được chạy và không đảm bảo mọi thao tác ghi được phép.
- `node --test tests/approval-policy.test.js` exit 0: 6 tests, 6 pass, 0 fail, 0 skipped. Kiểm tra cú pháp JavaScript và JSON template exit 0; kiểm tra whitespace các file mới exit 0; `git diff --check` exit 0 nhưng không bao phủ file untracked. Đây là test offline cho policy và chốt chặn, không phải Browser E2E.
- **BLOCKED**: chưa triển khai verifier/giám sát topology và identity từ phía operator; chưa xác minh API–DB và frontend–API liên tục; chưa review/kiểm chứng đầy đủ fixture, guard và cơ chế mount thực tế. Global setup tiếp tục từ chối mọi runtime. Không rebuild image, chạy Docker, kết nối DB/API, chạy browser hoặc tạo fixture trong lượt chuẩn bị source này. Không yêu cầu phê duyệt runtime cho đến khi các gate còn thiếu có bằng chứng đạt.

### Cập nhật source fail-closed

- Thêm `operator-topology.js`, `topology.template.json`, `tests/operator-topology.test.js`: verifier host-side đọc Docker inspect theo các trường chọn lọc, đối chiếu ID/image, mạng internal và membership, IP, binding port và mount runner. Mẫu identity để trống; verifier không tự phê duyệt. Đây chỉ là snapshot; chưa chạy với Docker thật và chưa có giám sát dừng ghi khi topology đổi. Cấu hình binding loopback trước đây của frontend hiện có sẽ bị từ chối, kể cả khi binding không hoạt động; không tự sửa container.
- Thêm `fixture-policy.js`, `tests/fixture-policy.test.js`; `fixtures.js` không còn đưa PostgreSQL client thô cho test, thao tác medical record kiểm tra ID thuộc fixture và marker, các test dùng helper chuyên biệt. SQL, route guard và bảo vệ dữ liệu lịch sử chưa được xác minh runtime; không coi đây là bảo đảm hoàn chỉnh. Đường kết nối fixture DB trực tiếp cũng được chặn vô điều kiện, ngoài chốt global setup.
- **BLOCKED**: bằng chứng runtime API–DB, frontend–API, giám sát identity liên tục và cưỡng chế dừng ghi; kiểm tra mount credentials thật bao gồm nguồn ngoài repository/quyền file; xác minh SQL fixture và quyền ghi thực tế. Không thể kết luận từ manifest, cấu hình source hoặc snapshot giả lập. Chưa yêu cầu approval runtime B-01–B-09 vì gate chưa hoàn tất.
- `node --test tests/approval-policy.test.js tests/operator-topology.test.js tests/fixture-policy.test.js` exit 0: 13 tests, 13 pass, 0 fail, 0 skipped; chỉ dùng dữ liệu giả lập và chốt fail-closed. Kiểm tra cú pháp JavaScript, JSON template và whitespace các file đã sửa exit 0; `git diff --check` exit 0 nhưng không bao phủ file untracked.
- Không chạy Docker verifier, kết nối DB/API, browser, fixture, migration hoặc thay đổi network trong lượt này. Browser E2E và B-01–B-09 vẫn NOT RUN.

### Rà soát harness và bằng chứng operator

- Verifier topology đã từ chối port metadata bị thiếu, `PublishAllPorts`, network mode không khớp và IPv6 không được xác minh. Đây là logic kiểm tra snapshot với dữ liệu giả lập, chưa kiểm tra Docker thật hay giám sát liên tục.
- Credential loader yêu cầu owner khớp effective UID, regular file, mode hạn chế và mount read-only; test metadata là giả lập, chưa kiểm tra file/mount operator thực tế. Không đọc `.env` hay credentials.
- `createMedicalRecord` dùng transaction, kiểm tra trước commit và rollback khi lỗi; test với DB giả. Các fixture nhiều câu lệnh khác vẫn autocommit, có thể để lại dữ liệu một phần. Mất kết nối lúc COMMIT có kết quả không chắc chắn. Quyền bảng của role không giới hạn theo marker, API ghi bằng transaction khác; chưa có bằng chứng ngăn ghi lịch sử ở tầng DB.
- Đường bypass chưa loại trừ: cấu hình Playwright khác có thể bỏ global setup; code bất kỳ có thể tạo kết nối `pg` trực tiếp; page route không bảo vệ popup, APIRequestContext, process khác hoặc việc thay route. `verifiedDatabase()` và global setup vẫn từ chối vô điều kiện; không coi đây là sandbox.
- Runbook browser mô tả quy trình operator-side chỉ đọc và bằng chứng độc lập cần có: Docker daemon/identity, metadata mount, identity/quyền DB synthetic, proxy thực tế và request tương quan frontend → API → PostgreSQL backend. Chưa có cơ chế correlation nonce/PID hoặc supervisor chặn ghi khi evidence mất/hết hạn; các gate này vẫn **BLOCKED**. Từ chối toàn bộ runtime, không biến attestation tự khai thành bằng chứng.
- `node --test` cho bốn file policy/topology/fixture/transaction exit 0: 18 tests, 18 pass, 0 fail, 0 skipped; kiểm tra cú pháp JavaScript, JSON, whitespace và `git diff --check` exit 0 (Git không bao phủ untracked). Test âm chỉ chứng minh các nhánh offline đã thực thi; không chứng minh mọi tình huống thực tế.
- Không chạy Docker verifier, không kết nối DB/API, không tạo fixture, không chạy browser hoặc thay đổi network. B-01–B-09 NOT RUN; không tuyên bố Security hoặc Browser E2E PASS và chưa yêu cầu phê duyệt runtime.

### Thiết kế lại Browser E2E theo phân tách quyền

- **Source/config PARTIAL:** runner fixture và global setup từ chối runtime, không còn import PostgreSQL hoặc đọc DB credentials. Dockerfile chỉ copy các file runner cần thiết; `package.json`/lock đã loại `pg` và `bcryptjs` bằng `npm install --package-lock-only --ignore-scripts --offline --no-audit --no-fund` exit 0. Code cũ được giữ thành `fixtures.legacy.txt` và `preflight.legacy.txt`, không nằm trong image runner theo Dockerfile mới. Image cũ và `node_modules` cục bộ chưa được thay đổi; chưa build image mới.
- Thiết kế ba network nội bộ và DB E2E riêng trong `browser-e2e/redesign/README.md` và template JSON **không thực thi**. Template không tạo network và không chứng minh cách ly; các rule egress và listener phải được hiện thực/kiểm chứng trên Docker thực tế. Single-network verifier và manifest cũ không áp dụng cho thiết kế mới.
- **BLOCKED:** chưa triển khai seed CLI riêng, API config/DB role giới hạn, fixture adapter cho các spec, supervisor thực tế, correlation frontend–API–DB, chặn ghi khi mất evidence hoặc cấu hình deployment. Không có kiểm thử thực tế sai DB/API/credentials với thiết kế mới. Các spec vẫn gọi phương thức fixture cũ và không thể chạy với fixture chặn hiện tại.
- Kiểm tra offline 22 tests: 22 pass, 0 fail, 0 skipped; gồm test mô hình network, lockfile, chốt từ chối và test legacy. Các test legacy cho manifest/credentials/topology chỉ là test code cũ, không chứng minh gate của thiết kế mới. Kiểm tra cú pháp JavaScript/JSON, whitespace và `git diff --check` exit 0 (Git không bao phủ untracked).
- Không chạy Docker verifier/build, không kết nối DB/API, không tạo DB hoặc fixture, không chạy browser, không thay đổi Docker network hay dữ liệu. Runtime verification và B-01–B-09 **NOT RUN**; không yêu cầu phê duyệt runtime khi thiết kế chưa hoàn chỉnh.

### Redesign: tiếp tục chuẩn bị source

- Đã vô hiệu hóa entry point của `operator-topology.js` single-network; pure policy còn lại chỉ phục vụ test legacy, không được dùng cấp phép. Thêm `redesign/seed-cli.js` và `redesign/supervisor.js` dạng stub từ chối vô điều kiện, không kết nối hoặc ghi; chưa phải seed CLI hay supervisor hoàn chỉnh. Seed stub chỉ kiểm tra case ID/marker, không đọc credentials hoặc tạo dữ liệu.
- Reporter giới hạn đầu ra case B-01–B-09, trạng thái và thời gian theo allowlist; không ghi title/error tùy ý. Chưa có collector tổng hợp hoặc evidence runtime.
- Chỉ chạy test redesign: `node --test tests/boundary-policy.test.js tests/runner-boundary.test.js tests/redesign-safety.test.js` exit 0, 9 tests pass, 0 fail/skipped. Phạm vi: mô hình topology, runner source/lockfile, stub chặn và lọc reporter. Test không chứng minh gate hoạt động khi có DB/API thật hoặc write adapter; test legacy không được tính. `npm install --package-lock-only --dry-run --ignore-scripts --offline --no-audit --no-fund` exit 0; syntax JS/JSON, whitespace và `git diff --check` exit 0 (untracked kiểm tra riêng). Chưa chạy lint/typecheck cho harness.
- **SOURCE/CONFIG NOT READY:** chưa có seed transaction/identity thực, giới hạn API role, cấu hình deployment/network enforcement, fixture adapter chuyển B-01–B-09, supervisor/evidence có chữ ký và chặn ghi, cũng như negative test chứng minh gate thực sự ngăn writer. Evidence tự khai không thể thay bằng bằng chứng độc lập. Docker build, runtime, Browser E2E NOT RUN; không xin approval runtime. Không chạy Docker, kết nối DB/API, đọc `.env`, tạo DB/fixture hoặc thay đổi network trong lượt này.

### Seed và identity: prototype offline

- Thêm `redesign/seed-engine.js` và `tests/seed-engine.test.js`. Prototype dùng adapter giả, kiểm tra namespace E2E riêng, target name/OID/system ID/IP/port/role, credentials, approval gắn deployment/case/marker và xác minh approval qua callback; kiểm tra lại identity/approval trong transaction trước write và commit. Kết quả chỉ gồm case ID, marker và ID fixture. Contract và giới hạn được ghi trong `redesign/README.md`.
- Kiểm tra âm bằng mock: sai DB/namespace/role/credentials, approval thiếu/hết hạn/sai hoặc xác minh thất bại, identity sai trước write, identity/approval mất sau BEGIN đều không gọi mock writer; lỗi giữa transaction gọi rollback và không commit. Lỗi rollback được báo riêng; lỗi COMMIT có kết quả không xác định, không tự retry. Đây không chứng minh tính nguyên tử SQL thật hay bảo vệ kết nối trước identity check.
- `node --test tests/seed-engine.test.js tests/boundary-policy.test.js tests/runner-boundary.test.js tests/redesign-safety.test.js` exit 0: 16 tests, 16 pass, 0 fail/skipped; syntax prototype exit 0. `git diff --check` exit 0 nhưng không bao phủ untracked; whitespace các file prototype được kiểm tra riêng.
- **Giai đoạn seed chưa hoàn tất**: CLI vẫn chặn vô điều kiện; prototype chưa được nối tới SQL/adapter DB, nguồn approval/deployment độc lập hoặc transport credentials an toàn. Không thể chuyển sang triển khai adapter fixture/API role dựa trên contract giả như thể seed đã sẵn sàng; supervisor vẫn chặn, chưa có gate runtime. Không chạy Docker, seed, DB/API, migration hoặc Browser E2E; SOURCE/CONFIG NOT READY, không yêu cầu runtime approval.

### Seed: adapter và đối soát offline

- Thêm `redesign/postgres-session.js` và SQL nguồn `seed-ledger.sql`: adapter nhận client từ bên ngoài, có truy vấn identity, transaction, đặt run ID/marker duy nhất và đối soát. CLI vẫn chặn; không có client factory, fixture SQL hoặc kết nối adapter. SQL ledger chưa được thực thi hoặc provision; không có dữ liệu seed.
- Thêm `redesign/approval-verifier.js`: xác minh chữ ký Ed25519 và đối chiếu scope, operator, expiry, fence, identity DB/API/frontend/topology với callback evidence. Callback trong test là giả; chưa có nguồn evidence/thu hồi thực được xác thực, credentials provider, fencing atomically với COMMIT hoặc deployment verifier. Kiểm tra ngay trước COMMIT vẫn có race; không coi đây là authorization runtime.
- Đối soát trên kết nối mới chỉ là thiết kế, phải xác minh DB và approval độc lập trước khi gọi. Exact ledger row chỉ chứng minh commit fixture khi reservation và toàn bộ fixture SQL thực sự cùng transaction; chưa được nối nên chưa chứng minh. Không thấy row là INDETERMINATE, không tự retry; lỗi COMMIT không retry. Adapter không tự xác thực identity trước đối soát.
- Test redesign offline: 24 tests pass, 0 fail/skipped; PostgreSQL client, evidence và writer đều giả. Lần chạy đầu của hai nhóm test từng thất bại do sai kỳ vọng message và xử lý Node public KeyObject; đã sửa rồi chạy lại thành công. Syntax, whitespace và `git diff --check` exit 0; Git không bao phủ untracked. Không thực thi SQL, PostgreSQL, Docker, migration, seed hoặc Browser E2E.
- **Seed CLI SOURCE INCOMPLETE**: CLI còn stub, thiếu driver/package riêng, credentials provider, DB client factory, fixture SQL, integration với approval và verifier deployment độc lập. PostgreSQL runtime NOT RUN; atomicity, identity thực và approval/deployment identity thực NOT VERIFIED. Không chuyển sang API role/config hoặc fixture adapter.

### Seed fencing và credentials: source chưa tích hợp

- Thêm package riêng `redesign/seed-package` pin `pg` 8.16.0, lockfile tạo và kiểm tra offline exit 0; không thêm driver vào runner. Provider đọc file operator cố định với kiểm tra mount/owner/mode và envelope role/deployment/expiry; chưa được nối vào CLI hoặc kiểm tra mount thật.
- Thêm `fencing-prototype.js`, mở rộng SQL nguồn ledger với fence row. Thiết kế `FOR UPDATE` giả định revoke cập nhật cùng row và version tăng đơn điệu; chưa có authority/grants, ràng buộc tăng version, tích hợp transaction hoặc kiểm thử concurrency PostgreSQL. Revoke chỉ linearize khi DB update commit; kiểm tra clock trước COMMIT không bảo đảm chưa hết hạn lúc COMMIT hoàn tất. CLI vẫn chặn, không coi prototype là gate thực.
- Đối soát hiện chỉ có COMMITTED/CONFLICT/INDETERMINATE với client giả; NOT_COMMITTED chưa được triển khai vì chưa có bằng chứng authoritative primary và transaction cũ đã kết thúc. Không retry COMMIT không xác định. Fixture SQL và đường CLI thực chưa hoàn thiện.
- Offline tests redesign exit 0: 30 pass/0 fail/0 skipped, gồm 6 test mới fencing/credentials và 24 test redesign trước đó; không dùng test legacy. Kiểm tra cú pháp JS/JSON, lockfile offline, whitespace, `git diff --check` exit 0; diff Git không bao phủ untracked. Chưa có lint/typecheck harness được cấu hình. Test mô phỏng không chứng minh race/concurrency thực.
- **SOURCE INCOMPLETE**: CLI vẫn stub; provider, approval verifier, PostgreSQL session và fencing chưa nối vào đường thực thi, chưa có client factory/fixture writer, evidence độc lập và bảo đảm expiry tại COMMIT. Không chạy Docker build/runtime, SQL, DB/API, seed, migration hoặc Browser E2E; runtime, atomicity và identity thực NOT VERIFIED.

### Seed fencing: khóa transaction và đối soát theo identity

- `postgres-session.js` nay chỉ cho khóa fencing trong transaction active; ledger nguồn thêm DB/deployment digest và đối chiếu khi reconcile. COMMIT chỉ coi thành công khi driver xác nhận command `COMMIT`; `ROLLBACK` hoặc acknowledgement thiếu không được coi là commit thành công. Ledger SQL chưa thực thi; digest trong ledger không thay thế evidence độc lập.
- Thêm `tests/fencing-order.test.js`: mô phỏng revoke trước writer, revoke chờ writer đã khóa và hai writer tuần tự. Đây là mô hình JavaScript, không phải test đồng thời PostgreSQL. Revoke có hiệu lực khi update row commit, không phải lúc yêu cầu; nếu writer giữ lock trước thì revoke phải chờ.
- Bổ sung `seed-package/eslint.config.js` cho kiểm tra `no-undef`, `no-unused-vars`, `no-constant-condition`; dùng ESLint có sẵn của frontend, lint các source seed exit 0. Syntax JS exit 0, lockfile seed offline dry-run exit 0, whitespace các file thay đổi và `git diff --check` exit 0 (Git không kiểm tra untracked). Chưa có cấu hình typecheck cho package JS.
- Test redesign offline: 36 pass/0 fail/0 skipped; 6 test mới trong lượt này (3 mô phỏng thứ tự, 3 session: lock transaction, kết quả COMMIT và lỗi query đối soát), 30 test trước đó. Chỉ client/evidence giả; không chứng minh real concurrency, atomicity hoặc production CLI.
- **SOURCE INCOMPLETE:** CLI vẫn stub; chưa nối client factory/provider/approval/session/engine, thiếu fixture SQL và quyền DB không thể bypass fence, authority/thu hồi thực, deployment evidence và NOT_COMMITTED có chứng cứ. `SELECT FOR UPDATE` cần quyền phù hợp nên không thể chỉ giả định writer không tự sửa fence. `COMMITTED` từ adapter chỉ có ý nghĩa khi target xác minh và fixture/ledger cùng transaction. Chưa có kiểm thử PostgreSQL, Docker/build, DB/API hoặc Browser E2E; không seed, migration, đọc `.env` hay thay đổi network.
