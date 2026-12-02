BEGIN;

CREATE TABLE IF NOT EXISTS appointment_idempotency_keys (
    id BIGSERIAL PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    operation VARCHAR(50) NOT NULL,
    idempotency_key VARCHAR(128) NOT NULL,
    request_hash CHAR(64) NOT NULL,
    appointment_id BIGINT REFERENCES appointments(id) ON DELETE RESTRICT,
    expires_at TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_appointment_idempotency_user_operation_key
        UNIQUE (user_id, operation, idempotency_key),
    CONSTRAINT chk_appointment_idempotency_request_hash
        CHECK (request_hash ~ '^[a-f0-9]{64}$')
);

CREATE INDEX IF NOT EXISTS idx_appointment_idempotency_expires
    ON appointment_idempotency_keys(expires_at);

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'chk_appointments_duration_positive'
          AND conrelid = 'appointments'::regclass
    ) THEN
        ALTER TABLE appointments
            ADD CONSTRAINT chk_appointments_duration_positive
            CHECK (duration_minutes BETWEEN 1 AND 240) NOT VALID;
    END IF;
END
$$;

ALTER TABLE appointments
    VALIDATE CONSTRAINT chk_appointments_duration_positive;

DO $$
BEGIN
    IF EXISTS (
        SELECT 1
        FROM appointments a
        JOIN appointments b
          ON a.id < b.id
         AND a.status NOT IN ('cancelled', 'no_show')
         AND b.status NOT IN ('cancelled', 'no_show')
         AND a.scheduled_at < b.scheduled_at + (b.duration_minutes * INTERVAL '1 minute')
         AND a.scheduled_at + (a.duration_minutes * INTERVAL '1 minute') > b.scheduled_at
         AND (a.doctor_id = b.doctor_id OR a.patient_id = b.patient_id)
    ) THEN
        RAISE EXCEPTION 'Existing active appointments overlap; resolve them before applying migration v17.';
    END IF;
END
$$;

CREATE OR REPLACE FUNCTION prevent_appointment_overlap()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
DECLARE
    clinic_capacity INTEGER;
    appointments_today INTEGER;
BEGIN
    IF NEW.status IN ('cancelled', 'no_show') THEN
        RETURN NEW;
    END IF;

    PERFORM pg_advisory_xact_lock(4, to_char(NEW.scheduled_at, 'YYYYMMDD')::integer);
    PERFORM pg_advisory_xact_lock(1, NEW.doctor_id::integer);
    PERFORM pg_advisory_xact_lock(2, NEW.patient_id::integer);

    SELECT max_patients_per_day
    INTO clinic_capacity
    FROM clinic_settings
    ORDER BY id
    LIMIT 1;

    IF clinic_capacity IS NOT NULL THEN
        SELECT COUNT(*)
        INTO appointments_today
        FROM appointments existing
        WHERE existing.id IS DISTINCT FROM NEW.id
          AND existing.status NOT IN ('cancelled', 'no_show')
          AND existing.scheduled_at >= date_trunc('day', NEW.scheduled_at)
          AND existing.scheduled_at < date_trunc('day', NEW.scheduled_at) + INTERVAL '1 day';

        IF appointments_today >= clinic_capacity THEN
            RAISE EXCEPTION 'Clinic daily appointment capacity reached.'
                USING ERRCODE = '23514';
        END IF;
    END IF;

    IF EXISTS (
        SELECT 1
        FROM appointments existing
        WHERE existing.id IS DISTINCT FROM NEW.id
          AND existing.status NOT IN ('cancelled', 'no_show')
          AND existing.doctor_id = NEW.doctor_id
          AND existing.scheduled_at < NEW.scheduled_at + (NEW.duration_minutes * INTERVAL '1 minute')
          AND existing.scheduled_at + (existing.duration_minutes * INTERVAL '1 minute') > NEW.scheduled_at
    ) THEN
        RAISE EXCEPTION 'Appointment overlaps an active appointment for this doctor.'
            USING ERRCODE = '23P01';
    END IF;

    IF EXISTS (
        SELECT 1
        FROM appointments existing
        WHERE existing.id IS DISTINCT FROM NEW.id
          AND existing.status NOT IN ('cancelled', 'no_show')
          AND existing.patient_id = NEW.patient_id
          AND existing.scheduled_at < NEW.scheduled_at + (NEW.duration_minutes * INTERVAL '1 minute')
          AND existing.scheduled_at + (existing.duration_minutes * INTERVAL '1 minute') > NEW.scheduled_at
    ) THEN
        RAISE EXCEPTION 'Patient already has an overlapping active appointment.'
            USING ERRCODE = '23P01';
    END IF;

    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_appointments_prevent_overlap_insert ON appointments;
CREATE TRIGGER trg_appointments_prevent_overlap_insert
    BEFORE INSERT ON appointments
    FOR EACH ROW
    EXECUTE FUNCTION prevent_appointment_overlap();

DROP TRIGGER IF EXISTS trg_appointments_prevent_overlap_update ON appointments;
CREATE TRIGGER trg_appointments_prevent_overlap_update
    BEFORE UPDATE OF patient_id, doctor_id, scheduled_at, duration_minutes, status ON appointments
    FOR EACH ROW
    EXECUTE FUNCTION prevent_appointment_overlap();

CREATE OR REPLACE FUNCTION prevent_audit_log_mutation()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    RAISE EXCEPTION 'Audit log records are append-only.'
        USING ERRCODE = '42501';
END;
$$;

DROP TRIGGER IF EXISTS trg_audit_logs_append_only ON audit_logs;
CREATE TRIGGER trg_audit_logs_append_only
    BEFORE UPDATE OR DELETE ON audit_logs
    FOR EACH ROW
    EXECUTE FUNCTION prevent_audit_log_mutation();

COMMIT;
