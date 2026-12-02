# Separated Browser E2E architecture — design only

Status: **NOT READY**. This directory does not provision infrastructure, seed a database, or
authorize a run. `architecture.template.json` is a non-executable description, not a Compose file
and not proof that any network exists. Its offline policy is only a design consistency check.

## Trust boundaries

```
runner -- HTTP --> frontend -- HTTP --> API -- PostgreSQL --> dedicated E2E database
          browser net       web net            database net
```

The three internal networks must have distinct, non-overlapping subnets, determined only after an
operator checks all existing routes/networks. The runner joins only the browser network, frontend
joins browser and web, API joins web and database, and PostgreSQL joins only database. No published
ports, Docker socket, host networking, privileged container or external network. Disallow forwarding
or an HTTP CONNECT/general-purpose proxy in the frontend and API; validate the real effective
network rules, listeners and routes. Membership alone does not enforce HTTP-only access, nor prevent
an application-layer proxy from relaying other traffic. Use a runner-specific egress policy and
frontend listener bound to the browser-side address; API listener binds to the web-side address.
Verify that Docker bridge behavior on the actual platform enforces these rules.

The database must be a new, dedicated operator-approved E2E instance and database, not
`clinic_booking` or the existing `mcs_phase3_test_e85634dba7`. It must have no historical fixture
data, and must never reuse the old volume. Restrict PostgreSQL API role CONNECT using `PUBLIC` and
role membership controls across the actual cluster, including templates and future databases.
Network isolation alone is not a substitute for database privileges. Keep bootstrap credentials out
of API/runner, no worker, mail/SMS or external API, and no use of `.env`.

## Fixture seed

Proposed seed is a **CLI-only operation inside the API container's existing DB network namespace**
under separate operator authorization, not an HTTP endpoint exposed to the runner. Its inputs are
an operator-created, short-lived, per-run marker and data, and a verified target identity. Each
case gets a disjoint marker and its own IDs, returned as a constrained seed result; no fixture
credential is a DB credential. It must open one transaction per case, check exact DB name, OID,
system identifier, server IP/port, non-superuser role and expiry before writes and before commit,
validate all referenced IDs and marker ownership in SQL, reject duplicates or conflicts, and
rollback on error. No update/delete of pre-existing records, no reset, no migration, no seed of
demo accounts. API/browser mutations cannot share this transaction; observations should use
authorized read-only APIs or a separate operator-side check.

`seed-engine.js` is an offline prototype with injected adapters. Its input contract includes case ID,
random per-case marker, exact E2E DB name/role/host/port/OID/system identifier/deployment ID,
credentials supplied separately, and a short-lived case/marker/deployment-bound approval with a
positive fencing version. The namespace is `mcs_phase3_e2e_<16 lowercase hex>`, the role is the
same prefix plus `_app`, and only private IPv4 addresses are accepted.

The engine validates the request, target, credentials and approval before opening a session. Within
one transaction it verifies the observed DB identity and approval, acquires the database fence,
reserves the run ID/marker, invokes the injected case writer, rechecks identity and approval, checks
the fence again, and commits. Pre-commit failures trigger rollback; uncertain rollback is reported
explicitly. A COMMIT failure is treated as an unknown outcome and is never retried automatically.
The successful mocked contract test verifies this call order, but does not prove PostgreSQL
transaction behavior or fixture atomicity.

The engine calls `session.lockFence()` and `session.reserve()`, but the PostgreSQL adapter remains
unwired to a real client and the CLI remains unconditionally blocked. The injected `seedCase`
writer is not implemented as verified fixture SQL. Therefore no real fixture creation is available.
The engine and adapter must not be treated as an operational seed path.

These checks do **not** make the operator-supplied target, credentials, approval verifier or
connection trustworthy by themselves. The host/network identity and approval verifier must be
independently authenticated before any real DB integration. A pre-connect target check cannot
establish which DB server actually receives a connection; verify transport and network identity
independently.

The prototype rolls back on pre-commit failures and reports an unconfirmed rollback explicitly.
If COMMIT fails it reports an **unknown outcome** and never retries or claims rollback; preserve the
DB and investigate before another attempt. A database server crash or lost response can make even
rollback/commit outcomes indeterminate. Only an actual single transaction and verified SQL can
establish case atomicity; API requests are separate transactions.

`postgres-session.js` is an unwired, driver-independent PostgreSQL session adapter: it can query
identity, start/commit/roll back a transaction, acquire the fence through the prototype helper,
reserve a unique run ID/marker, and query a reconciliation ledger. `seed-ledger.sql` is proposed
provisioning source only; it has not been executed. Reservation and all eventual fixture writes must
share **one transaction**. No verified fixture SQL or real adapter integration exists. The adapter
does not validate the target or establish a trusted connection. Do not call it with an unverified
connection. A reconciliation query also requires a fresh, independently verified connection and
approval: the adapter cannot itself prove either.

The proposed ledger stores a UUID v4 run ID, marker, case ID and DB/deployment digests with unique constraints. If COMMIT
returns an error, the original session becomes unusable; do not retry seed or delete/reuse the
marker. After verifying the target independently, an exact committed row is evidence of that
transaction's commit **only once fixture writes and reservation are actually wired together**. A
missing row is indeterminate, not permission to retry; an in-flight transaction, replication or
wrong target could explain absence. A conflicting row blocks and requires investigation. Operator
must preserve evidence and determine the state, including in-flight transactions, before deciding
any further action. Row-level authorization and database privileges on the ledger remain undesigned.

`approval-verifier.js` verifies an Ed25519 signature on the exact payload and compares run, case,
marker, operator, expiry, fencing token and DB/API/frontend/topology digests with provided values
and a fresh evidence callback. It is not connected to the CLI. Its test keys and evidence are
synthetic: this does not establish a trusted operator key, a live independently authenticated
revocation source, credential validity, or a mechanism to fence database commits atomically on
revocation. A check immediately before COMMIT still has a race with revocation; it is not sufficient
to claim fail-closed runtime authorization.

### Fencing design in progress

`fencing-prototype.js` and `seed-ledger.sql` describe a singleton database fencing row.
The engine now invokes its `session.lockFence()` adapter before reservation and again before
COMMIT. The helper uses `SELECT ... FOR UPDATE` to verify the singleton row's version, identity
digests, revocation status and database-clock expiry. The transaction is intended to retain that
row lock through reservation, fixture writes and COMMIT.
The authority that revokes or replaces a token must update the **same row**, increasing the
version monotonically; PostgreSQL row locking then serializes that update and the writer's
transaction. If revocation commits first, the writer observes rejection. If the writer holds the
lock first, revocation waits until writer COMMIT/rollback; revocation request time is not its
linearization point. A crash or uncertain COMMIT still requires independent reconciliation.

This is not yet a complete fence. No trusted revocation service, monotonic-update enforcement,
database grants, transaction timeouts or actual integration exists. A `clock_timestamp()` check
before COMMIT cannot guarantee the approval has not expired by the instant COMMIT completes;
the lock serializes database updates, not wall-clock passage or unobserved topology changes.
An external revocation or deployment change that has not updated the row is likewise invisible.
Two-writer/revocation scheduling must be validated on PostgreSQL, not inferred from mocks. The
prototype is not wired into the CLI and may not authorize writes. Missing ledger rows remain
INDETERMINATE; `NOT_COMMITTED` is deliberately not implemented without reliable proof that the
original transaction finished on the verified authoritative primary and observation is current.

The signer/key custodian and the DB fence-updating authority have not been provisioned; operator
identity in a signed payload is not by itself proof of the caller's authority. The seed role must
not have direct fixture-table or fence-row mutation privileges that permit bypassing the gate.
PostgreSQL `SELECT FOR UPDATE` requires suitable privileges, so the current direct-lock prototype
does not establish that separation. A reviewed restricted server-side entry point and separate
authority role, secure ownership/search path and non-bypassable fixture write permissions are
required before it can be used. Revocation must acquire the same row lock and commit a monotonic
version update; a request to revoke while a writer holds the lock is pending, not effective.
The session `lockFence()` refuses use without BEGIN; this does not establish DB authorization.
`withFencePrototype()` is a separate transaction-owning helper and is not called by
`seed-engine.js`; do not wrap the engine with it, because that would create nested transaction
ownership.
Reconciliation requires a verified authoritative primary, verified target binding, and proof the
original transaction has finished. The current session adapter returns COMMITTED only for a
matching ledger row, CONFLICT for a mismatching row and INDETERMINATE if absent. A query error is
surfaced, not interpreted as NOT_COMMITTED. No safe NOT_COMMITTED determination is implemented.
The ledger digests are recorded values, not independent evidence of the server identity. A
successful result is meaningful only after the external verification and single-transaction
fixture implementation are complete.

`seed-package` has a separate pinned `pg` dependency and an isolated credentials provider. The
provider requires a fixed read-only file and validates role, deployment and expiry, but no real
client factory uses it. Mount source, parent symlinks, rotation and operator authority still need
independent verification. Never place seed dependencies or DB credentials in the browser runner.

`seed-cli.js` remains a fail-closed stub: it cannot connect, seed, or write. A real PostgreSQL client
factory, SQL implementation and marker/ID-scoped writes, authenticated approval and target evidence,
secure operator input transport, safe transport of synthetic user passwords, fixture adapter and
assertions are **not implemented**. No production adapter imports the prototype. Current fixtures
throw before doing any work, even if global setup is bypassed.
Existing specs still reference their old fixture methods and require migration. The old code is
preserved as `*.legacy.txt` solely for reference and is not included in the runner image.

## Operator-side supervisor

The supervisor runs on a trusted host outside the runner; its Docker socket must never be mounted
into the runner. It must independently verify daemon identity, container and immutable image IDs,
IP, actual network membership, routes, ports, bind mounts, and effective listeners/proxy target.
Evidence must match independently approved target identities, not merely an editable manifest.
It must corroborate API-to-database connections from verified PostgreSQL activity and correlate a
specific harmless frontend request to the approved API and database connection without emitting
credentials or patient information. Prove the API role's effective CONNECT privileges for every
other database and relevant inherited/PUBLIC grants. A connection sample or matching IP alone does
not prove request correlation.

It must monitor approval expiry and all identities/bindings throughout the run, and fail closed by
stopping the exact runner on loss, errors, revocation or stale evidence. Account for requests already
in flight: stopping the runner does not necessarily cancel an API transaction already accepted.
Prevent further writes at a separately enforced boundary and report indeterminate outcomes. The
supervisor needs an authenticated mechanism for obtaining evidence, a bounded sampling interval,
safe process ownership and robust termination on crashes. `supervisor.js` is only an unconditional
fail-closed stub. None of the live supervision is implemented or runtime-verified.

## Next implementation work

1. Replace the old single-network verifier and old manifest with a supervisor for the separated
   deployment. The legacy `operator-topology.js` CLI is disabled; its exported pure policy, manifests
   and README are obsolete and not authority for this design.
2. Implement the API-container seed CLI and ownership/transaction tests, independent identity
   evidence, restricted credential handling, and a no-DB-client fixture adapter for B-01–B-09.
3. Implement disabled-by-default deployment config and real network policy, synthetic-only role
   provisioning and supervisor lifecycle, then test all failure paths offline.
4. Only after source/config is ready and reviewed, request separate approval to provision and
   verify a new synthetic environment. Browser execution requires its own subsequent authorization.

No runtime verification or Browser E2E test has been performed under this architecture.
