# Medical Clinic System — Integration Audit Report

**Audit date:** 2026-11-02  
**Scope:** Frontend/backend/database wiring and business-flow integration  
**Change policy:** No application source code or database data was changed; this report is the only deliverable created.

## Executive summary

The system has substantial integration across booking, clinical workflow, schedules, patient records, chat, and notifications, but none of the requested end-to-end flows qualifies as fully complete: several user-facing actions are inert, some backend endpoints are not wired into the UI, and prior tests cover selected components rather than all cross-module transitions.

| Flow | Status | Summary |
|---|---|---|
| Authentication and authorization | **PARTIAL** | Registration/login and role gates exist; refresh returns HTTP 501, OTP has no frontend flow, and restored UI identity is not revalidated against the token. |
| A. Appointment booking | **PARTIAL** | Slot lookup, temporary holds, idempotency, persistence, and concurrency protection are connected. Patient reschedule/cancel controls do not invoke those APIs; quick-book inputs are not carried into the booking flow. |
| B. Clinical visit | **PARTIAL** | Check-in, doctor queue, medical record, completion, publication, and patient record reads are connected, but patient appointment result/medication controls are inert and no full E2E test was found. |
| C. Chatbot | **PARTIAL / BLOCKED** | Authenticated UI, quota/emergency/RAG/provider path, and persistence exist. UI does not restore conversation history; live provider verification was blocked by the previously observed OpenAI HTTP 402. |
| D. Notifications | **PARTIAL** | In-app notifications, queued email, worker, and scheduler are connected; event coverage and consistent delivery across all booking paths are not complete. |
| E. Schedule management | **PARTIAL** | Doctor schedule submission, admin approval, and availability calculation are connected. The separate admin schedule CRUD page is not mounted and its expected API routes are absent. |
| F. Patient records | **PARTIAL** | Ownership-scoped patient/doctor record reads and profile editing exist. Patient medical-history editing/version history is not connected; profile changes lack an evident audit trail. |
| G. Payments | **MISSING** | A `payments` table exists, but no payment API, service, frontend workflow, or booking-status integration was found. |

**BLOCKED verification:** Live AI-provider behavior could not be established in the previous verification: the OpenAI attempt returned HTTP 402. This audit did not retry it.  
**Test evidence:** Earlier verification recorded PHPUnit **6 tests / 10 assertions**, booking concurrency checks, and synthetic-data API checks for patient/doctor/receptionist/admin medical-record access. These are historical results, not tests rerun during this static audit. No claim is made here that the complete flows pass end to end.

## 1. Architecture observed

```text
Browser
  React SPA (React Router + TanStack Query)
    pages/components -> shared Axios client (JWT header, booking idempotency key)
      HTTP API
        CakePHP middleware -> routes -> AppController JWT/role checks
          API controllers -> domain services -> CakePHP ORM / PostgreSQL
                                             -> queued_jobs / notifications
                                                -> worker + scheduler -> SMTP
          Chat service -> quota / emergency filter / RAG -> configured AI provider
```

- Frontend entry and route composition: [`frontend/src/main.tsx`](../frontend/src/main.tsx), [`frontend/src/App.tsx`](../frontend/src/App.tsx).
- API transport and authentication handling: [`frontend/src/services/api.ts`](../frontend/src/services/api.ts), [`frontend/src/hooks/useAuth.tsx`](../frontend/src/hooks/useAuth.tsx).
- Backend middleware and route table: [`backend/src/Application.php`](../backend/src/Application.php), [`backend/config/routes.php`](../backend/config/routes.php).
- Authorization is centralized in the API controller base and role-specific controllers; persistence is primarily through CakePHP ORM tables and PostgreSQL migrations. No separate repository layer was found in the traced paths.
- Notification email queue uses PostgreSQL `queued_jobs` and a worker/scheduler process. Redis is present in the Docker stack, but it is not the queue used by the traced email workflow.
- Core schema includes `doctor_schedules`, `patient_medical_history`, `notifications`, `payments`, and `audit_logs`: [`database/migrations/schema.sql`](../database/migrations/schema.sql).

## 2. Flow traces and integration gaps

### A. Booking: **PARTIAL**

**Connected path:** `BookAppointment` fetches doctor availability, creates a temporary slot hold, and submits the booking with `hold_id`. The shared API client adds an idempotency key. `AppointmentService` checks approved schedules, existing appointments and active holds, then persists the booking; migration v17 adds database-level overlap protection. The appointments list reads the resulting booking.

References: [`BookAppointment.tsx`](../frontend/src/pages/patient/BookAppointment.tsx), [`AppointmentService.php`](../backend/src/Service/AppointmentService.php), [`AppointmentsController.php`](../backend/src/Controller/Api/AppointmentsController.php), [`schema_v17_appointment_idempotency_and_overlap.sql`](../database/migrations/schema_v17_appointment_idempotency_and_overlap.sql).

**Gaps:**
- Patient-facing **Dời lịch** and **Hủy** buttons have no handlers. Backend reschedule/cancel routes exist, but the reschedule endpoint is not called by the frontend. The cancel endpoint is used in doctor/admin flows, not by these patient controls.
- The home quick-book action sends `specialty` in the URL, while the booking page reads `doctor`; collected quick-book date/phone are not passed into the booking wizard.
- Booking commits before patient-profile synchronization and notification work in the controller. Failures after commit can leave side effects incomplete; idempotent replay skips those side effects rather than reconciling them.
- Hold creation is wired; the explicit `DELETE /appointments/holds/{id}` release route has no frontend call found. Expiry is the remaining release path observed.

### B. Clinical visit: **PARTIAL**

**Connected path:** Reception/admin check-in changes appointment state and enters the doctor queue; the doctor can dispatch/receive appointments, create a medical record, complete an appointment when a record exists, and publish the record. Patient profile views medical records and prescriptions. API authorization and ownership paths were tested previously with synthetic data.

References: [`TodayAppointments.tsx`](../frontend/src/pages/doctor/TodayAppointments.tsx), [`AppointmentsController.php`](../backend/src/Controller/Api/AppointmentsController.php), [`MedicalRecordsController.php`](../backend/src/Controller/Api/MedicalRecordsController.php), [`Profile.tsx`](../frontend/src/pages/patient/Profile.tsx).

**Gaps:** In the patient appointment history, **Xem kết quả** and **Xem đơn thuốc** are inert buttons even though separate patient record/prescription views exist. The patient is not navigated from the appointment to those records. The full booking → check-in → examination → publish → patient-view journey lacks a single automated integration test.

### C. Chatbot: **PARTIAL / BLOCKED**

**Connected path:** The patient dashboard mounts `ChatWidget`; it creates a conversation and submits messages to authenticated routes. Backend processing includes the quota/emergency/RAG/provider pipeline, and conversations/messages are persisted.

References: [`ChatWidget.tsx`](../frontend/src/components/ChatWidget.tsx), [`ChatController.php`](../backend/src/Controller/Api/ChatController.php), [`routes.php`](../backend/config/routes.php).

**Gaps / limits:**
- `GET /chat/conversations/{id}` history exists but the widget never calls it. Reloading does not restore prior messages/conversation state.
- Live provider verification is **BLOCKED** by the prior OpenAI HTTP 402 result; do not infer provider success, timeout behavior, or live RAG quality from the code path alone.
- Earlier offline/synthetic tests do not establish live provider availability or credential/quota behavior.

### D. Notifications: **PARTIAL**

In-app notifications are stored and exposed to the UI; the frontend polls and supports mark-read. Appointment email notifications are queued, and Docker runs a worker/scheduler for queued email, reminders, and waitlist dispatch.

References: [`NotificationBell.tsx`](../frontend/src/components/NotificationBell.tsx), [`QueueService.php`](../backend/src/Service/QueueService.php), [`AppointmentNotificationService.php`](../backend/src/Service/AppointmentNotificationService.php), [`docker-compose.yml`](../docker-compose.yml).

**Gaps:** Notification delivery is performed after booking persistence, not through a single transactional outbox. The direct booking path sends patient/admin/doctor in-app notifications, while waitlist acceptance sends a patient notification and optional email but does not follow the same full recipient/profile-sync path. Failed side effects can therefore produce different user-visible outcomes for equivalent bookings. No end-to-end test of business event → queued job → worker → delivered email/status was established in this audit.

### E. Schedule management: **PARTIAL**

Doctor schedule requests are stored as pending; admin request approval updates their status. Availability calculation reads active, approved schedules, clinic opening hours, slot duration/capacity, existing bookings, holds, and waitlist offers.

References: [`ScheduleController.php`](../backend/src/Controller/Api/Doctor/ScheduleController.php), [`ScheduleRequestsController.php`](../backend/src/Controller/Api/Admin/ScheduleRequestsController.php), [`AppointmentService.php`](../backend/src/Service/AppointmentService.php).

**Gap:** A separate admin schedule CRUD screen/controller exists (`frontend/src/pages/admin/Schedules.tsx`, `backend/src/Controller/Api/Admin/SchedulesController.php`), but `App.tsx` does not mount that screen and `routes.php` does not register the `/admin/schedules` routes it calls. The request/approval flow is distinct and does not make this orphan CRUD surface reachable.

### F. Patient records: **PARTIAL**

The patient profile UI calls self-scoped APIs to read/update basic profile data, allergies, emergency contacts, and prescriptions. Medical-record access is restricted by role/ownership and was previously checked with synthetic records; patients could read their own published records, while other-patient and unpublished records were denied.

References: [`Profile.tsx`](../frontend/src/pages/patient/Profile.tsx), [`PatientsController.php`](../backend/src/Controller/Api/PatientsController.php), [`MedicalRecordsController.php`](../backend/src/Controller/Api/MedicalRecordsController.php).

**Gaps:** `patient_medical_history` exists in the schema and is read for clinical context, but no patient-facing write route/workflow was found. Profile updates persist, but no corresponding patient-profile change-history/audit write was found in the update path. This is separate from the medical-record access logging that exists.

### G. Payments: **MISSING**

The schema defines a `payments` table, but code searches found no payment route, controller/service, frontend call, transaction confirmation, or booking/payment-state transition. Treat this as a schema scaffold, not an implemented payment module.

Reference: [`schema.sql`](../database/migrations/schema.sql).

## 3. Frontend/API gaps

### Backend endpoints without a matching frontend call found

| Endpoint | Current state |
|---|---|
| `POST /auth/request-otp`, `POST /auth/verify-otp` | Routes/controllers exist; no frontend use found. Include only if OTP is an intended sign-in/recovery UX. |
| `POST /auth/refresh` | Route exists, but controller explicitly returns HTTP 501; frontend has no refresh flow. |
| `GET /chat/conversations/{id}` | History route exists; `ChatWidget` only starts a conversation and posts messages. |
| `GET /appointments/{id}` | Detail route exists; no matching frontend call found in the traced patient UI. |
| `PATCH /appointments/{id}/reschedule` | Backend route exists; patient **Dời lịch** control is inert and no frontend call was found. |
| `DELETE /appointments/holds/{id}` | Backend route exists; booking UI does not call it to release a hold. |

### UI actions without real behavior

- Patient appointment **Dời lịch**, **Hủy**, **Xem kết quả**, and **Xem đơn thuốc** buttons have no `onClick`/form action in [`PatientAppointmentsSection.tsx`](../frontend/src/components/PatientAppointmentsSection.tsx).
- The home quick-book action carries a specialty query parameter that the booking page does not consume, and does not carry the displayed date/phone values: [`Dashboard.tsx`](../frontend/src/pages/patient/Dashboard.tsx), [`BookAppointment.tsx`](../frontend/src/pages/patient/BookAppointment.tsx).
- Admin schedule CRUD screen is neither mounted in the route tree nor backed by the API routes it calls: [`App.tsx`](../frontend/src/App.tsx), [`Schedules.tsx`](../frontend/src/pages/admin/Schedules.tsx), [`routes.php`](../backend/config/routes.php).

These are source-level findings; the audit did not run a browser automation session.

## 4. Data/state synchronization findings

1. **Appointment side effects:** appointment commit, patient profile synchronization, in-app notifications, and email enqueue are not one atomic/outbox-driven operation. Retry/replay does not reconcile skipped side effects.
2. **Waitlist-created appointment:** acceptance creates an appointment through `AppointmentService`, then the controller notifies the patient and may queue email. It does not run the same profile synchronization and doctor/admin notification path as a normal booking.
3. **Patient medical history:** schema/read use exists without an identified write UI/API or change history.
4. **Authentication state:** `AuthProvider` restores `auth_user` from local storage without checking the token. On HTTP 401, the Axios interceptor removes `auth_token` but leaves `auth_user`, so client identity state can diverge from authorization state until logout/re-login.
5. **Appointment-to-record UX:** clinical records and prescriptions are available through Profile, but appointment history actions do not navigate to them.
6. **Payment/booking coupling:** no payment state exists in the application workflow, despite the schema table.

## 5. Prioritized implementation tasks

### P0 — Release blockers

**None confirmed by this static integration audit.** This does not mean the system is production-ready; the P1 items below leave important user workflows incomplete.

### P1 — Complete core workflows and consistency

1. Wire patient appointment cancel/reschedule controls to the existing APIs with eligibility rules, confirmation/error states, and query refresh.
2. Wire appointment result/prescription controls to the existing record/prescription views.
3. Correct quick-book contract: use a consistent specialty query parameter and carry supported date/contact values into the booking wizard (or remove inputs that cannot be honored).
4. Make the admin schedule CRUD screen reachable and register/authorize its API routes, or remove the dead screen/controller if request approval is the intended sole workflow.
5. Move booking notifications/profile synchronization to a reliable post-commit/outbox workflow, including idempotent replay reconciliation and consistent notification recipients for waitlist-created bookings.
6. Define and implement the patient medical-history update/audit policy, including history of changes for sensitive profile edits.
7. Align auth lifecycle: implement refresh or explicitly remove the unusable endpoint, decide whether OTP is supported, and clear/revalidate persisted identity when a token expires.

### P2 — Improve recovery and optional modules

1. Restore chat conversation history in the widget and display recoverable provider errors without implying a successful response.
2. Add end-to-end tests for chat quotas, emergency filtering, RAG retrieval, provider timeout/unavailable/HTTP errors, and persistence; use synthetic data.
3. Add end-to-end tests spanning booking → notifications → check-in → medical record publication → patient view, plus worker/email delivery.
4. Decide whether payments are in scope. If so, define provider, payment lifecycle, reconciliation, and booking-state rules before implementing the schema-backed module.
5. Add frontend/API contract tests for the discovered unused routes and dead UI controls.

## 6. Audit limits and verification status

- This was a source-level integration audit; no frontend/backend/database code was changed, and no existing database was modified.
- No tests were rerun as part of this audit. Historical verification evidence is listed above and should not be read as proof of the complete workflows.
- No browser-driven UI test was run, so inert controls were identified from their source markup/handlers rather than observed in a live browser.
- The live AI provider remains **BLOCKED** pending a working provider account/credits and credentials. Use only synthetic prompts for any retry.
- The pre-v17 database-copy/upgrade/rollback task was not established by this audit; no claim is made about upgrade retention or rollback support.
