# Phase 3 — Đánh giá phương án Browser E2E do operator kiểm soát

Phạm vi là thiết kế và rà soát source/bằng chứng lịch sử; không chạy
Docker, PostgreSQL, API, fixture hoặc Browser E2E trong lượt này. Tài liệu này không phải approval
runtime và không xác nhận trạng thái hiện tại của bất kỳ container hoặc database nào.

## 1. Kết luận

**Khuyến nghị B: operator kiểm soát một môi trường E2E synthetic mới, chuẩn bị fixture bằng SQL đã
review**, thay vì tiếp tục phát triển Seed CLI. Đây là đường ngắn hơn về source và có thể an toàn
hơn nếu operator thực sự kiểm chứng target, quản lý quyền, giám sát và tuân thủ các gate dưới đây.
Không thể bảo đảm B an toàn hơn chỉ vì ít code: thao tác thủ công có rủi ro nhầm target, thiếu
giám sát và sai sót của con người. Thời gian triển khai là đánh giá tương đối, không phải cam kết
hoặc kết quả benchmark.

**Không dùng lại `mcs_phase3_test_e85634dba7` cho Browser E2E trong đề xuất này.** DB đó đã có
fixture lịch sử; tạo một DB/instance E2E riêng chỉ là phương án được đề xuất, chưa được tạo hay cấp
quyền. Phải xin phê duyệt riêng trước khi provision và trước khi chạy fixture hoặc browser. Không
thay đổi hay xóa DB, container, volume hoặc dữ liệu hiện có.

## 2. Bằng chứng hiện có và giới hạn

| Thành phần | Bằng chứng lịch sử / source | Trạng thái cho Browser E2E mới |
|---|---|---|
| DB Phase 3 cũ | Đã từng ghi nhận DB `mcs_phase3_test_e85634dba7`, OID `16389`, system identifier `7706005511347847202`, server `10.77.29.10:5432`; role ứng dụng không có SUPERUSER/CREATEDB/CREATEROLE. Sau PHPUnit đã có fixture lịch sử. | Thông tin lịch sử, **không chứng minh identity hiện tại** và không phải target đề xuất. |
| API cũ | Đã từng quan sát kết nối từ IP API synthetic tới DB synthetic qua `pg_stat_activity`; đây là bằng chứng tại thời điểm đó, không xác minh deployment tương lai hay mọi kết nối ra ngoài. | Cần deployment E2E riêng, binding và identity được kiểm chứng lại. |
| Frontend cũ | Compose khai báo binding loopback `127.0.0.1:4174`; lịch sử Docker báo binding active rỗng. Frontend UAT tạm từng proxy tới API synthetic, sau đó đã được gỡ. | Không coi URL/binding cũ là hợp lệ; không mở port host. |
| PHPUnit | Lịch sử Phase 3 isolated: 12 tests, 475 assertions, 0 failures/errors/skips, exit 0. | Bằng chứng cho lượt integration trước, **không phải Browser E2E PASS**. |
| Browser | B-01–B-09 đã từng được discovery, chưa thực thi. Global setup và fixture hiện tại cố ý từ chối runtime. Credentials operator trước đây không còn xác định được đường dẫn. | **BLOCKED / NOT RUN**. Không lấy password từ Docker hoặc `.env`. |

Nguồn chi tiết: [báo cáo Phase 3](PHASE_3_RECEPTION_OPERATIONS_REPORT.md). Không dùng manifest
cũ, approval cũ, image ID cũ hoặc một attestation tự khai làm bằng chứng mới.

## 3. So sánh phương án

| Tiêu chí | A — hoàn thiện Seed CLI | B — operator và SQL đã review |
|---|---|---|
| Độ phức tạp source | Cao: client, credentials, identity, fencing/revoke, transaction, reconciliation và supervisor phải được nối và kiểm chứng. | Thấp hơn: tập SQL fixture giới hạn, adapter test nhỏ, quy trình và evidence do operator kiểm soát. |
| Rủi ro ghi nhầm DB | Có thể giảm bằng gate tự động, nhưng hiện chưa tích hợp; chữ ký/manifest không tự chứng minh target. | Có sai sót thủ công; giảm bằng DB/instance riêng, xác minh độc lập, session cố định, review và hai người xác nhận trước ghi. Không mặc định bằng không. |
| Xác minh identity | Có thể tự động hóa lặp lại khi hoàn thiện nguồn evidence đáng tin cậy. | Operator đối chiếu identity và binding trước từng mốc; cần cơ chế dừng khi identity thay đổi, không chỉ đối chiếu một lần. |
| Chạy lại | Có thể tự động hóa tốt hơn sau khi xử lý idempotency và unknown COMMIT. | Marker riêng, dữ liệu mới cho từng case; không tự retry hoặc xóa. Thời gian/khối lượng thao tác thủ công cao hơn. |
| Truy vết lỗi | Có thể có structured ledger, nhưng source hiện chưa nối và chưa xác minh. | Evidence checklist, marker và kết quả do operator ghi; phụ thuộc kỷ luật ghi nhận và kiểm soát truy cập. |
| Thời gian triển khai | Dự kiến dài hơn do phải xây dựng và kiểm chứng hệ thống riêng. | Dự kiến ngắn hơn cho một đợt Phase 3, nhưng vẫn cần sửa harness và xác minh môi trường. |
| Mở rộng | Phù hợp hơn cho nhiều lượt có nhu cầu automation sau này, nếu được đầu tư. | Phù hợp một đợt nhỏ; có thể tốn công khi số case/lượt tăng. |

## 4. Kiến trúc đề xuất

```text
Operator (host tin cậy, xác minh độc lập + kiểm soát bằng chứng)
  ├─ kiểm tra target → review SQL → ghi fixture vào DB E2E riêng
  ├─ theo dõi identity/expiry → dừng lượt khi evidence mất hoặc thay đổi
  └─ xác minh read-only kết quả → báo cáo redacted

Playwright ── HTTP nội bộ ──> frontend UAT ── /api ──> API UAT ──> PostgreSQL E2E riêng
```

- Runner không có DB credentials hoặc Docker socket; không kết nối trực tiếp PostgreSQL hoặc API.
  DB credentials do operator nắm ngoài repository; không đưa password vào lệnh, log hoặc artifacts.
- Thiết kế hướng tới các network nội bộ tách biệt: browser↔frontend, frontend↔API, API↔DB. Chỉ
  membership không đủ chứng minh egress, listeners hoặc chống proxy vòng; phải kiểm tra thực tế.
  **Đây không phải topology hiện có hoặc yêu cầu thay đổi topology trong lượt này.** Chọn subnet
  không trùng và triển khai riêng chỉ sau quyết định/phê duyệt. Nếu không thể chứng minh runner
  không tới trực tiếp API/DB và không tới hệ thật thì BLOCKED.
- API chỉ dùng role E2E tối thiểu, không SUPERUSER/CREATEDB/CREATEROLE/REPLICATION/BYPASSRLS,
  không thể CONNECT sang database khác kể cả qua PUBLIC hoặc membership; kiểm tra hiệu lực thực tế.
  Không bật worker, email/SMS thật, provider AI thật hoặc dịch vụ ngoài.
- Cấu hình frontend chỉ proxy tới API E2E đã xác minh. Không published port; runner nằm trong
  network browser riêng. Không dùng `5173`, `8080`, frontend/API đang hoạt động hoặc gateway host.
- Operator tạo mỗi **run ID** và marker ngẫu nhiên riêng; mỗi case có marker/ID riêng. Marker
  không phải bảo vệ ở tầng DB: các câu SQL và hành động phải giới hạn chính xác ID được tạo trong
  lượt, không dùng dữ liệu/ID lịch sử, tài khoản thật hoặc demo cũ.
- Test cần tài khoản synthetic mới; operator cấp thông tin đăng nhập test qua kênh và mount tạm
  chỉ đọc, giới hạn quyền, không commit, không log, không đưa vào báo cáo. Đây không phải DB
  credentials; phương thức cấp và tiêu hủy bản tạm cần được review trước runtime.
- Fixture SQL là tài liệu/script tĩnh riêng cho E2E, được review trước bởi người khác; không tạo
  endpoint seed, không xây CLI hoặc agent giám sát mới trong phạm vi đề xuất ban đầu.

## 5. Tài nguyên tái sử dụng và phần tạm dừng

| File | Cách sử dụng đề xuất |
|---|---|
| [phase3-test-database.php](../../backend/tests/Support/phase3-test-database.php) | Tham khảo truy vấn identity name/OID/system identifier/IP/port. Helper kết nối trước khi kiểm tra identity và không chứng minh topology hoặc API binding; không dùng đơn lẻ để cấp quyền ghi. |
| [run-phase3-isolated.php](../../backend/tests/Support/run-phase3-isolated.php) | Tham khảo kiểm tra namespace, target và expiry; `--validate-only` không chứng minh kết nối DB hoặc API instance. Không chạy lại bộ PHPUnit chỉ để chứng minh browser. |
| [docker-compose.yml](../../infrastructure/phase3-synthetic/docker-compose.yml) | Tham khảo cấu hình cũ, **không chạy nguyên trạng cho phương án mới**: chung network và có khai báo port frontend loopback. Không thay đổi stack cũ. |
| [nginx.conf](../../infrastructure/phase3-synthetic/browser-e2e/nginx.conf) | Tham khảo proxy `/api/`; địa chỉ hardcode thuộc deployment cũ, phải sửa/kiểm chứng cho môi trường mới, không xem source là bằng chứng cấu hình đang chạy. |
| [Dockerfile](../../infrastructure/phase3-synthetic/browser-e2e/Dockerfile), [playwright.config.js](../../infrastructure/phase3-synthetic/browser-e2e/playwright.config.js) | Tham khảo runner pin Playwright, một worker, retries 0 và tắt trace/video/screenshot. Image build trước không chứng minh image theo source hiện tại đã được build. |
| [reception.spec.js](../../infrastructure/phase3-synthetic/browser-e2e/reception.spec.js), [doctor-authorization.spec.js](../../infrastructure/phase3-synthetic/browser-e2e/doctor-authorization.spec.js) | Dùng làm case nháp B-01–B-09; phải review và sửa để nhận fixture operator, thay các helper tạo/đọc DB cũ, kiểm tra assertions/authorization và chính sách dữ liệu trước runtime. |
| [reporter.js](../../infrastructure/phase3-synthetic/browser-e2e/reporter.js) | Tham khảo báo cáo tối giản; kiểm tra output không chứa dữ liệu nhạy cảm trước khi xuất. |
| [PHASE_3_RECEPTION_OPERATIONS_REPORT.md](PHASE_3_RECEPTION_OPERATIONS_REPORT.md) | Giữ evidence lịch sử; cập nhật kết quả mới với phạm vi và trạng thái tách bạch. |

Giữ nguyên nhưng **ngừng phát triển và không dùng làm gate runtime**: toàn bộ
[redesign/](../../infrastructure/phase3-synthetic/browser-e2e/redesign/), gồm seed CLI, seed
engine, PostgreSQL session, approval verifier, fencing prototype, ledger SQL, seed package,
supervisor stub, architecture template và test prototype. [operator-topology.js](../../infrastructure/phase3-synthetic/browser-e2e/operator-topology.js)
single-network đã obsolete; không dùng để phê duyệt topology mới. Các
`fixtures.legacy.txt` và `preflight.legacy.txt` chỉ là reference, không đưa vào image hoặc chạy.
Không xóa bất kỳ file nào trong lượt này.

## 6. Các thay đổi tối thiểu cần làm sau quyết định

1. Review và tạo fixture SQL riêng cho từng case, với kiểm tra identity, scope, marker, ID,
   transaction và đầu ra tối thiểu. Không chứa dữ liệu thật, `DELETE`, reset DB hoặc migration.
   Không thực thi SQL từ các file legacy. Đối chiếu ràng buộc schema E2E và tác động trigger.
2. Sửa fixture adapter/spec để nhận **chỉ** thông tin fixture synthetic được operator cấp; bỏ
   mọi truy cập DB trực tiếp và lời gọi helper cũ từ browser. Các kiểm tra cần DB dùng bằng chứng
   read-only do operator thực hiện trên target đã xác minh, không báo là UI assertion.
3. Hoàn thiện preflight browser phù hợp môi trường mới và chỉ bỏ chốt từ chối hiện tại trong một
   thay đổi được review sau khi các gate sẵn sàng; không thay bằng approval tự khai. Không coi
   page route là tường lửa hay biện pháp duy nhất bảo vệ fixture.
4. Chuẩn bị cấu hình synthetic độc lập, subnet/listener và quy tắc egress phù hợp; quyền và
   credentials chỉ operator quản lý. Kiểm tra hiệu lực của network isolation và DB privileges,
   kể cả PUBLIC/role kế thừa; DB role cho fixture và API cần phân quyền theo nghiệp vụ tối thiểu.
5. Review test B-01–B-09, cleanup/artifact policy và đồng bộ báo cáo. Không tự xóa fixture; bảo
   đảm test tạo hoặc thay đổi qua UI/API cũng chỉ nhắm tới fixture marker của case tương ứng.

## 7. Thứ tự kiểm thử và gate trước runtime

Không có lệnh thực thi trong tài liệu này. Nếu cần tạo DB/instance/network mới, operator phải có
phê duyệt riêng trước provision; phê duyệt fixture và Browser E2E là các quyết định riêng, có phạm
vi/thời hạn, không suy diễn từ việc provision.

| Bước | Điều kiện và bằng chứng cần đối chiếu | Nếu thiếu |
|---|---|---|
| 1. Review | Operator và reviewer xác nhận DB mới, SQL fixture, marker/case, phạm vi ghi, quyền,
  rủi ro và kế hoạch không cleanup/retry. Không đọc `.env` hay trích credentials từ container. | BLOCKED |
| 2. Isolation | Sau phê duyệt provision, xác minh Docker daemon, container ID/image ID, mạng/subnet,
  routes, port bindings, volume, mounts và runner không socket/credentials; độc lập với manifest. | BLOCKED |
| 3. DB identity | Trên kết nối operator tới **target E2E đã xác định**, xác minh name, OID, system
  identifier, server IP/port, role/privileges; đối chiếu evidence ngoài DB, không connect
  `clinic_booking`. Kiểm tra không có dữ liệu thật và phạm vi CONNECT. Identity phải khớp trên
  chính session trước ghi; không chỉ tin tên DB hoặc file config. | BLOCKED |
| 4. API/frontend binding | Xác minh deployment ID/image/listener và proxy thực tế; quan sát request
  synthetic vô hại cùng bằng chứng API↔DB trên PostgreSQL E2E. Correlate các quan sát đủ chắc,
  không kết luận từ health check hoặc manifest đơn lẻ; không in secret, body hay dữ liệu bệnh nhân. | BLOCKED |
| 5. Fixture | Chỉ sau approval fixture: operator thực hiện SQL đã review theo case trên đúng session,
  kiểm tra identity/marker/ID và transaction. Lưu bằng chứng redacted, số dòng/ID fixture cần thiết.
  Dừng khi có writer khác, lỗi, identity đổi hoặc approval hết hạn. | BLOCKED/FAIL theo evidence |
| 6. Runner gate | Kiểm tra runner chỉ tới frontend, không DB/socket, test artifacts tắt, test list,
  fixture adapter và trạng thái UI an toàn. Cần approval browser mới và xác nhận không writer khác. | BLOCKED |
| 7. B-01–B-09 | Chạy đúng các case được phê duyệt; operator theo dõi identity, quyền, topology và
  expiry trong suốt lượt. Khi mất evidence dừng ngay và xác định outcome request đang bay; dừng
  runner không bảo đảm API đã hủy transaction đang thực hiện. Không test ngoài phạm vi. | NOT RUN hoặc kết quả thực tế |
| 8. Đối chiếu | Kiểm tra read-only trên đúng DB E2E; chỉ marker/ID thuộc lượt. Ghi case, status,
  assertion/count, lỗi redacted, thời gian, identity evidence và giới hạn; không lưu secret, cookie,
  storage state, HAR, screenshot, trace hoặc video mặc định. | PARTIAL nếu thiếu evidence |

Phê duyệt phải chỉ rõ operator, thời gian, DB/API/frontend identities, network và case/marker. Nếu
topology/deployment/identity thay đổi hoặc chứng cứ hết hiệu lực, dừng; không dùng lại approval
cũ. Nếu SQL thất bại trước COMMIT và rollback được xác nhận, báo thất bại và giữ evidence. Nếu
COMMIT timeout, mất kết nối hoặc rollback không xác nhận: **INDETERMINATE**, không retry, xóa hoặc
tạo lại dữ liệu để che lỗi; operator đối soát trên primary đã xác minh, bảo đảm transaction cũ đã
kết thúc, chỉ ra bằng chứng rồi mới quyết định bước tiếp theo. Không xem thiếu row là NOT COMMITTED.

## 8. Case và rủi ro còn mở

- B-01/B-02: search, tạo patient và review trùng; tạo hồ sơ không tự merge.
- B-03/B-04: check-in và late-arrival; HTTP 202 là recommendation, không phải check-in thành công.
- B-05/B-06/B-07: walk-in, replay/double submit, queue transitions/readmission, lỗi refresh và
  khóa thao tác khi stale. State DB do operator kiểm tra riêng, không dùng fixture lịch sử.
- B-08/B-09: doctor queue/accept và role/IDOR với dữ liệu synthetic riêng.
- Rủi ro tĩnh `crypto.randomUUID()` trong HTTP non-secure context chưa được browser xác minh.
  Không dùng cờ làm yếu chính sách browser; nếu cần TLS synthetic, thiết kế và phê duyệt riêng.
- Một số case hiện dùng helper fixture cũ và giả định thời gian; test clock endpoint không đóng
  băng mọi thao tác check-in. Cần review và kiểm chứng test thực tế, không tuyên bố các case PASS
  chỉ dựa vào discovery hoặc UI build.
- Khả năng quan sát API↔DB gắn với một request cụ thể, kiểm tra egress, quyền DB, no-writer và
  cách dừng request đang xử lý khi operator phát hiện thay đổi **chưa có bằng chứng đủ**. Quy trình
  thủ công không loại bỏ race; nếu không kiểm soát được, không chạy.
- Chi phí duy trì script fixture và đối chiếu bằng tay tăng theo số lượt. Chỉ xem xét automation
  có chọn lọc sau khi quy trình đã chạy an toàn và nhu cầu lặp lại được chứng minh.

## 9. Trạng thái đánh giá

Thiết kế B: **đề xuất, chưa triển khai**. Fixture SQL mới, môi trường E2E mới, DB role và adapter
browser: **NOT READY**. Kiểm thử runtime mới và Browser E2E B-01–B-09: **NOT RUN**. Không kết luận
Security PASS hoặc Phase 3 hoàn thành từ tài liệu này.
