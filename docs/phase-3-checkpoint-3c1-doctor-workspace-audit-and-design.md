# Phase 3 — Checkpoint 3C.1: Doctor Workspace Audit & Technical Design

## Kết luận

**PARTIAL — audit source-level và thiết kế được cập nhật theo quyết định nghiệp vụ người dùng cung cấp; còn chờ phê duyệt thiết kế kỹ thuật. Chưa đủ căn cứ bắt đầu triển khai.**

Audit xác nhận có Doctor portal, API queue/encounter, MedicalRecord, prescription, publication và các ranh giới quyền ở Backend. Tuy nhiên, Doctor UI hiện vẫn chủ yếu vận hành theo Appointment cũ; có mismatch đã xác nhận giữa UI và hợp đồng queue hiện tại, thiếu Encounter workspace riêng, không có API/UI cho lab order và addendum, và các phần lâm sàng chính chưa thể lưu độc lập theo yêu cầu.

Checkpoint này chỉ đọc source/tài liệu và ghi nhận thiết kế. Không chạy test, build, migration, truy vấn database hoặc dịch vụ; không sửa Frontend/Backend/schema; không triển khai 3C.2. Các đề xuất dưới đây **không phải** quyết định thay đổi nghiệp vụ hay phê duyệt migration.

## 1. Phạm vi tài liệu và bằng chứng

### Đã đọc/đối chiếu

- [Implementation Roadmap](./implementation-roadmap.md), [Feature Inventory](./feature-inventory.md), [Business Workflow Design](./business-workflow-design.md), [Project Audit](./project-audit.md), [Security and Booking](./security-and-booking.md).
- [Checkpoint 1 — Database & Domain](./phase-3-checkpoint-1-database-domain-report.md), [Checkpoint 2 — Backend API](./phase-3-checkpoint-2-backend-api-report.md), [Checkpoint 2 supplementary implementation](./phase-3-checkpoint-2-supplementary-implementation-report.md), [Checkpoint 2 supplementary review](./phase-3-checkpoint-2-supplementary-review.md).
- [Reception Clinic Operations audit](./phase-3-reception-clinic-operations-audit.md) và các báo cáo 3B.1–3B.5, gồm [3B technical design](./phase-3-checkpoint-3b-patient-management-technical-design.md), [3B.5 integration report](./phase-3-checkpoint-3b5-patient-management-integration-report.md), và [Admin clinical-grant verification](./phase-3-checkpoint-3b5-admin-clinical-grant-verification.md).
- Source hiện tại của Doctor routes/layout/pages, Doctor/Appointment/MedicalRecord/MedicalImage controllers, `ClinicOperationsService`, migration v3/v23 và `Phase3OperationsIntegrationTest`.

### Tài liệu nguồn nghiệp vụ và báo cáo chưa có

- `docs/phase-3-business-policy-and-technical-decisions.md` không tồn tại trong workspace. Người dùng đã cung cấp tài liệu **“PHASE 3C — DOCTOR WORKSPACE: Thiết kế nghiệp vụ và kỹ thuật trước triển khai” (phiên bản 1.0)** qua attachment. Nội dung xác nhận nghiệp vụ đã chốt, thiết kế kỹ thuật đang chờ phê duyệt; báo cáo này đã cập nhật các policy tương ứng bên dưới. Attachment là snapshot read-only và không được sửa.
- [3B technical design](./phase-3-checkpoint-3b-patient-management-technical-design.md) từng ghi nhận chưa tìm thấy policy độc lập tại thời điểm đó; attachment là căn cứ bổ sung được cung cấp sau báo cáo 3B.
- Không tìm thấy báo cáo Phase 3 Audit/Verification tổng hợp độc lập hoặc báo cáo Checkpoint 3A trong danh sách `docs/`. Tài liệu gần nhất là [Reception Clinic Operations audit](./phase-3-reception-clinic-operations-audit.md), có phạm vi và thời điểm khác; không dùng nội dung cũ thay cho source hiện tại.
- Nếu có khác biệt, các quyết định Phase 3A/3B đã duyệt vẫn được bảo toàn; attachment cũng yêu cầu không phá vỡ chúng. Các điểm giao nhau cần xác nhận trong thiết kế kỹ thuật được ghi ở §10, không tự chọn policy mới.

### Cách diễn giải bằng chứng

- “Có trong source” không đồng nghĩa đã kiểm thử hoặc nghiệm thu.
- Báo cáo Phase 2 có bằng chứng cũ cho một số luồng Doctor patient-scope; checkpoint 3C.1 này không tái chạy và không mở rộng kết luận đó thành kiểm thử source hiện tại.
- Có test tích hợp trong source cho queue/ownership/concurrent accept/Encounter completion/publication. Test đó **không được chạy trong checkpoint này**.
- Worktree vốn đã có nhiều file source tracked bị sửa và nhiều file mới chưa tracked trước khi tạo báo cáo này. Không có source nào bị sửa trong checkpoint; các thay đổi trước đó được giữ nguyên.

## 2. Kiến trúc hiện tại

- Frontend React/Vite dùng React Router, React Query và Axios; Backend CakePHP API; PostgreSQL là nguồn dữ liệu chuẩn trong modular monolith.
- `ProtectedRoute roles={["doctor"]}` bao các route Doctor trong `frontend/src/App.tsx`; đây chỉ là UX guard. Backend vẫn kiểm tra role hiện tại và quyền sở hữu/scope.
- Doctor portal hiện gồm Overview, Schedule, Today, Upcoming, Patients, Settings và Articles. Không có route Encounter theo ID hay Encounter workspace độc lập.
- Các API queue/Encounter mới nằm trong `Api\Doctor\ClinicOperationsController` và dùng `ClinicOperationsService`; các màn Today/Upcoming vẫn đọc các Appointment endpoints cũ.
- Migration v23 bổ sung Check-in, Queue Entry/Event và Encounter; nó backfill các lượt cũ và nối MedicalRecord cũ với lịch sử tương ứng. Đây là phần bổ sung cho appointment-centric schema, không thay thế Appointment.
- Attachment chốt queue dùng số chung toàn phòng khám, reset mỗi ngày; Front Desk thực hiện check-in/call/skip/requeue/withdraw/readmission, Doctor chỉ nhận Queue Entry đã được gọi.
- Attachment chốt ba dữ liệu bắt buộc trước khi complete: diagnosis, clinical note và vitals hợp lệ; thuốc/xét nghiệm là tùy tình trạng. Complete tự công bố từng component đủ điều kiện, không công bố draft/chờ duyệt; không tự tạo tài khoản cho walk-in.
- Attachment giữ nguyên Encounter/draft cũ khi abandon; readmission tạo Encounter mới và không tự chuyển draft. Doctor có phân công hợp lệ trong lượt hiện tại được đọc lịch sử cần thiết do Doctor khác tạo, có audit.
- Không kết nối database hoặc service trong audit này. Không xác minh schema runtime hay cấu hình hiện tại của Docker/database.

## 3. Frontend Doctor Workspace — ma trận trạng thái

Phân loại là mức độ hiện diện/tích hợp theo source; không phải kết quả runtime.

| Chức năng | Trạng thái | Hiện trạng và căn cứ |
|---|---|---|
| Doctor route và role guard | **PARTIAL** | `/doctor/*` nằm dưới guard role `doctor`; Backend authorization phải tiếp tục là nguồn cưỡng chế. Chưa chạy Browser trong checkpoint này. |
| DoctorLayout và navigation | **PARTIAL** | Có nav, profile summary, notification bell, logout; layout chưa có Encounter navigation và không chứng minh trạng thái quyền/phiên runtime. |
| Doctor Dashboard | **PARTIAL** | `/doctor/overview` cấp thống kê và Appointment gần đây; dashboard dựa trên Appointment, không tổng hợp Queue/Encounter. UI có loading nhưng không có nhánh hiển thị lỗi/retry rõ ràng. |
| Today / queue | **PARTIAL — lỗi tích hợp đã xác nhận** | UI query `/doctor/queue` theo kiểu object `{current_exam, queue, average_exam_minutes}`, nhưng API trả `queue` là mảng Queue Entry và `date`. UI dispatch cũng không gửi `Idempotency-Key`; chi tiết ở §6. |
| Upcoming appointments | **PARTIAL** | Đọc `/doctor/appointments?upcoming=1`, lọc/tìm theo Appointment; không bao gồm walk-in không có Appointment, không phải danh sách Encounter. Lỗi có thông báo nhưng không có nút retry rõ ràng. |
| Doctor patient list/detail/history | **PARTIAL** | Có API thật, tìm kiếm/phân trang, tiền sử/dị ứng/thuốc, lịch sử và xác minh dữ liệu; Backend scope hiện dựa trên Appointment của Doctor, gồm `completed`. Walk-in không có Appointment không vào directory này. |
| Encounter workspace | **MISSING** | Không có route hoặc màn hình `/doctor/encounters/:id`; API GET/complete/abandon Encounter đã có. Today page là form gắn với Appointment, không nạp Encounter làm resource chính. |
| Encounter read/complete/abandon API | **API ONLY** | Backend có GET/complete/abandon theo Encounter ID và Doctor ownership; không có Doctor UI gọi các endpoint này làm workflow chính. |
| Khám lâm sàng | **PARTIAL** | Form hiện tại ghi một MedicalRecord bằng một POST; không có draft edit API/UI riêng. |
| Vital signs | **PARTIAL** | Huyết áp, nhịp tim, SpO₂ và cân nặng được lưu trên MedicalRecord; không có endpoint/lưu độc lập hoặc lịch sử đo riêng. Policy yêu cầu nhiều lần đo nếu cần, kèm người ghi, thời gian, đơn vị và lịch sử; schema/API hiện tại chưa biểu diễn đầy đủ. |
| Clinical note | **PARTIAL** | `clinical_notes` đi cùng MedicalRecord POST. `doctor_visit_note` là ghi chú nhanh khác, được PATCH vào Appointment; hai trường này không phải cùng một luồng dữ liệu. |
| Diagnosis và treatment plan | **PARTIAL** | Có các cột/form; diagnosis bắt buộc khi tạo MedicalRecord, treatment plan tùy chọn. Cả hai được gửi cùng một request với các thành phần khác. |
| Prescription | **PARTIAL** | UI chọn thuốc và gửi prescription items cùng request tạo MedicalRecord; Backend lưu record/prescription/items trong transaction. Stock/allergy warning không phải quy trình cấp phát; dispensing thuộc Admin medication APIs. |
| Lab order / lab result | **MISSING (schema scaffold)** | Có bảng `medical_record_lab_results`, nhưng không tìm thấy Doctor route/API tạo lab order hoặc ghi lab result, cũng không có UI Doctor cho chức năng này. |
| Hoàn tất Encounter | **PARTIAL** | Backend có endpoint theo Encounter; Today UI vẫn gọi Appointment completion. Backend tự confirm draft record khi hoàn tất; chưa kiểm tra diagnosis, clinical note và vitals hợp lệ theo policy mới được cung cấp. Trạng thái `pending_review` và điều kiện approval bổ sung chưa có trong Encounter schema hiện tại. |
| Addendum sau hoàn tất | **MISSING (schema scaffold)** | Có bảng append-only và Encounter GET đọc addenda; không tìm thấy API/service/UI để tạo addendum. |
| Công bố cho Patient | **PARTIAL** | Có Doctor publish endpoint và Patient chỉ đọc record đã publish theo các read path hiện tại. Policy mới yêu cầu auto-publication component-level sau completion, lọc draft/chờ duyệt và outbox/idempotency; luồng hiện tại là publish record thủ công và chưa đáp ứng semantics đó. |
| Tệp/hình ảnh y tế | **PARTIAL** | `MedicalImagesPanel` gọi API private file/signed URL. Doctor upload hiện yêu cầu Appointment thuộc Doctor; chưa nối `encounter_id`, chưa xác minh vòng đời storage/signed URL trong checkpoint này. |
| Loading, empty, error, retry, permission state | **PARTIAL** | Một số màn có loading/empty/error; nhiều query chỉ hiện lỗi không có retry UI. Today queue không expose query error; Overview không có error state rõ ràng. Không có Browser kiểm thử trạng thái trong checkpoint này. |
| Runtime/E2E của Doctor Workspace hiện tại | **NOT VERIFIED** | Không chạy Browser, API hoặc PHPUnit trong 3C.1; source mismatch không được tái hiện runtime. |
| Lịch làm việc và ngoại lệ | **PARTIAL** | Doctor Schedule UI nối API submit/delete schedules và exceptions; chưa kiểm thử lại trong 3C.1 và không thuộc luồng lâm sàng/Encounter trọng tâm. |
| Settings/qualification và Articles | **PARTIAL** | Có UI/API độc lập; không phải bằng chứng hoàn tất Doctor clinical workflow. |

## 4. Backend APIs và quyền truy cập

| API / nhóm | Quyền và phạm vi theo source | Giới hạn hiện tại |
|---|---|---|
| `GET /api/doctor/appointments` | Doctor; lọc `doctor_id` theo Doctor của user. | Trả Appointment, không phải Queue/Encounter; Today UI phụ thuộc API này. |
| `GET /api/doctor/queue` | Doctor; service lọc theo `doctor_id` hiện tại và ngày. | Trả `{queue: [...], date}`; mỗi phần tử có queue/check-in/patient/Encounter fields. SELECT không đổi Appointment hoặc Queue state. |
| `POST /api/doctor/queue/dispatch` | Doctor active; nhận queue entry đã `called`, idempotency key bắt buộc; chấp nhận và tạo Encounter. | Frontend hiện không gửi key; do đó không khớp contract. |
| `POST /api/doctor/queue-entries/{id}/accept` | Doctor active, phải được assign đúng entry; yêu cầu `Idempotency-Key`; entry phải `called`. | Không có UI hiện tại gọi endpoint cụ thể này. |
| `GET /api/doctor/encounters/{id}` | Doctor active; service truy vấn cả `encounter_id` và Doctor ID; foreign/missing được trả như không tìm thấy. | Có API nhưng chưa có Encounter UI. |
| `PATCH /api/doctor/encounters/{id}/complete`, `/abandon` | Doctor active và phải sở hữu Encounter; completion đòi MedicalRecord, abandon yêu cầu reason. | Không có frontend Encounter workflow hiện hành. |
| `GET /api/doctor/patients`, `/patients/{id}` và history/allergy mutations | Doctor; scope thông qua Appointment cùng Doctor, trạng thái `pending`, `confirmed`, `checked_in`, `in_progress`, `completed`, `late`; detail/history cũng lấy từ các Appointment này. | Không bao gồm walk-in chỉ có Check-in/Encounter. Scope lịch sử `completed` không có giới hạn thời gian trong source. |
| `POST /api/doctor/medical-records` | Doctor; phải thuộc Doctor và Appointment/Encounter đang `in_progress`; cần đúng một ID và diagnosis. | Một lần tạo record cho Encounter; không có endpoint cập nhật draft. Record và prescriptions tạo trong transaction. |
| `PATCH /api/doctor/medical-records/{id}/publish` | Doctor sở hữu record; chỉ sau khi Encounter/Appointment hoàn tất. | Side effects thông báo chỉ được gọi khi record gắn Appointment; không có cùng đường gọi cho walk-in Encounter. |
| `GET /api/medical-records/{id}` | Doctor chỉ đọc record có `doctor_id` trùng; Patient chỉ đọc record của mình và `is_published`; Admin cần grant riêng; Receptionist bị từ chối. | Không sửa policy trong checkpoint này. |
| `GET /api/doctor/medications` | Doctor đọc danh mục thuốc active/chưa hết hạn. | Đây là catalog, không phải lab API hoặc dispense API. |
| `/api/appointments/{id}/check-in` | Chỉ Admin/Receptionist theo `AppointmentsController::checkIn()`. | Today UI đang gọi từ Doctor; source cho thấy Doctor không có quyền thực hiện check-in. |
| Admin operations `call/skip/requeue/withdraw/readmission` | Các route thao tác vận hành nằm dưới `/api/admin/operations`; dùng actor, reason, idempotency và audit/event theo operation. | Doctor API không có thao tác call/skip/requeue; điểm này phù hợp với workflow design hiện có nhưng cần đối chiếu với mô tả “Doctor gọi bệnh nhân” trong yêu cầu. |

**Admin grant boundary:** Giữ nguyên chính sách hiện tại: Admin không mặc nhiên được xem clinical record; Backend yêu cầu clinical-record grant còn hiệu lực và ghi sensitive-access audit. Bằng chứng trước đó nằm trong [báo cáo bổ sung 3B.5](./phase-3-checkpoint-3b5-admin-clinical-grant-verification.md); không chạy lại tại 3C.1.

## 5. Database entities và quan hệ

| Entity | Quan hệ / invariant quan trọng theo migration và service |
|---|---|
| `appointments` | Lịch hẹn là một nguồn tạo Check-in; không đồng nhất với Encounter. Appointment có thể null trong luồng walk-in. |
| `check_ins` | Gắn patient/doctor; source là `appointment` hoặc `walk_in`; `previous_check_in_id` và `reentry_reason` giữ lịch sử readmission. Partial unique indexes ngăn nhiều active check-in cho Appointment hoặc Patient theo chính sách mới. |
| `queue_entries` | Mỗi Check-in có tối đa một Queue Entry; liên kết Doctor/schedule; queue status có waiting/called/skipped/withdrawn/accepted/no_show. Queue number unique theo service date; sequence hiện lưu theo service date, không theo doctor. |
| `queue_entry_events` | Lưu event history với actor, reason, status và queue number trước/sau; trigger ngăn UPDATE/DELETE. |
| `encounters` | Unique Queue Entry và Check-in; composite foreign keys ràng buộc queue/check-in/doctor/patient; partial unique index cho tối đa một Encounter `in_progress` trên mỗi Doctor. Walk-in Encounter không cần Appointment. |
| `medical_records` | Có thể liên kết Appointment, Encounter hoặc cả hai theo luồng; ít nhất một visit link là bắt buộc. Có `draft`/`confirmed`, confirmation actor/time, `is_published` và các trường diagnosis/note/treatment/vitals. Record confirmed không được sửa/xóa trực tiếp theo trigger. |
| `prescriptions`, `prescription_items` | Tạo trong cùng transaction với MedicalRecord qua API hiện hành; inventory dispensing là một flow khác. |
| `medical_record_lab_results` | Bảng kết quả xét nghiệm đơn giản gắn MedicalRecord; không có order entity/state hoặc Doctor write API được tìm thấy. |
| `medical_record_addenda` | Bảng append-only có `recorded_by`, reason, JSONB content và timestamp; DB bảo vệ không sửa/xóa. Hiện service chỉ đọc addenda ở Encounter response. |
| `medical_images`, `medical_image_shares` | Ảnh có ownership/visibility và private storage; v23 thêm `encounter_id`, nhưng Doctor upload API/UI vẫn dùng Appointment ID. |
| `audit_logs` / operation idempotency | Service ghi audit trong state transitions; controller ghi sensitive access cho đọc record/Encounter. Queue/Encounter operations có idempotency ở DB; tạo MedicalRecord không có replay contract và duplicate hiện trả 409. |

Database có các ràng buộc giao dịch quan trọng; không nên thay bằng kiểm tra UI. Migration v23 migration script là bằng chứng schema source, không phải xác nhận trạng thái của database đang chạy.

## 6. Thiếu sót và rủi ro đã xác nhận từ source

### F1 — Doctor Today queue không khớp response API

- UI gán `response.data.queue` vào kiểu object có `current_exam`, `queue`, `average_exam_minutes`; API thực tế trả `queue` là mảng và `date`.
- Khi response thành công, `clinicQueue` nhận mảng; biểu thức `clinicQueue?.queue.length` có thể dereference `length` trên `undefined` và làm render Today fail. Đây là kết luận từ JavaScript/source, chưa được tái hiện trên Browser.
- Các đọc `clinicQueue.current_exam`/`clinicQueue.queue` không biểu diễn payload API thực; danh sách queue, current Encounter và trạng thái nút dispatch sai.
- Đây là source-level mismatch; không chạy Browser để đo biểu hiện runtime.

### F2 — Dispatch UI không gửi idempotency key

- Axios interceptor chỉ tự thêm key cho `POST /appointments`; không thêm key cho `/doctor/queue/dispatch`.
- Doctor ClinicOperations endpoint trả 422 khi thiếu key. Test source hiện có cũng chứa assertion cho request thiếu key trả 422, nhưng test không được chạy trong 3C.1.

### F3 — Doctor Today gọi endpoint check-in không được phép

- UI gọi `PATCH /appointments/{id}/check-in` khi Appointment ở `confirmed` hoặc `late`.
- Backend `AppointmentsController::checkIn()` chỉ cho `admin` và `receptionist`; Doctor sẽ bị từ chối. Theo workflow design, check-in thuộc Front Desk; đây không phải lý do để nới role.

### F4 — Doctor UI còn Appointment-centric, bỏ sót walk-in

- Today/Upcoming và patient directory dựa vào Appointment.
- Walk-in tạo Check-in/Queue Entry mà không tạo Appointment; API Encounter có dữ liệu bệnh nhân nhưng không có UI route cho Doctor để mở Encounter đó.
- `DoctorPatientsController` cũng xác định scope bằng Appointment, nên walk-in không có Appointment không xuất hiện trong directory/history API này.

### F5 — Chưa có lưu độc lập các thành phần clinical

- `POST /doctor/medical-records` tạo một MedicalRecord duy nhất cùng diagnosis, clinical notes, treatment, vitals, advice/follow-up và prescription items.
- Tạo MedicalRecord và prescription items nằm trong transaction; đây là bảo đảm atomic cho payload hiện tại, nhưng không đáp ứng yêu cầu lưu từng thành phần lâm sàng độc lập.
- Không có API PATCH draft record. Nếu request commit rồi mất response, retry hiện có thể nhận 409 “đã có hồ sơ” thay vì replay resource/snapshot.
- Ghi chú nhanh `doctor_visit_note` được lưu riêng trên Appointment, nhưng khác `clinical_notes` của MedicalRecord và không thay thế việc lưu độc lập từng phần.

### F6 — Lab order/result chưa thành workflow

- Có bảng `medical_record_lab_results` và quan hệ đọc kèm MedicalRecord; không tìm thấy API/UI tạo order, cập nhật kết quả, trạng thái chờ/xác nhận/công bố hay audit tương ứng.

### F7 — Addendum chỉ có persistence scaffold

- DB yêu cầu addendum append-only và error message của trigger hướng tới append addendum khi đã confirmed.
- Không tìm thấy route/controller/service tạo addendum. Vì vậy sau khi record confirmed không có đường sửa an toàn sau khám theo chính sách đã duyệt.

### F8 — Completion chưa kiểm tra ba thành phần bắt buộc

- `completeEncounter()` khóa Encounter và cập nhật Encounter, Check-in, Appointment, audit trong transaction; draft record được tự động chuyển `confirmed`.
- Gate hiện tại chủ yếu là có record hay không. API create yêu cầu diagnosis nhưng completion không kiểm tra clinical note và vitals đã lưu/hợp lệ theo từng thành phần.
- Attachment đã chốt bắt buộc diagnosis, clinical note và vitals; thuốc và lab không bắt buộc chung cho mọi Encounter. Backend phải kiểm tra dữ liệu đã persist, không tin UI.

### F9 — Publication chưa đáp ứng component-level/auto-publish và walk-in

- Hiện Doctor gọi publish thủ công cho toàn MedicalRecord bằng một cờ `is_published`; attachment yêu cầu complete tự công bố từng component đủ điều kiện, không công bố draft/chờ duyệt.
- Queue email/in-app notification chỉ được gọi khi record có `appointment_id`; walk-in không chạy cùng notification path. Walk-in không có linked Patient account vẫn giữ dữ liệu nội bộ, không tạo account giả để công bố.
- Lưu `is_published` và phát notification không nằm trong cùng transaction/outbox trong controller này; lỗi sau khi lưu có thể tạo trạng thái đã publish nhưng thiếu notification. Chưa fault-injection/test runtime.

### F10 — Attachment API chưa chuyển theo Encounter

- v23 có `medical_images.encounter_id`, nhưng Doctor upload hiện cần Appointment hợp lệ; form panel cũng gửi `appointment_id`.
- Walk-in Encounter chưa có đường gắn tệp theo Encounter. Private storage, signed URL expiry và orphan cleanup chưa được xác minh trong checkpoint này.

### F11 — Không đồng nhất kiểm tra Doctor active

- ClinicOperations `currentDoctor()` yêu cầu `employment_status = active`; một số controller Doctor khác tìm Doctor theo `user_id` mà không lọc trạng thái đó.
- Cần thống nhất chính sách xử lý tài khoản Doctor đã nghỉ/ngừng hoạt động; hiện chỉ ghi nhận khác biệt source, chưa kết luận exploit hoặc thay đổi quyền.

### F12 — Error/retry và trạng thái giao diện chưa thống nhất

- Today/Upcoming có thông báo lỗi nhưng không có retry action rõ; queue query không hiển thị error/loading state riêng; Overview không hiển thị error state rõ ràng.
- Không có E2E hiện tại trong 3C.1 để xác minh dữ liệu stale, chuyển patient/Encounter, retry sau timeout hoặc giữ form khi lỗi.

## 7. Luồng Doctor đề xuất và cách xử lý các nhánh

Đây là thiết kế tuân theo các invariant đã nêu; không thay đổi policy.

| Trường hợp | Hiện có theo source | Hướng xử lý trong các checkpoint sau |
|---|---|---|
| Receptionist check-in Appointment | Check-in service tạo Check-in/Queue Entry; có transaction/idempotency. | Front Desk giữ quyền check-in; Doctor chỉ thao tác với queue entry đã được gọi. |
| Walk-in | Tạo Check-in/Queue Entry không có Appointment; database hỗ trợ. | Queue và Encounter UI phải hiển thị walk-in từ Queue Entry/Encounter, không yêu cầu Appointment. |
| Queue GET | Query chỉ đọc, lọc ngày/Doctor; không đổi trạng thái Appointment. | Giữ read endpoint không side-effect; kiểm thử trực tiếp dữ liệu/Appointment trước-sau. |
| Gọi bệnh nhân | Service `callQueueEntry` có; route vận hành hiện ở Admin operations. | Front Desk giữ quyền check-in/call/skip/requeue/withdraw/readmission; Doctor chỉ accept entry đã được gọi. |
| Bệnh nhân skipped | Transition và event có lý do/audit. | Giữ entry/event lịch sử; không xóa hoặc sửa event cũ. |
| Requeue | `requeue()` chuyển skipped về waiting và cấp queue number mới; operation idempotent. | UI hiển thị số mới và trạng thái; bảo đảm retry không cấp thêm số. |
| Patient rời hàng chờ | `withdraw()` và event có reason. | Front Desk xử lý; Doctor UI chỉ phản ánh kết quả, không tự bỏ queue. |
| Readmission | Tạo Check-in/Queue Entry mới, lưu previous check-in/reason, idempotency và audit. | Giữ liên kết check-in cũ/mới; test trạng thái active cũ và encounter active trước khi cấp lại. |
| Doctor đang có Encounter khác | Transaction khóa Doctor; unique partial index chống Encounter active thứ hai. | Trả conflict, UI giữ patient ở queue và cho retry sau khi ca hiện tại hoàn tất; không chỉ disable nút. |
| Accept/concurrent accept | Accept yêu cầu entry `called`, Doctor được assign, key; giao dịch tạo Encounter và đổi status. | Test cùng key replay, key khác race, sai Doctor 404/403 theo contract và invariant một ca active. |
| Lỗi mạng khi lưu component | Hiện record + prescription tạo atomic; retry record có thể nhận 409. | Dùng idempotency/version hoặc GET reconciliation để retry cùng mutation không tạo bản ghi trùng và UI nhận lại trạng thái đã commit. |
| Một component lưu thất bại | API hiện không lưu các thành phần riêng; record/prescription rollback cùng transaction. | Sau khi tách component, mỗi phần có draft/status/version độc lập; không đánh dấu Encounter complete nếu thành phần bắt buộc thiếu hoặc còn lỗi. |
| Abandon Encounter | Encounter abandoned, Check-in đóng; Appointment liên quan được đưa về `checked_in`; audit có reason. | Giữ Encounter cũ và toàn bộ draft; readmission tạo Encounter mới, không copy draft. Encounter mới có thể tham chiếu cũ theo Doctor scope. |
| Complete Encounter | Một transaction xác nhận draft, hoàn tất Encounter, đóng Check-in, cập nhật Appointment và ghi audit. | Backend xác thực diagnosis, note và vitals hợp lệ đã persist; thuốc/lab tùy chọn. Nếu cần duyệt bổ sung, chuyển trạng thái chờ duyệt thay vì complete. |
| Addendum sau completion | DB append-only có; API/UI chưa có. | Addendum mới chứa actor, reason, content, timestamp; giữ record ban đầu, audit cùng transaction; không mở khóa/ghi đè record confirmed. |
| Publish | API chỉ cho Doctor chủ sở hữu record sau completion; Doctor phải thao tác thủ công. | Auto-publication theo từng component đủ điều kiện sau completion; draft/chờ duyệt/không verified vẫn ẩn. Outbox/idempotency bảo đảm retry; chỉ linked Patient account nhận trên Portal. |

## 8. Các quyết định kiến trúc cần giữ

1. **MedicalRecord và domain components:** Không refactor/tách schema chỉ để “đẹp”. Có thể giữ MedicalRecord làm compatibility aggregate trong giai đoạn chuyển tiếp; hiện các field tổng hợp không đáp ứng yêu cầu lưu độc lập. Trước khi chọn API/table mới cần chốt component nào là độc lập, có version/status nào và quan hệ với record cũ.
2. **Appointment — Check-in — Queue Entry — Encounter:** Giữ riêng từng khái niệm. Check-in/Queue là vận hành; Encounter là một lượt lâm sàng; Appointment là lịch hẹn. Walk-in tiếp tục không cần Appointment. Không đồng bộ trạng thái bằng side effect khi chỉ đọc queue.
3. **Draft/confirmed:** Draft có thể lưu nhiều lần; confirmed là bất biến. Dùng optimistic concurrency/version hoặc row lock cho cập nhật draft; completion và update phải serialize. Không sửa record confirmed; chỉ tạo addendum append-only.
4. **Lưu từng thành phần:** Thiết kế API/component endpoints và retry semantics riêng. Transaction chỉ bao các thay đổi bắt buộc cùng nhau; failure của prescription/lab không được để UI báo ca hoàn tất sai.
5. **Completion/publication:** Completion chỉ thành công khi diagnosis, clinical note và vitals hợp lệ đã persist; nếu cần duyệt bổ sung chuyển `pending_review`. Khi complete, hệ thống tự công bố từng component đủ điều kiện theo policy, không công bố draft/chờ duyệt; dùng audit/outbox/idempotent events. Patient chỉ xem component đã publish. Walk-in không có account chỉ lưu nội bộ, không tạo account.
6. **Lab:** Bảng kết quả hiện tại chưa biểu diễn order lifecycle. Policy chốt `ordered` → `result_entered` → `pending_verification` → `verified`/`cancelled`; Doctor tạo order, người có quyền nhập kết quả, Doctor khác xác minh độc lập khi yêu cầu, và chỉ công bố sau khi đủ điều kiện. Cần thiết kế audit/history/actor/timestamp và compatibility trước migration.
7. **Attachments:** Tận dụng private storage/signed URL hiện tại nhưng thống nhất liên kết Encounter và Appointment, quyền visibility, share lifecycle, audit và cleanup khi DB write thất bại.
8. **Audit:** Ghi actor/object/action/time cho view/create/update/complete/abandon/addendum/publish; log metadata tối thiểu, không đưa clinical content/credential/PII dư thừa vào audit. Đối chiếu failed access riêng với successful access.
9. **Concurrency/multi-instance:** Dựa vào PostgreSQL transaction, row/advisory locks, unique constraints và idempotency lưu DB. Không dùng in-memory lock hoặc chỉ disable UI. Giữ thứ tự khóa nhất quán để giảm deadlock; test bằng request song song.
10. **Queue numbering:** Policy chốt số thứ tự dùng chung toàn phòng khám, reset mỗi ngày. Migration v23 có sequence theo ngày và unique number theo ngày, phù hợp scope chung; cần test cách reset/sequence thực tế khi triển khai, không sửa schema từ audit.
11. **Lịch sử bệnh nhân:** Doctor chỉ xem lịch sử khi được phân công hợp lệ trong Encounter hiện tại; cho phép đọc hồ sơ do Doctor khác tạo nhưng chỉ phần cần thiết và có audit. Không mở rộng thành patient-wide directory.
12. **Review authority:** Doctor phụ trách xác nhận; một số trường hợp cần Admin hoặc Doctor khác có grant riêng và audit. Admin không mặc nhiên được cấp quyền đọc/review. Tiêu chí yêu cầu review bổ sung và exact grant scope vẫn cần được định nghĩa.
13. **Encounter lifecycle:** Policy yêu cầu `pending_review` khi chờ duyệt; source schema hiện chỉ có `in_progress`, `completed`, `abandoned`. Không thêm status/migration trước khi hoàn thiện state transition và approval design.

## 9. Đề xuất các checkpoint 3C tiếp theo

### 3C.2 — Doctor Queue & Encounter Entry

- **Mục tiêu:** Làm Doctor Today đọc contract Queue Entry thật, mở/nhận Encounter theo ID; hỗ trợ Appointment và walk-in; không cho Doctor check-in.
- **Frontend:** Chuẩn hóa queue DTO, loading/empty/error/retry, trạng thái called/accepted, active Encounter link và key ổn định cho mutation/retry.
- **Backend:** Giữ `/doctor/queue`, accept/dispatch và ownership hiện có; chỉ sửa API contract có bằng chứng và được duyệt. Không nới quyền check-in.
- **Database:** Dự kiến không cần migration; giữ v23 constraints/events/idempotency. Xác minh trạng thái runtime trên synthetic DB ở checkpoint triển khai.
- **Quyền:** Doctor chỉ queue/entry/Encounter được assign; Receptionist/Admin giữ check-in/call/skip/requeue/withdraw/readmission theo policy.
- **Test bắt buộc:** Queue read không side-effect; Appointment và walk-in; call/skip/requeue/withdraw/readmission; missing/reused key; wrong Doctor; concurrent accept và active Encounter conflict; 401/403/404/409.
- **PASS:** UI hiển thị API state chính xác; request retry không tạo Encounter/entry trùng; DB events/audit khớp; role boundary được API test.
- **Phụ thuộc:** 3C.1 được duyệt; không thay đổi Clinic Operations policy.

### 3C.3 — Clinical Examination & Vital Signs

- **Mục tiêu:** Encounter workspace lưu clinical note và vitals độc lập dưới draft; vitals hỗ trợ nhiều readings, author/time/unit và giữ lịch sử.
- **Frontend:** Route Encounter riêng; form tách section và pending/error/retry; không làm mất dữ liệu khi lỗi/chuyển tab.
- **Backend:** Endpoint đọc/cập nhật draft có Doctor ownership, Encounter `in_progress`, validation và concurrency/version guard.
- **Database:** Cột hiện tại chỉ lưu một set vitals trên MedicalRecord; đánh giá nhu cầu nhiều readings/history. Migration chỉ sau technical approval.
- **Quyền:** Chỉ Doctor được assign; Patient chỉ đọc sau publish; Receptionist không đọc clinical.
- **Test bắt buộc:** Validation, foreign Encounter/Doctor, concurrent draft updates, lost response, audit/privacy và dữ liệu không bị lẫn khi chuyển Encounter.
- **PASS:** Lưu/đọc lại từng section qua API/DB; retry an toàn; Encounter vẫn active khi lưu component lỗi.
- **Phụ thuộc:** 3C.2.

### 3C.4 — Diagnosis, Treatment, Confirmation & Addendum

- **Mục tiêu:** Lưu diagnosis/treatment độc lập; Doctor phụ trách xác nhận, hỗ trợ trạng thái chờ duyệt và append-only Addendum.
- **Frontend:** Editor draft, xác nhận hồ sơ, trạng thái pending review và addendum có lý do; không sửa trực tiếp nội dung đã xác nhận.
- **Backend:** Owner-scoped APIs, grant riêng cho duyệt bổ sung, state transitions/version guard, audit.
- **Database:** Cột diagnosis/treatment và addendum scaffold đã có; cần thiết kế status/approval/relationship trước migration, không tự thêm schema.
- **Quyền:** Doctor được phân công xác nhận; Admin/Doctor khác chỉ review nếu có grant đúng scope; Admin không mặc nhiên đọc hoặc duyệt.
- **Test bắt buộc:** 401/403/404/409/422, sai/thiếu grant, concurrent confirmation, immutable confirmed record, addendum append-only và audit.
- **PASS:** Mỗi component lưu riêng; record confirmed không đổi; addendum giữ lịch sử; review chỉ người có quyền riêng mới thực hiện.
- **Phụ thuộc:** 3C.2–3C.3 và tiêu chí trường hợp cần duyệt bổ sung.

### 3C.5 — Prescription & Laboratory

- **Mục tiêu:** Prescription/lab components độc lập; thực hiện lab lifecycle đã chốt `ordered` → `result_entered` → `pending_verification` → `verified`/`cancelled`.
- **Frontend:** Prescription draft/confirm; lab order entry, result entry, verify/review và publication state.
- **Backend:** Encounter-scoped APIs, allergy/stock validation, role/grant checks; kết quả không thể tự xác minh bởi cùng actor nếu cần independent verification.
- **Database:** Prescription persistence hiện có; lab order entity/state/history/actor/timestamp chưa có. Migration cần technical approval và compatibility plan.
- **Quyền:** Doctor tạo order; người phù hợp nhập result; Doctor khác verify khi quy trình yêu cầu; Receptionist deny; patient chỉ dữ liệu đã công bố.
- **Test bắt buộc:** Transaction/retry, inactive/expired medicine, allergy/stock, concurrent dispensing, lab transitions, same-actor verification rejection, audit, unpublished result denial.
- **PASS:** Thuốc/lab không bắt buộc để complete; history/actors đúng, không tự verify, và chỉ result đủ điều kiện được công bố.
- **Phụ thuộc:** 3C.2–3C.4 và quyền nhập/xác minh cần được cụ thể hóa.

### 3C.6 — Completion & Publication

- **Mục tiêu:** Backend chỉ complete khi diagnosis, clinical note, vitals hợp lệ đã lưu; trường hợp cần duyệt bổ sung chuyển `pending_review`. Complete tự động công bố từng component đủ điều kiện.
- **Frontend:** Completion checklist; không có nút publish thủ công thay policy; hiển thị pending review và publication per component.
- **Backend:** Atomic completion/approval; component-level publication, audit và outbox/idempotency cho notification. Walk-in không linked account vẫn lưu nội bộ, không tạo account.
- **Database:** Đánh giá lifecycle/status per component, `pending_review`, publication events/outbox và addendum linkage; migration chỉ sau approval.
- **Quyền:** Doctor phụ trách; supplementary reviewer chỉ có grant riêng. Patient chỉ xem component đã publish; Admin grant boundary và Receptionist deny giữ nguyên.
- **Test bắt buộc:** Thiếu từng required component, double/concurrent completion, approval grant, draft/unverified hidden, per-component publication, lost event/retry, linked/unlinked walk-in và audit.
- **PASS:** Không complete khi thiếu required data; component chỉ publish sau điều kiện xác nhận/duyệt; retry không trùng event/notification; không lộ draft.
- **Phụ thuộc:** 3C.3–3C.5 và tiêu chí duyệt bổ sung.

### 3C.7 — Integration & E2E Acceptance

- **Mục tiêu:** Nghiệm thu full workflow từ check-in đến publish trên frontend/backend/Browser thật.
- **Frontend:** E2E Doctor + Receptionist + Patient flow; loading/error/retry, multi-Encounter switching, walk-in và Appointment.
- **Backend/API:** Authorization, business transition, idempotency, multi-request race, audit/privacy, negative cases.
- **Database:** PostgreSQL synthetic độc lập; đối chiếu read-only trước/sau; không dùng production hoặc `clinic_booking`.
- **Test bắt buộc:** PHPUnit tích hợp, API, Browser E2E, migration/compatibility nếu có migration đã duyệt, lint/build/syntax/diff checks.
- **PASS:** Không có critical flow chỉ được mock; số test/assertion/skipped/failure được báo chính xác; không có role bypass, duplicate transition hay clinical data leak.
- **Phụ thuộc:** 3C.2–3C.6 được nghiệm thu riêng.

## 10. Câu hỏi nghiệp vụ cần chốt trước khi triển khai

1. Tiêu chí nghiệp vụ nào khiến Encounter phải duyệt bổ sung; grant riêng áp dụng cho Admin/Doctor reviewer theo patient, Encounter, record hay component? Ai cấp/thu hồi grant?
2. Các tiêu chuẩn hợp lệ của diagnosis, clinical note và từng vital field/range/unit là gì; vital nào được phép thiếu?
3. Component nào mặc định đủ điều kiện auto-publish sau Doctor confirmation; field nào cần review/verifier riêng; có cho phép rút publication hoặc sửa lỗi bằng Addendum không?
4. Lab verification có bắt buộc Doctor khác cho mọi test hay chỉ test/policy cụ thể? Vai trò nhập kết quả ngoài Doctor và grant cấp quyền cần xác định ra sao?
5. Doctor inactive/terminated có được truy cập Encounter/history cũ đang assign/đã hoàn tất không, và ai xử lý active Encounter còn dang dở?
6. Walk-in không có linked Patient account chỉ lưu nội bộ; nếu patient account được liên kết về sau thì nội dung nào/điều kiện nào được phép công bố và gửi thông báo?
7. Doctor upload tài liệu cho walk-in cần gắn trực tiếp Encounter; có hỗ trợ chia sẻ giữa Doctor theo grant cụ thể hay chỉ Doctor điều trị?
8. Khi readmission tạo Encounter mới, điều kiện nào cho phép hiển thị/reference Encounter cũ ngoài việc Doctor có quyền truy cập?
9. Các status approval/pending_review và state transition giữa Encounter, component confirmation, lab verification và publication có cần audit/event schema riêng không? Thiết kế phải giữ idempotency và compatibility với dữ liệu v23–v25.

## 11. Kiểm thử và verification trong checkpoint này

| Hạng mục | Kết quả |
|---|---|
| Source và route review | **Đã thực hiện** — đọc source ở workspace hiện tại; đây không phải runtime verification. |
| Tài liệu policy/3A/Phase 3 tổng hợp | **PARTIAL** — policy nghiệp vụ Phase 3C có trong attachment người dùng; file policy độc lập trong repo, báo cáo 3A và Phase 3 audit/verification tổng hợp chưa tìm thấy. |
| PHPUnit/API/Browser E2E | **NOT RUN** — 0 tests, 0 assertions được chạy trong 3C.1. |
| Frontend lint/build, PHP syntax lint | **NOT RUN** — checkpoint chỉ audit/design, không sửa source. |
| Docker Compose, database, migration | **NOT RUN** — không khởi động service, không kết nối database, không chạy migration. |
| Production/`clinic_booking`/real patient data | **Không truy cập** — không có database connection hoặc test data trong checkpoint này. |
| Git worktree | **Đã kiểm tra trạng thái trước khi chỉnh tài liệu** — nhiều file source và docs có thay đổi tồn tại từ trước; không revert/ghi đè source. |

`backend/tests/TestCase/Integration/Phase3OperationsIntegrationTest.php` có test method về queue ownership, missing idempotency key, concurrent accept, Encounter completion/publication. Đây chỉ là bằng chứng test source tồn tại; test không được chạy trong checkpoint này và không được tính là PASS.

## 12. Files thay đổi và giới hạn

- Tạo báo cáo này.
- Cập nhật [Feature Inventory](./feature-inventory.md) và [Implementation Roadmap](./implementation-roadmap.md) với trạng thái audit, policy mới được chốt trong attachment và kế hoạch đề xuất.
- Không sửa Frontend, Backend, tests, migration/schema hoặc dữ liệu.
- Không bắt đầu 3C.2; không thay đổi policy, grant hoặc role.

**Điều kiện kết thúc:** dừng tại Checkpoint 3C.1, giữ kết luận PARTIAL và chờ người dùng phê duyệt thiết kế kỹ thuật. Quyết định nghiệp vụ trong attachment được ghi nhận là đã chốt; câu hỏi còn mở giới hạn ở §10. Không coi các checkpoint 3C.2–3C.7 là đã bắt đầu.
