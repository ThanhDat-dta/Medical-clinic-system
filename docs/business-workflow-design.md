# Business Workflow Design — Single Clinic

**Mục tiêu:** Mô tả luồng nghiệp vụ thực tế và target design cho một phòng khám, một cơ sở, theo kiến trúc Modular Monolith. Các kết quả triển khai/kiểm thử mới nhất được ghi trong [Phase 1 Verification Report](./phase-1-doctor-schedule-appointment-report.md).

## 1. Nguyên tắc thiết kế

1. Một React SPA gọi một CakePHP API; một PostgreSQL là nguồn dữ liệu chuẩn.
2. Các module là ranh giới logic trong cùng backend/deployment/database, không tách thành microservices.
3. Mỗi nghiệp vụ có một owner service và một state transition policy. Controller xác thực request/role, gọi application/domain service và trả response; không nhân đôi policy.
4. UI chỉ hiển thị kết quả do API trả về; không tự suy diễn quyền hoặc trạng thái đã commit.
5. Mọi ID tài nguyên patient phải được kiểm tra ownership/scope tại backend; role trong JWT không thay thế role hiện tại trong DB.
6. Side effects như email/notification được phát sau khi transaction nghiệp vụ commit, có dedupe/retry và trạng thái quan sát được.
7. Không có thanh toán online trong workflow hiện tại. Không đưa Assistant vào role matrix trước khi có quyết định nghiệp vụ.
8. Dữ liệu y tế trong thử nghiệm phải là synthetic; không gửi PHI thật đến provider ngoài.

## 2. Ranh giới module đề xuất

| Module logic | Trách nhiệm | Source hiện có |
|---|---|---|
| Identity & Access | Patient registration, email verification, JWT/refresh, role checks, audit identity | `AuthController`, `JwtService`, `AppController`, auth frontend |
| Clinic Catalog | Specialties, doctor public profile, doctors, qualifications, diseases, medications catalog | `DoctorsController`, `SpecialtiesController`, Admin doctors/diseases/medication APIs |
| Scheduling & Booking | Weekly schedules, availability, holds, booking/cancel/reschedule, idempotency, waitlist | `AppointmentService`, `WaitlistService`, schedule controllers |
| Front Desk | Search/appointment desk, walk-in, approve, check-in, cancellation requests | Admin appointments UI/controller |
| Clinical Encounter | Queue, start/complete encounter, visit note, medical record, lab results, prescription, publish | `ClinicQueueService`, `MedicalRecordsController`, doctor UI |
| Patient Record | Self profile, allergies, emergency contacts, published history, medical images/shares | `PatientsController`, `MedicalRecordsController`, image service/UI |
| Pharmacy & Inventory | Prescription dispensing, stock receipt/return, movement ledger | Admin medications controller, stock movement tables/UI |
| Communications | In-app notifications, email queue, reminders, waitlist offers | notification services, queue commands/worker |
| Content & Reviews | Public articles, authoring/review, clinic feedback moderation | article/review controllers and screens |
| AI Assistant (optional) | Conversation, quota, emergency filter, RAG and provider adapter | `ChatAiService`, `MedicalKnowledgeBase`, AI integrations |
| Clinic Operations | One-site settings, hours, daily cap, reporting/audit | `ClinicSettings`, Admin settings/reports |

Các module này cùng nằm trong CakePHP app và dùng PostgreSQL; “module” không hàm ý tạo database/schema/service mới ngay.

## 3. Luồng nghiệp vụ chuẩn hóa

### A. Authentication và authorization

**Luồng đích**

```text
Register patient
  -> validate unique identity + password
  -> create user + patient atomically
  -> enqueue verification email
  -> verify one-time code
  -> login -> access JWT + opaque refresh session
  -> protected route -> API verifies token, active user, current role, session
  -> refresh rotates token / logout revokes session
```

**Vai trò**

- Patient tự đăng ký; doctor/admin/receptionist được tạo/cấp quyền bởi quy trình quản trị.
- API là nơi cưỡng chế role và ownership; frontend route guards chỉ cải thiện UX.
- OTP hiện là backend capability, chưa phải UX đã được thống nhất.

**Acceptance cần kiểm thử:** email trùng, invalid password/code, verify hết hạn/sai nhiều lần, login chưa verify/inactive, role thay đổi, access expiry, refresh rotation/reuse, logout/session revoke, API 401/403. Refresh-session migration v18 phải có trên disposable DB.

**Hiện trạng:** phần code đã có, nhưng runtime/auth flow chưa được chứng minh trong báo cáo remediation.

### B. Booking và availability

**Luồng đích**

```text
Patient selects specialty/doctor/date/type
  -> read approved recurring schedule + clinic hours/settings
  -> calculate available slots (appointments + holds + capacity)
  -> acquire short-lived hold
  -> submit booking with Idempotency-Key and hold_id
  -> one transaction:
       lock clinic date / doctor / patient
       validate hold, schedule, duration, capacity, no overlap
       create appointment + synchronize permitted patient data
       enqueue booking-notification job with dedupe key
       commit
  -> return persisted appointment/status
  -> frontend refreshes appointment, profile, availability/dashboard queries
  -> worker handles notification/retry
```

**Policy hiện có trong source/schema:** appointment active không được overlap cho cùng doctor hoặc patient; cancelled/no-show giải phóng slot; slot hold khoảng 5 phút; appointment creation dùng idempotency và migration v17 bổ sung trigger/locking. Clinic capacity là giới hạn clinic-wide theo ngày, không phải cap riêng bác sĩ.

**Acceptance cần kiểm thử:** slot cũ/expired, hold của patient khác, duplicate key same/different payload, hai requests cùng slot đồng thời, cap clinic-wide, ngoài giờ/ngoài lịch, disabled online booking, transaction rollback, notification không được trả success trước commit, cache/dashboard refresh.

**Verification đã chạy:** booking/idempotency/replay, hai request cùng slot (201 và 409), ownership, reschedule/cancel và queued-job persistence trên PostgreSQL synthetic. Worker delivery/retry, booking UI runtime, hold lifecycle và ngưỡng hủy 24h/2h vẫn chưa được xác minh.

**Ghi chú:** `DELETE /appointments/holds/{id}` có backend route nhưng chưa được booking UI gọi. Availability là tính toán từ recurring schedules; không có ngày nghỉ/blackout.

### C. Receptionist và luồng khám

**Luồng đích**

```text
Online booking or receptionist walk-in
  -> appointment in persisted state
  -> receptionist confirms/checks in (ownership and valid transition)
  -> queue service assigns queue order
  -> doctor dispatches next patient / appointment becomes in_progress
  -> doctor saves visit note and clinical record
  -> prescription + lab results saved under encounter
  -> doctor completes encounter and publishes result
  -> patient sees only own published record and prescription
  -> relevant notifications and dashboards refresh
```

Database statuses include `pending`, `confirmed`, `checked_in`, `in_progress`, `completed`, `cancelled`, `no_show`, `late`; application service/controller must remain the authoritative transition policy. Separate direct updates should not bypass it.

**Role boundaries:** receptionist manages appointment operations and check-in, not clinical record access; doctor sees only assigned/authorized patients; patient sees own published record; admin policy for clinical data remains denied by default as documented in `security-and-booking.md`.

**Acceptance cần kiểm thử:** receptionist unauthorized clinical access; wrong doctor/patient ID; invalid state transition; missing diagnosis; duplicate record for one appointment; completion without record; unpublished record visibility; medication/allergy/stock checks; refresh patient history after publication.

**Hiện trạng:** endpoints and UI exist, but no current E2E proves the complete patient-booking-to-published-record path.

### D. Schedule management

**Luồng đích**

```text
Doctor submits recurring shift request
  -> request remains pending
  -> admin accepts/rejects with actor/timestamp
  -> approved schedule feeds slot calculation
  -> admin can separately manage clinic-authorized recurring rules
  -> doctor submits leave/blocked-time request
  -> admin approves/rejects; conflicts with active appointments are rejected
  -> approved exception removes overlapping availability
  -> bookings reserve valid slots
```

Schedule request approval and admin calendar management use explicit IDs and conflict checks. Admin may apply an exception directly; doctor-requested leave/blocked-time remains pending until approval. An exception that overlaps an active appointment is rejected; it never silently cancels or moves that appointment. Editing/deleting a recurring rule that removes coverage for an active future appointment is rejected. Migration v19 and API integration tests verify these behaviors on a synthetic database; the browser UI and rejection branch still need runtime verification.

**Acceptance đã kiểm thử:** shift boundaries, duplicate/overlap rejection, pending→approved, approved exception filtering, role/ownership guards, schedule create/edit/delete, booked-slot preservation. **Chưa kiểm thử:** browser UI, reject path và notification của schedule changes.

### E. Patient records and images

**Luồng đích**

```text
Authenticated patient -> self-scoped profile read/update
  -> controlled allergy/emergency-contact updates
  -> medical history change policy + audit
  -> doctor reads authorized history in encounter
  -> record/image changes saved with actor and scope
  -> patient reads only own published records and allowed files
```

Sensitive fields, medical-history write ownership, image sharing, signed URL expiry and audit retention require documented policy before expansion. Current source includes self profile/allergy/contact APIs, medical records, and private storage integration; no single history-edit/audit design has been located.

Clinical record reads are limited to the owning patient after publication, the active authoring doctor, or an admin with a current patient-scoped clinical grant. Appointment responses for admins do not embed records; grant-authorized reads use the medical-record endpoint. Receptionist responses do not include medical records.

### F. Medication and dispensing

```text
Doctor selects active medication and prescribed quantity
  -> server validates medication, dosage fields, allergy warnings and quantity
  -> prescription persists under medical record
  -> after the medical record is published, receptionist/pharmacy role dispenses or cancels
  -> stock movement ledger and stock total update atomically
  -> patient/doctor see consistent prescription status
```

Test stale stock, concurrent dispense, expiry, partial/cancelled dispense, return-to-stock, and audit trail before treating inventory as COMPLETE. No online payment step is part of this flow.

The dispensing API exposes only the information needed for dispensing and a medication-level allergy warning, not the medical record or raw allergy details. Unpublished prescriptions are not listed or dispensed. A previously dispensed historical prescription with an unpublished record may be cancelled only to return the complete stock with explicit confirmation; its response does not disclose prescription details.

Doctor employment-status changes and appointment transfers use the same transaction-scoped doctor-employment advisory lock. New application paths that change doctor employment status must acquire this lock before reading or writing that status; direct database writes do not participate in this application-level protocol.

### G. Notification

```text
Committed business event -> durable queued job/outbox row
  -> worker claims job safely -> recipient-specific delivery
  -> retry with bounded policy / dedupe
  -> update job and notification status -> dashboard refresh
```

At-least-once worker processing is realistic. DB dedupe does not guarantee exactly-once SMTP delivery in a worker crash window after provider acceptance. Monitor failed jobs and define operational retry/reconciliation.

### H. Chatbot (optional, after core clinic flows)

```text
Patient auth -> create/restore own conversation -> quota
  -> emergency filter
  -> retrieve current clinic facts + active knowledge
  -> compose bounded, non-diagnostic prompt
  -> provider adapter -> persist user/assistant result
  -> return disclaimer and recoverable provider errors
```

No PHI is to be sent to a provider in testing. Use synthetic prompts; test emergency false/positive cases, quota, missing knowledge, timeout/provider outage, message limits and conversation history. The current UI does not restore history, and live provider credentials/status were blocked in the prior verification.

### I. Reviews, content and reporting

- Article authoring → review/approval → public listing should be policy-controlled.
- Clinic review eligibility should derive from completed appointment; moderation state controls public display.
- Doctor rating and clinic review need an explicit data ownership decision to avoid split aggregates.
- Reports should be derived from persisted appointment/clinical events and tested against known synthetic data.

### J. Explicit exclusions

- **Online payment:** not implemented; do not add payment provider, callback or booking/payment lifecycle in this scope.
- **Assistant:** not a current role. Defer unless operations define responsibilities, record access and audit policy.
- **Multiple branches:** not required. Keep clinic-level settings and availability, do not introduce branch abstractions prematurely.

## 4. Tài liệu liên quan

- [Project Audit](./project-audit.md)
- [Feature Inventory](./feature-inventory.md)
- [Implementation Roadmap](./implementation-roadmap.md)
