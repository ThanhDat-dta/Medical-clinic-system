-- Persist appointment type for waitlist offers and speed up scheduler scans.
ALTER TABLE appointment_waitlist
    ADD COLUMN IF NOT EXISTS appointment_type VARCHAR(30) NOT NULL DEFAULT 'regular';

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'appointment_waitlist_type_check'
          AND conrelid = 'appointment_waitlist'::regclass
    ) THEN
        ALTER TABLE appointment_waitlist
            ADD CONSTRAINT appointment_waitlist_type_check
            CHECK (appointment_type IN (
                'quick_followup', 'regular', 'first_visit',
                'deep_consultation', 'emergency', 'internal'
            ));
    END IF;
END $$;

CREATE INDEX IF NOT EXISTS idx_appointment_waitlist_dispatch
    ON appointment_waitlist (status, desired_date, doctor_id, created_at);

CREATE INDEX IF NOT EXISTS idx_appointment_waitlist_patient_active
    ON appointment_waitlist (patient_id, status);
