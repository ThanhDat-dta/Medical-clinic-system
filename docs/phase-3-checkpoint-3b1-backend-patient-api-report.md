# Phase 3 — Checkpoint 3B.1 Backend Patient API Verification

**Ngày:** 2026-11-05

**Kết luận:** **PASS trong phạm vi 3B.1 đã kiểm thử.** Không đánh dấu toàn bộ Checkpoint 3B hoàn tất.

**Phạm vi:** DTO hành chính, quyền đọc/cập nhật Receptionist, khóa create tại API, Admin legacy compatibility và audit privacy. Không triển khai POST search, review token, concurrency, frontend hoặc các phần 3B.2–3B.5.

## 1. Kết quả tổng quan

| Trạng thái | Nội dung |
|---|---|
| **PASS** | Receptionist nhận đúng DTO allowlist, gồm contact hành chính và tài khoản read-only tách biệt; linked/accountless được kiểm tra. |
| **PASS** | Receptionist cập nhật được demographic/contact fields; PATCH chứa key ngoài allowlist bị từ chối nguyên request và không đổi dữ liệu. |
| **PASS** | Receptionist create bị chặn tại Backend bằng HTTP 403; Admin legacy create, replay cùng key và conflict khi payload đổi vẫn hoạt động. |
| **PASS** | 401/403, audit metadata và hồi quy Patient directory/Phase 2 đã được chạy trên môi trường synthetic cô lập. |
| **FAIL — ghi nhận, chưa sửa** | Admin legacy create replay làm mất snapshot `possible_duplicates` của lần tạo đầu. Đây là gap liên quan 3B.2; theo yêu cầu không mở rộng và không sửa trong 3B.1. |
| **BLOCKED / chưa triển khai** | 3B.2–3B.5; chưa có POST search, duplicate review, token/concurrency, Reception UI hoặc E2E trình duyệt. Chờ người dùng nghiệm thu 3B.1 trước khi chuyển phần. |

## 2. Bốn điểm thiết kế đã làm rõ

1. **Generic search và identity review:** `query` là tìm kiếm tự do; `full_name` là trường họ tên đầy đủ riêng. Chỉ `full_name` hợp lệ cùng `date_of_birth` chính xác mới đủ điều kiện cấp review token. 3B.1 không triển khai endpoint POST search.
2. **Candidate completeness:** Backend phải tạo đầy đủ candidate ID set khi cấp token; create so sánh chính xác `reviewed_candidate_ids` với set được token bảo vệ. Cờ `all_candidates_reviewed` không được xem là bằng chứng. Candidate set thay đổi phải trả `409 DUPLICATE_REVIEW_REQUIRED`, không tạo hồ sơ.
3. **Matching:** `patient_code` exact sau trim/canonicalization; DOB exact; phone bỏ dấu phân cách nhưng giữ mã quốc gia; email trim/lowercase; full name Unicode NFC, collapse whitespace, case-fold và giữ dấu tiếng Việt. Identifiers dùng OR, gender là AND filter; review name+DOB là AND, OR với mã/phone/email. Generic query escape `%`/`_`; SQL parameterized; không đặt uniqueness nghiệp vụ. Nếu cần schema/index/extension mới, phải xin phê duyệt trước.
4. **Idempotency warning snapshot:** Thiết kế 3B.2 chốt lưu snapshot `possible_duplicates` trong kết quả idempotency. Exact replay trả cùng patient và cùng snapshot, không insert/audit lần hai; key cùng payload khác trả 409. Muốn cảnh báo mới phải search/review mới.

API routes thực tế của repository được mount dưới `/api` theo CakePHP `Api` prefix; không phải `/api/v1`.

## 3. API contract sau 3B.1

- `GET /api/admin/patients`: Admin giữ GET legacy. Receptionist hiện vẫn có GET read-only như compatibility bridge với Phase 2 cho đến khi POST search thuộc 3B.2 được nghiệm thu. Reception DTO là allowlist và không hỗ trợ filter `status`.
- `GET /api/admin/patients/{id}`: Receptionist chỉ nhận `id`, `patient_code`, `full_name`, `date_of_birth`, `gender`, `address`, `contact_phone`, `contact_email` và `user: {phone, email, has_account}`. Accountless trả phone/email null và `has_account=false`.
- `POST /api/admin/patients`: Admin tiếp tục create legacy với `Idempotency-Key`; Receptionist nhận 403 trước khi service tạo hồ sơ.
- `PATCH /api/admin/patients/{id}`: Receptionist chỉ gửi `full_name`, `date_of_birth`, `gender`, `address`, `contact_phone`, `contact_email`. `phone`, `email`, `user`, `user_id`, credential, emergency, clinical, status và ownership fields bị từ chối bằng 422. Contact chỉ ghi vào `patients`; `Users.phone/email` giữ read-only. Contact null/chuỗi rỗng được lưu thành SQL NULL.

Admin legacy DTO và emergency-contact response không bị thay đổi. Doctor/Patient API và JWT/authentication không bị sửa.

## 4. File thay đổi

- [PatientsController.php](../backend/src/Controller/Api/Admin/PatientsController.php) — role-specific DTO, Receptionist PATCH allowlist/validation, detail không load emergency contacts cho Receptionist, reject status filter và create gate 403.
- [ClinicOperationsService.php](../backend/src/Service/ClinicOperationsService.php) — thêm request ID và outcome không chứa PII vào audit metadata của legacy create; không thay đổi replay semantics.
- [ReceptionPatientManagementIntegrationTest.php](../backend/tests/TestCase/Integration/ReceptionPatientManagementIntegrationTest.php) — API tests mới cho DTO, role, PATCH, create gate, Admin idempotency và audit.
- [phase-3-checkpoint-3b-patient-management-technical-design.md](./phase-3-checkpoint-3b-patient-management-technical-design.md) — cập nhật các điểm thiết kế, contract `/api`, staged compatibility và known gap.
- [implementation-roadmap.md](./implementation-roadmap.md) — cập nhật trạng thái 3B.1.
- [phase-3-checkpoint-3b1-backend-patient-api-report.md](./phase-3-checkpoint-3b1-backend-patient-api-report.md) — báo cáo này.

Không sửa Frontend, routes, migration hoặc schema.

## 5. Bằng chứng bảo mật và nghiệp vụ

- **DTO/privacy:** Integration test kiểm tra exact keys của Receptionist DTO với bệnh nhân accountless và linked; kiểm tra không có emergency contacts, lâm sàng, credential, token, avatar hoặc patient status. Admin detail tiếp tục có key `emergency_contacts` như legacy.
- **Account fields:** Linked patient response giữ `user.phone/email/has_account` nguyên trạng sau thay đổi contact fields. Accountless response trả null/null/false.
- **PATCH:** Kiểm tra demographic update, contact update trên linked và accountless, field bị bỏ giữ nguyên, PATCH rỗng/phone/email sai định dạng bị từ chối. Các payload chứa `phone`, `email`, `user`, `user_id`, password, emergency, clinical, status hoặc role trả 422; GET trước/sau xác nhận dữ liệu không đổi.
- **Create:** Receptionist direct POST trả 403. Admin create trả 201, replay cùng key trả cùng patient với 200; payload khác cùng key trả 409.
- **Authorization:** Không JWT trả 401; Patient và Doctor bị từ chối 403 trên Admin patient endpoints.
- **Audit:** Đọc audit rows trên test DB xác nhận view/create/update có actor/action/Patient ID/request ID phù hợp; update chỉ ghi tên field và outcome. Không có raw phone/email/DOB, old/new values hoặc clinical/credential data trong metadata. Update audit nằm trong cùng transaction với mutation.

## 6. Môi trường và an toàn dữ liệu

- Test dùng PHP **8.3.36**, PostgreSQL **16**, `clinic_test` vừa khởi tạo từ `database/setup.sql` và seed demo/synthetic.
- Database chạy trên tmpfs trong Docker network nội bộ mới; source được mount read-only. Không gắn Docker volume. Chỉ chạy PostgreSQL và Backend API; không khởi động worker hoặc scheduler.
- Các container/network tạm được dọn sau khi kiểm thử; không xóa Docker volume.
- Docker stack có sẵn `mcs-verify` được xác định cấu hình `DB_DATABASE=clinic_booking`; stack đó không được dùng hoặc sửa. Không truy cập database `clinic_booking` hay production.
- PHP CLI máy host là 8.2.12 nên không dùng để chạy PHPUnit; kiểm thử chạy trong image PHP 8.3 có sẵn. Không dùng dữ liệu bệnh nhân thật.

## 7. Lệnh kiểm thử và kết quả thực tế

Lệnh PHPUnit trong container Backend của test stack:

```text
php vendor/bin/phpunit \
  tests/TestCase/Integration/ReceptionPatientManagementIntegrationTest.php \
  tests/TestCase/Integration/Phase2PatientIntegrationTest.php \
  --display-warnings --display-skipped
```

Kết quả cuối: **9 tests, 230 assertions, 0 failures, 0 errors, 0 skipped, 0 warnings; exit code 0**. Bao gồm 5 test mới của 3B.1 và 4 Phase 2 patient integration regressions.

PHP 8.3 syntax lint:

```text
php -l backend/src/Controller/Api/Admin/PatientsController.php
php -l backend/src/Service/ClinicOperationsService.php
php -l backend/tests/TestCase/Integration/ReceptionPatientManagementIntegrationTest.php
```

Kết quả: **3/3 PASS**. `git diff --check` trả exit code 0. Kiểm tra whitespace trên các file PHP thay đổi không phát hiện trailing whitespace.

Một số lượt thử ban đầu dùng sai API base `/api/v1` hoặc thiếu biến môi trường Phase 2, nên trả 404/skip; sau khi dùng route prefix thực tế `/api` và cấu hình đúng endpoint, lượt chạy cuối ở trên hoàn tất không skip/warning. Một warning trong test audit do fixture đọc trường không có trong Admin legacy DTO đã được sửa trước lượt cuối.

## 8. Admin legacy create replay — gap chuyển tiếp

Test synthetic xác nhận:

1. Tạo bệnh nhân A.
2. Tạo bệnh nhân B với phone/email trùng A: response lần đầu có `possible_duplicates` chứa A.
3. Replay B với cùng actor/key/payload: response 200 trả cùng patient nhưng `possible_duplicates` là mảng rỗng.

Nguyên nhân source-level: idempotency hiện lưu resource ID/request hash, không lưu response warning snapshot; replay chỉ dựng lại ID. Không thay đổi logic này trong 3B.1 theo giới hạn phạm vi. Đưa vào 3B.2 và yêu cầu lưu snapshot như mục thiết kế; đây là **FAIL của hành vi replay cảnh báo mục tiêu 3B.2**, không phải lỗi test hoặc create bị trùng trong 3B.1.

## 9. Migration impact và phần chưa xác minh

- Không tạo/sửa migration, cột, bảng, index hoặc constraint. Schema hiện tại đã có `contact_phone`, `contact_email`, nullable `user_id`, `patient_code`, audit và idempotency structures.
- `database/setup.sql` và migrations chỉ được áp dụng trên database `clinic_test` mới, disposable; không chạy trên database có sẵn.
- Chưa xác minh POST search, matching normalization runtime, review token, candidate completeness, race/concurrency, stale candidate, warning snapshot implementation, Frontend/browser E2E hoặc toàn bộ PHPUnit suite. Đây là công việc 3B.2 trở đi.
- GET search của Receptionist còn là compatibility bridge tạm; query string có thể mang PII. Không có Reception Patient UI mới được triển khai. Chuyển sang POST trong 3B.2 và xác minh access-log redaction theo thiết kế.

## 10. Kết luận và cổng tiếp theo

**3B.1 — PASS trong phạm vi Backend API cơ bản và bằng chứng nêu trên.** Không có acceptance failure trong các test 3B.1 hoặc Phase 2 regression. Gap `possible_duplicates` replay được ghi nhận, không sửa và thuộc 3B.2.

Không triển khai 3B.2, Reception Patient List/Detail UI, Create/Edit UI hay 3B.5 trong lượt này. Dừng tại đây và chờ người dùng xem xét, nghiệm thu rõ ràng trước khi tiếp tục.
