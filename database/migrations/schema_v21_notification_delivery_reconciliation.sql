BEGIN;

ALTER TABLE queued_jobs
    DROP CONSTRAINT IF EXISTS queued_jobs_status_check;
ALTER TABLE queued_jobs
    DROP CONSTRAINT IF EXISTS chk_queued_jobs_status;
ALTER TABLE queued_jobs
    ADD CONSTRAINT chk_queued_jobs_status
    CHECK (status IN (
        'queued',
        'retry_wait',
        'running',
        'delivery_unknown',
        'reconciled_sent',
        'completed',
        'failed',
        'superseded'
    ));

ALTER TABLE queued_jobs
    ADD COLUMN IF NOT EXISTS active_attempt_id BIGINT;

CREATE TABLE IF NOT EXISTS queued_job_attempts (
    id BIGSERIAL PRIMARY KEY,
    job_id INTEGER NOT NULL REFERENCES queued_jobs(id) ON DELETE RESTRICT,
    event_id VARCHAR(255) NOT NULL,
    dedupe_key VARCHAR(255),
    attempt_number INTEGER NOT NULL,
    record_type VARCHAR(24) NOT NULL CHECK (record_type IN ('delivery', 'reconciliation')),
    outcome VARCHAR(32) NOT NULL CHECK (outcome IN (
        'started',
        'sending',
        'rejected',
        'accepted',
        'unknown',
        'completed',
        'failed',
        'superseded',
        'reconciled_sent',
        'retry_authorized'
    )),
    worker_id VARCHAR(255) NOT NULL,
    smtp_response JSONB,
    provider_message_id VARCHAR(255),
    message_id VARCHAR(255),
    started_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    response_at TIMESTAMPTZ,
    finished_at TIMESTAMPTZ,
    result_reason TEXT,
    review_reason TEXT,
    reviewed_by VARCHAR(255),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

ALTER TABLE queued_job_attempts
    DROP CONSTRAINT IF EXISTS queued_job_attempts_outcome_check;
ALTER TABLE queued_job_attempts
    DROP CONSTRAINT IF EXISTS chk_queued_job_attempts_outcome;
ALTER TABLE queued_job_attempts
    ADD CONSTRAINT chk_queued_job_attempts_outcome
    CHECK (outcome IN (
        'started',
        'sending',
        'rejected',
        'accepted',
        'unknown',
        'completed',
        'failed',
        'superseded',
        'reconciled_sent',
        'retry_authorized'
    ));

ALTER TABLE queued_job_attempts
    ADD COLUMN IF NOT EXISTS message_id VARCHAR(255);

CREATE INDEX IF NOT EXISTS idx_queued_job_attempts_job_attempt
    ON queued_job_attempts(job_id, attempt_number, created_at);
CREATE INDEX IF NOT EXISTS idx_queued_job_attempts_event
    ON queued_job_attempts(event_id, created_at);

CREATE INDEX IF NOT EXISTS idx_queued_jobs_delivery_unknown
    ON queued_jobs(queue, updated_at)
    WHERE status = 'delivery_unknown';

UPDATE queued_jobs
SET status = 'retry_wait',
    available_at = NOW(),
    updated_at = NOW()
WHERE status = 'queued'
  AND attempts > 0;

COMMIT;
