CREATE TABLE IF NOT EXISTS clinic_reviews (
    id BIGSERIAL PRIMARY KEY,
    appointment_id BIGINT NOT NULL UNIQUE REFERENCES appointments(id) ON DELETE CASCADE,
    patient_id BIGINT NOT NULL REFERENCES patients(id) ON DELETE CASCADE,
    doctor_id BIGINT NOT NULL REFERENCES doctors(id) ON DELETE CASCADE,
    rating SMALLINT NOT NULL CHECK (rating BETWEEN 1 AND 5),
    doctor_rating SMALLINT CHECK (doctor_rating BETWEEN 1 AND 5),
    staff_rating SMALLINT CHECK (staff_rating BETWEEN 1 AND 5),
    wait_rating SMALLINT CHECK (wait_rating BETWEEN 1 AND 5),
    facility_rating SMALLINT CHECK (facility_rating BETWEEN 1 AND 5),
    tags JSONB NOT NULL DEFAULT '[]'::jsonb,
    comment VARCHAR(500) NOT NULL,
    is_anonymous BOOLEAN NOT NULL DEFAULT TRUE,
    status VARCHAR(20) NOT NULL DEFAULT 'pending'
        CHECK (status IN ('pending', 'approved', 'rejected')),
    moderator_note TEXT,
    moderated_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    moderated_at TIMESTAMP,
    created_at TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMP NOT NULL DEFAULT NOW()
);

ALTER TABLE clinic_reviews ALTER COLUMN is_anonymous SET DEFAULT TRUE;

CREATE INDEX IF NOT EXISTS idx_clinic_reviews_status_created
    ON clinic_reviews(status, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_clinic_reviews_patient
    ON clinic_reviews(patient_id, created_at DESC);
