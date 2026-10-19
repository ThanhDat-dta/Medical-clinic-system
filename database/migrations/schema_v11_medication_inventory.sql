ALTER TABLE medications
    ALTER COLUMN stock_quantity TYPE NUMERIC(12,3) USING stock_quantity::NUMERIC(12,3),
    ALTER COLUMN low_stock_threshold TYPE NUMERIC(12,3) USING low_stock_threshold::NUMERIC(12,3),
    ADD COLUMN IF NOT EXISTS dispensing_unit VARCHAR(40) NOT NULL DEFAULT 'viên',
    ADD COLUMN IF NOT EXISTS package_name VARCHAR(40) NOT NULL DEFAULT 'đơn vị nhập',
    ADD COLUMN IF NOT EXISTS units_per_package NUMERIC(12,3) NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS indication TEXT,
    ADD COLUMN IF NOT EXISTS contraindications TEXT,
    ADD COLUMN IF NOT EXISTS common_side_effects TEXT;

UPDATE medications
SET indication = description
WHERE indication IS NULL
  AND description IS NOT NULL;

ALTER TABLE prescription_items
    ADD COLUMN IF NOT EXISTS quantity_mode VARCHAR(20) NOT NULL DEFAULT 'scheduled'
        CHECK (quantity_mode IN ('scheduled', 'manual')),
    ADD COLUMN IF NOT EXISTS units_per_dose NUMERIC(12,3) NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS total_quantity NUMERIC(12,3);

UPDATE prescription_items
SET total_quantity = units_per_dose * frequency_per_day * duration_days
WHERE total_quantity IS NULL
  AND frequency_per_day IS NOT NULL
  AND duration_days IS NOT NULL;

ALTER TABLE prescriptions
    ADD COLUMN IF NOT EXISTS dispensing_status VARCHAR(20) NOT NULL DEFAULT 'prescribed'
        CHECK (dispensing_status IN ('prescribed', 'dispensed', 'cancelled')),
    ADD COLUMN IF NOT EXISTS dispensed_at TIMESTAMP,
    ADD COLUMN IF NOT EXISTS dispensed_by BIGINT REFERENCES users(id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS stock_movements (
    id BIGSERIAL PRIMARY KEY,
    medication_id BIGINT NOT NULL REFERENCES medications(id),
    movement_type VARCHAR(30) NOT NULL
        CHECK (movement_type IN ('opening_balance', 'received', 'dispensed', 'returned', 'adjustment')),
    quantity_delta NUMERIC(12,3) NOT NULL CHECK (quantity_delta <> 0),
    prescription_id BIGINT REFERENCES prescriptions(id) ON DELETE SET NULL,
    package_quantity NUMERIC(12,3),
    package_name VARCHAR(40),
    reason TEXT,
    created_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_prescriptions_dispensing_status
    ON prescriptions (dispensing_status, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_stock_movements_medication_created
    ON stock_movements (medication_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_stock_movements_prescription
    ON stock_movements (prescription_id);

INSERT INTO stock_movements (medication_id, movement_type, quantity_delta, reason)
SELECT id, 'opening_balance', stock_quantity, 'Số dư tồn kho ban đầu khi áp dụng quản lý lịch sử kho'
FROM medications
WHERE stock_quantity > 0
  AND NOT EXISTS (
      SELECT 1 FROM stock_movements movement
      WHERE movement.medication_id = medications.id
  );
