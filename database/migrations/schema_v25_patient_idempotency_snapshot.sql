BEGIN;

ALTER TABLE clinic_operation_idempotency
    ADD COLUMN IF NOT EXISTS result_snapshot JSONB NULL;

COMMIT;
