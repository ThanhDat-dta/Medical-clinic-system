-- =====================================================================
-- Seed data - CHỈ DÙNG CHO MÔI TRƯỜNG DEVELOPMENT / DEMO
-- Mật khẩu demo cho tất cả tài khoản: Password@123
-- Hash dưới đây là bcrypt cost=10 của "Password@123"
-- =====================================================================

-- ---------------- SPECIALTIES ----------------
INSERT INTO specialties (name, slug, description) VALUES
('Nội tổng quát', 'noi-tong-quat', 'Khám và điều trị các bệnh lý nội khoa thông thường'),
('Nhi khoa', 'nhi-khoa', 'Khám và chăm sóc sức khỏe trẻ em'),
('Sản - Phụ khoa', 'san-phu-khoa', 'Khám thai sản và các bệnh lý phụ khoa'),
('Da liễu', 'da-lieu', 'Khám và điều trị các bệnh về da'),
('Tai - Mũi - Họng', 'tai-mui-hong', 'Khám và điều trị các bệnh tai mũi họng'),
('Răng - Hàm - Mặt', 'rang-ham-mat', 'Khám và điều trị nha khoa');

-- ---------------- ADMIN ----------------
INSERT INTO users (email, phone, password_hash, role, email_verified_at, is_active)
VALUES ('admin@clinic.local', '0900000001', '$2y$10$uUUEdopd.zenI9MbU/OdiOZxrNTsnjf26CQ3Be4IKCFbifywFzJMO', 'admin', NOW(), TRUE);

-- ---------------- RECEPTIONIST ----------------
INSERT INTO users (email, phone, password_hash, role, email_verified_at, is_active)
VALUES ('receptionist@clinic.local', '0900000002', '$2y$10$uUUEdopd.zenI9MbU/OdiOZxrNTsnjf26CQ3Be4IKCFbifywFzJMO', 'receptionist', NOW(), TRUE);

-- ---------------- DOCTORS (5) ----------------
INSERT INTO users (email, phone, password_hash, role, email_verified_at, is_active) VALUES
('bs.tranvanb@clinic.local', '0900000011', '$2y$10$uUUEdopd.zenI9MbU/OdiOZxrNTsnjf26CQ3Be4IKCFbifywFzJMO', 'doctor', NOW(), TRUE),
('bs.nguyenthic@clinic.local', '0900000012', '$2y$10$uUUEdopd.zenI9MbU/OdiOZxrNTsnjf26CQ3Be4IKCFbifywFzJMO', 'doctor', NOW(), TRUE),
('bs.lethid@clinic.local', '0900000013', '$2y$10$uUUEdopd.zenI9MbU/OdiOZxrNTsnjf26CQ3Be4IKCFbifywFzJMO', 'doctor', NOW(), TRUE),
('bs.phamvane@clinic.local', '0900000014', '$2y$10$uUUEdopd.zenI9MbU/OdiOZxrNTsnjf26CQ3Be4IKCFbifywFzJMO', 'doctor', NOW(), TRUE),
('bs.hoangvanf@clinic.local', '0900000015', '$2y$10$uUUEdopd.zenI9MbU/OdiOZxrNTsnjf26CQ3Be4IKCFbifywFzJMO', 'doctor', NOW(), TRUE);

INSERT INTO doctors (user_id, license_number, primary_specialty_id, employment_status)
SELECT u.id, 'GP-' || LPAD(u.id::text, 5, '0'), s.id, 'active'
FROM users u, specialties s
WHERE u.email = 'bs.tranvanb@clinic.local' AND s.slug = 'noi-tong-quat';

INSERT INTO doctors (user_id, license_number, primary_specialty_id, employment_status)
SELECT u.id, 'GP-' || LPAD(u.id::text, 5, '0'), s.id, 'active'
FROM users u, specialties s
WHERE u.email = 'bs.nguyenthic@clinic.local' AND s.slug = 'nhi-khoa';

INSERT INTO doctors (user_id, license_number, primary_specialty_id, employment_status)
SELECT u.id, 'GP-' || LPAD(u.id::text, 5, '0'), s.id, 'active'
FROM users u, specialties s
WHERE u.email = 'bs.lethid@clinic.local' AND s.slug = 'san-phu-khoa';

INSERT INTO doctors (user_id, license_number, primary_specialty_id, employment_status)
SELECT u.id, 'GP-' || LPAD(u.id::text, 5, '0'), s.id, 'active'
FROM users u, specialties s
WHERE u.email = 'bs.phamvane@clinic.local' AND s.slug = 'da-lieu';

INSERT INTO doctors (user_id, license_number, primary_specialty_id, employment_status)
SELECT u.id, 'GP-' || LPAD(u.id::text, 5, '0'), s.id, 'active'
FROM users u, specialties s
WHERE u.email = 'bs.hoangvanf@clinic.local' AND s.slug = 'tai-mui-hong';

INSERT INTO doctor_profiles (doctor_id, display_name, biography, years_of_experience, consultation_fee)
SELECT d.id, 'BS. Trần Văn B', 'Bác sĩ chuyên khoa Nội tổng quát với nhiều năm kinh nghiệm.', 10, 300000 FROM doctors d
JOIN users u ON u.id = d.user_id WHERE u.email = 'bs.tranvanb@clinic.local';
INSERT INTO doctor_profiles (doctor_id, display_name, biography, years_of_experience, consultation_fee)
SELECT d.id, 'BS. Nguyễn Thị C', 'Bác sĩ chuyên khoa Nhi, tận tâm với trẻ nhỏ.', 8, 300000 FROM doctors d
JOIN users u ON u.id = d.user_id WHERE u.email = 'bs.nguyenthic@clinic.local';
INSERT INTO doctor_profiles (doctor_id, display_name, biography, years_of_experience, consultation_fee)
SELECT d.id, 'BS. Lê Thị D', 'Bác sĩ chuyên khoa Sản - Phụ khoa.', 12, 350000 FROM doctors d
JOIN users u ON u.id = d.user_id WHERE u.email = 'bs.lethid@clinic.local';
INSERT INTO doctor_profiles (doctor_id, display_name, biography, years_of_experience, consultation_fee)
SELECT d.id, 'BS. Phạm Văn E', 'Bác sĩ chuyên khoa Da liễu.', 6, 300000 FROM doctors d
JOIN users u ON u.id = d.user_id WHERE u.email = 'bs.phamvane@clinic.local';
INSERT INTO doctor_profiles (doctor_id, display_name, biography, years_of_experience, consultation_fee)
SELECT d.id, 'BS. Hoàng Văn F', 'Bác sĩ chuyên khoa Tai Mũi Họng.', 9, 300000 FROM doctors d
JOIN users u ON u.id = d.user_id WHERE u.email = 'bs.hoangvanf@clinic.local';

-- Lịch làm việc mẫu: mỗi bác sĩ làm sáng (7h30-11h30) và chiều (13h30-17h30) từ T2-T6
INSERT INTO doctor_schedules (doctor_id, day_of_week, shift, start_time, end_time, slot_duration_minutes, max_capacity_percent)
SELECT d.id, dow, shift_data.shift, shift_data.start_time::time, shift_data.end_time::time, 20, 90
FROM doctors d
CROSS JOIN generate_series(1,5) AS dow -- Mon-Fri
CROSS JOIN (VALUES ('morning','07:30','11:30'), ('afternoon','13:30','17:30')) AS shift_data(shift, start_time, end_time);

-- ---------------- MEDICATIONS (danh mục) ----------------
INSERT INTO medications (name, generic_name, description) VALUES
('Paracetamol 500mg', 'Paracetamol', 'Thuốc hạ sốt, giảm đau thông thường'),
('Amoxicillin 500mg', 'Amoxicillin', 'Kháng sinh nhóm beta-lactam'),
('Loratadine 10mg', 'Loratadine', 'Thuốc kháng histamin điều trị dị ứng'),
('Omeprazole 20mg', 'Omeprazole', 'Thuốc ức chế bơm proton điều trị dạ dày'),
('Vitamin C 500mg', 'Ascorbic acid', 'Bổ sung vitamin C tăng đề kháng');

-- ---------------- DISEASES (danh mục) ----------------
INSERT INTO diseases (name, specialty_id, description, treatment_guide)
SELECT 'Viêm họng cấp', s.id, 'Tình trạng viêm niêm mạc họng cấp tính.', 'Nghỉ ngơi, uống nhiều nước, dùng thuốc theo chỉ định bác sĩ.'
FROM specialties s WHERE s.slug = 'tai-mui-hong';
INSERT INTO diseases (name, specialty_id, description, treatment_guide)
SELECT 'Viêm da cơ địa', s.id, 'Bệnh lý viêm da mạn tính, hay tái phát.', 'Dưỡng ẩm da, tránh chất kích ứng, dùng thuốc bôi theo chỉ định.'
FROM specialties s WHERE s.slug = 'da-lieu';

-- ---------------- PATIENTS (20 - rút gọn còn 5 mẫu tiêu biểu, có thể nhân rộng) ----------------
INSERT INTO users (email, phone, password_hash, role, email_verified_at, is_active) VALUES
('patient1@example.com', '0911111111', '$2y$10$uUUEdopd.zenI9MbU/OdiOZxrNTsnjf26CQ3Be4IKCFbifywFzJMO', 'patient', NOW(), TRUE),
('patient2@example.com', '0911111112', '$2y$10$uUUEdopd.zenI9MbU/OdiOZxrNTsnjf26CQ3Be4IKCFbifywFzJMO', 'patient', NOW(), TRUE),
('patient3@example.com', '0911111113', '$2y$10$uUUEdopd.zenI9MbU/OdiOZxrNTsnjf26CQ3Be4IKCFbifywFzJMO', 'patient', NOW(), TRUE);

INSERT INTO patients (user_id, full_name, date_of_birth, gender)
SELECT u.id, 'Nguyễn Văn A', '1990-05-12', 'male' FROM users u WHERE u.email = 'patient1@example.com';
INSERT INTO patients (user_id, full_name, date_of_birth, gender)
SELECT u.id, 'Trần Thị B', '1995-08-23', 'female' FROM users u WHERE u.email = 'patient2@example.com';
INSERT INTO patients (user_id, full_name, date_of_birth, gender)
SELECT u.id, 'Lê Văn C', '1988-01-30', 'male' FROM users u WHERE u.email = 'patient3@example.com';

-- Ghi chú: mở rộng thêm 17 bệnh nhân và 50 appointments mẫu bằng script backend/src/Command/SeedDemoDataCommand.php
-- (chạy `bin/cake seed_demo_data` sau khi cài đặt) để tránh phình file SQL seed thủ công.
