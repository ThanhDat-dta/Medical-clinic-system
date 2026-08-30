-- =====================================================================
-- Migration bổ sung lần 3 (chạy SAU schema.sql + seed.sql + schema_v2_additions.sql)
-- =====================================================================

-- Bệnh nhân: thêm cân nặng/chiều cao (để hiển thị "Thông tin sức khỏe")
ALTER TABLE patients ADD COLUMN IF NOT EXISTS weight_kg NUMERIC(5,2);
ALTER TABLE patients ADD COLUMN IF NOT EXISTS height_cm NUMERIC(5,2);

-- Hồ sơ khám: thêm chỉ số sinh hiệu đo tại buổi khám + lưu ý + kế hoạch tái khám
ALTER TABLE medical_records ADD COLUMN IF NOT EXISTS blood_pressure VARCHAR(20);   -- vd "142/88"
ALTER TABLE medical_records ADD COLUMN IF NOT EXISTS heart_rate SMALLINT;          -- bpm
ALTER TABLE medical_records ADD COLUMN IF NOT EXISTS spo2 SMALLINT;                -- %
ALTER TABLE medical_records ADD COLUMN IF NOT EXISTS weight_at_visit NUMERIC(5,2); -- kg lúc khám
ALTER TABLE medical_records ADD COLUMN IF NOT EXISTS advice_note TEXT;             -- "Lưu ý"
ALTER TABLE medical_records ADD COLUMN IF NOT EXISTS follow_up_note TEXT;          -- "Tái khám"
ALTER TABLE medical_records ADD COLUMN IF NOT EXISTS overall_rating SMALLINT;      -- bệnh nhân đánh giá buổi khám (1-5 sao)

-- Kết quả xét nghiệm dạng bảng (Chỉ số / Kết quả / Tham chiếu / Đánh giá)
CREATE TABLE IF NOT EXISTS medical_record_lab_results (
    id                BIGSERIAL PRIMARY KEY,
    medical_record_id BIGINT NOT NULL REFERENCES medical_records(id) ON DELETE CASCADE,
    test_name         VARCHAR(150) NOT NULL,
    result_value      VARCHAR(50) NOT NULL,
    reference_range   VARCHAR(50),
    evaluation        VARCHAR(20) CHECK (evaluation IN ('normal', 'high', 'low')),
    sort_order        SMALLINT DEFAULT 0
);
CREATE INDEX IF NOT EXISTS idx_lab_results_record ON medical_record_lab_results(medical_record_id);