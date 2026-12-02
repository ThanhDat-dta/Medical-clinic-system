# Phase 2 — Patient Management & Medical History Verification

**Date:** 2026-11-04
**Status:** **PASS for the Phase 2 scope**, with the NOT TESTED items below.
**Scope:** Patient profile, medical history/allergies, patient directory and encounter history only. No payment, AI/RAG, account-verification, or Phase 3 work was performed.

## Test isolation

- Used the isolated Compose project `mcs-phase2`, API `http://127.0.0.1:28183`, frontend `http://127.0.0.1:25175`, and synthetic database `phase2_verification`.
- Migration upgrade checks used the isolated `phase2_upgrade_verification` database. Both databases are separate from `clinic_booking`, production, and pre-existing stacks.
- The frontend image was rebuilt and only the isolated frontend service was recreated after the browser found a patient-allergy cache-shape defect.
- Only PostgreSQL, Redis, backend, frontend and Mailpit were running in this project. No queue worker, scheduler, Ollama or external AI provider was started or called.
- All patient, medical-history, allergy, encounter and contact data used in this verification was synthetic.
- After verification, only the `mcs-phase2` services were stopped; its PostgreSQL and Redis volumes were preserved.

## Results

| Status | Area | Evidence |
|---|---|---|
| **PASS** | Migration v22 | Fresh database, simulated upgrade from v21 with retained legacy rows, and migration re-run were verified. Legacy history is marked `legacy_record`/`unverified`; legacy allergy verification is derived from its prior verification timestamp. Duplicate normalized allergies cause migration failure rather than silent data merging. No production or `clinic_booking` migration was run. |
| **PASS** | Patient profile and validation | Browser updated a synthetic address through the real profile UI/API, reopened the editor to verify persistence, and restored the original empty value. Invalid phone was rejected in the UI without a PATCH; backend rejected an invalid phone with **422** and a phone already owned by another user with **409**. |
| **PASS** | Emergency contact | A synthetic emergency contact was created in the profile UI and remained after closing and reopening the editor. It is intentionally retained in the isolated test database. |
| **PASS** | Patient medical history and allergies | Patient UI created history and allergy entries through the live API (201); reload showed the persisted entries as patient-reported and unverified. A browser-discovered query-cache shape mismatch that hid existing allergy cards was fixed in `PatientHealthHistory.tsx`, then verified against the rebuilt frontend. |
| **PASS** | Doctor clinical scope and provenance | A real synthetic appointment was booked through the patient UI (201, appointment 7) to establish scope. Doctor UI loaded the scoped patient, recorded clinician-confirmed history and verified an allergy. Live endpoints returned 201/200 and the UI displayed the verified state. A different doctor’s out-of-scope patient access returned 404 in API integration tests. Appointment 7 was subsequently cancelled through the isolated API; its cancellation record was preserved. |
| **PASS** | Patient encounter history | Patient UI loaded `/patients/me/encounters` from the real API. The patient saw their completed encounters and the published synthetic result; the unpublished result was absent. API tests confirmed another patient could not see that result. |
| **PASS** | Admin/receptionist directory | Admin and receptionist loaded the real directory API. Browser verified email search, gender and active-status filters, and admin demographic edit/read persistence. Directory responses omit clinical history/allergies; API tests verified pagination, invalid page rejection and role restrictions. |
| **PASS** | Ownership, privacy and audit | API integration tests covered self-ownership, an existing foreign patient/history ID, unauthorized roles, safe patient response fields and doctor appointment scope. Read-only SQL confirmed audit rows for profile updates, emergency-contact creation, patient/clinician history, allergy recording/verification, and sensitive reads. The database had 3 patient rows and exactly 1 row for `patient1@example.com` after booking, so the booking flow did not create a duplicate patient. |
| **PASS** | Frontend and PHP regression | `npm run lint`, `npm run build`, PHP 8.3 syntax checks on changed backend files, and the isolated frontend Docker image build passed. Composer platform requirements were previously verified in the PHP 8.3.36 container. |
| **PASS** | Phase 1 API regression | After cancelling the synthetic browser-created booking that occupied the Phase 1 fixture slot, the combined Phase 1/Phase 2 API tests passed. No Phase 1 source was changed for this task. |
| **PASS** | Migration and database safety | The v22 fresh/upgrade/re-run checks used only the isolated test databases. No rollback was attempted and no existing database, volume or queued job was reset or deleted. |
| **FAIL (initial run only)** | First combined API test run | While the browser-created appointment was still active, the initial run returned a schedule conflict (409) and one appointment cancellation request returned 401. After cancelling that synthetic appointment, the identical test command passed. The transient 401 was not reproduced; its independent root cause was not isolated. |
| **BLOCKED** | None in the Phase 2 acceptance scope | No required Phase 2 verification was blocked by the current environment. |
| **NOT TESTED** | PHPUnit notification integration | Three opt-in tests were skipped because `PHASE1_NOTIFICATION_INTEGRATION=1` was not set: `testOutboxDedupeFreshnessLeaseRecoveryAndRetryAgainstMailpit`, `testSmtpAcceptanceBeforeDatabaseCommitRequiresManualReconciliation`, and `testExplicitSmtpRejectionIsRetriedWithoutCreatingANewEvent`. They exercise Phase 1 queue delivery, outside this Phase 2 scope; no worker was started. Refer to the accepted Phase 1 report for its earlier notification evidence. |
| **NOT TESTED** | UI pagination beyond first page | The API page-size and invalid-page behaviors passed; the synthetic browser directory had only three patients, below the UI page size of 25. |
| **NOT TESTED** | Migration rollback and transaction fault injection | No rollback was run and no artificial database failure was injected into Phase 2 patient-history transactions. |
| **NOT TESTED** | Production or real patient data | Intentionally excluded; no real patient data was read or used. |

## Actual test results

- Targeted Phase 1 + Phase 2 API integration: **7 tests, 138 assertions, PASS**.
- Full PHPUnit suite in PHP **8.3.36**: **24 tests, 160 assertions, 3 skipped**, exit code 0. The skipped tests are the three opt-in notification tests listed above.
- Frontend ESLint: `npm run lint` — **PASS**.
- Frontend production build: `npm run build` — **PASS**.
- PHP syntax lint: five changed PHP controller/config/test files — **PASS**.
- Composer platform requirements in PHP 8.3.36 container — **PASS** (verified earlier in this Phase 2 work).
- Browser console: no console errors observed in the exercised flows. Requests used the real API; no mock API was used.
- `git diff --check` — **PASS**; the new report also passed a trailing-whitespace check.

## Change summary

- Added migration v22 for stable patient codes and medical-history/allergy provenance and verification metadata; wired it into fresh and upgrade setup.
- Added patient self-service history/allergy, patient encounter-history, doctor-scoped clinical history/verification, and demographic-only admin/receptionist directory API flows with audit logging.
- Added patient health-history, admin directory and doctor patient UI; integrated navigation and provenance-aware types.
- Fixed the patient allergy UI query to consume the same `/patients/me` response shape as the shared React Query cache.
- Added Phase 2 API integration coverage and updated the feature inventory and implementation roadmap.

### Phase 2 implementation files

- `database/migrations/schema_v22_patient_medical_history_provenance.sql`
- `database/setup.sql`
- `database/migrations/production_setup.sql`
- `backend/config/routes.php`
- `backend/src/Controller/Api/PatientsController.php`
- `backend/src/Controller/Api/Doctor/PatientsController.php`
- `backend/src/Controller/Api/Admin/PatientsController.php`
- `backend/tests/TestCase/Integration/Phase2PatientIntegrationTest.php`
- `frontend/src/pages/patient/PatientHealthHistory.tsx`
- `frontend/src/pages/patient/Profile.tsx`
- `frontend/src/pages/admin/Patients.tsx`
- `frontend/src/pages/doctor/Patients.tsx`
- `frontend/src/layouts/AdminLayout.tsx`
- `frontend/src/App.tsx`
- `frontend/src/types/index.ts`
- `docs/feature-inventory.md`
- `docs/implementation-roadmap.md`
- `docs/phase-2-patient-management-report.md`

## Final disposition

Phase 2 patient-management acceptance is **PASS** on isolated synthetic data. The initial test collision was resolved without deleting data; the booking was cancelled and its audit/history retained. Three notification integration tests, UI pagination beyond the first page, rollback, and transaction fault injection remain explicitly NOT TESTED. Stop at Phase 2; do not begin Phase 3.
