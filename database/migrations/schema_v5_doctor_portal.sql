-- =====================================================================
-- Migration bổ sung lần 5: Cổng thông tin bác sĩ (Doctor Portal)
-- =====================================================================

-- Ghi chú nhanh của bác sĩ khi đang khám (khác với medical_records - đó là
-- hồ sơ bệnh án chính thức đã công bố cho bệnh nhân xem)
ALTER TABLE appointments ADD COLUMN IF NOT EXISTS doctor_visit_note TEXT;

-- Phòng khám cho từng ca làm việc + phòng khám mặc định của bác sĩ
ALTER TABLE doctor_schedules ADD COLUMN IF NOT EXISTS room VARCHAR(50);
ALTER TABLE doctor_profiles ADD COLUMN IF NOT EXISTS default_room VARCHAR(50);

-- Cập nhật dữ liệu mẫu: gán phòng khám cho lịch làm việc + phòng mặc định đã có
UPDATE doctor_schedules SET room = 'Phòng khám ' || (1 + (doctor_id % 3)) WHERE room IS NULL;
UPDATE doctor_profiles SET default_room = 'Phòng khám ' || (1 + (doctor_id % 3)) WHERE default_room IS NULL;