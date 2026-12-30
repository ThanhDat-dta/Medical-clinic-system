ADR-QUEUE-CONNECTION-ATOMICITY-001
- Status: ACCEPTED - Architecture Decision
- Date: 2026-12-09
- Scope: Atomic persistence of queued_jobs and queued_job_attempts
- Implementation status: Not authorized

Context

QueueService::auditConnection() copies the default datasource configuration
into a separately named notification_audit configuration when that
configuration is absent. Copying datasource configuration does not establish
that both names resolve to the same connection instance or participate in
the same database transaction.

The inspected production configuration does not explicitly declare a
notification_audit datasource or alias. Runtime inspection resolved default
and notification_audit to distinct connection objects, despite matching
connection configuration. This establishes separate connection objects,
not separate database servers.

Queue operations update queued_jobs and queued_job_attempts as related
logical state. Independent connections do not automatically share a
transaction. Existing unit tests alias both datasource names to one mock
connection and therefore do not model the independently resolved runtime
topology.

Existing integration evidence demonstrates important delivery guarantees:
a recorded SMTP accepted outcome survives worker crash and lease recovery;
the job becomes delivery_unknown; automatic retry is prevented; and
reconciliation can record reconciled_sent while preserving prior attempt
history. Those guarantees must not regress.

Problem statement

The existing code and tests do not establish a reliable transaction boundary
for every logical operation that coordinates queued_jobs and
queued_job_attempts.

The design must make connection identity and transaction ownership explicit.
It must also preserve durable SMTP outcome evidence when completion fails.

This ADR does not claim that a partial-write incident has occurred.

Decision

1. Selected connection topology

Use one PostgreSQL connection instance for coordinated queue and attempt
operations.

The selected design is:

Single PostgreSQL Connection + Explicit Transaction Ownership.

QueueService must use one injected connection for all queue database
operations. If no connection is supplied, it may resolve the default
connection once during construction.

QueueService must not resolve or use notification_audit as a second
connection for queue or attempt persistence.

Equal DSNs, copied datasource configuration, matching database names,
or different connection names must not be treated as proof of shared
transaction state.

2. Connection injection contract

QueueService must accept an optional Connection instance.

- When a caller supplies a connection, QueueService must use that exact
  connection object for its database operations.
- When no connection is supplied, QueueService may use the default
  connection.
- The service must not silently switch connections during its lifetime.
- The auditConnection() fallback must be removed.

AppointmentNotificationService must support receiving the caller's
connection and pass that same connection to QueueService.

ORM tables used by these services must be verified to use the intended
connection object. Matching datasource names alone is insufficient.

3. Transaction ownership

Caller-owned transaction:

When appointment or email-verification workflows already own a transaction,
queue operations that must participate in that transaction must use the
exact caller-supplied connection.

Those operations must not start an independent transaction on another
connection.

Service-owned transaction:

QueueService may own transactions for standalone queue operations such as
claiming jobs, failure transitions, and delivery reconciliation. Such
transactions must use the service's single connection.

The implementation must explicitly distinguish caller-owned and
service-owned transaction boundaries. It must not accidentally nest or
split transactions across connection objects.

4. Required service and caller changes

QueueService:

- Remove auditConnection().
- Use the injected connection for claimNext().
- Use the injected connection for recoverExpiredJobs().
- Use the injected connection for markAttemptSending().
- Use the injected connection for recordAttemptOutcome().
- Use the injected connection for markDeliveryUnknown().
- Use the injected connection for markCompleted().
- Use the injected connection for markSuperseded().
- Use the injected connection for recordFailure().
- Use the injected connection for reconcileDeliveryUnknown().
- Use the injected connection for getDeliveryHistory().
- Review enqueue and all remaining database access to ensure they use the
  same connection contract.
- Check affected-row counts for guarded state transitions. A required
  transition that affects an unexpected number of rows must not be silently
  treated as successful.

AppointmentNotificationService:

- Support explicit connection injection.
- Use the injected connection for incrementNotificationVersion().
- Use the injected connection for supersedePendingAppointmentEmails().
- Use the injected connection for queueForPatient().
- Use the injected connection for queueResultReady().
- Ensure ORM reads and writes use the intended connection.

Callers:

- AppointmentsController approve() and cancel() must pass their existing
  transaction connection into notification operations.
- AppointmentService cancellation and reschedule flows must pass their
  existing transaction connection into notification operations.
- EmailVerificationService issue() must pass the connection belonging to
  EmailVerificationTokensTable into QueueService.
- Other callers must be classified as caller-owned or service-owned before
  implementation.

5. Atomicity invariant

For each logical operation whose contract requires coordinated job and
attempt mutations, all required mutations must use the same connection and
transaction boundary.

If a required write fails, the operation must either:
- roll back all coordinated mutations; or
- follow an explicitly documented recovery contract for an operation
  intentionally committed in separate stages.

The implementation must not claim atomicity based only on unit-test mocks.

6. SMTP outcome durability

SMTP calls must remain outside database transactions. Database locks and
transactions must not be held open while waiting for SMTP.

The SMTP outcome must be persisted as soon as it is known.

The accepted outcome and job completion are intentionally separate durable
stages:

- Persist accepted attempt evidence before attempting job completion.
- If completion subsequently fails, preserve the accepted evidence.
- Lease recovery must not convert a recorded accepted outcome into an
  automatic retry.
- An uncertain SMTP result must remain delivery_unknown.
- Unknown delivery must not be automatically retried.
- Manual reconciliation must preserve original attempt evidence and record
  reviewer identity and reason.
- Confirmed-sent reconciliation may redact sensitive payload but must retain
  audit history and deduplication identity.

Do not combine accepted-outcome persistence and completion into one
transaction if doing so could roll back the only durable evidence that SMTP
accepted the message.

7. State transition safeguards

For markCompleted(), markSuperseded(), recordFailure(),
recordAttemptOutcome(), and markDeliveryUnknown():

- Preserve existing status, lock-token, lease, and active-attempt guards.
- Check affected-row counts wherever a transition is required.
- Do not report success when a guarded transition did not occur.
- Define the expected recovery behavior for partial progress between
  intentionally separate durable stages.

For reconcileDeliveryUnknown():

- Lock the job and relevant attempt using the same connection and
  transaction.
- Preserve the original attempt history.
- Reject retry when recorded evidence indicates SMTP acceptance.
- Require the existing reviewer, reason, and duplicate-risk authorization
  contract for retry decisions.

8. Required validation

All integration validation must use an isolated synthetic PostgreSQL
database. Never use clinic_booking for synthetic validation.

Required tests:

- Assert that QueueService uses the exact injected connection object.
- Assert that ORM tables and queue operations use the intended connection.
- Inject a failure between coordinated job and attempt writes and verify
  that PostgreSQL rolls back all mutations within the transaction.
- Verify appointment update, notification version, supersede, and enqueue
  roll back together.
- Verify email-verification token issuance and enqueue roll back together.
- Verify markSuperseded() cannot leave job and attempt state inconsistent.
- Verify recordFailure() transitions job and attempt consistently.
- Verify reconciliation locks and updates job and attempt in one transaction.
- Verify successful completion and failure transitions.
- Verify lease recovery and delivery_unknown behavior.
- Verify recorded accepted outcome prohibits automatic retry.
- Verify sent and retry reconciliation rules.
- Verify attempt history and deduplication identity are preserved.
- Verify concurrent workers and stale lease/lock-token behavior.
- Verify actual connection resolution rather than aliasing both connection
  names to one mock.

A mock that invokes a transactional callback directly is not evidence of
PostgreSQL rollback behavior.

9. Schema and infrastructure boundary

No migration is approved by this ADR.

Do not add a separate database solely for attempt audit.

Do not change datasource configuration, database provisioning, ACL,
Docker Compose, or runtime guards as part of accepting this ADR.

Consider schema changes only if synthetic integration evidence demonstrates
that the existing schema cannot satisfy the accepted contract.

Evidence observed during audit

- QueueService.php contains an auditConnection() fallback that resolves
  notification_audit from copied default configuration.
- Runtime inspection resolved default and notification_audit to distinct
  connection objects with matching inspected connection configuration.
- QueueServiceCompletionTest.php aliases both names to the same mock.
- QueueReliabilityIntegrationTest.php verifies SMTP acceptance preservation,
  delivery_unknown, rejection of retry after recorded acceptance, and
  reconciliation history. It does not prove coordinated job/attempt
  rollback.
- AppointmentService transaction helpers use the Appointments table
  connection for their transaction and transaction-aware audit writes.
- Appointment notification operations currently resolve default internally
  and do not consistently accept the caller's connection.
- EmailVerificationService checks that its token table connection is the
  default connection before issuing a token and enqueueing its job.

These findings are limited to inspected files and runtime observations.
They do not prove that a partial-write incident has occurred.

Consequences

The queue's connection identity and transaction ownership become explicit
and testable.

Implementation will require refactoring connection resolution, notification
service APIs, relevant callers, state-transition safeguards, and integration
tests.

SMTP delivery remains outside database transactions, with accepted and
unknown outcomes retaining their existing safety semantics.

Approval boundary

This ADR is ACCEPTED as an architecture decision only.

Acceptance does not authorize implementation.

Source edits, test changes or execution, synthetic database provisioning,
migrations, datasource changes, database mutation, ACL or Compose changes,
runtime guard changes, commit, and push remain unauthorized until separately
approved.

The existing clinic_booking database must not be used for synthetic
validation.