BEGIN;

ALTER TABLE patients
    ADD COLUMN IF NOT EXISTS patient_code VARCHAR(24)
    GENERATED ALWAYS AS ('PT-' || lpad(id::TEXT, 8, '0')) STORED;

CREATE UNIQUE INDEX IF NOT EXISTS uq_patients_patient_code
    ON patients(patient_code);

ALTER TABLE patient_medical_history
    ADD COLUMN IF NOT EXISTS history_type VARCHAR(32) NOT NULL DEFAULT 'condition',
    ADD COLUMN IF NOT EXISTS source VARCHAR(24) NOT NULL DEFAULT 'legacy_record',
    ADD COLUMN IF NOT EXISTS verification_status VARCHAR(16) NOT NULL DEFAULT 'unverified',
    ADD COLUMN IF NOT EXISTS recorded_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS verified_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS verified_at TIMESTAMP NULL,
    ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP NOT NULL DEFAULT NOW();

ALTER TABLE patient_medical_history
    DROP CONSTRAINT IF EXISTS patient_medical_history_history_type_check,
    DROP CONSTRAINT IF EXISTS patient_medical_history_source_check,
    DROP CONSTRAINT IF EXISTS patient_medical_history_verification_status_check;

ALTER TABLE patient_medical_history
    ADD CONSTRAINT patient_medical_history_history_type_check
        CHECK (history_type IN ('condition', 'chronic_condition', 'surgical_history', 'family_history', 'medical_note')),
    ADD CONSTRAINT patient_medical_history_source_check
        CHECK (source IN ('patient_reported', 'clinician_recorded', 'legacy_record')),
    ADD CONSTRAINT patient_medical_history_verification_status_check
        CHECK (verification_status IN ('unverified', 'verified'));

ALTER TABLE patient_allergies
    ADD COLUMN IF NOT EXISTS source VARCHAR(24) NOT NULL DEFAULT 'legacy_record',
    ADD COLUMN IF NOT EXISTS verification_status VARCHAR(16) NOT NULL DEFAULT 'unverified',
    ADD COLUMN IF NOT EXISTS recorded_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS verified_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP NOT NULL DEFAULT NOW();

ALTER TABLE patient_allergies
    DROP CONSTRAINT IF EXISTS patient_allergies_source_check,
    DROP CONSTRAINT IF EXISTS patient_allergies_verification_status_check;

ALTER TABLE patient_allergies
    ADD CONSTRAINT patient_allergies_source_check
        CHECK (source IN ('patient_reported', 'clinician_recorded', 'legacy_record')),
    ADD CONSTRAINT patient_allergies_verification_status_check
        CHECK (verification_status IN ('unverified', 'verified'));

UPDATE patient_allergies
SET verification_status = 'verified'
WHERE verified_at IS NOT NULL AND verification_status = 'unverified';

DO $$
BEGIN
    IF EXISTS (
        SELECT 1
        FROM patient_allergies
        GROUP BY patient_id, lower(btrim(allergen))
        HAVING COUNT(*) > 1
    ) THEN
        RAISE EXCEPTION 'Duplicate patient allergy entries must be reviewed before applying migration v22.';
    END IF;
END;
$$;

CREATE UNIQUE INDEX IF NOT EXISTS uq_patient_allergies_patient_allergen
    ON patient_allergies(patient_id, lower(btrim(allergen)));

CREATE UNIQUE INDEX IF NOT EXISTS uq_patient_history_patient_entry
    ON patient_medical_history(patient_id, history_type, lower(btrim(condition_name)))
    WHERE source = 'patient_reported' AND verification_status = 'unverified';

CREATE INDEX IF NOT EXISTS idx_patient_medical_history_patient_created
    ON patient_medical_history(patient_id, created_at DESC, id DESC);

COMMIT;
