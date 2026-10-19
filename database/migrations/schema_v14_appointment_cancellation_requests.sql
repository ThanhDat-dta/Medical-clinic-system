ALTER TABLE appointments
    ADD COLUMN IF NOT EXISTS cancellation_requested_at TIMESTAMP;

UPDATE appointments
SET cancellation_requested_at = COALESCE(cancelled_at, updated_at, created_at)
WHERE status = 'pending'
  AND cancelled_by = 'doctor'
  AND admin_note LIKE '[Chờ admin xác nhận hủy do bác sĩ yêu cầu]%';
