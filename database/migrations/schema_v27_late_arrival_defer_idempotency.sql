BEGIN;

ALTER TABLE clinic_operation_idempotency
    DROP CONSTRAINT IF EXISTS clinic_operation_idempotency_operation_check;
ALTER TABLE clinic_operation_idempotency
    ADD CONSTRAINT clinic_operation_idempotency_operation_check
    CHECK (operation IN (
        'create_patient', 'check_in', 'create_walk_in', 'requeue',
        'readmission', 'accept_encounter', 'confirm_no_show',
        'withdraw_queue', 'skip_queue', 'late_arrival_reschedule',
        'late_arrival_defer'
    ));

COMMIT;
