# Hệ Thống Đặt Lịch Khám Bệnh + Chatbot AI (Phase 1 MVP)

Backend **CakePHP 5** (REST API) + Frontend **React 18 + TypeScript + Vite + Tailwind**,
database **PostgreSQL 16**, hàng đợi **Redis**, chatbot tích hợp **OpenAI**.

> ⚠️ **Đây là bản Phase 1 (MVP lõi)**, đủ để cài đặt và chạy demo end-to-end. Các phần
> sau được dựng khung sẵn (interface + thư mục) nhưng **chưa** tích hợp provider thật:
> - SMS Gateway thật (đang dùng `NullSmsProvider` chỉ ghi log)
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
- Tài khoản OpenAI API key (tùy chọn — chatbot sẽ báo lỗi rõ ràng nếu chưa cấu hình,
  các chức năng khác của hệ thống không phụ thuộc vào OpenAI)

## 2. Cài đặt nhanh bằng Docker (khuyến nghị)

```bash
# 1. Sao chép file môi trường
cp backend/.env.example backend/.env
cp frontend/.env.example frontend/.env

# 2. Chỉnh sửa backend/.env: đặt SECURITY_SALT, JWT_SECRET ngẫu nhiên
#    (có thể dùng: php -r "echo bin2hex(random_bytes(32));")

# 3. Khởi động toàn bộ stack
docker compose up -d --build

# 4. Cài đặt dependency PHP bên trong container (lần đầu)
docker compose exec backend composer install

# 5. Chạy migration + seed data mẫu
docker compose exec postgres psql -U clinic_user -d clinic_booking -f /docker-entrypoint-initdb.d/1-migrations/schema.sql
docker compose exec postgres psql -U clinic_user -d clinic_booking -f /docker-entrypoint-initdb.d/2-seeds/seed.sql
docker compose exec backend php bin/cake.php seed_demo_data   # thêm 20 bệnh nhân + 50 appointments mẫu

# 6. Truy cập
# Frontend:      http://localhost:5173
# Backend API:   http://localhost:8080/api/v1
# Mailpit (xem email test): http://localhost:8025
```

## 3. Cài đặt thủ công (không dùng Docker)

### Backend

```bash
cd backend
cp .env.example .env    # rồi chỉnh sửa các giá trị DB_*, SECURITY_SALT, JWT_SECRET
composer install

# Tạo database PostgreSQL 16 thủ công, sau đó:
psql -U <user> -d clinic_booking -f ../database/migrations/schema.sql
psql -U <user> -d clinic_booking -f ../database/seeds/seed.sql
php bin/cake.php seed_demo_data

# Chạy server dev
bin/cake server -p 8080
```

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

## 5. Cấu hình OpenAI Chatbot

Thêm vào `backend/.env`:

```
OPENAI_API_KEY=sk-xxxxxxxx
OPENAI_MODEL=gpt-4o-mini
```

**Không commit file `.env` chứa API key thật lên GitHub** (`.gitignore` đã loại trừ sẵn).
Nếu chưa có key, chatbot sẽ trả lỗi rõ ràng thay vì crash ngầm.

## 6. Cấu trúc thư mục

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
│   ├── migrations/schema.sql
│   └── seeds/seed.sql
├── infrastructure/     # Dockerfile, nginx, supervisor (production)
├── storage/private/    # KHÔNG public - metadata hình ảnh y tế nằm ở DB, file thật ở S3
└── docker-compose.yml
```

## 7. Quy tắc nghiệp vụ quan trọng đã cài đặt

- **Hủy/dời lịch**: >24h tự do, 2-24h cần xác nhận lại, <2h không cho tự thao tác
  (xem `backend/src/Service/AppointmentService.php`).
- **Không đặt kín 100% công suất**: mỗi ca làm việc chỉ mở tối đa `max_capacity_percent`
  (mặc định 90%) số slot khả dụng.
- **Chatbot AI**: luôn kèm disclaimer y tế, giới hạn token/tháng/người dùng, lưu lịch sử
  12 tháng, không chẩn đoán thay bác sĩ.
- **Hình ảnh y tế**: chỉ lưu metadata + storage_key trong DB, file thật trên private
  S3-compatible bucket, truy cập qua signed URL có thời hạn.
- **Kết quả khám**: chỉ hiển thị cho bệnh nhân sau khi bác sĩ "publish" (`is_published`).

## 8. Bước tiếp theo đề xuất

1. Chạy `composer install` + kiểm thử API bằng Postman/Insomnia.
2. Bổ sung SSE cho hàng chờ/dashboard realtime (`Service/QueueBroadcastService.php` - chưa tạo).
3. Cắm SMS Gateway thật (implement `SmsServiceInterface`).
4. Viết PHPUnit test cho `AppointmentService` (rule hủy/dời lịch là phần rủi ro nhất).
5. Bổ sung 2FA cho admin/bác sĩ khi lên production (đã tạm tắt để dễ debug theo yêu cầu).
