# Phase 3 — Reception & Clinic Operations: Audit and Design Proposal

## Phạm vi và cơ sở

Đây là báo cáo **chỉ phân tích và đề xuất**, chưa phải xác nhận nghiệm thu Phase 3. Đã đọc báo cáo Phase 1, báo cáo Phase 2, Feature Inventory và Implementation Roadmap; đối chiếu mã nguồn, routes, migration và schema trong repository. Không sửa source, không tạo migration, không kết nối hoặc thay đổi database, không chạy worker/container hay kiểm thử runtime.

- Phase 1 được báo cáo **PASS WITH ACCEPTED LIMITATION**; SMTP thông thường không bảo đảm exactly-once.
- Phase 2 được báo cáo **PASS trong phạm vi đã kiểm chứng**; báo cáo có ghi rõ các mục NOT TESTED.
- Feature Inventory hiện đánh dấu receptionist/admin desk, walk-in/check-in và doctor queue/examination là **PARTIAL**.
- Implementation Roadmap ghi Phase 2 đã được báo cáo; Phase 3 chưa được triển khai.
- Mã nguồn hiện ở schema/migration v22 theo tài liệu dự án.

Tài liệu tham chiếu: [Phase 1 verification](./phase-1-doctor-schedule-appointment-report.md), [Phase 2 verification](./phase-2-patient-management-report.md), [Feature Inventory](./feature-inventory.md), [Implementation Roadmap](./implementation-roadmap.md).

## 1. Current Implementation Audit

### Đã có

| Thành phần | Hiện trạng xác nhận từ source/schema |
|---|---|
| Appointment | Bảng `appointments` lưu `patient_id`, `doctor_id`, `booking_source` (`online`/`walk_in`), `scheduled_at`, `queue_number`, `status`, `checked_in_at`, `started_at`, `completed_at`. Trạng thái gồm `pending`, `confirmed`, `checked_in`, `in_progress`, `completed`, `cancelled`, `no_show`, `late`. |
| Check-in | `PATCH /appointments/{id}/check-in` chấp nhận admin, receptionist và doctor; doctor bị giới hạn appointment thuộc mình. Chỉ `confirmed`/`late` được nhận, và appointment đang có yêu cầu hủy bị từ chối. Action cập nhật trực tiếp appointment status và timestamp. Không thấy transaction/row lock, idempotency key hoặc audit call tại action này. |
| Walk-in | `POST /admin/appointments/walk-in` chỉ nhận `patient_id` có sẵn và doctor đang active. `AppointmentService::createWalkIn()` mở transaction, khóa theo ngày và tài nguyên booking, tìm khoảng trống trong schedule, rồi tạo một **Appointment** có `booking_source='walk_in'`, `status='checked_in'`, `checked_in_at` và `queue_number`. Vì vậy hiện không thể tiếp nhận walk-in độc lập với Appointment. Request lặp không có idempotency contract riêng cho walk-in. |
| Queue | `GET /admin/appointments/queue` và `GET /doctor/queue` dựng queue từ appointments `checked_in`/`in_progress`; thứ tự và thời gian chờ được tính động. Không có bảng queue/queue-entry độc lập trong migration/schema. |
| Dispatch | `POST /doctor/queue/dispatch` lấy transaction-scoped PostgreSQL advisory lock theo doctor, từ chối nếu đã có appointment `in_progress`, chọn appointment `checked_in` phù hợp rồi chuyển thẳng appointment sang `in_progress`. Lock này là cơ chế hữu ích để tái sử dụng, nhưng chỉ bảo vệ dispatch hiện tại. |
| Late/no-show | Đọc queue hoặc dispatch gọi `markMissedAppointmentsLate()`, cập nhật `confirmed` thành `late` sau grace period 10 phút. Do đó GET queue có side effect. Không tìm thấy action/API vận hành đặt `no_show` trong controller được khảo sát; status vẫn tồn tại và được dùng trong dashboard/report. |
| Encounter/medical record | Không tìm thấy bảng `encounters`, `check_ins`, `queues` hay `queue_entries`. `medical_records.appointment_id` hiện NOT NULL và UNIQUE. Doctor `complete` yêu cầu record cho appointment, sau đó đổi appointment thành `completed`; record/visit lifecycle vì thế đang gắn chặt với appointment. |
| UI | Receptionist/admin dùng `/admin/appointments` để tìm bệnh nhân, đăng ký walk-in, xem queue và check-in. Doctor dùng `/doctor/today` để xem queue, gọi lượt, ghi medical record và hoàn tất appointment. Patient có trang xem appointments và endpoint `/patients/me/encounters` cho lịch sử đã hoàn tất/record được công bố. Chưa thấy route/component dành riêng cho queue display tại khu chờ. |
| Phân quyền | API admin appointment controller yêu cầu `admin` hoặc `receptionist`; doctor queue/dispatch yêu cầu doctor và lấy doctor từ user đăng nhập. Check-in hiện còn cho phép doctor. Frontend receptionist có navigation giới hạn, nhưng endpoint backend vẫn là ranh giới bảo mật bắt buộc. |
| Audit/notifications | Có `AuditLogger` và `audit_logs`; booking, hủy và đổi lịch có audit ở service/controller. Không thấy audit tương ứng cho check-in, walk-in creation hoặc dispatch. Queue notification không nên chứa triệu chứng/chẩn đoán. Appointment notification outbox hiện có cơ chế lịch sử/dedupe/recovery, nhưng không thay thế operational event history. |
| Idempotency/concurrency | Migration v17 và `AppointmentService` có idempotency cho online booking; v17 cũng củng cố chống overlap. Không thấy cơ chế tương đương cho check-in/accept/walk-in. Dispatch có advisory lock; check-in hiện không khóa hàng appointment. |

### State transitions hiện hữu và vấn đề

- Check-in: controller cho `confirmed|late → checked_in`; không có bản ghi sự kiện check-in riêng.
- Doctor nhận lượt: `checked_in → in_progress` trên chính Appointment.
- Hoàn tất: `checked_in|in_progress → completed`, nếu đã có MedicalRecord.
- Late được tạo bởi thao tác đọc queue; `no_show` chưa có luồng nghiệp vụ được tìm thấy.
- Hủy appointment và đổi lịch có transaction/audit/outbox ở các đường nghiệp vụ hiện có, nhưng việc hủy sau check-in cần được phối hợp với queue/encounter riêng khi có mô hình mới.

Các mốc được xác nhận ở trên là **đọc mã/schema**, không phải kết quả kiểm thử Phase 3. Báo cáo Phase 1/2 xác nhận các luồng appointment và patient history trong phạm vi của chúng; không chứng minh check-in, queue entry hay encounter độc lập đã được kiểm thử.

Nguồn chính: [schema.sql](../database/migrations/schema.sql), [migration v16](../database/migrations/schema_v16_hybrid_queue.sql), [migration v17](../database/migrations/schema_v17_appointment_idempotency_and_overlap.sql), [routes.php](../backend/config/routes.php), [AppointmentsController](../backend/src/Controller/Api/AppointmentsController.php), [Admin AppointmentsController](../backend/src/Controller/Api/Admin/AppointmentsController.php), [AppointmentService](../backend/src/Service/AppointmentService.php), [ClinicQueueService](../backend/src/Service/ClinicQueueService.php), [TodayAppointments.tsx](../frontend/src/pages/doctor/TodayAppointments.tsx), [Appointments.tsx](../frontend/src/pages/admin/Appointments.tsx).

## 2. Feature Gap Analysis

| Yêu cầu Phase 3 | Khoảng trống |
|---|---|
| Appointment tách khỏi check-in | Check-in chỉ là cập nhật status/timestamp của appointment; không lưu arrival event, người tiếp nhận, lần check-in, lý do void hoặc nguồn. |
| Walk-in không cần Appointment | Walk-in bắt buộc chọn patient đã có và tạo appointment trong một slot trống; chưa thể nhận bệnh nhân không có tài khoản/hồ sơ hoặc không cần lịch hẹn. |
| Queue Entry có vòng đời riêng | Queue được suy ra từ appointment status, không có token/position bền vững, history skip/requeue/call, trạng thái withdrawn hay idempotent enqueue. |
| Encounter độc lập | Không có entity/ID/lifecycle riêng; record phải có appointment và appointment là đối tượng bị hoàn tất. Walk-in appointment-free không thể có record theo schema hiện tại. |
| Patient intake | `patients.user_id` hiện NOT NULL UNIQUE; contact phone/email gắn qua User. Không thể tạo hồ sơ walk-in không có account mà không mở rộng cách biểu diễn Patient. |
| Queue display | Chưa có API/UI display riêng. Queue API hiện trả appointment cùng patient data; không thể dùng nguyên response đó cho màn hình công khai. |
| No-show, skip, hủy sau check-in | Có status `no_show`, nhưng chưa thấy thao tác ghi nhận no-show; skip/requeue chưa có; hủy sau check-in chưa có queue state để rút lượt mà vẫn bảo toàn lịch sử. |
| Audit coverage | Có audit subsystem nhưng các hoạt động reception/dispatch quan trọng nêu trên chưa có event/audit đầy đủ. `audit_logs` chung không phải state history có schema/constraint cho mỗi transition. |
| Concurrency | Dispatch được khóa theo doctor; simultaneous check-in, walk-in replay và acceptance cùng một queue item chưa được bảo vệ bằng cùng một invariant/unique constraint. |
| Queue GET side effect | Đọc queue tự đổi `confirmed → late`; query có thể làm thay đổi nghiệp vụ và audit không rõ ràng. Cần chuyển late/no-show processing sang command/action tường minh. |
| UI workflow | Reception và doctor screens có chức năng một phần, nhưng không có check-in/walk-in → persisted queue entry → doctor accept → independent encounter xuyên suốt. Chưa có queue display an toàn. |

## 3. Database Design Proposal

Không tạo bảng `queues` chỉ để biểu diễn một cơ sở/phòng khám. Queue có thể được xác định bởi ngày phục vụ và doctor; giữ sequence/counter theo doctor/ngày. Trước khi migration, lập data inventory trên **DB test được duyệt**, đặc biệt các appointments đã `checked_in`, `in_progress`, `completed`, medical records và audit history. Không chạy truy vấn hoặc migration trên `clinic_booking`/production trong giai đoạn audit.

### Thực thể đề xuất

1. **`check_ins`** — mỗi lần tiếp nhận có `patient_id`, `doctor_id`, `appointment_id NULLABLE`, `source` (`appointment`/`walk_in`), `status` (`recorded`/`voided`), `arrived_at`, `recorded_by`, `voided_at/by/reason`, `idempotency_key` hoặc liên kết request. Appointment nullable là điều kiện để walk-in không cần lịch hẹn. Check-in đã ghi không bị xóa.
2. **`queue_entries`** — một entry cho check-in: `check_in_id`, `doctor_id`, `service_date`, token/sequence, trạng thái hiện tại, `created_at`, `called_at`, `accepted_at`, `withdrawn_at`, `version`. Unique `check_in_id`; unique `(doctor_id, service_date, token)`. Chỉ cho phép tối đa một entry đang hoạt động cho một check-in. Entry là object riêng, không dùng `appointments.queue_number` làm source of truth.
3. **`queue_entry_events`** — append-only event cho enqueue/call/skip/requeue/accept/withdraw, actor, state cũ/mới, reason, thời gian, request/idempotency reference. Ghi cùng transaction với state hiện tại.
4. **`encounters`** — một encounter được mở khi doctor nhận một Queue Entry; `check_in_id` unique, patient/doctor, lifecycle status, `started_at`, `completed_at` hoặc `abandoned_at`, actor/reason và timestamps. Appointment liên kết qua Check-in (hoặc thêm reference trực tiếp chỉ khi có invariant đồng nhất được DB/service bảo đảm). Encounter không tạo ở bước Appointment booking hay reception check-in.
5. **MedicalRecord compatibility** — thêm nullable unique `encounter_id`; cho phép `appointment_id` nullable nhưng ràng buộc mỗi record phải gắn với Encounter hoặc legacy Appointment. Record mới gắn Encounter; record cũ appointment-only được giữ và migrate/backfill có kiểm soát. Với appointment-linked encounter, API có thể trả appointment qua Encounter → Check-in; tránh tạo hai record cho cùng lần khám.
6. **Idempotency** — tái sử dụng mẫu request hash/unique scope của `appointment_idempotency_keys` hoặc tách request table dùng chung nếu cần nhiều operation. Unique theo actor + operation + key; cùng key/request trả lại kết quả ban đầu, key dùng lại với payload khác trả 409. Không xóa audit/business history khi hết hạn idempotency.
7. **Daily sequence** — bộ đếm hoặc sequence an toàn theo doctor/service date. Cấp số trong transaction, không dùng `MAX(queue_number)+1` không khóa. Unique constraint là lớp bảo vệ cuối cùng.

### Patient walk-in không có account

Schema hiện bắt buộc `patients.user_id NOT NULL UNIQUE`; việc tạo Patient không có login cần quyết định kiến trúc trước migration. Đề xuất hỗ trợ patient profile tối thiểu cho walk-in với `user_id NULL`, contact fields cần thiết trên patient/contact record, `patient_code` hiện hữu, audit và quy tắc nhận diện trùng. Không tự tạo User/JWT/account verification. Không tự merge chỉ dựa vào tên hoặc số điện thoại dùng chung; giao diện phải cảnh báo hồ sơ tương tự và yêu cầu lễ tân xác minh trước khi chọn/tạo. Liên kết tài khoản về sau phải là quy trình an toàn riêng, không thuộc scope Phase 3 hiện tại.

### Tương thích dữ liệu cũ

- Không drop/cascade lịch sử đã tồn tại.
- Tạo migration theo kiểu expand → backfill có kiểm tra → chuyển consumer → constrain/contract ở bước riêng.
- Giữ nguyên id Appointment, patient, doctor, medical record, audit và notification.
- Backfill Encounter cho dữ liệu cũ cần quy tắc rõ: record hiện có là bằng chứng mạnh về lần khám; appointment đã completed nhưng thiếu record phải được gắn provenance/legacy policy, không bịa thời điểm bắt đầu/kết thúc. Ghi timestamp unknown nếu dữ liệu gốc không có.
- Không chuyển `appointments.status` hoặc xóa `queue_number` ngay trong migration đầu. Trong thời gian tương thích, new check-in/queue/encounter tables là source of truth; các trường status cũ chỉ là projection tương thích trong cùng transaction. Gỡ projection chỉ sau khi API/UI và regression chứng minh không còn consumer.

## 4. State Machine

### Check-in

```text
recorded ──(authorized correction + reason)──> voided
```

- Check-in là sự kiện arrival đã ghi, không phải Appointment status.
- Check-in Appointment: chỉ nhận khi appointment còn hợp lệ, không bị hủy/no-show/đang có cancellation request. Unique partial invariant cho tối đa một check-in đang hoạt động trên appointment.
- Retry cùng idempotency key trả cùng check-in. Request mới khi check-in đang hoạt động trả existing result/409 theo API contract; không tạo thêm entry.
- `voided` là sửa sai có audit, không xóa. Check-in sau đó chỉ cho phép qua quy trình re-admission tường minh, có lý do và policy; không cho client tự tạo check-in thứ hai.
- Check-in thành công tạo đúng một Queue Entry trong transaction. Appointment status có thể được duy trì như projection để tương thích, không phải check-in record.

### Queue Entry

```text
waiting ──> called ──> accepted
   │           │
   ├──> skipped <──┘
   │       │
   │       └──> waiting (requeue, có event/reason)
   └──────────────> withdrawn
called ───────────> withdrawn
```

- `accepted` kết thúc vòng đời queue entry và tạo Encounter cùng transaction.
- Skip là sự kiện có lưu lịch sử; requeue vẫn giữ cùng entry/token hoặc cấp token mới theo policy được phê duyệt, không tạo entry trùng.
- Hủy appointment sau check-in: đánh dấu queue entry `withdrawn`, ghi event và xử lý check-in theo policy; không xóa arrival/queue history.
- No-show chỉ áp dụng cho appointment chưa check-in, sau grace period và qua một action/command tường minh có actor/audit. Không đặt no-show cho walk-in hay check-in đang hoạt động.

### Encounter

```text
in_progress ──> completed
      └───────> abandoned (reason required)
```

- Encounter chỉ khởi tạo lúc doctor accept queue entry; transaction bảo đảm entry chỉ được một doctor nhận một lần.
- `completed` là terminal; sửa clinical record sau đó phải qua amendment/addendum có audit, không sửa/xóa âm thầm.
- `abandoned` chỉ dùng khi lần khám không hoàn tất; nếu đã ghi clinical data thì giữ nguyên data và ghi lý do/actor.
- Encounter cho appointment và walk-in có cùng lifecycle; appointment status không quyết định encounter đã tồn tại hay chưa.

## 5. API Design Proposal

Các path dưới đây là đề xuất, không phải route hiện có. Tất cả mutation yêu cầu JWT, role guard, validation, ownership/scope check, audit và idempotency cho thao tác có thể bị retry.

| Method / path | Vai trò | Mục đích / quy tắc |
|---|---|---|
| `GET /reception/patients?query=` | admin, receptionist | Tìm patient theo patient code, tên, phone/email; trả dữ liệu tối thiểu, phân trang. Không trả medical history/allergies. |
| `POST /reception/patients` | admin, receptionist | Tạo patient profile walk-in không cần account; idempotency key, duplicate suggestions, audit. Cần quyết định schema `user_id` nullable/contact. |
| `POST /reception/check-ins` | admin, receptionist | Appointment check-in: appointment ID + request key; transaction tạo check-in, queue entry và event; duplicate retry không nhân đôi. |
| `POST /reception/walk-ins` | admin, receptionist | Nhận patient đã chọn hoặc profile mới, doctor/specialty, arrival metadata; không tạo Appointment. Tạo Check-in + Queue Entry trong transaction. |
| `GET /reception/queue?date=&doctor_id=&status=` | admin, receptionist | Queue operations view, patient identity tối thiểu theo quyền. Pagination/filter; GET không mutate trạng thái. |
| `PATCH /reception/queue-entries/{id}/skip` | admin, receptionist | Skip kèm reason, state/version check và append event. |
| `PATCH /reception/queue-entries/{id}/requeue` | admin, receptionist | Requeue một entry đã skip theo policy; ghi actor/reason/event. |
| `PATCH /reception/queue-entries/{id}/withdraw` | admin, receptionist | Rút lượt với reason; phối hợp trạng thái appointment/check-in, không xóa history. |
| `GET /doctor/queue?date=` | doctor | Chỉ queue thuộc doctor hiện tại; patient/clinical fields chỉ trong phạm vi được phân công. |
| `POST /doctor/queue-entries/{id}/accept` | doctor | Doctor chỉ nhận entry thuộc mình; atomic accept + tạo Encounter; hai request cạnh tranh chỉ một request thành công. |
| `GET /doctor/encounters/{id}` | doctor được phân công | Lấy encounter/record theo doctor assignment. |
| `PATCH /doctor/encounters/{id}/complete` | doctor được phân công | Validate clinical record và transition; completion/audit cùng transaction. |
| `GET /patients/me/encounters` | patient | Giữ route Phase 2; dựa trên Encounter và chỉ công bố thông tin/record được phép. |
| `GET /queue-display` | display capability | DTO công khai tối thiểu: queue token và trạng thái/lượt đang gọi; không trả tên, phone, appointment ID, specialty nhạy cảm, triệu chứng hoặc medical data. Dùng capability token giới hạn quyền/thời gian thay vì thêm role mới. |

Legacy routes `/appointments/{id}/check-in`, `/doctor/queue/dispatch` và `/appointments/{id}/complete` cần được chuyển thành adapter tương thích hoặc deprecate sau khi consumer chuyển xong. Không duy trì hai đường ghi độc lập cho cùng một state machine.

## 6. Frontend Route và Component Design

- `/reception/desk`: tìm/chọn hoặc tạo patient, xem appointment đến hạn, check-in, đăng ký walk-in, xác nhận thành công và lỗi conflict. Không cho phép tạo account ngầm.
- `/reception/queue`: filter theo doctor/ngày/trạng thái, xem token, thời gian đến, nguồn Appointment/Walk-in; skip/requeue/withdraw với lý do và optimistic update có rollback khi API lỗi.
- `/doctor/queue`: thay phần queue hiện tại trong `/doctor/today` hoặc liên kết sang workspace; hiển thị lượt waiting/called, nút nhận bệnh nhân và encounter đang hoạt động.
- `/doctor/encounters/:id`: clinical workspace theo Encounter; loading, not-found/forbidden, validation, save/error, completion confirmation. Medical data không hiển thị trong receptionist screen.
- `/queue-display`: fullscreen display, polling có backoff hoặc cơ chế refresh đã được phê duyệt; chỉ render token/trạng thái không định danh. Không dùng response queue dành cho doctor/receptionist.
- Patient `/profile` hoặc encounter history hiện có tiếp tục dùng API thật; chỉ hiển thị encounter thuộc patient đăng nhập và phần kết quả đã publish.
- Role guard trên UI chỉ cải thiện UX; mọi route/action vẫn bắt buộc backend authorization.
- Mọi danh sách có loading, empty, stale/error state; mọi mutation có pending/error/conflict state, không báo thành công nếu response chưa xác nhận.

## 7. Permission Matrix

| Hành động | Admin | Receptionist | Doctor | Patient |
|---|---:|---:|---:|---:|
| Xem toàn bộ reception queue | Có | Có, dữ liệu tối thiểu cần thiết | Không; chỉ queue mình | Không |
| Tìm/chọn patient cho tiếp nhận | Có | Có, demographic tối thiểu | Chỉ patient đã được phân công | Chỉ hồ sơ của mình |
| Tạo patient profile walk-in | Có | Có | Không | Không qua reception API |
| Check-in appointment / walk-in | Có | Có | Không theo đề xuất; doctor chỉ accept entry | Không |
| Skip/requeue/withdraw queue entry | Có, có audit | Có, có reason/audit | Không; doctor accept/reject theo action riêng | Không |
| Xem Encounter/clinical record | Giám sát theo policy; mọi truy cập được log | Không | Chỉ encounter được phân công | Chỉ encounter của mình và nội dung được publish |
| Tạo/cập nhật/hoàn tất clinical record | Theo quyền đặc biệt được duyệt; không mặc định | Không | Doctor được phân công | Không |
| Queue display | Quản lý capability | Xem/manage theo quyền | Queue của mình | Chỉ token/status cá nhân nếu được xác định |
| Xem audit | Có | Chỉ audit vận hành phù hợp hoặc không truy cập raw audit | Chỉ audit encounter của mình nếu được phép | Không |

Không thêm role mới. Xác định rõ API trả 403 hay 404 cho foreign IDs, nhất quán với policy ownership hiện hữu; không làm lộ sự tồn tại của patient/encounter cho người không có quyền.

## 8. Transaction & Concurrency Strategy

1. **Check-in / walk-in atomicity:** transaction khóa appointment row (nếu có), kiểm tra trạng thái mới nhất, kiểm tra cancellation/no-show, ghi Check-in, cấp token, tạo Queue Entry, append event/audit và outbox operational event nếu cần. Một bước lỗi thì rollback toàn bộ.
2. **Idempotency:** header `Idempotency-Key` cho check-in, create walk-in và accept; request hash chống reuse sai payload. Retry cùng key trả cùng resource. Không dùng email delivery guarantee làm bảo đảm idempotency cho visit.
3. **Database invariants:** unique active check-in cho appointment; unique queue entry per check-in; unique token per doctor/day; unique active encounter per queue entry/doctor; foreign keys/check constraints cho actor, source và status. App logic bổ sung thông điệp lỗi rõ ràng, DB constraint là lớp chống race cuối.
4. **Sequence:** khóa/upsert row counter `(doctor_id, service_date)` trong transaction hoặc dùng sequence an toàn; không dựa trên `MAX+1`. Nếu một quầy cần sequence chung toàn clinic, cần product decision trước khi chốt khóa/index.
5. **Doctor accept:** lock thứ tự thống nhất (doctor/day → queue entry → check-in/appointment), kiểm tra doctor assignment và `waiting|called`, kiểm tra không có Encounter active khác nếu clinic policy giới hạn một encounter/doctor; tạo encounter và đổi queue state nguyên tử. Dùng lock phù hợp và unique constraint; không chỉ disable button ở UI.
6. **Concurrent reception:** hai receptionist check-in cùng appointment phải có cùng một active Check-in tối đa; unique violation được chuyển thành response conflict/existing result có chủ đích. Walk-in replay không tạo profile/queue entry thứ hai.
7. **Queue reads:** chỉ đọc, không đổi late/no-show. Tác vụ late/no-show là command/job hoặc explicit transition có cutoff, timezone clinic, actor/system identity, audit và locking.
8. **Cancel after check-in:** appointment cancel, queue withdrawal, check-in policy, history/audit và outbox update commit cùng transaction theo invariant; không hủy queue ngoài transaction rồi để appointment còn active (hoặc ngược lại).
9. **Audit:** ghi event/audit trong cùng transaction với state transition. Event history chỉ append; correction bằng event bù/void, không xóa. Notification chỉ chứa thông tin cần thiết và theo outbox sau commit.
10. **Failure/retry:** retry transaction chỉ cho lỗi serialization/deadlock được phân loại; giới hạn retry, giữ idempotency. Không retry validation/business conflict hoặc tác vụ gửi notification không idempotent.

## 9. Test Plan

Đây là kế hoạch; **chưa có kiểm thử Phase 3 nào chạy trong báo cáo audit này**.

### Unit / domain

- Mọi transition hợp lệ và bất hợp lệ cho Check-in, Queue Entry, Encounter.
- Check-in cancellation requested, cancelled, no-show, duplicate replay, void/re-admission.
- Skip/requeue, withdraw sau appointment cancel, completion/abandonment và amendment sau completion.
- Role và doctor assignment checks ở domain/service.

### PostgreSQL integration / migration

- Migration v22 → version Phase 3 trên DB test mới và bản nâng cấp mô phỏng có synthetic appointment, completed visit, medical record, audit rows.
- Backfill counts/foreign keys/legacy provenance; bảo đảm không mất appointment/record/history; re-run migration nếu thiết kế idempotent; rollback chỉ nếu migration hỗ trợ an toàn.
- Duplicate check-in, duplicate Queue Entry, token collision, double accept phải bị chặn bởi database constraints.
- Inject failure giữa các bước để xác nhận không lưu trạng thái nửa chừng.
- Kiểm tra audit event và transaction persistence sau commit.

### API authorization/business

- Admin/receptionist được phép; patient/doctor sai vai trò bị chặn.
- Doctor A không đọc/nhận Encounter hoặc queue của Doctor B.
- Patient A không đọc patient B, kể cả ID tồn tại; Patient chỉ xem encounter của mình và record published.
- Receptionist không đọc clinical record/medical history ngoài policy; response intake không có field nhạy cảm không cần thiết.
- Required fields, malformed IDs/dates, doctor inactive, appointment invalid, payload hash mismatch, stale version/state, duplicate and retry.
- `GET queue` không gây update/audit side effect.
- No-show chỉ cho appointment đủ điều kiện và không check-in; walk-in không nhận appointment no-show.

### Concurrency

- Hai request đồng thời check-in một appointment → đúng một Check-in và một Queue Entry.
- Hai receptionist gửi walk-in retry/cùng idempotency key → một patient intake/Check-in/Queue Entry.
- Hai bác sĩ hoặc hai request đồng thời accept cùng entry → tối đa một Encounter; doctor ownership được áp dụng.
- Hai doctor accept khác entry đồng thời kiểm chứng policy một encounter active/doctor.
- Nhiều entry cấp queue token đồng thời cùng doctor/ngày → token không trùng.
- Race cancel appointment và check-in/accept → một trạng thái cuối hợp lệ, event history đầy đủ.

### Browser E2E (frontend + API thật)

1. Reception tìm patient đã có, check-in appointment và thấy Queue Entry.
2. Reception tạo patient walk-in không account, nhận queue token mà không tạo Appointment.
3. Thử duplicate submit/reload/network retry; không nhân đôi record/queue.
4. Skip, requeue, withdraw và xác minh lịch sử/trạng thái.
5. Doctor thấy đúng queue mình, accept một entry, mở Encounter, lưu record và hoàn tất.
6. Appointment-linked encounter phản ánh appointment tương ứng; walk-in encounter hoạt động khi `appointment_id` không có.
7. Patient chỉ xem encounter của mình và kết quả được công bố; thử URL/API với patient khác bị chặn.
8. Queue display chỉ hiện token/status được phép, không lộ PHI; kiểm tra role/capability và response API.
9. Kiểm tra validation, loading, empty, error, forbidden/conflict và trạng thái UI sau mỗi mutation.

### Regression

- PHPUnit, `npm run lint`, `npm run build`, PHP syntax lint, `git diff --check`.
- Appointment booking, approval, cancel/reschedule, idempotency, concurrent booking, notifications/outbox, patient profile/history và authorization Phase 1/2.
- Chạy trên DB test cô lập, synthetic data; không dùng real patient data, không chạy worker cũ.

## 10. Implementation Tasks theo thứ tự ưu tiên

1. **P0 — Chốt policy nghiệp vụ:** giờ clinic/timezone, grace/no-show, queue priority, token scope, re-admission, hủy sau check-in, skip/requeue, một encounter active/doctor, patient without account, queue display exposure.
2. **P0 — Hoàn thiện domain/API contract:** định nghĩa states, idempotency/error contract, permissions, audit payload, data-minimization; đánh giá consumers hiện tại của Appointment statuses và patient records.
3. **P1 — Thiết kế/migration expand:** Check-in, Queue Entry, events, Encounter, safe sequence/idempotency; patient profile no-account strategy; MedicalRecord `encounter_id` compatibility. Thực hiện chỉ sau khi được duyệt và chỉ trên DB test.
4. **P1 — Backend services:** transaction boundaries, locks, constraints, state transitions, audit, doctor ownership, cancellation integration; thay side effect trong queue GET bằng explicit processor.
5. **P1 — Backfill/compatibility:** dry-run counts, mapping lịch sử appointment/record, provenance; adapter cho legacy endpoints và dual-read/write có thời hạn; verify migration fresh/upgrade/re-run.
6. **P2 — Reception UI/API:** search/create patient, appointment check-in, appointment-free walk-in, queue controls, conflict/retry/empty/error states.
7. **P2 — Doctor workspace/Encounter:** queue acceptance atomic, encounter workspace and lifecycle; migrate TodayAppointments integration without removing Phase 1 behavior until regression passes.
8. **P2 — Patient/queue display:** patient’s own encounter history; constrained queue display DTO and capability; privacy review before opening display endpoint.
9. **P3 — Test & acceptance:** unit/API/DB/concurrency/E2E/security/regression plan above; migration and data preservation evidence; update Feature Inventory, Roadmap and Phase 3 verification report.
10. **P3 — Deprecation:** only after consumers/tests pass, stop treating Appointment status/queue_number as source of truth; preserve legacy history and documented compatibility behavior.

## 11. Acceptance Criteria theo nhóm

| Nhóm | Điều kiện nghiệm thu |
|---|---|
| Patient intake | Receptionist/admin tạo hoặc chọn đúng Patient; trùng lặp được cảnh báo/giải quyết an toàn; walk-in không bắt buộc account hay Appointment; mọi ghi nhận được audit. |
| Check-in | Appointment check-in hợp lệ tạo một Check-in và một Queue Entry; duplicate/concurrent requests không nhân đôi; trạng thái appointment hủy/no-show/cancellation-request bị chặn; void có reason/history. |
| Queue | Queue Entry có token/state/event history bền vững; skip/requeue/withdraw đúng policy; token không trùng khi concurrent; GET không mutate. |
| Doctor workspace | Doctor chỉ thấy queue được phân công; nhận lượt atomic; một entry chỉ tạo một Encounter; doctor khác không đọc/nhận encounter. |
| Encounter | Encounter độc lập appointment, áp dụng cho walk-in; record gắn Encounter; complete/abandon có validation, audit, timestamps; record đã hoàn tất không bị sửa/xóa âm thầm. |
| Patient history | Patient chỉ xem Encounter của chính mình; chỉ xem result/record được phép công bố; kiểm thử IDOR bằng existing foreign ID. |
| Queue display | DTO không tiết lộ PII/PHI; capability/authorization được kiểm tra; E2E xác minh nội dung thực hiển thị. |
| Migration/data | Fresh + simulated upgrade từ v22 pass; row counts/relationships/history giữ nguyên; backfill không bịa dữ liệu; rollback evidence nếu hỗ trợ. |
| Regression | PHP/PHPUnit, lint/build, API + browser E2E, authorization, race tests, Phase 1/2 regression đều chạy thực tế và pass; không dùng mock API để kết luận E2E. |

## 12. Risk Register

| ID | Mức độ | Rủi ro | Điều kiện/giảm thiểu trước code |
|---|---|---|---|
| R1 | Cao | `patients.user_id NOT NULL` cản trở walk-in không có account; tạo User ngầm sẽ vượt scope account verification và có thể gắn nhầm identity. | Phê duyệt rõ profile-without-account model, contact fields, duplicate review và account-linking exclusion. |
| R2 | Cao | MedicalRecord hiện bắt buộc appointment; thay đổi thiếu backfill có thể làm mất liên kết lịch sử hoặc tạo record trùng. | Lập inventory synthetic DB, quy tắc backfill/provenance, expand migration, kiểm tra constraints/counters trước khi production proposal (ngoài task này). |
| R3 | Cao | Appointment status đang kiêm booking, arrival, examination; consumer cũ có thể hiểu sai khi Phase 3 tách state. | Liệt kê API/UI/report consumers; định nghĩa projection/deprecation và rollback/compatibility trước khi chuyển. |
| R4 | Cao | Check-in hiện không khóa/idempotent; hai receptionist có thể đọc cùng trạng thái confirmed trước khi ghi. | Row lock/CAS + unique partial index + simultaneous PostgreSQL test. |
| R5 | Cao | Doctor accept và queue state chưa là entity; chỉ dựa advisory lock hiện tại không bảo vệ các operation mới/queue item. | Unique constraints, lock ordering, double-accept tests, Doctor assignment check trong service. |
| R6 | Cao | Queue API hiện include patient data; tái sử dụng nó cho màn hình công khai có thể lộ thông tin bệnh nhân. | DTO riêng tối thiểu, không tên/phone/triệu chứng, capability giới hạn và browser/API privacy test. |
| R7 | Trung bình-cao | Quy tắc priority/no-show, skip, re-admission và một lượt nhận lại nhiều lần chưa được xác định; ảnh hưởng công bằng và báo cáo. | Product/clinic approval cho state transitions và grace/timezone trước khi code. |
| R8 | Trung bình-cao | Late state hiện bị cập nhật khi GET queue; chuyển sang processor mới có thể tạo lệch số liệu/cutoff. | Tách read/query và command; define migration behavior cho late/no-show; regression dashboard/report. |
| R9 | Trung bình | Walk-in profile có phone/email trùng (gia đình dùng chung), không thể dùng uniqueness đơn giản để ngăn mọi duplicate. | Duplicate suggestion + manual confirmation; không auto-merge theo một thuộc tính. |
| R10 | Trung bình | Audit log hiện có nhưng coverage cho intake/dispatch chưa đồng đều; append-only log chung không đủ cho replay/state investigation. | State event append cùng transaction, actor/reason/old-new state/request ID, tests cho completeness. |
| R11 | Trung bình | Appointment cancel/outbox và queue/encounter state có thể commit không đồng nhất hoặc gửi notification quá nhiều thông tin. | Cập nhật các object cùng transaction; dùng outbox sau commit; chỉ gửi payload tối thiểu, không gửi clinical details. |
| R12 | Trung bình | Phase 1/2 đã nghiệm thu; thay đổi appointment/medical record rộng có thể gây hồi quy ngoài Phase 3. | Chia migration/code thành bước nhỏ, test regression trên isolated synthetic DB trước mỗi rollout. |

## Kết luận

- **Có thể tái sử dụng:** PostgreSQL/CakePHP transaction và constraint patterns; Appointment/Patient/Doctor/Specialty hiện hữu; v17 idempotency/request-hash pattern; advisory lock pattern của doctor dispatch (sau khi mở rộng đúng invariant); `AuditLogger`; outbox cho notification không chứa clinical detail; React Query/API client, role guards và Doctor/Admin layout.
- **Bắt buộc xây mới:** Check-in record/event; persisted Queue Entry và transition history; Encounter độc lập; walk-in không tạo Appointment; queue display privacy DTO/UI; idempotent reception/doctor operations và audit coverage tương ứng. Cần mở rộng MedicalRecord để liên kết Encounter và hỗ trợ record walk-in.
- **Rủi ro cần giải quyết trước khi code:** patient walk-in không account; mapping/history của completed appointment và medical records; chính sách no-show/skip/re-admission/priority; compatibility của Appointment status và endpoint cũ; dữ liệu tối thiểu trên queue display.
- **Thứ tự đề xuất:** chốt policy → chốt data/compatibility/API contract → migration expand/backfill test → backend atomic state machines → reception UI → doctor encounter UI → patient/display → concurrency/security/E2E + regression → deprecate legacy projections.

### Trạng thái báo cáo

- **PASS (audit deliverable):** các tài liệu bắt buộc và source/schema liên quan đã được đối chiếu; báo cáo gap/design/test/acceptance/risk được lập.
- **NOT TESTED:** mọi chức năng Phase 3 ở runtime; API/browser, concurrency, migration, persistence và transaction.
- **BLOCKED:** không có blocker cho việc hoàn tất phân tích. Triển khai bị chặn cho đến khi người dùng xem xét và phê duyệt đề xuất/policy.

Không có source, migration hay database nào được thay đổi. Dừng tại bước audit/design; chờ phê duyệt trước khi triển khai.
