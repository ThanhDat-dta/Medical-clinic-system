# Phase 3 — Checkpoint 3B.3 Verification Report

## Conclusion

**PASS — the requested live Frontend–Backend browser E2E acceptance checks for Checkpoint 3B.3 were completed in an isolated synthetic environment.** The checkpoint is submitted for user acceptance; this does not authorize or start Checkpoint 3B.4, and Checkpoint 3B as a whole is not complete.

The UI-specific 401/403 alert text was not independently forced in the browser. The real API's 401/403 responses and the browser's anonymous/cross-role route guards were verified. The optional page size 100 was not individually exercised; page sizes 25 and 50 were.

## Scope and implementation

- Added `/reception/patients` under the existing Receptionist-only `ProtectedRoute`.
- Added the patient navigation item and page header to `ReceptionLayout`.
- Added debounced (350 ms) POST search, supported criteria validation, pagination, and allowlisted patient detail.
- Kept administrative contact (`contact_phone`, `contact_email`) separate from account (`user.phone`, `user.email`, `has_account`) fields.
- No create/edit workflow, identity review workflow, clinical display, emergency-contact display, or Doctor Patient API access was added.
- Admin routes, AdminLayout, Doctor/Patient modules, authentication policy, and Backend code were not changed for this E2E task.

## Isolated test environment

| Item | Verified environment |
|---|---|
| Compose project | `mcs-3b3-e2e-20261105` |
| Services | PostgreSQL, Backend, Frontend only; no worker |
| Database | PostgreSQL 16, `mcs_3b3_e2e` |
| Database storage | New project-specific volume `mcs-3b3-e2e-20261105_mcs-3b3-e2e-pgdata` |
| Browser URLs | Frontend `http://127.0.0.1:25174`; API `http://127.0.0.1:28083/api` |
| Email/SMS | Email provider disabled and SMTP pointed at loopback port 1; SMS provider null. No email was sent. |
| Other integrations | No Redis, AI provider, or legacy queue worker was started. |

Existing Docker projects were inspected but not reused: their configuration referenced `clinic_booking`, and the provenance of their data could not be established. The E2E database was freshly initialized from the repository's setup, migration, and seed sources. No connection to `clinic_booking`, production, or an existing Docker volume was made. No existing volume was deleted or altered.

### Synthetic test data

- Seed accounts present: 1 Admin, 1 Receptionist, 5 Doctors, and 3 Patients. One synthetic seed account for each required role was used in browser routing/authentication checks.
- Final patient count: 29 — 3 account-linked seed patients and 26 accountless synthetic patients. One dedicated synthetic patient was removed from this isolated database after its 404 detail test.
- Clinical exclusion fixtures on a synthetic accountless patient: one emergency contact, one allergy, one medical record containing synthetic note/diagnosis markers, one prescription, and one lab result.
- Fixture contact details and all sentinel text were synthetic. No real patient data was used.

## Live browser and API E2E results

| Area | Result | Observed behavior |
|---|---|---|
| Anonymous routing | **PASS** | Visiting `/reception/patients` redirected to `/login`. |
| Receptionist routing | **PASS** | Synthetic Receptionist login opened the Reception portal and patient list. |
| Admin regression | **PASS** | Synthetic Admin remained in `/admin`; Admin patient page and legacy GET returned 200. Admin was redirected away from Receptionist-only routes. |
| Doctor regression | **PASS** | Synthetic Doctor remained in the Doctor portal and was redirected away from `/reception/patients`. |
| Patient regression | **PASS** | Synthetic Patient remained in `/profile` and was redirected away from `/reception/patients`. |
| Refresh and logout | **PASS** | Refresh rotated tokens and returned 200. Logout returned 200 and cleared local auth storage; replay of the revoked refresh token returned 401. |
| Patient search | **PASS** | Real `POST /api/admin/patients/search` requests exercised free-text `query`, `full_name`, exact `patient_code`, DOB, gender with another criterion, and combined full-name+DOB. Search used the request body; no PII was placed in the URL. |
| Debounce, Enter, Clear | **PASS** | Debounce was observed (no result within 150 ms, then the request completed); Enter submitted search; Clear reset the criteria. Gender-only criteria were rejected client-side without sending a request. |
| Pagination and empty results | **PASS** | Navigated both pages with 26 matching synthetic results, then verified page size 50 against the remaining data. A no-match search showed the empty-results state. |
| API validation/auth | **PASS** | Real API probes returned 422 for invalid search criteria, 403 for Receptionist use of the legacy GET search endpoint, and 401 without authentication. |
| Network failure and retry | **PASS** | Stopped only the isolated Backend; the page showed a connection error. After restarting that Backend, retry succeeded with HTTP 200. |
| Patient detail | **PASS** | Real detail response returned 200. Administrative contact fields and account phone/email were shown separately. An accountless patient showed no linked account and did not receive fabricated account details. |
| Detail switching and missing patient | **PASS** | Switched between patients without showing the previous patient's details. A dedicated synthetic patient detail returned 404 and the UI showed the not-found state. |
| Reception Dashboard regression | **PASS** | `/reception` loaded; real appointments and queue requests returned 200 and the empty-queue state rendered. Mobile navigation to Patients also worked. |
| Clinical/privacy boundary | **PASS** | Emergency-contact, allergy, clinical note, diagnosis, prescription, and lab sentinels were present only in synthetic fixtures. They were absent from the actual Receptionist detail response and UI. |
| Forbidden calls | **PASS** | Backend access-log review found no patient create/PATCH request and no Doctor clinical API request. No search URL query string was observed. |
| DTO and review token | **PASS with Backend behavior noted** | Actual patient/detail response fields matched the page allowlist. For full-name+DOB search, the Backend returned `review_token` and `match_reasons`; the UI discarded them, did not render/store them, and did not send a review token in the search request. |

### API traffic observed

- `POST /api/admin/patients/search`: successful searches (200), validation errors (422), and unauthenticated probes (401).
- `GET /api/admin/patients/{id}`: detail success (200) and missing synthetic patient (404).
- Admin legacy `GET /api/admin/patients`: 200 for Admin; 403 for Receptionist.
- Dashboard `GET /api/admin/appointments` and `GET /api/admin/operations/queue`: 200.
- `POST /api/auth/refresh`: 200; `POST /api/auth/logout`: 200; revoked refresh replay: 401.
- No `POST`/`PATCH` patient mutation or Doctor clinical request was observed.

Searches did not put criteria or patient data in the URL. The modal did not change the page URL to a patient-identifying URL.

## Quality verification

| Command/check | Result |
|---|---|
| `npm run lint` | **PASS**, exit code 0 |
| `npm run build` | **PASS**, `tsc -b` and Vite production build completed, exit code 0 |
| `git diff --check` | **PASS**, exit code 0. Git printed existing LF/CRLF conversion warnings; no whitespace errors were reported. |
| Browser E2E | **PASS** for the checks listed above; real Browser, Frontend, Backend, and PostgreSQL were used without API mocks. |

The compose project contained only `backend`, `frontend`, and `postgres`. The E2E services were stopped after verification; the new database volume was retained. No `docker compose down -v` was run.

## Issues found

No in-scope Frontend or Backend functional defect was found, so no product code fix was needed. During isolated fixture preparation, an initial insert/query attempt did not match the schema's generated patient-code column and permitted allergy-source values, and a probe assumed a `schema_migrations` relation that this repository does not create. These were test-preparation/query errors, not application failures; the invalid inserts rolled back and the fixtures were rebuilt/checked using the repository schema.

## Files changed for Checkpoint 3B.3

- `frontend/src/App.tsx`
- `frontend/src/layouts/ReceptionLayout.tsx`
- `frontend/src/pages/reception/Patients.tsx`
- `docs/implementation-roadmap.md`
- `docs/phase-3-checkpoint-3b3-reception-patient-list-detail-report.md`

The temporary E2E Compose file was removed after testing. No Backend or migration file was changed.

## Limitations and observations

1. The current Backend rejects a search with no non-gender criterion. Therefore the list prompts for a search rather than asserting that the entire directory is empty; the no-match state was tested.
2. The current Backend returns a review token and `match_reasons` for full-name+DOB searches. The Receptionist page discards these fields; Backend behavior was outside this frontend-only verification scope.
3. UI-specific 401/403 alert text was not independently forced. The real API statuses and cross-role route guards were tested. A normal Receptionist search is authorized, while unauthenticated requests are redirected by the shared authentication handling.
4. Page size 100 is available in the UI but was not individually exercised.
5. The separately named business-policy document at `docs/phase-3-business-policy-and-technical-decisions.md` was not present. Existing approved Checkpoint 3B design/policy materials and the user-provided decisions were followed.

Checkpoint 3B.4 remains unstarted. Stop here for user review and acceptance.
