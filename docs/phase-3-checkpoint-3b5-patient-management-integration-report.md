# Phase 3 — Checkpoint 3B.5 Patient Management Integration & Acceptance

**Initial conclusion: PARTIAL; supplementary update: PASS recommended for Checkpoint 3B.5.** The original integration run left the Admin clinical-record-grant boundary untested. The follow-up verification now exercised Admin denied/allowed/scope/revocation, Receptionist denial, Doctor and Patient regressions, and audit reconciliation against a live Backend and isolated synthetic database. See [the supplementary Admin grant report](./phase-3-checkpoint-3b5-admin-clinical-grant-verification.md). The focused grant cases passed. PATCH 409 remains not tested as previously documented; the broader grant-related PHPUnit method failed before its grant section on an earlier walk-in HTTP 422, and this is disclosed in the supplement.

No product source, Backend API, schema, or migration was changed. Checkpoint 3C was not started.

## Result summary

| Area | Result | Evidence / limitation |
|---|---|---|
| Synthetic environment and data isolation | **PASS** | Separate Compose project and database; verified Backend `DB_DATABASE` and PostgreSQL `current_database()` as `mcs_3b5_synthetic`. Existing `clinic_booking` projects were not used. |
| Patient search/list and detail | **PASS** | Live Browser search by patient code and combined full name, DOB, and gender; Enter/Clear; detail switching; no search values in URL. Broader debounce/pagination/empty/error cases reused from 3B.3. |
| Duplicate review and patient create | **PASS** | Live UI required acknowledgement of each returned candidate; successful create displayed the Backend warning snapshot. API tests covered expired/tampered/wrong-actor tokens, incomplete review, candidate-set changes, representative attestation, replay and concurrency. |
| Patient edit and account separation | **PASS** | Live accountless and linked-account edits; administrative contact data remained separate from linked User phone/email. Read-only SQL confirmed the linked User values were unchanged. PATCH allowlist and 401/403/404/422/network behaviors reused from 3B.4. |
| Lost-response UI idempotency retry | **PASS (reused 3B.4 evidence)** | A real create committed before the response was dropped; the mounted UI retried with the identical key and byte-identical payload and received the same Patient ID. Not re-injected in this 3B.5 run. |
| Patient ownership and Doctor scope | **PASS** | Current PHPUnit suite verified patient self-ownership/cross-patient denial and Doctor access scoped to an active appointment. |
| Admin clinical-record grant boundary | **PASS (supplemental)** | Live API verified no-grant denial, explicit patient-scoped grant success, out-of-scope denial, immediate revocation, Receptionist denial, Doctor/Patient ownership regressions, and 1:1 allowed/denied audit reconciliation. Details and the unrelated early PHPUnit failure are in the [supplementary report](./phase-3-checkpoint-3b5-admin-clinical-grant-verification.md). |
| PATCH 409 | **NOT TESTED** | No safe natural PATCH 409 trigger is available under the current allowlist/schema; this case is not required by the 3B.4 acceptance criteria when no safe trigger exists. |
| Migration v25 compatibility | **PASS (reused 3B.2 evidence)** | Prior isolated v24-to-v25 upgrade, retention, historical NULL snapshot replay, new snapshot replay, and reruns are documented in the 3B.2 migration report. Not rerun here. |
| Quality checks | **PASS** | Frontend lint/build, focused PHPUnit, PHP syntax checks, Compose config, and final `git diff --check` passed. |
| Failures / safety blocks | **None observed** | No product defect was established in this checkpoint. The remaining Admin grant check is explicitly NOT TESTED, not inferred as passing. |

## Environment and data safety

| Item | Observed |
|---|---|
| Compose project | `mcs-3b5-integration-20261105` |
| Services | PostgreSQL, Backend, Frontend only; no legacy queue worker |
| Database | PostgreSQL 16.15, `mcs_3b5_synthetic`; confirmed in the Backend environment and using `SELECT current_database()` |
| Ports | Frontend `127.0.0.1:25195`; Backend `127.0.0.1:28195` |
| Storage | Project-specific volume `mcs-3b5-integration-20261105_mcs-3b5-pgdata` |
| External services | Mail disabled; SMTP loopback only; no SMS or AI provider credentials |
| Teardown | Only this Compose project was stopped using `docker compose down` without `-v`; its database volume was verified to remain. No existing volume was deleted. |

The initial synthetic database contained seeded demo accounts/patients. Integration tests and Browser actions created synthetic test records. No real patient data, `clinic_booking`, production database, or unknown database was used. No manual SQL write was performed by the verification operator; SQL checks below were read-only. The existing PHPUnit suite intentionally mutates a synthetic idempotency snapshot to exercise legacy-NULL replay behavior.

## Live Browser, API, and database evidence

### Search, list, dashboard, and privacy

- Anonymous Reception route redirection and Receptionist authentication were verified in the 3B.4 report. The live 3B.5 Browser loaded `/reception` and `/reception/patients`.
- A live combined search by full name, DOB, and gender returned the expected synthetic patient. Enter submitted the search; Clear reset the criteria and restored the empty prompt.
- A separate patient-code search returned the expected patient. Search criteria and patient identifiers were not placed in the URL or query string.
- Receptionist dashboard rendered using the live Backend. The previous 3B.3 Browser evidence covers debounce, pagination, empty/error/retry, all four portal route guards, refresh/logout, and Dashboard regression.
- Receptionist detail/list showed administrative contacts and linked-account information in separate fields and did not expose emergency contacts or clinical data.
- Browser console capture during a synthetic patient search contained no synthetic patient name or contact markers. Audit metadata for the exercised create/update events did not contain the tested synthetic name, phone, or email markers. Backend access logs recorded request paths/status, not request bodies.
- Reused 3B.4 evidence confirms the Create/Edit flow did not call Doctor clinical APIs and no PII was added to the URL.

### Create, duplicate warning, edit, and SQL reconciliation

- The Receptionist created accountless Patient **117** after Backend review returned no candidates and the UI's required confirmations were completed.
- After editing Patient 117, a new duplicate review returned Patient 117 as a candidate. The UI required individual candidate acknowledgement before enabling create.
- The Receptionist created accountless Patient **118** after that review. The success UI displayed the Backend-provided `possible_duplicates` warning.
- Read-only SQL verified Patients 117 and 118 share the intended synthetic identity and remain accountless; exactly two such rows exist, each has one create audit event, and Patient 118's stored `result_snapshot` contains exactly one candidate: Patient 117.
- Patient 117 was edited through the UI, then searched and reopened; updated administrative values were present in list/detail and `user_id` remained NULL.
- A linked seed patient was edited through the UI. Read-only SQL confirmed the linked User's phone/email remained unchanged while the administrative contact fields were separate.
- The audited requests used the real API routes: `POST /api/admin/patients/search`, `POST /api/admin/patients` with `Idempotency-Key`, `GET /api/admin/patients/{id}`, and `PATCH /api/admin/patients/{id}`. No Admin-only mutation API or Doctor clinical API was invoked by the Receptionist flow.

### Lost-response UI retry evidence reused from 3B.4

This was a real Browser test with a test-only API proxy forwarding to the real Backend. The Backend committed the first create, and the proxy dropped the response before the Browser received it. The page/component remained mounted until the user explicitly retried.

| Observation | First create | UI retry |
|---|---|---|
| Backend result | HTTP 201 committed; response dropped | HTTP 200 replay |
| `Idempotency-Key` | `4d6fff57-1ff3-403c-8a5c-b10c9a50f562` | Exact same key |
| Payload SHA-256 | `b69c4164229149ca05affe4540080a0b549579c9735191d198fb4966c0ccebce` | Exact same hash and byte-identical payload |
| Patient ID | 13 | 13 |
| Duplicate snapshot | Candidate ID 12 | Same snapshot displayed in success UI |

The earlier report's read-only database check confirmed one patient row for this create attempt. This evidence is reused rather than represented as a new 3B.5 fault-injection run.

### Edit error paths and allowlist evidence reused from 3B.4

- **401:** real detail/refresh requests returned 401; UI redirected to login and sent no PATCH.
- **403:** real PATCH returned 403; UI showed an authorization error, retained the edit draft, and did not show success.
- **404:** real detail lookup returned 404; stale profile/draft was hidden, no PATCH was sent, and the list was refreshed.
- **422:** real Backend rejected a forbidden field; UI retained user-entered data and showed validation feedback.
- **Network failure:** request failed, draft remained, no PATCH was sent during the outage; retry after service restoration succeeded and refreshed list/detail.
- PATCH 409 remains NOT TESTED because no safe API/schema trigger was identified. No conflict was fabricated.

## PHPUnit, migration, and quality results

The Backend test safety guard was left unchanged. The test run used the isolated API and `mcs_3b5_synthetic`.

| Command/check | Result |
|---|---|
| `php vendor/bin/phpunit tests/TestCase/Integration/ReceptionPatientManagementIntegrationTest.php tests/TestCase/Integration/PatientDuplicateDetectionIntegrationTest.php tests/TestCase/Integration/Phase2PatientIntegrationTest.php` | **PASS**, 14 tests, 329 assertions, 0 skipped, 0 failures, exit code 0 |
| Coverage represented by the focused suite | Receptionist/Admin DTO and PATCH boundaries; patient/doctor denial from admin patient endpoints; review-token integrity, expiry, actor and candidate-set checks; idempotency replay/snapshot and changed-payload conflict; concurrent Receptionist create; patient ownership and Doctor appointment scope |
| PHP syntax lint | **PASS**, all three focused integration test files |
| `npm run lint` | **PASS**, exit code 0 |
| `npm run build` | **PASS**, includes TypeScript `tsc -b` and Vite production build |
| `docker compose ... config` | **PASS**, isolated test configuration |
| `git diff --check` | **PASS**, exit code 0; Git emitted only existing LF/CRLF conversion warnings |
| Migration v25 | **PASS, reused** from [3B.2 migration verification](./phase-3-checkpoint-3b2-migration-upgrade-verification.md); not rerun in this checkpoint |

No PHPUnit tests were skipped. One existing test deliberately sets a synthetic idempotency `result_snapshot` to NULL to test historical replay compatibility; this was confined to the synthetic database.

## Reused regression evidence

- [3B.3 report](./phase-3-checkpoint-3b3-reception-patient-list-detail-report.md): Browser search filters, debounce/Enter/Clear, pagination, empty/error/retry, Admin/Doctor/Patient portal routing, Reception Dashboard, refresh/logout, and Receptionist clinical-data boundary.
- [3B.4 report](./phase-3-checkpoint-3b4-reception-patient-create-edit-report.md): actual UI lost-response retry, create/edit UI, PATCH allowlist, 401/403/404/422/network handling, and prior focused PHPUnit results.
- [3B.2 migration report](./phase-3-checkpoint-3b2-migration-upgrade-verification.md): v24-to-v25 upgrade and historical/new idempotency snapshot compatibility.

These are explicitly reused results, not tests claimed as rerun in 3B.5. There is no separate standalone general Verification Report document under `docs`; this checkpoint report records the 3B.5 verification, and the Feature Inventory and Implementation Roadmap are updated to link it.

## Changed files and remaining work

Changed:

- `docs/phase-3-checkpoint-3b5-patient-management-integration-report.md` — this report.
- `docs/feature-inventory.md` — patient-directory evidence and verification report reference.
- `docs/implementation-roadmap.md` — 3B.5 status and acceptance gate.

No Frontend/Backend source, API contract, migration, or schema was changed. The temporary Compose file was removed after the isolated stack was stopped; the named synthetic database volume was retained.

The previously missing Admin clinical-record-grant evidence is now supplied in the supplementary report. **Checkpoint 3B.5 is proposed PASS**, with the broader PHPUnit method's early HTTP 422 failure and the previously documented PATCH 409 limitation retained explicitly. Stop here for user acceptance; do not begin Checkpoint 3C.
