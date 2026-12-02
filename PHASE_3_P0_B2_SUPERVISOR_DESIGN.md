# Phase 3 P0-B2 — Supervisor Offline Architecture

Status: DESIGN ONLY — NOT APPROVED FOR IMPLEMENTATION

Scope: Phase 3 synthetic integration harness.
This design does not authorize database access, migrations, integration
execution, production changes, or removal of existing guards.

## 1. Architecture boundaries

The supervisor runs as an independent Windows host process or service.

It is not part of:
- The clinic website runtime.
- The CakePHP application.
- The PostgreSQL target.
- The Docker container lifecycle.

The supervisor is the sole authority for:
- Run admission.
- Target quarantine state.
- Lease issuance and validation.
- Worker authorization.
- Operator clearance.

The supervisor must not expose a general-purpose database proxy.
It must not receive production database credentials.

## 2. Proposed modules

1. SupervisorHost
   - Owns process lifecycle and service identity.
   - Loads configuration from an approved external location.
   - Fails closed if required dependencies are unavailable.

2. AdmissionService
   - Validates operator approval.
   - Validates target identity evidence.
   - Serializes run admission.
   - Commits RUN_ACTIVE before issuing permission.

3. QuarantineService
   - Reads and changes target quarantine state.
   - Rejects admission for unresolved targets.
   - Never automatically clears quarantine after restart or timeout.

4. JournalStore
   - Sole writer to the durable SQLite journal.
   - Performs atomic state transitions.
   - Rejects malformed or inconsistent records.

5. AuditAnchor
   - Maintains integrity evidence independently of the journal.
   - Detects journal rollback or missing history.
   - Fails closed when integrity cannot be established.

6. LeaseService
   - Issues suite and worker-scoped leases.
   - Binds leases to run, target, approval and worker identity.
   - Enforces expiration and one-use nonce semantics.

7. TransportAdapter
   - Abstracts host-to-runner communication.
   - Does not assume Windows Named Pipe works inside Linux containers.
   - Supports only a transport that passes explicit authentication,
     ACL, isolation and failure tests.

8. ClearanceService
   - Accepts authenticated operator requests.
   - Requires reconciliation evidence.
   - Records requester, approver, reason and evidence references.

## 3. Journal design

The journal is outside the repository and Docker volumes.

Proposed logical records:

- targets
- runs
- state_events
- leases
- consumed_nonces
- clearance_requests
- operator_actions
- integrity_checkpoints

Every state-changing operation must be atomic.

Concurrent admission and clearance must be serialized.

A durable RUN_ACTIVE event must be committed before execution permission
is returned to a runner.

SQLite configuration and storage behavior are not yet approved.
The implementation must validate:
- Transaction locking behavior.
- Synchronous commit behavior.
- Host filesystem flush semantics.
- WAL or rollback-journal recovery behavior.
- Backup and restore behavior.
- Concurrent process access.
- Crash recovery and corruption handling.

The journal alone is not sufficient proof against rollback.
The independent audit anchor must be verified during recovery.

## 4. Target identity

A target identity must include:

- PostgreSQL system_identifier.
- Database OID.
- Independently enrolled deployment identity.

Additional metadata includes database name, schema identity, schema revision
and manifest digest.

Missing, contradictory or ambiguous identity evidence denies admission.

A schema revision change must not silently create a new CLEAN target.

Cloned environments require independently verified deployment identities.

## 5. Lease protocol

A lease binds:

- run_id
- target identity
- approval digest
- worker identity
- permitted operation scope
- expiration
- unique nonce
- supervisor authentication data

The protocol must provide:
- Authenticated supervisor identity.
- Worker authentication.
- Proof of possession of a session credential.
- Integrity-protected lease contents.
- One-use nonce enforcement.
- Replay rejection.
- Target and scope validation.
- Expiry validation.
- Authenticated completion reporting.

A lease is not proof of API-to-database binding.

A lease expiry is not proof that server-side work has stopped.

A lost supervisor connection denies new dispatch.
Already dispatched work remains potentially active until reconciled.

## 6. Worker lifecycle

Proposed lifecycle:

1. Worker starts in a non-executable state.
2. Worker authenticates to the supervisor.
3. Supervisor validates run, target, approval and worker identity.
4. Supervisor verifies quarantine state and lease scope.
5. Worker receives READY authorization.
6. Worker requests final authorization immediately before execution.
7. Supervisor revalidates lease and quarantine state.
8. Supervisor consumes the one-use nonce.
9. Worker receives scoped execution permission.
10. Worker reports an authenticated result.
11. Supervisor records completion or quarantines uncertain outcomes.

READY or GO strings alone are never authorization.

A worker must not create a runtime database connection before authorization.

## 7. Transport adapter

Transport selection is deferred.

Candidates may be evaluated independently, but no candidate is trusted
until Windows-to-Linux Docker behavior is tested.

Required properties:
- Authenticated peer identity.
- Restrictive access control.
- Message integrity.
- Replay resistance.
- Bounded request size and timeout.
- Explicit connection failure behavior.
- No Docker socket access.
- No direct container write access to the journal.
- No unauthenticated network listener.

Transport failure must deny new execution permission.

## 8. Recovery

On supervisor startup:

1. Verify journal format and integrity.
2. Verify independent audit anchor.
3. Reconcile incomplete state transitions.
4. Treat unresolved RUN_ACTIVE records as QUARANTINED.
5. Reject new admission for affected targets.
6. Require operator reconciliation and clearance.

No automatic cleanup or quarantine release is allowed after restart.

A supervisor crash must not be interpreted as worker termination.

## 9. Operator clearance

Clearance requires:
- Authenticated operator.
- Exact target identity.
- Run identifier.
- Quarantine reason.
- Evidence that dispatched work has ended.
- Known or reconciled transaction outcome.
- Fixture and environment integrity assessment.
- Requester and approver identities.
- Durable audit event.

High-risk clearance requires separate requester and approver identities.

If evidence is incomplete, quarantine remains active.

## 10. Offline test plan

Required tests include:

- Admission denied without approval.
- Admission denied for mismatched target identity.
- Admission denied while quarantined.
- Concurrent admission serialization.
- Journal write failure denies permission.
- Crash before commit grants no permission.
- Crash after commit recovers as active or quarantined.
- Journal corruption fails closed.
- Audit-anchor mismatch fails closed.
- Journal rollback is detected.
- Lease forgery is rejected.
- Lease expiry is rejected.
- Wrong worker identity is rejected.
- Wrong target or scope is rejected.
- Replayed nonce is rejected.
- Supervisor loss denies new dispatch.
- Worker cannot execute before final authorization.
- Unknown worker outcome causes quarantine.
- Restart does not clear quarantine.
- Unauthorized clearance is rejected.
- Clearance without evidence is rejected.
- Concurrent clearance is serialized.
- Transport authentication failure denies permission.

Mocks validate logic only. They do not prove filesystem durability,
Windows ACL behavior, Docker IPC security or PostgreSQL behavior.

## 11. Implementation gates

Implementation is blocked until:
- P0-B1 operator decisions are reviewed.
- Supervisor process identity is selected.
- Journal storage and recovery behavior are validated.
- Independent audit-anchor design is approved.
- Windows-to-Docker transport is selected and tested.
- Authentication and key lifecycle are approved.
- Operator clearance roles are approved.

The existing worker and integration guards must remain unchanged.

## 12. Explicit exclusions

This design does not authorize:
- Production database access.
- Synthetic PostgreSQL integration execution.
- Schema migrations or seeds.
- Browser E2E execution.
- Production configuration changes.
- Website runtime dependency on the supervisor.
- Guard removal.
- Git staging, commits or pushes.

## 13. Acceptance status

P0-B2 is DESIGN ONLY.

No supervisor implementation is accepted until offline tests, security review,
crash-recovery validation and transport validation are complete.

Phase 3 remains NOT READY.
## 14. P0-B2.1 — Dispatch, Runtime Attestation and Recovery Amendment

Status: DESIGN AMENDMENT — NOT APPROVED FOR IMPLEMENTATION

This amendment clarifies dispatch semantics, runtime target identity,
audit independence and failure recovery. It does not authorize implementation.

### 14.1 Run state machine

The run lifecycle must distinguish admission from actual dispatch:

- ADMITTED: durable admission record exists; no worker execution permission.
- PREFLIGHTED: required preflight checks completed successfully.
- DISPATCH_AUTHORIZED: dispatch capability and consumed nonce committed durably.
- DISPATCH_CONFIRMED: worker authenticated receipt of the dispatch capability.
- COMPLETED: authenticated completion evidence recorded and reconciled.
- QUARANTINED: execution or transaction outcome cannot be established safely.

State transitions must be serialized and validated against the current state.
Invalid, duplicated or out-of-order transitions must be rejected.

A lease being issued or validated does not mean work was dispatched.
A worker READY response does not mean work was executed.

### 14.2 Dispatch and nonce atomicity

The supervisor must not rely on an atomic transaction spanning SQLite
and the transport channel. Such a transaction cannot be assumed.

Before returning a dispatch capability, one durable journal transaction
must:

- Validate the run, target, approval digest, worker and operation scope.
- Verify that the nonce has not previously been consumed.
- Record the nonce as consumed.
- Record a unique dispatch_id and DISPATCH_AUTHORIZED state.
- Record the capability scope and relevant integrity metadata.

The capability must be integrity-protected, bound to the exact run,
target, worker, operation scope and dispatch_id, and usable only once.

The worker must authenticate receipt and report the dispatch_id.
Duplicate delivery must not authorize a second execution.

If the supervisor commits authorization but loses the transport response,
the outcome is ambiguous. The supervisor must not silently issue a new
dispatch or assume that no work occurred.

If receipt or execution status cannot be reconciled, quarantine the target.
Do not claim exactly-once execution based solely on nonce consumption.

### 14.3 Runtime PostgreSQL target attestation

A separate preflight connection is not sufficient proof that the runtime
suite uses the approved database.

The runtime connection guard must verify identity using the same physical
database connection that the suite will use, before allowing test queries
or mutations.

The attestation must include, at minimum:

- PostgreSQL system_identifier.
- Database OID.
- Independently enrolled deployment identity.
- Expected schema identity and manifest digest where applicable.
- Run identifier and approval digest.

The expected identity must come from an independently approved enrollment
record, not solely from environment variables or values supplied by the
worker being checked.

The runtime connection must fail closed if identity cannot be queried,
does not match, or changes during the guarded lifecycle.

The attestation must be bound to the actual runtime connection/session.
A successful check on another connection must not be reused as proof.

The supervisor must not receive production credentials or become a
general-purpose database proxy.

The implementation must prove that all permitted test-suite connection
entry points use the guarded connection path. Direct or unguarded
connections must be rejected by source guards and offline tests.

This mechanism protects the approved synthetic test harness boundary;
it does not prove that arbitrary external database clients are controlled.

### 14.4 Independent audit anchor

The audit anchor must be independent of the SQLite journal in both
storage and security authority.

The design must identify:

- The anchor's physical or remote storage location.
- The separate security principal allowed to append evidence.
- The principal allowed to verify evidence.
- Monotonic sequence or equivalent rollback-detection mechanism.
- Integrity binding between journal checkpoints and anchor records.
- Backup, recovery and key lifecycle.
- Behavior when the anchor is unavailable or inconsistent.

An anchor stored in the same journal, under the same unrestricted write
principal, is not independent.

If an attacker or administrator can silently rewrite both the journal and
the anchor, rollback resistance has not been established.

Missing, stale, rolled-back or unverifiable anchor evidence must prevent
new admission and require operator investigation.

### 14.5 Recovery and failure matrix

| Failure point | Required behavior |
| --- | --- |
| Before durable admission | No execution permission; no run is considered active |
| After admission, before preflight | Recover as unresolved; verify no dispatch occurred |
| Preflight fails before dispatch | Record failure; release only when absence of dispatch is proven |
| Before dispatch authorization commits | No capability may be returned |
| After dispatch authorization commits, before response | Treat delivery as ambiguous; quarantine pending reconciliation |
| After worker receives capability, before completion | Treat work as potentially active; quarantine |
| Worker completion response is lost | Do not infer completion; reconcile using durable evidence |
| Supervisor crashes during active work | Do not infer worker termination |
| Journal or anchor integrity fails | Deny admission and require operator investigation |
| Runtime identity does not match | Deny test execution; preserve evidence |
| Transport authentication fails | Deny new dispatch |
| Clearance evidence is incomplete | Keep quarantine active |

No timeout, lease expiry, process restart or lost connection alone proves
that database work has stopped.

No automatic quarantine release is allowed.

### 14.6 Clearance evidence

Before clearance, the operator must establish:

- Exact target and run identity.
- Whether a dispatch capability was issued and received.
- Whether the worker and any associated server-side work have ended.
- Whether the transaction outcome is known or has been reconciled.
- Whether fixtures and environment state are safe for another run.
- Whether journal and independent audit evidence are consistent.

The clearance decision must be durably recorded with requester, approver,
reason, evidence references and timestamp.

High-risk clearance requires separate requester and approver identities.

### 14.7 Acceptance gates

Before implementation approval, the design must have evidence for:

1. Crash injection at every dispatch transition.
2. Duplicate delivery and replay rejection.
3. Lost response after durable dispatch authorization.
4. Runtime connection identity verification on the exact suite connection.
5. Rejection of unguarded database connection paths.
6. Journal rollback and independent anchor mismatch detection.
7. Supervisor restart while a worker may still be active.
8. Clearance rejection when worker termination or transaction outcome is unknown.
9. Windows host and Linux Docker transport authentication and isolation.
10. Filesystem durability and recovery under the selected deployment environment.

Mocks and source-level tests are not proof of PostgreSQL identity,
filesystem durability, process termination or transport isolation.

### 14.8 Explicit status

This amendment is design-only.

It does not authorize supervisor implementation, PostgreSQL access,
database provisioning, migrations, seeds, browser E2E, production
configuration changes or changes to existing fail-closed guards.

Phase 3 remains NOT READY.

## 15. P0-B2.2 — Architecture Decisions and Consistency Review

Status: DESIGN DECISIONS — TECHNICAL VALIDATION PENDING

This section records the selected design defaults and unresolved
implementation gates. It does not authorize implementation.

### 15.1 Worker receipt and duplicate dispatch

Selected design:

- Every dispatch has one globally unique dispatch_id within its run.
- Worker receipt is idempotent by dispatch_id.
- The worker must durably record a dispatch claim before starting work.
- A repeated delivery for an already claimed dispatch_id must not start
  a second execution.
- The supervisor records authenticated receipt and subsequent state changes.
- Worker restart with an unresolved claimed dispatch is an uncertain outcome.
- Uncertain dispatches are quarantined and are never automatically retried.

The protocol must distinguish:
- Capability issued.
- Capability received.
- Dispatch claimed.
- Work started.
- Work completed.
- Completion reconciled.

A transport retry is not permission to execute again.

The design does not claim exactly-once execution. It aims to prevent
automatic duplicate execution and to quarantine ambiguous outcomes.

The worker claim store must have defined durability, access control,
integrity and recovery behavior. Its guarantees must be tested independently.

### 15.2 Runtime PostgreSQL identity verification

Selected requirement:

The identity check must execute on the exact PostgreSQL connection
that the test suite will use, before any test query or mutation.

The check must establish:
- PostgreSQL system_identifier.
- Current database OID.
- Independently enrolled deployment identity.
- Expected schema identity and manifest digest where applicable.

The expected identity must be approved independently of worker-supplied
environment variables.

Technical limitation:

The least-privilege method for obtaining system_identifier through the
runtime connection has not yet been proven.

No broad database role membership, including pg_monitor, may be granted
merely to make the test harness pass.

Before implementation, a reviewed approach must demonstrate:
- The required identity can be obtained on the same runtime connection.
- The runtime role receives no unnecessary privileges.
- The identity evidence cannot be supplied or substituted by the worker.
- Failure to obtain or verify identity blocks execution.
- All test-suite connection entry points are guarded.

No database grant, function, migration or schema change is authorized
by this design decision.

If a least-privilege solution cannot be demonstrated, PostgreSQL
integration execution remains blocked.

### 15.3 Audit anchor storage and trust boundary

Selected baseline design:

- The SQLite journal remains the operational state store.
- The audit anchor must use a separate storage boundary and a separate
  security principal.
- The anchor must not be writable through the journal's normal write path.
- Journal checkpoints must be cryptographically bound to monotonic
  anchor evidence.
- Anchor verification is mandatory during recovery and admission.
- Missing, stale or inconsistent evidence blocks new admission.

The initial candidate for local evaluation is a host-managed audit service
outside the repository and Docker volumes, using a dedicated OS identity
and separately protected append-only storage.

A separately controlled off-host or offline immutable checkpoint is
required before claiming resilience against compromise of the host itself.

A second file or database on the same host, writable by the same principal,
does not establish an independent trust boundary.

The final storage technology, OS ACLs, retention, backup, key custody
and recovery procedure remain subject to security and durability tests.

The audit anchor must not depend on production database access.

### 15.4 Failure and retry policy

The following rules apply across the supervisor, worker and transport:

- No automatic retry after an ambiguous dispatch outcome.
- No automatic retry after an unknown transaction outcome.
- No quarantine release based only on timeout, restart or lease expiry.
- Duplicate dispatch delivery must be idempotently rejected.
- A missing completion acknowledgement is not proof of failure or success.
- Any uncertainty about active work requires reconciliation.
- Any journal or audit-anchor integrity failure denies new admission.

Operator clearance requires evidence that work has ended and the target
state has been reconciled.

### 15.5 Consistency requirements across sections 1–14

The implementation design must preserve these invariants:

1. Supervisor admission and quarantine decisions are serialized.
2. Durable admission precedes execution permission.
3. Lease issuance is distinct from dispatch.
4. Dispatch authorization is durable before capability delivery.
5. Duplicate delivery cannot cause a second execution.
6. Runtime identity is checked on the actual suite connection.
7. Journal and audit anchor have separate security authorities.
8. Uncertain work remains quarantined.
9. Clearance requires authenticated operator evidence.
10. No supervisor dependency is introduced into normal website runtime.

If an earlier section conflicts with these invariants, the design must
be reconciled before implementation approval.

### 15.6 Outstanding implementation gates

The following remain unresolved:

- Prove least-privilege runtime retrieval of PostgreSQL system_identifier.
- Prove all test-suite database connection paths are guarded.
- Select and validate worker claim storage.
- Select and validate the independent audit anchor.
- Validate Windows host and Linux Docker transport authentication.
- Validate filesystem durability and crash recovery.
- Define key custody, rotation and recovery.
- Validate operator clearance and independent approval.

No implementation may bypass these gates.

### 15.7 Explicit status

This section records design decisions only.

It does not authorize supervisor code, database connections, role grants,
database provisioning, migrations, seeds, production configuration
changes, browser E2E or changes to existing fail-closed guards.

Phase 3 remains NOT READY.

## 16. P0-B2.3 — Consistency Corrections

Status: DESIGN CORRECTIONS — TECHNICAL VALIDATION PENDING

This section clarifies terminology and state transitions across sections 2–15.
It takes precedence over earlier wording where lifecycle terminology conflicts.
It does not authorize implementation.

### 16.1 RUN_ACTIVE semantics

RUN_ACTIVE means that admission has been durably recorded.

It does not mean:
- A worker has received a dispatch capability.
- A worker has claimed a dispatch.
- Database work has started.
- A transaction has completed.

The run lifecycle must distinguish these states:

- ADMITTED: durable admission exists.
- PREFLIGHTED: required preflight checks have succeeded.
- DISPATCH_AUTHORIZED: dispatch authorization and nonce consumption
  have been committed durably.
- DISPATCH_CONFIRMED: authenticated worker receipt has been recorded.
- DISPATCH_CLAIMED: worker has durably claimed the dispatch_id.
- WORK_STARTED: worker has recorded that execution has begun.
- COMPLETED: worker has reported completion.
- RECONCILED: completion and target state have been independently reconciled.
- QUARANTINED: execution or transaction outcome remains uncertain.

RUN_ACTIVE may remain a summary indicator for an admitted run,
but it must not replace these explicit lifecycle states.

All state transitions must be serialized, validated and durably recorded.

### 16.2 Corrected worker lifecycle

The worker lifecycle in section 6 must be interpreted as follows:

1. Worker starts in a non-executable state.
2. Worker authenticates to the supervisor.
3. Supervisor validates run, target, approval and worker identity.
4. Supervisor verifies quarantine state and lease scope.
5. Worker receives READY authorization.
6. Worker requests final dispatch authorization.
7. Supervisor revalidates the lease, target and quarantine state.
8. Supervisor atomically records nonce consumption, dispatch_id
   and DISPATCH_AUTHORIZED in the journal.
9. Supervisor returns the integrity-protected dispatch capability.
10. Worker validates the capability and durably records its claim
    for the dispatch_id before starting work.
11. Worker reports authenticated receipt and claim evidence.
12. Worker records WORK_STARTED before executing the authorized operation.
13. Worker reports completion with the matching dispatch_id.
14. Supervisor records the result and performs reconciliation.
15. Any ambiguous state is quarantined and is not automatically retried.

The journal and worker claim store are separate durability boundaries.
Their operations cannot be treated as one atomic transaction.

If the supervisor or worker crashes between these operations,
the resulting state must be treated as uncertain unless independent
evidence proves that no work was dispatched or started.

A repeated delivery for an already claimed dispatch_id must not
start a second execution.

A worker restart with an unresolved claim must not automatically resume
or repeat the operation.

### 16.3 Dispatch state and recovery rules

The following distinctions are mandatory:

- ADMITTED is not DISPATCH_AUTHORIZED.
- DISPATCH_AUTHORIZED is not DISPATCH_CONFIRMED.
- DISPATCH_CONFIRMED is not DISPATCH_CLAIMED.
- DISPATCH_CLAIMED is not WORK_STARTED.
- WORK_STARTED is not COMPLETED.
- COMPLETED is not RECONCILED.

A missing acknowledgement must never be interpreted as proof
that the preceding operation did not happen.

A transport retry may retrieve or report the existing dispatch status,
but must not create a new execution authorization for the same operation.

If the worker claim store is unavailable, corrupted, rolled back
or cannot establish whether a dispatch was claimed, execution is denied
and the target remains quarantined pending operator reconciliation.

### 16.4 Runtime identity blocker

The requirement in sections 14 and 15 remains unresolved.

No implementation may assume that the runtime database role can read
PostgreSQL system_identifier with its current privileges.

Before implementation approval, evidence must establish that:

- Identity is obtained through the exact suite connection.
- The method satisfies least privilege.
- Expected identity comes from independent enrollment.
- Worker-controlled configuration cannot substitute the expected identity.
- All runtime connection entry points enforce the same guard.

No pg_monitor membership, broad role grant, database function,
migration or schema modification is authorized by this section.

If the requirements cannot be met safely, PostgreSQL integration remains blocked.

### 16.5 Audit anchor blocker

The host-managed audit service remains a candidate, not an approved implementation.

Before implementation approval, evidence must establish:

- Separate storage and security principal from the journal.
- Append and verification authorization boundaries.
- Monotonic checkpoint or equivalent rollback detection.
- Independently protected off-host or offline evidence.
- Backup, restoration and key recovery procedures.
- Failure behavior when the anchor is unavailable or inconsistent.

A second file or database under the same unrestricted principal
does not satisfy the independence requirement.

No production database dependency is permitted.

### 16.6 Precedence and consistency

This section clarifies sections 2, 3, 5, 6, 8, 9, 14 and 15.

Where earlier wording uses RUN_ACTIVE as a substitute for dispatch,
the explicit lifecycle states in sections 14–16 take precedence.

Where earlier worker lifecycle wording omits durable claim recording,
section 16.2 takes precedence.

The following invariants remain mandatory:

1. Durable admission precedes execution permission.
2. Durable dispatch authorization precedes capability delivery.
3. Worker claim is durable before work starts.
4. Duplicate delivery cannot cause a second execution.
5. Uncertain dispatch or transaction outcomes remain quarantined.
6. Runtime identity must be verified on the actual suite connection.
7. Journal and audit anchor retain separate security authorities.
8. Clearance requires authenticated evidence and reconciliation.
9. No supervisor dependency is introduced into normal website runtime.

### 16.7 Explicit status

This section is design-only.

It does not authorize supervisor implementation, PostgreSQL access,
role grants, database provisioning, migrations, seeds, browser E2E,
production configuration changes or changes to existing fail-closed guards.

Phase 3 remains NOT READY.

## 17. P0-B2.4 — Technical Validation Evidence Register

Status: EVIDENCE CHECKLIST — NOT APPROVED FOR IMPLEMENTATION

This register defines evidence required to close the two outstanding
technical blockers. It does not authorize database access, privilege
changes, supervisor implementation or infrastructure changes.

### 17.1 Runtime PostgreSQL identity

Required evidence:

- [ ] Identify the exact runtime connection creation path used by the suite.
- [ ] Demonstrate identity verification on that same physical connection.
- [ ] Demonstrate retrieval of PostgreSQL system_identifier with least privilege.
- [ ] Demonstrate retrieval and verification of the current database OID.
- [ ] Demonstrate binding to an independently enrolled deployment identity.
- [ ] Demonstrate that worker-controlled environment values cannot replace
      the independently approved expected identity.
- [ ] Enumerate every test-suite connection entry point.
- [ ] Demonstrate that unguarded connection paths are rejected.
- [ ] Demonstrate fail-closed behavior when identity retrieval or comparison fails.
- [ ] Record PostgreSQL version, role privileges and test evidence without
      exposing credentials or secret values.

Acceptance criteria:

- Identity is checked before any test query or mutation.
- The identity check and test execution use the same physical connection.
- No broad role membership is added merely to obtain identity evidence.
- No production database is accessed.
- No database grant, function, migration or schema change is made
  without separate approval.

### 17.2 Independent audit anchor

Required evidence:

- [ ] Identify the proposed journal storage boundary.
- [ ] Identify the anchor storage boundary and its physical location.
- [ ] Identify separate append and verification security principals.
- [ ] Demonstrate that the journal writer cannot silently rewrite anchor history.
- [ ] Demonstrate monotonic checkpoint or equivalent rollback detection.
- [ ] Demonstrate detection of missing, stale, modified and rolled-back evidence.
- [ ] Demonstrate fail-closed admission when anchor verification is unavailable.
- [ ] Test backup and restoration.
- [ ] Test key custody, rotation and recovery.
- [ ] Demonstrate independently protected off-host or offline checkpoint evidence.
- [ ] Document retention, monitoring and operator recovery procedures.

Acceptance criteria:

- Journal and anchor do not share the same unrestricted write authority.
- Journal rollback or missing history is detectable.
- Host compromise resilience is not claimed without independently
  protected off-host or offline evidence.
- Anchor failure cannot automatically clear quarantine.
- No production database dependency is introduced.

### 17.3 Evidence quality

For every validation item, record:

- Evidence identifier.
- Environment and version.
- Test procedure.
- Expected result.
- Actual result.
- Evidence location or artifact digest.
- Reviewer and review date.
- Limitations and unresolved risks.

Source inspection and mocks may support design review,
but do not establish PostgreSQL runtime identity, filesystem durability,
security-principal isolation or rollback resistance.

A failed, incomplete or ambiguous check remains OPEN.
No item may be marked PASS without reproducible evidence.

### 17.4 Explicit status

This register is a validation plan only.

It does not authorize implementation, PostgreSQL connections,
database grants, provisioning, migrations, seeds, production changes
or modification of existing fail-closed guards.

Phase 3 remains NOT READY.

## 18. P0-B2.5 — Same-Connection Runtime Attestation

### 18.1. Trạng thái

DESIGN AMENDMENT — NOT APPROVED FOR IMPLEMENTATION.

Mục tiêu là chứng minh danh tính của PostgreSQL runtime connection được sử dụng
thực tế bởi CakePHP integration suite. Việc xác minh trên một PDO preflight
connection riêng không đáp ứng yêu cầu này.

### 18.2. Ràng buộc bắt buộc

1. Attestation phải được thực hiện trên chính CakePHP Connection object mà
   integration suite sẽ sử dụng.
2. Attestation phải hoàn tất trước truy vấn nghiệp vụ, fixture mutation,
   transaction test hoặc worker dispatch.
3. Không được thay thế bằng kết quả preflight từ một connection khác.
4. Không được mở connection mới để xác minh rồi suy luận rằng connection
   nghiệp vụ có cùng danh tính.
5. Nếu connection bị reconnect, disconnect hoặc thay thế sau attestation,
   trạng thái attestation phải mất hiệu lực và suite phải dừng.
6. Attestation thất bại, thiếu dữ liệu hoặc có kết quả không nhất quán đều
   phải fail closed.

### 18.3. Các thuộc tính cần xác minh trên cùng connection

- PostgreSQL system_identifier.
- Database name và database OID.
- Server address và port theo target đã phê duyệt.
- Database role và schema identity theo chính sách runtime.
- Schema stamp revision v27.
- Schema manifest digest.
- Deployment identity được đăng ký độc lập với runtime connection.

Các giá trị runtime phải được đọc từ connection đang được attestation.
Expected values phải đến từ admission record được Supervisor phê duyệt,
không được lấy từ kết quả tự khai báo của worker hoặc từ chính target đang
được xác minh.

### 18.4. PostgreSQL system_identifier và quyền tối thiểu

Chưa xác nhận rằng clinic_txn_runtime có thể đọc system_identifier bằng
quyền hiện tại.

Không cấp SUPERUSER, pg_monitor hoặc membership quyền rộng chỉ để làm cho
integration preflight thành công.

Các phương án kỹ thuật được phép nghiên cứu:

- Cơ chế đọc có sẵn với quyền tối thiểu đã được PostgreSQL xác nhận.
- Một capability đọc chuyên biệt, nếu có thể chứng minh ranh giới bảo mật.
- Một SECURITY DEFINER wrapper chỉ trả về system_identifier, với owner,
  EXECUTE grant, search_path cố định, schema/function ownership,
  khả năng thay đổi hàm và audit được đánh giá độc lập.

SECURITY DEFINER không được mặc định xem là an toàn. Nếu wrapper đòi hỏi
quyền superuser, phải chứng minh rằng quyền đó không thể bị sử dụng để thực
hiện thao tác khác và không tạo đường nâng quyền cho runtime principal.

Nếu không chứng minh được quyền tối thiểu và ranh giới bảo mật, PostgreSQL
integration tiếp tục NOT READY.

### 18.5. Schema stamp và deployment identity

Schema stamp phải được đọc bằng cùng CakePHP connection sau khi xác minh
database identity.

Manifest digest và revision phải khớp với admission record đã được phê duyệt.

Deployment identity phải được đăng ký độc lập, có nguồn gốc và quy trình
enrollment được kiểm soát. Database name, OID hoặc system_identifier riêng
lẻ không thay thế deployment identity.

Không chấp nhận giá trị expected identity do worker tự chọn hoặc tự sửa.

### 18.6. Connection lifecycle

Attestation phải gắn với đúng connection instance và backend session.

Thiết kế cần xác định cách phát hiện:

- CakePHP reconnect hoặc driver reconnect.
- Connection object bị thay thế.
- Backend session thay đổi.
- Connection được dùng trước khi attestation hoàn tất.
- Connection khác bị sử dụng bởi ORM alias hoặc worker.
- Attestation record bị tái sử dụng giữa các run.

Không được tuyên bố cùng connection chỉ dựa trên cùng connection string,
cùng database name hoặc cùng application_name.

### 18.7. Tiêu chí nghiệm thu thiết kế

Chỉ xem xét implementation khi có bằng chứng cho tất cả điều kiện sau:

1. Xác định chính xác CakePHP connection được suite sử dụng.
2. Đọc system_identifier trên chính connection đó bằng quyền tối thiểu.
3. Xác minh database OID và endpoint trên chính connection đó.
4. Xác minh schema stamp và manifest digest trên chính connection đó.
5. Ràng buộc deployment identity với admission record được phê duyệt.
6. Ngăn worker tự thay đổi expected identity.
7. Phát hiện reconnect hoặc thay đổi backend session và buộc attestation lại.
8. Chứng minh mọi đường truy cập DB của suite đều tuân thủ guard.
9. Có kiểm thử fail-closed cho thiếu quyền, sai identity, sai stamp,
   reconnect và connection mismatch.
10. Có evidence record chứa procedure, expected/actual identity đã được
    kiểm soát, artifact digest, reviewer, thời điểm và giới hạn xác minh.

### 18.8. Giới hạn và trạng thái hiện tại

Source inspection và mock test không chứng minh được PostgreSQL runtime
identity, quyền thực tế, backend-session binding hoặc durability.

Chưa chạy PostgreSQL integration. Chưa thay đổi role, grant, function,
schema, migration hoặc database.

Các guard hiện tại trong bootstrap, runner và transaction suite phải
được giữ nguyên.

P0-B2.5 chỉ là thiết kế. Không được diễn giải thành implementation approval,
database verification hoặc Phase 3 PASS.



## 19. P0-B2.6 — Connection Lifecycle and Attestation Invalidation

**DESIGN AMENDMENT — NOT APPROVED FOR IMPLEMENTATION.**

### 19.1. Mục tiêu và phạm vi

Quy định vòng đời, xác thực danh tính và vô hiệu hóa attestation cho từng kết nối PostgreSQL được sử dụng trong Phase 3 integration harness.

Một attestation chỉ có giá trị đối với đúng connection object, backend session, worker và run/dispatch đã được Supervisor cho phép. Không được chuyển attestation giữa các connection hoặc tái sử dụng sau khi kết nối bị thay thế.

Phần này chỉ bổ sung thiết kế. Không cho phép mở khóa bất kỳ integration harness nào hiện đang bị chặn.

### 19.2. Bốn loại kết nối phải được xác thực độc lập

| Connection | Phạm vi | Yêu cầu |
|---|---|---|
| Suite CakePHP connection | Chạy test nghiệp vụ và transaction | Attest chính xác CakePHP Connection được suite sử dụng trước business query/mutation |
| Worker CakePHP connection | Chạy thao tác đồng thời | Attest riêng connection của từng worker; không kế thừa attestation của suite hoặc worker khác |
| Fixture PDO connection | Tạo và dọn fixture | Attest riêng PDO session; chỉ được thực hiện các fixture operation nằm trong scope đã được duyệt |
| Suite-lock PDO connection | Điều phối lease/lock của suite | Attest riêng PDO session; chỉ được thực hiện các thao tác điều phối được duyệt |

Mỗi kết nối phải đối chiếu với cùng một admission identity do Supervisor cấp, nhưng phải chứng minh danh tính trên chính session mà nó sử dụng.

Không được dùng kết quả preflight của một PDO connection để chứng minh danh tính cho CakePHP connection khác.

Không được dùng attestation của CakePHP connection để chứng minh danh tính cho fixture PDO hoặc suite-lock PDO.

### 19.3. Admission identity

Expected identity phải xuất phát từ admission record được Supervisor bảo vệ, không được lấy từ giá trị do worker tự khai báo hoặc tự ghi đè.

Admission identity tối thiểu phải liên kết:

- Supervisor run ID và dispatch ID.
- PostgreSQL system_identifier.
- Database name và database OID.
- Endpoint và port đã được duyệt.
- Independently enrolled deployment identity.
- Schema identity, schema revision và manifest digest.
- Connection class, worker identity và quyền thao tác được cấp.

Mọi thành phần identity bắt buộc bị thiếu, không xác minh được hoặc không khớp đều phải dẫn đến fail closed.

Không được coi database name, database OID hoặc endpoint riêng lẻ là bằng chứng đầy đủ về deployment identity.

### 19.4. Attestation trên chính runtime connection

Với Suite CakePHP và Worker CakePHP:

1. Tạo connection trong trạng thái chưa được attest.
2. Thực hiện handshake tối thiểu cần thiết để xác định backend session; handshake phải được phân loại rõ, không được xem là business operation.
3. Xác minh identity trên chính connection object sẽ được sử dụng.
4. Chỉ sau khi attestation thành công mới cho phép business query hoặc mutation.
5. Xác minh mọi ORM TableLocator alias và service table được sử dụng đều gắn với đúng connection đã attest.
6. Mọi connection hoặc alias mới phải được xác minh riêng trước khi sử dụng.

Backend session binding phải gắn ít nhất với connection object, backend PID và một session discriminator đủ tin cậy để phân biệt các session khác nhau.

`pg_backend_pid()` riêng lẻ không phải bằng chứng định danh session bền vững vì PID có thể được tái sử dụng sau khi session kết thúc.

Cơ chế session discriminator phải được đánh giá về độ tin cậy, khả năng truy xuất và quyền truy cập tối thiểu trước khi triển khai.

### 19.5. Reconnect và invalidation

Các sự kiện sau phải lập tức vô hiệu hóa attestation hiện tại:

- Driver disconnect hoặc reconnect.
- Connection object bị thay thế.
- Backend PID thay đổi.
- Backend session thay đổi hoặc không còn xác minh được.
- Connection bị đóng rồi mở lại.
- Connection state không thể đối chiếu với attestation record.
- TableLocator alias hoặc service sử dụng connection khác ngoài danh sách đã xác minh.

Sau invalidation:

- Không được tiếp tục business query hoặc mutation.
- Không được tự động tái sử dụng attestation cũ.
- Không được tự động reconnect rồi tiếp tục transaction.
- Không được tự động retry khi transaction outcome chưa rõ.
- Phải dừng worker/suite và chuyển run sang trạng thái cần reconciliation hoặc quarantine theo chính sách Supervisor.

Reconnect tạo một session mới ở trạng thái CONNECTED_UNATTESTED. Session mới chỉ được sử dụng sau khi có admission authorization phù hợp và attestation thành công ngay trên session đó.

### 19.6. Fixture PDO và suite-lock PDO

Fixture PDO phải có attestation riêng, giới hạn rõ các fixture operation được phép và có trách nhiệm cleanup/quarantine tương ứng.

Suite-lock PDO phải có attestation riêng và chỉ được dùng cho các thao tác lease/lock. Không được mặc nhiên cấp quyền fixture write cho connection này.

Nếu khả thi, quyền DB của suite-lock phải được tách khỏi quyền ghi fixture. Việc tách role hoặc privilege chỉ là yêu cầu thiết kế, không phải cho phép thay đổi role hoặc quyền DB hiện tại.

Hai loại PDO connection đều phải xác minh system_identifier, database OID, deployment identity và schema identity theo admission record. Preflight trên một connection khác không thay thế yêu cầu này.

### 19.7. Connection lifecycle state machine

Mỗi connection phải có lifecycle state riêng:

`CREATED` → `CONNECTED_UNATTESTED` → `ATTESTED` → `IN_USE`

Khi xảy ra disconnect, reconnect, session replacement hoặc identity uncertainty:

`IN_USE` → `INVALIDATED` → `STOPPED` hoặc `QUARANTINED`

Quy tắc bắt buộc:

- Attestation gắn với connection object identity, backend session, run ID và dispatch ID.
- Disconnect hoặc session replacement làm attestation hết hiệu lực.
- Connection mới không được kế thừa attestation của connection cũ.
- Không tự động chuyển từ INVALIDATED về ATTESTED.
- Không tự động clear quarantine sau restart hoặc lease expiry.
- Mọi transition phải có evidence đủ để reconciliation độc lập.

### 19.8. Least privilege và fail-closed

Không được cấp SUPERUSER, `pg_monitor` hoặc broad role membership chỉ để làm cho attestation thành công.

Quyền đọc system_identifier và các metadata cần thiết phải được nghiên cứu theo nguyên tắc least privilege. Nếu không chứng minh được quyền tối thiểu an toàn, PostgreSQL integration tiếp tục bị chặn.

Mọi đường tạo connection, reconnect, ORM access, worker dispatch và fixture operation phải được bảo vệ trước khi thực hiện business query/mutation.

Nếu không thể phát hiện reconnect đáng tin cậy, không thể chứng minh exact-session identity hoặc không thể kiểm soát toàn bộ connection path, phải fail closed.

### 19.9. Evidence và acceptance criteria

Trước khi xem xét triển khai, phải có evidence riêng cho từng loại connection:

- Connection class và owner.
- Run ID, dispatch ID và worker identity.
- Connection object/session binding.
- Expected identity và actual identity.
- Thời điểm attestation và kết quả xác minh.
- Bằng chứng phát hiện disconnect/reconnect/session replacement.
- Bằng chứng attestation cũ không được tái sử dụng.
- Bằng chứng fail-closed khi identity hoặc privilege không hợp lệ.
- Bằng chứng ORM alias/service không thể âm thầm chuyển sang connection chưa attest.
- Reviewer, thời điểm review và artifact digest.

Source inspection, mock tests hoặc preflight trên connection khác không chứng minh được exact-session runtime attestation, reconnect detection hoặc PostgreSQL isolation.

Chỉ được xem xét mở khóa integration khi cả bốn loại connection đều có evidence đạt yêu cầu và quy trình quarantine/reconciliation đã được xác minh độc lập.

### 19.10. Giới hạn và điều cấm

Phần thiết kế này KHÔNG cho phép:

- Kết nối hoặc kiểm tra production database `clinic_booking`.
- Chạy PostgreSQL integration test.
- Chạy migration, seed hoặc fixture trên DB.
- Thay đổi role, privilege, function, schema hoặc database.
- Gỡ unconditional guard trong bootstrap, test suite hoặc worker.
- Bỏ qua API–DB binding hoặc runtime identity verification.
- Tự động retry transaction có outcome chưa xác định.
- Tự động clear quarantine.
- Chạy browser E2E.
- Stage, commit hoặc push.

**Kết luận:** P0-B2.6 là thiết kế vòng đời connection và invalidation. Không phải implementation approval, không phải bằng chứng PostgreSQL runtime đã được xác minh và không làm thay đổi trạng thái nghiệm thu Phase 3.

## 20. P0-B2.9 — Windows–Linux Supervisor Transport Decision Record

### 20.1. Status and scope

Status: DESIGN AMENDMENT — NOT APPROVED FOR IMPLEMENTATION.

Purpose:
- Record the Windows host and Linux Docker Desktop/WSL2 transport constraints.
- Compare candidate communication architectures between the Windows Supervisor and Linux worker.
- Define security, failure-handling and validation requirements before selecting a transport.

This section does not authorize:
- Creating or exposing a listener, port, proxy, socket, pipe or service.
- Changing Docker Compose, Docker networks, Windows Firewall, WSL2 or Docker Desktop.
- Starting containers, workers, APIs or external services.
- Granting Docker socket access or additional PostgreSQL privileges.
- Running database tests, migrations, seeds or production operations.
- Removing existing integration guards or claiming Phase 3 PASS.

### 20.2. Verified environment facts

The following facts were observed during read-only inspection:

- Host OS: Windows 11 Home Single Language, build 26200, 64-bit.
- Docker context: desktop-linux.
- Docker client: 29.9.2, Windows/amd64.
- Docker server: 29.9.2, Linux/amd64.
- Docker engine kernel: Linux on WSL2.
- WSL default distribution: Ubuntu, WSL2, currently stopped.
- Docker-managed distribution: docker-desktop, WSL2, currently running.
- Docker engine root: /var/lib/docker.

Compose source inspection showed:
- edge network is not internal.
- backend network is configured internal: true.
- postgres_admin is not configured internal.
- frontend is attached to edge.
- backend is attached to edge and backend.
- queue_worker is attached to edge and backend.
- postgres is attached to backend and postgres_admin.
- redis is attached to backend.
- queue_scheduler is attached to backend.

These are host and source configuration observations. They do not prove live endpoint reachability, firewall behavior, routing, isolation, or transport security.

### 20.3. Security boundary

The Supervisor is intended to remain an independently controlled Windows host process.

The worker is expected to execute in the Linux Docker environment.

The communication channel is a privileged control-plane boundary, not an application API and not a general-purpose management channel.

Mandatory principles:
- No Docker socket access for the worker.
- No direct worker write access to the Supervisor journal.
- No unauthenticated listener or anonymous control endpoint.
- No trust based solely on source IP, Docker network membership, hostname or container identity string.
- No assumption that Windows Named Pipes are directly accessible from Linux containers.
- No assumption that host loopback is reachable from a container.
- No use of the existing edge, backend or postgres_admin network as an automatically trusted Supervisor channel.
- No broad network attachment merely to make transport work.
- Transport authentication must be independent of worker-supplied target identity.
- Transport authorization must be bound to the Supervisor admission record, dispatch ID, nonce, worker identity, target identity and permitted operation scope.

### 20.4. Candidate A — Windows Host Broker with mutual TLS

Description:
- A Windows-hosted broker accepts narrowly scoped requests from an authorized Linux worker.
- The channel uses mutual TLS with independently provisioned client and server identities.
- The broker validates each request against the durable Supervisor admission and dispatch state.
- The broker does not expose arbitrary host commands, filesystem access, Docker control or database access.

Advantages:
- Keeps the Supervisor and its journal outside Docker.
- Supports mutual peer authentication and encrypted transport.
- Allows explicit request authorization, replay protection, rate limits and bounded message schemas.
- Can separate transport handling from admission, dispatch and quarantine decisions.

Risks and unresolved questions:
- Linux container to Windows host routing must be established empirically for the actual Docker Desktop configuration.
- Host firewall and listener binding must be constrained without accidentally exposing the broker to untrusted interfaces.
- Certificate issuance, storage, rotation, revocation and recovery require an approved key-management design.
- Broker compromise must not permit arbitrary journal mutation or bypass Supervisor authorization.
- TLS alone does not provide durable dispatch semantics or prove worker process integrity.

Assessment:
- Preferred candidate for further design and isolated transport validation.
- Not selected and not approved for implementation.

### 20.5. Candidate B — Published TCP endpoint with restricted exposure

Description:
- A narrowly scoped Windows-host endpoint is made reachable from the Linux Docker environment through a deliberately configured and tested network path.
- Mutual TLS and application-level dispatch authorization remain mandatory.

Advantages:
- Uses well-understood TCP/TLS protocols.
- Can be tested independently from the Supervisor state machine.
- Avoids requiring direct Windows Named Pipe access from Linux.

Risks and unresolved questions:
- Docker Desktop port publishing and host-to-container/container-to-host behavior must be validated for this exact environment.
- Binding to 0.0.0.0 may expose the endpoint beyond the intended container boundary.
- Binding only to 127.0.0.1 may make the endpoint unreachable from the container.
- Firewall rules, interface selection, NAT behavior and IPv4/IPv6 behavior require explicit evidence.
- Published ports must not be treated as authentication or authorization.

Assessment:
- Technically plausible but has a larger exposure and configuration risk.
- Do not publish a port until a threat model and a restricted reachability test are approved.

### 20.6. Candidate C — Windows-managed intermediary or proxy

Description:
- A Windows-managed intermediary terminates or brokers communication between the Linux worker and the Supervisor.
- The intermediary exposes only a narrow authenticated protocol and forwards authorized requests to the Supervisor through a locally controlled mechanism.

Advantages:
- Can isolate Windows-specific IPC from the Linux worker.
- May allow the Supervisor to avoid directly exposing its internal control interface.
- Can provide a clear trust boundary between transport and authorization.

Risks and unresolved questions:
- Adds another privileged component, process lifecycle and failure mode.
- Its own identity, ACL, update, logging and recovery controls must be designed.
- A proxy must not become an authorization bypass or a second source of truth.
- Windows-to-Linux and proxy-to-Supervisor behavior both require independent validation.
- Named Pipe usage is only a candidate for the Windows-local side; it is not assumed to cross the Linux container boundary.

Assessment:
- Viable fallback if Candidate A cannot satisfy the required isolation or operational constraints.
- Not selected and not approved for implementation.

### 20.7. Comparative decision matrix

| Criterion | Candidate A: Host Broker mTLS | Candidate B: Published TCP | Candidate C: Managed intermediary |
|---|---|---|---|
| Supervisor remains on Windows | Yes | Yes | Yes |
| Mutual authentication | Required | Required | Required on each trust boundary |
| Network exposure | Must be tightly bound | Published endpoint risk | Depends on both links |
| Additional privileged component | Broker | Endpoint service | Proxy/intermediary |
| Docker socket required | No | No | No |
| Linux-to-Windows reachability proven | No | No | No |
| Durable dispatch semantics | Separate journal required | Separate journal required | Separate journal required |
| Current decision | Preferred candidate for validation | Conditional alternative | Conditional fallback |

No candidate currently meets the evidence threshold for implementation approval.

### 20.8. Mandatory protocol requirements

Any selected transport must enforce:

1. Mutual peer authentication with independently provisioned identities.
2. Authorization against a Supervisor-issued dispatch record.
3. Unique dispatch ID and cryptographically strong nonce.
4. Replay detection across worker retries and Supervisor restarts.
5. Binding to worker identity, target identity and exact operation scope.
6. Strict request schema and maximum message size.
7. Bounded connection, read and response timeouts.
8. Rate limiting and concurrent request controls.
9. Explicit protocol versioning and rejection of unknown or downgraded versions.
10. No arbitrary command execution, arbitrary path access or generic proxying.
11. No direct worker access to the Supervisor journal or audit-anchor credentials.
12. No automatic retry when the dispatch or transaction outcome is unknown.
13. Transport failure must deny new execution authorization.
14. Any ambiguous dispatch outcome must be reconciled or quarantined; it must not be silently replayed.
15. Security-relevant events must be recorded in the independently controlled audit design.

Transport-level acknowledgement is not proof that business work started, completed or committed.

### 20.9. Failure and recovery behavior

The following cases must fail closed:

- Client or server certificate missing, invalid, expired or revoked.
- Peer identity does not match the admitted worker.
- Dispatch ID, nonce, target or scope does not match the admission record.
- Duplicate or replayed dispatch request.
- Supervisor journal unavailable or inconsistent.
- Independent audit anchor unavailable or inconsistent.
- Worker reconnects after an unknown dispatch outcome.
- Timeout occurs after the request may have reached the Supervisor.
- Transport protocol version or request schema is unsupported.
- Host firewall, Docker Desktop forwarding or intermediary behavior is ambiguous.
- Supervisor restarts while a dispatch is unresolved.

No automatic retry, lease renewal, quarantine clearance or work resumption is permitted solely because transport connectivity returns.

### 20.10. Validation plan — offline and isolated only

Before implementation approval, validation must be split into independent evidence stages.

Stage A — Protocol and state-machine tests:
- Authentication failure.
- Wrong worker, target, dispatch ID or scope.
- Replayed nonce and duplicate dispatch ID.
- Malformed, oversized and unsupported requests.
- Timeout before receipt and timeout after possible receipt.
- Concurrent requests for the same dispatch.
- Supervisor restart with unresolved dispatch.
- Journal and audit-anchor unavailable.
- Fail-closed behavior and quarantine persistence.

Stage B — Windows host transport tests:
- Confirm listener binding and interface exposure.
- Confirm Windows Firewall behavior.
- Confirm peer authentication and certificate lifecycle.
- Confirm timeout, disconnect and restart behavior.
- Confirm no arbitrary host command or filesystem capability.

Stage C — Docker Desktop/WSL2 reachability tests:
- Use a dedicated synthetic test worker only after separate approval.
- Confirm the actual Linux-to-Windows route and destination binding.
- Confirm the channel cannot be reached through unintended interfaces.
- Confirm the worker cannot access Docker control interfaces or Supervisor journal storage.
- Confirm network and host restart behavior.
- Capture reproducible evidence without using production services or databases.

Stage D — Security review:
- Review broker/intermediary privilege boundaries.
- Review certificate issuance, rotation, revocation and recovery.
- Review audit separation and tamper evidence.
- Review replay and unknown-outcome handling.
- Review firewall and network exposure.
- Review operator recovery and quarantine clearance.

Mocks and offline tests prove protocol logic only. They do not prove Windows ACLs, Docker Desktop forwarding, WSL2 routing, real peer authentication, host isolation or durable recovery.

### 20.11. Required evidence record

Each validation result must record:
- Test procedure and version.
- Host, Docker Desktop, Docker Engine and WSL2 versions.
- Expected and observed interface/address exposure, with sensitive values redacted.
- Worker and broker identity configuration identifiers, never private keys or secrets.
- Authentication, authorization and replay test results.
- Timeout and restart behavior.
- Firewall and isolation evidence.
- Artifact hashes.
- Reviewer and review date.
- Limitations and unresolved findings.

A successful connectivity test alone is not security approval.

### 20.12. Decision and implementation gates

Current decision:
- Candidate A is the preferred candidate for further validation.
- Candidate B remains a conditional alternative.
- Candidate C remains a conditional fallback.
- No transport is selected for implementation.

Required gates before implementation:
1. Approve the threat model and transport trust boundaries.
2. Validate Windows host broker binding and firewall restrictions.
3. Validate Linux-to-Windows reachability on the actual Docker Desktop/WSL2 environment.
4. Approve certificate issuance, storage, rotation and revocation.
5. Complete replay, timeout, restart and unknown-outcome tests.
6. Verify worker isolation from Docker socket, Supervisor journal and audit-anchor credentials.
7. Complete independent security review.
8. Obtain explicit implementation approval.

Until all gates are satisfied:
- Keep all existing integration and worker guards unchanged.
- Keep PostgreSQL runtime attestation blocked.
- Do not create or expose a listener, port, proxy, socket or service.
- Do not change Docker networks or Compose configuration.
- Do not modify database roles, functions, schema or data.
- Do not claim Supervisor durability, transport security or Phase 3 PASS.

Final status: P0-B2.9 DESIGN ONLY — TRANSPORT NOT SELECTED — NOT APPROVED FOR IMPLEMENTATION.

## 21. P0-B2.10 — Consolidated Implementation Readiness Gate

### 21.1. Status and scope

Status: CONSOLIDATED READINESS REVIEW — DESIGN ONLY — NOT APPROVED FOR IMPLEMENTATION.

This section consolidates the readiness findings from P0-B1 and P0-B2.1 through P0-B2.9.

It is a decision record based on available design documents and source-inspection evidence. It does not claim runtime verification, PostgreSQL integration readiness, Supervisor durability, or transport security.

Scope:
- Review existing design decisions and evidence.
- Identify implementation blockers and required closure evidence.
- Establish GO/NO-GO boundaries.
- Preserve all existing integration, worker and database safety guards.

### 21.2. Consolidated readiness matrix

| Area | Available evidence | Decision |
|---|---|---|
| Independent Supervisor architecture | P0-B1 and P0-B2 design documents | GO for design review only |
| Persistent quarantine and recovery | State model, journal requirements and failure matrix | NO-GO pending durability validation |
| Dispatch and nonce lifecycle | Dispatch state machine and duplicate-delivery rules | NO-GO pending durable worker-claim validation |
| PostgreSQL target identity | Same-connection attestation design | NO-GO pending runtime proof |
| Connection lifecycle | Four connection classes and invalidation rules | NO-GO pending reconnect and session validation |
| ORM connection consistency | Source inspection of aliases and transactional audit writer | PARTIAL; source evidence only |
| Independent audit anchor | Storage, principal separation and checkpoint requirements | NO-GO pending architecture selection and validation |
| Windows–Linux transport | Three candidates assessed; none selected | NO-GO |
| Authentication and key lifecycle | Protocol requirements documented | NO-GO pending approval and validation |
| Operator admission and clearance | Roles and clearance requirements documented | NO-GO pending governance approval |
| Offline validation | Test plan and evidence requirements documented | PARTIAL; no durability or isolation proof |

### 21.3. Mandatory implementation blockers

The following blockers must be closed before Supervisor implementation can be approved:

1. Journal durability:
   - Demonstrate crash and restart recovery.
   - Validate corruption detection and fail-closed behavior.
   - Validate storage permissions, backup and restoration.
   - Prove unresolved execution records cannot silently become CLEAN.

2. Independent audit anchor:
   - Select storage and security authority independent of the normal journal write path.
   - Validate principal separation and append/verification permissions.
   - Demonstrate monotonic checkpoints and rollback detection.
   - Approve backup, restore, key custody and off-host/offline evidence procedures.

3. Windows–Linux transport:
   - Select a transport only after validating the actual Windows, Docker Desktop and WSL2 boundary.
   - Validate peer authentication, integrity, replay resistance and restrictive exposure.
   - Validate timeout, restart and unknown-outcome behavior.
   - Do not expose a listener, port, proxy or service before explicit approval.

4. PostgreSQL runtime attestation:
   - Prove attestation occurs on the exact physical connection used by the suite or worker.
   - Verify system_identifier, database name and OID, deployment identity and schema stamp.
   - Verify least-privilege access.
   - Fail closed when any required identity attribute is missing or mismatched.

5. Connection lifecycle:
   - Independently attest suite CakePHP, worker CakePHP, fixture PDO and suite-lock PDO connections.
   - Detect reconnect, replacement connection and backend session changes.
   - Invalidate attestation on lifecycle changes.
   - Prove ORM aliases and transactional audit writes use the intended attested connection.

6. Worker dispatch and recovery:
   - Prove durable dispatch claim before work begins.
   - Reject duplicate claims without starting a second execution.
   - Quarantine unresolved outcomes after worker or Supervisor restart.
   - Do not automatically resume or retry an ambiguous transaction outcome.

7. Operator governance:
   - Approve admission and clearance authorities.
   - Define separation of duties for high-risk targets.
   - Approve authentication, certificate/key custody, rotation and revocation.
   - Define evidence review and quarantine-clearance procedures.

### 21.4. Required closure evidence

Each blocker closure record must include:
- Design or implementation version.
- Exact validation procedure and isolated target scope.
- Expected and observed result.
- Artifact digest and reproducible evidence location.
- Reviewer and review date.
- Failure cases exercised.
- Known limitations and unresolved risks.

Source inspection, mocks, unit tests and successful connectivity checks do not independently prove PostgreSQL identity, physical connection binding, filesystem durability, transport security or rollback resistance.

A blocker must not be marked closed solely because its design document or test plan exists.

### 21.5. GO / NO-GO decisions

GO:
- Continue read-only source inspection.
- Continue design consistency review.
- Prepare offline tests that do not weaken existing guards.
- Prepare operator decision records and evidence templates.

NO-GO:
- Implement or deploy the Supervisor.
- Change worker or integration guards.
- Enable PostgreSQL integration execution.
- Change database roles, functions, schema, migrations or data.
- Change Docker networks, Compose configuration or publish ports.
- Start listeners, proxies or background services.
- Run browser E2E by bypassing existing preflight protections.
- Claim exactly-once execution or Phase 3 completion without evidence.

### 21.6. Phase 3 status boundary

The existing Phase 3 findings remain unchanged:
- Batch 4A: NOT READY.
- Batch 4B: NOT READY.
- Batch 4C: NOT READY.
- PostgreSQL integration: BLOCKED.
- Browser E2E: BLOCKED.
- Schema application on the target database: NOT VERIFIED.
- Phase 3 overall: NOT READY.

This consolidated review does not upgrade any prior test result or readiness status.

### 21.7. Reassessment criteria

A new readiness review may be requested only after:
1. The mandatory implementation blockers have documented closure evidence.
2. The relevant operator decisions have explicit approval.
3. The validation environment and target identity can be independently verified.
4. Existing safety guards remain effective throughout validation.
5. An independent reviewer has assessed the evidence and unresolved risks.

Any failed, ambiguous or unavailable verification keeps the affected capability NO-GO.

### 21.8. Final decision

P0-B2.10: CONSOLIDATED DESIGN REVIEW COMPLETE — OVERALL NO-GO FOR IMPLEMENTATION.

Supervisor implementation is not approved.
PostgreSQL integration remains blocked.
Browser E2E remains blocked.
Phase 3 remains NOT READY.

No database, Docker, worker, integration guard or application runtime changes are authorized by this section.


## 22. P0-B2.11 — Seed Prototype Gap Assessment

**Status: SOURCE REVIEW COMPLETE — RUNTIME NOT IMPLEMENTED — NOT APPROVED FOR IMPLEMENTATION**

### 22.1. Review Scope

Static source inspection of:

- `infrastructure/phase3-synthetic/browser-e2e/redesign/`
- `infrastructure/phase3-synthetic/browser-e2e/redesign/seed-package/`
- Related browser E2E tests and CLI wiring references.

This assessment does not claim that every possible implementation location in the repository has been exhaustively inspected. No database connection, seed execution, browser execution, credential access, or external service was performed.

### 22.2. Confirmed Source Findings

1. `seed-cli.js` validates the request but intentionally blocks execution.
2. `executeSeedPrototype()` is referenced by tests; no production/runtime caller was found in the inspected scope.
3. `readCredentials()` validates a credential envelope and file properties but is not wired into `executeSeedPrototype()`.
4. The credential reader does not establish independent credential provenance, signature authenticity, host-side mount provenance, or parent-path integrity.
5. `executeSeedPrototype()` delegates approval verification and session creation to injected adapters. No independently trusted implementations of `verifyApproval()` or `open()` were found in the inspected scope.
6. `PostgresSession` accepts an injected client. No actual client factory was found in the inspected scope.
7. `PostgresSession` does not implement `seedCase()`. Existing seed-engine tests supply a mock implementation, so they do not verify a complete adapter contract.
8. The seed engine does not establish that the fixture writer uses the exact physical connection that passed identity attestation.
9. Database-ledger reconciliation alone does not establish an independent commit outcome.
10. Existing tests use mocks and do not constitute real PostgreSQL or Browser E2E evidence.

### 22.3. Required Closure Criteria

Before any implementation approval:

- Define an independently trusted credential issuance and provenance mechanism.
- Bind credential identity, deployment enrollment, target identity, and expiry to an independently verified admission record.
- Define an independently authenticated approval mechanism, including issuer identity, integrity protection, expiry, scope, and replay protection.
- Implement and review a concrete adapter factory with explicit ownership of the PostgreSQL client lifecycle.
- Define and test a complete session contract, including `seedCase()`.
- Prove that attestation, fence locking, fixture writes, and transaction control use the same verified physical connection.
- Define connection replacement, reconnect, backend-session change, and uncertain transaction outcome handling.
- Provide independent reconciliation and durable audit evidence; do not infer exactly-once execution.
- Verify least-privilege access for every identity query without granting broad privileges merely to pass attestation.
- Obtain independent review and evidence before enabling any runtime path.

### 22.4. Evidence Classification

| Area | Assessment |
|---|---|
| CLI execution | Intentionally blocked |
| Seed engine runtime wiring | Not found in inspected scope |
| Credential reader integration | Not wired |
| Credential provenance | Not verified |
| Approval authenticity | Not implemented / not verified |
| PostgreSQL client factory | Not found in inspected scope |
| Seed writer contract | Incomplete |
| Same-connection write binding | Not verified |
| Independent transaction reconciliation | Incomplete |
| Real PostgreSQL evidence | Not available |
| Browser E2E evidence | Not available |

### 22.5. Safety Decision

- Supervisor implementation: NO-GO.
- PostgreSQL integration: BLOCKED.
- Browser E2E: BLOCKED.
- Phase 3: NOT READY.

This section records design and evidence gaps only. It does not authorize implementation, database access, migrations, seeds, role or privilege changes, network changes, service startup, guard modification, or browser execution.
## 23. P0-B2.12 — Consolidated Seed Runtime and Lifecycle Consistency Amendment

**Status: DESIGN CONSISTENCY AMENDMENT — NOT APPROVED FOR IMPLEMENTATION**

### 23.1. Purpose and scope

This amendment consolidates lifecycle terminology and incorporates the seed prototype findings from section 22 into the implementation readiness requirements.

It is an append-only clarification. It does not authorize implementation, runtime execution, database access, migration, seed execution, service startup, or modification of existing safety guards.

Sections 14–16 remain authoritative for dispatch lifecycle semantics. Section 22 remains the source assessment for the inspected seed prototype.

### 23.2. Canonical authorization and execution semantics

The following distinctions are mandatory:

- `RUN_ACTIVE` is a summary indicator that admission has been durably recorded. It is not execution permission.
- `READY` indicates protocol or worker readiness only. It does not authorize database access, dispatch, or business execution.
- `PREFLIGHTED` means the required preflight checks have succeeded. It does not prove dispatch.
- `DISPATCH_AUTHORIZED` means the Supervisor has durably committed the scoped dispatch authorization, nonce consumption, and dispatch ID.
- Dispatch capability delivery is a separate transport event. Durable authorization does not prove that the worker received the capability.
- `DISPATCH_CONFIRMED` records authenticated worker receipt.
- `DISPATCH_CLAIMED` requires a durable worker-side claim for the matching dispatch ID.
- `WORK_STARTED` requires durable worker evidence that the authorized operation has begun.
- `COMPLETED` records the worker's completion report. It does not establish independent reconciliation.
- `RECONCILED` requires independent evidence that the execution and relevant target outcome have been reconciled.
- `QUARANTINED` applies whenever dispatch, execution, transaction outcome, or recovery state remains uncertain.

Only a valid, integrity-protected, scoped dispatch capability issued after durable dispatch authorization may authorize the worker to begin the specifically approved operation.

A `READY` message, lease, admission record, transport acknowledgement, or `RUN_ACTIVE` indicator must never be accepted as a substitute for that capability.

The worker must complete the required runtime identity attestation on the exact connection before any business query or mutation. No connection may inherit attestation from another connection or session.

### 23.3. Seed runtime blockers incorporated into consolidated readiness

The findings in section 22 are mandatory implementation blockers, not informational observations.

The consolidated readiness review must include:

1. Credential provenance:
   - Establish independently verifiable credential issuance and provenance.
   - Bind credential identity, deployment enrollment, target identity, and expiry to the approved admission record.
   - Do not treat file permissions, read-only mounts, or envelope validation alone as proof of independent provenance.

2. Approval authenticity:
   - Establish an independently trusted approval verifier.
   - Verify issuer identity, integrity, expiry, operation scope, target binding, and replay protection.
   - Do not trust an injected adapter merely because it returns an approval result.

3. PostgreSQL client lifecycle:
   - Provide a reviewed concrete client factory.
   - Define client ownership, connection creation, closure, replacement, and failure behavior.
   - Do not infer a working runtime path from the presence of the `pg` package dependency.

4. Complete session contract:
   - Define and verify the complete session interface, including `seedCase()`.
   - Ensure every operation is bound to the exact verified physical connection.
   - Ensure transaction control, fence locking, identity attestation, and fixture writes cannot silently use different connections.

5. Transaction outcome and reconciliation:
   - Treat unknown commit or rollback outcomes as uncertain.
   - Provide independent reconciliation and durable audit evidence.
   - Do not infer an independent commit outcome from the database ledger alone.
   - Do not claim exactly-once execution.

6. Runtime wiring:
   - Verify every permitted runtime entry point and its authorization boundary.
   - Keep the existing blocked CLI and Browser E2E preflight protections intact until all required evidence and approvals exist.

### 23.4. Consolidated readiness matrix amendment

The following rows supplement the readiness matrix in section 21.2:

| Area | Current evidence | Decision |
|---|---|---|
| Seed CLI | Execution intentionally blocked | NO-GO |
| Seed engine runtime wiring | No runtime caller found in inspected scope | NO-GO |
| Credential provenance | Not independently verified | NO-GO |
| Approval authenticity | Independent verifier not established | NO-GO |
| PostgreSQL client factory | Not found in inspected scope | NO-GO |
| Session contract | `seedCase()` missing from inspected PostgresSession implementation | NO-GO |
| Same-connection fixture writes | Not verified | NO-GO |
| Independent transaction reconciliation | Incomplete | NO-GO |
| Runtime seed evidence | No real PostgreSQL execution evidence | NO-GO |

These findings do not imply that uninspected repository locations have been proven not to contain implementations. Any future closure must identify the exact implementation location and provide reproducible evidence.

### 23.5. Required closure evidence

Before any affected capability can be reconsidered:

- Identify the exact source files, entry points, adapters, and runtime call paths.
- Provide reviewed credential and approval trust boundaries.
- Demonstrate the complete session contract and client lifecycle.
- Demonstrate same-physical-connection binding for attestation, fence locking, fixture writes, and transaction control.
- Exercise connection replacement and uncertain transaction outcomes in an appropriately isolated environment.
- Provide independent reconciliation and audit evidence.
- Record expected results, observed results, artifact digests, limitations, reviewer, and review date.
- Obtain explicit operator approval before any previously prohibited runtime or environment action.

Source inspection, mocks, package dependencies, and design documents alone do not close these blockers.

### 23.6. Precedence and consistency

This amendment supplements sections 16, 21, and 22.

- Section 16 remains authoritative for run and dispatch lifecycle distinctions.
- Section 21 remains the consolidated implementation readiness decision.
- Section 22 remains the source assessment of the inspected seed prototype.
- This section incorporates section 22 findings into future readiness reassessment.
- No earlier GO for design review may be interpreted as approval for runtime implementation.
- Any conflict or uncertainty must be resolved conservatively; the affected capability remains NO-GO.

### 23.7. Explicit safety decision

The overall decision remains unchanged:

- Supervisor implementation: NO-GO.
- PostgreSQL integration: BLOCKED.
- Browser E2E: BLOCKED.
- Batch 4A, 4B, and 4C: NOT READY.
- Target database schema application: NOT VERIFIED.
- Phase 3 overall: NOT READY.

This amendment authorizes documentation consistency review only. It does not authorize code changes, database access, migrations, seeds, role or privilege changes, Docker changes, network exposure, service startup, worker execution, browser execution, guard modification, staging, or commits.
## 24. P0-B2.13 — READY Authorization Terminology and Readiness Matrix Precedence

**Status: APPEND-ONLY TERMINOLOGY CLARIFICATION — NOT APPROVED FOR IMPLEMENTATION**

### 24.1. Purpose

This amendment resolves the terminology ambiguity between the phrase "Worker receives READY authorization" in section 16.2 and the explicit READY semantics in section 23.2.

It also establishes how the consolidated readiness matrix in section 21 must be interpreted after the seed runtime findings in section 22 and the amendment in section 23.

This section does not authorize implementation, runtime execution, database access, migration, seed execution, service startup, or modification of existing safety guards.

### 24.2. Canonical meaning of READY

For all design, implementation, review, and future evidence:

- `READY` is a worker readiness or protocol handshake state only.
- `READY` confirms neither admission nor dispatch authorization.
- `READY` does not grant database access, business-operation permission, or permission to begin execution.
- The phrase "READY authorization" in section 16.2 must be interpreted as a READY readiness handshake, not as an authorization grant.
- Any implementation or test that treats READY as an execution capability, dispatch authorization, or substitute for a scoped dispatch capability is non-conforming.

The worker may proceed beyond readiness only after the separately defined admission, preflight, dispatch authorization, capability validation, durable claim, and runtime identity requirements have been satisfied.

No implicit authorization may be inferred from message order, transport receipt, lease ownership, or worker availability.

### 24.3. Lifecycle precedence

The canonical lifecycle distinctions in section 23.2 govern interpretation of lifecycle terminology throughout this document.

Section 16 remains the primary description of lifecycle ordering, durability boundaries, recovery behavior, and quarantine requirements.

Where earlier wording is ambiguous:

1. READY means readiness only.
2. Admission is not dispatch authorization.
3. Durable dispatch authorization is not proof of capability delivery.
4. Authenticated receipt is not proof of durable worker claim.
5. Durable worker claim is not proof that work has started.
6. Work completion is not independent reconciliation.
7. Any uncertain dispatch or transaction outcome remains quarantined pending authorized reconciliation.

No earlier wording may weaken these distinctions.

### 24.4. Readiness matrix precedence

The consolidated readiness decision in section 21 must be read together with:

- Section 22: Seed Prototype Gap Assessment.
- Section 23.3–23.5: Seed runtime blockers, supplemental readiness matrix, and required closure evidence.
- Section 24: READY terminology and lifecycle interpretation.

Section 21.2 remains the original consolidated matrix. Section 23.4 supplements that matrix with additional mandatory blockers; it does not silently rewrite or remove the original entries.

A readiness review is incomplete if it evaluates section 21.2 without considering the applicable blockers and closure criteria in sections 22 and 23.

A capability may not be upgraded to GO solely because an original matrix row appears satisfied while a related supplemental blocker remains open.

### 24.5. Evidence and approval boundary

Any future proposal to close these findings must:

- Identify the exact requirement being closed.
- Provide reproducible evidence for that requirement.
- Distinguish source inspection, mocked tests, offline tests, and real isolated runtime evidence.
- Record unresolved limitations and uncertain outcomes.
- Obtain explicit operator approval before any action previously prohibited by the safety boundaries.

This amendment itself is documentation-only and is not evidence that any runtime blocker has been resolved.

### 24.6. Explicit safety decision

The existing decisions remain unchanged:

- Supervisor implementation: NO-GO.
- PostgreSQL integration: BLOCKED.
- Browser E2E: BLOCKED.
- Batch 4A, 4B, and 4C: NOT READY.
- Target database schema application: NOT VERIFIED.
- Phase 3 overall: NOT READY.

No code, database, migration, seed, role, privilege, Docker, network, service, worker, browser, guard, staging, or commit operation is authorized by this amendment.
