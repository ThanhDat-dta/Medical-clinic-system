BEGIN;

ALTER TABLE appointments
    ADD COLUMN IF NOT EXISTS notification_version BIGINT NOT NULL DEFAULT 0;

ALTER TABLE queued_jobs
    ADD COLUMN IF NOT EXISTS locked_at TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS lease_until TIMESTAMPTZ,
    ADD COLUMN IF NOT EXISTS lock_token VARCHAR(64);

ALTER TABLE queued_jobs
    DROP CONSTRAINT IF EXISTS queued_jobs_status_check;
ALTER TABLE queued_jobs
    DROP CONSTRAINT IF EXISTS chk_queued_jobs_status;
ALTER TABLE queued_jobs
    ADD CONSTRAINT chk_queued_jobs_status
    CHECK (status IN ('queued', 'running', 'completed', 'failed', 'superseded'));

UPDATE queued_jobs
SET status = 'failed',
    failed_at = COALESCE(failed_at, NOW()),
    last_error = COALESCE(
        last_error,
        'Legacy running job has no lease metadata; manual review required and automatic retry was not attempted.'
    ),
    updated_at = NOW()
WHERE status = 'running'
  AND lease_until IS NULL;

CREATE INDEX IF NOT EXISTS idx_queued_jobs_expired_lease
    ON queued_jobs(lease_until)
    WHERE status = 'running';
CREATE UNIQUE INDEX IF NOT EXISTS uq_queued_jobs_dedupe_key
    ON queued_jobs(dedupe_key)
    WHERE dedupe_key IS NOT NULL;

COMMIT;
