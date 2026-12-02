# Phase 3 — Checkpoint 3B: Patient Management Technical Design

**Ngày cập nhật:** 2026-11-05  
**Trạng thái:** 3B.1 Backend Patient API cơ bản và 3B.2 Duplicate Detection & Concurrency đã triển khai, kiểm thử kỹ thuật PASS trong phạm vi báo cáo tương ứng; cả hai đang chờ người dùng nghiệm thu. 3B.3–3B.5 chưa triển khai; không xem Checkpoint 3B tổng thể là hoàn tất. Xem [3B.1 Backend Verification Report](./phase-3-checkpoint-3b1-backend-patient-api-report.md) và [3B.2 Verification Report](./phase-3-checkpoint-3b2-duplicate-detection-report.md).
**Phạm vi:** Tìm kiếm, đối chiếu, xem, tạo và chỉnh sửa dữ liệu hành chính bệnh nhân trong Reception portal. Không bao gồm thanh toán, AI/chatbot, account verification hoặc Checkpoint 3C–3F.

## 1. Tài liệu và thẩm quyền chính sách

Đã đối chiếu:

- Báo cáo phân tích hiện trạng Checkpoint 3B trong cuộc trao đổi.
- [Phase 3 Reception & Clinic Operations Audit](./phase-3-reception-clinic-operations-audit.md).
- Báo cáo [Phase 2 Verification](./phase-2-patient-management-report.md).
- [Checkpoint 2 Backend API Report](./phase-3-checkpoint-2-backend-api-report.md) và [Checkpoint 2 Final Verification Report](./phase-3-checkpoint-2-supplementary-implementation-report.md).
- [Feature Inventory](./feature-inventory.md) và [Implementation Roadmap](./implementation-roadmap.md).
- Các quyết định Checkpoint 3B người dùng cung cấp trong cuộc trao đổi ngày 2026-11-05.

Không tìm thấy tài liệu độc lập có tên `PHASE 3 — BUSINESS POLICY & TECHNICAL DECISIONS` trong thư mục tài liệu hiện có. Các quyết định được người dùng nêu trực tiếp trong hội thoại là nguồn chuẩn của thiết kế này. Verification Report chỉ là bằng chứng cho phạm vi đã chạy trước đó; không phải bằng chứng rằng các thiết kế dưới đây đã được triển khai hoặc kiểm thử.

### Các chính sách nghiệp vụ đã chốt — giữ nguyên

1. Tìm kiếm trước khi tạo; họ tên và ngày sinh là thông tin xác minh chính; mã bệnh nhân, số điện thoại và email là thông tin bổ sung. Không xác định chỉ bằng tên/số điện thoại, không tự chọn/gộp. Với trẻ em/người đại diện, xác minh bệnh nhân, người đại diện và quan hệ.
2. Receptionist đọc/sửa `contact_phone`, `contact_email`; đọc nhưng không sửa `Users.phone`, `Users.email`. Hai nhóm phải tách biệt. Không serialize User entity hoặc trả credential.
3. Receptionist không xem emergency contacts, bệnh sử, dị ứng, chẩn đoán, ghi chú lâm sàng, đơn thuốc hoặc kết quả xét nghiệm.
4. Đối chiếu trước tạo; không tự gộp; số điện thoại trùng không chứng minh cùng người; dùng `Idempotency-Key`; backend kiểm tra lại ứng viên khi tạo đồng thời; giữ `possible_duplicates` sau tạo.
5. Trạng thái hồ sơ khác trạng thái tài khoản. Không mặc định accountless profile là active; bỏ filter active/inactive khỏi Receptionist nếu chưa có profile status; không tự thêm migration.

## 2. Hiện trạng xác nhận từ mã/schema và verification

- `GET /api/admin/patients` có search/filter/pagination; controller cho phép `admin` và `receptionist`. Search gồm tên, patient code, liên hệ của Patient/User và exact DOB nếu chuỗi ở dạng `YYYY-MM-DD`.
- `POST /api/admin/patients` tạo profile accountless, yêu cầu `Idempotency-Key`, dùng idempotency service và trả `possible_duplicates` sau khi tạo.
- `GET /api/admin/patients/{id}` trả thông tin hành chính, User phone/email và emergency contacts.
- `PATCH /api/admin/patients/{id}` hiện cho phép demographic updates và `phone`; trường `phone` cập nhật `Users.phone`, còn `contact_phone`/`contact_email` chưa được cập nhật.
- Serializer list/detail hiện không trả `contact_phone`/`contact_email`; accountless patient vì thế không thể xem contact đã lưu qua response. Serializer hiện dựng user email/phone riêng, không dùng entity serialize trực tiếp.
- `status` hiện tại dựa vào `Users.is_active`, không phải trạng thái hồ sơ. Accountless record dễ bị biểu diễn sai hoặc lọc khỏi danh sách.
- Schema v23 đã cho phép `patients.user_id` null, có `contact_phone`, `contact_email`, và các index chuẩn hóa tên, DOB, contact phone/email. Không thấy yêu cầu schema mới cho thiết kế này.
- Phase 2 report ghi nhận directory Admin/Receptionist, pagination, search, authorization và loại clinical history/allergies khỏi directory response đã được kiểm thử trên synthetic DB. Báo cáo này không xác nhận API/UI mới trong 3B.

## 3. Kiến trúc và phạm vi Checkpoint 3B

- Giữ Reception portal `/reception` và `ReceptionLayout`; thêm trang `/reception/patients` dưới guard Receptionist hiện có.
- **Admin tiếp tục dùng GET** directory hiện hữu. **Receptionist dùng POST** search API mới, để tránh đưa PII vào query string/access log.
- Hai đường search dùng chung service/repository logic, parameterized filters, normalization và serializer allowlist; authorization và DTO được kiểm tra riêng cho từng endpoint/role.
- 3B.2 đã triển khai `POST /admin/patients/search` cho Receptionist; Admin tiếp tục dùng GET. Hai endpoint gọi chung search service, nhưng authorization và DTO được kiểm tra riêng. POST search chỉ đọc, có validation và không ghi request body/PII vào audit metadata.
- CRUD hiện hữu có thể được giữ ở `/admin/patients` để tương thích Admin. Khi gọi bởi Receptionist, GET detail/create/PATCH phải dùng response DTO và field allowlist theo policy. Tách route rõ hơn chỉ khi cần để tránh permission coupling; không thay đổi role/JWT.
- Không dùng Doctor Patients, Patient clinical profile hay MedicalRecords API trong Reception UI.
- Chia làm các phần nghiệm thu độc lập: **3B.1 backend API cơ bản → 3B.2 duplicate detection/concurrency → 3B.3 list/detail UI → 3B.4 create/edit UI → 3B.5 integration & acceptance**. Mỗi phần dừng chờ nghiệm thu rõ ràng trước khi bắt đầu phần sau.
- 3B.2 đã bổ sung review-token/candidate concurrency protocol và cho phép Receptionist create chỉ sau khi backend kiểm tra token, attestation và candidate set trong transaction. Điều này không đồng nghĩa UI Reception đã hoàn tất hoặc full intake flow được nghiệm thu.

## 4. API contract đề xuất

API routes hiện mount dưới `/api` theo CakePHP `Api` prefix; các route bên dưới được viết relative với API base. Tất cả endpoint yêu cầu JWT. Backend authorization bắt buộc; frontend guard chỉ bổ trợ UX.

### 4.1 Admin legacy search — giữ GET

`GET /admin/patients?search=&gender=&status=&page=&page_size=`

- Admin tiếp tục dùng GET và contract hiện có để bảo đảm tương thích.
- Giữ filter `status` hiện tại chỉ cho legacy Admin UI; phải mô tả đúng đó là trạng thái tài khoản, không phải trạng thái hồ sơ.
- Không dùng endpoint GET này từ Reception UI và không ghi nhận đây là API tìm kiếm Reception mới.
- Không sửa query/response hiện hữu theo cách phá consumers; thay đổi additive và có regression tests.

### 4.2 Receptionist search / duplicate preflight — một POST endpoint

`POST /admin/patients/search`

Đây là endpoint tìm kiếm/đối chiếu duy nhất cho Receptionist; kết quả dùng trong duplicate review, tránh thêm endpoint `/duplicate-check` trùng logic. Endpoint chỉ đọc Patient data; nó không tạo, sửa hay thay đổi hồ sơ. Nếu endpoint resource route hiện tại làm xung đột với `{id}`, khai báo static route rõ ràng trước dynamic route và kiểm thử route resolution.

Request:

```json
{
  "query": "Synthetic Example",
  "full_name": "Synthetic Example",
  "patient_code": "PT-00000041",
  "date_of_birth": "1990-04-12",
  "contact_phone": "+84 900 000 001",
  "contact_email": "example@example.invalid",
  "gender": "other",
  "page": 1,
  "limit": 25
}
```

Contract:

- `query`: tìm kiếm tự do theo tên, mã và thông tin liên hệ; chỉ dùng để tra cứu thông thường, không bao giờ được hiểu ngầm là họ tên xác minh.
- `full_name`: họ tên đầy đủ, tiêu chí xác minh danh tính riêng biệt. Có thể dùng tra cứu chính xác nhưng không cấp review token nếu thiếu ngày sinh.
- `date_of_birth`: ngày sinh chính xác dạng `YYYY-MM-DD`. Một mình trường này không đủ để cấp review token.
- `patient_code`: tùy chọn, exact match sau trim và canonicalization chữ hoa/thường; không yêu cầu người bệnh phải cung cấp mã.
- `contact_phone`, `contact_email`: identifier bổ sung tùy chọn. Chuẩn hóa phone bằng cách loại dấu phân cách, giữ nguyên mã quốc gia và không tự suy diễn chuyển đổi đầu số; email trim và case-normalization. Không dùng số điện thoại người đại diện để định danh bệnh nhân.
- `gender`: optional filter theo enum đã có.
- `page`: optional positive integer, default `1`.
- `limit`: optional positive integer, default `25`, maximum `100`.
- Ít nhất một tiêu chí tra cứu phải có; không cho phép tải toàn bộ directory qua POST search không điều kiện.
- Generic `query` được so khớp theo contains literal trên các trường tra cứu được phép; `%` và `_` được escape, SQL luôn parameterized. Các structured identifiers được kết hợp bằng OR; nếu có `gender`, áp dụng như AND filter trên candidate set.
- Trong identity-review mode, họ tên chính xác đã chuẩn hóa và DOB chính xác được kết hợp bằng AND; mã/phone/email là candidate signal bổ sung và được kết hợp bằng OR với cặp name+DOB. Không có tổ hợp nào tự xác nhận identity.
- Chỉ cấp `review_token` khi request có cả `full_name` hợp lệ và `date_of_birth`; `query` không thay thế `full_name`. Generic search không cấp token tạo hồ sơ.
- Chuẩn hóa `full_name`: Unicode NFC, trim/collapse whitespace, Unicode case-fold; dấu tiếng Việt được chuẩn hóa về dạng Unicode chuẩn nhưng không bị xóa. Không áp dụng gần đúng hoặc uniqueness. Nếu muốn match cả tên có/không dấu, phải đánh giá index/schema và false-positive trước, báo cáo và chờ phê duyệt.
- Search results không bao giờ tự chọn hoặc xác nhận một patient. Kết quả chỉ là candidates cho nhân viên đối chiếu.

Response:

```json
{
  "patients": [
    {
      "id": 41,
      "patient_code": "PT-00000041",
      "full_name": "Synthetic Example",
      "date_of_birth": "1990-04-12",
      "gender": "other",
      "address": "Synthetic address",
      "contact_phone": "+84 900 000 001",
      "contact_email": "example@example.invalid",
      "user": {
        "phone": null,
        "email": null,
        "has_account": false
      },
      "match_reasons": ["name_dob"]
    }
  ],
  "pagination": { "page": 1, "limit": 25, "total": 1, "pages": 1 },
  "review_token": "<opaque-short-lived-token>",
  "review_token_expires_at": "2026-11-05T15:50:00+07:00"
}
```

- `user` là allowlisted projection; `has_account` chỉ phản ánh User association thực tế. Accountless trả phone/email null và `has_account: false`; không suy diễn từ contact values.
- Không trả `status` như patient state. Không có emergency contacts, clinical fields, password/hash, role internals, token/refresh token, secret hoặc credentials.
- `review_token` chỉ có trong review-mode đủ điều kiện; generic search không cấp token tạo hồ sơ. Token không chứa PII thô.
- `match_reasons` chỉ là gợi ý giải thích match (ví dụ `name_dob`, `patient_code`, `contact_phone`, `contact_email`), không phải kết luận identity.
- `total/pages` phản ánh toàn bộ candidate set do Backend xác định khi cấp token. UI gửi `reviewed_candidate_ids`; Backend yêu cầu danh sách đã xác nhận khớp chính xác toàn bộ ID set được token bảo vệ, không tin cờ `all_candidates_reviewed` do client tự khai. Không cho phép bỏ qua trang hoặc chỉ xác nhận trang hiện tại.

### 4.3 Chi tiết

`GET /admin/patients/{id}`

- Giữ endpoint hiện có; authorization cho admin/receptionist được kiểm tra tại backend.
- Receptionist DTO allowlist: `id`, `patient_code`, `full_name`, `date_of_birth`, `gender`, `address`, `contact_phone`, `contact_email`, `user: {phone, email, has_account}`.
- Không trả emergency contacts hoặc bất kỳ clinical data nào cho Receptionist.
- Admin giữ legacy response cần thiết, gồm emergency contacts nếu Admin consumer hiện dùng; role-specific serialization không được làm mất tương thích.
- Với `user_id` không liên kết: account phone/email null, `has_account: false`; UI hiển thị “Chưa có tài khoản”.

### 4.4 Tạo hồ sơ

`POST /admin/patients` + `Idempotency-Key`

- 3B.1 giữ API create legacy cho Admin; không tự triển khai review token/advisory locks trong phần này. Cho đến khi 3B.2 được nghiệm thu, Receptionist gọi trực tiếp endpoint create phải nhận `403`; không dựa riêng vào việc ẩn/khóa nút create ở frontend.
- Sau khi 3B.2 được nghiệm thu, Reception create mới được bật; body bắt buộc có review token do POST search cấp, tất cả candidate ID đã xem/xác nhận, identity attestation và các trường hành chính.
- Backend 3B.2 xác thực token/actor/criteria/candidate set, kiểm tra lại candidates trong transaction sau khi đồng bộ các identifier lock, rồi mới insert.
- Cùng actor + operation + key + payload hash replay trả cùng patient và `possible_duplicates`, không insert lần nữa; cùng key khác payload trả `409`.
- Response có `warning_snapshot_available`: `true` khi snapshot từ lần tạo đầu được lưu (kể cả snapshot rỗng); `false` cho lịch sử trước v25 có `result_snapshot IS NULL`. Với `false`, trả `possible_duplicates: []` nhưng tuyệt đối không tính lại cảnh báo để thay thế snapshot lịch sử.
- Thành công mới trả `201`; replay trả `200`. Luôn giữ `possible_duplicates` là warning, không gộp/auto-select.
- Nếu candidate set thay đổi kể từ search, rollback và `409 DUPLICATE_REVIEW_REQUIRED`; UI buộc tìm và review lại, sau đó dùng idempotency key mới cho payload mới.
- Với trẻ em/người đại diện, request cần attestation xác minh bệnh nhân, người đại diện và mối quan hệ. Không lưu tên, giấy tờ, phone/email người đại diện; chỉ lưu cờ xác nhận cần thiết trong audit.

Ví dụ create body (đặt `Idempotency-Key` trong request header):

```json
{
  "full_name": "Synthetic Example",
  "date_of_birth": "1990-04-12",
  "gender": "other",
  "address": "Synthetic address",
  "contact_phone": "+84 900 000 001",
  "contact_email": "example@example.invalid",
  "review_criteria": {
    "full_name": "Synthetic Example",
    "date_of_birth": "1990-04-12",
    "gender": "other",
    "contact_phone": "+84 900 000 001",
    "contact_email": "example@example.invalid"
  },
  "review_token": "<opaque-short-lived-token>",
  "reviewed_candidate_ids": [17],
  "identity_verification": {
    "patient_identity_confirmed": true,
    "representative": {
      "identity_confirmed": true,
      "relationship_confirmed": true
    }
  }
}
```

### 4.5 Chỉnh sửa

`PATCH /admin/patients/{id}`

- Receptionist được cập nhật demographic fields trong scope 3B (`full_name`, `date_of_birth`, `gender`, `address`) và liên hệ hành chính `contact_phone`, `contact_email`.
- Trong nhóm phone/email, Receptionist chỉ sửa `contact_phone` và `contact_email`. `Users.phone`/`Users.email` là read-only.
- Gửi `phone`, `email`, `user`, `user_id`, credential/auth fields, emergency contacts, clinical fields, profile/account status hay ownership fields phải trả `422`; không strip-and-save, không ghi vào Users.
- Với Receptionist, `null` hoặc chuỗi rỗng xóa `contact_phone`/`contact_email`; field bị bỏ giữ nguyên. Các demographic field được xóa chỉ theo nullability đã xác nhận của schema. PATCH phải có ít nhất một field được phép.
- Update contact giống nhau cho linked và accountless records, chỉ ghi bảng `patients`.
- Admin behavior legacy `phone` được giữ riêng để không phá Admin UI hiện tại; API role-specific allowlist và test phải chứng minh Receptionist không đi vào nhánh cập nhật Users.

### 4.6 Errors

| HTTP | Ý nghĩa |
|---|---|
| 401 | JWT thiếu/hết hạn; giữ cơ chế refresh hiện có. |
| 403 | Role không được phép cho endpoint/action. |
| 404 | Patient không tồn tại. |
| 409 | Idempotency key dùng lại với payload khác hoặc candidate set thay đổi, cần review lại. |
| 422 | Search/create/update validation, token không hợp lệ/hết hạn, thiếu identity attestation hoặc field không được phép. |

Error body không echo token hoặc PII thô; conflict candidates chỉ gồm field hành chính tối thiểu.

## 5. DTO, authorization và validation

### Allowlist dữ liệu Receptionist

**Được xem:** `id`, `patient_code`, `full_name`, `date_of_birth`, `gender`, `address`, `contact_phone`, `contact_email`, `Users.phone`, `Users.email` và `has_account` projection. UI chi tiết phải tách:

- “Thông tin liên hệ hành chính” — `contact_phone`, `contact_email`, được sửa.
- “Tài khoản đăng nhập (chỉ xem)” — `Users.phone`, `Users.email`; accountless hiển thị “Chưa có tài khoản”.

Không trộn hai nhóm; không tự copy giá trị từ nhóm này sang nhóm kia.

**Không được xem:** emergency contacts; medical history; allergies; diagnoses; clinician notes; prescriptions; lab results; medical images; Encounter notes; bất kỳ field lâm sàng bổ sung nào.

Không bao giờ trả password/password hash, refresh/access token, secret, credential hoặc toàn bộ User entity.

### Authorization

- JWT vẫn bắt buộc; không đổi AuthContext, refresh session, role hay backend authorization model.
- Admin tiếp tục GET legacy API. Receptionist dùng POST search; kiểm tra role riêng ở từng endpoint.
- Admin giữ CRUD legacy theo API policy hiện tại; Receptionist là quyền mục tiêu sau khi hoàn tất 3B.2, với role-specific allowlist. Trong 3B.1, Receptionist create bị khóa ở Backend (403) cho đến khi review gate được nghiệm thu. Patient/Doctor không được dùng admin patient endpoints; Doctor scope tiếp tục ở `/doctor/patients`.
- Receptionist không được đổi `Users.phone/email` qua PATCH dù các field đó xuất hiện trong payload.
- Test unauthorized 401, wrong-role 403 và ID tồn tại nhưng không được scope nếu có endpoint tương ứng.

### Validation

- `full_name`: trim, bắt buộc, tối đa 150 ký tự.
- `date_of_birth`: `YYYY-MM-DD`, ngày hợp lệ và không ở tương lai; là primary identity criterion của create review. Không tự tạo ngoại lệ cho DOB không biết.
- `patient_code`: optional; search exact match sau trim/canonicalization; không thêm unique constraint.
- `gender`: enum hiện có; address tối đa 255 ký tự.
- Contact phone/email optional; normalize trước candidate matching; validate format/length nhất quán ở create/update.
- Receptionist PATCH chỉ nhận key allowlist; key tài khoản/lâm sàng hoặc key không hỗ trợ bị từ chối toàn request bằng `422`, không strip-and-save. Contact rỗng/null được chuẩn hóa thành SQL `NULL`.
- `page` là số nguyên ≥ 1; `limit` 1–100, default 25; `query` có giới hạn độ dài; empty search bị từ chối.
- SQL phải parameterized; wildcard semantics `%`/`_` được escape hoặc xác định rõ.
- POST search không mutate Patient; idempotency key chỉ áp dụng create.
- Không có Reception filter active/inactive; không suy patient state từ User state.

## 6. Duplicate detection, review token, concurrency và idempotency

### Search và candidate logic

- POST `/admin/patients/search` dùng cùng service với Admin GET. `query` là free-text, còn `full_name` là input identity-review riêng. Identity-review candidates khớp `(normalized full_name AND exact DOB) OR exact patient_code OR normalized contact_phone OR normalized contact_email`; generic query/structured identifiers cũng dùng OR, còn gender là AND filter. Không có match tự động chứng minh hai record là một người.
- Matching phone strip dấu phân cách nhưng giữ country code; email trim/lowercase; full_name Unicode NFC, whitespace collapse, case-fold và giữ dấu tiếng Việt. Wildcard `%`/`_` trong generic query được escape; mọi SQL phải parameterized. Không áp uniqueness. Chuẩn hóa phải dùng cùng helper trong Admin GET, Reception POST, duplicate matching và recheck. Nếu cần extension/index/schema change để bảo đảm parity, báo cáo và chờ phê duyệt.
- Generic search trả danh sách phân trang, không auto-select. Chỉ `full_name` + `date_of_birth` hợp lệ mới phát review token; `query` không thể thay thế `full_name`.
- `patient_code` không bắt buộc người bệnh cung cấp và không được dùng làm căn cứ để đổi hoặc gộp hồ sơ.
- Không tạo endpoint duplicate-check riêng trong thiết kế này: POST search là cùng API cho search/preflight; create reuses service matcher để recheck.

### Review token

- Token opaque, ngắn hạn, ký bằng key-purpose riêng được dẫn xuất an toàn; gắn actor, normalized criteria hash, toàn bộ candidate ID set, thời hạn và phiên bản contract. Không chứa PII raw.
- Backend xác định đầy đủ candidate set lúc cấp token. Create xác thực actor/expiry/signature, criteria hash và identity attestation; client gửi `reviewed_candidate_ids`, Backend so sánh chính xác danh sách này với toàn bộ ID set được token bảo vệ. Cờ `all_candidates_reviewed` không phải bằng chứng và không được dùng để bỏ qua so sánh.
- UI phải duyệt tất cả trang. Candidate set thay đổi trước create dẫn tới `409 DUPLICATE_REVIEW_REQUIRED`, không insert; yêu cầu search/review mới.
- Không cắt bớt candidate set để vừa token. Tập candidate lớn hơn 100 hồ sơ bị từ chối bằng `422`; không tạo token bao phủ tập không đầy đủ.
- Không lưu representative PII; chỉ audit các cờ xác nhận identity/relationship.

### Concurrent create

- Idempotency table hiện có bảo vệ replay cùng actor/operation/key và payload hash; nó không ngăn hai nhân viên dùng hai key khác nhau.
- 3B.2 dùng PostgreSQL transaction advisory locks theo HMAC fingerprints đã chuẩn hóa, khóa theo thứ tự ổn định. Sau khi lock, backend re-runs matcher và so toàn bộ candidate IDs cùng candidate fingerprints hiện tại với token.
- Candidate mới hoặc stale token → rollback, `409`, không tạo; buộc search/review lại.
- Không thêm unique constraint cho phone/email hoặc tên+DOB vì dữ liệu có thể dùng chung hoặc hai người khác nhau; candidates là cảnh báo, không phải hard uniqueness.
- Race test hai receptionist/two keys phải chứng minh không có âm thầm tạo duplicate khi candidate thay đổi; replay cùng key tạo tối đa một record.
- Lần tạo đầu tiên lưu snapshot `possible_duplicates` cùng kết quả idempotency. Cùng actor + operation + key + payload hash replay trả cùng patient và cùng warning snapshot, không insert Patient mới và không ghi create audit lần hai. Cùng key với payload khác trả `409`. Muốn cảnh báo mới phải search/review lại; replay không tính lại hoặc thay đổi warning ngầm.

## 7. Audit log và bảo vệ PII

Tái sử dụng `AuditLogger`/`audit_logs`; không tạo bảng mới.

| Action | Metadata tối thiểu |
|---|---|
| Admin GET list / Reception POST search | actor, request ID, page/count/outcome; không lưu query, DOB, phone, email hoặc request body. |
| View detail | actor, Patient ID, request ID, result. |
| Create | actor, Patient ID, request ID, source, candidate count và identity/representative attestation flags. |
| Update | actor, Patient ID, request ID, tên field đã đổi; không lưu old/new values. |

- Không ghi phone/email/DOB raw trong audit metadata.
- POST search body chứa PII không được ghi vào application request logs, exception logs, tracing payload capture hoặc reverse proxy body logs. Bổ sung/kiểm chứng redaction config trước khi bật endpoint; nếu log middleware không thể redaction, không log body.
- GET Admin legacy query có thể chứa PII; bảo đảm query string được redact trong access logs hoặc migrate Admin sau khi được duyệt riêng. Không log query string trong audit.
- Không ghi token, JWT, refresh token, secret, credentials hoặc clinical data vào log/audit.
- Audit event create/update cùng transaction với mutation. Đọc có thể audit sau khi xác định resource; log failure không được biến response thành success-shaped fallback.

## 8. Migration impact và tương thích ngược

### Migration impact

- Schema v22 tạo `patient_code` dạng generated column và unique index; schema v23 đã có nullable `user_id`, `contact_phone`, `contact_email`, normalized indexes, idempotency và audit infrastructure. Tìm chính xác theo `patient_code` không cần thêm index hoặc constraint.
- 3B.2 phát hiện idempotency schema chưa lưu warning snapshot; sau khi được người dùng phê duyệt, bổ sung migration v25 với cột nullable `result_snapshot JSONB` trên `clinic_operation_idempotency`. Snapshot được ghi cùng transaction với create và kết quả idempotency. Không thêm unique constraint, profile status, bảng review token hay lưu PII đại diện.
- Các bản ghi idempotency lịch sử có `result_snapshot = NULL`; giữ hành vi tương thích đã chọn: replay legacy trả snapshot cảnh báo rỗng, không tính lại candidates. Migration đã được áp dụng và xác minh trên PostgreSQL disposable; không chạy trên `clinic_booking`/production.
- Search và migration được kiểm thử trên synthetic database. Không bổ sung index/unique constraint; không thay đổi Doctor/Patient/Phase 1 contracts.

### Tương thích

- **Admin:** giữ `GET /admin/patients` và query/response hiện có; giữ legacy account-derived `status`/`phone` behavior chỉ trong Admin compatibility path. POST search riêng cho Receptionist. Dùng chung service logic, nhưng authorization/DTO khác.
- **Receptionist:** dùng POST search body; GET legacy không được cấp quyền cho Receptionist. Detail DTO tách account phone/email read-only khỏi contact fields; không emergency/clinical. PATCH không sửa Users.
- **Doctor:** giữ Doctor scoped patient endpoints và clinical workflow, không đổi.
- **Patient:** giữ Phase 2 self profile/history/allergy/encounter contracts và ownership rules.
- **Phase 1:** không đổi booking, appointment, idempotency hoặc notification behaviors.
- **Phase 2:** giữ các behavior đã verified; additive DTO fields không xóa/đổi Admin fields. Giữ test directory/pagination/search/role regressions.
- Các API/behaviors 3B.1 và 3B.2 là implementation đã có test evidence trong báo cáo tương ứng; 3B.3–3B.5 vẫn là thiết kế, chưa triển khai.

## 9. File dự kiến thay đổi theo phần

### 3B.1 — Backend Patient API cơ bản

- `backend/src/Controller/Api/Admin/PatientsController.php` — response DTO allowlist, contact fields, role-specific GET/PATCH behavior, Receptionist create 403, không sửa User fields bởi Receptionist.
- `backend/src/Service/ClinicOperationsService.php` — giữ Admin legacy create; thêm request ID/outcome không chứa PII vào audit metadata, không thay đổi replay payload semantics thuộc 3B.2.
- `backend/tests/TestCase/Integration/ReceptionPatientManagementIntegrationTest.php` (mới) — basic API, allowlists, auth, update semantics, audit.
- `backend/tests/TestCase/Integration/Phase2PatientIntegrationTest.php` — regression assertions cho directory contract khi cần.

**Acceptance riêng:** allowlisted admin fields cho Receptionist ở GET list/detail/update response, account phone/email read-only, linked/accountless contact edits chỉ cập nhật Patients, unsupported account/clinical fields reject nguyên tử, Admin legacy create/idempotency trả lại cùng resource, audit không chứa raw PII, Admin/Doctor/Patient/Phase 1/2 contracts không regression. Receptionist create chỉ được mở sau khi 3B.2 review gate được triển khai.

### 3B.2 — Duplicate Detection & Concurrency

- `backend/config/routes.php` — khai báo `POST /admin/patients/search` trước dynamic ID route nếu cần.
- `backend/src/Controller/Api/Admin/PatientsController.php` — POST search auth, request/response contract, redacted error behavior.
- `backend/src/Service/PatientSearchService.php` — shared Admin/Reception search, normalization, exact patient_code and candidate matching.
- `backend/src/Service/PatientIdentityReviewTokenService.php` — actor/criteria/candidate-bound, expiring signed review token.
- `backend/src/Service/ClinicOperationsService.php` — transactional identity locks/recheck and replay warning snapshot.
- `database/migrations/schema_v25_patient_idempotency_snapshot.sql`, `database/setup.sql`, `database/migrations/production_setup.sql` — nullable JSONB snapshot migration registration.
- `backend/tests/TestCase/Integration/PatientDuplicateDetectionIntegrationTest.php` — search, patient_code, token, race, stale candidate, idempotency and snapshot.
- `backend/tests/TestCase/Integration/ReceptionPatientManagementIntegrationTest.php`, `backend/tests/TestCase/Integration/Phase2PatientIntegrationTest.php` — replay semantics and compatibility regressions.
- `docs/phase-3-checkpoint-3b2-duplicate-detection-report.md`, this design, and `docs/implementation-roadmap.md` — verified status/evidence.

**Acceptance riêng:** Admin GET còn nguyên; Receptionist POST search read-only; shared matcher; exact optional patient_code; candidate review/token; stale candidate conflict; concurrent create/replay semantics; migration/replay coverage. **Trạng thái:** PASS trong phạm vi đã chạy (5 tests/85 assertions; 9 compatibility/regression tests/231 assertions); đang chờ người dùng nghiệm thu. Chi tiết và giới hạn kiểm thử ở [3B.2 report](./phase-3-checkpoint-3b2-duplicate-detection-report.md). Không chuyển sang 3B.3 trước khi người dùng nghiệm thu.

### 3B.3 — Reception Patient List & Detail

- `frontend/src/App.tsx` — `/reception/patients` dưới Receptionist guard.
- `frontend/src/layouts/ReceptionLayout.tsx` — nav Bệnh nhân.
- `frontend/src/pages/reception/Patients.tsx` — POST search, candidate list, pagination, detail administrative allowlist.

**Acceptance riêng:** không gọi Admin GET search; show candidate reasons không auto-select; contact và account được tách; accountless state rõ; không status filter/emergency/clinical; loading/empty/error/retry/responsive states.

### 3B.4 — Create & Edit Patient

- `frontend/src/pages/reception/Patients.tsx` — create/edit forms, review gating, attestation, key lifecycle, contact fields edit-only.
- `frontend/src/types/index.ts` — chỉ nếu DTO được tái sử dụng ngoài page.
- `backend` API/test files thuộc 3B.1/3B.2 — chỉ nếu kiểm thử phát hiện gap đã nằm trong scope được duyệt.

**Acceptance riêng:** create luôn cần search review token; human confirmation; representative checks; idempotency retry; candidate conflict buộc review lại; edit administrative fields, không gửi User fields; không double-submit.

### 3B.5 — Integration & Acceptance

- `backend/tests/TestCase/Integration/ReceptionPatientManagementIntegrationTest.php`
- `backend/tests/TestCase/Integration/Phase2PatientIntegrationTest.php`
- Browser E2E tests theo harness thực tế hiện có (file mới chỉ sau khi xác định được test framework).
- `docs/phase-3-checkpoint-3b-patient-management-technical-design.md` — cập nhật evidence/status sau khi thực sự triển khai và nghiệm thu từng scope.
- `docs/feature-inventory.md` — chỉ sau khi evidence đủ và user chấp thuận cập nhật trạng thái.
- `docs/implementation-roadmap.md` — cập nhật trạng thái sau mỗi lần nghiệm thu; không đánh dấu trước.

**Acceptance riêng:** backend/frontend/browser regression đủ phạm vi; các test có evidence; file/commands/results được báo cáo; không tính skipped tests là PASS. Dừng chờ nghiệm thu cuối 3B; không bắt đầu 3C.

## 10. Test plan

### Backend/API và authorization

- Admin GET vẫn trả contract cũ; kiểm tra query filters, pagination và status legacy.
- Reception POST search: role allow/deny, no body logging, invalid empty/oversize/date/page/limit, SQL wildcard semantics, exact `patient_code`, optional code, kết hợp code+name+DOB/contact, accountless/linked records.
- Assert list/detail/candidate DTO allowlist và denylist: contact fields + user phone/email; không User entity, credential/token, emergency contacts hoặc clinical data.
- Create/PATCH: linked và accountless; PATCH contact không đổi `Users.phone/email`; gửi phone/email/user/user_id/account/clinical/emergency/status field → 422, DB unchanged.
- Search/review: name+DOB primary, exact code and supplemental match reasons; phone-only match không chứng minh identity; candidate không auto-select/merge.
- Review protocol: generic `query` không cấp token; chỉ `full_name` + exact DOB mới vào review mode. Candidate set do Backend tạo đầy đủ; `reviewed_candidate_ids` phải bằng chính xác ID set trong token. Thử gửi thiếu/trùng/thừa ID, bỏ qua trang, dùng `all_candidates_reviewed=true` nhưng thiếu ID, candidate set đổi trước create; mọi stale/mismatch trả `409` và không ghi hồ sơ.
- Staging gate: sau 3B.1 và trước nghiệm thu 3B.2, Receptionist POST create nhận 403 cả khi gọi trực tiếp API; Admin legacy create vẫn giữ nguyên.
- Review token: valid/expired/wrong actor/criteria/candidate set, tampered token, chưa xem đủ trang, representative attestation missing.
- Concurrent create: hai receptionist với key khác nhau, candidate xuất hiện sau search, lock serialization, stale review conflict and no partial insert.
- Idempotency: same key/payload returns same Patient and warning; same key/different payload conflict; retry does not duplicate audit create event.
- Historical pre-v25 idempotency row: replay returns the original Patient, `warning_snapshot_available: false`, and no recalculated warnings even if a matching candidate now exists; new snapshot rows return `true` and the stored warning list.
- Audit assertions: actor/action/request ID/field names; no raw phone/email/DOB/token/credentials/clinical values. Verify Admin create audit remains present.

### Frontend/browser

- `npm run lint`, `npm run build`.
- Browser uses isolated API + synthetic DB: role routes, POST search payload, patient_code optional and exact, pagination, identity review, list/detail, create/edit, refresh/retry, conflict handling.
- UI clearly separates administrative contact (editable) from account (read-only); no-account state; no status filter.
- Verify no emergency contact or clinical data appears in API DTO consumed by Reception, React Query data, DOM, console, logs, screenshots or fixtures.
- Test loading/empty/error/401/403/404/409/422, keyboard accessibility, double submit, desktop/tablet.
- Do not use mock API as evidence of live API E2E; state separately if browser test is mocked.

### Regression and evidence

- Relevant full PHPUnit suites, Phase 2 API regression, PHP syntax lint, frontend lint/build, `git diff --check`.
- Record commands, isolated synthetic environment, counts, skips and failures. Phase 2/Checkpoint 2 evidence is baseline only.
- No production/`clinic_booking`, no real patient data, no Docker/worker in the current design phase.

## 11. Acceptance criteria by phase

| Phase | Acceptance gate |
|---|---|
| **3B.1** | Backend basic list/detail/update DTO and auth tests pass; Admin legacy create/idempotency remains functional; Receptionist create is denied at the API boundary until 3B.2; contact edits never mutate User; sensitive/account fields are rejected atomically on Reception PATCH; audit privacy proven; compatibility regressions pass. |
| **3B.2** | **PASS — implementation and isolated tests verified; awaiting user acceptance.** Reception POST search/shared service, exact optional patient_code, token-bound review, transactional candidate recheck, concurrent create, replay snapshot, migration and compatibility regressions passed. See the 3B.2 report. |
| **3B.3** | Reception list/detail uses only POST search, meets role/privacy states, distinguishes contacts/account and shows accountless state; no status filter. |
| **3B.4** | Create cannot proceed without search/review; duplicate candidates are manually acknowledged; representative confirmation policy enforced; replay/conflict safe; PATCH only edits administrative fields. |
| **3B.5** | Actual isolated API/browser/regression evidence covers all acceptance requirements; no unreported skips; lint/build/syntax/diff checks pass; user accepts before 3C. |

Overall 3B is not COMPLETE until each separately gated part is implemented, tested and explicitly accepted. Approval of this design is not implementation approval.

## 12. Rủi ro, phụ thuộc và điểm chưa giải quyết

| Rủi ro / phụ thuộc | Hướng xử lý / trạng thái |
|---|---|
| Existing `GET /admin/patients` can expose PII in query strings | Keep Admin GET for compatibility; verify access-log redaction. Reception must use POST body with body logging disabled/redacted. |
| Search API static route may collide with `{id}` route | Register explicit route before dynamic route and add route-resolution test. |
| Generic `query` may be ambiguous for review token | Only issue token in explicit review mode with primary full-name query + DOB; precise representation of review mode is a small API-contract decision for 3B.2. |
| Candidate pagination could permit skipping unseen results | Token binds complete candidate set/version; Backend compares exact `reviewed_candidate_ids` with its protected set instead of trusting a client boolean. |
| Two different people may share phone/email/name | Candidate matching advisory; require human confirmation; no merge/unique constraint. |
| Create must be searchable before the anti-race backend is ready | 3B.1 keeps Admin legacy create but denies Receptionist create at the API boundary; Reception create UI also remains disabled until 3B.2 is accepted. Do not represent 3B.1 as complete 3B. |
| Large candidate sets and token size | Never truncate the candidate set. If full ID-set protection exceeds the token design limit, pause 3B.2 and approve a bounded/server-side review-state approach; do not issue a partial review token. |
| `possible_duplicates` on idempotent replay | Migration v25 adds nullable `result_snapshot`. New create saves the first successful response's warning snapshot transactionally; exact replay returns the same Patient/snapshot without a second insert/audit. Historical rows with NULL preserve legacy empty-warning behavior. JSONB does not preserve object-key order; consumers/tests compare JSON objects semantically. |
| Representative verification is an in-person operational act | Backend records only staff attestation; does not prove legal identity or relationship and does not store representative PII. |
| No patient profile status exists | Reception omits status filter; no state inference or migration. |
| Formal policy document unavailable in repository | User’s explicit decisions in current conversation remain authoritative; consider placing them in a policy doc only with approval. |

## 13. Thứ tự triển khai và gates

1. **3B.1 — Backend Patient API cơ bản.** Implement and verify only the basic allowlisted patient API. Report scope, files, tests and PASS/PARTIAL/FAIL/BLOCKED; stop for explicit acceptance. Keep Reception create UI disabled.
2. **3B.2 — Duplicate Detection & Concurrency.** Implementation and verification are complete; awaiting explicit user acceptance. Do not start 3B.3 until accepted.
3. **3B.3 — Reception Patient List & Detail.** Only after 3B.2 acceptance; use Reception POST search and allowlisted response. Verify and stop.
4. **3B.4 — Create & Edit Patient.** Only after 3B.3 acceptance; enforce reviewed candidates, idempotency and contact/admin edit policy. Verify and stop.
5. **3B.5 — Integration & Acceptance.** Run full relevant isolated verification, regressions and browser E2E; report evidence and stop for final acceptance.

Không tự chuyển sang phần kế tiếp hoặc Checkpoint 3C nếu chưa được người dùng nghiệm thu phần hiện tại.
