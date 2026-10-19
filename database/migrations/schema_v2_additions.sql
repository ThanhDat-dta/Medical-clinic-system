-- =====================================================================
-- Migration bổ sung (chạy SAU schema.sql + seed.sql đã có) - chỉ thêm cột/
-- bảng mới, không đụng tới dữ liệu hiện có.
-- =====================================================================

-- Bệnh nhân: thêm nhóm máu (địa chỉ "address" đã có sẵn từ trước)
ALTER TABLE patients ADD COLUMN IF NOT EXISTS blood_type VARCHAR(5);

-- Bác sĩ: thêm tên bệnh viện/cơ sở công tác + nhãn chuyên môn (hiển thị dạng badge)
ALTER TABLE doctor_profiles ADD COLUMN IF NOT EXISTS hospital_name VARCHAR(255);
ALTER TABLE doctor_profiles ADD COLUMN IF NOT EXISTS specialty_tags VARCHAR(255);
-- specialty_tags lưu dạng chuỗi phân cách bởi dấu phẩy, ví dụ: "Siêu âm tim,Tăng huyết áp"

-- Đánh giá bác sĩ từ bệnh nhân (dùng để tính số sao trung bình + số lượt đánh giá)
CREATE TABLE IF NOT EXISTS doctor_reviews (
    id            BIGSERIAL PRIMARY KEY,
    doctor_id     BIGINT NOT NULL REFERENCES doctors(id) ON DELETE CASCADE,
    patient_id    BIGINT NOT NULL REFERENCES patients(id) ON DELETE CASCADE,
    appointment_id BIGINT REFERENCES appointments(id),
    rating        SMALLINT NOT NULL CHECK (rating BETWEEN 1 AND 5),
    comment       TEXT,
    created_at    TIMESTAMP NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_doctor_reviews_doctor ON doctor_reviews(doctor_id);

-- ---- Cập nhật dữ liệu mẫu cho các bác sĩ đã có (demo) ----
UPDATE doctor_profiles dp SET
    hospital_name = CASE d.id
        WHEN (SELECT id FROM doctors ORDER BY id LIMIT 1 OFFSET 0) THEN 'BV Chợ Rẫy'
        WHEN (SELECT id FROM doctors ORDER BY id LIMIT 1 OFFSET 1) THEN 'BV Nhi Đồng 1'
        WHEN (SELECT id FROM doctors ORDER BY id LIMIT 1 OFFSET 2) THEN 'BV Từ Dũ'
        WHEN (SELECT id FROM doctors ORDER BY id LIMIT 1 OFFSET 3) THEN 'BV Da Liễu TP.HCM'
        WHEN (SELECT id FROM doctors ORDER BY id LIMIT 1 OFFSET 4) THEN 'BV Tai Mũi Họng TP.HCM'
        ELSE 'Phòng Khám Master'
    END,
    specialty_tags = CASE d.id
        WHEN (SELECT id FROM doctors ORDER BY id LIMIT 1 OFFSET 0) THEN 'Siêu âm tim,Tăng huyết áp'
        WHEN (SELECT id FROM doctors ORDER BY id LIMIT 1 OFFSET 1) THEN 'Sơ sinh,Dinh dưỡng nhi'
        WHEN (SELECT id FROM doctors ORDER BY id LIMIT 1 OFFSET 2) THEN 'Thai kỳ nguy cơ cao,Siêu âm sản'
        WHEN (SELECT id FROM doctors ORDER BY id LIMIT 1 OFFSET 3) THEN 'Viêm da cơ địa,Trị mụn'
        WHEN (SELECT id FROM doctors ORDER BY id LIMIT 1 OFFSET 4) THEN 'Viêm xoang,Nội soi tai mũi họng'
        ELSE NULL
    END
FROM doctors d WHERE dp.doctor_id = d.id;

-- Vài đánh giá mẫu (chỉ để demo hiển thị số sao - xóa nếu không cần)
INSERT INTO doctor_reviews (doctor_id, patient_id, rating, comment)
SELECT d.id, p.id, (3 + (random() * 2))::int, 'Bác sĩ tận tâm, tư vấn rõ ràng.'
FROM doctors d
CROSS JOIN patients p
LIMIT 30
ON CONFLICT DO NOTHING;