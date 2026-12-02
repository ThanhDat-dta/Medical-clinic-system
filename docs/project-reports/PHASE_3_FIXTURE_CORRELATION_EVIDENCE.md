# Phase 3 — correlation, policy và schema evidence

**SOURCE INCOMPLETE.** Phụ lục này bổ sung [fixture contract](./PHASE_3_FIXTURE_CASE_CONTRACT.md),
không cấp quyền thực thi, không xác nhận cú pháp SQL hoặc kết quả runtime. B-01–B-09 chưa PASS.
Không thay đổi [fixture draft](../../infrastructure/phase3-synthetic/browser-e2e/operator-fixture-draft.sql)
hoặc [preflight](../../infrastructure/phase3-synthetic/browser-e2e/preflight.js); cả hai vẫn chặn.
Discovery: ROOT CAUSE UNKNOWN.
Phân tích mới nhất về hai phương án B-06 và serialization framework nằm tại
[B-06 và DoctorProfiles](./PHASE_3_B06_DOCTOR_PROFILE_EVIDENCE.md); phụ lục mới đó thay thế
kết luận cũ về việc chưa tìm thấy đường hydrate association null.
Policy owner đã chọn phương án A; mục 2 và mapping B-06 dưới đây được cập nhật theo quyết định
đó. Các mô tả phương án cũ trong phụ lục B-06 là evidence lịch sử, không phải policy hiện tại.

## 1. Correlation và phạm vi bằng chứng

Khái niệm `runId`, `marker`, counts và input fixture ở contract chính. Mỗi run/case cần **bản đồ
evidence do operator kiểm soát**, hiện chưa có implementation: run ID, marker, deployment/DB
identity được xác minh, primary, case, ID và loại mọi fixture, user/doctor, fingerprint approval,
thời gian và ordinal của từng action/response, ID mới thu từ response và xác nhận lại bằng FK DB.
Bản đồ không chứa password, token, reason, idempotency key hoặc clinical content. ID response là
gợi ý tìm kiếm, không tự chứng minh ownership hoặc DB state. Chứng cứ phải được bảo vệ, report chỉ
chứa số đếm và boolean đã redacted. Không dùng manifest/approval cũ hoặc identity chỉ tự khai.

Thực thể seed có marker trong các trường synthetic; check-in, queue, encounter và event **không
có run ID**: truy ngược qua FK đến patient/doctor/appointment thuộc fixture, so sánh với bản đồ
chính xác. Audit không nhất thiết có marker hoặc request_id: map bằng actor + action + entity
type/id, baseline và action window trong môi trường cô lập; với search entity_id null dùng request
ID nếu capture được và đối chiếu `metadata.request_id`. Idempotency dùng actor + operation +
resource; request key nhạy cảm không xuất. Một cửa sổ thời gian hay actor riêng không đủ xác lập
causal proof khi có writer khác, request lặp hoặc missing request ID. Không suy no-writer từ không
có row. Khi correlation không duy nhất, report **INDETERMINATE**, không gán audit tùy ý.

Precondition: target và API/frontend đúng deployment được chứng thực độc lập, đúng primary, không
có writer ngoài các hành động được cho phép, role read-only và scope quan sát được xác minh;
`no-writer` bao gồm job, trigger-driven process, worker và các session khác, không chỉ runner.
Tại mỗi mốc chụp consistent snapshot đã được review, so sánh ID sets và từng relationship,
status/version, actor, reason boolean, protected fields, không chỉ tổng count. Hai mốc không được
coi là một transaction xuyên qua các action API. Một mốc baseline không đáng tin hoặc snapshot
stale → BLOCKED. Quyền read-only có thể bị RLS che rows; không được dùng kết quả âm nếu chưa xác
minh role nhìn đầy đủ scope và primary đang authoritative.

**Gói query specification** bên dưới là mô tả quan hệ, không phải câu SQL đã parser/DB verify.
Khi triển khai phải dùng bind parameters, chỉ đọc, tránh in dữ liệu nhạy cảm. Luôn:

1. `Scope`: xác thực marker bằng exact match email/slug/license/name synthetic và ID đã map;
   user→doctor→schedule/specialty, patient→user nếu có, appointment→P/D/S, record→A/D;
   số rows bằng bảng counts trong contract. Phát hiện marker trùng, thiếu ID, ID thuộc case khác,
   hoặc một ID map hai case → CONFLICT; marker không thể chứng minh provenance độc lập nếu map
   chưa được chứng thực.
2. `Graph(P,A,D)`: lấy **tập ID** check-in có `patient_id=P` **hoặc** `appointment_id=A`, queue
   theo check-in, encounter theo cả `check_in_id` **hoặc** `queue_entry_id`, event theo queue.
   So sánh từng FK/doctor/schedule với map và expected set; tìm thêm appointment của P hoặc A,
   medical record theo appointment/encounter, check-in con theo `previous_check_in_id`. OR để
   phát hiện liên kết sai, không lọc bỏ doctor sai rồi báo zero. Trả ID được bảo vệ, trạng thái,
   number/version, timestamps và FK; reason so sánh boolean bằng giá trị synthetic riêng.
3. `Events(Q)`: lấy toàn bộ event cho Q, bao gồm id/event_key/type/from/to/actor, number trước/sau,
   timestamp và reason boolean. So sánh sequence per queue dựa trên version trong event_key do
   service tạo, cùng version trên queue và trạng thái mốc; xác minh key format/unique/contiguity,
   event cũ nguyên vẹn sau mỗi mốc. `created_at=NOW()` là transaction time; ID/sequence có gaps,
   timestamp và ID không tự chứng minh global commit order. Cross-entry order cần evidence action
   thành công theo thứ tự và linkage/transaction review; nếu không có thì không kết luận tổng thứ tự.
4. `Audit(I)`: lấy set audit trước/sau theo từng actor/action/entity trong bảng case bên dưới,
   kể cả entity_id null với request_id nếu có; so sánh set và metadata boolean result/reason, không
   xuất metadata, IP, token hoặc raw reason. Với operation không truyền request_id, temporal
   correlation là có điều kiện, không chứng minh duy nhất nếu không có cô lập writer/action.
   Đối chiếu idempotency bằng actor/operation/resource và snapshot; không xuất key/hash.
5. `Guard`: so sánh snapshot P/D/S/A/M và related rows, thêm scope anchor các ID case khác đã
   map để phát hiện cross-case link/biến đổi trong tập được phép đọc. Tìm mọi row marker này
   ngoài tập map, mọi FK đến ID thuộc case khác, và changed rows trong phạm vi snapshot đã định.
   Chỉ bảo đảm phạm vi quan sát: không thể chứng minh toàn DB không đổi, không phát hiện record
   ngoài mọi anchor hoặc writer bị RLS che; cần no-writer và độc lập audit/provenance được review.

Trong bảng: `C/Q/E` là check-in/queue/encounter, `U(D)` doctor user; `R` receptionist user;
`A`, `M`, `P/P2`, `D/D2`, `S` theo contract chính. `∅` nghĩa không áp dụng, không phải mặc định
mọi bảng trong database rỗng. Audit exact deltas chỉ áp dụng sau khi từng action được xác nhận
thực hiện một lần, correlation đầy đủ và không có retry; nếu không thỏa thì UNKNOWN.

| Case / marker | Scope, IDs và thứ tự mốc | Query spec: expected sets, event/actor/audit, side effects |
|---|---|---|
| B-01 / b01 | `R,P`; Pnew từ response + exact marker/email rồi xác nhận. M0 trước search, M1 review, M2 create. `A,C,Q,E,D=∅`. | Scope/Guard P; query các patient theo exact email/name marker ở M0/M2: Pnew 0→1, user null, ID khác P; P không đổi. Audit search `search_patient_directory` R/Patient/null qua request ID; create `create_reception_patient` R/Patient/Pnew delta 1 và idempotency `create_patient` R/Patient/Pnew delta 1. Search số lần theo evidence, không hard-code do UI có thể phát thêm request. Không có event queue liên quan cả P/Pnew; extra marker ID hoặc FK sang case khác là conflict. |
| B-02 / b02 | `R,P`; M0 baseline, M1 duplicate review; `A,C,Q,E,D=∅`. | Scope/Guard P, tìm candidate bằng ID và marker; output candidate API không thay DB evidence. Bản ghi P unchanged, Pnew exact review email 0→0; Graph P không có C/Q/E/event. Audit search R/Patient/null qua request ID; không có create audit/idempotency mới cho case. Không quy kết search null-ID theo marker nếu thiếu request ID. |
| B-03 / b03 | `R,P,D,U(D),S,A`; M0 confirmed, M1 check-in 201; map `C,Q` mới. | Scope/Graph: A→P/D/S; C 0→1 active source appointment và `recorded_by=R`, Q 0→1 waiting D/S, E 0; A checked_in. Events(Q) duy nhất enqueued 1, actor R, from null, to waiting, key version 1. Audit `appointment_check_in` R/Appointment/A và idempotency `check_in` R/QueueEntry/Q theo source, delta 1 nếu mỗi request một lần. Guard unchanged P/D/S và A ownership. |
| B-04 / b04 | `R,P,D,S,A`; M0 confirmed, M1 409, M2 recommendation 202. | Scope/Graph mỗi mốc: C(A)=0, Q/E/events theo P/A=0; A giữ status/time/FK, không có A mới cho P. Audit `late_arrival_reschedule_recommended` R/Appointment/A delta 1 sau 202 và idempotency `late_arrival_reschedule` R/LateArrivalDisposition/A delta 1. Với 409 không giả định tổng audit khác bằng 0; so baseline. Không suy tác động từ 202. |
| B-05 / b05 | `R,P,D,S`; M0, M1 walk-in 201 map C/Q, M2 replay 200. | Graph: một C active/walk_in/A null/recorded_by R, một Q waiting D/S, E 0; M1=M2 về C/Q/events. Events enqueued=1 actor R, version 1. Audit `create_walk_in_check_in` R/CheckIn/C delta 1; idempotency `create_walk_in` R/QueueEntry/Q delta 1, cùng resource sau replay; không in key. Daily sequence dùng chung, không kết luận number bằng 1. |
| B-06 / b06 | `R,P,D,S`; M0; M1 C1/Q1 walk-in; M2 call; M3 skip; M4 readmission tạo C2/Q2; M5 withdraw Q2. | Graph cả C1/C2 cùng P/D, C2.previous=C1, C1/Q1 và C2/Q2 distinct; E 0. M3–M5 Q1=skipped, không no_show; M4 C1 closed/Q2 waiting/C2 active, M5 Q2 withdrawn/C2 closed. Events Q1: enqueued/called/skipped, không thay đổi sau M3; Q2: readmitted/withdrawn; actor R, reason và timestamp đối chiếu. Cùng ngày Q2 phải xếp sau toàn bộ số đã cấp trước đó. Audit `create_walk_in_check_in` C1, `call_queue_entry` Q1, `skip_queue_entry` Q1, `readmit_patient` C2, `withdraw_queue_entry` Q2. Replay cùng key không nhân row; key khác không tạo child thứ hai. |
| B-07 / b07 | `R,P,D,S`, C/Q từ walk-in; M0 sau walk-in, M1 sau stale/disabled, M2 refresh. | Graph M0/M1/M2: cùng C active và Q waiting/version/event set, E 0; không có transition hay event mới trong stale. Walk-in audit/idempotency như B-05. Route abort và UI disabled chỉ chứng minh hành vi kịch bản, không chứng minh mọi client không ghi; audit read nếu có không đồng nghĩa write. |
| B-08 / b08 | `R,P,D,D2,U(D),U(D2),S,S2`, C/Q; M1 walk-in/call; M2 D2 nhận 403; M3 D nhận 201 map E. | Graph M1/M2 Q called, E 0, events enqueued/called unchanged sau 403; M3 Q accepted/E in_progress đúng P/D/C/Q, một E; accepted event actor U(D), trước gọi actor R. Audit `accept_queue_entry` U(D)/Encounter/E delta 1; `accept_encounter` U(D)/Encounter/E delta 1. Không khẳng định audit denial nếu chưa thấy source ghi; transaction idempotency D2 phải được đối chiếu riêng sau rollback. Không có E D2, không đổi ownership. |
| B-09 / b09 | `R,admin,P,P2,U(P),U(P2),D,D2,U(D),U(D2),S,A,M`; M0, sau từng request owner/non-owner M1…M6. | Scope record M→A→P, M.doctor=D, P/P2/D/D2 distinct, M published/confirmed; Graph P/P2 không C/Q/E; grant admin/P active count 0. Bảo toàn A/M/P/P2 owners, fields/clinical state bằng protected snapshot đã review, không xuất content/digest. Audit `view_medical_record`/MedicalRecord/M theo từng actor: U(P),U(D) allowed; U(P2),U(D2),R,admin denied, request ID/result nếu capture được; count 1 mỗi request thực sự ghi log. API status phải đo riêng, DB ownership không chứng minh 200/403. |

Audit của QueueEntry/CheckIn/Encounter liên kết qua ID, không suy search audit entity null thuộc
P chỉ vì gần thời gian. Nếu bị thiếu audit hoặc extra event, đánh dấu discrepancy khi evidence đầy
đủ; không reset dữ liệu. Kiểm tra timestamps action được capture để xác định cửa sổ, nhưng không
dùng timestamp đơn lẻ suy event order. `COMMIT UNKNOWN` tại bất kỳ action API cũng cần đối chiếu
riêng; seed transaction không rollback được các API transaction.

## 2. B-06: policy owner chọn A

Ngày 2026-11-09 policy owner chọn A: Q1 giữ `skipped` và nguyên history; C1 đóng, C2 liên kết C1,
Q2 số mới cuối hàng chung ngày. Khi rút chỉ Q2 withdrawn, actor/reason/timestamp bắt buộc. Source
readmission được điều chỉnh theo quyết định; replay cùng key trả resource cũ, key khác bị từ chối
nếu C1 đã có successor. Endpoint requeue cũ trả 409 `READMISSION_REQUIRED` thay vì đổi Q1 thành
waiting; đây là thay đổi hành vi có chủ đích để không đi vòng policy. UI không đưa action skipped
cho C1 đã đóng. Dashboard đếm riêng status skipped/withdrawn và số entry có previous check-in;
số readmission là một chiều phân loại chồng lên status, không phải số bệnh nhân duy nhất. Báo cáo
appointments/no-show hiện có không phải báo cáo event readmission lịch sử. Các assertion DB, concurrent
và browser đã được chuẩn bị nhưng **chưa chạy runtime**; không kết luận atomicity/ordering PASS.

### B-06 remediation và các quyết định còn mở

| Trạng thái Q1 | Source hiện tại | Đề xuất và phạm vi policy |
|---|---|---|
| `skipped`, C1 active | Tạo C2/Q2; Q1 giữ skipped. | Đây là luồng B-06 đã được chốt. |
| `waiting` hoặc `called` | Readmission chuyển Q1 sang withdrawn rồi tạo successor. | Owner xác nhận giữ luồng hiện tại ngoài B-06; không được coi đó là B-06 skipped. |
| `withdrawn`, `no_show` | Cho readmission với Q1 giữ trạng thái cũ. | Owner xác nhận giữ luồng hiện tại ngoài B-06; test tích hợp hiện yêu cầu readmission sau no-show. |
| `accepted`, không queue | Có nhánh xử lý riêng; accepted bị từ chối nếu encounter đang in-progress. | Owner xác nhận giữ các luồng khác như hiện tại; không áp dụng assertion B-06. |

Ngày 2026-11-09, owner xác nhận giữ các luồng readmission khác như hiện tại và B-06 chỉ dùng
`skipped`. API không được bảo đảm chỉ cho skipped; một cuộc đua readmission/skip có thể đi vào
nhánh khác B-06, cần test và đối chiếu outcome, không gọi outcome đó là B-06 thành công.

**Tài liệu review-only, không phải migration:** [review-only-successor-uniqueness.md](../../infrastructure/phase3-synthetic/browser-e2e/review-only-successor-uniqueness.md)
chứa ví dụ SQL trong code block, không được chạy bằng psql, CakePHP migrations hoặc runner khác.
Abort trong ví dụ không phải rào chắn độc lập với client. Migration thực thi phải là artifact riêng,
chỉ được tạo sau approval riêng. Phần body đề xuất unique partial index trên
`check_ins(previous_check_in_id)` với predicate `previous_check_in_id IS NOT NULL`, giữ nguyên
composite FK `(previous_check_in_id, patient_id)`. Index bao gồm mọi status và legacy, không chỉ
active: C1→C2→C3 hợp lệ vì C2 và C3 có predecessor khác nhau; hai con của C1 không hợp lệ kể cả
khi con đầu đã đóng. Index không tự chứng minh tính hợp lệ của cả graph hay xóa cycle lịch sử.

**HISTORICAL — cập nhật 2026-11-09:** draft khi đó chỉ bổ sung comment về identity, FK, RLS, quyền, invalid index,
timeouts và xử lý COMMIT UNKNOWN; abort guard và body không thay đổi, SQL chưa parser-validate
hoặc thực thi. Test source integration bổ sung C1 closed, predecessor của C2 trong DB, snapshot
history sau conflict và response requeue; test integration chưa chạy. PHPUnit mock
`ReadmissionIdempotencyTest` trên PHP 8.3.36: 4 tests, 13 assertions, 0 failures/errors/skipped
cho replay, payload conflict, successor có sẵn và requeue service. Đây không chứng minh uniqueness
DB hay concurrency. Coverage runtime cho các nhánh waiting/called/withdrawn/no_show và toàn bộ
B-06 vẫn cần kiểm tra riêng; unique predecessor runtime, PostgreSQL integration, Browser E2E NOT RUN.

**HISTORICAL — cập nhật source-only trước independent review:** body draft bổ sung guard catalog cho bảng thường không kế thừa,
quyền đọc/RLS, kiểu và nullability của key, composite self-FK đã validate cùng match/update/delete
và deferrability theo v23; duplicate vẫn dừng trước index. Abort guard và việc không đăng ký setup
được giữ nguyên. PHPUnit 10.5.64/PHP 8.3.36 kiểm tra text source: 3 tests, 28 assertions,
0 failures/errors/skipped; không parse SQL hoặc kiểm tra PostgreSQL. Identity
primary, migration history, index hiện hữu, quyền DDL, quyền/RLS thực tế và timeout/maintenance vẫn
cần operator xác minh; COMMIT UNKNOWN phải đối chiếu trên primary, không tự retry/DROP/REINDEX.
Unique predecessor và B-06 PostgreSQL, Browser E2E: NOT RUN; transaction boundary/Audit Atomicity:
BLOCKED; Phase 3: SOURCE INCOMPLETE.

**Cập nhật sau independent review:** SQL được giữ làm ví dụ trong tài liệu Markdown, không còn
file draft `.sql`; test chỉ kiểm text/cấu trúc và tham chiếu trực tiếp trong hai setup, không chứng
minh control flow PostgreSQL hoặc không có include gián tiếp/bản sao đổi tên. PHPUnit 10.5.64 trên
PHP 8.3.36: 4 tests, 39 assertions, 0 failures/errors/skipped. Trước khi tạo index,
operator bắt buộc kiểm catalog trên primary và đúng schema/table: index cùng mục tiêu khác tên,
index tương đương, định nghĩa không khớp, name collision và index invalid/incomplete. Nếu kết quả
không rõ phải dừng; không tự DROP, REINDEX hoặc sửa. Ví dụ SQL không tự bảo đảm schema drift này.
SQL/PostgreSQL chưa chạy; các trạng thái NOT RUN/BLOCKED/SOURCE INCOMPLETE giữ nguyên.

Trước rollout, chủ sở hữu dữ liệu phải khảo sát read-only trên primary, với quyền/RLS đã xác minh,
nhóm **mọi** row theo predecessor khác null và kiểm các nhóm >1, FK/schema/index thực tế, writer
khác và invalid index tồn tại. Không chọn/xóa/sửa survivor tự động: dừng và có kế hoạch xử lý dữ
liệu lịch sử được owner chấp thuận. Sau đó review phiên bản migration, isolation, quyền DDL của
deployment operator riêng với fixture role, lock/maintenance và race giữa precheck với index build.
Draft chọn `SHARE` lock trước duplicate check và non-concurrent index trong cùng transaction; lock
chặn writer trong lúc quét/build và có thể gây gián đoạn, cần owner deployment review. `row_security=off`
phải lỗi nếu role bị policy che dữ liệu; không thay thế xác minh effective RLS, quyền, schema `public`
và target identity. Duplicate, thiếu quyền, tên index đụng hoặc build lỗi phải dừng transaction;
`ROLLBACK` trước commit không xóa dữ liệu. Sau commit, rollback schema chỉ được thiết kế/duyệt riêng:
gỡ index làm mất uniqueness và không tự hoàn tác dữ liệu; không tự gỡ hoặc chạy lại khi COMMIT UNKNOWN.
Nếu chọn build concurrent thay thế, xét yêu cầu ngoài transaction, failure để lại invalid index và đối chiếu
định nghĩa index trước khi tiếp tục; không coi `IF NOT EXISTS` là proof. Không cấp DDL cho runner
hoặc fixture role. Khi unique violation xảy ra, transaction phải rollback và trả conflict có kiểm
chứng; Cake `QueryException` cast previous code thành int. `runIdempotent` không còn map mọi `23505`
thành `OPERATION_CONFLICT`, vì không có diagnostic nguồn constraint đủ tin cậy; lỗi chưa phân loại
được propagate. Conflict nghiệp vụ được xác định qua guard riêng vẫn giữ nguyên; chưa xác minh
driver/response thực tế.
Không coi mọi 23505
là bằng chứng successor đã tồn tại; đối chiếu graph và idempotency trên primary.

**HISTORICAL — review trước transactional audit writer:** `runIdempotent` truyền connection transaction vào các câu write check-in,
queue, counter và event. `transitionQueue` hiện yêu cầu đúng một row được update theo id/status/version
trước insert event; nếu không, ném `OPERATION_CONFLICT`. Event insert lỗi trong callback làm Cake
`transactional()` rollback callback. `AuditLogger` lấy table qua locator và `saveOrFail()` có atomic
save riêng; table source không khai báo connection riêng và app source có datasource default, nhưng
chưa chứng minh hai connection là cùng instance trên deployment hoặc atomicity của nested save.
Cần kiểm identity connection, callback và failure injection: sau close C1, insert C2, increment counter,
insert Q2, event, audit và update ledger; lỗi ở mỗi bước phải không để partial write khi cùng transaction.
Lỗi/đứt kết nối khi commit không được mặc định rollback: giữ request/actor/key/payload hash và evidence,
dừng retry, xác minh primary, session cũ đã kết thúc, RLS/visibility và đối chiếu ledger + C1/C2/Q1/Q2
+ event/audit. Phân loại COMMITTED, NOT_COMMITTED, CONFLICT hoặc INDETERMINATE theo contract chính;
thiếu visibility hoặc bằng chứng atomic audit → INDETERMINATE.

**Số và thứ tự:** scope allocator là một counter row theo ngày clinic, không theo doctor/room;
unique `(service_date, queue_number)` bảo vệ các row hiện tồn tại. Counter rollback có thể tái sử
dụng số chưa commit; xóa/sửa counter, writer ngoài allocator hoặc queue cũ bị xóa cần policy và
kiểm soát riêng. Owner xác nhận “cuối hàng chung” theo thứ tự số toàn clinic cùng ngày, không
cam kết FIFO dispatch. Với counter không thấp hơn max và mọi writer tuân thủ, số mới phải lớn hơn
mọi số đã commit cùng ngày tại thời điểm allocator tuần tự hóa. Đây chỉ là thứ tự số, không mặc định
FIFO waiting hay thứ tự doctor dispatch: source dispatch theo `called_at` rồi number. Timezone/rollover
vẫn cần kiểm tra. Owner định nghĩa số cấp phát chính thức là số đã commit thành công;
số transaction rollback có thể tái sử dụng, không phải số chính thức. Phải đo thứ tự quan sát trong
kiểm thử, không suy từ Q2 > Q1.

**Ma trận idempotency/concurrency:** cùng actor/key/payload replay ID sau commit; cùng actor/key
khác payload conflict; actor khác dùng ledger riêng nhưng writer service vẫn cùng patient lock.
Khóa patient và lookup successor không bảo vệ writer bỏ qua service; proposed unique index là
barrier DB sau khi được triển khai. Replay sau withdraw trả cùng ID với trạng thái resource hiện
tại, không phải snapshot trước withdraw. Test async hiện tại không chứng minh transaction overlap;
cần barrier/failure injection và đối chiếu primary sau COMMIT UNKNOWN.

**Coverage còn thiếu:** controlled hai writer (bao gồm writer không dùng lock) cạnh tranh cùng C1;
skip/readmission theo cả hai thứ tự lock; conditional update 0 rows không ghi event; audit failure
rollback; multiple doctors/rooms và rollover; payload/key/actor mismatch; replay sau withdraw; và
reconciliation có đầy đủ/thiếu visibility. Unit mock chỉ chứng minh nhánh code, không chứng minh DB.

### Source writer và connection map — review 2026-11-09

| Writer trong source đã rà | Ghi | Allocator/giới hạn |
|---|---|---|
| `checkInAppointment`, `createWalkIn`, `readmission` trong [service](../../backend/src/Service/ClinicOperationsService.php) | C/Q; chỉ readmission truyền C1 làm previous. | Cả ba gọi `createCheckInAndQueue` và allocator theo ngày; readmission giữ các nhánh ngoài skipped theo quyết định owner. |
| [schema v23](../../database/migrations/schema_v23_reception_operations.sql#L425) | Backfill C/Q legacy từ appointment, rồi đồng bộ counter lên max. | Backfill tính `ROW_NUMBER`, không dùng allocator service; cần maintenance/no-writer và kiểm schema/constraint deployment. |
| [integration fixture](../../backend/tests/TestCase/Integration/Phase3OperationsIntegrationTest.php#L2830) | Insert legacy C; fixture encounter insert C/Q và counter. | `allocateFixtureQueueNumber` lặp lại cùng UPSERT, không gọi helper service; test fixture không phải production writer được xác thực. |
| ORM tables | Khai báo association/table; không tìm thấy call site tạo C/Q qua ORM trong `backend/src`. | Không chứng minh client, jobs, stored procedure, deployment extension, external ETL hoặc SQL động ngoài source không ghi. |

Tìm kiếm bao phủ source `backend/src`, tests, `database` và `infrastructure` bằng tên bảng/association,
không chứng minh toàn bộ writer deployment; phải inventory triggers/functions, grants, jobs, ETL,
client ngoài source và effective privileges. `appointments.queue_number` legacy là trường khác với
`queue_entries.queue_number`; backfill v23 dùng dữ liệu appointment và gán lại thứ tự theo ngày.

| Dữ liệu B-06 | Connection từ source | Giới hạn |
|---|---|---|
| Idempotency row | `ClinicOperationIdempotency` table connection, mở `transactional`. | Khóa scoped actor/operation/key; commit và driver thực tế chưa đo. |
| Lock/đóng C1, insert C2, counter, insert Q2, event Q2, update ledger | Cùng đối tượng `$connection` truyền vào callback/helper. | Cùng transaction theo source; C1 close update kiểm tra đúng một row (xem cập nhật bên dưới). Sequence `BIGSERIAL` của ID không rollback như counter table. |
| Schedule read | `DoctorSchedules` table lấy connection riêng qua locator. | Là read, không được chứng minh cùng instance/snapshot của transaction. |
| Audit `readmit_patient` — HISTORICAL | `new AuditLogger()` lấy `AuditLogs` từ locator, gọi `saveOrFail`. | Không truyền `$connection` trong implementation cũ. Cake table mặc định dùng `ConnectionManager::get('default')` và save mặc định atomic; không chứng minh cùng instance hay rollback chung. Xem cập nhật implementation bên dưới. |

Trong [Cake transaction](../../backend/vendor/cakephp/cakephp/src/Database/Connection.php#L713),
exception từ callback dẫn tới rollback; exception khi commit không chứng minh rollback. Source
`QueryException` bọc `PDOException`, cast SQLSTATE sang int; `23505`, `23503` và các lỗi chưa
phân loại khác phải propagate. Chưa có diagnostic constraint name tin cậy, nên không
nhận diện riêng duplicate predecessor bằng conflict chung hay thông điệp DB.

### Test design — chưa chạy và không phải approval runtime

Các test dưới đây chỉ được phép triển khai/chạy trong synthetic scope đã được review riêng về sau;
không dùng DB hiện hữu, không bypass trigger/RLS/constraint, không gửi dữ liệu thật, không tự cleanup
để che sai lệch. Test concurrency cần hai connection độc lập, barrier xác nhận lock/overlap và ghi
nhận commit; async HTTP đơn thuần không đủ. Test source hiện có cho payload conflict/replay sau
withdraw, old-event snapshot và conditional update chỉ là assertion chưa được runtime xác minh.

| ID | Thiết kế và assertion bắt buộc |
|---|---|
| UQ-1 | Sau migration được phê duyệt trong môi trường riêng: hai writer không cùng patient lock insert child cùng C1, bao gồm một child đã closed; đúng một commit, writer còn lại unique violation, tổng đúng một child. Test C1→C2→C3 hợp lệ và child khác patient bị composite FK từ chối. |
| UQ-2 | Trên bản sao synthetic có duplicate trước build: precondition dừng, không có index mới, data snapshot không đổi. Đồng thời thử insert cạnh tranh trong khi migration giữ SHARE lock; kiểm build/commit hoặc refusal, không có cửa sổ duplicate. Test sai RLS/thiếu quyền và index tên trùng phải fail-closed. |
| TX-1 | Inject exception sau từng mốc: ledger insert, close C1, insert C2, counter increment, insert Q2, event insert, audit save, ledger update và trước commit. Trên primary sau rollback xác minh C1/Q1/event cũ nguyên vẹn, không C2/Q2/event/audit/ledger mới, counter về baseline; ID `BIGSERIAL` gap được phép. |
| TX-2 | Force conditional UPDATE ảnh hưởng 0 row: conflict, không insert event/audit hoặc đổi Q1. Cũng inject event insert failure và audit save failure, xác minh mọi write rollback; đo identity connection và transaction depth của audit trước kết luận atomic. Unit mock không thay thế test DB. |
| TX-3 | Cắt kết nối tại commit có kiểm soát, không retry: xác minh session cũ kết thúc, primary, visibility/RLS và nhất quán ledger/graph/event/audit. Phân loại COMMITTED, NOT_COMMITTED, CONFLICT hoặc INDETERMINATE theo contract; thiếu evidence/atomic audit không suy từ một row. |
| RACE-1 | Cùng Q1 `called`, ép skip giữ lock trước: skip commit rồi readmission quan sát `skipped`, hai action thành công, Q1 vẫn skipped và có đúng một successor. Đảo thứ tự: readmission commit trước theo policy nhánh `called`, Q1 withdrawn, skip conflict; không phân loại outcome này là B-06. Xác minh graph, event, actor, reason, timestamps và rollback từng loser. |
| RACE-2 | Hai actor khác nhau và key khác cùng C1 `skipped`: xác nhận lock overlap, một successor commit; request còn lại conflict/serialization failure tùy isolation, không khẳng định chính xác HTTP nếu lỗi chưa được map. Cùng actor/key/payload replay ID; payload khác conflict; replay sau Q2 withdrawn trả cùng ID với current status; requeue 409 không đổi graph/event/audit. |
| NUM-1 | Readmission và walk-in đồng thời ở hai doctor **và room khác nhau**, cùng service date, kiểm counter baseline≥max và mọi số sau commit duy nhất, Q2 sau toàn bộ số đã commit trước allocation theo number order. Không suy FIFO dispatch; kiểm UI ordering và dispatch riêng. |
| NUM-2 | Buộc allocation rollback, đối chiếu counter rồi cấp lại: cho phép reuse số chưa commit, không trùng các số đã commit; test qua nửa đêm Asia/Ho_Chi_Minh, counter thấp hơn max và writer ngoài allocator. Một unique hiện hữu chỉ ngăn collision với row còn tồn tại, không chứng minh ledger số commit đã xóa. |
| ERR-1 | Với driver thực tế, unique `23505` chưa xác định nguồn và `23503`/permission/connection errors propagate; guard nghiệp vụ xác định trả conflict riêng. Capture diagnostic được review, không log dữ liệu nhạy cảm; không kết luận nhầm constraint successor. |

### Review bổ sung: migration, connection và bằng chứng cần thiết

**Lịch sử và precondition:** `database/setup.sql` và `database/migrations/production_setup.sql`
đều liệt kê đến v25; v23 tạo C/Q, composite FK và backfill, còn v24/v25 không thêm unique
predecessor. `CREATE TABLE IF NOT EXISTS` trong v23 không chứng minh schema hiện hữu có đủ
constraint. Draft chưa được include trong setup, không có version deployment và vẫn cố ý abort.
Chỉ review body, không gỡ guard hoặc chạy trong giai đoạn này. Trước khi một migration khả thi
được phê duyệt, operator phải xác minh primary/DB identity, schema và OID của **đúng** relation
được application dùng; `public.check_ins` trong draft là giả định, không proof `search_path` của
service trỏ cùng bảng. Phải xác minh bảng, cột nullable và kiểu, FK composite thực sự validated,
parent unique key, triggers/partitioning, index hiện hữu, quyền và role inheritance trên target.
RLS/owner/BYPASSRLS, FORCE RLS và `row_security` phải được review: `SET LOCAL row_security=off`
không cấp bypass, và lỗi khi policy có thể lọc row không chứng minh identity hoặc visibility.
Role đủ quyền nhìn toàn bộ row, không chỉ có quyền select, phải được xác minh độc lập; nếu không
thể chứng minh thì dừng trước write. Không giả định schema source hoặc count 0 chứng minh sạch.

Draft đề xuất `READ COMMITTED`, `SHARE` table lock rồi quét duplicate trước `CREATE UNIQUE INDEX`
non-concurrent trong cùng transaction. Khi đúng relation và không có partition/writer ngoài phạm vi
lock, precheck sau lock chờ các writer trước đó và snapshot statement mới quan sát commit của họ;
writer sau bị chặn tới commit/rollback. Xác minh lại với PostgreSQL version và partition topology;
lock có thể gây gián đoạn và cần maintenance review. Index build tự kiểm uniqueness, nhưng không
thay thế precondition/visibility chứng minh dữ liệu lịch sử. Duplicate, thiếu quyền, tên index đụng,
lock timeout, crash hoặc bất kỳ lỗi nào: abort, không chọn/xóa/sửa survivor. Runner phải stop-on-error,
xác nhận rollback và giải phóng session; không coi client tiếp tục hoặc response là proof commit.
Trước commit rollback giải phóng lock và bỏ DDL chưa commit. Khi commit timeout/mất kết nối, dừng
và phân loại INDETERMINATE cho tới khi primary, session cũ và catalog được xác minh; không tự retry.

**Index invalid/incomplete — thiết kế quan sát, chưa chạy:** sau failure hoặc COMMIT UNKNOWN,
operator read-only đối chiếu `pg_namespace`, `pg_class` và `pg_index` theo OID của relation/schema
đúng, tên index và quyền catalog; ghi `indisunique`, `indisvalid`, `indisready`, `indislive`,
`indcheckxmin`, `pg_get_indexdef`, `pg_get_expr(indpred, indrelid)`, key columns, access method,
index/table OID và constraint dependencies; kiểm trạng thái partition/index con nếu có. Đối chiếu
với định nghĩa được review, không dựa riêng tên hay `IF NOT EXISTS`; catalog snapshot phải trên
primary sau khi session cũ kết thúc. `indisvalid`/`indisready`/`indislive` không đủ một mình để
chứng minh đúng predicate, mọi partition hoặc dữ liệu không vi phạm. Index invalid, không ready,
sai định nghĩa, thiếu visibility, session còn chạy hoặc catalog bất nhất → dừng và báo CONFLICT/
INDETERMINATE tùy evidence. Draft non-concurrent transactional build không dự kiến để lại index
từ transaction rollback đã xác nhận; index invalid có thể là artifact có sẵn hoặc từ build concurrent
khác. Không tự gỡ/reindex, không tự sửa dữ liệu hoặc retry. Sau commit, bất cứ DROP/rebuild làm
mất hoặc thay đổi uniqueness đều cần approval riêng và kế hoạch lock/writer/rollback.

**Các cấu hình connection được source hỗ trợ:** [app.php](../../backend/config/app.php#L50) khai
báo một datasource `default` PostgreSQL, nhận tham số qua env; [bootstrap.php](../../backend/config/bootstrap.php#L101)
đăng ký datasource đó. Chỉ đọc source, không đọc file môi trường. Không tìm thấy alias/override
table cho `AuditLogs` hay `ClinicOperationIdempotency` trong application source đã rà. Cake vẫn hỗ
trợ locator/table được inject, `setConnection`, alias `ConnectionManager`, nhiều datasource và
read/write driver; deployment/plugin/test có thể cấu hình khác. `QueueService` tạo datasource
`notification_audit` riêng cho notification, không phải proof B-06 `AuditLogger` dùng connection đó.

**HISTORICAL — trace trước transactional audit writer:** `runIdempotent` lấy connection từ table idempotency; callback truyền **cùng đối tượng**
cho close C1, create C2/Q2, daily counter, event và ledger. `audit()` lại tạo `new AuditLogger`;
logger dùng locator riêng và `AuditLogs->saveOrFail()` mặc định atomic. Cake locator mặc định lấy
`ConnectionManager::get('default')` có registry cache: với các table mặc định chưa bị override và
alias ổn định, chúng nhận cùng object; `saveOrFail` mở nested transaction trên object đó, không tự
commit transaction ngoài. Đây là kết luận **có điều kiện**, không chứng minh mọi cấu hình hoặc
rollback trên deployment. Locator inject vào service không được truyền sang logger; nếu hai table
khác connection, audit có thể commit độc lập và để lại audit khi callback khác rollback.
Savepoint, callback/model hook và kết quả commit/rollback cũng cần kiểm tra. `DoctorSchedules` read
lấy table connection riêng, không thể giả định cùng snapshot.

**Phương án source an toàn được đề xuất trong review trước:** yêu cầu audit B-06 dùng chính connection object
transaction đã truyền, không âm thầm fallback. Có thể inject audit writer với connection rõ ràng hoặc
kiểm tra `AuditLogs->getConnection() === $connection` và fail trước bất kỳ domain write nếu khác;
không gọi `setConnection` trên table instance dùng chung mà chưa review ảnh hưởng request khác.
Giữ failure audit là exception làm rollback, không catch rồi báo thành công. Nếu audit buộc ở DB
khác, cần thiết kế transactional outbox trong cùng DB và semantics delivery riêng, không gọi đó là
atomic audit insert. Cần unit test locator khác/connection khác, integration failure injection từng
mốc TX-1/TX-2, chứng minh object identity, same physical transaction, nested-save behavior, hooks và
commit uncertainty trước khi nói atomicity PASS. Tình trạng implementation hiện tại được cập nhật ngay dưới đây.

**Cập nhật implementation tiếp theo:** `ClinicOperationsService` dùng locator của chính service,
kiểm tra object connection của `AuditLogs` trước mỗi transaction entry và truyền connection vào mọi
audit call; writer transactional yêu cầu transaction đang active, kiểm tra lại identity,
và save với `atomic=false` để không mở hoặc commit nested transaction. Hai đường tạo patient ORM
cũng kiểm tra connection table trước write. `AuditLogger::log` cũ vẫn dùng save options mặc định
cho các caller ngoài service. Mismatch hoặc thiếu transaction ném exception; không fallback connection.
Thay đổi này là bảo đảm ở source đối với connection object, không chứng minh trạng thái transaction
vật lý, hooks, savepoint, rollback hay sự cố commit trên deployment. Audit DB khác bị từ chối; nếu
cần audit DB riêng, phải thiết kế outbox cùng domain DB, delivery/idempotency/reconciliation riêng.
Các unit test mock/stub chỉ kiểm tra control flow, không chứng minh audit record thực sự rollback.

**Cập nhật transaction guard:** mỗi transaction tạo `TransactionalAuditWriter` cố định một `AuditLogs`
table và connection, kiểm identity trước `transactional()`, kiểm active/identity trước callback,
trước và sau audit save và trước khi callback kết thúc. `runIdempotent` kiểm lại sau pre-replay và
trước/sau callback nghiệp vụ. `inTransaction()` là cờ Cake, không chứng minh physical transaction.
Lỗi 23505 không xác định nguồn được propagate, không retry; chưa chứng minh constraint nào gây lỗi.

**Cập nhật 2026-11-09 — patient boundary và commit blocker:** hai đường tạo patient dùng chung
`savePatientWithAuditGuard`: sau `newEntity()` kiểm writer identity và `inTransaction()`, sau đó
kiểm `Patients->getConnection()` cùng object transaction trước `saveOrFail()`. Không mutate table
connection, không fallback. Đây là guard trước save, không chứng minh callback bên trong save không
thay connection hoặc tự commit; `inTransaction()` là cờ Cake chứ không chứng minh transaction vật lý.

`transactionalWithAudit` **chưa đổi commit semantics**. Cake `transactional()` bỏ qua return false
của `commit()`; lỗi commit thường propagate, không retry callback, nhưng không đủ bằng chứng kết quả
commit hoặc rollback. Callback exception khiến Cake gọi `rollback(false)`; với transaction cha,
savepoint hoặc nested rollback marker có thể ảnh hưởng cha. `commit()` có thể ném từ driver hoặc
after-commit callback; không thể suy rollback hay quyết định transaction cha từ exception đó.
Cần contract ownership/nested/savepoint và thiết kế fail-closed riêng trước khi triển khai wrapper
để phân loại `COMMIT_UNKNOWN`; không tự retry hoặc rollback sau commit failure, không sửa vendor.

Test source mới dùng PHPUnit mocks cho thay đổi connection/transaction trong `newEntity()`, cấm save
khi guard thất bại, commit exception, callback exception và nested success mô phỏng. Test commit false
là **characterization** ghi nhận lỗi Cake đang bỏ qua false, không phải acceptance test; phải thay
bằng assertion `COMMIT_UNKNOWN` khi thiết kế an toàn được triển khai. Các test này chưa chạy.
PHP 8.2.12 `-l` đã chạy thành công cho service và hai file test mới; `git diff --check` cho tracked
files và kiểm trailing whitespace riêng bốn file gói A thành công. Bốn stub in-memory chạy thành công:
guard hợp lệ, patient connection đổi, transaction inactive và audit connection đổi; đây không phải
PHPUnit hay Cake ORM thật. PHPUnit trên PHP >= 8.3 và PostgreSQL integration đều NOT RUN. SOURCE INCOMPLETE;
không kết luận audit atomicity, physical rollback hoặc Phase 3 PASS.

**Cập nhật 2026-11-09 — PHPUnit độc lập và ownership blocker:** đoạn trên về PHPUnit NOT RUN là
HISTORICAL. PHP 8.3.36 x64 CLI độc lập tải từ PHP Windows, đối chiếu SHA-256 bản phát hành;
Composer `check-platform-reqs` cho vendor hiện tại thành công. PHPUnit 10.5.64 chạy bốn nhóm
`AuditLoggerTransactionTest`, `PatientAuditBoundaryTest`, `ClinicOperationsCommitBehaviorTest`,
`ClinicOperationsIdempotencyErrorTest` sau guard: 24 tests, 76 assertions, thành công. Test dùng mock;
`commit=false` và rollback exception là characterization hành vi cũ, không chứng minh contract mới.
Không chạy PostgreSQL integration.

Contract mới yêu cầu chỉ quản lý transaction do helper sở hữu chưa được triển khai đầy đủ.
Cake `Connection::begin()` bỏ qua bool driver; driver có thể nhận PDO transaction có sẵn ngay cả
khi cờ Cake inactive. `Connection::rollback()` bỏ qua bool rollback driver. Chưa có cơ chế chứng minh
connection độc quyền/ownership transaction vật lý và không bị callback thay đổi. Không thay wrapper
bằng kiểm tra cờ Cake hoặc bắt exception chung rồi giả định ownership, rollback hay commit.
Wrapper hiện tại từ chối trước write khi Cake `inTransaction()` đã active, nhưng chưa phát hiện đủ
transaction PDO không được Cake quản lý. Wrapper vẫn dùng `transactional()` và vẫn bỏ qua
commit false, chưa phát `COMMIT_UNKNOWN`; không áp dụng contract mới trong production như thể đã
hoàn thành. Cần thiết kế boundary quản lý connection độc quyền và commit/rollback acknowledgement
được kiểm chứng trước khi triển khai. Chưa tuyên bố audit atomicity hoặc Phase 3 PASS.

**Cập nhật 2026-11-09 — queue event unit độc lập:** PHPUnit 10.5.64 trên PHP 8.3.36 chạy
`ClinicOperationsQueueTransitionTest`: 5 tests, 28 assertions, thành công. Mock xác minh update
0 hoặc 2 rows không ghi event, transition không hợp lệ không gọi execute, event insert lỗi propagate,
và event skipped có status, number, actor, reason, key dự kiến. Đây không chứng minh rollback,
concurrency, timestamp từ database hoặc B-06; PostgreSQL integration và Browser E2E vẫn NOT RUN.

**Cập nhật 2026-11-09 — đóng predecessor:** `readmission()` dùng `closePreviousCheckIn()` cập nhật
C1 có điều kiện `status = active` và yêu cầu đúng một row trước khi tạo successor; nếu không, ném
`CHECK_IN_NOT_ACTIVE`. Nhánh C1 đã đóng vẫn giữ semantics trước đó. PHPUnit mock trên PHP 8.3.36:
`ReadmissionCloseCheckInTest`, 4 tests, 43 assertions, 0 failures/errors/skipped; kiểm metadata close,
row count 0/2 và readmission skipped dừng trước insert C2 khi close thất bại. Không chứng minh
rollback, concurrency, số queue hoặc trạng thái persisted; PostgreSQL integration vẫn NOT RUN.

**Writer inventory bổ sung:** trong SQL migration source đã rà, trigger v23 cho event append-only
và medical-record immutability, trigger v17 cho appointment overlap/audit immutability; không thấy
trigger/function source tạo C/Q hoặc tăng daily counter. Notification job/`QueueService` xử lý
notification queue khác, không phải queue khám theo các call site đã rà. Đây là kết quả tìm kiếm
source, không loại trừ dynamic SQL, plugin/extension, lịch sử schema deployment, DB-side job, client
khác hoặc quyền INSERT/UPDATE/DELETE/TRUNCATE của external writer. Phải inventory grants/RLS,
functions/triggers/jobs và topology thực tế trước khẳng định mọi writer dùng allocator. Unique
daily chỉ bảo vệ các row hiện có; counter bị reset/thay đổi hoặc xóa row đã commit có thể cho reuse
số đã cấp. Chính sách số đã commit yêu cầu bảo vệ counter, cấm/kiểm soát xóa và reconciliation,
không chỉ unique index. `now()` lấy Asia/Ho_Chi_Minh cho service date; cần test quanh midnight,
request chờ lock qua ngày và clocks cấu hình, không giả định timestamp DB/session giống clinic time.

## 3. DoctorProfiles: schema, authorization và UI

`doctors` là định danh bác sĩ/role link qua `user_id`, specialty, employment; `doctor_profiles`
là bảng riêng `doctor_id` vừa PK vừa FK tới doctors (`ON DELETE CASCADE`), bắt buộc
`display_name`; các trường khác có default/nullable theo [schema](../../database/migrations/schema.sql#L120).
[DoctorsTable](../../backend/src/Model/Table/DoctorsTable.php#L12) hasOne,
[DoctorProfilesTable](../../backend/src/Model/Table/DoctorProfilesTable.php#L8) belongsTo;
không thấy entity DoctorProfile chuyên biệt trong `backend/src/Model/Entity`. FK chỉ yêu cầu
doctor nếu profile tồn tại; schema không bắt buộc mỗi doctor có profile.

- B-08: quyền queue dựa vào role/user→doctors và `doctor_id` của queue, không đọc profile trong
  [doctor controller](../../backend/src/Controller/Api/Doctor/ClinicOperationsController.php#L29)
  và [accept](../../backend/src/Service/ClinicOperationsService.php#L948). Tuy nhiên UI lễ tân
  gọi `/doctors`; [DoctorsController](../../backend/src/Controller/Api/DoctorsController.php#L15)
  contain profile, [dashboard validator](../../frontend/src/pages/reception/Dashboard.tsx#L97)
  chấp nhận property thiếu nhưng **không chấp nhận null**; intake có fallback tên theo ID
  ([source](../../frontend/src/pages/reception/ReceptionIntakePanel.tsx#L155)). Source Cake trong
  vendor cho thấy joined missing association được hydrate thành null theo điều kiện nêu trong
  phụ lục mới; actual API response chưa chạy, không thể khẳng định B-08 chạy không profile.
- B-09: [record authorization](../../backend/src/Controller/Api/MedicalRecordsController.php#L50)
  kiểm tra patient/doctor user ownership và admin grant, không dựa display_name; truy vấn chứa
  Doctors.DoctorProfiles. Đường serialize mặc định cho thấy null có thể xuất hiện; login `/doctor`
  gọi overview chứa profile. Vì vậy không khẳng định UI end-to-end không cần nếu chưa chạy.
- Đề xuất **fixture tối thiểu để loại rủi ro này trong source specification**, không phải kết quả
  bắt buộc DB: một row mỗi D/D2 gồm `doctor_id` và synthetic `display_name` marker, không cần
  qualifications/experiences suy đoán. B-08/B-09 mỗi case 2 rows nếu lựa chọn này được reviewer
  chấp thuận; draft và bảng count hiện tại **chưa thực hiện**, nên chưa cập nhật count thành fact.
  Với B-03–B-07 cùng UI directory, nhu cầu profile cần rà tương tự. `doctor_profiles` cũng được
  INNER JOIN tìm alternative ở [late assessment](../../backend/src/Service/ClinicOperationsService.php#L1597);
  điều đó không chứng minh cần profile cho target doctor trong mọi case. Cần offline serialization
  test phù hợp và runtime về sau, không seed bảng vì phỏng đoán.

## 4. Đặc tả fixture SQL và refusal — chưa triển khai

| Mốc | Điều kiện bắt buộc / từ chối |
|---|---|
| Trước connect và trước write | Operator độc lập xác minh scope synthetic mới, primary/cluster/database identity, network isolation, API/frontend deployment identity, role phù hợp và approval đúng case, hiệu lực; chứng minh không writer khác kể cả worker. Không có hoặc đổi evidence → từ chối, không viết. Role không DDL/admin/superuser/BYPASSRLS, không disable/bypass trigger/constraint. Chỉ attestation chữ ký/chứng nhận không tự chứng minh no-writer. |
| Input | Validate run ID `^[0-9a-f]{32}$`, allowlist B-01…B-09, marker canonical, typed positive IDs sinh từ insert, lengths/schema, bcrypt hash và synthetic credentials qua kênh được review, case/date/time/threshold/room/availability và exact mapping. Sai, thiếu, trùng, hết giờ an toàn → dừng trước write; không echo values bí mật. |
| Uniqueness | Cùng session/transaction kiểm marker, user email, slug, license, patient contact/name và generated case mapping chống trùng theo exact/normalized rules được review, kiểm DB constraints. Do patient contact/name không unique, chỉ query `NOT EXISTS` không chống race; cần exclusion/cách chứng minh no-writer cho toàn thời gian write. Không có → từ chối trước write. |
| DML | Chỉ các bảng/count trong contract và profile khi được review; không seed check-in/queue/encounter trực tiếp. Validate same-case FK, target input, capacity/overlap, trigger và snapshot trước write; reject nếu thiếu proof. Không `DROP`, `TRUNCATE`, reset hay migration. |
| Trước COMMIT | Verify chính xác counts và set ID/ownership/FK của từng bảng, marker, record/status, generated identifiers, output map adapter đầy đủ; không dựa `RETURNING` riêng hoặc count tổng. Nếu lệch, rollback và xác minh rollback; rollback lỗi/mất kết nối → INDETERMINATE. Dữ liệu chia sẻ như sequence cũng cần evidence và được nêu phạm vi. |
| Sau COMMIT | Có ACK chắc chắn từ đúng session + đối chiếu independent primary, hoặc marker/ledger atomic đáng tin sau review; chưa có ledger như vậy trong draft. Output map chỉ phát hành sau xác minh outcome: case, marker, IDs/labels synthetic, FK và counts; secrets cấp kênh riêng, không in/log. |
| COMMIT UNKNOWN | Dừng, giữ evidence, xác minh primary/session cũ đã kết thúc và quan sát nhất quán; không có row đơn lẻ không chứng minh rollback. Phân loại COMMITTED / NOT_COMMITTED / CONFLICT / INDETERMINATE theo contract chính; không tự retry/xóa hoặc tiếp tục khi chưa xác định. Sequence gap không là proof commit. |

**Tình trạng:** đây là đặc tả, không có cơ chế hiện tại chứng minh identity/no-writer, input
transport, assertions, output mapping, primary/session completion hay atomic ledger; guard SQL
không được bỏ. Syntax, CTE, isolation và semantics vẫn chưa xác minh bởi PostgreSQL/parser.

## 5. Schema evidence matrix

Mọi row dưới đây đều cần kiểm chứng deployment: migration đã áp dụng đúng version, schema/search
path, `pg_constraint`/validation, indexes, trigger enable/function/owner, privileges/RLS,
settings/timezone/primary. Source chỉ nói mục tiêu/implementation; không chứng minh state đích.

| Phạm vi | Nguồn (file:vị trí) | Source xác minh và tác động | Deployment-only / phần chưa biết |
|---|---|---|---|
| User/role/specialty | [schema](../../database/migrations/schema.sql#L13), [specialties](../../database/migrations/schema.sql#L52) | email/phone unique, role check, slug unique; case phải unique theo DB. Application role không phải DB role. | Effective roles, constraints/collation và auth implementation thực. |
| Patient | [schema](../../database/migrations/schema.sql#L66), [v22](../../database/migrations/schema_v22_patient_medical_history_provenance.sql#L1), [v23](../../database/migrations/schema_v23_reception_operations.sql#L1), [ORM](../../backend/src/Model/Table/PatientsTable.php#L10) | user FK/unique; v23 nullable; patient_code generated/index unique; gender check. Contact/name không có unique đã thấy; ORM validator không bảo đảm direct SQL. | Applied schema, alternate indexes/constraints, effective visibility; generated ID/sequence. |
| Doctor/profile/schedule | [schema](../../database/migrations/schema.sql#L120), [schedule](../../database/migrations/schema.sql#L161), [v23](../../database/migrations/schema_v23_reception_operations.sql#L20), [ORM](../../backend/src/Model/Table/DoctorProfilesTable.php#L8) | doctor user unique/FK, specialty FK, profile doctor PK/FK, display_name not null; schedule doctor FK, day/shift check/unique, composite identity; profile count unresolved mục 3. | FK action, profile serialization, effective availability/time và additional constraints đích. |
| Appointment | [schema](../../database/migrations/schema.sql#L179), [v17](../../database/migrations/schema_v17_appointment_idempotency_and_overlap.sql#L57), [v23](../../database/migrations/schema_v23_reception_operations.sql#L25) | P/D/specialty FK, status check, schedule composite FK; trigger advisory `(4,date),(1,doctor),(2,patient)`, overlap/capacity; completed tính capacity, cancelled/no_show không. Clinic settings có ảnh hưởng. | Enabled trigger/function, capacity, timezone, locks và indexes thực; constraints có thể khác hoặc `NOT VALID`. |
| Check-in | [v23](../../database/migrations/schema_v23_reception_operations.sql#L89) | P/D/actor FK, composite appointment P/D, previous check-in same P; source/reentry/lifecycle checks, active uniqueness. B-06 phải chứng minh linkage. | Constraints/partial indexes hiệu lực, actor retention và dữ liệu trước đó. |
| Queue/event | [v23](../../database/migrations/schema_v23_reception_operations.sql#L156), [event](../../database/migrations/schema_v23_reception_operations.sql#L215), [service](../../backend/src/Service/ClinicOperationsService.php#L1911) | unique check-in, daily number, composite check-in/doctor + schedule/doctor, status/room, event actor/reason/unique key; check version/order và daily sequence shared. | Trigger/index enable, extra writes, role SELECT visibility; không coi timestamp/ID là total order. |
| Encounter/record/grant | [v23](../../database/migrations/schema_v23_reception_operations.sql#L245), [record](../../database/migrations/schema_v23_reception_operations.sql#L341), [v24](../../database/migrations/schema_v24_phase3_supplementary_policies.sql#L3), [base record](../../database/migrations/schema.sql#L240) | Composite encounter→queue/check-in/doctor and check-in/patient, one active/doctor; record appointment unique, encounter link/status/confirmation checks; grant admin/patient FK active unique. API ownership khác DB role. | Applied constraint validation, RLS/grants và actual ownership, record access, other policies. |
| Append-only/immutability | [v17](../../database/migrations/schema_v17_appointment_idempotency_and_overlap.sql#L136), [v23](../../database/migrations/schema_v23_reception_operations.sql#L622) | Source trigger chặn audit/event/addenda update/delete, confirmed record mutation; không sửa history để test. | Enabled state, function security/owner và bypass thực; không kết luận an toàn chỉ từ DDL source. |
| Idempotency/audit | [v23](../../database/migrations/schema_v23_reception_operations.sql#L320), [v24](../../database/migrations/schema_v24_phase3_supplementary_policies.sql#L30), [AuditLogger](../../backend/src/Service/AuditLogger.php#L16) | Unique actor/operation/key, audit FK actor; operation/resource dùng correlation có điều kiện. Không lộ metadata/key. | request_id capture, transaction sharing và complete log path cần xác minh; audit null entity không có marker. |
| Sequence | [base BIGSERIAL](../../database/migrations/schema.sql#L13), [daily](../../database/migrations/schema_v23_reception_operations.sql#L156), [allocate](../../backend/src/Service/ClinicOperationsService.php#L1770) | BIGSERIAL nextval không rollback; `queue_daily_sequences` là **row upsert transactionally**, không phải PostgreSQL sequence, cùng ngày shared. Không suy commit từ gap. | Sequence ownership/grants/current values, shared writers, isolation và rollback thực. |
| Advisory locks | [v17](../../database/migrations/schema_v17_appointment_idempotency_and_overlap.sql#L69), [patient identity](../../backend/src/Service/PatientSearchService.php#L215) | Appointment xact locks và patient-search HMAC locks điều phối đường có sử dụng; không bảo vệ direct writer không hợp tác, không phải no-writer fence. | Effective trigger, other clients, collision/lock coverage, deadlocks thực. |
| RLS/roles/privileges | Tìm SQL migrations + synthetic infra không thấy `CREATE POLICY`, `ROW LEVEL SECURITY`, `GRANT`, `REVOKE`, `ALTER ROLE`, `SET ROLE`; phạm vi tìm không bao phủ external provisioning. | Không có source đủ chứng minh privilege; ứng dụng có role checks không phải DB isolation. | Membership/inheritance/PUBLIC, CONNECT/schema/table/column/sequence/function grants, owner, superuser/BYPASSRLS, FORCE RLS, policies và role visibility cần đo riêng; không yêu cầu DDL/admin. |

## 6. Blockers và kiểm thử

1. Policy A đã chốt; transaction atomicity, uniqueness và queue ordering chưa xác minh runtime.
2. Correlation audit null entity/request ID và event→action chưa có capture/proof; không thể chứng
   minh absence của thay đổi ngoài phạm vi quan sát hoặc writer/RLS chưa được xác minh.
3. Profile serialization đã phân tích ở mức framework source nhưng chưa kiểm chứng response thực;
   fixture count/output mapping chưa được kiểm chứng; draft không insert.
4. SQL draft vẫn là sketch có guard, chưa triển khai toàn bộ từ chối/validation/counts/mapping,
   isolation, reconciliation hay marker atomic. Thiếu parser/DB validation.
5. Preflight fail-closed, identity/approval/network/no-writer evidence và Browser UI/API runtime
   chưa được xác minh. Không chuyển sang READY FOR INDEPENDENT SOURCE REVIEW.

Không có câu SQL nào trong phụ lục này được thực thi; Docker/build, PostgreSQL, API và Browser E2E
đều NOT RUN trong lượt source-only.
