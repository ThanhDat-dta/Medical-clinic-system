# Phase 3 P0-B1 — Supervisor, Persistent Quarantine and Authenticated Lease

Status: DESIGN SPECIFICATION — NOT APPROVED FOR IMPLEMENTATION

Scope: Phase 3 synthetic integration harness only.

This document does not authorize database access, migrations, integration
execution, guard removal, or changes to production infrastructure.

## 1. Security objectives

1. A single independent supervisor is the authority for run admission,
   lease issuance, quarantine state and operator clearance.
2. No runner, suite or worker may independently declare a target clean.
3. Quarantine must survive process restart and must be bound to target identity.
4. Unknown execution outcomes must fail closed.
5. A valid lease does not prove API-to-PostgreSQL binding.
6. No integration guard may be removed as part of this design phase.

## 2. Trust boundaries

The design contains these separate trust domains:

- Windows operator and test runner.
- Docker-based PHP test runner and worker processes.
- Independent supervisor service.
- Durable journal and independent audit anchor.
- Synthetic PostgreSQL target.
- API deployment and its actual database connection.

The supervisor must not depend on the PostgreSQL target being tested.
The container must not receive direct write access to the supervisor journal
or access to the Docker socket.

The exact Windows-to-Docker IPC and authentication mechanism remains
an operator decision. It must not be assumed secure until tested.

## 3. Target identity

Required identity components:

- PostgreSQL system_identifier.
- PostgreSQL database OID.
- Independently verified deployment or instance identity.

Additional attributes:

- Database name.
- Schema name and schema OID.
- Schema revision.
- Schema manifest digest.
- Approved environment identifier.

The supervisor must reject missing, contradictory or unverified identity
evidence.

A changed schema revision or digest must not silently create a new clean
quarantine identity.

Physical clones may share PostgreSQL system_identifier and database OID.
Deployment identity must therefore be independently established.

If two targets cannot be distinguished reliably, admission must be denied
or quarantine must apply to the wider ambiguous identity scope.

## 4. Quarantine state model

Proposed states:

- CLEAN: no unresolved run and no active quarantine.
- RUN_ACTIVE: a run was admitted and durable active state was recorded.
- QUARANTINED: completion is unknown or an unsafe condition was detected.
- CLEARANCE_PENDING: an operator reconciliation request is under review.

Allowed transitions:

- CLEAN -> RUN_ACTIVE: supervisor admission transaction succeeds.
- RUN_ACTIVE -> CLEAN: known completion is independently confirmed and
  all required cleanup conditions are satisfied.
- RUN_ACTIVE -> QUARANTINED: crash, timeout, unknown outcome, lost worker,
  lost supervisor state or uncertain server-side execution.
- QUARANTINED -> CLEARANCE_PENDING: authorized operator requests clearance.
- CLEARANCE_PENDING -> CLEAN: authorized clearance approval and evidence
  verification both succeed.
- CLEARANCE_PENDING -> QUARANTINED: clearance rejected or incomplete.

No automatic transition from QUARANTINED to CLEAN is permitted.

A lease expiry is not proof that server-side work has stopped.

## 5. Durable journal requirements

The supervisor is the sole journal writer.

Each state transition must record:

- Unique event identifier.
- Run identifier.
- Target identity.
- Previous and resulting state.
- Event timestamp.
- Actor or supervisor identity.
- Reason and evidence reference.
- Approval digest where applicable.
- Integrity/authentication metadata.

Requirements:

- Atomic state transitions.
- Serialized concurrent admission and clearance.
- Durable commit before granting execution permission.
- Recovery after process and host restart.
- Detection of truncated, malformed or inconsistent journal data.
- Detection of rollback to an older journal snapshot using an independent
  audit anchor.
- Fail-closed behavior when journal integrity cannot be established.

Storage technology, backup policy, flush semantics, ACL and independent
audit-anchor implementation remain unapproved design decisions.

## 6. Authenticated lease protocol

A suite lease must be issued only after:

1. Current operator approval is verified.
2. Target identity evidence is independently checked.
3. Quarantine state is CLEAN.
4. Durable RUN_ACTIVE state is committed.
5. Mandatory preflight succeeds.

A worker-scoped lease must bind:

- Run identifier.
- Target identity.
- Approval digest.
- Worker identity.
- Permitted operation scope.
- Expiration.
- Unique single-use nonce.
- Supervisor-issued authentication data.

The worker must authenticate to the supervisor and prove possession
of its session credential.

Required worker sequence:

1. Authenticate supervisor.
2. Validate run and target binding.
3. Validate suite lease and preflight evidence.
4. Request worker-scoped permission.
5. Receive READY authorization.
6. Revalidate lease and quarantine immediately before GO.
7. Consume the one-use nonce.
8. Execute only the authorized operation.
9. Report completion with an authenticated result.

A string such as GO, an environment variable or a worker-supplied boolean
is not authorization.

Loss of supervisor connectivity must deny new execution permission.
If work has already been dispatched, the target must be treated as
potentially active until independently reconciled.

## 7. Entry-point enforcement

The same supervisor policy must apply to:

- HTTP test runner.
- Transaction test runner.
- PHPUnit bootstrap.
- Direct PHPUnit invocation.
- Standalone concurrent worker.
- CLI preflight helpers.
- Runtime connection helpers.
- Any helper capable of creating a runtime connection or dispatching work.

No alternate entry point may bypass admission, quarantine or lease checks.

Read-only preflight access must follow its separately approved policy.

API-to-database attestation is a separate blocker and is not replaced
by supervisor admission or a valid lease.

## 8. Operator clearance

Clearance requires:

- Authenticated operator identity.
- Explicit target identity.
- Run identifier and quarantine reason.
- Evidence that server-side work has ended.
- Evidence that transaction outcome is known or safely reconciled.
- Cleanup and fixture-integrity assessment.
- Recorded requester and approver.
- Durable audit event.

For high-risk targets, requester and approver should be separate identities.

No restart, timeout, lease expiry or test teardown may clear quarantine.

## 9. Failure handling

The following conditions must fail closed:

- Supervisor unavailable.
- Journal write or durable commit failure.
- Journal integrity or audit-anchor verification failure.
- Missing or mismatched target identity.
- Invalid, expired, replayed or incorrectly scoped lease.
- Worker timeout or unknown outcome.
- Worker termination not independently confirmed.
- Concurrent admission or clearance race.
- Ambiguous clone or deployment identity.

If a run may have been dispatched, quarantine must remain active until
operator reconciliation.

Fixture restoration must not occur while server-side execution may continue.

## 10. Offline acceptance tests

Required tests before implementation can be considered complete:

1. Invalid supervisor authentication is rejected.
2. Missing lease is rejected.
3. Forged lease is rejected.
4. Expired lease is rejected.
5. Wrong target lease is rejected.
6. Wrong worker identity is rejected.
7. Replayed nonce is rejected.
8. Concurrent admission is serialized.
9. Concurrent clearance is serialized.
10. RUN_ACTIVE survives process restart.
11. Crash before durable commit grants no execution permission.
12. Crash after durable commit recovers as active or quarantined.
13. Unknown outcome results in quarantine.
14. Journal corruption fails closed.
15. Journal rollback is detected by independent anchor.
16. Journal write failure prevents admission.
17. Unauthorized clearance is rejected.
18. Clearance without reconciliation evidence is rejected.
19. Every entry point rejects quarantined targets.
20. Worker cannot reach GO without supervisor authorization.
21. Supervisor loss prevents new dispatch.
22. Lease expiry does not automatically clear quarantine.
23. Ambiguous clone identity fails closed.
24. Fixture cleanup is blocked when completion is uncertain.

Offline mocks do not prove real IPC security, filesystem durability,
host crash recovery or PostgreSQL behavior.

## 11. Deployment decisions still requiring operator approval

- Supervisor hosting model and service identity.
- Journal storage technology and physical location.
- Independent audit-anchor technology and ownership.
- Windows ACL and Docker IPC design.
- Authentication and key rotation.
- Deployment identity enrollment and clone handling.
- Backup, recovery and rollback detection.
- Operator requester/approver roles.
- Reconciliation evidence and clearance procedure.
- Monitoring and incident response.

## 12. Implementation boundaries

Implementation must be a separate approved batch.

Until then:

- Preserve all existing fail-closed guards.
- Do not connect to PostgreSQL.
- Do not run integration tests.
- Do not run migrations or seeds.
- Do not enable browser E2E.
- Do not modify production configuration.
- Do not stage, commit or push.

## 13. Overall acceptance

P0-B1 design is ready for operator review only when all deployment decisions
and trust assumptions are explicitly resolved.

P0-B1 approval does not mean the implementation is ready.

Phase 3 remains NOT READY until supervisor enforcement, persistent
quarantine, authenticated leases, API-to-database attestation and required
independent verification are complete.
## 14. Preliminary operator decisions

Status: SELECTED AS DESIGN DEFAULTS — TECHNICAL VALIDATION PENDING

The following choices are accepted as preliminary design defaults:

1. Supervisor: independent Windows host process or service, outside Docker.
2. Journal: SQLite on host storage, outside the repository and Docker volumes.
3. Audit anchor: independent integrity evidence, not stored only in the journal.
4. IPC: Windows Named Pipe with restrictive ACL.
5. Authentication: process identity plus short-lived session credentials.
6. Target identity: PostgreSQL system_identifier, database OID and independently
   enrolled deployment identity.
7. Clearance: separate requester and approver for high-risk targets.
8. Recovery: quarantine is never automatically cleared after restart or lease expiry.

These choices apply only to the Phase 3 synthetic integration harness.
They do not introduce a supervisor dependency into normal website operation.

No implementation is authorized until the following are validated:
- SQLite durability and crash recovery on the selected host filesystem.
- Named Pipe authentication and ACL behavior across the Windows/Docker boundary.
- Independent audit-anchor integrity and rollback detection.
- Deployment identity enrollment and clone handling.
- Operator clearance and reconciliation workflow.

The supervisor must not access production databases or control normal clinic
website traffic.

All existing fail-closed guards remain in place during design and validation.