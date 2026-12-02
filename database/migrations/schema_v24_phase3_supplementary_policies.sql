BEGIN;

CREATE TABLE IF NOT EXISTS admin_clinical_record_grants (
    id              BIGSERIAL PRIMARY KEY,
    admin_user_id   BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    patient_id      BIGINT NOT NULL REFERENCES patients(id) ON DELETE RESTRICT,
    granted_by      BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    reason          TEXT NOT NULL CHECK (NULLIF(BTRIM(reason), '') IS NOT NULL),
    granted_at      TIMESTAMP NOT NULL DEFAULT NOW(),
    expires_at      TIMESTAMP NULL,
    revoked_at      TIMESTAMP NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_admin_clinical_record_grant_active
    ON admin_clinical_record_grants(admin_user_id, patient_id)
    WHERE revoked_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_admin_clinical_record_grants_scope
    ON admin_clinical_record_grants(admin_user_id, patient_id, expires_at)
    WHERE revoked_at IS NULL;

CREATE TABLE IF NOT EXISTS appointment_late_arrival_confirmations (
    id                  BIGSERIAL PRIMARY KEY,
    appointment_id      BIGINT NOT NULL UNIQUE REFERENCES appointments(id) ON DELETE RESTRICT,
    doctor_id           BIGINT NOT NULL REFERENCES doctors(id) ON DELETE RESTRICT,
    confirmed_by        BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    reason              TEXT NOT NULL CHECK (NULLIF(BTRIM(reason), '') IS NOT NULL),
    confirmed_at        TIMESTAMP NOT NULL DEFAULT NOW()
);

ALTER TABLE clinic_operation_idempotency
    DROP CONSTRAINT IF EXISTS clinic_operation_idempotency_operation_check;
ALTER TABLE clinic_operation_idempotency
    ADD CONSTRAINT clinic_operation_idempotency_operation_check
    CHECK (operation IN (
        'create_patient', 'check_in', 'create_walk_in', 'requeue',
        'readmission', 'accept_encounter', 'confirm_no_show',
        'withdraw_queue', 'skip_queue', 'late_arrival_reschedule'
    ));

COMMIT;
