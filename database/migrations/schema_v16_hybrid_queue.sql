ALTER TABLE appointments
    ADD COLUMN IF NOT EXISTS booking_source VARCHAR(20) NOT NULL DEFAULT 'online'
        CHECK (booking_source IN ('online', 'walk_in')),
    ADD COLUMN IF NOT EXISTS started_at TIMESTAMP;

ALTER TABLE appointments DROP CONSTRAINT IF EXISTS appointments_status_check;
ALTER TABLE appointments
    ADD CONSTRAINT appointments_status_check
    CHECK (status IN ('pending', 'confirmed', 'checked_in', 'in_progress', 'completed', 'cancelled', 'no_show', 'late'));

CREATE INDEX IF NOT EXISTS idx_appointments_doctor_queue
    ON appointments(doctor_id, scheduled_at, status);

CREATE TABLE IF NOT EXISTS appointment_slot_holds (
    id               BIGSERIAL PRIMARY KEY,
    patient_id       BIGINT NOT NULL REFERENCES patients(id) ON DELETE CASCADE,
    doctor_id        BIGINT NOT NULL REFERENCES doctors(id) ON DELETE CASCADE,
    appointment_type VARCHAR(30) NOT NULL
                     CHECK (appointment_type IN ('quick_followup', 'regular', 'first_visit', 'deep_consultation', 'emergency', 'internal')),
    scheduled_at     TIMESTAMP NOT NULL,
    duration_minutes SMALLINT NOT NULL,
    expires_at       TIMESTAMP NOT NULL,
    created_at       TIMESTAMP NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_appointment_slot_holds_doctor_expiry
    ON appointment_slot_holds(doctor_id, expires_at);
