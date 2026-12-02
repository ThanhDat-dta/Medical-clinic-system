# Phase 3 — B-06 và DoctorProfiles: evidence source

**SOURCE INCOMPLETE; ROOT CAUSE UNKNOWN.** Tài liệu này không chọn policy, không cấp approval,
không chứng minh runtime và không thay đổi [fixture SQL bị chặn](../../infrastructure/phase3-synthetic/browser-e2e/operator-fixture-draft.sql)
hoặc [preflight fail-closed](../../infrastructure/phase3-synthetic/browser-e2e/preflight.js).
Không có B-01–B-09 PASS.

**Cập nhật 2026-11-09:** policy owner đã chọn A; phân tích hai phương án và mô tả source B dưới
đây là evidence trước quyết định. Quy định hiện hành và source sửa được ghi trong
[fixture correlation](./PHASE_3_FIXTURE_CORRELATION_EVIDENCE.md#2-b-06-policy-owner-chọn-a).

## 1. B-06: các mốc và actor

R1…R5 dưới đây là actor thực hiện từng action, không giả định luôn là cùng user; spec hiện đăng
nhập receptionist synthetic và dùng cùng R cho cả chuỗi. Doctor D là **chủ sở hữu/được chỉ định**
queue, không tự là actor gọi patient. [Controller lễ tân](../../backend/src/Controller/Api/Admin/ClinicOperationsController.php#L202)
thực hiện `call` và `skip`; [UI lễ tân](../../frontend/src/pages/reception/Dashboard.tsx#L519)
có nút gọi. Doctor xem và accept lượt đã gọi trong
[doctor UI](../../frontend/src/pages/doctor/TodayAppointments.tsx#L265) và
[doctor API](../../backend/src/Controller/Api/Doctor/ClinicOperationsController.php#L72);
không tìm thấy doctor-call transition trong luồng này.

| Mốc | Current state / quan hệ theo source | Event, actor, reason và audit theo source |
|---|---|---|
| Walk-in | C1 active, Q1 waiting, D và schedule chỉ định, số N1. | `enqueued` trên Q1, actor R1, reason null; audit `create_walk_in_check_in` / CheckIn C1, R1. |
| Call | Q1 waiting→called; gọi lại khi đã called trả replay, không append event mới. | `called`, actor R2, reason null; audit `call_queue_entry` / QueueEntry Q1, R2. |
| Skip | Q1 called→skipped; C1 vẫn active. Không có no-show tự động trong đường skip. | `skipped`, actor R3, reason bắt buộc; audit `skip_queue_entry` / Q1, R3. |
| Readmission từ Q1 skipped | Source lock patient/C1/Q1, chuyển Q1 skipped→withdrawn, đóng C1; tạo C2 active và Q2 waiting, C2.previous_check_in_id=C1, cùng patient, Q2 liên kết C2. Doctor/schedule do request chọn, không bắt buộc luôn như Q1. | Q1 append `withdrawn`, actor R4 và reason readmission; C1.closed_by=R4, close_reason=reason; Q2 append `readmitted`, actor R4, cùng reason; C2.recorded_by=R4, reentry_reason=reason. Audit `readmit_patient` / CheckIn C2, R4; source không gọi audit `withdraw_queue_entry` riêng cho Q1 trong nhánh này. |
| Withdraw Q2 | Q2 waiting→withdrawn và C2 active→closed. Q1 current theo source vẫn withdrawn. | Q2 append `withdrawn`, actor R5, reason bắt buộc; C2.closed_by=R5, close_reason=reason; audit `withdraw_queue_entry` / Q2, R5. |

[Readmission](../../backend/src/Service/ClinicOperationsService.php#L509),
[state machine](../../backend/src/Service/ClinicOperationsStateMachine.php#L10),
[call/skip](../../backend/src/Service/ClinicOperationsService.php#L729),
[transition](../../backend/src/Service/ClinicOperationsService.php#L1860),
[event insert](../../backend/src/Service/ClinicOperationsService.php#L1911) và
[withdraw](../../backend/src/Service/ClinicOperationsService.php#L1381) là evidence source, không
chứng minh các transaction đã chạy hay commit. Event Q1 theo source là `enqueued → called →
skipped → withdrawn`; event Q2 là `readmitted → withdrawn`. Append-only trigger được định nghĩa
tại [v23](../../database/migrations/schema_v23_reception_operations.sql#L622), nhưng việc trigger
được cài và bật ở deployment chưa xác minh. Event history ≠ current status của row.

Số Q2 lấy từ [daily sequence row](../../backend/src/Service/ClinicOperationsService.php#L1769)
theo ngày tại readmission. Khi hai action cùng service_date, counter không bị can thiệp và phân bổ
bình thường, Q2 > Q1; không suy số lớn hơn nếu đã qua ngày/DB counter bị thay đổi. Lớn hơn Q1
không chứng minh đứng sau **mọi** lượt đang hiện diện: cần chụp tập số cùng ngày tại thời điểm
phân bổ, chứng minh invariants/cạnh tranh theo policy và runtime. Tránh nói “cuối hàng” chỉ từ
`Q2 > Q1`.

## 2. Hai phương án, không chọn

| Bề mặt | A: Q1 current `skipped` | B: Q1 current `withdrawn`, giữ event `skipped` |
|---|---|---|
| UI | Q1 vẫn hiển thị nhãn skipped; UI hiện cung cấp nút readmit/no-show theo status, có thể cho hành động trên C1 đã đóng. Cần policy xác định eligibility, duplicate/readmission, trạng thái old/new và cách hiển thị history. | UI hiện hiện withdrawn, không có nút skipped cho Q1; tên nhãn dễ bị hiểu nhầm thành patient tự rút thay vì hệ thống kết thúc lượt cũ khi readmit. |
| API/state | Source hiện **không** làm A. Phải thiết kế nhất quán C1 closed, không tạo active duplicate, và guard requeue/readmit/no-show từ Q1 cũ trước bất kỳ thay đổi; xem [requeue](../../backend/src/Service/ClinicOperationsService.php#L759). | Phù hợp nhánh source hiện tại, không vì vậy mặc định được policy duyệt. C1 closed, Q1 withdrawn, C2/Q2 mới. |
| Event/audit | Giữ `skipped`; cần thiết kế event/correlation thể hiện readmission và đóng C1 không đổi current Q1; không tự đặt event type hoặc thêm audit khi chưa duyệt. | Q1 có cả `skipped` và `withdrawn` với R4/reason readmission; audit readmission gắn C2. Cần phân biệt withdraw do readmission và rút Q2, tránh đếm nhầm. |
| Reporting | Tổng theo current status có thể tiếp tục đếm Q1 skipped dù patient đã quay lại; phải định nghĩa status so với lần phục vụ và event-based counts. | Tổng current status đếm Q1 withdrawn, có thể thiếu số đã skip nếu chỉ đọc row hiện tại; cần xem event history, không đếm mỗi event như một bệnh nhân. |
| Ordering | Q2 được cấp N2 cùng cơ chế, independent Q1 status; phải kiểm tra same-date và toàn tập queue. | Như A. Dispatch chỉ chọn `called` theo [service](../../backend/src/Service/ClinicOperationsService.php#L1152); Q1 skipped/withdrawn đều không là called. |
| Test | Snapshot từng mốc xác nhận Q1 vẫn skipped, C1 closed, Q2 mới và không còn thao tác trái policy trên Q1; event và audit theo thiết kế đã duyệt. | Snapshot từng mốc xác nhận Q1 skipped trước readmission, withdrawn sau, prefix event bất biến, actor/reason, C1/C2 linkage, Q2 rút. |

[B-06 spec](../../infrastructure/phase3-synthetic/browser-e2e/reception.spec.js#L174) hiện chỉ
assert skipped trước readmission, Q2 ID/number/status, sau đó text withdrawn theo **tên patient**,
không khẳng định Q1/Q2 cuối bằng ID hay DB state. Hai row cùng patient và hai row cùng withdrawn
có thể làm selector mơ hồ; test cần chỉnh sau khi policy được duyệt, không sửa nghiệp vụ tại đây.
Không thấy query queue trong hai admin report/dashboard controller đã rà; không suy không có
reporting bên ngoài source/deployment. Source theo [queue](../../backend/src/Service/ClinicOperationsService.php#L636)
có filter current status; consumers bên ngoài có thể bị ảnh hưởng.

**Business decision bắt buộc:** policy owner chọn A hoặc B, định nghĩa ý nghĩa withdrawn, audit,
eligibility trên C1/Q1 đã đóng và thống kê. Không chọn hộ, không coi “giữ history” tự động quyết
định current status. Không thay source nghiệp vụ trong lượt này.

## 3. DoctorProfiles: từ database đến JSON và UI

| Tầng | Evidence source và kết luận |
|---|---|
| Schema/entity | [doctors/profile](../../database/migrations/schema.sql#L120): profile `doctor_id` là PK/FK đến doctors, `display_name NOT NULL` **nếu row profile tồn tại**; không có ràng buộc yêu cầu mỗi doctors có profile. [DoctorsTable](../../backend/src/Model/Table/DoctorsTable.php#L17) `hasOne`, [DoctorProfilesTable](../../backend/src/Model/Table/DoctorProfilesTable.php#L8) `belongsTo`; không thấy entity riêng trong source. |
| Query | [GET doctors](../../backend/src/Controller/Api/DoctorsController.php#L15) contain `DoctorProfiles`; không thấy transformer ẩn association tại controller. [record view](../../backend/src/Controller/Api/MedicalRecordsController.php#L59) cũng contain nested profile; [doctor overview](../../backend/src/Controller/Api/Doctor/OverviewController.php#L19) contain profile. |
| Cake ORM đã cài | [Association](../../backend/vendor/cakephp/cakephp/src/ORM/Association.php#L167) mặc định LEFT + join strategy; [HasOne](../../backend/vendor/cakephp/cakephp/src/ORM/Association/HasOne.php#L70) đặt property `doctor_profile`. Trong [ResultSetFactory](../../backend/vendor/cakephp/cakephp/src/ORM/ResultSetFactory.php#L185), joined association chọn fields/autoFields và tất cả values null được gán null rồi `transformRow` gắn property; defaultRowValue với association không join cũng gắn null. Đây là logic framework source có điều kiện, không phải một request API đã được quan sát. |
| Serializer | [EntityTrait](../../backend/vendor/cakephp/cakephp/src/Datasource/EntityTrait.php#L684) visible gồm field đã set trừ hidden; `jsonSerialize` extract visible. [respond](../../backend/src/Controller/AppController.php#L119) đặt serialize; [JsonView](../../backend/vendor/cakephp/cakephp/src/View/JsonView.php#L136) `json_encode`. Nếu property null được hydrate và không hidden/custom transformed, dự kiến JSON có `"doctor_profile": null`; chưa chứng minh toàn route/config/runtime tuân các điều kiện đó. Omitted là field không set/hidden, không tương đương null. |
| Frontend | [Doctor type](../../frontend/src/types/index.ts#L18) và [ReceptionDoctorSummary](../../frontend/src/pages/reception/Dashboard.tsx#L35) chỉ optional, không bao gồm null. [validator](../../frontend/src/pages/reception/Dashboard.tsx#L97) chấp nhận omitted hoặc object có display_name string/thiếu; reject null và display_name null. Một item sai làm `.every` fail **cả directory**, không chỉ doctor đó; [source](../../frontend/src/pages/reception/Dashboard.tsx#L203). Intake fallback ID có ở [parseDoctors](../../frontend/src/pages/reception/ReceptionIntakePanel.tsx#L155) nhưng không khắc phục validator chạy trước. |

Kiểm tra offline ngày lượt này: trích **hàm validator nguyên gốc** từ Dashboard, transpile bằng
TypeScript đã có và chạy Node không API/DB; `{id:1}` accepted, `doctor_profile:null` rejected,
object display_name hợp lệ accepted, `{}` accepted, display_name null rejected. Array cũng được
validator hiện tại chấp nhận do `typeof [] === 'object'`; đây là quan sát source/offline không
phải thay đổi trong phạm vi task. Không xác nhận có response doctor thiếu profile thực tế.

### Ma trận phụ thuộc

| Case / path | Profile bắt buộc bởi DB / authorization? | UI/serialization và fixture |
|---|---|---|
| B-08 reception walk-in → doctor queue | Không có reverse FK yêu cầu profile; doctor queue/accept ràng buộc role, user→doctor, status và ownership, không dùng profile làm quyền. | Directory có thể trả null theo logic ORM đã nêu; UI reject nếu null. B-08 không thể coi an toàn khi thiếu profile cho bất kỳ doctor nào trong toàn directory; actual serialization và scope directory chưa chạy. Một profile synthetic đúng FK/display_name cho từng doctor fixture là phương án giảm rủi ro **đề xuất**, chưa thêm hay khẳng định đủ nếu directory có doctor khác. |
| B-09 record API / doctor login | Record authorization dùng ownership patient/doctor và admin grant, không dựa profile. | API có contain profile; `/doctor` overview cũng tải profile. Không có source chứng minh profile DB bắt buộc cho HTTP authorization; UI và serialization thực chưa được kiểm thử. Profile tối thiểu cho D/D2 có thể giảm rủi ro nhưng chưa quyết là bắt buộc. |
| Reception UI nói chung | Business policy không tìm thấy quy định profile bắt buộc trong evidence đã rà. | Validator chặt hơn schema đối với null; cần một thay đổi riêng nếu contract API cho phép null và product xác nhận fallback. Cần test null/omitted/object/invalid và directory mixed; không sửa UI hoặc quyết policy trong lượt này. |

## 4. Correlation và SQL — evidence còn thiếu

- [RequestIdMiddleware](../../backend/src/Middleware/RequestIdMiddleware.php#L15) chấp nhận header
  theo regex hoặc tạo random, rồi response header; ID có thể do client cung cấp nên **không tự
  chứng minh unique**. [search/create patient](../../backend/src/Controller/Api/Admin/PatientsController.php#L52)
  và [sensitive access](../../backend/src/Controller/AppController.php#L101) có request_id
  metadata; operational queue audit không truyền request_id trong các call được rà. Cần capture
  response/request ID an toàn, kiểm tra collision và mapping actor/resource/action/transaction.
  Các audit null entity và request lặp không thể gán chắc chỉ bằng timestamp/actor.
- Marker không có DB constraint toàn diện cho run/case, patient contact/name không unique;
  chạy check-only không chống concurrent writer. Cần identity/no-writer được chứng thực liên tục
  theo scope và cơ chế điều phối đã review; attestation đơn thuần không khóa hay ngăn writer.
- RLS, `FORCE ROW LEVEL SECURITY`, policy, membership/inheritance, effective privileges, schema
  ownership, role visibility và primary/replica thuộc deployment. Không dùng query trả zero để
  chứng minh không có row khi chưa xác minh visibility/snapshot/primary.
- Input validation, count/FK/marker assertions, exact output map và safe secret transport chưa
  hiện thực trong draft. Guard vẫn bắt buộc. SQL token tests không xác minh PostgreSQL syntax,
  CTE execution order hoặc semantic validity.
- ACK COMMIT hoặc atomic marker đáng tin có thể chứng minh COMMITTED sau identity verification;
  thiếu row không chứng minh NOT_COMMITTED nếu session cũ có thể còn commit, snapshot cũ hay
  replica lag. Chưa có reliable atomic ledger và proof session termination. COMMIT UNKNOWN →
  INDETERMINATE, giữ evidence, không retry/cleanup, chỉ phân loại sau chứng cứ authoritative.
- Dự thảo vẫn thiếu điều kiện no-writer trong suốt khoảng kiểm tra và write, bao gồm revoke hay
  thay đổi deployment identity khi transaction đang bay; không coi approval đơn lẻ là fencing.

## 5. Checks và giới hạn

Đây là source analysis + kiểm tra Node validator đơn vị, không phải HTTP response, SQL parser,
PostgreSQL hoặc Browser E2E. PHP cục bộ được tìm thấy là 8.2, trong khi manifest yêu cầu >=8.3;
không dùng PHP này để tuyên bố Cake/app runtime. Docker/build, PostgreSQL, API, SQL execution và
Browser E2E **NOT RUN**. Không đọc `.env` hay credentials; không đổi runtime/data.
