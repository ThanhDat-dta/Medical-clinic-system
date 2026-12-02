# Feature Inventory — Medical Clinic System

**Ngày:** 2026-11-06
**Nguồn:** Source hiện tại, route/API, schema/migrations, reports và kiểm thử các phase/checkpoint trên database synthetic cô lập.

## Quy ước phân loại

- **COMPLETE** — UI/API/persistence của toàn luồng được nối và có integration/E2E evidence phù hợp.
- **PARTIAL** — Có một phần hoặc hầu hết code path, nhưng còn thiếu bước nghiệp vụ, consistency, policy hoặc kiểm thử xuyên suốt.
- **UI ONLY** — Có giao diện/hành động nhưng chưa có endpoint/data path đang được dùng.
- **BACKEND ONLY** — Có route/service/schema nhưng chưa có UI/consumer nghiệp vụ được tìm thấy.
- **MISSING** — Không có implementation nghiệp vụ; schema scaffold nếu có không tính là implementation.

Các trạng thái COMPLETE bên dưới chỉ áp dụng cho workflow và ranh giới đã nêu trong bằng chứng. Phase 1 được nghiệm thu với giới hạn SMTP đã chấp nhận; Phase 2 quản lý bệnh nhân và medical history đã kiểm thử bằng API và browser trên database synthetic cô lập. Xem [Phase 1 Verification Report](./phase-1-doctor-schedule-appointment-report.md) và [Phase 2 Verification Report](./phase-2-patient-management-report.md).

## Danh mục chức năng

| Module / chức năng | Trạng thái | Bằng chứng hiện tại và giới hạn |
|---|---|---|
| Đăng ký patient, email verification, login | **PARTIAL** | `pages/Register.tsx`, `VerifyEmail.tsx`, `Login.tsx` nối `AuthController`; cần kiểm thử mail queue, verify, duplicate, khóa tài khoản và authz thực tế. |
| JWT access + refresh rotation + logout | **PARTIAL** | Login, refresh rotation và revoke qua logout đã trả kết quả hợp lệ trên DB synthetic; vẫn thiếu browser/AuthProvider E2E và kiểm thử expiry thực tế. |
| Xác thực OTP bằng SMS | **BACKEND ONLY** | `requestOtp`/`verifyOtp` và OTP table có; không thấy frontend flow. SMS providers hiện là demo/null adapter, không xác nhận SMS thật. |
| Role routing và API role guards | **PARTIAL** | API xác nhận admin/receptionist/doctor/patient theo một số routes; patient bị chặn admin endpoint, unauthenticated request nhận 401. Frontend navigation chưa được chạy trên browser. Assistant chưa có. |
| Danh mục bác sĩ/chuyên khoa/slot công khai | **PARTIAL** | `DoctorsController` availability được gọi live; schedule approved và exception approved làm thay đổi slots. UI directory chưa được kiểm thử runtime. |
| Đặt lịch online | **PARTIAL** | API booking lưu appointment và queued job cùng transaction trên DB synthetic; idempotency replay trả cùng ID. Frontend booking page và hold/release chưa chạy E2E. |
| Slot hold release | **BACKEND ONLY** | API `DELETE /appointments/holds/{id}` có, frontend không gọi; hold expire là cơ chế giải phóng còn lại. |
| Booking idempotency và chống trùng | **PARTIAL** | API replay cùng key trả appointment ID cũ; hai request đồng thời cùng slot cho kết quả 201/409 và chỉ một appointment active. Frontend vẫn chưa có browser test. |
| Danh sách/chi tiết lịch patient | **PARTIAL** | API detail từ bệnh nhân khác bị 403; component `PatientAppointmentsSection` chưa được chạy trong browser. |
| Patient hủy/dời lịch | **PARTIAL** | API reschedule/cancel cập nhật DB và ghi audit ISO; truy cập của bệnh nhân khác bị 403. Ngưỡng policy 24h/2h chưa được xác minh runtime. |
| Patient đọc kết quả/đơn thuốc từ appointment | **PARTIAL** | Nút điều hướng Profile có; patient record list/detail lọc published. Không có E2E từ appointment đến record cụ thể đã publish. |
| Waitlist, offer, accept, expiry | **PARTIAL** | UI/backend/service/command và bảng có; acceptance dùng booking service. Chưa xác minh parity side effects và nhiều worker/request. |
| Receptionist/admin appointment desk, walk-in/check-in | **PARTIAL** | Admin appointments UI, walk-in, approval/cancel/check-in API có; chưa chạy quyền receptionist, queue và consistency. |
| Doctor queue và Encounter entry | **PARTIAL** | v23 có Queue Entry/Event, Encounter, idempotent accept và unique một Encounter active/Doctor. Source audit 3C.1 xác nhận Today UI đang đọc queue theo response shape sai (có thể lỗi render khi API trả mảng), dispatch thiếu `Idempotency-Key`, check-in gọi endpoint chỉ cho Admin/Receptionist; không có Encounter UI riêng và walk-in bị bỏ khỏi Appointment-centric views. Chưa chạy test trong 3C.1. |
| Doctor patient list/detail | **PARTIAL** | API kiểm tra scope qua Appointment cùng Doctor, gồm completed; UI có history/allergy/medication verification. Walk-in không có Appointment không vào directory/history; hành vi Doctor inactive và giới hạn lịch sử cần xác nhận. |
| Doctor examination, notes, diagnosis, treatment và vitals | **PARTIAL** | Today form gửi một POST tạo MedicalRecord và prescription; các field chính chưa có API lưu draft độc lập. `doctor_visit_note` trên Appointment là trường/luồng khác. |
| Doctor prescription | **PARTIAL** | MedicalRecord + prescription/items được tạo trong một transaction; cảnh báo allergy/stock có. Chưa có Doctor encounter workflow hoàn chỉnh, retry/replay trả record, hoặc xác minh concurrency dispensing. |
| Lab order/result | **MISSING** | Có bảng `medical_record_lab_results` nhưng không tìm thấy Doctor write/read workflow, lab order API hoặc Doctor UI. |
| Encounter completion/publication | **PARTIAL** | Backend complete/abandon/confirm/publish có; completion chủ yếu cần record tồn tại và tự confirm draft. UI vẫn gọi theo Appointment; publish notification path chỉ được gọi khi có `appointment_id`. |
| Addendum sau confirmation | **MISSING** | Có bảng addendum append-only và Encounter GET đọc addenda; không tìm thấy route/service/UI tạo addendum. |
| Medical image / attachment trong Doctor workflow | **PARTIAL** | Private storage, access check và signed URL có; Doctor upload gắn Appointment, chưa dùng `encounter_id`, nên chưa hỗ trợ walk-in theo Encounter. Storage lifecycle chưa được xác minh. |
| Patient medical records/prescriptions | **PARTIAL** | Profile lấy published record và prescriptions, detail có ownership checks. Chưa xác minh API với nhiều bệnh nhân runtime. |
| Patient profile và emergency contacts | **PARTIAL** | Bệnh nhân cập nhật hồ sơ và emergency contact qua UI/API thật; profile validation, audit và ownership được kiểm tra. Password/account verification vẫn thuộc workflow riêng và chưa kiểm thử trong Phase 2. |
| Admin/receptionist patient directory | **COMPLETE** | Search, detail, create sau duplicate review, PATCH allowlist, idempotency retry, accountless/linked-account edit và Backend warning snapshot đã được xác minh bằng API/Browser trên PostgreSQL synthetic qua 3B.1–3B.5; xem [3B.5 Integration & Acceptance Report](./phase-3-checkpoint-3b5-patient-management-integration-report.md). Clinical data không hiển thị trong Receptionist UI. Admin clinical-record grant boundary được kiểm thử bổ sung trên API thật; xem [3B.5 Admin Grant Verification](./phase-3-checkpoint-3b5-admin-clinical-grant-verification.md). PATCH 409 vẫn chưa kiểm thử do chưa có trigger an toàn. |
| Patient medical history và allergies | **COMPLETE** | Migration v22 lưu patient code, nguồn ghi nhận, người ghi nhận, trạng thái xác minh và thời điểm; patient self-report luôn unverified, doctor scoped có thể ghi nhận/xác minh. API, browser, ownership và audit đã kiểm tra. |
| Patient encounter history | **COMPLETE** | Bệnh nhân chỉ đọc encounter của mình; kết quả chỉ xuất hiện khi được publish. API ownership và browser UI đã kiểm tra với synthetic records. |
| Medical image upload/share/private URL | **PARTIAL** | Có UI upload, API ownership/visibility và storage provider; chưa kiểm thử private S3/local lifecycle, share policy hay URL expiration trong stack. |
| Doctor schedules do doctor submit / admin approve | **PARTIAL** | API test đã xác minh request pending → admin approve → availability cập nhật → doctor xóa rule. Browser runtime và nhánh reject chưa được test. |
| Admin recurring schedule editor | **PARTIAL** | `PATCH /admin/schedules/{id}` sửa đúng ID; API tạo/xóa đã được test. Sửa/xóa bị từ chối khi làm mất coverage lịch hẹn tương lai; UI editor chưa chạy browser E2E. |
| Quản lý ca nghỉ/khóa slot/holiday | **PARTIAL** | Migration v19, model/service/controller và UI cho pending/approved exceptions đã có; test xác minh approval lọc slot và từ chối exception trùng appointment. UI runtime, reject flow và cảnh báo tới người dùng chưa được kiểm thử. |
| Quản lý doctor accounts/profile/qualification verification | **PARTIAL** | Admin CRUD, doctor profile/qualification UI và verification API có; luồng tạo credential, xác minh tài liệu và disable doctor chưa có E2E. |
| Medication catalog / inventory / stock movements | **PARTIAL** | Admin UI/controller/migration v11 có nhập kho, dispense/cancel, lịch sử; bác sĩ kê đơn có cảnh báo allergy/stock. Chưa test transaction concurrency, return stock và reconciliation. |
| Disease catalog | **BACKEND ONLY** | Admin controller/resource routes tồn tại; không thấy frontend page hoặc API call. |
| Email/in-app notifications và worker | **PARTIAL** | In-app UI, queue/worker/scheduler/email templates và outbox/dedupe implementation có. Retry/replay, duplicate delivery và các event recipients chưa được xác minh xuyên suốt. |
| Hiển thị doctor rating aggregate | **PARTIAL** | Public directory đọc `doctor_reviews`; chưa thấy workflow ghi đánh giá vào bảng này nên dữ liệu có thể không phản ánh clinic feedback. |
| Gửi đánh giá bác sĩ riêng | **MISSING** | Không tìm thấy write API/UI cho `doctor_reviews`; patient review form hiện ghi `clinic_reviews`. |
| Clinic reviews/moderation | **PARTIAL** | Patient form/eligible/mine/public list và admin moderation API/UI có; chưa E2E approve/reject/publication. |
| Articles/content public + doctor/admin authoring | **PARTIAL** | Public pages, doctor draft submission, admin moderation/API/image upload có; chưa test quyền và publish/search xuyên suốt. |
| Chatbot conversation và AI response | **PARTIAL** | Widget → auth API → quota/emergency/RAG/provider/persistence có trong source. Widget không restore history; live provider và credentials chưa được kiểm chứng. |
| Chat history restore | **BACKEND ONLY** | API history có, nhưng ChatWidget chưa gọi history sau reload. |
| Chat knowledge base administration | **PARTIAL** | Admin UI CRUD, backend API/table và RAG lookup có; retrieval quality và provider failures chưa được E2E kiểm thử. |
| Admin dashboard/reports/export | **PARTIAL** | Dashboard/report API và mounted overview/export UI có; một dashboard screen khác là orphan. KPI correctness/export permission chưa được runtime verified. |
| Clinic settings | **PARTIAL** | Backend settings validation/update và Admin Settings UI có; một số setting (ví dụ SMS reminder) chưa thể suy ra rằng integration đã hoạt động. |
| Role/permission administration | **PARTIAL** | Settings API chỉ trả role counts/descriptions; không có permission editor hoặc dynamic role assignment UI. |
| Audit logs | **PARTIAL** | Audit table, append-only trigger, sensitive-access log và settings endpoint có; chưa xác minh coverage thống nhất cho mọi mutation/denied access. |
| Online payment | **MISSING** | Chỉ có bảng `payments` trong baseline. Không có payment controller/service/frontend/provider/callback hoặc booking-payment state workflow. |
| Assistant role / assistant portal | **MISSING** | Không có role schema, frontend route hoặc API policy. Chỉ bổ sung nếu clinic xác nhận có nhu cầu, không tự thêm vào scope. |
| Admin `Dashboard.tsx` alternate screen | **UI ONLY** | Có component gọi dashboard endpoint nhưng App route sử dụng `Overview.tsx`; screen này không được mount. |
| Admin `ManageMedications.tsx` alternate doctor management | **UI ONLY** | Component gọi doctor APIs nhưng route sử dụng `ManageDoctors.tsx`; filename/feature trùng và screen không được mount. |

### Checkpoint 3C.1 — Doctor Workspace audit

Source-level audit và đề xuất thiết kế được ghi tại [3C.1 Doctor Workspace Audit & Technical Design](./phase-3-checkpoint-3c1-doctor-workspace-audit-and-design.md). Kết luận **PARTIAL**: chưa có Browser/API test mới; đã xác nhận các mismatch UI/API queue, thiếu Encounter UI, lab workflow và addendum API. Policy v1.0 do người dùng cung cấp chốt Front Desk queue ownership, queue số chung mỗi ngày, diagnosis/note/vitals bắt buộc khi complete, thuốc/lab optional, giữ nguyên draft khi abandon, lab verification và component-level publication. Thiết kế kỹ thuật vẫn chờ phê duyệt; policy file độc lập trong repo và báo cáo 3A/Phase 3 tổng hợp chưa có. Không sửa source/schema và chưa bắt đầu 3C.2.

## Module map theo frontend/backend/database

| Module | Frontend | CakePHP/API/service | PostgreSQL |
|---|---|---|---|
| Auth/Identity | `pages/Login`, `Register`, `VerifyEmail`; `hooks/useAuth`; `services/api` | `AuthController`, `JwtService`, `AppController` | users, email verification, OTP, refresh sessions (v18) |
| Booking/Scheduling | `BookAppointment`, `PatientAppointmentsSection`, doctor/admin schedule pages | `AppointmentsController`, `DoctorsController`, Admin/Doctor schedule controllers, `AppointmentService` | appointments, schedules, slot holds, waitlist, idempotency (v17) |
| Reception/Doctor operations | Admin appointments, Doctor Today/Upcoming | Admin/Doctor `ClinicOperationsController`, `ClinicOperationsService`, `AppointmentsController` | appointments, check_ins, queue_entries/events, encounters (v23) |
| Patient management / history | Patient Profile, `PatientHealthHistory`, admin/receptionist and doctor Patients pages | Patient, Doctor Patients and Admin Patients API controllers; `AuditLogger` | patients, patient medical history, allergies, emergency contacts (schema provenance v22) |
| Clinical records | Patient Profile, Doctor TodayAppointments, MedicalImagesPanel | `MedicalRecordsController`, Doctor `ClinicOperationsController`, `MedicalImagesController`, private storage service | medical_records, prescriptions, lab-results scaffold, addenda (v23), images/shares |
| Pharmacy | Admin Medications, doctor prescription editor, patient prescription view | Admin MedicationsController, MedicalRecordsController | medications, prescription items, stock movements |
| Communications | NotificationBell, ChatWidget, WaitlistPanel | Notifications/Chat/Waitlist controllers, queue and notification services, AI adapters | notifications, queued jobs, chat tables/quota |
| Content/reviews | Article pages/admin+doctor authoring, review components | Articles/Reviews controllers | articles, clinic_reviews, doctor_reviews |
| Admin/reporting | Admin overview/reports/settings | Admin dashboard/reports/settings controllers | clinic_settings, audit_logs and aggregates |

## Tài liệu liên quan

- [Project Audit](./project-audit.md)
- [Business Workflow Design](./business-workflow-design.md)
- [Implementation Roadmap](./implementation-roadmap.md)
- [Phase 1 Verification Report](./phase-1-doctor-schedule-appointment-report.md)
