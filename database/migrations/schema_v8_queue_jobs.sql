-- =====================================================================
-- Migration bổ sung lần 8: Queue jobs cho xử lý background job
-- =====================================================================

CREATE TABLE IF NOT EXISTS queued_jobs (
    id            SERIAL PRIMARY KEY,
    queue         VARCHAR(50) NOT NULL DEFAULT 'default',
    job_type      VARCHAR(100) NOT NULL,
    payload       JSONB NOT NULL DEFAULT '{}',
    status        VARCHAR(20) NOT NULL DEFAULT 'queued'
                  CHECK (status IN ('queued', 'running', 'completed', 'failed')),
    attempts      INTEGER NOT NULL DEFAULT 0,
    max_attempts  INTEGER NOT NULL DEFAULT 3,
    priority      INTEGER NOT NULL DEFAULT 100,
    available_at  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    started_at    TIMESTAMPTZ,
    completed_at  TIMESTAMPTZ,
    failed_at     TIMESTAMPTZ,
    last_error    TEXT,
    created_at    TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at    TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_queued_jobs_queue_status_available
    ON queued_jobs(queue, status, available_at);

CREATE INDEX IF NOT EXISTS idx_queued_jobs_priority_created_at
    ON queued_jobs(priority DESC, created_at ASC);
