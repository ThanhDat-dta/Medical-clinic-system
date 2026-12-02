# Phase 3 — Checkpoint 3B.5 Supplementary Verification: Admin Clinical-Record Grant

**Conclusion: PASS for the supplementary Admin clinical-record-grant boundary.** The required access-control and audit cases were verified against the live Backend API using a cloned synthetic database. The broader existing PHPUnit method intended to exercise the flow did not reach its grant assertions: it failed earlier on an unrelated walk-in request (HTTP 422). That failure is disclosed below and is not counted as a pass. The independent API run completed all required grant cases, so the missing 3B.5 acceptance evidence is now supplied. Propose Checkpoint 3B.5 **PASS**, retaining previously recorded limitations such as PATCH 409 not tested.

No product source, Frontend, authorization policy, role, migration, or schema was changed. No production or `clinic_booking` database was connected.

## Policy and source review

The requested file `docs/phase-3-business-policy-and-technical-decisions.md` does not exist in the workspace. The available [supplementary review](./phase-3-checkpoint-2-supplementary-review.md) records Decision 12 as partially implemented and describes an earlier Admin-deny-only controller state. That review is historical and differs from the current source, which now contains an Admin grant check and a grant table. For this verification, the user's explicit policy in the task was the acceptance criterion: Admin is denied by default and may read only when a live, patient-scoped grant exists.

Current implementation inspected:

- [MedicalRecordsController::view](../backend/src/Controller/Api/MedicalRecordsController.php#L51) allows `patient`, `doctor`, and `admin` to enter the record lookup, then enforces the Patient owner, assigned Doctor, or Admin grant boundary in the Backend.
- Admin grants are filtered by `admin_user_id`, the record's patient ID, `revoked_at IS NULL`, and `expires_at IS NULL OR expires_at > now`.
- Every record-view outcome calls [AppController::logSensitiveAccess](../backend/src/Controller/AppController.php#L104), which records actor, action, entity type/ID, `allowed`/`denied`, request ID, IP address, and timestamp through [AuditLogger](../backend/src/Service/AuditLogger.php#L17).
- The grant persistence is defined in [schema_v24_phase3_supplementary_policies.sql](../database/migrations/schema_v24_phase3_supplementary_policies.sql#L3). No HTTP grant-management endpoint was found. The existing integration test also sets up and revokes a synthetic grant directly in its test database.

## Isolated environment and safety

| Item | Verified |
|---|---|
| PostgreSQL | PostgreSQL 16 from the retained project-specific 3B.5 synthetic volume |
| Source DB | `mcs_3b5_synthetic`; confirmed with `SELECT current_database()` |
| Test DB | `mcs_3b5_admin_grant_synthetic`; cloned from the already-migrated synthetic DB, confirmed with `SELECT current_database()` |
| Backend | PHP 8.3.35; `DB_HOST=postgres`, `DB_DATABASE=mcs_3b5_admin_grant_synthetic` |
| Network | New Docker internal network; no database host port published |
| Services | PostgreSQL and Backend only; no Frontend, worker, scheduler, mail, SMS, or AI provider |
| Migration | None run |
| Source DB integrity | Read-only check after the test: 118 patients, 2 medical records, 0 active grants; same counts as before the test |
| Test DB final state | 119 synthetic patients, 4 medical records, 0 active Admin grants; the temporary grant was revoked and retained only as a revoked synthetic record |

The cloned database contains repository-generated synthetic fixtures. One additional synthetic appointment/medical-record fixture for a different patient was inserted into the clone to test grant scope. All API and audit verification used the clone. The source database was not changed. The temporary PostgreSQL authentication override applied only inside the isolated container/network; it was not exposed on a host port and did not alter the database volume's persisted authentication configuration.

## Cases A–E: live API results

The endpoint tested was `GET /api/medical-records/{id}`. The grant was scoped to the Admin and the target patient. API response bodies were inspected only for status and whether the requested record/patient identifiers were returned; clinical text, credentials, and patient contact data were not emitted in the test output.

| Case | Request and setup | Result |
|---|---|---|
| **A — Admin without grant** | Verified no active grant for the Admin/patient pair; requested the synthetic patient's published MedicalRecord. | **PASS — HTTP 403**, no `medical_record` payload; exactly one denied access audit for this request. |
| **B — Admin with explicit grant** | Inserted a synthetic grant using the existing `admin_clinical_record_grants` persistence mechanism; requested the in-scope record. | **PASS — HTTP 200**; response contained only the requested record and its patient matched the grant scope; one allowed audit. |
| **B — Scope boundary** | With the target-patient grant still active, requested a synthetic MedicalRecord belonging to another patient. | **PASS — HTTP 403**, no clinical payload; one denied audit. |
| **C — Receptionist** | Requested the granted patient's record while the Admin grant was active. | **PASS — HTTP 403**, no clinical payload; one denied audit. |
| **C — Doctor** | Assigned Doctor requested the record; a different Doctor then requested the same record. | **PASS — assigned Doctor HTTP 200; other Doctor HTTP 403**. Each request had the matching allowed/denied audit. |
| **C — Patient** | Owning Patient requested the published record; another Patient requested it. | **PASS — owner HTTP 200; other Patient HTTP 403**. Each request had the matching allowed/denied audit. |
| **D — Revocation** | Set `revoked_at` on the synthetic grant using the existing grant-table mechanism and immediately repeated the Admin request. | **PASS — HTTP 403 on the next request**, no clinical payload; no active grant remained. |
| **E — Audit reconciliation** | Reconciled all nine API reads to audit rows by actor, entity, action, result, request ID, and timestamp. | **PASS — 9 reads / 9 audit rows; unique request ID and audit row per request; 3 allowed and 6 denied. No missing or duplicate audit. Metadata contained only `result` and `request_id`; no clinical content or credentials.** |

The successful Admin response was limited to the requested MedicalRecord and the patient identified by the grant. An Admin grant for one patient did not permit reading a different patient's record. Grant enforcement and denial occurred in the Backend, not merely in UI routing.

## Automated test and quality results

| Check | Result |
|---|---|
| Existing targeted PHPUnit method `testDoctorQueueOwnershipConcurrentAcceptAndEncounterCompletion` | **FAIL before grant cases:** 1 test, 8 assertions, 0 skipped, 1 failure, 2 warnings, exit code 1. It stopped at [Phase3OperationsIntegrationTest.php](../backend/tests/TestCase/Integration/Phase3OperationsIntegrationTest.php#L962): an earlier walk-in request returned HTTP 422 where the test expected 201. The method did not reach its later grant assertions. The test does not attach an error message to that assertion, so the 422 cause was not inferred. |
| Direct Backend API verification | **PASS:** 9 actual API reads; 66 explicit response/database/audit checks; 0 failed checks on the final run. This was an ad hoc focused verification, not PHPUnit. |
| PHP syntax lint | **PASS:** `MedicalRecordsController.php`, `AppController.php`, `AuditLogger.php`, and `Phase3OperationsIntegrationTest.php`. |
| `git diff --check` | **PASS** after documentation edits; only pre-existing line-ending warnings, no whitespace errors. |
| Full Backend suite | **NOT RUN**; this report does not claim whole-Backend verification. |

The first direct-check harness run had a test-harness-only actor-ID mapping error after completing the API requests. The mapping was corrected, the cases were repeated, and the final run passed all 66 checks. The extra earlier synthetic access rows remain in the cloned database; the final run was separately reconciled to its own nine request/audit rows. No audit rows were changed or deleted.

## Files changed and remaining limits

Documentation only:

- `docs/phase-3-checkpoint-3b5-admin-clinical-grant-verification.md` — this supplementary report.
- `docs/phase-3-checkpoint-3b5-patient-management-integration-report.md` — records the supplementary evidence and revised checkpoint conclusion.
- `docs/feature-inventory.md` — links the new verification and updates the patient-management status note.
- `docs/implementation-roadmap.md` — records the 3B.5 PASS recommendation and user-acceptance gate.

No source or test file was changed. The synthetic grant-management mechanism was exercised through the existing database table, as in the repository integration test; no user-facing grant administration API was found or tested. Testing of grant provisioning in an operational UI/workflow is therefore outside this result. The previously documented PATCH 409 limitation remains unchanged.

The supplementary test containers and internal network are stopped after verification. The named synthetic volume is retained; no volume deletion command was used. Stop here and wait for user acceptance; do not start Checkpoint 3C.
