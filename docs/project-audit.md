# Khảo sát dự án Medical Clinic System

**Ngày khảo sát:** 2026-11-02
**Phạm vi:** Source React/Vite, CakePHP 5, route/API, ORM tables, PostgreSQL schema và chuỗi SQL đến v18; các báo cáo Integration Audit và Remediation Phase 1.
**Thay đổi trong giai đoạn này:** Chỉ tạo tài liệu khảo sát. Không sửa source, không chạy migration, không kết nối hoặc thay đổi database.

**Cập nhật sau khảo sát:** Nội dung bên dưới là baseline lịch sử trước Phase 1. Source hiện đã có thay đổi schedule/appointment và migration v19; trạng thái kiểm thử thực tế được cập nhật trong [Phase 1 Verification Report](./phase-1-doctor-schedule-appointment-report.md) và [Feature Inventory](./feature-inventory.md).

## 1. Kết luận điều hành

Repository là một ứng dụng clinic single-site dạng **Modular Monolith** ở mức triển khai: một React SPA, một CakePHP API và một PostgreSQL database dùng chung. Source đã bao phủ nhiều nghiệp vụ: tài khoản bệnh nhân, đặt lịch, lịch bác sĩ, tiếp nhận và hàng đợi khám, hồ sơ/đơn thuốc, tồn kho thuốc, thông báo, nội dung, đánh giá và chatbot. Tuy nhiên, sự hiện diện của UI/API/schema không đồng nghĩa luồng đã được kiểm thử xuyên suốt.

**Không có luồng nghiệp vụ end-to-end nào được xếp COMPLETE trong khảo sát này.** Lý do là bằng chứng kiểm thử hiện có chỉ gồm một số unit test; các luồng tích hợp chưa được xác minh trên một stack test hoạt động. Báo cáo remediation gần nhất ghi `npm run lint`, `npm run build`, PHP syntax lint và `git diff --check` thành công; PHPUnit bị chặn do runtime PHP 8.2.12 trong khi Composer yêu cầu PHP >=8.3, Docker daemon không khả dụng, do đó chưa chạy API, PostgreSQL migrations hay E2E. Xem [Integration Remediation Phase 1 Report](./integration-remediation-phase-1-report.md).

Phát hiện quan trọng nhất trước khi phát triển tiếp:

1. Cần tạo môi trường kiểm thử cô lập dùng PHP 8.3+ và PostgreSQL/Docker; không thử migration trên DB hiện hữu hoặc production.
2. Admin schedule editor hiện có UI/API nhưng semantics “edit” không được định danh bằng schedule ID: form gửi `POST /admin/schedules`; API chỉ thêm hoặc thay đổi quy tắc theo overlap/shift. Khi khoảng giờ mới không overlap quy tắc cũ, thao tác sửa có thể tạo xung đột unique hoặc không thay đúng dòng. Ngày nghỉ/blackout chưa có mô hình.
3. Luồng lịch hẹn → tiếp nhận → queue → medical record → kết quả bệnh nhân đã có nhiều mắt xích, nhưng chưa có integration/E2E test chứng minh toàn tuyến.
4. Có hai nguồn đánh giá bác sĩ/phòng khám (`doctor_reviews` và `clinic_reviews`) mà đường ghi và đường hiển thị không thống nhất.
5. Scripts khởi tạo và service runtime cùng có trách nhiệm tạo schema queue; chuỗi SQL khởi tạo được duy trì ở nhiều file, chưa thấy migration ledger hoặc rollback chain.
6. Các chức năng thanh toán chỉ có bảng schema scaffold; không có workflow. Assistant chưa phải role trong database.

## 2. Kiến trúc thực tế

```text
Browser
  React 18 + Vite + React Router + TanStack Query
    Pages / layouts / components
      -> shared Axios client (base URL, JWT, refresh, booking idempotency)
        -> HTTP JSON API
          CakePHP 5 middleware / routes / AppController
            -> API controllers
              -> domain/application services + CakePHP ORM/Table classes
                -> PostgreSQL
                   appointments, schedules, clinical records, users, queue/jobs...
                -> integrations
                   SMTP email / SMS adapters / S3-compatible private storage
                   OpenAI or Ollama AI provider
          Worker + scheduler commands -> PostgreSQL queued_jobs -> email/reminder/waitlist
```

### Các lớp và điểm vào

| Lớp | Thành phần quan sát được |
|---|---|
| Frontend | `frontend/src/main.tsx`, `App.tsx`, `pages/`, `components/`, `layouts/`, `hooks/`, `services/api.ts`, `types/`, `utils/` |
| API bootstrap | `backend/src/Application.php`, `backend/src/Middleware/RequestIdMiddleware.php`, `backend/config/routes.php`, `backend/src/Controller/AppController.php` |
| HTTP/application | Controllers dưới `backend/src/Controller/Api/` |
| Nghiệp vụ | `AppointmentService`, `ClinicQueueService`, `WaitlistService`, `ChatAiService`, `QueueService`, notification/storage/auth services |
| Persistence | `backend/src/Model/Table/` và một số truy vấn SQL PostgreSQL trực tiếp; không thấy repository layer độc lập |
| Tích hợp ngoài | `backend/src/Integration/AI`, `Email`, `SMS`, `Storage` |
| Background | `backend/src/Command/` và các service `queue_worker`, `queue_scheduler` trong Compose |
| Database | PostgreSQL 16 theo Compose; `database/migrations/schema.sql` là baseline, các SQL migration bổ sung đến v18 |

`Application::services()` hiện để trống. Nhiều controller tự tạo service bằng `new` và truy cập Table trực tiếp; không có ranh giới module/package độc lập. Đây vẫn có thể vận hành như modular monolith, nhưng quy ước ownership của nghiệp vụ và schema chưa đồng nhất.

### Vai trò hiện có

Database `users.role` cho phép `patient`, `doctor`, `admin`, `receptionist`. Tự đăng ký trong `AuthController` chỉ tạo patient. Admin/receptionist dùng layout admin có menu khác nhau; role checks thật nằm ở API controllers. Endpoint settings trả danh mục bốn role hiện hữu, không phải công cụ tạo role/permission động. **Assistant chưa được định nghĩa** ở role constraint, frontend routing hay API policy.

Một số quyền cơ bản thể hiện trong source: patient đọc dữ liệu của mình; doctor đọc lịch/bệnh nhân và hồ sơ thuộc phạm vi khám; receptionist tập trung vào lịch hẹn; admin vận hành cấu hình và các màn quản trị. Cần xác nhận ma trận quyền nghiệp vụ chính thức trước khi thay đổi policy; tài liệu bảo mật hiện có tại [security-and-booking.md](./security-and-booking.md).

## 3. Database và migration hiện hữu

### Baseline schema

`database/migrations/schema.sql` định nghĩa các nhóm bảng:

- Identity: `users`, `email_verification_tokens`, `phone_otp_codes`.
- Danh mục và hồ sơ: `specialties`, `patients`, `patient_medical_history`, `patient_allergies`, `patient_medications`, `emergency_contacts`, `doctors`, `doctor_profiles`, `doctor_qualifications`, `doctor_experiences`, `doctor_schedules`.
- Vận hành khám: `appointments`, `appointment_slot_holds`, `appointment_waitlist`.
- Lâm sàng: `medical_records`, `medical_record_lab_results`, `diseases`, `medications`, `prescriptions`, `prescription_items`, `medical_images`, `medical_image_shares`.
- Trải nghiệm và vận hành: `chat_conversations`, `chat_messages`, `ai_usage_quota`, `notifications`, `payments`, `audit_logs`.

Các migration sau đó bổ sung doctor reviews, article/content fields, lịch portal/admin, clinic settings, queue, chat knowledge, inventory/stock movements, email verification attempts, status lịch, cancellation requests, waitlist appointment type, hybrid queue/slot holds, idempotency/overlap protections và refresh-session/notification deduplication.

### Thứ tự được khai báo

`database/setup.sql` chạy baseline, seed demo, rồi các SQL v2–v18. `database/migrations/production_setup.sql` lặp lại chuỗi schema/migration, nhưng không chạy seed. Các file mang nhãn v7 và v8 có nhiều migration riêng. v17 bổ sung idempotency key, duration constraint, PostgreSQL advisory lock/trigger chặn overlap và trigger audit append-only. v18 bổ sung `auth_refresh_sessions` cùng `dedupe_key` và partial unique index cho `queued_jobs`/`notifications`.

### Quan sát cần xử lý trước production/upgrade

- Chưa tìm thấy migration ledger/version state, migration runner config hoặc bộ `down`/rollback tương ứng; hiện có script SQL ghép chuỗi.
- `setup.sql` và `production_setup.sql` là hai danh sách thứ tự cần được giữ đồng bộ thủ công; scripts và seed có semantics khác nhau.
- `QueueService::ensureSchema()` còn tạo `queued_jobs`/index tại runtime trong khi schema đã thuộc migration; ownership schema bị trùng.
- Có một số SQL dùng `IF NOT EXISTS`, nhưng không thể suy ra toàn bộ chuỗi có thể chạy lặp trên database đã tồn tại. Migration v17 còn chủ động fail nếu phát hiện lịch đang overlap.
- Không có bằng chứng trong lượt khảo sát rằng schema thực tế ở môi trường nào đã chạy đến v18. Không kết nối database để kiểm tra.
- Bảng `payments` chỉ là scaffold trong baseline, không chứng minh đã có payment behavior.

## 4. Những điểm được xử lý so với Integration Audit cũ

`integration-audit-report.md` phản ánh trạng thái trước Remediation Phase 1. Đối chiếu source hiện tại cho thấy:

- Admin schedule screen đã được mount tại `/admin/schedules`; routes `/admin/schedules` đã có. Không còn đúng nhận định cũ “screen/route hoàn toàn chưa nối”.
- Patient appointment history hiện gọi API xem chi tiết, hủy và dời lịch; kết quả/đơn thuốc điều hướng sang Profile.
- Auth refresh/logout đã có implementation và frontend tự refresh; không còn đúng nhận định cũ rằng refresh trả 501.
- Booking enqueue notification qua outbox/dedupe đã được thêm vào đường booking theo remediation report.

Những cải tiến trên **chưa được kiểm thử end-to-end**. Các khoảng trống còn lại được cập nhật trong [Feature Inventory](./feature-inventory.md) và [Implementation Roadmap](./implementation-roadmap.md).

## 5. Trùng lặp, phân mảnh và API không được dùng đủ

### Trùng lặp hoặc ranh giới chức năng chưa rõ

1. **Ratings:** `doctor_reviews` (được `DoctorsController` đọc để tính rating bác sĩ) và `clinic_reviews` (được patient review form/controller ghi và admin moderation xử lý) tồn tại song song. Cần quyết định đây là hai loại rating độc lập hay một nguồn chuẩn; hiện không có bằng chứng chúng đồng bộ.
2. **Admin overview:** `pages/admin/Overview.tsx` là trang được mount; `pages/admin/Dashboard.tsx` là màn hình khác gọi cùng `/admin/dashboard` nhưng không được route tới.
3. **Doctor management UI:** `pages/admin/ManageDoctors.tsx` là màn đang được dùng; `pages/admin/ManageMedications.tsx` cũng gọi `/admin/doctors` nhưng không được mount, tên file không khớp chức năng và có thể gây hiểu nhầm.
4. **Schedule ownership:** doctor submit schedule request và admin schedule editor cùng thay đổi `doctor_schedules`, nhưng đi theo hai workflow/policy khác nhau (approval request vs recurring rule management).
5. **Appointment state transitions:** patient/doctor/receptionist/admin actions có API controllers khác nhau; common `AppointmentsController` có doctor adapter kế thừa, trong khi admin controller còn xử lý approval/cancel. Cần giữ một state-transition policy/service duy nhất.
6. **Queue schema:** SQL migration tạo `queued_jobs`; `QueueService::ensureSchema()` cũng tự khởi tạo bảng/index.

### Endpoint/service có code nhưng chưa thấy client dùng

Các trường hợp đối chiếu trong `routes.php` với call sites trong `frontend/src`:

- `POST /auth/request-otp` và `POST /auth/verify-otp`: API/backend only; không có UI flow.
- `GET /chat/conversations/{id}`: backend history endpoint; widget chỉ tạo conversation và gửi message, không restore history.
- `DELETE /appointments/holds/{id}`: release endpoint; booking UI chưa gọi khi người dùng bỏ form hoặc chọn slot khác. Hold còn cơ chế hết hạn.
- Admin REST resources cho `Diseases`: có backend controller/routes, chưa thấy page/API call frontend.
- `doctor_reviews` không có route ghi đánh giá trong patient UI; patient review form ghi `clinic_reviews`. Directory chỉ đọc aggregate từ `doctor_reviews`.

Các endpoint `admin/settings/permissions`, `admin/settings/audit-logs`, `admin/reports/appointments`, `admin/reports/no-show`, `admin/reports/export` có consumer trong Admin Settings/Reports; permissions tab chỉ hiển thị số lượng/mô tả role, không phải role editor.

Đây là danh sách các điểm có bằng chứng rõ, không phải khẳng định mọi endpoint khác đã được sử dụng đầy đủ.

## 6. Vấn đề kiến trúc cần xử lý trước khi mở rộng

| Mức | Vấn đề | Lý do |
|---|---|---|
| P0 | Không có môi trường kiểm thử runtime tương thích và cô lập | PHPUnit phụ thuộc PHP >=8.3; Docker daemon/API/PostgreSQL không được khởi động trong verification gần nhất. Không có kiểm thử tích hợp thì không thể xác nhận dữ liệu, authz hoặc migration. |
| P0 | Chưa có bằng chứng DB test đã nâng đến v18 | Refresh auth, booking dedupe và trigger v17 phụ thuộc migration. |
| P1 | Migration lifecycle thiếu version ledger/rollback được mô tả | Khó biết database đang ở phiên bản nào, nâng cấp/khôi phục không có quy trình chuẩn hóa. |
| P1 | State transition nghiệp vụ nằm rải giữa controller/service | Tăng nguy cơ khác policy giữa walk-in, online, waitlist, receptionist, doctor, admin. |
| P1 | API contracts/types chưa là nguồn chuẩn thống nhất | Frontend tự khai báo response types; chưa thấy OpenAPI/contract tests trong repository. |
| P1 | Test coverage chủ yếu unit-level | `backend/tests` có một số service tests; frontend package không khai báo test script. Không có automated end-to-end business flow suite được tìm thấy. |
| P1 | Data ownership/history policy chưa hoàn chỉnh | Patient medical history có schema và được đọc làm clinical context; chưa thấy patient-facing write/audit workflow. |
| P1 | Schedule exception model chưa có | Lịch recurring có, nhưng ngày nghỉ/blackout/khóa slot không có entity/API. |
| P1 | Review source phân đôi | Hai bảng có thể tạo số rating/ý nghĩa không nhất quán. |
| P2 | Service creation/schema management chưa nhất quán | Container rỗng, `new Service()` và runtime DDL; làm dependency isolation và test doubles khó hơn. |
| P2 | Role UI và API policy chưa hoàn toàn cùng bề mặt | Ví dụ backend schedule controller cho admin/receptionist nhưng frontend route chỉ cho admin; cần quyết định có chủ đích hay không. |

## 7. Phạm vi giai đoạn tiếp theo đề xuất

Không bắt đầu thêm domain module mới. Giai đoạn tiếp theo nên là **Core Workflow Verification & Stabilization**, bắt đầu bằng môi trường test sạch:

1. PHP 8.3+, Composer install/check và Docker/PostgreSQL chỉ dùng database disposable.
2. Nâng một database test mới qua đúng thứ tự baseline → v18; kiểm tra schema và dữ liệu seed, không đụng production/database hiện hữu.
3. Chạy PHPUnit; bổ sung/đối chiếu test API cho register/login/refresh/logout, role/ownership, slot/overlap/idempotency, schedule conflict, booking outbox và clinical completion.
4. Chạy một luồng E2E ưu tiên: bệnh nhân đặt lịch → receptionist check-in → bác sĩ ghi hồ sơ/kê đơn/công bố → patient đọc kết quả; xác minh notification/dashboard.
5. Sửa các lỗi được test tái hiện, gồm semantics edit schedule, sau khi người dùng duyệt giai đoạn triển khai.

Sau khi baseline ổn định, mới mở rộng lịch nghỉ/blackout hoặc workflow khác theo roadmap. Thanh toán trực tuyến và Assistant không thuộc phạm vi bước tiếp theo.

## 8. Giới hạn khảo sát

- Source và SQL được kiểm tra tĩnh; không kết nối API/database, không chạy migration hoặc E2E trong giai đoạn tài liệu.
- Lint/build/PHPUnit/Docker evidence được ghi theo báo cáo remediation gần nhất, không được chạy lại trong lượt khảo sát tài liệu.
- Không đánh dấu COMPLETE chỉ dựa trên việc tồn tại màn hình, route, controller hoặc bảng.
- Báo cáo này không phải security review, không xác nhận production readiness và không thay thế kiểm thử nghiệp vụ với dữ liệu synthetic.

## Tài liệu liên quan

- [Feature Inventory](./feature-inventory.md)
- [Business Workflow Design](./business-workflow-design.md)
- [Implementation Roadmap](./implementation-roadmap.md)
- [Integration Audit Report trước đây](./integration-audit-report.md)
- [Integration Remediation Phase 1 Report](./integration-remediation-phase-1-report.md)
