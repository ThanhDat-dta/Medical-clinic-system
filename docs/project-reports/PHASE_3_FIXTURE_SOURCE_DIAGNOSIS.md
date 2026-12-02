# Phase 3 — chẩn đoán discovery và hợp đồng fixture

**ROOT CAUSE UNKNOWN; SQL SOURCE INCOMPLETE.** Đây là kết quả đọc source và kiểm thử offline,
không phải approval hoặc hướng dẫn thực thi fixture. Không dùng DB Phase 3 lịch sử, production,
manifest/approval cũ hoặc `clinic_booking`. Preflight vẫn từ chối runtime vô điều kiện.

**Cập nhật policy B-06 2026-11-09:** nội dung B-06 bên dưới phản ánh source trước quyết định,
không phải expected hiện hành. Xem [contract mới](./PHASE_3_FIXTURE_CORRELATION_EVIDENCE.md).

## 1. Playwright discovery

Node cục bộ `24.18.1`, Playwright `1.52.0`; [package.json](../../infrastructure/phase3-synthetic/browser-e2e/package.json)
đặt `"type": "module"`. Config/spec là JavaScript ESM; trong thư mục browser không thấy
`tsconfig*.json`. [playwright.config.js](../../infrastructure/phase3-synthetic/browser-e2e/playwright.config.js)
có global setup, không khai báo global teardown hoặc TypeScript transform tùy chỉnh. Config import
`@playwright/test` và export cấu hình tĩnh. Fixture loader chỉ mở file khi fixture được yêu cầu;
reporter/preflight không có kết nối DB/API ở module scope.

Trace chạy tối đa 8 giây, chỉ in nhãn bước, không in environment hoặc credentials:

1. `configureESMLoader()` hoàn thành; `loadUserConfig()` bắt đầu.
2. `requireOrImport()` bắt đầu, chọn ESM và gọi dynamic `import()` config. Không có mốc hoàn thành
   trước deadline; trace worker không quan sát được callback `resolve` hoặc `load`. Do có probe
   can thiệp để đo, kết luận giới hạn ở những mốc quan sát được.
3. Bài đối chứng rút gọn trên cùng Node: import một module ESM tạm không có dependency mất 153 ms
   khi dùng native import và 157 ms khi đăng ký loader Node tối giản; đăng ký Playwright ESM loader
   rồi import chính module tạm đó không hoàn thành trong 6 giây. Loader Playwright nhận MessagePort
   và probe trả ack cho message có ID; không khẳng định giao thức rút gọn tái hiện toàn bộ Playwright.
   Kết quả thu hẹp hiện tượng về tổ hợp loader Playwright/Node/môi trường, không cần config, spec,
   reporter hay fixture của dự án để tái hiện. Nó không xác định nguyên nhân sâu trong loader, Node,
   môi trường hoặc tương tác giữa chúng.
4. Lượt trước `PW_DISABLE_TS_ESM=1` chỉ cho lệnh `--list` liệt kê chín test trong 722–796 ms; import
   config/preflight/fixture/reporter trực tiếp cũng hoàn thành. Đây là đối chứng, không phải fix hay
   runtime gate; `--list` không chạy global setup hay browser.
5. Lượt này chạy lại CLI không probe với timeout 8 giây: mặc định timeout 8.054 giây; đối chứng
   native ESM exit 0 trong 2.952 giây, liệt kê 9 test. Chênh lệch thời gian không phải benchmark.

**Không có thay đổi loader/dependency/config** vì chưa đủ chứng cứ chọn sửa gốc an toàn; không tắt
preflight, không cài Node, không đổi phiên bản package. Cần tái hiện trên một Node 20 có sẵn khi
được phép và phân tích callback/worker loader hoặc upstream trước khi chọn fix. Không suy diễn rằng
Node 20 sẽ chạy được, và không dùng `PW_DISABLE_TS_ESM` để cấp quyền runtime.

## 2. Thiết kế hợp đồng fixture — chưa triển khai

[operator-fixture-draft.sql](../../infrastructure/phase3-synthetic/browser-e2e/operator-fixture-draft.sql)
còn chốt `BEGIN` → `RAISE EXCEPTION`; không loại chốt, không thực thi SQL. Mọi điểm dưới đây là
yêu cầu phải được cài đặt và review, **không phải gate hiện có**.

### Input, identity và marker

- Input chỉ từ operator: run ID 32 lowercase hex ngẫu nhiên; case ID trong B-01…B-09; marker chính
  xác `uat-<runId>-b01`…`b09`; bcrypt hash và synthetic login passwords cung cấp riêng qua kênh
  được review, không log, lưu trong report, command line, repo hay `.env`. Không nhận ID của user,
  doctor hoặc patient đã tồn tại làm input fixture. User emails kết thúc `@example.test`, patient
  contact email `@example.invalid`; tên và license gắn marker, ngày sinh giả cố định.
- Operator xác minh độc lập target riêng: cluster/system identifier, tên database được phê duyệt,
  OID, host/port, server/primary và role cùng identity deployment API/frontend/topology, liên kết
  với approval hiện hành, scope/case, no-writer và thời gian. Kiểm tra trước kết nối theo network
  evidence và trên **cùng session** trước khi ghi; trùng tên/OID do tự khai không đủ. Bất kỳ thông
  tin thiếu hoặc không khớp thì không ghi. Không có script nào hiện chứng minh những điều này.
- Trước insert phải phát hiện marker và các email/slug/license/nhãn bị trùng, kể cả lần chạy không
  rõ kết quả. Bảng users/specialties/doctors có unique nhưng patients.contact_email/full_name không
  có unique; kiểm tra ứng dụng đơn lẻ có race. Chỉ kiểm tra trùng khi đã cô lập writers, áp dụng
  cơ chế đồng bộ đã review; không tuyên bố check thường là bảo đảm chống cạnh tranh. Từ chối nếu
  không chứng minh no-writer. Không dùng riêng sequence gap để xác định run đã chạy.
- Danh sách case phải kiểm tra bằng allowlist, không dựa vào so sánh chuỗi `case_id >= 'B-03'`.
  Kiểm tra từng giá trị, độ dài, định dạng bcrypt và thời gian clinic/schedule, không in giá trị sai.
  Hash hợp lệ về hình thức không chứng minh password trùng; xác minh bằng phương pháp riêng được
  operator phê duyệt. `$1..$3` trong draft chưa có cơ chế truyền an toàn/được phê duyệt.

### Expected rows và mapping

Số dòng fixture **dự kiến trong một case**, không tính các thay đổi của API/trigger/sequence sau đó.
Phải assert chính xác số dòng và FK/ownership trước COMMIT; nếu lệch rollback. Bảng dưới không chứng
minh SQL hiện thực hiện các assert.

| Case | users | specialties | doctors | schedules | patients | appointments | records |
|---|---:|---:|---:|---:|---:|---:|---:|
| B-01 | 1 | 0 | 0 | 0 | 1 | 0 | 0 |
| B-02 | 1 | 0 | 0 | 0 | 1 | 0 | 0 |
| B-03 | 2 | 1 | 1 | 1 | 1 | 1 | 0 |
| B-04 | 2 | 1 | 1 | 1 | 1 | 1 | 0 |
| B-05 | 2 | 1 | 1 | 1 | 1 | 0 | 0 |
| B-06 | 2 | 1 | 1 | 1 | 1 | 0 | 0 |
| B-07 | 2 | 1 | 1 | 1 | 1 | 0 | 0 |
| B-08 | 3 | 1 | 2 | 2 | 1 | 0 | 0 |
| B-09 | 6 | 1 | 2 | 2 | 2 | 1 | 1 |

Mọi case có receptionist; B-08 thêm otherDoctor; B-09 có admin, hai doctor users và hai patient
users. Output sau COMMIT đã xác nhận phải gắn `runId`, `caseId`, marker, từng ID và nhãn synthetic,
không có hash/password. Reviewer đối chiếu user→doctor→schedule, patient→user ở B-09,
appointment→patient/doctor/schedule/specialty và record→appointment/doctor. Adapter input:
`cases.B-01.patients.search`, `B-02.patients.duplicate`, B-03/B-04 `patients.appointment` và
`appointmentId`, B-05 `patients.walkin`, B-06 `patients.queue`, B-07 `patients.stale`, B-08
`patients.doctorQueue`, B-09 `patients.patient`, `patients.otherPatient`, `appointmentId`,
`recordId`; `users.receptionist` mọi case, B-09 thêm `users.admin`; `doctors.doctor` B-03–09,
`doctors.otherDoctor` B-08/B-09. User yêu cầu id/email/password; doctor thêm doctorId/scheduleId;
patient cần id/name, B-09 thêm user object. Password synthetic được cấp riêng cho runner.

Draft hiện trả user email, doctor user_id, schedule doctor_id, patient name, appointment patient_id
và record appointment_id nhưng **không trực tiếp trả patient.user_id**, appointment doctor_id,
run/case/marker, counts hoặc mapping dạng adapter; chưa có kiểm tra hoặc output final. Không coi
mapping bằng tên/suffix là proof của FK hoặc authorization. Tất cả ID phải positive safe integers
trước khi đưa vào adapter, không trùng giữa case trong cùng bảng, phù hợp scope operator.

### Transaction và reconciliation

- Một transaction/case; chỉ BEGIN sau khi target và quyền đã kiểm chứng, không tự tạo DB hoặc bảng.
  Kiểm tra scope/marker, insert, kiểm tra count/quan hệ/constraints rồi COMMIT; bất kỳ lỗi nào
  trước commit phải ROLLBACK và xác nhận trên đúng session. Advisory locks v17 serialize các thao
  tác **cooperating** trên date/doctor/patient, không bảo vệ độc lập khỏi mọi writer/topology.
- `COMMITTED` chỉ khi nhận xác nhận COMMIT hoặc có bằng chứng đủ mạnh trên primary đã xác minh cho
  đúng transaction/run. `NOT_COMMITTED` chỉ khi chứng minh original transaction kết thúc không
  commit và quan sát primary mới nhất; không suy từ thiếu dòng. `CONFLICT` khi identity/marker hoặc
  expected relation không khớp; `INDETERMINATE` khi chưa thể xác định, bao gồm mất kết nối trong
  COMMIT, rollback không được xác nhận, truy vấn lỗi hoặc replica/quan sát không nhất quán.
- Draft không có ledger/transaction identifier tin cậy, không chứng minh marker unique toàn cục,
  không có thông tin backend/session để đối soát commit chưa xác định. Cần thiết kế đối soát do
  operator kiểm soát trước khi dùng, không giả định ledger row vắng nghĩa là rollback. Không tự retry,
  xóa hoặc sửa dữ liệu; dừng và giữ evidence. Các `BIGSERIAL` sequence có thể tăng dù rollback,
  không phải bằng chứng commit. API/UI dùng transaction khác; không rollback chung với seed.

## 3. Mapping case và đối chiếu read-only

Mọi ID/marker ở đây là dữ liệu synthetic riêng case, không phải dữ liệu lịch sử. Expected state là
giả thuyết từ source cần xác minh, không phải kết quả đã chạy. Tất cả reconciliation phải do operator
đọc trên primary E2E đã xác minh, theo case marker và ID thuộc scope, không dùng browser DB client;
report chỉ count/status/marker redacted, không lưu token/cookie/password/PHI.

| Case | Fixture input | UI/API action | Expected DB state sau action | Reconciliation |
|---|---|---|---|---|
| B-01 | receptionist, patient `search` | Search, review rỗng 200, xác nhận và create 201. | Một patient mới theo email marker, không user, candidate cũ không bị sửa; audit/idempotency có thể ghi. | Count đúng email, `user_id IS NULL`, so sánh candidate trước/sau và record audit tương ứng. |
| B-02 | receptionist, patient `duplicate` | Search trùng name/DOB 200, hiển thị candidate, nút tạo disabled. | Patient gốc giữ nguyên; không tạo/merge patient; search có thể ghi audit. | So sánh ID/thuộc tính trước/sau, count theo marker; không coi audit mới là patient write. |
| B-03 | receptionist, doctor/schedule, patient, confirmed appointment khoảng +5 phút | Check-in 201. | Appointment checked_in, một active appointment check-in và waiting queue đúng doctor/schedule/room; event/audit/idempotency. | Join theo appointment/patient/doctor mới, count/status/FK/event; kiểm tra clinic date và clock. |
| B-04 | như B-03, appointment khoảng −25 phút; thresholds 15/20 | Check-in 409, chọn reschedule trả 202. | Appointment vẫn confirmed, không check-in/queue mới; có audit recommendation và idempotency, không phải lịch mới. | Đối chiếu status/count và audit/idempotency, không suy 202 là check-in. |
| B-05 | receptionist, doctor/schedule, patient `walkin` | Walk-in 201, double-click, replay cùng key 200. | Một check-in và queue entry cho patient, đúng doctor; event và idempotency tương ứng. | Count/join check-in/queue và xem cùng resource, lưu count/status không lưu key. |
| B-06 | receptionist, doctor/schedule, patient `queue` | Walk-in, call, skip, readmit 201, withdraw mới. | Hai check-ins đóng; queue cũ sau skip được chuyển withdrawn khi readmit, queue mới sau withdraw cũng withdrawn; events giữ chuỗi skipped/readmitted/withdrawn, số mới lớn hơn. | Đối chiếu previous_check_in_id, status, event order và queue numbers. Không nhầm trạng thái cuối cũ `skipped` với event lịch sử. |
| B-07 | receptionist, doctor/schedule, patient `stale` | Walk-in, mô phỏng lỗi refresh, controls disabled, phục hồi refresh. | Một check-in/entry waiting từ walk-in; không phát sinh transition do các nút bị khóa. | So sánh queue/event trước và sau giai đoạn stale, riêng audit của request đọc nếu có. |
| B-08 | receptionist, hai doctor/schedule, patient `doctorQueue` | Walk-in/call; doctor khác accept 403, doctor đúng accept 201. | Queue accepted, một encounter đúng patient/doctor; không có encounter do request 403; audit deny có thể tồn tại. | Join entry/check-in/encounter, kiểm tra doctor và count; kiểm tra theo thứ tự request. |
| B-09 | receptionist/admin, hai doctors, hai linked patient users, completed appointment và published confirmed record | Patient/doctor owner 200; patient/doctor khác, receptionist và admin không grant 403. | Record và quan hệ không đổi; có thể có audit truy cập/denial; admin grant không tồn tại. | Đối chiếu record/appointment/doctor/patient, grant và audit scope; không xuất nội dung record. |

## 4. Đối chiếu migration/source và phần chưa xác minh

| Bề mặt | Bằng chứng source / điều cần kiểm tra |
|---|---|
| Fixture core | `schema.sql`: users email/phone unique và role check; specialties.slug unique; doctors.user_id/license unique; doctors→users `ON DELETE CASCADE`, doctors→specialties; schedules→doctors `ON DELETE CASCADE`, unique doctor/day/shift; patients→users unique/cascade trước v23. Không có lệnh xóa nên cascade không cố ý kích hoạt, nhưng phải kiểm tra schema đích. |
| Patient | v22 generated `patient_code` unique; v23 `user_id` nullable, contact columns/index không unique. Các dữ liệu linked B-09 phải map đúng user/role. |
| Appointment | v17 duration 1–240, trigger `prevent_appointment_overlap`: locks `(4,date)`, `(1,doctor)`, `(2,patient)`, kiểm tra `clinic_settings.max_patients_per_day` và cả completed appointments không bị loại trừ, trừ cancelled/no_show. v23 FK schedule và FK kép schedule/doctor, FK patient/doctor; B-03/B-04 có thể qua ngày, hết hạn khoảng thời gian hoặc quá capacity trước khi chạy. |
| Medical record | schema gốc unique appointment, FK doctor; v23 FK encounter, visit link, confirmed fields và trigger immutable khi UPDATE/DELETE. Draft tạo published+confirmed B-09 với `legacy_imported=false`; authorization trong `MedicalRecordsController::view` dựa vào appointment patient/record doctor và admin grant, không chỉ role. Chưa xác minh fixture là mô hình lâm sàng hợp lệ hay có cần encounter. |
| Queue | v23 FK check-in/doctor, queue/schedule/doctor và encounter/queue/checkin/patient; partial unique active check-in/patient, queue number per day, một encounter in-progress/doctor. `queue_daily_sequences` là shared row theo ngày do API insert/update; marker không cô lập row đó. Không seed check-in/queue/encounter; API tạo và ghi history/idempotency/audit riêng. |
| Triggers/history | v17 audit append-only; v23 queue event/addenda append-only, confirmed record immutable. Không disable, bypass hoặc grant DDL. Data-modifying CTE và FK/trigger visibility trong statement draft chưa được parser/runtime xác minh. |
| Roles/privileges | Không có `GRANT`/`REVOKE` trong các migration đã tìm thấy; effective privileges/ownership, PUBLIC, role inheritance, RLS, sequence `USAGE`, function execution/SELECT trigger và API grants chưa biết. `INSERT ... RETURNING` cần đánh giá SELECT trên cột trả về; role fixture không mặc định được UPDATE/DELETE/DDL/administration. API cần quyền nghiệp vụ riêng; table-level privileges không tự giới hạn marker. |
| Doctor display | Draft không tạo `doctor_profiles`; source có nhiều `contain(Doctors.DoctorProfiles)` và query thay thế late-arrival dùng inner join. Chưa xác minh UI/API nào cần profile hoặc fallback; không tự thêm bảng/row cho tới khi review luồng và counts. |
| Schema thực | Migration order theo `production_setup.sql`, nhưng schema, versions, extensions, constraints, user-added triggers, row policies, timezone, clinic settings, schedule exceptions và grants của deployment E2E chưa quan sát. Không giả định environment mới đã provisioned hoặc giống source. |

SQL static token tests chỉ chứng minh các mẫu text nhất định, không kiểm tra cú pháp PostgreSQL,
đúng CTE, FK/trigger, input, rollback, output hay transaction semantics. Parser/runtime và review
độc lập chưa thực hiện; vì thế không chuyển sang SOURCE REVIEW.

## 5. Kiểm tra lượt này

- 13/13 offline tests adapter/guard/reporter và source shape PASS; đây không phải evidence SQL
  semantics, database identity hoặc Browser E2E.
- Tracked diff và hai file untracked thay đổi trong lượt này đã qua `git diff --check` (`--no-index`
  với file untracked); PASS. Probe tạm nằm ngoài repository và đã được xóa.
- Không chạy Docker/build, DB, API, fixture SQL hoặc Browser E2E; runtime identity, role, atomicity
  và mọi case đều NOT VERIFIED.
