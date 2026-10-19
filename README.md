# Hệ Thống Đặt Lịch Khám Bệnh + Chatbot AI (Phase 1 MVP)

Backend **CakePHP 5** (REST API) + Frontend **React 18 + TypeScript + Vite + Tailwind**,
database **PostgreSQL 16**, hàng đợi **Redis**, chatbot hỗ trợ **OpenAI hoặc Ollama**.

> ⚠️ **Đây là bản Phase 1 (MVP lõi)**, đủ để cài đặt và chạy demo end-to-end. Các phần
> sau được dựng khung sẵn (interface + thư mục) nhưng **chưa** tích hợp provider thật:
> - SMS Gateway thật (dùng `DemoSmsProvider` miễn phí khi phát triển; chưa gửi SMS ra mạng)
> - Realtime SSE cho hàng chờ/dashboard (chưa implement, có TODO trong `Service/`)
> - Socket.IO cho chat 2 chiều thời gian thực (chatbot hiện dùng request/response)
> - Thanh toán online (bảng `payments` đã có, chưa có luồng thanh toán)
> - GDPR/HIPAA-style compliance đầy đủ (đã có `audit_logs`, cần bổ sung chính sách xóa dữ liệu)
>
> Các phần này có thể được bổ sung trong các lượt làm việc tiếp theo.

## 1. Yêu cầu hệ thống

- PHP >= 8.2 (khuyến nghị 8.3), Composer 2.x
- Node.js >= 20, npm
- Docker + Docker Compose (khuyến nghị, để có PostgreSQL/Redis/Mailpit ngay)
- Chat AI: OpenAI API (cần API key, tính phí theo mức sử dụng) hoặc Ollama tự host
  (không tính phí token, nhưng dùng tài nguyên máy chủ)

## 2. Cài đặt nhanh bằng Docker (khuyến nghị)

```bash
# 1. Sao chép file môi trường
cp backend/.env.example backend/.env
cp frontend/.env.example frontend/.env

# 2. Chỉnh sửa backend/.env: đặt SECURITY_SALT, JWT_SECRET ngẫu nhiên
#    (có thể dùng: php -r "echo bin2hex(random_bytes(32));")
#    SMS_PROVIDER=demo chỉ mô phỏng OTP trong response khi APP_DEBUG=true; không gửi SMS thật.
#    Khi triển khai thật, SMS_PROVIDER=null sẽ từ chối gửi thay vì báo thành công giả.

# 3. Khởi động toàn bộ stack
docker compose up -d --build

# 4. Cài đặt dependency PHP bên trong container (lần đầu)
docker compose exec backend composer install

# 5. Khi PostgreSQL khởi tạo database lần đầu, database/setup.sql tự tạo schema,
#    nạp seed.sql và chạy toàn bộ migration theo đúng thứ tự.
#    Thêm 20 bệnh nhân + 50 appointments mẫu:
docker compose exec backend php bin/cake.php seed_demo_data

# 6. Truy cập
# Frontend:      http://localhost:5173
# Backend API:   http://localhost:8080/api/v1
# Mailpit (xem email test): http://localhost:8025
```

> `database/setup.sql` chỉ dành cho database mới/volume PostgreSQL trống; Docker
> chỉ tự chạy file khởi tạo khi tạo data directory lần đầu. Không chạy lại script
> này trên database đang có dữ liệu.
> Nếu database cũ được tạo theo hướng dẫn trước đây (chỉ chạy `schema.sql` và
> `seed.sql`), áp dụng lần lượt các migration bổ sung dưới đây:
>
> ```bash
> docker compose exec -T postgres psql -v ON_ERROR_STOP=1 -U clinic_user -d clinic_booking -f /docker-entrypoint-initdb.d/migrations/schema_v13_schedule_status.sql
> ```
> Database hiện có cũng cần migration mới nhất về yêu cầu hủy lịch:
>
> ```bash
> docker compose exec -T postgres psql -v ON_ERROR_STOP=1 -U clinic_user -d clinic_booking -f /docker-entrypoint-initdb.d/migrations/schema_v14_appointment_cancellation_requests.sql
> ```
> Bật hàng chờ lịch khám:
>
> ```bash
> docker compose exec -T postgres psql -v ON_ERROR_STOP=1 -U clinic_user -d clinic_booking -f /docker-entrypoint-initdb.d/migrations/schema_v15_appointment_waitlist.sql
> ```
> Cập nhật hệ thống giữ chỗ 5 phút, tiếp nhận Walk-in và điều phối hàng đợi:
>
> ```bash
> docker compose exec -T postgres psql -v ON_ERROR_STOP=1 -U clinic_user -d clinic_booking < database/migrations/schema_v16_hybrid_queue.sql
> ```
> Bật kho kiến thức RAG cho chatbot AI:
>
> ```bash
> docker compose exec -T postgres psql -v ON_ERROR_STOP=1 -U clinic_user -d clinic_booking -f /docker-entrypoint-initdb.d/migrations/schema_v8_chat_knowledge.sql
> ```

## 3. Cài đặt thủ công (không dùng Docker)

### Backend

```bash
cd backend
cp .env.example .env    # rồi chỉnh sửa các giá trị DB_*, SECURITY_SALT, JWT_SECRET
composer install

# Tạo database PostgreSQL 16 rỗng, sau đó chạy từ thư mục backend:
psql -v ON_ERROR_STOP=1 -U <user> -d clinic_booking -f ../database/setup.sql
php bin/cake.php seed_demo_data

# Chạy server dev
bin/cake server -p 8080
```

Với database hiện có đã được tạo theo hướng dẫn cũ, chạy migration
`database/migrations/schema_v13_schedule_status.sql` một lần thay vì chạy lại
`database/setup.sql`. Chạy thêm `database/migrations/schema_v14_appointment_cancellation_requests.sql`
để bật quản lý yêu cầu hủy lịch của bác sĩ, sau đó chạy
`database/migrations/schema_v15_appointment_waitlist.sql` để bật hàng chờ.
Áp dụng `database/migrations/schema_v16_hybrid_queue.sql` để bật giữ slot online
trong 5 phút, tiếp nhận Walk-in và trạng thái trễ hẹn.
Chạy `database/migrations/schema_v8_chat_knowledge.sql` để tạo kho kiến thức RAG cho chatbot.
Với Docker, service `queue_scheduler` phát lời mời hàng chờ mỗi phút; khi chạy thủ công,
chạy `php bin/cake.php dispatch_appointment_waitlist` định kỳ.

Đặt lịch online cung cấp khám nhanh 15 phút và khám kỹ/chuyên sâu 30 phút.
Lễ tân có thể tiếp nhận Walk-in tại **Quản lý lịch hẹn**; hệ thống gán lượt vào
khoảng trống 15 phút không chồng lịch online hoặc slot đang được giữ. Bác sĩ
xem hàng đợi cập nhật theo thời gian thực và gọi bệnh nhân tiếp theo; lịch đã
check-in đúng giờ được ưu tiên, Walk-in theo thứ tự đến, lịch đến trễ được
đẩy xuống cuối. EWT dùng tối đa 5 ca hoàn tất gần nhất trong ngày và cộng
2 phút thời gian đệm.

### Frontend

```bash
cd frontend
cp .env.example .env
npm install
npm run dev
```

## 4. Tài khoản demo (chỉ dùng cho development)

Mật khẩu cho tất cả tài khoản demo: **`Password@123`**

| Vai trò | Định danh đăng nhập |
|---|---|
| Admin | `admin@clinic.local` |
| Lễ tân | `receptionist@clinic.local` |
| Bác sĩ (Nội tổng quát) | `bs.tranvanb@clinic.local` |
| Bác sĩ (Nhi khoa) | `bs.nguyenthic@clinic.local` |
| Bệnh nhân | `patient1@example.com` |

## 5. Lưu trữ riêng tư và OTP demo

Hình ảnh y tế và tài liệu xác minh được lưu trong S3-compatible private bucket. Cấu hình
`STORAGE_ENDPOINT`, `STORAGE_REGION`, `STORAGE_BUCKET`, `STORAGE_ACCESS_KEY` và
`STORAGE_SECRET_KEY` trong `backend/.env` trước khi dùng các chức năng tải tệp. Bucket
phải riêng tư; liên kết mở tệp do server ký và có thời hạn ngắn.

Để mô phỏng OTP không mất phí cho đồ án, dùng `SMS_PROVIDER=demo` cùng
`APP_DEBUG=true`. Endpoint `/api/auth/request-otp` trả `demo_code` ngay trên response,
ghi rõ đây không phải SMS. Với `APP_DEBUG=false`, cấu hình `demo` sẽ bị từ chối; provider
`null` cũng trả lỗi 503 thay vì ghi OTP ra log hoặc giả báo đã gửi.

## 6. Cấu hình Chat AI

Chọn provider trong `backend/.env` bằng `AI_PROVIDER`.

### Ollama tự host

Compose có profile `local-ai`; Ollama không publish cổng ra host/Internet. Cấu hình:

```dotenv
AI_PROVIDER=ollama
OLLAMA_BASE_URL=http://ollama:11434
OLLAMA_MODEL=qwen3:4b
AI_REQUEST_TIMEOUT_SECONDS=180
```

Khởi động stack và tải model một lần:

```bash
docker compose --profile local-ai up -d --build
docker compose exec ollama ollama pull qwen3:4b
```

Nếu backend đã chạy mà mới bật profile, khởi động lại backend để nó nhận được hostname
`ollama`. Không dùng `localhost` làm `OLLAMA_BASE_URL` bên trong backend container.
Model chạy trên CPU nếu máy chủ không được cấu hình GPU cho Docker; phản hồi có thể chậm,
đặc biệt dưới tải đồng thời. Hãy đánh giá chất lượng tiếng Việt và hướng dẫn an toàn y tế
trước khi mở chatbot cho bệnh nhân. Ollama không tính phí API/token nhưng vẫn tiêu tốn tài
nguyên và chi phí vận hành máy chủ. Không mở cổng `11434` ra Internet.

### OpenAI API

Đặt `AI_PROVIDER=openai`, rồi thêm vào `backend/.env`:

```dotenv
OPENAI_API_KEY=sk-xxxxxxxx
OPENAI_MODEL=gpt-4o-mini
```

OpenAI tính phí theo mức sử dụng. `AI_MONTHLY_TOKEN_LIMIT_PER_USER` giới hạn quota ứng dụng,
không thay thế giới hạn chi tiêu ở tài khoản OpenAI. RAG được dùng chung cho cả hai provider.
**Không commit file `.env` chứa API key thật lên GitHub** (`.gitignore` đã loại trừ sẵn).

## 7. Cấu trúc thư mục

```
medical-clinic-system/
├── backend/            # CakePHP 5 REST API
│   └── src/
│       ├── Controller/Api/       # Endpoint cho patient/doctor/admin
│       ├── Model/Table|Entity/   # ORM
│       ├── Service/              # Business logic (AppointmentService, ChatAiService...)
│       ├── Integration/          # AI (OpenAI), SMS, Email, Storage - interface generic
│       └── Command/              # bin/cake seed_demo_data, jobs...
├── frontend/           # React + TS + Vite + Tailwind (dark mode, responsive)
├── database/
│   ├── setup.sql       # Cài mới: base schema, seed và tất cả migrations
│   ├── migrations/schema.sql
│   └── seeds/seed.sql
├── infrastructure/     # Dockerfile, nginx, supervisor (production)
├── storage/private/    # KHÔNG public - metadata hình ảnh y tế nằm ở DB, file thật ở S3
└── docker-compose.yml
```

## 8. Quy tắc nghiệp vụ quan trọng đã cài đặt

- **Hủy/dời lịch**: >24h tự do, 2-24h cần xác nhận lại, <2h không cho tự thao tác
  (xem `backend/src/Service/AppointmentService.php`).
- **Không đặt kín 100% công suất**: mỗi ca làm việc chỉ mở tối đa `max_capacity_percent`
  (mặc định 90%) số slot khả dụng.
- **Đặt lịch trực tuyến**: tuân theo giờ hoạt động, giới hạn lịch trong ngày, trạng thái
  bật/tắt đặt lịch và yêu cầu admin xác nhận trong `clinic_settings`.
- **Yêu cầu hủy của bác sĩ**: được xử lý riêng với lịch mới chờ xác nhận; admin có thể
  duyệt hủy hoặc từ chối yêu cầu.
- **Chatbot AI**: luôn kèm disclaimer y tế, giới hạn token/tháng/người dùng, lưu lịch sử
  12 tháng, không chẩn đoán thay bác sĩ. Chatbot truy xuất tối đa 4 mục từ kho kiến thức
  và bài viết đã đăng; quản trị viên cập nhật tại `/admin/chat-knowledge`. Tin nhắn tối đa
  1.000 ký tự; dấu hiệu cấp cứu nhận hướng dẫn gọi 115 cố định mà không gửi OpenAI.
  Cần cấu hình `OPENAI_API_KEY`; RAG không phát sinh phí tìm kiếm, nhưng nội dung prompt
  vẫn được gửi tới AI provider như luồng chatbot hiện tại.
- **Hình ảnh y tế**: chỉ lưu metadata + storage_key trong DB, file thật trên private
  S3-compatible bucket, truy cập qua signed URL có thời hạn. Bác sĩ chỉ truy cập hồ sơ
  bệnh nhân đã khám; bác sĩ cần gắn ảnh/tài liệu với lịch khám của chính mình.
- **Hồ sơ xác minh bác sĩ**: bác sĩ tải PDF/ảnh bằng cấp lên vùng lưu trữ riêng; admin
  mở bằng liên kết tạm thời và không thể duyệt hồ sơ chưa có tài liệu gốc.
- **Hàng chờ lịch khám**: bệnh nhân đăng ký theo bác sĩ/ngày/ca; hệ thống gửi lời mời
  trong ứng dụng khi có slot trống. Lời mời hết hạn sau 5 phút nếu chưa được nhận.
- **Thông báo trong ứng dụng**: lịch mới, thay đổi lịch, yêu cầu hủy và kết quả khám
  hiển thị cho bệnh nhân, bác sĩ hoặc quản trị viên liên quan; chuông làm mới định kỳ.
- **Báo cáo quản trị**: `/admin/reports` thống kê lịch khám và tỷ lệ không đến (chỉ
  tính lịch đã đến giờ); quản trị viên có thể xuất tối đa 10.000 lịch ra Excel.
  Chức năng thanh toán online chưa được triển khai.
- **OTP qua SMS**: `SMS_PROVIDER=demo` trả mã demo trong API response khi `APP_DEBUG=true`,
  không ghi mã ra log và không phát sinh phí. Provider `null`/chưa hỗ trợ trả lỗi 503,
  không xác nhận SMS đã gửi. Cần tích hợp gateway có phí trước khi vận hành thật.
- **Kết quả khám**: chỉ hiển thị cho bệnh nhân sau khi bác sĩ "publish" (`is_published`).

## 9. Bước tiếp theo đề xuất

1. Chạy `composer install` + kiểm thử API bằng Postman/Insomnia.
2. Bổ sung SSE cho hàng chờ/dashboard realtime.
3. Cắm SMS Gateway thật (implement `SmsServiceInterface`).
4. Viết PHPUnit test cho `AppointmentService` và luồng hàng chờ.
5. Bổ sung 2FA cho admin/bác sĩ trước khi triển khai production.
