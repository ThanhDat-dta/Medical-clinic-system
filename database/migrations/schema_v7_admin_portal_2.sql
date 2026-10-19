-- =====================================================================
-- Migration bổ sung lần 7: Admin Portal Phần 2/2
-- (Xác nhận ca làm việc, Xác nhận thông tin bác sĩ, Đăng bài/Tin tức nâng
-- cao, Cài đặt hệ thống + Phân quyền + Nhật ký hệ thống)
-- =====================================================================

-- ---- 1. Luồng duyệt ca làm việc bác sĩ đăng ký ----
-- Trước đây bác sĩ tự thêm ca làm việc thì có hiệu lực ngay. Từ giờ ca mới
-- đăng ký sẽ ở trạng thái "pending" chờ admin duyệt mới thật sự có hiệu lực
-- (được tính vào available-slots).
ALTER TABLE doctor_schedules ADD COLUMN IF NOT EXISTS status VARCHAR(20) NOT NULL DEFAULT 'approved'
    CHECK (status IN ('pending', 'approved', 'rejected'));
ALTER TABLE doctor_schedules ADD COLUMN IF NOT EXISTS doctor_note TEXT;
ALTER TABLE doctor_schedules ADD COLUMN IF NOT EXISTS reviewed_at TIMESTAMP;
ALTER TABLE doctor_schedules ADD COLUMN IF NOT EXISTS reviewed_by BIGINT REFERENCES users(id);
ALTER TABLE doctor_schedules ADD COLUMN IF NOT EXISTS created_at TIMESTAMP NOT NULL DEFAULT NOW();

-- ---- 2. Trạng thái bài viết (Đăng bài/Tin tức nâng cao cho admin) ----
ALTER TABLE articles ADD COLUMN IF NOT EXISTS status VARCHAR(20) NOT NULL DEFAULT 'published'
    CHECK (status IN ('draft', 'pending', 'published'));
UPDATE articles SET status = CASE WHEN is_published THEN 'published' ELSE 'draft' END;

-- ---- 3. Cài đặt hệ thống (1 dòng duy nhất) ----
CREATE TABLE IF NOT EXISTS clinic_settings (
    id                             SERIAL PRIMARY KEY,
    opening_time                   TIME NOT NULL DEFAULT '07:00',
    closing_time                   TIME NOT NULL DEFAULT '17:30',
    max_patients_per_day           INTEGER NOT NULL DEFAULT 150,
    default_slot_duration_minutes  SMALLINT NOT NULL DEFAULT 30,
    allow_online_booking           BOOLEAN NOT NULL DEFAULT TRUE,
    require_admin_approval         BOOLEAN NOT NULL DEFAULT FALSE,
    auto_email_confirmation        BOOLEAN NOT NULL DEFAULT TRUE,
    sms_reminder                   BOOLEAN NOT NULL DEFAULT TRUE,
    clinic_name                    VARCHAR(255) NOT NULL DEFAULT 'Phòng Khám Master',
    clinic_address                 VARCHAR(255) DEFAULT '123 Nguyễn Huệ, Quận 1, TP.HCM',
    clinic_phone                   VARCHAR(20) DEFAULT '1900123456',
    clinic_email                   VARCHAR(255) DEFAULT 'lienhe@phongkhamabc.vn',
    updated_at                     TIMESTAMP NOT NULL DEFAULT NOW()
);
INSERT INTO clinic_settings (id) VALUES (1) ON CONFLICT (id) DO NOTHING;

-- ---- 4. Dữ liệu mẫu để test luồng duyệt (demo) ----

-- Bác sĩ Hoàng Văn F đăng ký thêm 1 ca làm việc thứ 7, đang chờ duyệt
INSERT INTO doctor_schedules (doctor_id, day_of_week, shift, start_time, end_time, slot_duration_minutes, room, status, doctor_note, created_at)
SELECT d.id, 6, 'afternoon', '13:30', '17:00', 20, 'Phòng 2', 'pending',
       'Tôi muốn đổi phòng 2 sang phòng 3 vào thứ 7 do phòng 2 đang bảo trì.', NOW() - INTERVAL '1 day'
FROM doctors d JOIN users u ON u.id = d.user_id WHERE u.email = 'bs.hoangvanf@clinic.local';

-- Bác sĩ Trần Văn B đăng ký 1 ca làm việc mới, đang chờ duyệt
INSERT INTO doctor_schedules (doctor_id, day_of_week, shift, start_time, end_time, slot_duration_minutes, room, status, doctor_note, created_at)
SELECT d.id, 6, 'morning', '08:00', '12:00', 20, 'Phòng 2', 'pending',
       'Đăng ký thêm ca sáng thứ 7 để hỗ trợ bệnh nhân không đi khám được ngày thường.', NOW() - INTERVAL '2 hours'
FROM doctors d JOIN users u ON u.id = d.user_id WHERE u.email = 'bs.tranvanb@clinic.local';

-- Hồ sơ bằng cấp mới của bác sĩ, đang chờ admin xác minh
INSERT INTO doctor_qualifications (doctor_id, qualification_type, institution, title, year, verified_status)
SELECT d.id, 'Chứng chỉ hành nghề', 'ĐH Y Dược TP.HCM', 'Chuyên khoa I Da liễu', 2022, 'pending'
FROM doctors d JOIN users u ON u.id = d.user_id WHERE u.email = 'bs.phamvane@clinic.local';

INSERT INTO doctor_qualifications (doctor_id, qualification_type, institution, title, year, verified_status)
SELECT d.id, 'Cập nhật chứng chỉ', 'BV Nhân dân Gia Định', 'Chứng chỉ Nội soi tiêu hóa nâng cao', 2026, 'pending'
FROM doctors d JOIN users u ON u.id = d.user_id WHERE u.email = 'bs.nguyenthic@clinic.local';

-- Vài bài viết ở trạng thái chờ duyệt/bản nháp để test tab lọc
UPDATE articles SET status = 'draft' WHERE slug = '5-bai-tap-giam-dau-lung-tai-nha';
UPDATE articles SET status = 'pending' WHERE slug = 'vaccine-cum-hang-nam-ai-can-tiem';