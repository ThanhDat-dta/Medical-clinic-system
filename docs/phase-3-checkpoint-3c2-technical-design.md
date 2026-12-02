# Phase 3 — Checkpoint 3C.2: Doctor Queue & Encounter Entry Technical Design

**Ngày cập nhật:** 2026-11-06  
**Kết luận:** **PARTIAL — đã cập nhật thiết kế theo đánh giá; còn compatibility/runtime evidence cần xác minh và chờ người dùng phê duyệt trước implementation.**  
**Phạm vi:** Read-only source/document review và cập nhật tài liệu thiết kế. Không sửa Backend, Frontend, test hay schema; không truy vấn database; không chạy test/build/lint/migration/Docker.

## 1. Executive summary — kết luận audit

Các API Queue Entry và Encounter đã tồn tại trong Backend; migration v23 có ràng buộc queue/encounter cần thiết cho walk-in, lịch sử và một Encounter `in_progress` tối đa cho mỗi Doctor. Doctor Today vẫn dựa trên Appointment, khai báo sai response của `/doctor/queue`, có thao tác check-in bị Backend cấm cho Doctor và dispatch không gửi `Idempotency-Key`. Dispatch service hiện còn có thể tự chuyển entry `waiting` sang `called`; đây là mâu thuẫn source-level với policy Front Desk sở hữu thao tác call.

Endpoint chuẩn đề xuất là **`POST /api/doctor/queue-entries/{id}/accept`**: UI chỉ định rõ entry; Backend xác minh Doctor active, assignment, trạng thái `called` và check-in active. Tìm kiếm repository cho thấy Doctor Today là consumer UI hiện có; các consumer còn lại là test/docs, còn các legacy method/service không được gọi hoặc route tới trong source đã kiểm tra. Vì vậy chuyển Frontend sang explicit accept và deprecate dispatch; giữ route tạm thời làm compatibility adapter chỉ cho entry đã `called`, dùng đúng cùng domain accept. Tuyệt đối không gọi `callQueueEntry()` trên Doctor path.

**Không có bằng chứng Browser/API/test runtime mới trong revision này.** Test được đề cập chỉ là test source đã đọc, không phải PASS. Queue GET hiện đi qua SELECT-only query path; không có assertion runtime mới. Lock-order proposal chưa được chứng minh deadlock-free cho đến khi các test concurrency synthetic trong §12 chạy thành công.

## 2. Tài liệu và source đã đọc

### Tài liệu

- Báo cáo 3C.1, [Implementation Roadmap](./implementation-roadmap.md), [Feature Inventory](./feature-inventory.md), [Business Workflow Design](./business-workflow-design.md).
- Báo cáo 3B.1 Backend Patient API; 3B.2 duplicate detection và migration v25; 3B.3 Reception list/detail; 3B.4 Reception create/edit; 3B.5 integration và Admin clinical-grant verification; 3B patient-management technical design.
- Attachment 3C policy v1.0 được cung cấp trước đó là nguồn nghiệp vụ đã chốt. Attachment ở dạng read-only và không được sửa.

### Source chính

| File | Nội dung đối chiếu |
|---|---|
| `backend/config/routes.php` | Route `/doctor/queue`, `/doctor/queue/dispatch`, `/doctor/queue-entries/{id}/accept`, `/doctor/encounters/{id}`, Front Desk operations và check-in |
| `backend/src/Controller/Api/Doctor/ClinicOperationsController.php` | Role, Doctor active lookup, Queue, accept, dispatch, Encounter view và HTTP error mapping |
| `backend/src/Service/ClinicOperationsService.php` | Queue DTO query, explicit accept, dispatch-next, idempotency, locks, event/audit và Encounter query |
| `backend/src/Controller/Api/Admin/ClinicOperationsController.php` | Check-in/walk-in/Reception operation access |
| `backend/src/Controller/Api/AppointmentsController.php` | Doctor Appointment list, legacy queue methods và `checkIn()` authorization |
| `backend/src/Controller/AppController.php` | JWT-role guard, generic error response và sensitive-access audit helper |
| `database/migrations/schema_v23_reception_operations.sql` | Check-ins, Queue Entries/events, Encounter constraints và operation idempotency |
| `database/migrations/schema_v24_phase3_supplementary_policies.sql`, `schema_v25_patient_idempotency_snapshot.sql` | Grant/idempotency schema thay đổi sau v23 |
| `database/migrations/schema.sql`, `schema_v7_admin_portal_2.sql` | Doctor profile display name và clinic settings |
| `backend/tests/TestCase/Integration/Phase3OperationsIntegrationTest.php` | Source test cho Reception operations, Doctor accept/dispatch, ownership và concurrent accept |
| `frontend/src/App.tsx`, `frontend/src/layouts/DoctorLayout.tsx` | Doctor routes/layout/navigation |
| `frontend/src/pages/doctor/TodayAppointments.tsx` | Appointment-centric UI, Queue query, check-in và dispatch mutation |
| `frontend/src/pages/doctor/UpcomingAppointments.tsx`, `frontend/src/pages/doctor/Patients.tsx` | Các luồng Appointment/Patient hiện có |
| `frontend/src/services/api.ts`, `frontend/src/types/index.ts`, `frontend/src/hooks/useAuth.tsx` | Axios idempotency behavior, TypeScript domain types và logout cleanup |
| `frontend/src/components/PublicNavbar.tsx`, `frontend/src/components/PublicFooter.tsx`, `frontend/src/layouts/AppLayout.tsx`, `frontend/src/layouts/DoctorLayout.tsx`, `frontend/src/layouts/AdminLayout.tsx`, `frontend/src/layouts/ReceptionLayout.tsx`, `frontend/src/pages/Login.tsx` | Branding hiện tại chủ yếu là literal trong Frontend; không lấy từ Doctor Queue API |

Repository có nhiều source/docs thay đổi sẵn trước checkpoint. Không file source hay migration nào bị sửa trong công việc này. Các báo cáo 3B được đọc để giữ nguyên boundary Receptionist/Admin clinical grant; các kết luận PASS cũ không được xem là test mới của Queue/Encounter.

## 3. Hiện trạng kiến trúc và phát hiện

| ID | Phát hiện source-level | Mức độ / giới hạn bằng chứng |
|---|---|---|
| F1 | `ClinicOperationsController::queue()` trả `{"queue": <array>, "date": ...}`. Mỗi row là flat DTO do `ClinicOperationsService::queue()` tạo. `TodayAppointments.tsx` lại type `data.queue` thành object có `current_exam`, nested `queue` và `average_exam_minutes`. | Mismatch đã xác nhận bằng source; chưa tái hiện Browser. Không có các field đó trong API hiện tại. |
| F2 | Doctor Today lấy Appointment list và Queue API; UI dùng `entry.appointment`, trong khi Queue API trả `source`, nullable `appointment_id` và các cột Patient dạng flat. | Walk-in không có `appointment_id` không thể đi qua UI logic này đúng cách; chưa E2E. |
| F3 | `TodayAppointments.tsx` có mutation `PATCH /appointments/{id}/check-in`. `AppointmentsController::checkIn()` chỉ cho role `admin` và `receptionist`; Doctor request sẽ bị từ chối ở Backend. | Authorization mismatch xác nhận bằng source. Không nới quyền Backend. |
| F4 | UI gọi `/doctor/queue/dispatch` không truyền header `Idempotency-Key`; active controller yêu cầu key và trả 422 khi thiếu. Axios interceptor chỉ tự thêm key cho `POST /appointments`. | Source mismatch; test source có case dispatch thiếu key 422, nhưng chưa chạy trong checkpoint này. |
| F5 | `/doctor/queue/dispatch` gọi `acceptNextQueueEntry()`, truy vấn trạng thái `called` **hoặc** `waiting`; với entry `waiting`, service gọi `callQueueEntry()` rồi mới accept. | Vi phạm policy “Doctor chỉ accept entry đã được Front Desk gọi”. Chưa tái hiện runtime; cần sửa theo thiết kế sau approval, không đổi quyền. |
| F6 | Explicit accept endpoint tồn tại và kiểm tra `doctor_id` của entry, trạng thái `called`, check-in `active`, và Encounter active của Doctor. Nó lock dữ liệu trong transaction, cập nhật Queue Entry, tạo Encounter, ghi Queue event/audit và cập nhật Appointment nếu liên kết Appointment. | Source có cơ chế phù hợp, nhưng không đồng nghĩa đã kiểm thử đầy đủ hoặc đúng trong runtime. |
| F7 | Hai đường accept có thứ tự lock khác nhau: dispatch khóa Doctor trước; explicit accept khóa Patient rồi Doctor, sau đó Queue Entry và Check-in. Các Reception transitions hiện khóa patient/appointment/check-in/queue theo thứ tự khác nhau, còn complete/abandon khóa Encounter trước. | Có thể xảy ra deadlock giữa accept paths và có rủi ro liên tác với transitions khác. Đây là phân tích source-level; chưa chứng minh hoặc tái hiện bằng runtime test. §6 quy định lock-order proposal và giới hạn lock scope. |
| F8 | DB có partial unique index một Encounter `in_progress` trên mỗi Doctor, `UNIQUE` cho `encounters.queue_entry_id` và `check_in_id`, cùng unique Queue number theo `service_date`. | Ràng buộc có trong migration v23; chưa xác minh trạng thái runtime DB của môi trường nào. |
| F9 | `currentDoctor()` chỉ trả Doctor có `employment_status='active'`, nhưng filter nằm ở controller lookup, không phải revalidation trong transaction. Encounter GET cũng đi qua lookup này. | Hiện inactive/missing Doctor xử lý qua `firstOrFail` (HTTP hiện tại cần runtime xác nhận); đề xuất contract thống nhất 403. Cần revalidate sau lock Doctor để đóng race. |
| F10 | `ClinicOperationsService::encounter()` trả Patient/Encounter context, `medical_record` gồm diagnosis/notes/treatment và `addenda`; controller dùng kết quả này ngay sau accept lẫn GET Encounter. | 3C.2 không triển khai clinical editor; response của màn Entry nên tối thiểu hóa data. Giữ nguyên quyền Doctor; không trả clinical content vào Queue DTO. Thay đổi response phải đánh giá compatibility. |
| F11 | Không có Frontend route `/doctor/encounters/:id`; API GET `/doctor/encounters/{id}` đã có và lọc theo `doctor_id`. | Navigation theo Encounter ID cần route Frontend; 404 đang được dùng cho Encounter không thuộc Doctor/không tồn tại. |
| F12 | Test source có explicit accept, called prerequisite, dispatch thiếu key/replay/key conflict, concurrent explicit accept với hai key, một active Encounter, wrong-Doctor GET 404 và Receptionist bị từ chối `/doctor/queue`. | Không tìm thấy Frontend test/spec theo glob phù hợp. Không có test nào được chạy trong revision này. Queue GET side-effect, DTO/UI Walk-in, Doctor inactive, two-entry/same-Doctor race và dispatch-vs-accept deadlock chưa có runtime evidence. |

### 3.1 Dispatch compatibility — toàn repository

| Consumer / file | Method hoặc nội dung | Endpoint/service | Hiện dùng? | Rủi ro khi đổi contract |
|---|---|---|---|---|
| `frontend/src/pages/doctor/TodayAppointments.tsx` | Doctor Today dispatch mutation | `POST /doctor/queue/dispatch` | **Có trong UI source hiện tại**; mutation thiếu key theo controller contract | Chuyển sang explicit accept đổi UI workflow; cần Queue Entry ID và stable key. |
| `backend/config/routes.php` | Doctor route declaration | `POST /doctor/queue/dispatch` → Doctor `ClinicOperationsController::dispatchNext` | Route hiện được khai báo | Xóa ngay sẽ breaking cho clients ngoài repository; giữ deprecated adapter trong compatibility window. |
| `backend/src/Controller/Api/Doctor/ClinicOperationsController.php` | `dispatchNext()` | Gọi `ClinicOperationsService::acceptNextQueueEntry()` | Controller được route hiện tại sử dụng | Đang chọn `called` hoặc `waiting`; sửa để chỉ chọn `called`, cùng transaction/transition với canonical accept. |
| `backend/src/Service/ClinicOperationsService.php` | `acceptNextQueueEntry()` | Chọn lượt theo date, hiện có thể gọi `callQueueEntry()`, sau đó `acceptQueueEntry()` | Được gọi bởi Doctor controller và method legacy bên dưới | Không giữ transition riêng; compatibility wrapper chỉ chọn called entry rồi delegate cùng accept primitive. |
| `backend/src/Controller/Api/AppointmentsController.php` | Legacy `dispatchNext()` và `doctorQueue()` | Service `acceptNextQueueEntry()` / `queue()` | Method được tìm thấy nhưng không có route khai báo trỏ tới trong `config/routes.php`; fallback routing chưa được xác minh runtime | Không coi là consumer hoạt động; không xóa trong design-only task. Nếu implementation đụng file, xác minh route inventory trước. |
| `backend/src/Service/ClinicQueueService.php` | Appointment-era `dispatchNext()` | Chọn Appointment `checked_in` và đổi sang `in_progress` | Định nghĩa còn trong source; không tìm thấy call site trong repository | Legacy implementation khác domain; không tái sử dụng cho Queue Entry/Encounter. Không tuyên bố unreachable đối với external PHP callers. |
| `backend/tests/TestCase/Integration/Phase3OperationsIntegrationTest.php` | API integration calls | `/doctor/queue/dispatch` | Có trong test source, không phải production consumer | Giữ/đổi test theo compatibility behavior; current test giả định endpoint dispatch được gọi. |
| `docs/phase-3-checkpoint-2-backend-api-report.md` | Historical API contract/idempotency findings | `/api/doctor/queue/dispatch` | Tài liệu, không phải executable consumer | Giữ lịch sử checkpoint; tài liệu implementation hiện hành cập nhật sau khi có thay đổi và verification. |
| `docs/phase-3-checkpoint-3c1-doctor-workspace-audit-and-design.md`, `docs/phase-3-reception-clinic-operations-audit.md`, `docs/business-workflow-design.md` | Audit/workflow mô tả Doctor dispatch | Dispatch / Appointment-era flow | Tài liệu | Phân biệt mô tả lịch sử với flow mới được duyệt; không sửa report cũ trong revision này. |

Các từ `dispatch` dùng cho waitlist/email jobs không phải Doctor Queue consumer. Repository search không tìm thấy API client khác gọi Doctor dispatch; không thể xác nhận clients ngoài repository. Quyết định: explicit accept là Frontend canonical; giữ endpoint dispatch deprecated trong giai đoạn tương thích, chỉ nhận entry `called` và delegate. Không consumer nào được biến `waiting` thành `called` trong Doctor path.

### Route chính xác đang map

Trong `backend/config/routes.php` dưới Cake `Api` prefix:

- `GET /doctor/queue`
- `POST /doctor/queue/dispatch`
- `POST /doctor/queue-entries/{id}/accept`
- `GET /doctor/encounters/{id}`
- `PATCH /doctor/encounters/{id}/complete`
- `PATCH /doctor/encounters/{id}/abandon`
- Front Desk: `POST /admin/operations/check-ins`, `POST /admin/operations/walk-ins`, và các route call/skip/requeue/withdraw/readmission dưới `/admin/operations`.
- `PATCH /appointments/{id}/check-in` vẫn tồn tại nhưng Backend chỉ cho Admin/Receptionist.

`AppointmentsController` còn method queue/dispatch cũ, nhưng route khai báo `/doctor/queue*` hiện map đến `Api\Doctor\ClinicOperationsController`. Không có explicit route đến legacy methods trong file routes; fallback routing chưa xác minh runtime. `ClinicQueueService::dispatchNext()` là Appointment-era service và không có call site tìm thấy.

## 4. Queue DTO thống nhất đề xuất

### Nguyên tắc

- Giữ nguyên envelope `{date, queue}`. Không đưa object `doctor` hoặc `clinic` vào response: Doctor display name hiện lấy từ `/doctor/profile`; clinic branding hiện do shared Frontend shell/literals hiển thị, không phải nguồn của Queue API.
- Bổ sung đúng một field top-level `active_encounter` tối thiểu. Lý do: `GET /doctor/encounters/{id}` cần Encounter ID, Queue GET hiện lọc theo service date và không có endpoint “active Encounter” riêng; Encounter đang `in_progress` có thể gắn với Queue Entry của ngày trước nên không thể luôn suy ra từ queue ngày hiện tại sau khi quay lại Today/refresh. Chỉ gồm `{id, queue_entry_id, status}`; không có thông tin Patient/clinical. Nếu implementation chứng minh một API hiện hữu khác đáp ứng đầy đủ luồng khôi phục này, bỏ field và cập nhật thiết kế trước khi code.
- Queue row giữ flat DTO và mọi field hiện tại ngoại trừ DOB sau khi được duyệt: các ID operational (bao gồm scalar `doctor_id`, không phải object Doctor), service date, number, room snapshot, status/version/timestamps, source, nullable Appointment ID, Patient ID/code/name và Encounter ID/status. `appointment_id` phải là `number | null`; Walk-in không phụ thuộc Appointment.
- **Transitional API DTO:** Backend tiếp tục trả `date_of_birth` như response hiện tại để bảo toàn tương thích. Frontend có thể khai báo `date_of_birth?: string` nhưng Doctor Queue screen không dùng trường này.
- **Target DTO:** chỉ bỏ `date_of_birth` sau một quyết định tương thích API riêng, kiểm kê consumer liên quan và kế hoạch deprecation được phê duyệt. Không suy ra quyền xóa field từ việc Frontend không đọc nó; giữ nguyên mọi field response hiện tại khác nếu không có bằng chứng và approval riêng.
- Không đưa số điện thoại/email, account data, emergency contacts, diagnosis, medical history, allergy, prescription, clinical notes hoặc lab results vào Queue DTO.
- Trường duy nhất được đề nghị loại khỏi Queue row hiện tại là `date_of_birth`; không bỏ/đổi tên bất kỳ field nào khác nếu chưa có review tương thích riêng. Không có use case Queue nào cần DOB ngoài `patient_code` và `full_name`.
- Trả entries trong ngày theo thứ tự `queue_number`, `id` và giữ mọi status hiện có; Frontend quyết định phân nhóm `waiting/called` với `accepted/skipped/withdrawn/no_show`, không được âm thầm coi mọi entry là bệnh nhân chờ.
- Nếu thêm `active_encounter`, chỉ trả `id`, `queue_entry_id`, `status: "in_progress"` và thông tin điều hướng tối thiểu; không trả Patient/clinical fields. Summary là Encounter hiện hoạt động của authenticated Doctor bất kể date filter.

### JSON response mẫu — transitional API response sau khi thêm active summary

```json
{
  "date": "2026-11-06",
  "active_encounter": null,
  "queue": [
    {
      "id": 381,
      "check_in_id": 290,
      "doctor_id": 7,
      "doctor_schedule_id": 52,
      "service_date": "2026-11-06",
      "queue_number": 12,
      "room_snapshot": "Phòng 2",
      "status": "called",
      "called_at": "2026-11-06T09:10:00+07:00",
      "accepted_at": null,
      "version": 2,
      "source": "appointment",
      "check_in_status": "active",
      "appointment_id": 804,
      "arrived_at": "2026-11-06T09:02:00+07:00",
      "patient_id": 190,
      "patient_code": "P000190",
      "full_name": "Synthetic Patient",
      "date_of_birth": "1980-01-01",
      "encounter_id": null,
      "encounter_status": null
    },
    {
      "id": 382,
      "check_in_id": 291,
      "doctor_id": 7,
      "doctor_schedule_id": 52,
      "service_date": "2026-11-06",
      "queue_number": 13,
      "room_snapshot": "Phòng 2",
      "status": "waiting",
      "called_at": null,
      "accepted_at": null,
      "version": 1,
      "source": "walk_in",
      "check_in_status": "active",
      "appointment_id": null,
      "arrived_at": "2026-11-06T09:05:00+07:00",
      "patient_id": 191,
      "patient_code": "P000191",
      "full_name": "Synthetic Walk-in",
      "encounter_id": null,
      "encounter_status": null
    }
  ]
}
```

Đây là transitional response đề xuất sau khi thêm summary, không phải response Backend hiện tại. `active_encounter` xuất hiện đúng một lần; field chứa summary hoặc `null`. Trước thay đổi, response hiện có `{date, queue}` và Queue row có DOB. Transitional API tiếp tục giữ DOB và mọi field khác; target contract không bỏ DOB trước khi hoàn thành quyết định riêng tại §4.1.

### TypeScript tương ứng

```ts
export type QueueEntryStatus =
  | "waiting"
  | "called"
  | "skipped"
  | "withdrawn"
  | "accepted"
  | "no_show";

export type CheckInStatus = "active" | "closed" | "voided";
export type EncounterStatus = "in_progress" | "completed" | "abandoned";

export interface DoctorQueueEntryDto {
  id: number;
  check_in_id: number;
  doctor_id: number;
  doctor_schedule_id: number | null;
  service_date: string;
  queue_number: number;
  room_snapshot: string | null;
  status: QueueEntryStatus;
  called_at: string | null;
  accepted_at: string | null;
  version: number;
  source: "appointment" | "walk_in";
  check_in_status: CheckInStatus;
  appointment_id: number | null;
  arrived_at: string | null;
  patient_id: number;
  patient_code: string;
  full_name: string;
  encounter_id: number | null;
  encounter_status: EncounterStatus | null;
}

export interface TransitionalDoctorQueueEntryDto extends DoctorQueueEntryDto {
  date_of_birth?: string;
}

export interface DoctorQueueResponse {
  date: string;
  active_encounter?: {
    id: number;
    queue_entry_id: number;
    status: "in_progress";
  } | null;
  queue: DoctorQueueEntryDto[];
}

export interface TransitionalDoctorQueueResponse extends Omit<DoctorQueueResponse, "queue"> {
  queue: TransitionalDoctorQueueEntryDto[];
}
```

To preserve the existing envelope during a staged rollout, TypeScript may make `active_encounter` optional until the additive Backend field is deployed: `active_encounter?: ActiveEncounterSummary | null`. During that transition the API row type is `TransitionalDoctorQueueEntryDto`, with optional DOB for compatibility; the target DTO omits it only after approved deprecation. `appointment_id` remains nullable so Walk-in has no fake Appointment dependency.

### 4.1 `date_of_birth`: repository consumers and compatibility

Source search found these uses; they are distinct payloads and must not be conflated:

| Consumer / producer | Current use | Impact of removing DOB from Doctor Queue only |
|---|---|---|
| `ClinicOperationsService::queue()` → Doctor `GET /doctor/queue` and dispatch response queue | SQL currently selects `p.date_of_birth`; value is serialized in each Queue row | Field is emitted on wire, but no Frontend code reads DOB from `clinicQueue`. Removal changes this endpoint's response shape for external clients. |
| `ClinicOperationsService::queueEntry()` → Admin operations Queue Entry responses | SQL also selects DOB for a separate Admin/Reception operation DTO | Do not remove it in this change; different endpoint/consumer and outside Doctor Queue DTO scope. |
| `DoctorTodayAppointments` → `/doctor/appointments` | Uses `appointment.patient.date_of_birth` to calculate/display age | Independent Appointment payload; preserve. |
| `DoctorUpcomingAppointments` → `/doctor/appointments` | Uses `appointment.patient.date_of_birth` to calculate age | Independent Appointment payload; preserve. |
| Doctor Patients list/detail | Uses DOB for age and formatted birth date; typed in `DoctorPatientSummary`/`PatientProfile` | Independent Patient endpoints; preserve. |
| Patient Profile and Book Appointment | Reads/writes profile DOB and uses it in booking form | Preserve. |
| Reception patient list/create/edit/duplicate review | Displays, validates, submits and compares DOB | Preserve. |
| Admin Patients | Displays/edits DOB | Preserve. |

Repository Frontend usage is therefore present for Appointment and Patient DTOs, but not for the Doctor Queue response itself. Keep DOB in those other DTOs and endpoints. The only proposed field change is omission from the Doctor Queue row after compatibility approval.

**Compatibility decision:** No repository Frontend consumer reads Queue-row DOB, but that does not authorize removal. Source inspection cannot inventory deployed or third-party clients. The transitional API MUST continue returning the current DOB field and all other current fields. Only a separate API compatibility approval, consumer inventory and approved deprecation plan can authorize removing this one field from the target DTO. Do not remove any other Queue field as part of that rollout.

## 5. API contract và tương thích

All paths below are under `/api`. “Hiện có” refers to route/source, not a new runtime verification.

| Endpoint | Trạng thái | Quyền | Idempotency | Transaction / side effects |
|---|---|---|---|---|
| `GET /doctor/queue?date=YYYY-MM-DD` | Hiện có; DTO privacy cleanup đề xuất | Authenticated Doctor role and active Doctor | Không | Current query is SELECT-only. Keep `{date, queue}` and add one minimal `active_encounter` summary for recovery. DOB removal waits for external compatibility decision; no other field removal. |
| `POST /doctor/queue-entries/{id}/accept` | Hiện có; canonical Frontend contract | Authenticated Doctor role, active Doctor assigned to entry | Required stable `Idempotency-Key` | One transaction; lock and revalidate Doctor active after acquiring Doctor row lock. Verify called state; no implicit call. |
| `POST /doctor/queue/dispatch` | Hiện có; deprecated compatibility adapter | Authenticated Doctor role and active Doctor | Required for new requests; legacy keys preserved | New requests select only called entries and delegate to the same accept transition. Never call/skip/requeue. Legacy hash behavior specified in §7. |
| `GET /doctor/encounters/{id}` | Hiện có; access policy tightened | Authenticated Doctor role, active Doctor and matching `doctor_id` | Không | Read-only. Current response includes MedicalRecord/addenda fields; 3C.2 does not implement clinical editing or broaden access. Inactive Doctor gets generic 403; missing or wrong-Doctor Encounter gets indistinguishable 404. |
| `PATCH /appointments/{id}/check-in` | Hiện có, not for Doctor UI | Admin/Receptionist only | Existing legacy key behavior | Check-in/Queue Entry creation belongs to Front Desk. Keep Backend authorization unchanged. |
| `POST /admin/operations/queue-entries/{id}/call` and sibling skip/requeue/withdraw routes | Hiện có | Admin/Receptionist controller role guard | Per endpoint/service policy | Front Desk owns transitions; Doctor UI must not call these endpoints. |

### Explicit accept — request and responses

Request:

```http
POST /api/doctor/queue-entries/381/accept
Authorization: Bearer <JWT>
Idempotency-Key: 8f19a10f-2e10-4f4d-a102-62f6a00d12e8
Content-Type: application/json

{}
```

`201` is returned for a newly created Encounter; current controller returns `200` for an idempotency replay. Current response is `{"encounter": ...}` from `ClinicOperationsService::encounter()` and may include `medical_record` and `addenda`. The 3C.2 Encounter-entry/acceptance screen may use only `encounter.id`, `encounter.queue_entry_id`, and `encounter.status` to navigate and show state. It must not display or process medical-record content, diagnosis, prescriptions, lab results, or addenda. Backend may continue returning its existing extra fields for compatibility; do not remove or change them in 3C.2. Any API response minimization is a separately reviewed and approved compatibility change.

Validation / errors in current source:

| Condition | Current status | Error key/message class |
|---|---:|---|
| Missing/empty/overlong key | 422 | `IDEMPOTENCY_KEY_REQUIRED` |
| Same actor/operation/key with different request hash | 409 | `IDEMPOTENCY_KEY_REUSED` |
| Authenticated Doctor has no active employment status | **403 proposed** | Generic `DOCTOR_INACTIVE`; no queue/patient/Encounter payload |
| Entry missing | 404 | `QUEUE_ENTRY_NOT_FOUND` |
| Entry assigned to a different Doctor | 403 | `DOCTOR_NOT_ASSIGNED` |
| Entry not in `called` state | 409 | `QUEUE_ENTRY_NOT_CALLED` |
| Doctor already has active Encounter | 409 | `ENCOUNTER_IN_PROGRESS` |
| Check-in not active | 409 | `CHECK_IN_NOT_ACTIVE` |
| Unhandled unique/operation conflict | 409 where mapped as `OPERATION_CONFLICT` | Concurrency conflict |

Generic error envelope is `{"error":"..."}`. Proposed contract distinguishes:

- Invalid/missing JWT: 401.
- Authenticated user has wrong role, or Doctor is `on_leave`/`inactive`/otherwise not active: 403 with generic error and no resource data.
- Encounter does not exist **or** exists but belongs to another Doctor: same 404 body/status, preventing enumeration.
- Assigned active Doctor cannot accept because state/active-Encounter conflict: 409.
- Invalid input/key format: 422.

`currentDoctor()` currently queries by `user_id` **and** `employment_status='active'`, then calls `firstOrFail()`. Queue, Accept and Encounter GET all invoke this active-only helper before the service. Source alone does not establish the resulting HTTP status/body for an inactive Doctor; it may follow the framework's not-found/error mapping, so the existing behavior is not described as 403.

Proposed authorization implementation for these three endpoints:

1. Keep JWT validity and `doctor` role checks in the existing authentication/role layer. Do not grant a Doctor role to Receptionist/Admin or accept an inactive Doctor.
2. Resolve the Doctor row by authenticated `user_id` without using the active-only `currentDoctor()` as the final authorization decision. If no Doctor row exists or the row is inactive, return the same generic 403 with no resource data.
3. Queue GET and Encounter GET authorize only an active Doctor before selecting/serializing Queue or Encounter data. The Encounter query remains scoped to that Doctor; missing and wrong-owner Encounter both return the same 404.
4. Accept passes the authenticated Doctor ID to the transaction. Inside it, lock the Doctor row `FOR UPDATE`, re-read `employment_status`, and reject inactive status before returning even an idempotent replay. Thus an earlier controller lookup is only identity resolution, not the authoritative active check.
5. To provide the proposed stable 403, these actions must not first fail through the existing active-filtered `currentDoctor()`; the implementation should use a separate identity resolver or equivalent action-specific lookup. Do not change unrelated Doctor actions in this checkpoint.

No error response may include Queue, Patient, Encounter ID, or clinical fields for an inactive Doctor. An active Encounter stays assigned to the original Doctor and retains history; no transfer is introduced. This is a proposed status contract, not current runtime behavior.

### Queue GET response

Current `200` response:

```json
{
  "date": "2026-11-06",
  "queue": [
    {
      "id": 381,
      "check_in_id": 290,
      "doctor_id": 7,
      "doctor_schedule_id": 52,
      "service_date": "2026-11-06",
      "queue_number": 12,
      "room_snapshot": "Phòng 2",
      "status": "called",
      "called_at": "...",
      "accepted_at": null,
      "version": 2,
      "source": "appointment",
      "check_in_status": "active",
      "appointment_id": 804,
      "arrived_at": "...",
      "patient_id": 190,
      "patient_code": "P000190",
      "full_name": "Synthetic Patient",
      "date_of_birth": "1980-01-01",
      "encounter_id": null,
      "encounter_status": null
    }
  ]
}
```

Current query behavior: invalid date yields 422; default date uses `Asia/Ho_Chi_Minh`; no matching rows returns an empty array. Current row includes `date_of_birth`. The target Queue DTO proposes removing only that field after the external compatibility decision in §4.1; Queue GET has no idempotency key and must stay read-only/retry-safe. The current controller does not include `active_encounter`; adding the minimal summary is additive but requires API serialization and runtime consumer verification.

## 6. Accept flow chuẩn đề xuất

1. Authenticate JWT and authorize role `doctor`; do not rely on `ProtectedRoute`.
2. Resolve Doctor identity by authenticated `user_id` without treating an unlocked active-status read as final authorization.
3. Begin one transaction. Discover target references (Patient, Check-in, optional Appointment, and Queue Entry) with non-locking reads only; use them to order locks, not to authorize.
4. Insert/reserve and lock idempotency row scoped to `(actor_user_id, operation='accept_encounter', key)`; compare the canonical request hash.
5. Lock the Doctor row `FOR UPDATE`, re-read `employment_status`, and reject inactive status before replay or transition. Then lock Patient → optional Appointment → Check-in → Queue Entry in that order. Revalidate links/states under lock; require correct assignment, `called`, active Check-in and no active Encounter.
6. Conditionally transition `called -> accepted`; require one Queue row updated. Update the already-locked Appointment only if still `checked_in`; insert Encounter, append one accepted Queue Event and audit metadata. Walk-in creates neither Appointment nor User.
7. Update idempotency resource and commit all changes together. Any failure rolls back Queue Entry, Appointment, Encounter, event, audit and a newly reserved idempotency row. Navigate only after success/replay.
8. Retry uses identical method/path/target/body/key. Exact replay returns the same Encounter without another transition/event/audit.

### Unified accept lock order (proposal; not runtime-proven)

For both explicit accept and any retained dispatch adapter, use this order:

1. `clinic_operation_idempotency` row for actor + `accept_encounter` + key (insert `ON CONFLICT DO NOTHING`, then `SELECT ... FOR UPDATE` and hash-check).
2. `doctors` row `FOR UPDATE`; re-read `employment_status` after obtaining the lock. Doctor status updates serialize on the same row.
3. `patients` row `FOR UPDATE`.
4. Linked `appointments` row `FOR UPDATE`, only for appointment source.
5. `check_ins` row `FOR UPDATE`.
6. `queue_entries` row `FOR UPDATE`; revalidate its patient/check-in/doctor references and `status='called'`.
7. Check for an active Encounter and create the new `encounters` row last. Do not lock an existing active Encounter row in this accept path; serialize competing accepts on Doctor and rely on the unique index for the final invariant.

Reference discovery before locks is read-only and never authorizes or determines the final transition. Every reference and state must be revalidated under the locked rows. If Patient/Appointment/Check-in/Queue Entry relation changed, or changed independently despite constraints, fail/rollback as conflict.

This order aligns the overlapping lock sequence used by Reception check-in/readmission/no-show: they start with idempotency and then Patient → optional Appointment → Check-in → Queue Entry. Call/skip/requeue/withdraw generally lock Queue Entry only and do not request earlier locks afterward. Encounter completion/abandon currently lock Encounter → Check-in → Appointment; accept must not lock an existing Encounter, and it cannot accept an already accepted Queue Entry. This reduces known lock cycles but does **not** prove the whole application deadlock-free. Cross-operation runtime concurrency tests remain mandatory.

### Concurrency and rollback rules

- **Same key, same payload:** The idempotency row lock serializes requests. The second sees the committed `resource_id` and returns the same Encounter (HTTP 200).
- **Same key, different entry/body:** Request hash mismatch returns 409; no state mutation.
- **Different keys, same entry:** Both may reserve distinct idempotency rows, but Doctor lock serializes for the same Doctor and Queue Entry lock revalidates state. One creates the Encounter; the other gets 409. Unique `encounters.queue_entry_id` remains final protection.
- **Two entries, same Doctor:** Doctor row lock serializes; after the first commit the next request sees active Encounter and returns 409. `uq_encounters_doctor_in_progress` is the DB final guard.
- **Different Doctors, same entry:** Queue Entry lock serializes; verify assignment after lock. Unassigned Doctor receives 403 without Patient/Encounter detail.
- **Any failed transition:** transaction rollback removes a newly inserted idempotency reservation and all partial state. Do not persist a success-shaped row with `resource_id=NULL`; if a historical incomplete row exists, return 409 without silently repairing/remapping it.
- **Final DB safeguards:** unique `(actor_user_id, operation, idempotency_key)`, unique Encounter per Queue Entry/Check-in and partial unique active Encounter per Doctor. Translate only expected uniqueness conflicts to 409; do not suppress unrelated DB errors.

### One implementation path

- One shared internal accept transition is canonical; endpoint and adapter must not contain separate state-changing implementations.
- Frontend calls only explicit accept. Dispatch is retained only as a compatibility adapter; it must never call `callQueueEntry()` or accept a `waiting` entry.
- **Existing idempotency key:** lock the existing `(actor, accept_encounter, key)` row first. Then lock Doctor and revalidate active status. Reconstruct/compare the saved dispatch hash and replay only its saved Encounter; do not select a new Queue Entry.
- **New idempotency key:** because the historical dispatch hash includes the selected Queue Entry ID, take a non-locking candidate snapshot (no Queue/Patient/Appointment row lock) for the authenticated Doctor where `status='called'`, ordered by `called_at ASC NULLS LAST`, `queue_number ASC`, then `id ASC`. Build the legacy payload/hash from that candidate, insert/lock the idempotency row, then lock Doctor and revalidate active status. If a concurrent request wins insertion with a different stored hash, return 409 without side effects.
- With no existing key and a candidate, use only that fixed candidate for this request. Discover its Patient/Check-in/optional Appointment references without locking; acquire locks in canonical order (idempotency row → Doctor → Patient → optional Appointment → Check-in → Queue Entry). After locking, revalidate that the same entry is assigned to this Doctor, still `called`, still has the expected references, active Check-in and all other accept preconditions. Never lock Queue Entry ahead of Patient/Appointment/Check-in and never select a replacement candidate during the request.
- The candidate snapshot is not authorization or a state transition. If Front Desk changes it before the Queue Entry lock is acquired, return 409 `OPERATION_CONFLICT` (or the specific mapped state conflict) and roll back; do not silently advance to another called Patient. If no called candidate exists, return 409 `NO_CALLED_QUEUE_ENTRY` (or a separately documented equivalent such as existing `NO_PATIENT_READY`), with no Encounter or event/audit mutation.
- Only after successful revalidation does the adapter invoke the same internal accept primitive used by explicit `POST /doctor/queue-entries/{id}/accept`, on the same connection/transaction. The primitive performs the single transition and writes its idempotency resource; no second acceptance implementation or nested independent transaction is allowed.
- Legacy successful dispatch rows use `operation='accept_encounter'` and their stored request hash was built from the selected Queue Entry, Doctor ID and `dispatch_date`. When the deprecated route receives that same key/date, resolve the saved Encounter from `resource_id`, reconstruct the original target payload and run the exact hash comparison; return the original Encounter even though its Queue Entry is already `accepted`.
- A legacy row with `resource_id=NULL` returns 409. Same old key with changed date/target, or using that key on explicit accept whose payload differs, returns 409. Never change its operation name, hash, resource or map it to a new key.
- No current non-frontend production consumer was found, but external clients cannot be inventoried here. Keep the route only during a documented deprecation window; removal requires separate approval and consumer confirmation.

## 7. Idempotency, concurrency và retry

### Backend hiện tại

- Migration v23 creates unique `(actor_user_id, operation, idempotency_key)` and operation `accept_encounter`.
- `runIdempotent()` rejects empty or >128-character keys; computes `sha256(json_encode(canonicalize(payload), JSON_THROW_ON_ERROR))`; `canonicalize()` recursively sorts associative-array keys and preserves list order.
- It inserts `(actor_user_id, operation, key, request_hash)` with `ON CONFLICT DO NOTHING`, then locks the matching row `FOR UPDATE`. `hash_equals(stored_hash, computed_hash)` must pass; a mismatch raises `IDEMPOTENCY_KEY_REUSED`.
- If `resource_id` exists, it returns that resource as replay. Otherwise it calls the transition callback and writes `resource_type/resource_id` before transaction commit. Expected unique violations map to `OPERATION_CONFLICT`; other DB exceptions propagate.
- The idempotency row and callback changes run in a transaction; a thrown transition error rolls back the transaction.
- Current `acceptQueueEntry()` performs a non-locking Patient reference read, then locks Patient → Doctor, calls `runIdempotent()` (which locks idempotency), and inside its callback locks Queue Entry → Check-in. This differs from the proposed order.
- Current `acceptNextQueueEntry()` opens a transaction, locks Doctor → looks up the idempotency row `FOR UPDATE` (selecting only `resource_id`) → on a new request locks a called-or-waiting Queue Entry; if waiting, it calls `callQueueEntry()` and then delegates to `acceptQueueEntry()`. A prior resource is resolved to its Encounter/Queue Entry and passed to `acceptQueueEntry()` for hash checking. This path has a different lock order and an impermissible Doctor-side `callQueueEntry()` side effect.
- Other Front Desk idempotent transitions use idempotency → Patient → optional Appointment → Check-in → Queue Entry; `transitionWithoutIdempotency()` locks the Queue Entry and makes its conditional status transition within a transaction. These source facts motivate, but do not prove, the proposed common lock order.
- `uq_encounters_doctor_in_progress` prevents two active Encounters for one Doctor even if application locking fails. `UNIQUE encounters.queue_entry_id` prevents two Encounters for one entry.
- The test source exercises two different keys concurrently accepting the same called entry and expects one 201 and one 409. It does not establish deadlock-free coexistence with dispatch-next, two different entries for one Doctor, or concurrent Doctor-status changes.

### Frontend key lifecycle đề xuất

- Generate a UUID once when the Doctor starts accepting one specific Queue Entry. Do not create a key inside a retry callback.
- Persist a namespaced sessionStorage record containing only `{doctorId, queueEntryId, key, payloadFingerprint}` (plus optional creation timestamp for diagnostics). Fingerprint the method, canonical endpoint/entry ID, Doctor ID and empty/normalized request body. Do not store Patient name, code, clinical data or JWT in this record.
- Create one UUID when a Doctor deliberately starts accepting one Queue Entry; do not generate it inside the mutation/retry callback. Keep it in memory and sessionStorage while outcome is unknown. Disable duplicate clicks while request is pending.
- A timeout, network failure or 5xx retains the same key and retries the same endpoint, entry ID and payload. Do not mint another key while the prior outcome is uncertain.
- On definitive 200/201 (including replay), delete that operation record. For definitive 4xx, refetch Queue and active Encounter first; then clear the record only after the outcome is resolved and show the next action. Do not automatically retry with a new key after 409 `IDEMPOTENCY_KEY_REUSED`.
- On logout, remove only sessionStorage keys with the Doctor-accept namespace prefix; do not clear unrelated session data. On reload, if the record is missing, refetch Queue and active Encounter before enabling accept. If entry is already accepted, navigate to the returned Encounter instead of creating another accept intent.
- A different Queue Entry or a new, deliberate accept intent gets a new key. Never reuse a key after changing the target.
- On a 409 `ENCOUNTER_IN_PROGRESS`, refresh `active_encounter` and navigate to it. Do not retry under a newly minted key.
- On `IDEMPOTENCY_KEY_REUSED`, stop and surface the conflict; do not silently mint a key and resubmit.
- Current DB has no expiry/cleanup rule for operation idempotency rows. Do not add a TTL, cleanup or deletion in 3C.2. Retention remains an operational decision.

### Legacy dispatch idempotency

- **Hash inputs proven by source:** dispatch calls `acceptQueueEntry(entryId, doctorId, actorId, key, ip, date)`. That method constructs exactly `['queue_entry_id' => entryId, 'doctor_id' => doctorId, 'dispatch_date' => date]` when a dispatch date is supplied. The persisted digest is `sha256(json_encode(canonicalize(that array), JSON_THROW_ON_ERROR))`. Explicit accept omits `dispatch_date`, so its hash differs for the same key/entry/Doctor.
- **Can the legacy digest be reconstructed?** Yes, conditionally, from the inspected source semantics: read the saved Encounter’s Queue Entry ID and Doctor ID plus the request’s effective dispatch date, construct the exact three-field array, and run the same canonicalization/JSON/hash code. Verify it with `hash_equals()` against the stored `request_hash`. A new adapter should read `request_hash` and `resource_id` together, resolve the recorded Encounter/Queue Entry, and finish replay validation before candidate selection.
- This source proof assumes the row was written by the inspected hash implementation and the Encounter/Queue Entry references still exist and match. No historical DB row was queried, so actual stored rows and deployment-version provenance are **not verified**. If the stored hash does not match the reconstructed digest, return 409 and leave the row untouched; never use a fallback hash or report success.
- **Exact replay:** Same actor, operation, key and same effective date/selected Queue Entry reconstructs the exact hash; return the original Encounter even if its Queue Entry is already `accepted`. Do not create another event/audit or mutate the row.
- **Changed date:** The effective date participates as `dispatch_date`; another date yields a different digest and 409. If omitted, the current controller substitutes “today”; if that effective date no longer matches the saved operation, it is not an exact replay and must conflict. Do not infer/change the old hash.
- **Changed payload:** Current controller reads only the `date` property; other body keys are not passed into the hash and are ignored by current source. Thus a changed date is detectable, but changing an ignored extra key is not a distinct legacy payload. Exact replay is defined by the historical hash inputs, not raw JSON equality. Preserve this behavior on the compatibility route; changing it or rejecting formerly ignored keys requires a separate compatibility decision. Do not claim arbitrary body-key changes are detected.
- **Same key on explicit accept:** Its two-field payload cannot match the legacy dispatch three-field payload; return `IDEMPOTENCY_KEY_REUSED`/409. Never reinterpret or remap the old key.
- **Historical `resource_id = NULL`:** Current dispatch lookup explicitly rejects it as `IDEMPOTENCY_KEY_REUSED`; retain that behavior. Do not complete, delete, rewrite, reassign or remap the historical row.
- **Safe fallback:** If the historical Encounter, Queue Entry, Doctor, effective dispatch date, hash version or stored digest cannot be validated exactly, return a generic 409 without resource details and make no DB mutation. Retain the deprecated route until external client compatibility is resolved; do not make a best-effort replay.
- For new adapter requests, retain the legacy operation/hash shape during the deprecation window, select only a `called` entry, and delegate to the single canonical accept transition. Never call `callQueueEntry()` from the Doctor path.

### Expected concurrent outcomes

| Race | Expected |
|---|---|
| Same Doctor, same entry, same key/payload | One transition; other request replays same Encounter (200) |
| Same Doctor, same entry, different keys | One new Encounter (201); loser gets conflict (409), no duplicate Encounter/event |
| Same key, different entry or payload | 409; no state change for second payload |
| Two entries accepted concurrently by same Doctor | At most one active Encounter; second gets 409 |
| Two Doctors request same entry | Only assigned Doctor can accept; other receives 403 without Patient/Encounter details |
| Explicit accept races compatibility adapter | Same lock order and shared transition; one resulting Encounter; no deadlock/duplicate |

The final row is not guaranteed by current source because lock order differs; it is an acceptance test and design fix.

### Concurrency test design (synthetic isolated database only)

All six tests use a fresh isolated database and synchronized request barriers. The following is the **expected contract**, not an assertion that current code already behaves this way. Accept uses one transaction with the proposed order: idempotency → Doctor → Patient → optional Appointment → Check-in → Queue Entry → Encounter insert. Audit and Queue Event writes are in that same transaction.

1. **Two different Queue Entries, same Doctor**
   - **Locks/transaction:** Each request has a distinct idempotency row; both lock the same Doctor row before Patient/Appointment/Check-in/Queue Entry. Each whole transition is one transaction.
   - **Response:** First lock winner returns 201. The other returns 409 `ENCOUNTER_IN_PROGRESS`.
   - **DB/events:** Exactly one new in-progress Encounter and one `called -> accepted` Queue Event plus one accept audit. Losing Queue Entry stays called; it gets no accept event/audit.
   - **Rollback:** Losing request rolls back its newly reserved idempotency row and all attempted writes. A successful request is not rolled back.
2. **Dispatch adapter concurrent with explicit accept, same Queue Entry**
   - **Locks/transaction:** Both paths use one shared transition and the same order. Distinct keys serialize at Doctor/Queue Entry. If deliberately given the same key, idempotency row serializes first; the legacy three-field dispatch hash differs from explicit accept's two-field hash.
   - **Response:** Distinct keys: one 201, one 409 due to current Queue Entry state. Same key: exactly one matching operation may return 201; the other gets 409 `IDEMPOTENCY_KEY_REUSED`. An exact retry of the winning operation gets 200 and same Encounter.
   - **DB/events:** At most one Encounter, one accepted event and one accept audit. No dispatch-side `called` event.
   - **Rollback:** Losing operation's new reservation and partial changes roll back. A prior historical row is never modified.
3. **Doctor changes to inactive while Accept runs**
   - **Locks/transaction:** Doctor status update and accept contend on the Doctor row. Accept locks idempotency then Doctor and revalidates employment status while holding that lock; all changes remain in the accept transaction.
   - **Response:** If deactivation commits first, Accept returns 403. If Accept locks/revalidates active first, Accept may return 201; the deactivation waits and then commits afterward. This is serialized by lock acquisition, not an arbitrary time-of-check.
   - **DB/events:** Deactivation-first: no new Encounter, accepted transition, Queue Event or accept audit. Accept-first: one Encounter/event/audit commits, then Doctor may become inactive; the Encounter remains assigned and historical. No automatic transfer.
   - **Rollback:** On 403, rollback the newly reserved idempotency row and all attempted writes. On 201, later deactivation does not undo the committed accept.
4. **Front Desk changes the Queue Entry while Doctor Accept runs**
   - **Locks/transaction:** Front Desk transition and Accept contend on the same Queue Entry row. Accept's transaction locks Doctor and references in canonical order, then locks/revalidates Queue Entry. Front Desk transaction must not acquire an earlier lock after holding Queue Entry.
   - **Response:** If Front Desk skip/requeue/withdraw commits first and the entry is no longer `called`, Accept returns 409. If Accept commits first, Front Desk's now-invalid transition returns 409.
   - **DB/events:** Front Desk first: only its valid transition event/audit; no Encounter/accept event/audit. Accept first: one Encounter and accepted event/audit; Front Desk adds no event/audit. No mixed terminal state.
   - **Rollback:** Losing transaction rolls back its reservation/mutations; winner's committed transition remains intact.
5. **Two requests, same idempotency key and same payload**
   - **Locks/transaction:** Both attempt the same unique idempotency key and then lock the same row; winner's transition and idempotency resource commit together.
   - **Response:** One new request returns 201; the waiter returns 200 with the identical Encounter ID.
   - **DB/events:** One idempotency row/resource, one Encounter, one Queue Event and one accept audit.
   - **Rollback:** If the first transaction fails before commit, its idempotency reservation and state changes roll back; the second may then become the sole successful creator. No failed attempt leaves a success-shaped row.
6. **Two requests, same idempotency key but different payload**
   - **Locks/transaction:** Both serialize on `(actor, operation, key)` before touching the Doctor/Patient/Queue transition; canonical request hash is compared under the row lock.
   - **Response:** The payload matching the hash stored by the transaction winner may proceed; the other returns 409 `IDEMPOTENCY_KEY_REUSED`. Test with a changed entry ID and with the explicit-accept versus dispatch payload distinction.
   - **DB/events:** At most the winning operation's one Encounter/event/audit. Rejected payload causes no Queue/Appointment/Encounter mutation. If the winning attempt itself rolls back completely, the other may claim the now-absent key and then be the only success.
   - **Rollback:** Hash mismatch has no writes to roll back beyond transaction scope; never update an existing historical row's hash/resource.

No deadlock claim follows from this design. Acceptance requires repeated runtime runs with lock-wait/deadlock timeout and deadlock diagnostics on the approved isolated synthetic DB engine/isolation level.

## 8. Appointment, Walk-in và Encounter navigation

- Queue Entry is the Doctor’s work source. Do not derive the Doctor queue from `/doctor/appointments`.
- `source='appointment'` requires non-null `appointment_id`; `source='walk_in'` requires null Appointment ID by v23 check constraint. UI shows a source badge but performs accept by Queue Entry ID only.
- Queue number is shared clinic-wide and unique by service date, not allocated per Doctor. Queue GET must not alter Appointment, Check-in, Queue Entry, event, or Encounter.
- Room comes from `room_snapshot`. `DoctorLayout` already obtains Doctor display name from `/doctor/profile`; Queue API does not need another Doctor envelope.
- Queue number remains one clinic-wide sequence, resets daily at 001; it is not per Doctor. Do not change numbering or any Reception call/check-in capability.
- Accepting an Appointment-origin entry may move its Appointment from `checked_in` to `in_progress`; accepting Walk-in creates Encounter without manufacturing Appointment.
- Abandon preserves old Encounter/draft; readmission is a new Check-in/Queue Entry and later creates a new Encounter. Never copy old draft automatically.

### Clinic branding — outside 3C.2 API

The Frontend currently renders `"Phòng Khám Master"` as literals in `DoctorLayout`, `AdminLayout`, `ReceptionLayout`, `AppLayout`, `PublicNavbar`, `PublicFooter`, `Login` and booking UI. Admin Settings reads/writes `clinic_name`, but no shared Frontend branding configuration was found that feeds these layouts. Therefore do not add `clinic.name` to `/doctor/queue` and do not add API/schema solely for branding. Centralizing branding is a separate concern outside 3C.2; the Queue UI may continue using existing shared shell branding.

### Frontend route proposal

Add `/doctor/encounters/:id` within the existing Doctor-only `ProtectedRoute`:

- Entry/accept navigates to the returned Encounter ID; on refresh, GET the existing API `/doctor/encounters/{id}`.
- Verify API ownership on every load. Route guard is not authorization.
- 401: existing auth behavior redirects to login; 403: access denied; 404: show a neutral “Encounter not found or not assigned” state without Patient details; network/5xx: show retry while preserving the URL.
- `in_progress`: show Encounter-entry summary and provide navigation to the queue. No clinical editing, prescription, lab, completion, publication or addendum work in 3C.2.
- The screen consumes only `encounter.id`, `queue_entry_id`, and `status`. Do not render or process medical record, diagnosis, prescription, lab-result, or addendum fields even if the existing Backend response includes them. Keep those Backend response fields unchanged for compatibility in 3C.2.
- `completed`/`abandoned`: show read-only status or neutral unavailable state; never reopen or transfer draft.
- If Doctor is `on_leave`/`inactive`, API must return 403 for Queue, Accept and direct Encounter GET. Frontend cache/role guard cannot override this. Do not transfer an existing Encounter to another Doctor.
- An in-progress Encounter remains assigned and historical data stays intact. If it requires handling after Doctor deactivation, that is a separate operational workflow for an explicitly authorized Admin/Doctor; do not extend the Admin clinical grant or implement such transfer in 3C.2.
- On 409 active Encounter, navigate to the active Encounter ID returned from the queue refresh; if the GET response does not yet include it, refetch queue once and present an explicit retry path.

## 9. Authorization và privacy matrix

| Caller | Queue GET | Accept | Encounter GET | Notes |
|---|---:|---:|---:|---|
| Anonymous / invalid JWT | 401 | 401 | 401 | No resource data |
| Patient | 403 | 403 | 403 | No Doctor operations data |
| Receptionist | 403 | 403 | 403 | Front Desk uses its operation routes; no clinical data |
| Assigned, active Doctor | 200 | 201 new / 200 exact replay | 200 for own Encounter | Operational queue and existing own-assignment Encounter contract |
| Wrong active Doctor | Only own assigned queue | 403 | 404 | Accept error has no Patient detail; wrong-owner GET is indistinguishable from missing |
| Authenticated Doctor now inactive/on leave | 403 | 403 | 403 | Generic error only; no Queue/Encounter/Patient fields |
| Admin without clinical grant | 403 | 403 | 403 | Clinical grant does not grant Doctor role |
| Admin with clinical grant only | 403 | 403 | 403 | Grant boundary unchanged; no operational or Doctor Encounter grant |

For Encounter GET, distinguish **authorization response** without disclosing object existence: missing Encounter and Encounter owned by another Doctor both return the same 404. Doctor inactive is 403 because authenticated identity is known but active Doctor authorization is not. Any active Encounter remains with its original Doctor; no automatic transfer. Existing audit requirements remain; Queue GET should not write transition events/audits, while successful accept audit must contain actor/object/action/time and minimal metadata only.

Queue DTO contains only operational identifiers and minimum patient identity (`patient_id`, `patient_code`, `full_name`) needed to identify the called person. Its target version omits `date_of_birth` after the compatibility decision described in §4.1; until then the existing response is retained. It excludes phone/email, account, emergency, clinical history, allergy, notes, diagnosis, prescription and lab data.

### Compatibility impact matrix (source review only)

| Surface | Proposed impact | Compatibility class | Runtime/approval caveat |
|---|---|---|---|
| Doctor Today | Replace appointment-shaped queue expectation with Queue Entry DTO; remove Doctor check-in and dispatch controls; explicit accept by entry ID | Frontend behavior change | Browser flow and lost-response retry need synthetic E2E |
| Doctor Overview | No dispatch/Queue Entry consumer found | No change | Recheck route/query behavior in runtime regression |
| Doctor Upcoming | Remains Appointment-centric; Queue operations are not added there | No change | Walk-ins shown in Today Queue only; verify UI navigation |
| Doctor Patients | No dispatch consumer; no expansion to patient-wide queue/history | No change | Keep existing Doctor patient scope/regression |
| Reception portal | Continues Front Desk check-in/call/skip/requeue/withdraw/readmission | No change | No permissions/routes changed; run regression |
| Admin portal | Continues Admin operations and existing clinical-grant boundary | No change | Grant does not grant Doctor role; run focused regression |
| `GET /doctor/queue` envelope | Keep `date` and `queue`; add one minimal `active_encounter` summary | Additive | No `doctor`/`clinic` objects; API consumer/runtime check still required |
| Queue row DTO | Propose removing only `date_of_birth`; retain every other current field | **Potentially breaking field removal; deferred** | No internal Queue UI consumer found; external clients unknown. Keep current field until compatibility approval/window. |
| `POST /doctor/queue-entries/{id}/accept` | Keep URL/method; lock and revalidate Doctor active within transaction | Existing endpoint; behavior hardening | Current active-only `currentDoctor()` prefilter is not sufficient for race safety; focused API/concurrency test required |
| `POST /doctor/queue/dispatch` | Deprecate; called-only adapter, one shared accept implementation; old success replay retained | **Behavior change** for old calls that accepted waiting entries; route remains for compatibility | No external clients inventoried; do not remove until deprecation window/consumer check approved |
| Encounter GET | Keep URL/method and owner scope; inactive Doctor gets generic 403; missing/wrong-owner same 404 | Auth behavior change; current helper filters active Doctor before service | Does not transfer active Encounter; audit and error payload tests required |
| Existing `accept_encounter` idempotency rows | Keep operation/key/hash/resource unchanged; adapter replays exact old dispatch request; explicit accept with mismatched legacy payload gets 409 | No migration; no key remapping | Requires synthetic fixture/replay test before code is accepted |

This is a source-based compatibility assessment, not proof of API compatibility. No API client outside this repository was inspected.

## 10. Database và migration impact

### Existing migration support

- **v23**: `check_ins` distinguishes `appointment`/`walk_in`; `queue_entries` references Check-in and Doctor; `queue_entry_events` stores append-only transitions; `encounters` references Queue Entry/Check-in/Doctor/Patient. Constraints include unique Queue Entry per Check-in, unique Encounter per Queue Entry and Check-in, valid Queue status, global `UNIQUE(service_date, queue_number)`, and partial unique one `in_progress` Encounter per Doctor.
- **v24**: Admin clinical grant and late-arrival confirmation; it expands operation-idempotency operation names but adds no Queue/Encounter relationship.
- **v25**: nullable `result_snapshot` for patient-create replay; unrelated to Doctor accept.
- Queue daily sequence uses `queue_daily_sequences(service_date,last_number)`; allocation and unique daily number in v23 support a clinic-wide daily sequence at schema level.

**Migration proposal: none.** Current schema has the required relationships and unique guards for 3C.2. DTO, response additions and Frontend route do not need schema changes. If implementation proves a missing persisted invariant, stop and request approval with compatibility/upgrade/rollback analysis before creating any migration. No migration or database was run/read in this checkpoint.

## 11. File changes dự kiến khi triển khai sau approval

### Backend

| File | Hiện trạng đã đọc | Thay đổi dự kiến | Trạng thái |
|---|---|---|---|
| `backend/src/Controller/Api/Doctor/ClinicOperationsController.php` | Queue, explicit accept, dispatch và Encounter view đang được route sử dụng | DTO/privacy shape; status/error mapping inactive Doctor; route dispatch deprecated called-only adapter | Chắc chắn cần |
| `backend/src/Service/ClinicOperationsService.php` | Queue SELECT includes DOB; two accept entry paths; lock order khác nhau | Keep all Queue fields (including DOB) in transitional API; remove only DOB after separate approval/deprecation; Admin `queueEntry()` unchanged; one lock order; transactional Doctor-active revalidation; dispatch deterministic called-only selection and exact legacy replay; shared accept primitive | Chắc chắn cần |
| `backend/config/routes.php` | Explicit accept/dispatch/Encounter routes đã có | Giữ URL/method; không migration/route removal trong 3C.2 | Dự kiến không cần sửa |
| `backend/src/Controller/Api/AppointmentsController.php` | Legacy `doctorQueue()`/`dispatchNext()` không có explicit route mapping; `checkIn()` role-gated | Không đổi trong 3C.2 trừ khi route inventory lúc implementation chứng minh consumer thực tế | Có thể không cần; xác nhận trước mọi sửa đổi |
| `backend/src/Service/ClinicQueueService.php` | Appointment-era dispatch method, không tìm thấy call site | Không tái sử dụng; không sửa nếu không có consumer | Không dự kiến sửa |

### Frontend

| File | Hiện trạng đã đọc | Thay đổi dự kiến | Trạng thái |
|---|---|---|---|
| `frontend/src/pages/doctor/TodayAppointments.tsx` | Appointment-based queue; response type sai; check-in mutation bị cấm; dispatch thiếu key | Dùng `DoctorQueueResponse`, render Appointment/Walk-in, trạng thái/loading/empty/error/retry; bỏ Doctor check-in; explicit accept với stable key | Chắc chắn cần |
| `frontend/src/types/index.ts` | Có Appointment/Patient types, chưa có Doctor Queue DTO | Thêm Queue/active Encounter DTO/status types; transitional Queue type may have optional `date_of_birth` | Chắc chắn cần |
| `frontend/src/App.tsx` | Không có `/doctor/encounters/:id` route | Thêm route dưới Doctor guard | Chắc chắn cần |
| `frontend/src/pages/doctor/EncounterEntry.tsx` | Chưa tồn tại | Tạo entry summary/loading/404/403/network states và queue navigation; use only Encounter ID, Queue Entry ID and status; never render/process clinical fields | Chắc chắn cần |
| `frontend/src/layouts/DoctorLayout.tsx` | Navigation không có Encounter indicator | Chỉ sửa nếu thiết kế UI cần hiện active Encounter ở mọi trang | Có thể cần |
| `frontend/src/services/api.ts` | Interceptor chỉ tự thêm idempotency cho `POST /appointments` | Ưu tiên gửi `Idempotency-Key` riêng tại accept mutation; không sửa interceptor toàn cục trừ khi có helper hẹp cần thiết | Có thể không cần |
| `frontend/src/hooks/useAuth.tsx` | Logout xóa auth tokens/user khỏi localStorage | Khi logout xóa riêng các `sessionStorage` key có prefix Doctor-accept; không xóa dữ liệu sessionStorage khác | Cần nếu dùng sessionStorage như lifecycle đã đề xuất |

### Tests

| File | Hiện trạng đã đọc | Thay đổi dự kiến | Trạng thái |
|---|---|---|---|
| `backend/tests/TestCase/Integration/Phase3OperationsIntegrationTest.php` | Có source test Reception, explicit accept, dispatch, ownership, replay và concurrent accept | Bổ sung Queue GET non-mutation, DTO/Appointment/Walk-in, missing key explicit accept, wrong assignment/entry states, Doctor inactive, replay/conflict, dispatch-vs-accept deadlock/concurrency | Chắc chắn cần |
| Frontend component/browser test files | Không tìm thấy test/spec phù hợp trong glob `frontend/**/*.{test,spec}.{ts,tsx}` | Chọn test phù hợp với harness hiện có hoặc ghi rõ chưa có harness; Browser E2E tối thiểu trước nghiệm thu 3C.2/3C.7 | Cần quyết định; không thêm tooling trong design |

### Database

Không có migration dự kiến; không thêm file database. Nếu có phát hiện invariant không được hỗ trợ, phải xin approval trước.

## 12. Test plan và acceptance criteria

Tất cả cases dưới đây là **kế hoạch**, chưa chạy trong checkpoint này.

**Release gate — mandatory runtime verification:** A source review or a written test plan is not a PASS. Before implementation can be marked PASS, execute each applicable case below on synthetic accounts/data in an isolated disposable database, retain test output and DB-state assertions as evidence, and report test command, environment, counts, failures/skips, and evidence location. The following are explicitly mandatory (not optional suggestions): Queue GET no side effects; accept only Front Desk-called entries; successful Walk-in without Appointment; same-key/same-payload replay and different-payload conflict; legacy dispatch replay including unverifiable historical data returning safe conflict without row mutation; two entries competing for one Doctor; dispatch adapter vs explicit accept; Doctor deactivation vs accept; Front Desk Queue transition vs accept; role/clinical-grant checks for Admin, Receptionist, Doctor and Patient; and affected Phase 1, Phase 2, 3A and 3B regression suites. A test not run or lacking recorded evidence remains **NOT VERIFIED/BLOCKED**, never PASS.

| # | Case bắt buộc | Cách kiểm tra / expected | Bằng chứng source hiện có |
|---:|---|---|---|
| 1 | Doctor Queue GET success | Active Doctor nhận 200, date/queue number/order đúng | Controller/service có; GET success test chưa xác nhận |
| 2 | **MANDATORY RUNTIME:** Queue GET không gây side effect | So sánh Appointment, Check-in, Queue Entry, Queue Entry Events và Encounter trước/sau; không đổi status/version/timestamps/count; lưu test output/DB assertions | Query path đọc-only theo source; chưa có assertion runtime |
| 3 | Appointment Queue Entry | Synthetic appointment hiển thị đúng Patient identity, room snapshot, Doctor, number, source và nullable Appointment link | Chưa có Browser test |
| 4 | **MANDATORY RUNTIME:** Walk-in Queue Entry | Synthetic walk-in hiển thị với `appointment_id: null`; accept theo Queue Entry ID tạo Encounter hợp lệ mà không tạo Appointment/User | Backend walk-in source/test; Doctor Browser chưa có |
| 5 | **MANDATORY RUNTIME:** Doctor chỉ accept entry được Front Desk gọi | Doctor dispatch và explicit accept không gọi call transition; `waiting` entry không được accept, vẫn waiting và không có `called` event | Dispatch source hiện vi phạm; cần test sau remediation |
| 6 | Accept chỉ entry `called` và đúng Doctor | Assigned active Doctor accept thành công; wrong assignment 403 không kèm Patient/Encounter data | Service guard source; full test chưa xác nhận |
| 7 | Doctor inactive | Authenticated Doctor `inactive/on_leave` nhận 403 ở Queue GET, Accept và direct Encounter URL; không rò object data/state change; Encounter đang hoạt động giữ nguyên Doctor và lịch sử, không auto-transfer | Response status chưa được test/chốt runtime |
| 8 | Thiếu `Idempotency-Key` | Explicit accept trả 422, không có mutation | Controller/service source; test case chưa xác nhận |
| 9 | **MANDATORY RUNTIME:** Same key, same payload replay | 201 đầu, replay trả cùng Encounter (200), đúng resource ID; chỉ một transition/event/audit | Dispatch replay test source; explicit replay cần test |
| 10 | **MANDATORY RUNTIME:** Same key, different payload | 409; không có side effect payload thứ hai | `runIdempotent()` source; case accept-specific cần test |
| 11 | Different keys, same entry concurrency | Hai synthetic requests: tối đa một Encounter; 201 + 409, không duplicate event | Existing test source covers; chưa chạy trong revision |
| 12 | **MANDATORY RUNTIME:** Two entries, same Doctor concurrency | Một Encounter active tối đa; một request thành công, request kia 409 | Chưa có case xác nhận |
| 13 | **MANDATORY RUNTIME:** Dispatch adapter vs explicit accept concurrency | Nếu adapter giữ: cùng transition/lock order, tối đa một Encounter, kết quả xác định | Chưa có case; current locks differ |
| 14 | **MANDATORY RUNTIME:** No deadlock across accept paths | Chạy lặp concurrency với timeout và xác nhận không deadlock; report DB engine/isolation/attempt count | **Chưa chứng minh bằng source**; chỉ runtime test trên isolated DB mới được kết luận |
| 15 | Doctor đã có active Encounter | Accept entry khác trả 409; Queue/active summary dẫn tới Encounter hiện có | Constraint/source có; UI recovery chưa có |
| 16 | Doctor GET Encounter scope | Own Encounter 200; other Doctor Encounter 404 giống missing; response không chứa clinical content ngoài contract | Wrong-Doctor 404 source test có; data minimization cần test |
| 17 | Encounter missing vs wrong owner | Cùng 404 shape/status, không có Patient/resource detail | Cần test assertion response body |
| 18 | Navigation và refresh | Accept response dẫn tới Encounter URL; refresh gọi GET và tải đúng scoped summary | API GET tồn tại; UI route chưa có |
| 19 | **MANDATORY RUNTIME:** Authentication/role denial | Invalid JWT 401; Patient/Receptionist/Admin without Doctor role 403; no data leakage | Một số Receptionist 403 source test có; các role khác cần kiểm tra |
| 20 | **MANDATORY RUNTIME:** Receptionist clinical boundary | Receptionist không đọc Doctor clinical Encounter/record qua các route liên quan | Phase 3A/3B evidence cũ; cần regression test trong acceptance |
| 21 | **MANDATORY RUNTIME:** Admin clinical grant boundary | Grant hiện tại không đổi; grant-only Admin không tự có Doctor Queue/Encounter access; không mở rộng grant | 3B.5 evidence cũ; cần regression |
| 22 | **MANDATORY RUNTIME:** Phase 1/2/3A/3B regression | Check-in, call, skip, requeue, withdraw, readmission, patient CRUD/list/detail, authorization and audit trong phạm vi liên quan không đổi | Báo cáo 3B có evidence riêng; phải rerun suites bị ảnh hưởng |
| 23 | **MANDATORY RUNTIME:** Legacy idempotency replay | Exact old dispatch key/effective date reconstructs digest and returns original Encounter; changed date/explicit-accept mismatch/NULL resource return 409; historical data không thể xác minh chính xác => generic 409, không mutation; xác nhận row unchanged | Hash inputs established by source; historical DB rows not inspected |
| 24 | API compatibility | Keep envelope `{date, queue}`; add minimal active summary once; keep DOB until external compatibility approval; do not remove other fields | External consumers unknown; source inventory only |
| 25 | **MANDATORY RUNTIME:** Same Doctor, two different entries concurrently | Barrier-start two valid accepts; one 201, one 409; at most one active Encounter; only winner event/audit | Not runtime-tested |
| 26 | **MANDATORY RUNTIME:** Dispatch adapter vs explicit accept | Race same entry with distinct keys, then repeat with same key; outcomes as §7; no Doctor-call event; one transition maximum | Not runtime-tested |
| 27 | **MANDATORY RUNTIME:** Doctor deactivation vs accept | Race employment-status update against Accept; deactivation-first => 403/no accept state; Accept-first => 201 then status may become inactive; no transfer | No transactional revalidation in current path; not runtime-tested |
| 28 | **MANDATORY RUNTIME:** Front Desk queue transition vs accept | Race skip/requeue/withdraw on one called entry; lock winner commits; loser gets 409; only winning transition event/audit | Current queue transition locks need runtime confirmation |
| 29 | **MANDATORY RUNTIME:** Same key/same payload concurrency | Barrier-start identical accept requests; one 201, one 200 same Encounter ID; one event/audit | Current exact-replay code reviewed; race not runtime-tested |
| 30 | **MANDATORY RUNTIME:** Same key/different payload concurrency | Barrier-start differing Queue Entry IDs or explicit-vs-dispatch payload; winner's request hash is immutable, other gets 409; no losing mutation | Hash code reviewed; race not runtime-tested |
| 31 | **MANDATORY RUNTIME:** Dispatch with no called candidate | No matching Queue Entry => documented 409 conflict; no Encounter, Queue Event, accept audit, or historical idempotency-row mutation | Current source selects `waiting` too; desired called-only behavior unverified |

Use synthetic accounts/patients/queue entries and an isolated disposable test database only. Never use patient data or production/real clinic database. Run these cases after design approval; none is run as part of this document revision.

### PASS criteria

- Frontend và Backend dùng cùng DTO; Queue phân biệt rõ `appointment`/`walk_in`, entry status, room snapshot và active Encounter when included. Clinic name is not required in the API.
- Doctor không gọi check-in/call/skip/requeue/withdraw API; Front Desk boundary không đổi.
- Canonical explicit accept chỉ nhận Queue Entry đã `called`, đúng assignment, active check-in và Doctor active.
- Mọi accept path chia sẻ một domain transition và thứ tự lock; retry không tạo Encounter/event trùng; DB unique constraints là final guard.
- Một Doctor không thể có hai Encounter active, kể cả khi request đồng thời.
- Queue GET không side-effect; Encounter navigation chỉ tải Encounter trong scope Doctor và không lộ clinical content ngoài quyền.
- Appointment và Walk-in đều vào Queue/Encounter mà không tạo Appointment/User giả.
- **Every test marked MANDATORY RUNTIME must be executed and backed by retained evidence before implementation is PASS.** Source review, expected outcomes, or test code alone are not runtime evidence; unexecuted or unevidenced cases remain NOT VERIFIED/BLOCKED.
- PHPUnit integration, API và Browser evidence chạy trên môi trường synthetic; report số tests/assertions/skipped/failures. Test source hiện có hoặc lint/build riêng không đủ để tuyên bố PASS.
- Regression Phase 1/2/3A/3B không bị ảnh hưởng; Admin grant boundary và Receptionist clinical denial vẫn giữ nguyên.

## 13. Các vấn đề còn mở trước implementation

1. **Consumer ngoài repository/deprecation window:** source inventory chỉ tìm thấy Today UI; external clients không thể xác minh. Trước khi loại bỏ dispatch, chủ hệ thống cần xác nhận external consumers và khoảng thời gian deprecation. Cho tới lúc đó giữ route as called-only adapter.
2. **External compatibility decision for Queue DOB:** repository Frontend không đọc DOB từ Queue, nhưng external clients chưa được xác minh. Giữ field hiện tại tới khi kiểm kê client hoặc phê duyệt compatibility window/version; chỉ bỏ field này sau quyết định đó, không bỏ field Queue khác.
3. **Approval cho DTO contract:** giữ `{date, queue}`, thêm đúng một `active_encounter` summary tối thiểu; không thêm object Doctor/clinic. Rationale và giới hạn ở §4; trước implementation xác nhận không có active-Encounter endpoint hiện hữu đáp ứng luồng refresh.
4. **Approval cho HTTP/error contract:** Queue/Accept/Encounter GET của authenticated inactive Doctor trả 403 generic; missing và wrong-owner Encounter cùng 404; accept wrong assignment 403 generic. Không trả Patient/Encounter details trong lỗi.
5. **Legacy replay limitation:** source hash có thể tái dựng cho implementation hiện tại, nhưng không thể xác minh lịch sử hash/version trong DB khi không truy vấn dữ liệu. Mismatch phải trả 409 và giữ nguyên row.
6. **Existing Encounter response fields:** Keep Backend's current `encounter` response fields unchanged in 3C.2. The Frontend acceptance screen consumes only `id`, `queue_entry_id`, and `status`; any API response minimization is a separate compatibility change requiring its own consumer review and approval.
7. **3C.1 prerequisite:** xác nhận 3C.1 technical design/dependencies đã được nghiệm thu trước implementation. Việc lập revision này không tự thay đổi trạng thái approval.

Không có câu hỏi migration: source review cho thấy v23 constraints đáp ứng queue-entry/check-in/Encounter uniqueness; 3C.2 không dự kiến schema change. Nếu implementation chứng minh thiếu invariant, dừng và xin riêng approval.

## 14. Điều kiện phê duyệt

Trước khi viết code, cần phê duyệt:

- Canonical accept endpoint và compatibility plan cho dispatch.
- Policy dispatch chỉ nhận entry được Front Desk gọi, không có Doctor call side effect.
- Queue `{date, queue}` DTO, active summary rationale, DOB compatibility rollout; không thêm object Doctor/clinic và không bỏ field khác.
- Transaction lock order / Doctor active revalidation sau lock cho Accept; stable 403 design cho cả ba endpoint.
- HTTP behavior cho Doctor inactive/missing/wrong-owner và response minimization.
- External dispatch consumers/deprecation window and legacy idempotency replay.
- Six concurrency scenarios + synthetic isolated runtime/browser plan; không chấp nhận kết luận deadlock-free trước runtime evidence.
- Xác nhận không cần migration; nếu phát sinh migration thì dừng xin approval riêng.

## 15. Báo cáo hoàn tất

- **Kết luận design review: PARTIAL.**
- **Hoàn tất:** Queue DTO giữ `{date, queue}`, không có object Doctor/clinic và chỉ một `active_encounter`; `appointment_id` nullable, Appointment/Walk-in được phân biệt. Đã định nghĩa transitional API/TypeScript DTO tiếp tục giữ DOB và mọi field khác; target DTO chỉ bỏ DOB sau consumer review + deprecation approval. Đã giải thích lý do cần active summary để phục hồi Encounter ngoài ngày queue, đồng thời ghi điều kiện loại bỏ nếu xác nhận có endpoint hiện hữu đáp ứng.
- **Dispatch/Frontend boundary:** Adapter selection is called-only, ordered by `called_at`, `queue_number`, then ID; it locks/revalidates the fixed candidate in the unified order, returns conflict without selecting a replacement, and delegates to the canonical accept primitive. The 3C.2 Encounter screen only consumes Encounter ID, Queue Entry ID and status; Backend's existing extra response fields remain unchanged.
- **Runtime gate:** Mandatory runtime cases are explicitly labeled, including queue read side effects, called-only/Walk-in, idempotency and legacy replay, role/grant boundaries, affected regressions, and all required concurrency cases. No test is marked PASS; evidence must be retained before implementation PASS.
- **Kiểm thử trong lượt này:** Không chạy runtime test; các case bắt buộc vẫn là test design/NOT VERIFIED, không có bằng chứng test mới.
- **Authorization:** Đã đối chiếu `currentDoctor()` đang lọc `employment_status='active'` rồi `firstOrFail()` trước cả ba action; chưa thể khẳng định HTTP hiện tại cho inactive Doctor nếu không chạy. Thiết kế đề xuất generic 403, và với Accept yêu cầu lock Doctor + revalidate active trong transaction trước replay/transition.
- **Idempotency:** Đã đọc `runIdempotent()`/`canonicalize()` và `acceptNextQueueEntry()`: hash dispatch hiện dùng Queue Entry ID, Doctor ID và effective date; source cho phép tái dựng digest và `hash_equals` exact replay có điều kiện. Changed date và explicit-accept same-key mismatch là 409; `resource_id=NULL` tiếp tục 409; field body khác bị controller bỏ qua nên không được giả định nằm trong hash. Historical DB rows/hash-version chưa được kiểm chứng; mismatch phải 409 và không sửa/remap row.
- **Concurrency:** Đã thêm test design chi tiết cho sáu race được yêu cầu, gồm lock order, transaction, response, DB state, event/audit và rollback. Không có concurrency test nào được chạy; không tuyên bố deadlock-free.
- **Còn chưa chứng minh:** External API clients/DOB usage; historical idempotency row contents/version; HTTP response hiện tại của inactive Doctor; lock/deadlock behavior và concurrency outcomes trên runtime DB.
- **Tài liệu cập nhật:** `docs/phase-3-checkpoint-3c2-technical-design.md`. Roadmap không đổi. Không chạy test/build/lint/Docker/worker/migration; không truy vấn/thay đổi database `clinic_booking`.
- **Git status trước:** Nhiều tracked `M` và untracked `??` đã tồn tại ở Backend, Frontend, database, Docker, tests và `docs/`; worktree không sạch. **Git status sau:** các thay đổi sẵn có được giữ nguyên; không sửa source/test/schema/database. `docs/` vẫn được Git báo là untracked directory, vì vậy status không tách riêng file con; nội dung được sửa trong lượt này chỉ là tài liệu nêu trên.
- **Xác nhận phạm vi:** Chỉ chỉnh sửa tài liệu thiết kế; không sửa Backend, Frontend, test source, schema, migration hoặc database; không chạy Docker/container/worker/test/build/lint/migration; không thực hiện thao tác destructive; không bắt đầu implementation hoặc 3C.3.

**Dừng tại design revision. Chờ người dùng phê duyệt; không tự động triển khai.**
