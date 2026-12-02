# Phase 3 — hợp đồng fixture và đối chiếu source

**SOURCE INCOMPLETE; ROOT CAUSE UNKNOWN.** Đây là contract để tiếp tục chuẩn bị review, không
phải SQL được phép chạy, approval hoặc evidence runtime. Không có case B-01–B-09 được nghiệm thu.
[SQL draft](../../infrastructure/phase3-synthetic/browser-e2e/operator-fixture-draft.sql) vẫn có
transaction cố ý phát lỗi; [preflight](../../infrastructure/phase3-synthetic/browser-e2e/preflight.js)
vẫn chặn vô điều kiện. Không dùng DB Phase 3 lịch sử hoặc `clinic_booking`.
Đọc cùng [phụ lục correlation và evidence](./PHASE_3_FIXTURE_CORRELATION_EVIDENCE.md); phụ lục
nêu chi tiết discrepancy B-06 và giới hạn DoctorProfiles, thay thế mọi kết luận cũ trái với nó.

## 1. Input và bất biến chung

- Mỗi run có `runId` 32 hex thường sinh ngẫu nhiên; marker case chính xác là
  `uat-<runId>-b01` … `uat-<runId>-b09`. Một marker/ID chỉ thuộc một case và một run. Không
  dùng fixture, user hoặc ID lịch sử. Operator đối chiếu độc lập marker/identity; regex trong
  adapter chỉ kiểm tra hình dạng, không chứng minh nguồn dữ liệu hoặc uniqueness DB.
- Mỗi case có receptionist synthetic riêng. User email `<marker>-<suffix>@example.test`,
  patient contact email `<marker>-patient-<suffix>@example.invalid`, tên bắt đầu
  `Synthetic <marker> `, ngày sinh `1992-06-03`; mỗi doctor có user, specialty, schedule riêng
  thuộc case. Password synthetic và bcrypt hash chỉ cấp qua kênh riêng được review; không log hoặc
  ghi report. Không nhận DB credentials trong runner.
- Phải kiểm tra trùng marker và từng email, slug, license, các ID/quan hệ; patients name/contact
  email không được schema bảo đảm unique. Chỉ kiểm tra trùng khi có cơ chế cô lập writer được
  chứng minh; đọc `NOT EXISTS` đơn lẻ không chặn race. Tất cả referenced IDs lấy từ fixture vừa
  được xác nhận thuộc case, không chọn specialty theo `ORDER BY id LIMIT 1`.
- B-03/B-04 cần appointment `confirmed`, cùng ngày clinic, lịch active/approved, `room_snapshot`
  không rỗng, doctor_schedule thuộc cùng doctor. B-03 dự kiến +5 phút, B-04 −25 phút với threshold
  15/20; đồng hồ dùng khi action và thời gian chuẩn bị phải đủ gần, không qua ngày. B-09 record
  linked patient/doctor, published/confirmed, không admin grant cho patient đó.
- `R`, `D`, `D2`, `P`, `P2`, `S`, `A`, `M` dưới đây là ID receptionist user, doctor, doctor khác,
  patient, patient khác, schedule, appointment, medical record được operator xác nhận. ID và
  marker được dùng làm bind parameters chứ không ghép SQL; không in password, token, body, IP,
  clinical text, reason hoặc dữ liệu bệnh nhân vào report.
- Các expected HTTP/UI là thiết kế test; DB state chỉ được xác định bằng chứng đọc độc lập. API
  login/refresh có thể thay đổi auth session và `users.last_login_at`; audit/số sequence cũng có
  thể thay đổi. “Không đổi” dưới đây chỉ cột/record nêu rõ, không phải toàn database.

## 2. Fixture counts trước action

Counts dưới đây là số row seed cho **một case**, không bao gồm audit, auth và API writes; cần
assert counts sau khi seed và quan hệ, không tin `RETURNING` riêng. Hai doctor cùng specialty
synthetic của case; mỗi doctor một schedule. `U` là tổng users bao gồm receptionist.

| Case / marker | U | specialties | doctors | schedules | patients | appointments | records |
|---|---:|---:|---:|---:|---:|---:|---:|
| B-01 / b01 | 1 | 0 | 0 | 0 | 1 | 0 | 0 |
| B-02 / b02 | 1 | 0 | 0 | 0 | 1 | 0 | 0 |
| B-03 / b03 | 2 | 1 | 1 | 1 | 1 | 1 | 0 |
| B-04 / b04 | 2 | 1 | 1 | 1 | 1 | 1 | 0 |
| B-05 / b05 | 2 | 1 | 1 | 1 | 1 | 0 | 0 |
| B-06 / b06 | 2 | 1 | 1 | 1 | 1 | 0 | 0 |
| B-07 / b07 | 2 | 1 | 1 | 1 | 1 | 0 | 0 |
| B-08 / b08 | 3 | 1 | 2 | 2 | 1 | 0 | 0 |
| B-09 / b09 | 6 | 1 | 2 | 2 | 2 | 1 | 1 |

B-09 users: R, admin, hai doctor users, hai patient users. Tất cả case trước action có **0**
check-in/queue/encounter liên quan đến patient fixture; các case không có appointment/record
không được suy ra toàn database rỗng. Kiểm tra baseline trước action; nếu không khớp thì BLOCKED,
không reset hoặc sửa dữ liệu để ép kết quả.

## 3. Mapping case và yêu cầu đối chiếu

Tên truy vấn Q1–Q5 là đặc tả read-only ở mục 4, chưa chạy hoặc kiểm tra parser. Ảnh chụp trước và
sau phải thuộc cùng primary/identity, scope ID đã xác minh và no-writer; không dùng response/mock
làm bằng chứng DB. Side effect khác hoặc không xác định → PARTIAL/FAIL theo evidence, không PASS.

| Case | Fixture / FK và dữ liệu đầu vào | Action, HTTP/UI dự kiến | Trước → sau / không được thay đổi | Đối chiếu và side effect |
|---|---|---|---|---|
| B-01, b01 | R, P=`search` chưa có user; tên/email marker. | Search P; review tạo tên `<marker> new`/email `<marker>-new@example.invalid` trả 200 rỗng; xác nhận tạo 201, UI success. | P gốc không đổi; email mới count 0→1, user_id null, ID khác P; không merge P. | Q1 trước/sau theo P và email mới. Có thể audit search/create và idempotency `create_patient`; không tạo user mới cho patient. |
| B-02, b02 | R, P=`duplicate`, DOB cố định; email review khác. | Review 200 chứa đúng P + `name_dob`; UI candidate, create disabled. | Patient P giữ nguyên các trường snapshot; count email review mới 0→0; không create/merge. | Q1 trước/sau. Audit search hợp lệ; không coi audit là tạo patient. |
| B-03, b03 | R, D→user, S→D, P, A→P/D/S/specialty; `confirmed`. | Chọn A, check-in 201, UI đã xếp lượt. | A confirmed→checked_in; A/P/D/S không đổi ownership; check-in(A)=0→1 active, queue của check-in=0→1 waiting, room/S đúng, event enqueued. | Q2/Q3; audit `appointment_check_in`, idempotency `check_in`, shared daily sequence được phép thay đổi. Không ghi patient khác. |
| B-04, b04 | Như B-03, `confirmed`, late >20 phút, threshold/clock đã kiểm tra. | Không disposition 409; chọn reschedule + reason →202 `recommendation_recorded`, UI nhấn mạnh chưa check-in. | A vẫn confirmed và FK/giờ không đổi; check-in(A)=0→0, queue/event liên quan A=0→0; không tạo lịch mới. | Q2/Q4: một audit `late_arrival_reschedule_recommended` cho A/R và một idempotency `late_arrival_reschedule` theo actor/resource sau 202. Đếm theo baseline; không khẳng định chính xác audit khác khi 409/read request có thể phát sinh. |
| B-05, b05 | R, D/S, P=`walkin`. | Double-click walk-in 201; replay cùng key 200 cùng entry ID. | check-in(P)=0→1 active source walk_in, appointment null; queue=0→1 waiting; event enqueued=1. Không tạo thêm khi replay. | Q3/Q4 theo P/R, check `create_walk_in` count delta và resource; daily sequence có thể tăng một. Không log key. |
| B-06, b06 | R, D/S, P=`queue`; reason synthetic. | Walk-in; call; skip; readmission 201; withdraw Q2 200. | Policy owner chọn A: Q1 luôn `skipped` sau readmission, history không đổi; C1 đóng, C2 liên kết C1, Q2 `waiting` rồi `withdrawn` khi rút, actor/reason/timestamp riêng. | Q3 tại từng mốc; đối chiếu event, actor, reason, số mới và idempotency; chưa có evidence runtime. |
| B-07, b07 | R, D/S, P=`stale`. | Walk-in 201, giả lập lỗi refresh, controls disabled, refresh lại. | Sau walk-in: một active check-in + waiting queue; snapshot trước/sau stale không đổi queue status/version và không có transition mới. | Q3 trước lỗi/sau lỗi; so sánh status/version/event count. Route mock không chứng minh mọi đường ghi bị chặn. Audit read nếu có được phép. |
| B-08, b08 | R, D/S, D2/S2, P=`doctorQueue`. | Walk-in, call; D2 accept 403, D accept 201, UI encounter. | Sau 403 không có encounter; sau D accept đúng một encounter in_progress→P/D/queue/check-in, queue accepted; không đổi ownership. | Q3 sau 403 và sau 201, events/actor D. Audit denied/accepted và idempotency có thể ghi; không cấp quyền cho D2. |
| B-09, b09 | R, admin, D/D2, P/P2 liên kết user, A→P/D/S, M→A/D published+confirmed. Không admin grant. | Owner patient và D trả 200; P2/D2/R/admin không grant 403; patient queue 403. | M/A/P/P2 ownership và content không đổi; số M theo A=1; không tạo grant. API auth chỉ được chứng minh qua response thực tế, không suy từ FK. | Q5 trước/sau; đối chiếu actor/record, count grants và audit access/denial qua Q4. Không xuất chẩn đoán hoặc hồ sơ. |

## 4. Đặc tả read-only reconciliation

Các mẫu dưới đây **chưa chạy, chưa parser-verify và không được dùng làm lệnh runtime trong lượt
này**. `:...` là placeholder mô tả, không phải credential; syntax bind phụ thuộc client tương lai.
Mỗi query phải được review với primary/role read-only, scope marker + positive ID đã xác minh và
approval phù hợp. Nhận diện row/relationship trước khi aggregation: zero rows, duplicate hoặc
identity không khớp là BLOCKED/CONFLICT, không tự coi là kết quả âm. Không dùng SELECT `*`,
không ghi raw output, không so sánh chỉ theo tên và không truy vấn ngoài case.

**Q1 — B-01/B-02 patient scope:** operator chụp snapshot tối thiểu của P qua ID và email fixture;
đếm email mới bằng exact equality, và so sánh trường P trước/sau trong kênh bảo vệ. Báo count và
boolean, không báo giá trị.

```sql
SELECT count(*) AS n, count(*) FILTER (WHERE user_id IS NULL) AS without_user
FROM patients WHERE contact_email = :new_email;
SELECT id, user_id, full_name, date_of_birth, gender, contact_email, patient_code
FROM patients WHERE id = :patient_id AND contact_email = :fixture_email;
```

Q1 trả synthetic fields cho operator, **không** ghi result row vào report. Report chỉ ID đã ẩn,
counts và boolean `unchanged`; không chứa tên/email/ngày sinh.

**Q2 — B-03/B-04 appointment/check-in:** join đúng A/P/D/S, trả status/room boolean và counts;
so sánh scheduled_at trước/sau trong kênh bảo vệ. `COUNT` check-in bằng appointment ID không
thay thế kiểm tra patient/doctor FK.

```sql
SELECT a.id, a.patient_id, a.doctor_id, a.doctor_schedule_id, a.scheduled_at,
       a.status, a.room_snapshot IS NOT NULL AND btrim(a.room_snapshot) <> '' AS has_room,
       count(c.id) AS check_ins
FROM appointments a LEFT JOIN check_ins c ON c.appointment_id = a.id
WHERE a.id = :appointment_id AND a.patient_id = :patient_id AND a.doctor_id = :doctor_id
  AND a.doctor_schedule_id = :schedule_id
GROUP BY a.id;
```

**Q3 — B-03/B-05–B-08 queue history:** snapshot theo P; loại khỏi output nội dung reason bằng
boolean và so sánh reason mong đợi trong DB. `:expected_reason` chỉ dùng synthetic, không log.
Chạy các mốc riêng B-06/B-07/B-08; encounter join kiểm tra đúng queue, doctor, patient.

```sql
SELECT c.id AS check_in_id, c.previous_check_in_id, c.appointment_id,
       c.doctor_id, c.status AS check_in_status, c.source,
       c.recorded_by = :expected_actor AS recorded_by_actor,
       c.closed_by = :expected_actor AS closed_by_actor,
       c.close_reason IS NOT DISTINCT FROM :expected_close_reason AS close_reason_matches,
       c.reentry_reason IS NOT DISTINCT FROM :expected_reentry_reason AS reentry_reason_matches,
       q.id AS queue_id, q.doctor_schedule_id, q.status AS queue_status,
       q.queue_number, q.version, e.id AS encounter_id, e.doctor_id AS encounter_doctor,
       e.patient_id AS encounter_patient, e.status AS encounter_status
FROM check_ins c LEFT JOIN queue_entries q ON q.check_in_id = c.id
LEFT JOIN encounters e ON e.queue_entry_id = q.id AND e.check_in_id = c.id
WHERE c.patient_id = :patient_id ORDER BY c.id, q.id;
SELECT ev.queue_entry_id, ev.event_type, ev.from_status, ev.to_status,
       ev.actor_user_id = :expected_actor AS expected_actor,
       ev.reason IS NOT DISTINCT FROM :expected_reason AS expected_reason,
       ev.queue_number_before, ev.queue_number_after, ev.event_key, ev.id
FROM queue_entry_events ev
JOIN queue_entries q ON q.id = ev.queue_entry_id
JOIN check_ins c ON c.id = q.check_in_id
WHERE c.patient_id = :patient_id ORDER BY ev.queue_entry_id, ev.id;
```

Với B-06 bind reason theo từng event/case khi so sánh; `enqueued`/`called` có reason null theo
đường đang xét, skip, readmit và withdraw có reason riêng. Không dùng một reason cho mọi event
để kết luận. Chạy/so sánh từng check-in với reason tương ứng; query mẫu trên trả boolean theo
parameter chung, chưa là đối chiếu hoàn chỉnh. Kiểm tra event_key dạng
`queue:<queue_id>:version:<version>:<event_type>` và version liên tục theo từng entry, đối chiếu
với status/version cuối; không suy thứ tự commit toàn cục từ ID. Lấy trạng thái trước/sau action;
Q3 không chứng minh không có writer ngoài scope.

**Q4 — audit/idempotency:** audit `action`, `entity_type`, `entity_id`, `user_id` theo verified R/A
hoặc record; idempotency theo actor, operation, resource_type/resource_id. So sánh baseline và
delta, không in `metadata`, key, hash, snapshots hay IP. Không đếm mọi row actor nếu có nhiều
request; case marker không nằm trong tất cả audit rows. Correlation request ↔ row và đặc biệt
đường 403 cần review trước khi dùng exact counts.

```sql
SELECT action, entity_type, entity_id, user_id, count(*) AS n
FROM audit_logs
WHERE user_id = :actor_id AND entity_type = :entity_type AND entity_id = :entity_id
GROUP BY action, entity_type, entity_id, user_id;
SELECT operation, resource_type, resource_id, count(*) AS n
FROM clinic_operation_idempotency
WHERE actor_user_id = :actor_id AND operation = :operation AND resource_id = :resource_id
GROUP BY operation, resource_type, resource_id;
```

**Q5 — B-09 record ownership:** khẳng định linked users P/P2, D/D2 khác nhau; appointment M
thuộc P/D; published/confirmed; không có grant admin active. So sánh snapshot tối thiểu trước/sau;
không báo clinical content và không suy permission DB hoặc API từ join.

```sql
SELECT m.id, m.appointment_id, m.doctor_id, m.is_published, m.record_status,
       a.patient_id, a.doctor_id AS appointment_doctor_id, p.user_id AS patient_user_id,
       d.user_id AS doctor_user_id
FROM medical_records m JOIN appointments a ON a.id = m.appointment_id
JOIN patients p ON p.id = a.patient_id JOIN doctors d ON d.id = m.doctor_id
WHERE m.id = :record_id AND a.id = :appointment_id
  AND a.patient_id = :patient_id AND m.doctor_id = :doctor_id;
SELECT count(*) AS grants FROM admin_clinical_record_grants
WHERE admin_user_id = :admin_user_id AND patient_id = :patient_id
  AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP);
```

Q5 không so sánh toàn bộ clinical content; bất biến nội dung cần snapshot được bảo vệ hoặc digest
được review, không ghi nội dung/digest nhạy cảm vào report. Cần query riêng chứng minh P2/D2 không
phải owner và audit denial. Không tự thiết lập grant để sửa test.

## 5. Schema / quyền: phân loại evidence

| Bề mặt | Đã đối chiếu từ source | Thiếu source hoặc chỉ xác minh trên deployment |
|---|---|---|
| Users/patients/doctors | `schema.sql`: users email/phone unique, role check; doctors.user_id/license unique, patient.user_id unique, FK user với cascade. v23 cho patient.user_id null; v22 generated patient_code unique. `PatientsTable`/`DoctorsTable` mô tả ORM relations; ORM validation không thay DB constraint. | Patients contact/email không có unique trong migrations đã rà; uniqueness theo marker cần cơ chế riêng. Schema thực, index mới, collation, ownership/RLS/privilege chưa biết. |
| Schedule/appointment | `schema.sql` unique doctor/day/shift, time/role constraints; v23 schedule FK và composite schedule/doctor, appointment→patient/doctor/specialty. `AppointmentsTable` có associations và validator. v17 duration 1–240, advisory xact locks theo ngày, doctor, patient, kiểm tra capacity/overlap; chỉ cancelled/no_show được miễn. | Source draft chưa chứng minh time/date valid trong toàn thời gian case hoặc behavior của FK/CTE; timezone/settings, schema, capacity và effective triggers của deployment chưa biết. Advisory locks không bao phủ writer không hợp tác. |
| Check-in/queue/encounter | v23 FK appointment/patient/doctor, previous check-in/patient; active check-in partial unique; queue số unique/ngày, schedule/doctor composite; encounter composite FK, unique active/doctor và lifecycle checks. `ClinicOperationsService` tạo queue cùng event và cập nhật shared sequence. | Quyền API thực, timing/race, trạng thái khác trong DB và toàn bộ side effect actor chưa đo; `queue_daily_sequences` không marker-scoped. |
| Medical record | schema gốc unique appointment, FK doctor; v23 visit link/confirmation check và trigger immutable confirmed. `MedicalRecordsTable` định nghĩa belongsTo; controller kiểm tra patient owner/publication, doctor owner, admin grant riêng. | Trạng thái trigger/constraints đích; semantics record tạo trực tiếp không có encounter và query read-only full content chưa được review. Không suy API authorization từ ownership DB. |
| Audit/events | v17 audit_logs append-only; v23 queue_entry_events và medical_record_addenda append-only. Events giữ actor/reason và unique event_key. Readmission từ skipped theo policy A đóng check-in cũ, giữ queue cũ skipped, tạo entry mới; B-04 recommendation audit/idempotency, không queue event trong nhánh đó. | Audit side effects qua toàn request path, order global và trigger bổ sung trên deployment chưa xác minh; không disable triggers hoặc xóa history. |
| Role, RLS, privileges | Tìm source `.sql` trong database và synthetic infrastructure không thấy `CREATE POLICY`, `ROW LEVEL SECURITY`, `GRANT`, `REVOKE`, `ALTER ROLE`, `SET ROLE`. Kết quả tìm kiếm không chứng minh role/RLS thực tế hay mọi external provisioning. | Deployment-only: role membership/inheritance/PUBLIC, CONNECT mọi DB, schema USAGE, table/column SELECT/INSERT/UPDATE, sequence USAGE, function execute, owner/superuser/bypassrls, policy enable/force và effective privileges. Role fixture dự kiến INSERT + RETURNING/select và sequence tối thiểu, API role riêng; chưa lập grants chính xác. Không cấp DDL/admin/bypass. |
| Sequences/transactions | Fixture dùng BIGSERIAL; sequence values không rollback cùng transaction và gaps không chứng minh commit. SQL draft chỉ là source, có BEGIN + abort guard. | Isolation, primary/replica, session lifecycle, CTE/constraint visibility, SQL parser và atomicity thực chưa được xác minh. |

Nguồn: [schema.sql](../../database/migrations/schema.sql),
[v17](../../database/migrations/schema_v17_appointment_idempotency_and_overlap.sql),
[v22](../../database/migrations/schema_v22_patient_medical_history_provenance.sql),
[v23](../../database/migrations/schema_v23_reception_operations.sql),
[v24](../../database/migrations/schema_v24_phase3_supplementary_policies.sql),
[ClinicOperationsService](../../backend/src/Service/ClinicOperationsService.php),
[MedicalRecordsController](../../backend/src/Controller/Api/MedicalRecordsController.php).

## 6. Transaction/reconciliation state machine

Trạng thái chỉ phân loại sau khi xác minh độc lập target/primary và scope; không có ledger hoàn
chỉnh hay fence hoạt động trong draft. Các trạng thái sau là **contract**, chưa được triển khai.

| Trạng thái | Evidence tối thiểu | Hành động operator |
|---|---|---|
| COMMITTED | COMMIT acknowledgement thành công cho đúng session/transaction và target, hoặc bằng chứng authoritative tương đương gắn run/marker và toàn bộ fixture trong **cùng** transaction; đối chiếu count/FK chính xác. | Ghi evidence redacted; chỉ xét tiếp theo approval riêng. Không coi HTTP response là bằng chứng DB. |
| NOT_COMMITTED | Rollback được xác nhận hoặc chứng cứ mạnh transaction gốc đã kết thúc không commit trên đúng primary, quan sát hiện tại nhất quán và không có fixture tương ứng. Thiếu row đơn lẻ không đủ. | Ghi evidence; hành động mới chỉ sau review/approval riêng, không retry tự động. |
| CONFLICT | Run ID/marker, identity, expected counts/relationships hoặc authoritative evidence mâu thuẫn. | Dừng, giữ dữ liệu/evidence, điều tra bằng read-only trong scope được phép; không sửa/xóa để che lỗi. |
| INDETERMINATE | Mất kết nối/timeout COMMIT, rollback không xác nhận, original transaction còn chạy/không rõ, wrong/replica target, stale snapshot, lỗi query hoặc bằng chứng thiếu. | Dừng mọi writer, không retry, không xóa ledger/fixture; operator xác minh target/primary và original backend/transaction completion, sau đó chỉ phân loại khi đủ chứng cứ. |

Không có reliable run ledger, proof transaction completion hoặc authority/identity fence trong
source hiện tại; không được hứa có thể phân loại NOT_COMMITTED sau mọi lỗi. Nếu approval hết hạn
hay identity thay đổi, dừng; lệnh đang bay có thể đã commit, cần xử lý như INDETERMINATE.

## 7. Điều kiện còn chặn

Contract đã nêu mapping và query cần review nhưng Q3/Q5/Q4 còn thiếu phần correlation/attribution
trên, exact API side effects và permission matrix chưa đầy đủ. DoctorProfiles là association được
UI/API sử dụng nhưng draft không tạo profile; chưa xác định rõ trường hợp nào bắt buộc. Draft thiếu input validation,
uniqueness/no-writer enforcement, expected-count assertion, adapter output mapping, safe secret
transport và reconciliation evidence; query mẫu chưa parser-check. Vì vậy **SOURCE INCOMPLETE**,
chưa READY FOR INDEPENDENT SOURCE REVIEW. Discovery vẫn ROOT CAUSE UNKNOWN; không sửa loader,
dependency hoặc đặt `PW_DISABLE_TS_ESM` mặc định/runtime gate.
