# MCS Phase 3 — Comprehensive Consistency Audit

**Audit date:** 2026-11-20
**Phase:** A — read-only source audit; B — remediation plan
**Decision:** **PARTIAL / NOT READY**. No source was changed and no new test, static check, service, API, database, migration, seed, or browser command was run in this audit.

## Executive summary

The audit traced the current working-tree implementation across CakePHP controllers/services, PostgreSQL SQL definitions, audit/notification paths, and the React API/auth clients. Important integrity mechanisms exist: booking idempotency and overlap triggers (v17), notification deduplication (v18), clinic queue ownership and lifecycle constraints (v23), clinic-operation idempotency (v23–v27), and explicit transaction audit writers in several newer paths.

The source audit nevertheless found transaction/audit and replay inconsistencies requiring controlled remediation. Highest priority:

1. CakePHP's generic `Connection::transactional()` ignores the boolean returned by `commit()`, so a false commit result can be returned as success without an explicit unknown-outcome response.
2. The legacy doctor dispatch endpoint invents a fresh idempotency key when a client omits one; retrying after a lost response can execute a different queue dispatch.
3. Doctor deactivation is committed before its audit write; doctor edit persists the doctor and profile in separate transactions.
4. Email and OTP verification consume their one-time code before saving the corresponding user verification state.

Other verified source-level gaps include admin rescheduling being blocked by the patient-facing booking switch, SMTP work while holding an appointment lock/transaction, runtime queue-schema DDL, and a non-atomic AI quota check/update. None of the database-dependent consequences, concurrent outcomes, or external provider behavior was tested here.

## Scope and evidence rules

Reviewed:

- Authentication, JWT/session/verification paths and frontend session client.
- Appointment booking, cancellation/rescheduling, doctor transfer, schedules, waitlist and related idempotency/locking SQL.
- Reception check-in/walk-in, queue transitions, encounter lifecycle, clinical records/publishing and dispensing paths.
- Audit writers, notification queue/worker and frontend API/state/retry integration.
- Ordered schema setup, schema manifest and migrations through v27.
- Chatbot request/quota path and available relevant unit-test definitions.

The worktree already contained extensive modified and untracked source, test, migration and documentation files. Findings refer to that working-tree snapshot, not an asserted clean branch or a known release. No changes were reverted or overwritten. No `.env`, credentials, tokens, user data, protected Phase 3 database/container/volume, or live service was inspected or used. No database state, migration application, or actual schema catalog was verified.

Prior verification documents in `docs/` contain historical results; they are not rerun evidence for this audit. Current Git status also shows a large existing worktree. No claim is made that the runtime deployment matches the inspected files.

## Findings

### F-01 — Transaction wrapper can report success when commit returns false

- **Severity:** P1 — transaction outcome / persisted-state ambiguity.
- **Evidence:** Vendored CakePHP 5.4.1 `Connection::transactional()` invokes `$this->commit()` and discards its return value: [`Connection.php:713-736`](../../backend/vendor/cakephp/cakephp/src/Database/Connection.php). `Connection::commit()` returns `bool` and propagates the driver's result: [`Connection.php:516-541`](../../backend/vendor/cakephp/cakephp/src/Database/Connection.php).
- **Affected flow:** Every path using Cake's generic `transactional()` wrapper, including booking, queue/idempotency mutations, authentication, and several audit/mutation controllers.
- **Cause and consequence:** A false driver commit result is not surfaced by the wrapper; the callback's success value can be returned even though the caller has no confirmed commit outcome. Callers may therefore send a success-shaped response without distinguishing committed from uncertain state. This is a source-level framework behavior; occurrence with the current PostgreSQL driver/network was **not verified**.
- **Related files:** `AppointmentService.php`, `ClinicOperationsService.php`, `AuthController.php`, schedule and admin controllers, and the vendored Cake connection implementation.
- **Proposed remediation:** Before broad changes, define a shared transaction outcome policy that checks begin/commit/rollback results and connection/driver state, preserves ownership of transactions, and returns an explicit unknown outcome when commit cannot be confirmed. Migrate high-risk mutation paths first; do not retry an uncertain write automatically.
- **Tests required:** Offline mocked driver/connection tests for begin false, callback exception, rollback confirmed/unknown, commit false, and commit exception; followed by narrowly scoped synthetic PostgreSQL fault-injection tests. Existing transaction tests for individual features do not prove this generic wrapper behavior.

### F-02 — Doctor lifecycle audit and profile update do not share the business transaction

- **Severity:** P1 — audit integrity and partial administrative update.
- **Evidence:** Doctor creation logs with ordinary `AuditLogger::log()` inside the transaction callback: [`DoctorsController.php:62-101`](../../backend/src/Controller/Api/Admin/DoctorsController.php). Deactivation commits the employment-status change, then writes its audit afterward: [`DoctorsController.php:139-153`](../../backend/src/Controller/Api/Admin/DoctorsController.php). Edit commits the `Doctors` update before it separately reads/saves `DoctorProfiles`; the profile write is outside the first transaction and no edit audit appears in the action: [`DoctorsController.php:112-137`](../../backend/src/Controller/Api/Admin/DoctorsController.php).
- **Affected flow:** Admin doctor creation, profile/employment edits, and deactivation; deactivation also coordinates with appointment transfers through `DoctorEmploymentLock`.
- **Cause and consequence:** A failed post-commit deactivation audit can leave the doctor inactive while the request fails and the action lacks its audit. A profile save failure after the doctor row commit leaves a mixed update. Creation's ordinary logger uses a separately located table rather than explicitly asserting the business connection, so atomicity depends on the default-table connection configuration.
- **Related files:** `DoctorsController.php`, `AuditLogger.php`, `TransactionalAuditWriter.php`, `DoctorEmploymentLock.php`, `AppointmentService.php`, doctor-management UI/tests.
- **Proposed remediation:** Put doctor and profile edits plus transactional audit in one owned transaction; use `AuditLogger::forTransaction($connection)` for create/edit/deactivate and log only actual changed fields. Preserve the employment lock ordering.
- **Tests required:** Mock tests for exact same connection, audit failure rollback, profile-save failure rollback, no audit on rejected/no-op update as policy specifies, plus approved synthetic DB tests for deactivation/transfer serialization.

### F-03 — Legacy doctor dispatch invents a new idempotency key

- **Severity:** P1 — duplicate/wrong queue transition on lost-response retry.
- **Evidence:** The legacy dispatch action creates a random key when `Idempotency-Key` is absent: [`AppointmentsController.php:125-143`](../../backend/src/Controller/Api/AppointmentsController.php). The doctor Clinic Operations dispatch endpoint rejects a missing key: [`ClinicOperationsController.php:203-220`](../../backend/src/Controller/Api/Doctor/ClinicOperationsController.php).
- **Affected flow:** Doctor dispatch/accept through the legacy `/doctor/queue/dispatch` route.
- **Cause and consequence:** A client retry without a stable key is a new operation. If the first response was lost, retry may dispatch a different queue entry or fail based on the changed queue state rather than replay the original encounter.
- **Related files:** `AppointmentsController.php`, `Doctor/ClinicOperationsController.php`, `ClinicOperationsService.php`, doctor queue frontend callers and idempotency migration/tests.
- **Proposed remediation:** Require a caller-supplied key on the legacy route, matching the Clinic Operations contract; never manufacture a per-request random replacement for a replayable mutation.
- **Tests required:** Missing key returns the documented validation status; same key/same request replays the same encounter; key reuse with a different payload is rejected; lost-response retry does not accept a second patient. Verify on approved synthetic PostgreSQL for true concurrency.

### F-04 — Email delivery executes while an appointment transaction/row lock is held

- **Severity:** P2 — lock duration and worker reliability.
- **Evidence:** Appointment-email processing starts a transaction and locks the appointment at [`QueueService.php:409-425`](../../backend/src/Service/QueueService.php); SMTP sending occurs before the transaction callback completes at [`QueueService.php:439-455`](../../backend/src/Service/QueueService.php).
- **Affected flow:** Worker delivery of appointment confirmation/cancellation/reschedule/reminder messages and concurrent appointment mutations.
- **Cause and consequence:** Provider/network latency extends the database transaction and appointment lock. A timeout or ambiguous SMTP acceptance also complicates the relation between provider side effects and database attempt state.
- **Related files:** `QueueService.php`, `ObservedSmtpTransport.php`, appointment update/outbox paths, queue-attempt schema v20/v21.
- **Proposed remediation:** Keep network I/O outside the appointment-row transaction while preserving a safely recorded attempt/lease and the existing ambiguous-delivery reconciliation policy. Do not retry SMTP automatically based only on client timeout.
- **Tests required:** Mock slow, rejected, accepted, and ambiguous SMTP outcomes; assert lock/transaction is not held during provider I/O and attempt state remains recoverable. Confirm with isolated worker/PostgreSQL tests only after approval.

### F-05 — Email/phone verification consumes one-time code before user update

- **Severity:** P2 — account verification can become unrecoverable after persistence failure.
- **Evidence:** Email code is marked used and saved before `Users.email_verified_at`: [`AuthController.php:187-193`](../../backend/src/Controller/Api/AuthController.php). OTP is likewise marked used before `Users.phone_verified_at`: [`AuthController.php:278-284`](../../backend/src/Controller/Api/AuthController.php).
- **Affected flow:** Email registration verification and phone OTP verification.
- **Cause and consequence:** If the user save fails after token/OTP consumption, the account remains unverified but that valid code cannot be retried.
- **Related files:** `AuthController.php`, verification/OTP tables and schema, frontend verification forms.
- **Proposed remediation:** Lock and consume the verification record and update the user in one transaction on the same connection. Keep invalid-attempt counting semantics explicit.
- **Tests required:** Inject user-save failure and assert code remains usable; successful verification consumes it once; concurrent verification does not produce inconsistent state.

### F-06 — Admin reschedule is disabled when patient online booking is disabled

- **Severity:** P2 — staff cannot perform an operational correction.
- **Evidence:** The API allows both patient and admin for reschedule: [`AppointmentsController.php:390-405`](../../backend/src/Controller/Api/AppointmentsController.php). The shared service unconditionally rejects when `allow_online_booking` is false: [`AppointmentService.php:1215-1225`](../../backend/src/Service/AppointmentService.php); the controller maps this to HTTP 503 at [`AppointmentsController.php:425-438`](../../backend/src/Controller/Api/AppointmentsController.php).
- **Affected flow:** Admin appointment rescheduling during a temporary online-booking suspension.
- **Cause and consequence:** A patient-facing availability switch is applied to an internal admin action, so staff cannot reschedule an existing appointment.
- **Related files:** `AppointmentService.php`, `AppointmentsController.php`, admin appointment UI and service/controller tests.
- **Proposed remediation:** Apply the online-booking restriction only to patient-initiated booking/reschedule operations, unless business policy explicitly intends to block admin corrections too.
- **Tests required:** With online booking disabled, admin reschedule succeeds under other valid constraints while patient reschedule remains rejected; verify error response contract.

### F-07 — Queue schema is created/altered at runtime as well as by migrations

- **Severity:** P2 — deployment privilege, schema drift and request-path DDL.
- **Evidence:** `QueueService::ensureSchema()` issues `CREATE TABLE`, `CREATE INDEX`, and `ALTER TABLE` statements: [`QueueService.php:26-108`](../../backend/src/Service/QueueService.php). It is called from enqueue/process methods: [`QueueService.php:111-114`](../../backend/src/Service/QueueService.php), [`QueueService.php:218-221`](../../backend/src/Service/QueueService.php). Queue tables and indexes are also defined/altered by SQL migrations v18, v20 and v21.
- **Affected flow:** Booking/auth notification enqueue and background queue processing.
- **Cause and consequence:** Schema ownership is split between migration and runtime. Normal application traffic may require DDL privileges and execute DDL repeatedly; runtime bootstrap does not declare every migration object (for example the v21 attempt-event index), so schema shape may vary with upgrade history.
- **Related files:** `QueueService.php`, `database/migrations/schema_v8_queue_jobs.sql`, `schema_v18_auth_refresh_and_booking_outbox.sql`, `schema_v20_notification_queue_reliability.sql`, `schema_v21_notification_delivery_reconciliation.sql`, both setup scripts and schema manifest.
- **Proposed remediation:** Make migrations the single schema authority; after approved deployment compatibility is verified, remove runtime DDL and fail explicitly with a useful missing-schema error. No migration or database change is authorized by this audit.
- **Tests required:** Source-level parity test for required queue objects and schema manifest/setup ordering; unit test proving service does not issue DDL; approved fresh and upgrade synthetic DB tests under a least-privilege runtime role.

### F-08 — AI monthly quota check and usage update are not concurrency-safe

- **Severity:** P2 — quota enforcement may be exceeded or successful provider work may not be recorded.
- **Evidence:** `sendMessage()` checks quota before provider invocation at [`ChatAiService.php:117`](../../backend/src/Service/ChatAiService.php); `assertQuotaAvailable()` reads the current row without reserving tokens at [`ChatAiService.php:425-435`](../../backend/src/Service/ChatAiService.php); `recordTokenUsage()` reads, increments in application memory, and saves at [`ChatAiService.php:437-452`](../../backend/src/Service/ChatAiService.php). The schema has a unique `(user_id, year_month)` constraint: [`schema.sql:343-350`](../../database/migrations/schema.sql).
- **Affected flow:** Concurrent patient chatbot requests and AI usage accounting.
- **Cause and consequence:** Parallel requests can all pass the preflight quota check; simultaneous updates can overwrite one another. When no quota row exists, concurrent first requests can race on the unique key after both have already incurred provider work.
- **Related files:** `ChatAiService.php`, `ChatController.php`, `ai_usage_quota` schema, provider adapter/configuration, existing `MedicalKnowledgeBaseTest.php`.
- **Proposed remediation:** Define whether quota is a hard pre-call limit or an accounting threshold. Reserve/charge usage atomically with a conditional database update or row-locked transaction, with a unique-row creation path and explicit reconciliation for provider failures. Do not change policy implicitly.
- **Tests required:** Mock provider-call accounting for failures; concurrent synthetic database test proving quota cannot be exceeded/lost under simultaneous requests; keep emergency-filter behavior separately covered. No live AI provider or real patient data.

## Cross-layer consistency and schema observations

- **Booking:** source includes an idempotency table and unique `(user_id, operation, idempotency_key)` constraint and v17 database overlap/capacity trigger. These establish intended invariants in source, not that any deployed DB has applied them. Test actual replay/hash behavior and simultaneous slot requests only on an approved synthetic DB.
- **Clinic operations:** migration v23 defines unique active check-in constraints, one queue entry per check-in, daily queue number uniqueness, one in-progress encounter per doctor, and actor/transition constraints. v23-v27 extend the idempotency operation set and result snapshot behavior. The manifest orders v27 after v26, but no live schema identity was queried.
- **Notifications:** v18/v20 define dedupe uniqueness; v20/v21 update queued job states and attempt tracking. This reduces duplicate enqueueing but cannot make SMTP exactly once across provider acceptance and process crash.
- **Audit:** `TransactionalAuditWriter` checks the exact connection and active driver transaction. Newer schedule, review, appointment and clinical paths use it in some flows. Other controllers still use ordinary `AuditLogger::log()` inside transactions or after commit; classify each path individually before generalizing.
- **Auth refresh:** `AuthController::refresh()` locks and rotates the refresh-session row inside a transaction, and the frontend has session-generation protections in the current dirty tree. No token replay/concurrent refresh DB test was run here.
- **API/frontend:** the frontend has a shared Axios client, stable idempotency helper, TanStack Query, and numerous mutation/query integrations. A source audit does not establish browser behavior, complete stale-cache invalidation, or server retry behavior. The legacy dispatch key inconsistency is directly source-confirmed.
- **AI:** emergency keyword handling and an offline `MedicalKnowledgeBaseTest` exist, but no AI service/provider/quota tests were found in the enumerated backend tests. Provider timeout, unavailable behavior, RAG quality, and actual quota limits remain unverified.

## Giai đoạn B — controlled remediation plan

No source change is authorized or performed in this phase. The following groups are dependency-ordered and must be approved before implementation.

| Order | Work group | Candidate files | Prerequisite / acceptance |
|---|---|---|---|
| 0 | Establish safe verification boundary | Existing Phase 3 runbooks/guards, `backend/tests/Support/*` (inspect only; do not weaken) | Keep all DB/API integration blocked until an independently approved synthetic target, current manifest/API binding, and persistent cleanup/reconciliation process are demonstrated. |
| 1 | Transaction outcome and atomic audit policy | `backend/src/Controller/AppController.php`, `backend/src/Service/AuditLogger.php`, `TransactionalAuditWriter.php`, selected controllers including `Admin/DoctorsController.php` | Agree a shared begin/commit/rollback unknown-outcome contract first. Add offline driver/failure tests; ensure audit connection is identical to business connection. |
| 2 | Queue dispatch idempotency | `AppointmentsController.php`, `Doctor/ClinicOperationsController.php`, `ClinicOperationsService.php`, doctor queue UI and tests | Require stable client key on every dispatch mutation; prove replay/hash semantics in unit and approved isolated concurrent tests. |
| 3 | Auth verification atomicity | `AuthController.php`, verification/OTP table tests, verification UI contract if affected | Same transaction for code consumption and user verification; invalid-attempt policy unchanged. |
| 4 | Appointment staff policy | `AppointmentService.php`, `AppointmentsController.php`, admin appointment UI/tests | Explicitly separate patient online-booking policy from staff correction policy; verify status mapping and existing slot/ownership rules. |
| 5 | Notification worker lock boundary and schema ownership | `QueueService.php`, queue tests, v18/v20/v21 source references and setup-manifest source tests | Decide delivery attempt/lease semantics before moving SMTP outside the lock. Migrations remain authoritative; verify fresh/upgrade schema and least-privilege role on approved synthetic DB. |
| 6 | AI quota reservation/accounting | `ChatAiService.php`, quota table tests, provider mocks | Product decision on hard quota vs eventual accounting; atomic reservation and provider-failure reconciliation, tested with simultaneous requests on approved synthetic DB. |
| 7 | Cross-layer regression and Phase 3 acceptance | Scoped backend/frontend tests, approved Phase 3 integration and separate Browser UAT | Run only after prior groups pass; separate unit/mock, HTTP integration, PostgreSQL concurrency and Browser E2E evidence. Keep Phase 3 PARTIAL/NOT READY until all required gates pass. |

### Required test matrix for implementation phase

- **Offline/unit/mock:** transaction begin/commit/rollback outcomes; transactional audit rollback; verification code atomicity; idempotency key/hash/replay; API error mapping; frontend query invalidation and no automatic replay of non-idempotent operations; AI quota logic/provider failure.
- **Approved synthetic PostgreSQL:** booking slot collision; dispatch same-key replay and concurrent dispatch; transfer vs deactivation; check-in/walk-in uniqueness; encounter accept/complete/abandon vs medical-record create/publish; audit failure rollback; queue deduplication/lease/reconciliation; auth refresh/verification concurrency; quota reservation.
- **Browser E2E/UAT:** booking and staff reschedule, receptionist intake, doctor dispatch/encounter, record publish/patient visibility, refresh/logout/account switch, duplicate-submit recovery and denied access. Must use only synthetic identities/data and separately approved isolated browser topology.
- **Not accepted as substitutes:** source grep, mocked PDO/ORM tests for PostgreSQL guarantees, a manifest string for actual API–DB binding, a successful frontend build for browser behavior, or a historical test run for current runtime.

## Verification status and conclusion

| Area | Audit result |
|---|---|
| Source audit coverage | Source-traced across the listed backend/frontend/schema flows; this is not proof every endpoint or every role branch was exhaustively reviewed. |
| Confirmed source findings | 8 findings F-01–F-08; no remediation applied. |
| Backend tests | **NOT RUN** by instruction; no test result is claimed. Existing test definitions were inventoried only. |
| Frontend tests/build/lint | **NOT RUN** by instruction. |
| Static checks | **NOT RUN**; this phase produced documentation only. |
| PostgreSQL integration/migrations | **NOT RUN / NOT VERIFIED**; no database, container or volume was accessed. |
| Concurrency | **NOT VERIFIED** against PostgreSQL. Source lock/constraint definitions are not runtime evidence. |
| Notifications/AI provider | **NOT RUN**; no SMTP, AI provider, queue worker or API was started. |
| Phase 3 readiness | **PARTIAL / NOT READY**. Address high-priority transaction/idempotency gaps, then obtain approved isolated PostgreSQL and Browser E2E evidence before proposing READY. |
