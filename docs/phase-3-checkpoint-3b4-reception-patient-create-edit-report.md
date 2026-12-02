# Checkpoint 3B.4 — Reception Patient Create & Edit Verification

**Conclusion: PARTIAL — the lost-response UI retry, synthetic-database PHPUnit suite, and edit 401/403/404/422/network paths were verified. PATCH 409 has no safe trigger under the current Receptionist allowlist/schema, and broader validation/regression items remain unverified or rely on earlier 3B.3 evidence.** This report covers 3B.4 only. Checkpoint 3B.5 and Checkpoint 3C were not started.

## Scope and implementation

The Receptionist patient page now supports:

- Creating accountless patient profiles only after a Backend search/review, individual candidate acknowledgement (or explicit no-candidate acknowledgement), and identity attestation.
- Representative identity and relationship attestations when required for a minor or when the patient is represented.
- Backend-issued review tokens and review results; the Frontend does not generate duplicate matches or tokens.
- Create requests with an `Idempotency-Key`, including retaining the same key/body in component state when an outcome is uncertain.
- Rendering the Backend `possible_duplicates` warning snapshot after creation.
- Editing only `full_name`, `date_of_birth`, `gender`, `address`, `contact_phone`, and `contact_email`.
- Keeping linked account phone/email separate and read-only; PATCH requests contain only changed administrative fields.

No Backend source, API contract, database schema, or migration was changed.

## Test environment and data safety

| Item | Observed |
|---|---|
| Compose project | `mcs-3b4-e2e-20261105` |
| Services | Dedicated PostgreSQL, Backend, and Frontend only; no queue worker |
| Database | `mcs_3b4_e2e`, configured directly on the Backend container and mounted on the dedicated `mcs-3b4-e2e-20261105_mcs-3b4-e2e-pgdata` volume |
| Ports | Frontend `127.0.0.1:25176`; API `127.0.0.1:28084` |
| Data | Repository setup/seeds plus synthetic test patients and synthetic test contacts only |
| External services | Mail disabled; SMS provider null; no AI provider credentials; no production or `clinic_booking` connection |
| Existing data | No pre-existing container or volume was reused or deleted |

The temporary Compose stack was created specifically for this checkpoint. Its containers and networks were removed with `docker compose down` (without `-v`); both dedicated volumes remain. No production or real patient data was used.

Synthetic demo roles used: Admin (`admin@clinic.local`), Receptionist (`receptionist@clinic.local`), Doctor (`bs.tranvanb@clinic.local`), and Patient (`patient1@example.com`). The demo accounts came from repository seeds.

## Live browser and API results

| Area | Result | Evidence |
|---|---|---|
| Receptionist access and dashboard regression | **PASS** | Synthetic Receptionist login succeeded; `/reception` loaded and `/reception/patients` was available. |
| Role boundaries | **PASS** | Real login responses identified Admin, Doctor, and Patient roles; each was redirected away from `/reception/patients`. Receptionist remained able to access the route. |
| Fresh accountless create | **PASS** | Real review POST returned 200 with no candidates and a Backend review token; create returned 201 with an accountless patient response. No PII was added to the URL. |
| Duplicate review | **PASS** | A real Backend candidate was displayed and acknowledged; create returned 201 with the Backend warning snapshot, which appeared in the success UI. |
| Minor/representative gate | **PASS** | Create remained disabled until patient identity, representative identity, and relationship confirmations were supplied; Backend then accepted the synthetic create. |
| Invalid review token | **PASS** | Backend returned 422; the UI discarded the review and required a fresh search. |
| Candidate set changed after review | **PASS** | A synthetic candidate was inserted between review and create; the real create request returned 409 and the UI required a new review. |
| Idempotency API contract | **PASS** | Direct calls to the real API returned 201 for create, 200 for same-key/same-payload replay with the same patient, and 409 for same-key/different-payload. SQL confirmed one resource row for that replay test. |
| UI retry after lost create response | **PASS** | Final verification below drops the response after a real 201 commit, keeps the dialog mounted, then observes the user-triggered retry returning the same Patient ID with the same key and byte-identical payload. |
| Accountless edit | **PASS** | Actual PATCH returned 200 after editing all six allowed fields. Captured request body contained exactly `address`, `contact_email`, `contact_phone`, `date_of_birth`, `full_name`, and `gender`; it contained no account or identity fields. Detail refreshed and the updated patient appeared in a subsequent list search. |
| Linked account read-only | **PASS** | Detail displayed account phone/email separately from administrative contact fields. The edit form had no account-field inputs. |
| Forbidden PATCH field | **PASS** | Browser request was amended with synthetic `user_id`; real Backend returned 422 and the UI retained the entered address and displayed the validation error. Read-only SQL confirmed the linked seed patient's administrative fields were unchanged. |
| PII, clinical data, and URL boundary | **PASS for exercised screens** | Patient identifiers/search criteria remained out of the URL; account data stayed outside the edit form; the Receptionist detail showed no clinical fields. |
| Admin/Doctor clinical calls | **PASS for observed 3B.4 flow** | The exercised UI made patient-search/detail/PATCH requests only; no Doctor clinical endpoint was used. The role-routing regression was also exercised. |
| Other PATCH statuses and network retry | **PARTIAL** | Final verification exercised real 401, 403, 404, 422 and network-loss/retry paths. A safe real PATCH 409 case was not available under the current Receptionist allowlist and database constraints. |
| Exhaustive create validation | **NOT TESTED** | Every individual field boundary and all create-side validation/error variants were not exercised. |

### API traffic exercised

- `POST /api/auth/login`
- `POST /api/admin/patients/search`
- `POST /api/admin/patients` with `Idempotency-Key`
- `GET /api/admin/patients/{id}`
- `PATCH /api/admin/patients/{id}`

No migration ran as part of the feature work. The E2E database was a fresh isolated synthetic database.

## Quality checks

| Check | Result |
|---|---|
| `npm run lint` | **PASS**, final run exit code 0 |
| `npm run build` | **PASS**, final run including `tsc -b` and Vite production build |
| `git diff --check` | **PASS**, exit code 0; Git emitted existing LF/CRLF conversion warnings only |
| PHPUnit `ReceptionPatientManagementIntegrationTest.php` | **PASS** in final verification: 5 tests, 157 assertions, 0 skipped, 0 failures, exit code 0 on `mcs_3b4_synthetic`. The earlier safety-guard skip on `mcs_3b4_e2e` was superseded by this run. |

## Changed files

- `frontend/src/pages/reception/patientDtos.ts`
- `frontend/src/pages/reception/PatientCreateDialog.tsx`
- `frontend/src/pages/reception/PatientEditForm.tsx`
- `frontend/src/pages/reception/Patients.tsx`
- `docs/implementation-roadmap.md`
- `docs/phase-3-checkpoint-3b4-reception-patient-create-edit-report.md`

`docker-compose.3b4-e2e-temp.yml` was temporary test setup and was removed after tearing down only this checkpoint's stack. No Backend or database files were changed for 3B.4.

## Final verification addendum

### Isolated environment

| Item | Observed |
|---|---|
| Compose project | `mcs-3b4-final-20261105` |
| Services | Synthetic PostgreSQL, Backend, and Frontend only; no queue worker |
| Database | `mcs_3b4_synthetic`; confirmed in the Backend `DB_DATABASE` environment and with `current_database()` |
| Frontend / Backend / browser API proxy | `127.0.0.1:25186` / `127.0.0.1:28096` / `127.0.0.1:28094` |
| Data and external services | Synthetic-only patient fixtures; mail disabled; no real patient data, production database, or `clinic_booking` connection |
| Volumes | Dedicated named volumes; only this Compose project's services were stopped without `-v`; its volumes were retained |

The test-only API proxy forwarded to the real Backend. The lost-response test dropped the response after the Backend committed the create; the proxy gated subsequent create requests until the Browser's retry button was explicitly clicked. No page reload or component remount occurred.

### Lost-response create retry

| Observation | First create | Explicit UI retry |
|---|---|---|
| Backend outcome | 201 committed; response dropped before Browser received it | 200 replay |
| Idempotency-Key | `4d6fff57-1ff3-403c-8a5c-b10c9a50f562` | Exact same key |
| Request payload SHA-256 | `b69c4164229149ca05affe4540080a0b549579c9735191d198fb4966c0ccebce` | Exact same hash and byte-identical payload |
| Patient ID | 13 | 13 |
| `possible_duplicates` snapshot | Candidate ID 12 | Same snapshot; warning visible in the success UI |

Database inspection confirmed one patient row created for this create attempt. The earlier synthetic candidate (ID 12) was a separate pre-existing fixture. No patient PII was logged by the proxy.

### Edit error handling against the real Backend

| Case | Actual request/result | UI and data behavior |
|---|---|---|
| 401 | Detail GET 401; refresh POST 401 | Redirected to `/login`; no PATCH sent |
| 403 | Detail GET 200, PATCH 403 using a genuine Doctor JWT in a test-only request-header override | “Bạn không có quyền thực hiện thao tác này.”; edited address retained; no successful write |
| 404 | GET `/api/admin/patients/16` returned 404 with `{"error":"Không tìm thấy hồ sơ bệnh nhân."}` | No PATCH; UI showed “Không tìm thấy hồ sơ bệnh nhân. Không có thay đổi nào được lưu.”, hid the stale profile and unsaved draft, removed the patient from refreshed search results, and exposed Close. This path revealed and fixed stale profile/draft display in the Frontend. |
| 422 | Test-only request mutation added forbidden `user_id`; real Backend returned 422 | “Có trường dữ liệu không được phép cập nhật.”; edited address retained; exactly one PATCH and no successful write |
| Network failure/retry | Initial detail GET failed with `net::ERR_CONNECTION_REFUSED`; after restoring the proxy, UI retry performed real GET 200 and PATCH 200 | Network error displayed, address draft retained, no PATCH during the outage; retry succeeded and refreshed detail/list |
| 409 | **NOT TESTED** | No safe real PATCH 409 trigger is available: the Receptionist allowlist excludes `user_id`/`patient_code`, and contact phone/email have non-unique indexes. No schema or Backend changes were made to manufacture this response. |

For 404, the first observed UI retained stale form values despite the Backend confirming the record was gone. The Frontend now exits edit mode, hides the stale profile/draft, invalidates the affected detail/search queries, and shows a not-found message. A second Browser test against deleted synthetic Patient ID 16 confirmed the fix: two actual GETs returned 404 (the edit preflight and detail refresh), zero PATCH requests, no name/code/draft remained visible, and the refreshed list contained no result.

### PHPUnit and regressions

- Read and retained the test suite's database-name safety guard. Ran `ReceptionPatientManagementIntegrationTest.php` with API base URL pointing to the isolated Backend and `DB_DATABASE=mcs_3b4_synthetic`: **5 tests, 157 assertions, 0 skipped, 0 failures, exit code 0**.
- Reused the prior 3B.3 Browser evidence for patient list/detail, receptionist/dashboard, role routing, refresh/logout, and the clinical-data boundary; those broader flows were not rerun in this final stabilization pass.
- During this pass, Receptionist edit did not invoke Admin mutation or Doctor clinical APIs. No PII was added to the URL. Admin/Doctor/Patient portal regression was not rerun.
- Final `npm run lint`, `npm run build` (including TypeScript `tsc -b`), PHPUnit, and `git diff --check` passed. No Backend or database schema/migration source was changed.

### Changed files and remaining gate

In addition to the implementation files listed above, this final verification changed only:

- `frontend/src/pages/reception/PatientEditForm.tsx` — on real 404, exit editing and notify the detail view rather than retaining stale data.
- `frontend/src/pages/reception/Patients.tsx` — hide missing-patient details and invalidate the affected detail/search queries.

**Still not fully verified:** a natural PATCH 409 path, exhaustive create-field validation/error variants, and a fresh rerun of the Admin/Doctor/Patient portal regression. The earlier 3B.3 evidence is reused for the receptionist/dashboard and routing/privacy boundary.

Checkpoint 3B.4 remains **PARTIAL** and awaits user acceptance. Checkpoint 3B.5 and Checkpoint 3C are **NOT STARTED**.
