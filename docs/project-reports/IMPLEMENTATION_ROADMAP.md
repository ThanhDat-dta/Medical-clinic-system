# Implementation Roadmap

**Current status:** **PARTIAL**
**Priority order:** close safety/evidence gaps first, then complete receptionist workflows using existing APIs. No task below authorizes production access or migration.

## P0 — Close the login incident safely

1. An authorized application/database administrator reviews only pre-existing incident logs and audit evidence for 2026-11-06.
2. Determine request endpoint/time zone/request ID if available; establish whether AuthController was reached, whether each write occurred, and commit/rollback outcome.
3. Keep the conclusion **INCONCLUSIVE** if evidence is missing. Do not replay the login, mutate records, revoke refresh sessions, or rollback.
4. Approve any remediation separately if a committed write is confirmed.

**Exit:** incident has an evidence-backed classification, with no unauthorized database access.

## P1 — Verify the Reception Queue UI added in this review

Use an explicitly approved isolated synthetic environment only; do not use port 5173/8080 or any stack whose database target is uncertain.

1. Confirm queue DTO shape for appointment and walk-in rows.
2. Verify role boundary: Receptionist/Admin allowed; Doctor/Patient denied.
3. Verify call, skip, withdraw, and reason validation; check that a skipped entry does not become no-show automatically.
4. Verify readmission creates a distinct new Queue Entry with a larger clinic-wide number and retains prior event history.
5. Verify no-show request before shift end conflicts, and after shift end follows policy.
6. Simulate lost response and retry for idempotent POST/PATCH operations; verify same key for same payload, new key for changed payload.
7. Verify 401/403/404/409/422/network failure UI and refresh after mutation.
8. Run frontend lint/build and any focused backend integration tests against the isolated stack.

**Exit:** actual browser/API evidence is tied to source revision, API base URL, synthetic database identifier, and test output. No claim beyond exercised cases.

## P2 — Complete Reception check-in and intake UI

1. Add appointment lookup/list for the day with a clear check-in control using `POST /admin/operations/check-ins`.
2. Add appointment-specific late-arrival assessment and required disposition/reason handling without weakening backend policy.
3. Add walk-in registration using existing patient search/review and `POST /admin/operations/walk-ins`; preserve idempotency on retries.
4. Respect that patient profiles and user accounts are separate. Do not create or merge patient profiles implicitly.
5. Keep encounter/clinical data out of receptionist UI.

Any backend/API/schema/authentication requirement must be proposed and approved before implementation.

## P3 — Resolve Phase 3 regression evidence

1. Investigate the existing `Phase3OperationsIntegrationTest.php` guarded-clock failure and repeated accept/dispatch/front-desk race failure on an isolated synthetic DB.
2. Investigate the 3B.5 walk-in HTTP 422 that prevents the larger PHPUnit method from reaching its later assertions.
3. Run only the targeted test set first; broaden Phase 1/2/3 regressions after the cause and environment are understood.
4. Record tests/assertions/skips/failures and retain raw logs/JUnit with the exact source manifest.

Do not modify test expectations merely to get a pass; do not claim deadlock-free without a sufficiently broad executed test matrix.

## P4 — Broader operations and admin completion

- Review Doctor Queue/Accept authorization and active Encounter restoration on refresh.
- Verify admin and receptionist identity/account separation, role restrictions, audits, and queue history.
- Add operational reporting only after source/API contract review.
- Document deferred clinical workflows separately; they are not part of this Reception checkpoint.

## Reporting and acceptance gates

- Keep phase-level status distinct from project-level status.
- Mark code presence separately from API/runtime test evidence.
- Record historical test results as historical; do not imply they ran in this turn.
- No database setup, migration, production login, existing-stack test, volume deletion, worker start, email, or SMS is included in this roadmap without explicit approval and an isolated environment.
- The current project remains **PARTIAL** until the incident and Phase 3 acceptance evidence are addressed.
