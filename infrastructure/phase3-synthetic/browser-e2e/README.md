# Browser UAT: preparation only

**Operator-controlled option B, source in progress:** see
[fixture review](../../../docs/project-reports/PHASE_3_OPERATOR_FIXTURE_REVIEW.md). The sections
below are historical, obsolete instructions, not a runtime runbook. In particular, do not provide
DB credentials to the browser runner or reuse their old manifest/topology. Global setup still
unconditionally blocks execution; the new adapter only validates operator-supplied synthetic
browser fixture input and does not establish identity, approval, isolation, or read-only mounts.

**Architecture changed:** this file documents the superseded single-network design. Do not follow
its mount or topology instructions for the new runner. See [the separated design](redesign/README.md).
The old topology verifier, DB credential mount and operator manifest are not valid approval gates for
the new architecture. The current runner fixture and global setup reject execution.

**BLOCKED. Do not run browser tests or create fixtures.** The Playwright global setup deliberately
rejects every execution. Passing the offline policy tests or filling the template does not authorize
runtime or prove isolation.

## Operator inputs

The planned runner reads only `/run/phase3/manifest.json` and `/run/phase3/credentials.json`.
They must be operator-provided files outside the repository, mounted read-only either individually or
in a dedicated `/run/phase3` directory. The credential file must be a regular, non-symlink file,
readable by the non-root runner and have no group/other permission bits (for example mode `0400`
and owned by the runner's effective UID). Docker secrets or Windows bind mounts whose actual in-container permissions
do not meet this requirement are rejected; do not relax it to make a run pass.

Credential JSON has exactly two fields: `username` (the synthetic-only role `mcs_phase3_app`) and
`password` (its operator-provided password). Never put this file in the repository, the image, command
arguments, environment variables, reports or logs. Do not obtain it from `.env` or container metadata.
The loader uses fixed paths and reports generic errors without the file contents.
The mount check and filesystem permissions are implemented but have not been tested with a real
operator mount. The runner must have no Docker socket and no published port.

`manifest.template.json` is intentionally pending with empty instance IDs and false attestations.
Copy it outside the repository only when an operator prepares a future run. The timestamps must be
ISO-8601 with a timezone, approval must already be in effect, and expiry must be no more than two
hours after approval. Runtime approval must explicitly include B-01 through B-09 and no concurrent
writers; never reuse an expired approval. Do not place credentials in the manifest.

## Remaining mandatory gates

- `operator-topology.js` is a host-side **snapshot** verifier for container/network IDs, image IDs,
  internal bridge membership, addresses, configured and active port bindings, runner root filesystem
  and restricted mounts. It performs only formatted Docker inspect calls and prints no inspect
  output. It does not inspect environment variables. `topology.template.json` is intentionally
  incomplete; an operator must compare values to independently approved identities, copy the file
  outside the repository and populate it. An input file cannot approve itself. The existing frontend
  has previously had a configured loopback binding; the verifier rejects any configured binding,
  even if inactive. Do not remove or change it without separate authorization.
- Continuous fail-closed monitoring and a reliable mechanism to stop browser writes when identity
  changes are **not implemented**. A topology snapshot is not a runtime guarantee. The runner
  cannot independently inspect Docker without the prohibited socket. Boolean manifest attestations
  and URLs are only claims, not proof. The verifier has only synthetic offline unit tests and has
  not been executed against Docker.
- The database helper checks name, OID, system identifier, server address/port, role flags, and a
  subset of table/sequence privileges using read-only queries. It has not been run against the DB
  in this change. Privilege checks do not prove triggers, row-level policies, API permissions or
  every required write will succeed. It does not by itself prove API-to-DB binding.
- Both Playwright global setup and the fixture database connection are unconditionally blocked.
  Removing either block is not sufficient to authorize a run.
- Independently verify the live API-to-DB binding using approved synthetic-only evidence, and ensure
  that API, frontend, DB and runner cannot contact real systems. Check before runtime and stop on
  identity/topology changes or expiry. Do not rely solely on a successful health request.
- The frontend image ID and address do not establish which upstream Nginx is actually using. Confirm
  the running configuration and correlate a synthetic frontend request with the approved API and
  database connection, without exposing headers, credentials, or patient data. This live verification
  is not implemented and the repository's Nginx configuration is not proof of the running image.
- Fixture tests no longer receive a raw database client; the medical-record write uses tracked IDs
  and marker checks. Review all fixture and browser/API write paths for marker ownership and historic
  data protection. A whole-page request interceptor is not proof of total network containment.
  Review each B-01–B-09 case and its expected behavior; fixture SQL has not been runtime-tested.
- `createMedicalRecord` now uses a transaction with a check before commit; a lost connection during
  COMMIT has an ambiguous outcome and must halt investigation without deleting data. Other compound
  fixture creation still consists of separate autocommit statements and may leave partial fixtures.
  PostgreSQL role grants apply to entire tables, not only marker rows; the SQL predicates and in-memory
  ID sets are application safeguards, not DB-enforced row isolation. API writes are separate
  transactions and cannot be rolled back by the fixture connection. These remain blockers.
- The page-scoped route handler cannot govern popups, `APIRequestContext`, another process, direct
  network access, service-worker paths outside its control, or test code that changes routes.
  Global setup can be overridden with another Playwright config; direct imports of `pg` are not
  sandboxed. The explicit `verifiedDatabase()` guard blocks the current fixture helper but cannot
  prevent arbitrary code from opening its own connection. Never interpret it as a sandbox.
- Validate the mounted credential mechanism, identity checks and fail-closed cases in a separately
  approved synthetic environment before enabling global setup. Preserve the existing synthetic DB
  and historical fixtures. No browser case or fixture has run as a result of these source changes.
  The snapshot mount policy checks destinations and Docker's read-only flags, not whether the source
  is truly outside the repository, the file ownership/mode, or live mount replacement; those remain
  separate operator checks.

Offline checks, from this directory, need no services:

```
node --test tests/approval-policy.test.js tests/operator-topology.test.js tests/fixture-policy.test.js tests/transaction.test.js
```

## Future operator evidence procedure (design; not authorization)

Do not run this procedure until separately authorized to inspect the synthetic environment. The
operator should use a trusted host, independent of the browser runner, and keep the Docker socket
host-side only. Each item must be bound to the same short-lived approval, exact identities, and
timestamps; missing, stale or conflicting evidence must block execution. Never save environment
variables, full inspect outputs, request bodies, tokens, credentials or patient records.

1. Establish the exact approved Docker daemon and verify it is local to the operator's controlled
   host. Populate a separately protected external topology input from independently reviewed
   container and image identities, not from an unverified manifest. Run the snapshot verifier using
   the absolute input path. Compare API/frontend IDs against the manifest and verify the DB container,
   network ID and images against independently approved records. The verifier is a snapshot, not an
   attestation and not continuous monitoring; its output alone is insufficient. Verify credential
   bind source resolves outside the repository on the **daemon host**, including symlinks, and is
   operator-controlled. For a remote Docker daemon the client-side path cannot establish this.
2. Independently inspect only metadata needed for the credential file in the runner namespace:
   dedicated read-only mount, no nested writable override, regular file, ownership by runner UID,
   restrictive mode, no symlink and no subsequent replacement. Do not output its content or hash.
   The existing loader checks only part of this and is blocked before it opens the file. An actual
   mounted-file negative test is still required.
3. Use a separately approved read-only synthetic connection to verify `current_database()`, database
   OID, `pg_control_system()` system identifier, server IP/port, role flags and the required
   privileges. Compare all values to the fixed synthetic identity, never connect to `clinic_booking`.
   Query `pg_stat_activity` **on the verified synthetic PostgreSQL instance only**, collecting
   datname, client address, backend PID and timing without query text or credentials. A synthetic
   DB sample cannot prove what happens on other DB servers.
4. Prove frontend-to-API and API-to-DB with a harmless, synthetic-only correlated request and
   independent observations at each hop: frontend request nonce/time, the approved API instance
   receiving that nonce, and an API connection to the verified DB whose backend PID and interval
   correspond to that request. Validate effective running proxy configuration and image/container
   identity rather than only the repository config. The current app does not provide a verified
   nonce-to-PostgreSQL-backend correlation, so this gate remains BLOCKED; health checks, concurrent
   activity samples, matching URL or manually entered booleans alone are not sufficient.
5. A trusted host-side supervisor must continuously verify topology, bindings, credential mount,
   approval expiry and DB/API identities throughout the run, and prevent further writes immediately
   on loss of evidence. A snapshot followed by later execution has a TOCTOU gap. No such supervisor
   or independently authenticated evidence channel exists yet. Do not remove the hard stops.

Only after all gates have verified evidence should an operator be asked for a fresh, time-limited
runtime approval. Enabling or running the suite requires a separate change and approval; this runbook
does not provide an execution command.
