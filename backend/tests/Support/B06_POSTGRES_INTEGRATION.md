# B-06 PDO PostgreSQL integration — blocked harness specification

Status: **NOT RUN / NOT AUTHORIZED**. The PHP runner is deliberately blocked,
even with an operator approval. It does not read configuration, open a
connection, run tests, create fixtures, alter schema or clean up data.
`B06IntegrationEvidence` compares supplied data offline; it does not obtain
evidence, authenticate approval, verify a database or enable the runner.
Its unit tests are not PostgreSQL integration tests.

## Approval and preflight source status

`B06ApprovalGuard` provides detached Ed25519 signature verification and
offline comparison of decoded scope/time fields. It is not an approval
mechanism: issuer-to-key trust, canonical signed-payload decoding, principal
authentication, target digest binding, authority revocation and atomic
single-use claims are not implemented. Empty discrepancy results do not
grant approval. No approval was created for its negative tests.

`B06PreflightAssessment` only compares supplied evidence and exposes an
unconditional write refusal. It has no PDO or live catalog adapter and cannot
prove identity, TLS, role, RLS, index definitions or session continuity.
Matching caller-provided session strings do not prove a PDO was not replaced
or reconnected. Both components are disconnected from the refusal-only
runner and must not be used to open it.

An eventual authorization path must verify the exact signed bytes against an
independently pinned issuer key, strictly decode one unambiguous schema,
bind an independently authenticated approver to its role and target digest,
then atomically check revocation and consume the unique approval/run ID in a
trusted store. Store errors, duplicate claims, stale evidence, clock uncertainty
or revocation must fail closed. Recheck validity before each write; preventing
a revocation/expiry race requires a reviewed fencing/serialization design,
not an unchecked boolean or a cached approval.

## Required implementation before any runtime approval

1. Define and independently review a trusted operator approval mechanism with
   explicit scope, issuer verification, fresh target identity, expiry,
   revocation and write/failure-injection authorization. A JSON `APPROVED`
   flag or caller-supplied check booleans alone are not authorization.
2. Implement a read-only live preflight, using independently authenticated
   primary identity, on **each** fresh non-persistent dedicated PDO used by a
   test. Bind the approved host/port, TLS peer, cluster system identifier,
   database name/OID, schema OID, `check_ins` relation OID, PostgreSQL version,
   effective role and time window. Reject `clinic_booking` regardless of name
   pattern. Verify the actual search path and prohibit silently switching DB,
   session or driver. Recheck before any write; failed or unavailable checks
   must stop. No credentials in files, command-line arguments, logs or reports.
3. Check effective role membership, inheritance and grants; owner/BYPASSRLS,
   FORCE RLS, RLS policy and full historical-row visibility. Runner DML must
   be scoped to an approved dedicated synthetic database, with no DDL,
   superuser, role creation or database creation privileges. Verify catalog
   and runtime permissions separately; no assumptions based only on names.
4. Verify actual column types, nullability, relation types, triggers and
   constraints; validated same-patient composite FK, daily queue unique
   index, and a valid ready live unique partial index on all non-null
   `previous_check_in_id`, independent of status. Inspect equivalent,
   differently named, invalid or mismatched indexes. Missing/ambiguous index
   blocks DB uniqueness tests; do not install, drop or reindex anything.
5. Implement fixture attestation, snapshotting and isolation. The operator
   separately provisions and approves synthetic fixtures; the harness must
   never seed or clean them automatically. Verify IDs and keys are scoped to
   the approved run, have no historical sensitive data and have not already
   been consumed. Verify the global daily counter is consistent with all
   committed queue numbers, and that other writers are isolated or explicitly
   part of a separately approved concurrency scenario.
6. Controlled exception injection exists only in the test-only prototype:
   nine ordered, single-use checkpoints for newly inserted ledger operations.
   The adapter has no PDO or callback and cannot supply SQL. Mock tests check
   lifecycle and failure paths; replay is rejected when injection is enabled.
   This is not a concurrency barrier, verified session identity, or PostgreSQL
   evidence. PDO factory exclusivity and physical-session continuity remain
   unproven; do not wire it to the runner without independent review.
7. Implement a two-process concurrency coordinator with two separately
   verified PDOs, explicit barriers, bounded waits and proof of lock overlap.
   An async start alone is not overlap evidence. On timeout, ambiguous outcome
   or identity/approval change, stop; do not auto-retry or clean up.
8. Implement primary reconciliation, including verifiable old-session
   termination, full visibility, actor/operation/key/hash, C1/C2, Q1/Q2,
   old/new events and audit correlation. The existing schema does not yet
   prove a unique operation identifier across all artifacts; insufficient
   correlation means INDETERMINATE. Do not repair or write compensating data.
9. Review all source and the actual environment independently. Only then
   replace the unconditional runner gate as a separate approved change.

## Synthetic fixture specification

`B06FixtureSnapshot` supplies an offline structural contract and strict
snapshot comparison. A zero-discrepancy fixture or `MATCH` is not proof of
provenance, collection completeness, visibility, correlation or permission.
Its `visibilityEvidence` and `correlationEvidence` parameters are inputs to
offline comparison, not authenticated evidence. Missing evidence yields
`INDETERMINATE`; a discrepancy in complete, correlated snapshots yields
`FAIL`. Fixture provenance must ultimately be authenticated independently
and bound to the exact run/target/fixture content; a caller marker or supplied
reference alone is insufficient. None of this is wired to the runner.

Snapshots must contain run, target and scope digests; C1, Q1, all Q1 events,
all direct successors for each scoped predecessor (including C2's successors),
related queue rows/events, scoped audit/ledger rows, the daily counter and all
committed queue numbers in the date scope. Collect complete rows in a stable,
canonical order with stable field types; compare exact rows, including extra
and missing records. The future collector must prove snapshot scope, primary
identity, visibility and correlation independently. Collection order changes
without canonicalization are discrepancies, not proof of a database change.

For each destructive scenario, supply a separate, uniquely marked C1 and
patient, synthetic actor, doctor, approved active schedule and nonblank room.
C1 must be `active`, Q1 `skipped`, with known immutable event history and no
successor. Include cases with and without a linked appointment, a different
actor, a different patient and schedule, and a used idempotency key with known
hash/resource for replay and conflict. All timestamps must be controlled in
`Asia/Ho_Chi_Minh` and fit the approved schedule/exception policy.

Capture before state for C1, Q1, every Q1 event, direct successors, relevant
queues and events, audit rows, actor/operation/key ledger and full daily
counter. Record independent identity and fixture evidence; exclude secrets
and sensitive data. Fixture verification must prove provenance and scope,
not merely match a marker. Keep data and evidence intact after execution;
no automatic cleanup.

## Suite and injection plan (not implemented)

| Case | Required action | Required observation |
|---|---|---|
| B06-OK | One approved readmission | C1 closed, C2 references C1; Q1/history unchanged; Q2 waiting with new clinic-wide daily number; correct actor/reason/times; ledger, event and audit correlate. |
| B06-REPLAY | Same actor/key/payload | Same resource; no second successor, queue, event or audit. |
| B06-CONFLICT | Same key/different payload; different key/existing successor; non-skipped queue | Conflict or refusal with no new domain write; check persisted state. |
| B06-TX | Inject after ledger insert, close C1, C2 insert, counter update, Q2 insert, event, audit, ledger update and before commit | Confirm rollback on the primary; all scoped snapshots and counter unchanged. Serial ID gaps are allowed. |
| B06-FAIL | Controlled event and audit insertion failures | No confirmed domain/event/audit commit; compare complete primary snapshots. |
| B06-RACE | Separate connections, same C1 and different actors/keys with lock overlap proof | One successor commits, the other refuses/rolls back; exactly one consistent ledger/domain/event/audit graph. |
| B06-NUM | Different patients/doctors, same date, overlapping allocations | Numbers unique and ordered by committed allocation; compare counter and committed rows. |
| B06-UQ | Two approved direct writers not using patient lock; include closed child | Exactly one successor commits; test C1→C2→C3 and same-patient FK independently. Requires verified unique index. |
| B06-UNKNOWN | Approved commit-disconnect injection and rollback-failure injection | No retry or success-shaped response; stop until primary/session reconciliation, otherwise INDETERMINATE. |

Every case must record actual observed session identity, checkpoints, inputs
without secrets, outcome, complete before/after evidence and assertion results.
PASS requires all case-specific assertions plus trusted preflight evidence;
unexpected data is FAIL; missing/ambiguous identity, authorization, visibility
or outcome is BLOCKED/INDETERMINATE. A mock assertion is never DB evidence.

## Concurrency coordinator design — not implemented

The future coordinator owns two worker processes and a separate read-only
observer. Each worker obtains a fresh dedicated PDO and independently passes
trusted approval, primary/session preflight and fixture attestation. Bind each
worker's run, fixture, database identity and backend PID to the coordinator;
reject identical sessions, stale evidence or a changed identity. No credentials
or connection objects traverse worker messages.

Use explicit bounded barriers: worker A reports that its target row lock was
acquired; only then may worker B attempt the competing operation. The observer
must independently confirm B is waiting on the intended lock held by A before
releasing A. Wait for A's confirmed outcome and then B's outcome; distinguish
business refusal, rollback, timeout and unknown commit. Compare a complete
primary snapshot against the approved baseline and the expected single
successor/ledger/event/audit graph. For daily-number races use independent
patients and verify contention on the same date counter instead. The current
exception-only checkpoint adapter cannot pause workers and is not a barrier.

If a barrier times out, approval expires/is revoked, sessions change, lock
evidence is incomplete or either outcome is unknown: stop and classify
BLOCKED/INDETERMINATE; retain evidence, do not auto-retry, kill other sessions,
repair data or clean up. Session termination and reconciliation require
separate operator control. This design does not enable the runner.

## Operator review command

From `backend`, the following command is currently **refusal-only**:

```powershell
php -n tests\support\run-b06-postgres.php
```

It exits 2 without connecting. There is intentionally no execution command
until the missing adapters and independent security review are complete.
Do not treat runtime approval alone as sufficient to remove the gate.
