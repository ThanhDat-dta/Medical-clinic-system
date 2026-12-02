BEGIN;

CREATE TABLE IF NOT EXISTS doctor_schedule_exceptions (
    id BIGSERIAL PRIMARY KEY,
    doctor_id BIGINT NOT NULL REFERENCES doctors(id) ON DELETE CASCADE,
    starts_at TIMESTAMP NOT NULL,
    ends_at TIMESTAMP NOT NULL,
    exception_type VARCHAR(20) NOT NULL
        CHECK (exception_type IN ('leave', 'blocked')),
    status VARCHAR(20) NOT NULL DEFAULT 'pending'
        CHECK (status IN ('pending', 'approved', 'rejected')),
    reason VARCHAR(500) NOT NULL,
    created_by BIGINT NOT NULL REFERENCES users(id),
    reviewed_by BIGINT REFERENCES users(id),
    reviewed_at TIMESTAMP,
    created_at TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_doctor_schedule_exception_range CHECK (starts_at < ends_at)
);

CREATE INDEX IF NOT EXISTS idx_doctor_schedule_exceptions_doctor_range
    ON doctor_schedule_exceptions(doctor_id, starts_at, ends_at)
    WHERE status = 'approved';

CREATE INDEX IF NOT EXISTS idx_doctor_schedule_exceptions_pending
    ON doctor_schedule_exceptions(created_at DESC)
    WHERE status = 'pending';

COMMIT;
