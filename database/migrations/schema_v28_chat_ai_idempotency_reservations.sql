BEGIN;

-- 0. Mở rộng kiểu dữ liệu quota để lưu token dài hạn
ALTER TABLE ai_usage_quota
    ALTER COLUMN tokens_used TYPE BIGINT,
    ALTER COLUMN token_limit TYPE BIGINT;

ALTER TABLE chat_messages
    ALTER COLUMN tokens_used TYPE BIGINT;

-- Bảo đảm message được tham chiếu cùng conversation
ALTER TABLE chat_messages
    ADD CONSTRAINT uq_chat_messages_id_conversation
    UNIQUE (id, conversation_id);

-- Trạng thái quota
ALTER TABLE ai_usage_quota
    ADD COLUMN quota_status VARCHAR(20) NOT NULL DEFAULT 'normal';

ALTER TABLE ai_usage_quota
    ADD CONSTRAINT ck_ai_usage_quota_status
    CHECK (quota_status IN ('normal', 'overrun'));

-- 1. Idempotency cho từng lượt gửi chat
CREATE TABLE chat_request_idempotency (
    id BIGSERIAL PRIMARY KEY,

    user_id BIGINT NOT NULL,
    conversation_id BIGINT NOT NULL,

    idempotency_key VARCHAR(128) NOT NULL,
    request_hash CHAR(64) NOT NULL,

    status VARCHAR(20) NOT NULL DEFAULT 'processing',

    user_message_id BIGINT NULL,
    response_message_id BIGINT NULL,

    error_code VARCHAR(64) NULL,
    provider_started_at TIMESTAMP NULL,

    created_at TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMP NOT NULL DEFAULT NOW(),

    CONSTRAINT uq_chat_request_idempotency
        UNIQUE (user_id, conversation_id, idempotency_key),

    CONSTRAINT uq_chat_request_id_user
        UNIQUE (id, user_id),

    CONSTRAINT fk_chat_request_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_chat_request_user_message
        FOREIGN KEY (user_message_id, conversation_id)
        REFERENCES chat_messages(id, conversation_id)
        ON DELETE SET NULL (user_message_id),

    CONSTRAINT fk_chat_request_response_message
        FOREIGN KEY (response_message_id, conversation_id)
        REFERENCES chat_messages(id, conversation_id)
        ON DELETE SET NULL (response_message_id),

    CONSTRAINT ck_chat_request_key
        CHECK (length(trim(idempotency_key)) > 0),

    CONSTRAINT ck_chat_request_hash
        CHECK (request_hash ~ '^[0-9a-f]{64}$'),

    CONSTRAINT ck_chat_request_status
        CHECK (status IN ('processing', 'completed', 'failed', 'unknown')),

    CONSTRAINT ck_chat_request_failed_error
        CHECK (status <> 'failed' OR error_code IS NOT NULL),

    CONSTRAINT ck_chat_request_unknown_provider_started
        CHECK (status <> 'unknown' OR provider_started_at IS NOT NULL)
);

CREATE INDEX idx_chat_request_status_updated
    ON chat_request_idempotency(status, updated_at);

CREATE INDEX idx_chat_request_conversation
    ON chat_request_idempotency(user_id, conversation_id);


-- 2. Reservation token
CREATE TABLE ai_usage_reservations (
    id BIGSERIAL PRIMARY KEY,

    request_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    year_month VARCHAR(7) NOT NULL,

    reserved_tokens BIGINT NOT NULL,
    actual_tokens BIGINT NULL,

    status VARCHAR(20) NOT NULL DEFAULT 'reserved',

    created_at TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMP NOT NULL DEFAULT NOW(),

    CONSTRAINT uq_ai_usage_reservation_request
        UNIQUE (request_id),

    CONSTRAINT fk_ai_reservation_request_user
        FOREIGN KEY (request_id, user_id)
        REFERENCES chat_request_idempotency(id, user_id)
        ON DELETE CASCADE,

    CONSTRAINT ck_ai_reservation_month
        CHECK (year_month ~ '^[0-9]{4}-(0[1-9]|1[0-2])$'),

    CONSTRAINT ck_ai_reservation_reserved_tokens
        CHECK (reserved_tokens > 0),

    CONSTRAINT ck_ai_reservation_actual_tokens
        CHECK (actual_tokens IS NULL OR actual_tokens >= 0),

    CONSTRAINT ck_ai_reservation_status
        CHECK (status IN ('reserved', 'settled', 'released', 'unknown')),

    CONSTRAINT ck_ai_reservation_settled_usage
        CHECK (status <> 'settled' OR actual_tokens IS NOT NULL),

    CONSTRAINT ck_ai_reservation_unsettled_usage
        CHECK (status = 'settled' OR actual_tokens IS NULL)
);

CREATE INDEX idx_ai_reservation_active_quota
    ON ai_usage_reservations(user_id, year_month)
    WHERE status IN ('reserved', 'unknown');

COMMIT;
