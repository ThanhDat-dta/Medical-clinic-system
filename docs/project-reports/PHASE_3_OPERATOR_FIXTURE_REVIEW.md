# Phase 3 — review fixture operator và browser source

Trạng thái **SOURCE INCOMPLETE / RUNTIME BLOCKED**. Đây là thiết kế SQL và review source, không
phải script sẵn sàng thực thi, không phải approval và không xác nhận schema hay quyền trên DB thực.
Chưa có SQL fixture hoàn chỉnh được review độc lập. Không thực thi các đoạn minh họa bên dưới.

## Review chín case

| Case | Tái sử dụng | Cần sửa / chứng minh thêm |
|---|---|---|
| B-01 | Luồng tìm và tạo patient, kiểm tra xác nhận, HTTP 201/UI. | 201 không chứng minh duy nhất hoặc `user_id IS NULL`; operator phải đối chiếu DB theo email marker. Xác minh secure context cho `randomUUID`. |
| B-02 | Luồng review trùng, nút tạo bị khóa. | Chưa chứng minh không có merge hoặc không có thay đổi DB; cần operator đối chiếu bản ghi/đếm trước và sau. |
| B-03 | Chọn lịch, check-in 201, doctor/room/UI. | Lịch động lệ thuộc thời gian/ngày và schedule; đối chiếu đúng appointment, check-in và queue trên DB. |
| B-04 | 409, chọn reschedule, 202 recommendation và thông báo chưa check-in. | Operator chứng minh lịch vẫn confirmed, không có check-in; 202 không phải check-in thành công. |
| B-05 | Walk-in 201, double-click chỉ một request, replay 200 cùng queue ID. | DB cần chứng minh đúng một check-in/queue và không phát sinh bản ghi ngoài scope; response không chứng minh atomicity. |
| B-06 | Call, skip, readmit, withdraw; đã thêm kiểm tra response 201, ID mới, số queue tăng và waiting. | Operator kiểm tra lịch sử skipped→readmit→withdraw và events; UI/response không chứng minh DB đầy đủ. |
| B-07 | Gây lỗi refresh và kiểm tra nút bị khóa, sau đó phục hồi. | Route mock chỉ kiểm tra lỗi UI, không chứng minh network isolation hay mọi đường ghi đều bị khóa. |
| B-08 | Reception gọi lượt; doctor khác 403, doctor đúng accept 201/UI. | Operator xác minh entry đúng patient/doctor và encounter; 403 một request không chứng minh mọi IDOR. |
| B-09 | Kiểm tra owner và các role/doctor khác theo expected status. | Cần fixture record có quan hệ/visibility đúng; status không chứng minh toàn bộ authorization policy. |

Tất cả 9 case có thể **tái sử dụng luồng như bản nháp**, không case nào có thể chạy nguyên trạng
với fixture cũ: **9 cần sửa/review, 0 đã sẵn sàng**. Không tính discovery là test PASS.

## Fixture legacy và đường DB

`fixtures.legacy.txt` nhập `bcryptjs`, gọi `verifiedDatabase()` và dùng `db.query` trực tiếp:
`createUser`, `createDoctor`, `createPatient`, `createAppointment`, `createMedicalRecord` ghi DB;
`readPatientByEmail`, `readPatientByName`, `readAppointmentState`, `readCheckInCount`,
`readQueueHistory`, `readQueueState` đọc DB; route guard cũng đọc DB để xác minh queue/check-in.
Đây là legacy, không đưa vào image hoặc runner mới. `fixtures.js` mới không nhập `pg`/bcrypt,
không nhận DB credentials và không mở kết nối PostgreSQL. Không có seed endpoint. Browser
`package.json` và lockfile không khai báo `pg`/`bcryptjs`; thư mục `node_modules` cục bộ từ lịch
sử vẫn có hai package này và được giữ nguyên. Image mới chưa build; không suy luận image đã sạch
từ lockfile hoặc xóa dependency cục bộ trong lượt này.

Các assertion DB được chuyển thành **yêu cầu operator đối chiếu read-only riêng**, không báo là
assertion đã PASS: B-01 patient/email/user_id; B-02 số dòng và tính toàn vẹn record; B-04 status
appointment/check-ins; B-05 count; B-06 thứ tự/status/event; B-08 queue/encounter. Operator cần
ghi kết quả theo case, trước/sau và marker; nếu thiếu, kết luận case là PARTIAL ngay cả khi UI
assertion thành công. Không đưa kết quả DB giả vào fixture input.

## Fixture SQL — thiết kế chưa thực thi

Mỗi lượt dùng run ID 32 ký tự hex ngẫu nhiên; marker case `uat-<run-id>-b01` … `b09`, tách
tất cả user/doctor/patient/schedule/appointment giữa các case. Không dùng account/ID cũ. Input
đăng nhập synthetic do operator cấp riêng, bcrypt hash phải khớp password theo auth của ứng dụng.
Không ghi password/hash vào report, command line, log hoặc source. `example.test` cho user và
`example.invalid` cho contact email; tên `Synthetic <marker> <suffix>`.

| Bảng | Quan hệ / cột dự kiến | Phạm vi |
|---|---|---|
| `specialties` | `id`, tên/slug synthetic, active | Một specialty mới được operator xác định thuộc run hoặc baseline E2E riêng đã chứng minh; không chọn tùy tiện `ORDER BY id LIMIT 1`. |
| `users` | `email`, bcrypt `password_hash`, `role`, `email_verified_at`, `is_active` | Mỗi case có receptionist; B-09 có admin, hai patient users; B-03–09 có doctor users cần cho case. |
| `doctors` | `user_id` → users, `license_number` marker, `primary_specialty_id` → specialty synthetic | B-03–08 một doctor; B-08 và B-09 thêm doctor thứ hai; B-09 tổng hai doctor. |
| `doctor_schedules` | `doctor_id` → doctor mới, `day_of_week`, shift, giờ, duration, capacity, active, status, room | Schedule ngày test, approved/active, room synthetic; unique doctor/day/shift. Phải kiểm tra ngày, capacity và thời gian test. |
| `patients` | nullable `user_id` theo v23; name/DOB/gender/contact_email synthetic; `patient_code` sinh tự động theo v22 | B-01–08 một patient/case; B-09 hai patients gắn hai user mới. B-01 còn tạo thêm patient qua UI. |
| `appointments` | patient/doctor/specialty/schedule đều thuộc case; `booking_source`, `scheduled_at`, duration, status, room | B-03 +5 phút, B-04 −25 phút; B-09 lịch đã completed cho record. Thời điểm tính theo ngày giờ clinic đã xác minh. |
| `medical_records` | appointment và doctor của B-09; diagnosis synthetic, published, confirmed fields | Một record B-09; review chính sách `legacy_imported`, record status và điều kiện authorization trước khi chọn giá trị. |

Thứ tự transaction dự kiến: xác minh target **trước khi ghi** → kiểm tra marker chưa tồn tại →
chèn specialty (nếu scope cho phép) → users → doctors → schedules → patients → appointments →
record → đối chiếu quan hệ/đếm marker → COMMIT. `RETURNING id` phải chỉ được dùng để nối các
record vừa chèn trong cùng case; không tự đoán ID, không cập nhật hoặc xóa dữ liệu cũ. Mỗi case
một transaction; lỗi trước COMMIT phải rollback và xác nhận. PostgreSQL sequence có thể tăng dù
rollback; không coi gap ID là dữ liệu fixture committed. COMMIT mất kết nối là INDETERMINATE,
không tự retry hoặc xóa; kiểm tra primary, transaction gốc đã kết thúc và dữ liệu marker trước
quyết định tiếp theo. API UI mutations có transaction riêng và không được rollback cùng fixture.

Ví dụ **hợp đồng cột**, chưa phải executable script (các giá trị và liên kết `new_*` là placeholder):

```sql
INSERT INTO users (email, password_hash, role, email_verified_at, is_active)
VALUES (:synthetic_email, :operator_bcrypt_hash, :case_role, CURRENT_TIMESTAMP, TRUE)
RETURNING id;
INSERT INTO doctors (user_id, license_number, primary_specialty_id)
VALUES (:new_doctor_user_id, :marker_license, :new_synthetic_specialty_id)
RETURNING id;
INSERT INTO patients (user_id, full_name, date_of_birth, gender, contact_email)
VALUES (:new_patient_user_id_or_null, :marker_name, :synthetic_birth_date, 'other', :marker_email)
RETURNING id, patient_code;
```

Chưa có SQL hoàn chỉnh cho schedule, appointment, record, kiểm tra identity, scope/row count hoặc
rollback; không dùng đoạn này để seed. Trước khi viết script thực thi phải review schema cuối,
trigger, version, permissions, kế hoạch reconciliation và bằng chứng target với operator.

Các ràng buộc source đã nhận diện: v17 trigger `prevent_appointment_overlap` lấy advisory locks,
kiểm tra clinic capacity và overlap theo doctor/patient; `appointments` v23 có FK kép
schedule/doctor; patients v22 có generated `patient_code`; medical record v23 yêu cầu liên kết
visit và điều kiện confirmation, trigger chặn sửa record confirmed; events/addenda/audit append-only.
API còn có thể ghi `check_ins`, `queue_daily_sequences`, `queue_entries`, `queue_entry_events`,
`encounters`, `clinic_operation_idempotency`, `audit_logs` và auth session: không được giả định
chỉ các bảng fixture bị ảnh hưởng. Trigger, FK, permissions, dữ liệu baseline, hành vi API và
khả năng isolate sequence cần review trên deployment mới; source không chứng minh database thực.

Operator setup role cần quyền SELECT giới hạn và INSERT vào đúng bảng fixture, quyền sử dụng
sequence tương ứng; không SUPERUSER/CREATEDB/CREATEROLE/REPLICATION/BYPASSRLS, không DDL,
DELETE hoặc UPDATE trên fixture cũ, không CONNECT sang DB khác kể cả PUBLIC/kế thừa. Quyền thực
tế cho trigger/functions và `RETURNING` cần đánh giá; table-level INSERT không tự hạn chế marker.
API role cần quyền nghiệp vụ riêng và sẽ ghi các bảng vận hành; phải đánh giá từng bảng/sequence
và tác động trước approval. Không cấp quyền thừa để làm test chạy.

## Adapter và fail-closed

`operator-fixtures.js` đọc đường dẫn cố định `/run/phase3/browser-fixtures.json` khi fixture được
gọi; kiểm tra file thường, ownership, quyền mode, giới hạn kích thước, run ID/marker, case mapping,
ID và email synthetic, một số xung đột ID và các trường được phép. File chứa synthetic login
credentials, **không chứa DB credentials**, do operator quản lý ngoài repo. Đường dẫn/mode không
chứng minh mount read-only hay DB/identity; kiểm tra mounts ngoài runner còn chưa triển khai.
Không log nội dung hoặc passwords. Format gồm `{runId, cases}`; từng case gồm marker, users,
doctors, patients và các ID khi cần, theo shape trong source. Không đưa evidence hoặc DB secrets vào
file này. Mọi ID, record và quyền phải được operator xác minh độc lập; adapter chỉ kiểm tra hình dạng.

`preflight.js` vẫn **từ chối vô điều kiện**, kể cả input đầy đủ. Do đó thiếu DB identity, API/frontend
identity, network isolation, case/marker mapping, approval hoặc no-writer đều không thể dẫn đến
browser write qua cấu hình chuẩn. Điều này **không có nghĩa** đã kiểm tra hoặc xác minh riêng
từng evidence, expiry, no-writer hay quyền của API; kiểm tra độc lập liên tục và cách dừng khi
identity thay đổi chưa triển khai. Không coi preflight là sandbox nếu dùng config Playwright khác.
Không gỡ chốt cho tới khi review source, authority/evidence, phạm vi ghi và supervisor/operator
monitoring đủ tin cậy.

Chưa có cơ chế enforce marker đối với mọi UI/API mutation. Không có bằng chứng role DB chặn ghi
ngoài case, runner không thể tới API/DB, frontend proxy đúng API, API chỉ tới DB E2E, login file
mount read-only hoặc không còn writer khác. Fixture SQL, image, DB identity, atomicity, setup và
Browser E2E đều chưa runtime xác minh. Không xin runtime approval từ tài liệu này.

## Kiểm tra offline trong lượt

- 5 test mới cho adapter, mapping chín case, không gọi helper cũ, global setup chặn và reporter
  redaction: PASS. 7 test liên quan hiện có cho boundary/redesign safety: PASS; chỉ là test source
  và mock, không chứng minh topology, writer, transaction hay authorization runtime.
- Syntax 10 file JavaScript và ESLint tập trung: PASS. Manifest/lockfile runner khớp, không liệt kê
  `pg`/`bcryptjs`; dependency cục bộ cũ vẫn tồn tại như ghi trên.
- `git diff --check`: exit 0 cho tracked changes; các file browser/report ở đây là untracked nên
  không được Git kiểm tra. Kiểm tra trailing whitespace riêng cho các file đã sửa: PASS.
- Playwright CLI 1.52.0 hiển thị version, nhưng `test --list` không xuất kết quả và bị dừng sau
  khi chờ hơn 120 giây; lần thử giới hạn hai spec cũng treo. **Discovery BLOCKED**, không dùng
  discovery lịch sử thay cho source hiện tại. Chưa xác định nguyên nhân.
- Không chạy Docker/build, DB/SQL, API hay Browser E2E; không đọc `.env` hoặc thay đổi dữ liệu.
