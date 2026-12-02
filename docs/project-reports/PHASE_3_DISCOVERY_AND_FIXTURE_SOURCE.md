# Phase 3 — discovery và fixture source

Trạng thái: **SOURCE INCOMPLETE**, không chuyển sang SOURCE REVIEW. Không thực thi fixture SQL,
Docker/build, PostgreSQL, API hay Browser E2E; không đọc `.env` hoặc thay đổi dữ liệu. Global
setup [preflight.js](../../infrastructure/phase3-synthetic/browser-e2e/preflight.js) vẫn chặn
vô điều kiện; không có runtime approval trong lượt này.

## Discovery: chẩn đoán có giới hạn thời gian

Môi trường source dùng Node `v24.18.1`, Playwright `1.52.0`. Probe tạm tại session workspace chỉ
ghi mốc module, I/O và loader channel, không ghi nội dung file hoặc biến môi trường; mỗi lần
dừng sau 12 giây. Kết quả:

| Bước | Kết quả thực tế |
|---|---|
| Import trực tiếp config, fixture, preflight và reporter | Hoàn tất trong 821 ms; không khởi động DB/API/browser. |
| Syntax hai spec | Hoàn tất trong 182 ms. |
| `playwright test --list` mặc định, lần trace cuối | `module.register` bắt đầu 732 ms và trả về 973 ms; message `setSingleTSConfig` hoàn tất 1009 ms, `addToCompilationCache` hoàn tất 1010 ms; sau đó treo tới deadline, tổng 12.869 s, exit 124. |
| Điểm cuối đã xác định | Trong `playwright/lib/common/configLoader.js`, sau `configureESMLoader()` và trước khi config được tải xong; nhánh tiếp theo là `loadUserConfig()` → `requireOrImport()` → dynamic import config. Chưa quan sát được việc đọc config/spec hoặc quét thư mục trong lượt trace mặc định. |
| Đối chứng native ESM | Thiết lập `PW_DISABLE_TS_ESM=1` trong shell cho **riêng lệnh discovery**, không đổi source global setup; chín test trong hai spec được liệt kê, exit 0. Ba lần độc lập: 796, 783, 722 ms. |

Điều này khoanh vùng vấn đề ở đường loader/transform ESM của Playwright 1.52 trên Node 24 trong
môi trường này; **chưa xác định được nguyên nhân sâu hơn trong Node/Playwright**, không chứng minh
đó là lỗi của spec hay một dependency cụ thể, và chưa sửa được gốc. Runner image dự kiến dùng
Node 20 nhưng không có Node 20 cục bộ để kiểm chứng; không build image hay cài runtime mới.
Biến đối chứng tắt transform loader TypeScript của Playwright, không tắt global setup. `--list`
theo thiết kế chỉ liệt kê, không chạy setup/test; **không sử dụng đối chứng này làm gate runtime**.

## Nhóm 1: B-01 / B-02

[reception.spec.js](../../infrastructure/phase3-synthetic/browser-e2e/reception.spec.js) dùng
fixture operator theo case, không truy cập PostgreSQL:

- B-01: yêu cầu patient search synthetic riêng; review POST 200, danh sách rỗng, UI báo rỗng,
  hai xác nhận riêng; create 201, response đúng name/email, ID mới, mã patient và không có account;
  UI thông báo thành công. Operator vẫn phải xác minh bằng read-only rằng chỉ có một patient mới
  và `user_id IS NULL`.
- B-02: yêu cầu patient với tên và DOB synthetic khớp; review POST 200, response chứa đúng ID,
  tên và lý do `name_dob`, UI hiển thị candidate/lý do và nút tạo còn disabled. Điều này không chứng
  minh DB không bị sửa/merge; operator cần đối chiếu trước/sau.

Hai case đã được tăng cường ở mức source, **chưa chứng minh hoàn thiện**: fixture, network safety,
browser selectors và kết quả DB chưa được kiểm chứng runtime, `crypto.randomUUID()` trên HTTP
non-secure context còn rủi ro. Không thay browser security để làm test chạy.

## Nhóm 2–4: trạng thái còn lại

| Nhóm | Preconditions dự kiến | Expected state cần review/đối chiếu |
|---|---|---|
| B-03/B-04 | Doctor, schedule, patient, confirmed appointment riêng; thời gian clinic +5/−25 phút và policy late-arrival đúng. | 201 check-in đúng doctor/room; 409 rồi 202 chỉ là recommendation, không check-in. Xác minh appointment/check-in/queue read-only. Clock và rollover chưa được kiểm chứng. |
| B-05/B-06/B-07 | Patient/doctor/schedule riêng; queue ngày test, không có writer khác. | 201 walk-in, replay 200 cùng ID; call/skip/readmission/withdraw; stale UI khóa thao tác. Phải đối chiếu DB, events và toàn bộ đường ghi. Mock route không chứng minh isolation. |
| B-08/B-09 | Hai doctor riêng; B-08 patient walk-in, B-09 hai patient users và record published/confirmed riêng. | Doctor khác 403, doctor đúng 201; owner/role theo policy. Đối chiếu queue/encounter và record ownership; test status đơn lẻ chưa bao phủ mọi IDOR. |

Không tuyên bố bất kỳ B-01–B-09 PASS; 0 case được nghiệm thu hoàn chỉnh, 2 case đã được tăng
cường ở source, 7 case còn cần assertion/fixture review ngoài gate chung.

## SQL fixture review-only

[operator-fixture-draft.sql](../../infrastructure/phase3-synthetic/browser-e2e/operator-fixture-draft.sql)
là bản phác thảo DML cho toàn bộ case: marker tách case theo run ID; users synthetic, specialty,
doctors, schedules, patients, appointment cho B-03/B-04/B-09 và medical record B-09. Check-in,
queue, transitions và encounters được dự kiến tạo bởi UI/API khi test, không seed trực tiếp.
Các bảng INSERT dự kiến chỉ gồm `users`, `specialties`, `doctors`, `doctor_schedules`,
`patients`, `appointments`, `medical_records`. `legacy_imported` trên record mới là FALSE.

File **không sẵn sàng thực thi**: transaction mở đầu chứa `RAISE EXCEPTION` cố ý, khiến các
lệnh tiếp theo không thể ghi trong transaction đó kể cả khi client tiếp tục sau lỗi. Placeholder
`$1..$3` không phải cơ chế provisioning. Không loại chốt này để chạy.

Các thiếu sót chặn source review:

1. Chưa có cơ chế kiểm chứng DB name/OID/system identifier/host/port/role, approval và deployment
   độc lập trước BEGIN/ghi; chưa kiểm tra invalid run ID, case, bcrypt, marker tồn tại hoặc phạm vi
   ID, chưa có cách chuyển tham số bí mật được review.
2. Chưa có kiểm tra số dòng/quan hệ expected bắt buộc, mapping đầu ra hoàn chỉnh cho adapter,
   xử lý rollback/unknown COMMIT và quy trình operator xác nhận không writer. Statement trả về ID
   chỉ là bản nháp, không được xem là fixture đã xác thực.
3. Chưa review schema thực/permissions/effective trigger; v17 appointment overlap/capacity dùng
   advisory lock, v23 FK schedule-doctor, record confirmed immutable và audit/event append-only;
   sequences vẫn tiến khi rollback. Các FK/cascade, role, trigger bổ sung và API writes cần review
   trên source và deployment trước khi xem là đầy đủ. Không cấp quyền DDL, admin DB hoặc bypass.
4. Chưa có SQL parser PostgreSQL cục bộ; kiểm tra tĩnh chỉ xem token, insert table list và guard,
   **không chứng minh cú pháp, thứ tự CTE, FK, quyền, atomicity hay business semantics**. Mỗi case
   và các mốc thời gian phải được reviewer xác nhận.

## Kết quả kiểm tra

- Bộ offline adapter, reporter, guard và SQL static: 13/13 PASS; test SQL chỉ xác định source
  shape và chốt từ chối, không thực thi SQL.
- JavaScript syntax và ESLint tập trung PASS.
- Discovery: mặc định BLOCKED; đối chứng native ESM liệt kê 9 test ba lần, không phải Browser PASS.
- `git diff --check` chỉ kiểm tra tracked; file untracked được kiểm tra whitespace riêng.
- DB/API/frontend identity, network isolation, approval, no-writer, SQL/fixture, transaction
  atomicity, Docker image và Browser E2E đều **NOT VERIFIED**; global setup tiếp tục BLOCKED.
