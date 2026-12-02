# Implementation Roadmap — Medical Clinic System

**Trạng thái hiện tại:** Phase 1 được nghiệm thu với giới hạn SMTP exactly-once đã chấp nhận. Phase 2 Patient Management & Medical History đã hoàn tất phần trong phạm vi trên API và browser thật ở database synthetic cô lập; xem [Phase 2 Verification Report](./phase-2-patient-management-report.md). Người dùng đã xác nhận 3B.1 và 3B.2 PASS. 3B.3 và 3B.4 có browser/API evidence trong các báo cáo checkpoint. Checkpoint 3B.5 được đề xuất **PASS** sau khi bổ sung kiểm thử Admin clinical-record grant trên API thật; PHPUnit integration method tổng hợp dừng trước grant section do walk-in HTTP 422, và PATCH 409 vẫn chưa kiểm thử. Xem [3B.5 Integration & Acceptance Report](./phase-3-checkpoint-3b5-patient-management-integration-report.md) và [báo cáo bổ sung Admin Grant](./phase-3-checkpoint-3b5-admin-clinical-grant-verification.md). Checkpoint 3C.1 đã có audit/design source-level nhưng kết luận PARTIAL; chưa có runtime test và chưa bắt đầu 3C.2. Không xem toàn bộ Checkpoint 3B/3C là đã nghiệm thu.
**Nguyên tắc:** Ưu tiên xác minh dữ liệu và luồng cốt lõi trước khi thêm module; single clinic; Modular Monolith; không online payment; Assistant chưa nằm trong scope.

## Thứ tự phụ thuộc nghiệp vụ

```text
P0 Testable baseline + schema v18
  -> Identity/authorization
    -> schedules + availability + exceptions (v19)
      -> booking / waitlist / front desk
        -> doctor queue / clinical encounter
          -> published patient records + prescription/inventory
            -> notifications, dashboards, reporting consistency
              -> optional AI/content/reviews improvements
```

## P0 — Khả năng kiểm thử và an toàn database

**Mục tiêu:** Chuyển các kết luận source-level thành bằng chứng chạy thật trên môi trường disposable.

1. Cài/định tuyến PHP CLI 8.3+ và xác nhận `composer check-platform-reqs`; không bypass Composer platform checks.
2. Khởi động Docker Desktop hoặc cấu hình tương đương; tạo PostgreSQL test database/volume hoàn toàn riêng, không dùng `.env` production hay database thật.
3. Ghi rõ seed/test data strategy; chỉ synthetic patients/doctors/appointments.
4. Tạo test DB mới và áp dụng đúng schema baseline + migrations đến v18 theo script dự kiến; xác nhận applied schema/constraints.
5. Chạy `npm run lint`, `npm run build`, PHP syntax lint, PHPUnit và Docker Compose config/build.
6. Nếu cần kiểm tra upgrade retention, tạo snapshot/fixture disposable ở trước v17 và thử upgrade trên bản sao. Không chạy rollback nếu không có script rollback đã được xác định và chứng minh.
7. Lập API contract/test data matrix để mỗi PASS gắn với command/test evidence.

**Exit criteria:** môi trường cô lập có thể dựng lại; schema v18 được xác nhận bằng migration trên DB mới; PHPUnit thật sự chạy; không thay đổi database production/existing.

## P1 — Hoàn thiện và kiểm thử core clinical workflow

### P1.1 Identity, session và role authorization

- Xác minh register → verify email → login → role redirects → refresh rotation → logout/revocation.
- Kiểm tra invalid/expired/replayed refresh, unauthenticated/forbidden API và role change.
- Quyết định OTP là feature cần UI hay API cũ cần de-scope; không thêm UI mặc định.
- Làm rõ role matrix admin/receptionist/doctor/patient giữa navigation và API.

**Phụ thuộc:** P0, migration v18.

### P1.2 Schedule → availability → booking consistency

- Test overlap, schedule approval, booking hold/idempotency, concurrent same slot, daily clinic cap và availability refresh.
- Sửa semantics admin “edit schedule” để update identity xác định, không vô tình biến edit thành insert/duplicate; test giữ lịch hẹn tương lai.
- Quyết định nghiệp vụ ngày nghỉ/blackout trước khi thiết kế persistence/API; chưa tự tạo module ở bước khảo sát.
- Kiểm tra doctor schedule request và admin recurring editor không ghi đè nhau ngoài ý muốn.

**Phụ thuộc:** P0, P1.1.
**Verification status:** Backend flows verified against a fresh synthetic DB through migration v19; UI runtime, queue-worker delivery and clinic-wide concurrency beyond same-slot conflict remain open. See report.

### P1.3 Appointment → front desk → doctor → patient record

- E2E cho online booking, receptionist approval/walk-in/check-in, doctor queue/start, record/prescription, completion/publication, patient history.
- Ownership tests với nhiều bệnh nhân/bác sĩ: đúng owner, ID có thật nhưng sai owner, invalid state, missing clinical data.
- Gom các state transition vào một policy/service chuẩn; giữ endpoints cần thiết nhưng loại bỏ policy trùng.
- Xác minh kết quả/đơn thuốc hiển thị sau khi publish.

**Phụ thuộc:** P1.1 và P1.2.

### P1.4 Booking notifications / waitlist reliability

- Chứng minh appointment/outbox cùng commit, rollback không để orphan notification, retry/dedupe và waitlist acceptance dùng cùng side-effect path.
- Kiểm tra recipient set theo pending/confirmed, job fail/queue unavailable, admin approval và email crash window.
- Cung cấp logging/operational view cho failed jobs; không tuyên bố exactly-once SMTP.

**Phụ thuộc:** P1.2, P1.3.

### P1.5 Patient data governance

- Chốt ai có thể cập nhật medical history và dữ liệu nào do bệnh nhân khai báo so với bác sĩ xác nhận.
- Chốt audit fields/change-history retention và truy cập hồ sơ/ảnh.
- Bổ sung tests cho profile, allergy/contact/image ownership và doctor scope.

**Phụ thuộc:** P1.1, P1.3.

### P1.6 Prescription and inventory

- Xác minh prescription-to-stock movement/dispense/cancel/return trong transaction.
- Kiểm tra concurrent dispensing và số dư ledger đối chiếu; xác định receptionist/pharmacy role được phép thao tác.

**Phụ thuộc:** P1.3 và quyết định role policy.

## Phase 2 — Patient Management & Medical History

**Trạng thái:** **PASS trong phạm vi Phase 2**, với các mục NOT TESTED được liệt kê trong báo cáo nghiệm thu.

- Migration v22 đã được kiểm tra trên DB mới, nâng cấp mô phỏng từ v21 và chạy lại; dữ liệu legacy được giữ và gán provenance chưa xác minh.
- Patient self-report, allergy, emergency contact, directory admin/receptionist và doctor-scoped clinical history được nối với API thật.
- Encounter history chỉ trả dữ liệu của bệnh nhân hiện tại và chỉ công bố medical record đã publish.
- Browser E2E, role/ownership API tests, audit log, PHP 8.3 PHPUnit, ESLint, frontend build và PHP syntax lint đã chạy trên môi trường synthetic cô lập.
- Không chạy worker, scheduler, Ollama hoặc provider AI trong workstream này. Không dùng dữ liệu bệnh nhân thật.

Chi tiết PASS/FAIL/BLOCKED/NOT TESTED: [Phase 2 Verification Report](./phase-2-patient-management-report.md).

## Later platform work — Chuẩn hóa các workflow hỗ trợ (roadmap P2; ngoài Phase 2 patient management)

1. Chọn nguồn chuẩn cho `doctor_reviews` và `clinic_reviews`; migrate dữ liệu chỉ sau khi có mapping/approval.
2. Tích hợp/loại bỏ các màn admin orphan; chuẩn hóa tên component và route.
3. Kiểm thử article approval/publication, qualifications verification, dashboard/report aggregates và settings/audit-log.
4. Restore chat conversation history; kiểm thử offline provider/RAG/quota/emergency/timeouts bằng provider mock hoặc Ollama local, không dùng patient data thật.
5. Quyết định diseases catalog có cần workflow UI hay API đang dư thừa.

**Phụ thuộc:** P0–P1; không chặn vận hành cốt lõi như P1.

## P3 — Ngoài phạm vi hiện tại

- Online payment: chưa phát triển; cần scope/lifecycle/provider/security design riêng nếu sau này được yêu cầu.
- Assistant role/portal: chỉ xem xét sau khi clinic mô tả nhiệm vụ, phạm vi hồ sơ và audit requirements.
- Multi-branch, microservices, Redis appointment holds: không cần cho định hướng một cơ sở hiện tại; không đưa vào thiết kế nếu chưa có yêu cầu.

## Phạm vi triển khai tiếp theo chính xác

Phase 2 đã được báo cáo; các bước tiếp theo chỉ bắt đầu theo yêu cầu/phê duyệt riêng và tiếp tục dùng database synthetic cô lập. Trạng thái của Checkpoint 3B được ghi ở phần cập nhật bên dưới; tài liệu này không đánh dấu chức năng 3B đã triển khai.

## Cổng xác nhận sau từng phase

- Báo cáo PASS/FAIL/BLOCKED kèm test command, môi trường và dữ liệu synthetic.
- Không đánh dấu COMPLETE nếu chỉ có source/build; cần test đúng workflow.
- Migration chỉ chạy trên disposable database trong quá trình verification.
- Mọi thay đổi nghiệp vụ quan trọng (cancellation windows, staff permissions, history ownership, schedule exceptions) phải được duyệt trước khi implement.

## Tài liệu liên quan

- [Project Audit](./project-audit.md)
- [Feature Inventory](./feature-inventory.md)
- [Business Workflow Design](./business-workflow-design.md)
- [Phase 1 Verification Report](./phase-1-doctor-schedule-appointment-report.md)

## Phase 3 — Checkpoint 3B: Patient Management for Receptionist

**Trạng thái:** **3B.1 Backend Patient API cơ bản và 3B.2 Duplicate Detection & Concurrency đã được người dùng xác nhận PASS. 3B.3 Reception Patient List & Detail có browser E2E evidence. 3B.4 Reception Patient Create & Edit vẫn PARTIAL; lost-response retry, PHPUnit (5 tests/157 assertions) và edit error paths đã được kiểm chứng. 3B.5 Integration & Acceptance được đề xuất PASS: PHPUnit 14 tests/329 assertions/0 skipped từ lần chạy trước; bổ sung grant boundary có 9 API reads/66 kiểm tra và 9 audit rows khớp. Phương thức PHPUnit grant-related riêng dừng trước grant section do HTTP 422 ở bước walk-in trước đó; PATCH 409 vẫn chưa kiểm thử.** Không xem toàn bộ Checkpoint 3B là hoàn tất. Xem [3B.1 Backend Verification Report](./phase-3-checkpoint-3b1-backend-patient-api-report.md), [3B.2 Verification Report](./phase-3-checkpoint-3b2-duplicate-detection-report.md), [3B.3 Verification Report](./phase-3-checkpoint-3b3-reception-patient-list-detail-report.md), [3B.4 Verification Report](./phase-3-checkpoint-3b4-reception-patient-create-edit-report.md), [3B.5 Integration & Acceptance Report](./phase-3-checkpoint-3b5-patient-management-integration-report.md) và [3B.5 Admin Grant Verification](./phase-3-checkpoint-3b5-admin-clinical-grant-verification.md).

Thiết kế chi tiết: [Checkpoint 3B Technical Design](./phase-3-checkpoint-3b-patient-management-technical-design.md).

Thứ tự và cổng nghiệm thu: 3B.1 và 3B.2 đã được người dùng xác nhận PASS. Chỉ thực hiện phần tiếp theo sau khi phần ngay trước đó được nghiệm thu; dừng sau từng phần:

1. **3B.1 — Backend Patient API cơ bản: PASS, được người dùng xác nhận.** Xem [báo cáo 3B.1](./phase-3-checkpoint-3b1-backend-patient-api-report.md).
2. **3B.2 — Duplicate Detection & Concurrency: PASS, được người dùng xác nhận.** Receptionist POST `/admin/patients/search`, Admin giữ GET legacy; shared search service; optional exact `patient_code`; review token, candidate recheck trong transaction, advisory locks, idempotency/replay snapshot và concurrent-create tests. Chi tiết bằng chứng/giới hạn ở [báo cáo 3B.2](./phase-3-checkpoint-3b2-duplicate-detection-report.md).
3. **3B.3 — Reception Patient List & Detail: PASS theo kiểm thử E2E, chờ người dùng nghiệm thu.** Route/nav, POST search, pagination, allowlisted detail, tách biệt contact hành chính và account read-only; không hiển thị emergency/clinical data. Browser E2E dùng Frontend, Backend và PostgreSQL synthetic cô lập thật; kiểm thử routing/role, search, pagination, detail, privacy, refresh/logout, lỗi API/network, retry và Reception Dashboard regression PASS. `npm run lint`, `npm run build` (bao gồm `tsc -b`) và `git diff --check` PASS. Báo cáo ghi rõ các hạng mục chưa được xác minh riêng. Xem [báo cáo 3B.3](./phase-3-checkpoint-3b3-reception-patient-list-detail-report.md).
4. **3B.4 — Create & Edit Patient: PARTIAL, chờ nghiệm thu.** Create/review, representative attestation, accountless edit, linked-account read-only boundary, PATCH allowlist, duplicate warning, Backend idempotency API behavior, UI retry sau khi Backend commit nhưng response bị mất, PHPUnit trên DB synthetic, edit 401/403/404/422/network retry và lint/build/diff đã được kiểm chứng. Frontend xử lý 404 đã sửa để không giữ lại hồ sơ/draft cũ. PATCH 409 chưa kiểm thử do không có trigger an toàn trong API/schema hiện tại; exhaustive create validation và một số regression chưa được kiểm chứng lại. Xem [báo cáo 3B.4](./phase-3-checkpoint-3b4-reception-patient-create-edit-report.md).
5. **3B.5 — Integration & Acceptance: PASS đề xuất, chờ người dùng nghiệm thu.** Browser create/edit/search/detail, duplicate warning, PHPUnit ownership/Doctor-scope và migration v25 evidence được ghi rõ nguồn tái sử dụng. Admin no-grant/grant/scope/revocation, Receptionist denial, Doctor/Patient regressions và audit được kiểm thử bổ sung trên API/DB synthetic. PATCH 409 vẫn chưa thử vì không có trigger an toàn; một PHPUnit method rộng hơn dừng ở walk-in 422 trước phần grant. Xem [báo cáo 3B.5](./phase-3-checkpoint-3b5-patient-management-integration-report.md) và [báo cáo Admin Grant bổ sung](./phase-3-checkpoint-3b5-admin-clinical-grant-verification.md).

Không có migration dự kiến. Feature Inventory phản ánh bằng chứng đã chạy nhưng không đánh dấu toàn bộ Patient Management 3B là hoàn tất chỉ từ implementation/source-level. Không tự chuyển sang Checkpoint 3C trước khi người dùng nghiệm thu rõ ràng.

## Phase 3 — Checkpoint 3C: Doctor Workspace

### 3C.1 — Doctor Workspace Audit & Technical Design

**Trạng thái: PARTIAL — audit/source review và đề xuất thiết kế đã cập nhật theo tài liệu nghiệp vụ Phase 3C v1.0 do người dùng cung cấp; chờ phê duyệt thiết kế kỹ thuật.** Xem [3C.1 Doctor Workspace Audit & Technical Design](./phase-3-checkpoint-3c1-doctor-workspace-audit-and-design.md). Không sửa source/schema; 0 tests/0 assertions chạy trong checkpoint này. Policy chốt Front Desk check-in/call/skip/requeue/withdraw/readmission, queue number chung toàn clinic theo ngày, Doctor chỉ accept entry được gọi, ba thành phần bắt buộc (diagnosis/note/vitals), medication/lab optional, giữ draft khi abandon nhưng không chuyển sang Encounter mới, lab lifecycle và component-level publication có outbox/idempotency. Còn thiếu policy file trong repo, báo cáo 3A và Phase 3 audit/verification tổng hợp. Source gaps F1–F12 đã đối chiếu; chưa bắt đầu 3C.2 do thiết kế kỹ thuật chưa được phê duyệt.

### Các checkpoint đề xuất — chưa bắt đầu

**Policy source update:** Các nghiệp vụ dưới đây được chốt trong attachment “PHASE 3C — DOCTOR WORKSPACE” v1.0; phần này supersede các câu hỏi policy tương ứng trong báo cáo audit trước đó. Còn chờ phê duyệt kỹ thuật trước khi triển khai.

- **3C.2 — Doctor Queue & Encounter Entry.** Technical design đã được lập tại [3C.2 technical design](./phase-3-checkpoint-3c2-technical-design.md), nhưng chưa được duyệt và implementation chưa bắt đầu. FE: dùng Queue Entry DTO thật, active Encounter navigation, walk-in và error/retry states. BE: giữ Doctor scope/accept, Reception giữ check-in/call/skip/requeue/readmission; không nới quyền. DB: dự kiến không migration, giữ v23 constraints/events/idempotency. Test: queue read không side-effect, role/ownership, invalid/reused key, concurrent accept, một Encounter active/Doctor. PASS khi UI/API/DB state khớp, retry không tạo trùng, audit/event đầy đủ. **Dependency:** 3C.1 và 3C.2 design được duyệt.
- **3C.3 — Clinical Examination & Vital Signs.** FE: Encounter workspace và draft sections; BE: Doctor-scoped draft save/read, validation và concurrency version/lock. DB: ưu tiên kiểm tra cột hiện hữu; migration chỉ khi có thiếu sót đã duyệt. Test: field validation, foreign Doctor, concurrent update, lost-response retry, dữ liệu không lẫn giữa Encounter. PASS khi lưu độc lập, retry an toàn và lỗi không hoàn tất Encounter. **Dependency:** 3C.2.
- **3C.4 — Diagnosis & Treatment Plan.** FE/BE: lưu diagnosis/treatment độc lập trong draft với audit/version guard; DB: đánh giá cột hiện có, không thêm schema nếu đủ. Quyền: Doctor được assign. Test: required/optional đã chốt, 401/403/404/409/422, replay, confirmation immutability. PASS khi nội dung được persist riêng và không ghi đè record confirmed. **Dependency:** 3C.3 và quyết định clinical components bắt buộc.
- **3C.5 — Prescription & Lab Orders.** FE/BE: tách Prescription workflow; thiết kế API/order/result lifecycle, author/verification/publication cho Lab. DB: prescription hiện có; lab order/state chưa có, mọi migration cần approval. Quyền: Doctor tạo theo Encounter; dispense giữ role hiện hữu; Patient chỉ xem published. Test: atomicity/retry, allergy/stock, concurrent dispensing, lab state/authorization/audit. PASS khi không orphan item/order và không lộ kết quả chưa công bố. **Dependency:** 3C.2–3C.4 và policy Lab.
- **3C.6 — Completion, Addendum & Publication.** FE: completion checklist, addendum reason, publish/conflict/retry. BE: completion gate atomic, immutable confirmation, append-only addendum, publication/outbox idempotent. DB: đánh giá bảng addendum hiện có; migration chỉ sau approval. Test: thiếu component, double/concurrent completion, record immutable, addendum audit, publish/replay/provider failure và Patient ownership. PASS khi Encounter/record/audit/notification đồng bộ, Patient chỉ thấy dữ liệu published. **Dependency:** 3C.3–3C.5 và policy completeness/publication.
- **3C.7 — Integration & E2E Acceptance.** FE/API: Browser E2E thật từ check-in/walk-in đến Patient publication, bao gồm role, error/retry và multi-Encounter switching. DB: PostgreSQL synthetic riêng, đối chiếu read-only; không `clinic_booking`/production. Test: PHPUnit, API, Browser, regression, migration chỉ nếu đã duyệt, lint/build/syntax. PASS khi các luồng chính không mock, ghi đúng test/assertion/skipped/failure, kiểm chứng authorization, idempotency, audit và DB. **Dependency:** 3C.2–3C.6 được nghiệm thu.

**Cập nhật kỹ thuật theo policy attachment:** 3C.4 bao gồm Doctor phụ trách xác nhận, supplementary review theo grant riêng và Addendum; 3C.5 dùng lab lifecycle `ordered → result_entered → pending_verification → verified/cancelled` với xác minh độc lập khi yêu cầu; 3C.6 đòi diagnosis, note và vitals hợp lệ, đưa trường hợp cần duyệt sang `pending_review`, rồi tự công bố từng component đủ điều kiện bằng outbox/idempotency. Thuốc/xét nghiệm không bắt buộc hoàn tất; walk-in không có account chỉ lưu nội bộ, không tự tạo tài khoản. Các mô tả 3C.4–3C.6 ở trên được hiểu theo nội dung cập nhật này và chi tiết trong báo cáo 3C.1.

**Còn chờ làm rõ trước khi hoàn thiện thiết kế kỹ thuật:** tiêu chí và grant scope cho supplementary review; validation/range/units; component eligibility/notification; actor nhập/xác minh lab; quyền khi Doctor inactive; liên kết account về sau cho walk-in; sharing attachments; reference Encounter cũ; cùng schema/event/audit compatibility. Không thay đổi permission hoặc tạo migration trước khi thiết kế kỹ thuật được duyệt.
