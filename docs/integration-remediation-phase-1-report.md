# Integration Remediation — Phase 1 Report

## Summary

Phase 1 changes are implemented, but the end-to-end business flows are **not verified** because the available PHP runtime is 8.2.12 (the backend requires PHP >= 8.3) and the Docker Desktop Linux engine is unavailable. No database or production data was modified.

| Task | Status | Outcome |
|---|---|---|
| Authentication | PARTIAL / BLOCKED | Refresh-token rotation, logout revocation, frontend refresh handling and role-based post-login routing were implemented. PHPUnit/API verification is blocked by the environment. |
| Patient appointments | PARTIAL / BLOCKED | Patient list/detail/cancel/reschedule UI and backend ownership/policy checks were connected. Ownership, business rules and database updates were not exercised against a running API. |
| Admin doctor schedules | PARTIAL / BLOCKED | Existing schedule CRUD is routed to the admin UI; validation and conflict guards were added. Runtime CRUD and availability effects were not verified. Days off/blackout periods are not supported by the existing backend and were not added. |
| Booking side effects | PARTIAL / BLOCKED | Booking transaction and notification outbox/deduplication paths were added. Commit, rollback, worker retry and notification behavior were not exercised against PostgreSQL. |

No task is reported COMPLETE.

## Task details

### 1. Authentication

- **Changed:** `backend/src/Controller/Api/AuthController.php`, `backend/src/Controller/AppController.php`, `backend/config/routes.php`, `backend/config/app.php`, `backend/.env.example`, `frontend/src/services/api.ts`, `frontend/src/hooks/useAuth.tsx`, `frontend/src/hooks/authContext.ts`, `frontend/src/App.tsx`, `frontend/src/pages/Login.tsx`, `frontend/src/pages/VerifyEmail.tsx`.
- **Implemented flow:** Login issues an access JWT associated with a refresh session and an opaque refresh token whose hash is stored server-side. Refresh rotates the token; logout revokes the session. Frontend API requests attempt one shared refresh on 401, then clear the session if refresh fails. Login navigation uses the user role.
- **Verification:** Login screen rendered in the browser. No successful login, refresh, logout, email verification, role authorization, or expiry scenario was verified against the backend.
- **Status:** PARTIAL / BLOCKED. Migration v18 is required for the new refresh-session storage and has not been run.

### 2. Patient appointments

- **Changed:** `frontend/src/components/PatientAppointmentsSection.tsx`, `frontend/src/pages/patient/Profile.tsx`, `backend/src/Controller/Api/AppointmentsController.php`, `backend/src/Service/AppointmentService.php`.
- **Implemented flow:** Patient appointment queries and detail/cancel/reschedule actions use the existing appointment API; successful mutations invalidate relevant React Query data. Backend access is scoped to the authenticated patient, filters unpublished medical records from patient detail responses, and rejects patient mutations for appointments already checked in or in progress.
- **Verification:** Frontend lint/build and PHP syntax checks passed. No ownership, invalid-ID, cancellation-window, rescheduling, or database status test ran against a live API.
- **Status:** PARTIAL / BLOCKED.

### 3. Admin doctor schedules

- **Changed:** `frontend/src/pages/admin/Schedules.tsx`, `frontend/src/layouts/AdminLayout.tsx`, `frontend/src/App.tsx`, `backend/src/Controller/Api/Admin/SchedulesController.php`.
- **Implemented flow:** Admin schedule list/create/edit/delete UI is connected to the existing schedule controller. Backend validation checks time ranges and overlaps, applies multi-day changes transactionally, and prevents deleting or narrowing schedules with future appointments.
- **Verification:** Frontend lint/build and PHP syntax checks passed. No schedule CRUD, overlap, booked-slot protection, or booking-availability integration test ran against a live API.
- **Status:** PARTIAL / BLOCKED. Days off and blackout periods remain unsupported.

### 4. Booking side effects

- **Changed:** `backend/src/Service/AppointmentService.php`, `backend/src/Service/QueueService.php`, `backend/src/Service/InAppNotificationService.php`, `backend/src/Service/AppointmentNotificationService.php`, `backend/src/Service/BookingNotificationService.php`, `backend/src/Controller/Api/WaitlistController.php`, `backend/src/Controller/Api/Admin/AppointmentsController.php`, `frontend/src/pages/patient/BookAppointment.tsx`, `database/migrations/schema_v18_auth_refresh_and_booking_outbox.sql`, `database/setup.sql`, `database/migrations/production_setup.sql`.
- **Implemented flow:** Booking creation, patient-profile synchronization, and notification-job enqueue are performed in the appointment transaction. The response is returned after commit. Queue and notification dedupe keys, retry handling, and reuse of the notification path for waitlist acceptance/admin approval reduce duplicate processing.
- **Verification:** PHP syntax checks passed. No concurrent booking, transaction rollback, queue retry, deduplication, or dashboard consistency test ran against PostgreSQL.
- **Status:** PARTIAL / BLOCKED. Database-level deduplication cannot guarantee exactly-once SMTP delivery if a worker crashes after sending an email but before recording completion.

## Verification actually run

| Check | Result | Evidence / limitation |
|---|---|---|
| `npm run lint` | PASS | Completed successfully on the final frontend changes. |
| `npm run build` | PASS | `tsc -b` and Vite production build completed successfully. |
| PHP syntax lint | PASS | `php -l` passed on 12 changed backend/test PHP files using PHP 8.2.12. This validates syntax only, not PHP 8.3 runtime compatibility. |
| PHPUnit | BLOCKED | PHPUnit launcher stopped at Composer's platform check: dependencies require PHP >= 8.3.0; installed CLI is PHP 8.2.12. Tests were not run. |
| `git diff --check` | PASS | Exit code 0; Git emitted line-ending conversion warnings only. |
| Docker Compose config | PASS | `docker compose config -q` succeeded with temporary placeholder DB settings; no repository `.env` was created or changed for this check. |
| Docker build / service startup | BLOCKED | Docker daemon connection failed because `//./pipe/dockerDesktopLinuxEngine` does not exist. |
| PostgreSQL migration/API/E2E | BLOCKED | No test database or live backend was started. Migration v18 was not applied. |
| Browser smoke check | PARTIAL | Vite returned HTTP 200 and `/login` rendered. API calls from the app failed with connection refused because the backend was unavailable; no authenticated flow was tested. |

## Remaining verification

Run these checks in an isolated test environment with PHP 8.3+, Composer dependencies installed, Docker Desktop running, and test-only database credentials:

1. Run PHPUnit and the project's PHP/API integration tests.
2. Apply migrations through v18 only to a disposable PostgreSQL database; verify migration and rollback/data preservation as supported.
3. Exercise login/refresh/logout and role/ownership-denial scenarios over the API.
4. Exercise appointment cancel/reschedule rules, duplicate concurrent bookings, schedule conflicts, and availability updates.
5. Verify outbox commit/rollback, retries, deduplication, and dashboard/cache consistency.
6. Run browser E2E against the live test stack, including validation and API-error states.

Payment and chatbot implementation were not changed as part of this phase.
