# Phase 3 synthetic ACL requirements — source inventory

Status: **PARTIAL / NOT READY**. This is an observed minimum for the cited
paths, not an exhaustive allowlist, grant instruction, production permission
policy, or proof of effective privileges. The transaction-only
`clinic_txn_runtime` script is not an API/worker role specification. A shared
API database login also means application-role restrictions are not by
themselves PostgreSQL role restrictions. Determine actual deployment role
separation, column privileges, triggers, foreign keys, sequences, RLS,
function EXECUTE and transitive paths before approval.

S/I/U/D mean SELECT/INSERT/UPDATE/DELETE in code, not verified grants. `?`
means not fully traced; absence of a letter must not be treated as proof that
the operation is unnecessary. `FOR UPDATE` also needs appropriate PostgreSQL
UPDATE privilege. Inserts using sequence defaults need appropriate sequence
privileges; verify the actual defaults and grants rather than assuming names.

| Module | Observed runtime requirements | Function / unresolved paths | Source evidence |
|---|---|---|---|
| Auth and refresh | `users` S/I/U; `patients` S/I; `email_verification_tokens` and `phone_otp_codes` S/I/U; `auth_refresh_sessions` S/I/U; D ? | Authenticated requests also read users/session; notification dependencies ? | [AuthController](../backend/src/Controller/Api/AuthController.php), [AppController](../backend/src/Controller/AppController.php) |
| Reception and intake | `patients` S/I/U; `appointments`, `check_ins`, `queue_entries`, `queue_daily_sequences`, `clinic_operation_idempotency` S/I/U; `queue_entry_events` I; `doctors`, schedules and settings S; D ? | `lock_doctor_for_clinic_operation(bigint)` EXECUTE for paths calling it; audit and other dependencies below | [ClinicOperationsService](../backend/src/Service/ClinicOperationsService.php), [PatientSearchService](../backend/src/Service/PatientSearchService.php) |
| Doctor queue/encounter | `queue_entries`, `check_ins`, `appointments`, `encounters` S/I/U as applicable; `queue_entry_events` I; schedule/doctor S; D ? | Same lock function in paths calling it; `pg_advisory_xact_lock`/`hashtextextended` used by code; effective EXECUTE must be verified | [ClinicOperationsService](../backend/src/Service/ClinicOperationsService.php), [DoctorEmploymentLock](../backend/src/Service/DoctorEmploymentLock.php) |
| Medical records | `medical_records` S/I/U; `prescriptions`, `prescription_items` S/I; `encounters`, `check_ins`, `appointments`, `patients`, `doctors`, `medications`, `admin_clinical_record_grants`, `medical_record_addenda` S; D and other paths ? | Row locking and audit may require additional rights | [MedicalRecordsController](../backend/src/Controller/Api/MedicalRecordsController.php), [ClinicOperationsService](../backend/src/Service/ClinicOperationsService.php) |
| Appointments/transfer | `appointments` S/I/U; `appointment_slot_holds` S/I/D; doctors, schedules, exceptions, waitlist S; other writes and D ? | Advisory locking; triggers/constraint functions and all transitive table privileges require review | [AppointmentService](../backend/src/Service/AppointmentService.php) |
| Chat history | `chat_conversations` S/I/U; `chat_messages` S/I; patients S; D ? | Ownership and retrieval need independent API-role checks | [ChatAiService](../backend/src/Service/ChatAiService.php) |
| Chat quota/reservation | `ai_usage_quota`, `ai_usage_reservations`, `chat_request_idempotency` S/I/U; D ? | Crash/unknown reconciliation privilege and ownership are not specified | [ChatAiService](../backend/src/Service/ChatAiService.php), [v28](../database/migrations/schema_v28_chat_ai_idempotency_reservations.sql) |
| Articles/knowledge | `articles` S for Chat retrieval; article doctor/admin paths S/I/U/D; `chat_knowledge` S for retrieval and S/I/U/D for admin | `unaccent`, `to_tsvector`, `to_tsquery` and `ts_rank` are called by retrieval; resolve effective EXECUTE and extension ownership | [ChatAiService](../backend/src/Service/ChatAiService.php), [admin knowledge](../backend/src/Controller/Api/Admin/ChatKnowledgeController.php), [doctor articles](../backend/src/Controller/Api/Doctor/ArticlesController.php), [admin articles](../backend/src/Controller/Api/Admin/ArticlesController.php) |
| Audit | `audit_logs` I for audit writer; SELECT required by some readers/tests; U/D must not be assumed | Trigger and audit-connection privileges, separate reader role and metadata visibility ? | [TransactionalAuditWriter](../backend/src/Service/TransactionalAuditWriter.php), [grant script](../infrastructure/phase3-postgres-operator/grant-runtime-access.psql) |
| Queue/jobs | `queued_jobs`, `queued_job_attempts` S/I/U; remaining attempt-event and notification dependencies ?; D ? | Worker and notification-audit connections may differ; determine effective roles and trigger/sequence requirements | [QueueService](../backend/src/Service/QueueService.php) |

## Migration and denied privileges

The prepared synthetic model uses a NOLOGIN `schema_owner`; a separate
NOINHERIT `migration_operator` may explicitly SET ROLE to that owner for
reviewed baseline DDL and data-dependent migrations. v26 assigns ownership of
`public.lock_doctor_for_clinic_operation(bigint)` to `schema_owner`, revokes
PUBLIC access and grants `clinic_txn_runtime` EXECUTE. Those roles must exist
before applying v26. See [v26](../database/migrations/schema_v26_doctor_row_lock_function.sql)
and [operator runbook](../PHASE_3_POSTGRES_OPERATOR_RUNBOOK.md). Migration
operations are not runtime permissions, and source SQL does not prove grants
were applied.

For any proposed runtime role, deny ownership, membership in migration/owner
roles, schema CREATE, DDL, TRUNCATE, unrelated database access and broad
sequence access unless a separately reviewed necessity is established.
Per-module UPDATE/DELETE denials require a role-specific matrix: notably
`chat_knowledge` DELETE and article DELETE are implemented admin operations,
and appointment-hold DELETE is used by the service, so an unconditional
no-DELETE policy for a shared API role conflicts with source.

## Required tests and outstanding decisions

1. Offline: compare reviewed role contract, migration ordering and explicit
   grants/verification lists; reject drift and do not treat source text as
   effective privileges.
2. Separately approved synthetic PostgreSQL: prove required operations succeed
   under each actual login; prove forbidden SELECT/I/U/D, sequence operations,
   DDL, TRUNCATE, ownership, role escalation and function EXECUTE are denied.
   Verify inherited/PUBLIC/column privileges, RLS, triggers and catalog
   visibility independently. Exercise auth/refresh, Chat retrieval including
   articles, quota, queue worker and negative cross-role clinical access.
3. Decide whether API, worker, audit reader and transaction-test logins are
   separate; complete every `?` and establish exact column/sequence/function
   grants. Current transaction grant/verification scripts include Chat and
   stamp SELECT but do not establish an API role; they do not list
   `auth_refresh_sessions` or `articles`. No ACL has been applied or verified
   by this document.
