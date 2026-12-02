# Technical Debt and Risks

**Review date:** 2026-11-08
**Status:** **PARTIAL** — source inspection and historical reports only; this is not a live security, database, or operational audit.

## High-priority unresolved risks

| Risk | Evidence / condition | Impact | Follow-up |
|---|---|---|---|
| Login HTTP 500 incident outcome is unknown | 2026-11-06 test request reportedly reached the existing port-5173 frontend, which was configured to use the backend targeting `clinic_booking`; request returned 500. No incident request ID, application log, database audit log, or transaction evidence is available in the repository. | Cannot establish whether `last_login_at` or refresh-session data changed. Do not say no-write, write, or fixed. | Authorized administrator reviews pre-existing audit/application logs read-only; no extra login request and no remediation before evidence/approval. |
| Reception queue UI has no runtime verification | Current review added queue mutation controls; only lint/build were run. | Contract/UX/error handling and actual state transitions are not confirmed in browser/API. | Use a separately approved isolated synthetic DB/API/browser stack; never the existing stack. |
| Phase 3 test failures remain | Prior Phase 3 retry recorded 12 tests / 388 assertions and two failures: guarded test clock not applied; race state expected `accepted`, actual `called`. | Phase 3C acceptance remains incomplete. | Reproduce only on approved isolated synthetic data and investigate fixture/source/environment; do not alter expected outcomes without evidence. |
| Phase 3B.5 PHPUnit did not reach grant test section | Existing report records failure at earlier walk-in request (HTTP 422); supplemental API checks separately verified grant behavior. | Broader integration method still has an unresolved failure despite supplemental grant evidence. | Diagnose walk-in response and rerun the integration path against a synthetic DB. |
| Migration application state is unknown | SQL migrations are source files; deployment documentation says historical migrations are manually applied without a migration ledger. No live DB was inspected. | Source schema may differ from a deployed instance; runtime support cannot be inferred. | Operators use approved change-management records/backups; no migration in this review. |

## Medium-priority risks

| Risk | Evidence / condition | Follow-up |
|---|---|---|
| Reception dashboard queries Admin appointments endpoint | Dashboard currently fetches appointment collection for a count; receptionist endpoint redacts several note fields in controller, but response is broader than count needs. | Consider a minimal count/summary endpoint only in a separately approved backend scope; do not change current API/backend without approval. |
| Queue DTO contains fields not needed by reception display | Backend query includes patient DOB and encounter identifiers/status. The new UI intentionally displays only queue-operational fields. | Review API DTO minimization separately; backend change requires approval. |
| Idempotency helper has only static/build validation for new PATCH path | The added PATCH wrapper is structurally shared with the existing POST key mechanism but was not tested against a live API or simulated lost response. | Verify key stability across timeout/retry and key rotation after payload change in synthetic tests. |
| No-show eligibility is runtime-dependent | Controller/service enforce appointment source and shift-end policy; the UI cannot know shift end from Queue DTO. | Keep backend authoritative and show conflict response; verify just-before/after shift end in isolated runtime tests. |
| Worktree already contains extensive modifications and untracked files | Initial status had 84 tracked changes and 103 untracked entries. | Preserve worktree. Review current diff against a trustworthy baseline before commit or broad file replacement. |

## Accepted limitations documented by prior phase reports

- Phase 1 SMTP cannot guarantee exactly-once delivery; ambiguous outcomes require reconciliation and an authorized retry can duplicate.
- Phase 2 notification tests, pagination beyond tested range, migration rollback, transaction fault injection, and real data were not tested.
- Phase 3B.3 did not force the UI’s exact 401/403 text; page size 100 was not individually exercised.
- Phase 3B.4 did not exercise a safe PATCH 409; create validation was not exhaustive.
- Phase 3C reports do not establish deadlock freedom or behavior outside the exact concurrency cases executed.

## Scope boundary

No fix is authorized for the historical login incident in this review. No database or backend changes, auth changes, migrations, live requests, worker starts, or Docker changes were made. Do not use this document as evidence that these risks have been eliminated.
