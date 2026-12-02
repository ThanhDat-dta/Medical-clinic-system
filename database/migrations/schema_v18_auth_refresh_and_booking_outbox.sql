BEGIN;

CREATE TABLE IF NOT EXISTS auth_refresh_sessions (
    id BIGSERIAL PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash CHAR(64) NOT NULL UNIQUE,
    expires_at TIMESTAMPTZ NOT NULL,
    revoked_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_auth_refresh_token_hash CHECK (token_hash ~ '^[a-f0-9]{64}$')
);

CREATE INDEX IF NOT EXISTS idx_auth_refresh_sessions_user_expiry
    ON auth_refresh_sessions(user_id, expires_at);

ALTER TABLE queued_jobs ADD COLUMN IF NOT EXISTS dedupe_key VARCHAR(255);
CREATE UNIQUE INDEX IF NOT EXISTS uq_queued_jobs_dedupe_key
    ON queued_jobs(dedupe_key) WHERE dedupe_key IS NOT NULL;

ALTER TABLE notifications ADD COLUMN IF NOT EXISTS dedupe_key VARCHAR(255);
CREATE UNIQUE INDEX IF NOT EXISTS uq_notifications_dedupe_key
    ON notifications(dedupe_key) WHERE dedupe_key IS NOT NULL;

COMMIT;
