BEGIN;

CREATE TABLE doctor_qualification_reviews (
    id BIGSERIAL PRIMARY KEY,

    qualification_id BIGINT NOT NULL,
    reviewer_id BIGINT NOT NULL,

    decision VARCHAR(20) NOT NULL,
    reason TEXT,

    reviewed_at TIMESTAMP NOT NULL DEFAULT NOW(),

    CONSTRAINT fk_qualification_reviews_qualification
        FOREIGN KEY (qualification_id)
        REFERENCES doctor_qualifications(id)
        ON DELETE RESTRICT,

    CONSTRAINT fk_qualification_reviews_reviewer
        FOREIGN KEY (reviewer_id)
        REFERENCES users(id)
        ON DELETE RESTRICT,

    CONSTRAINT ck_qualification_reviews_decision
        CHECK (decision IN ('verified', 'rejected')),

    CONSTRAINT ck_qualification_reviews_reason
        CHECK (
            (
                decision = 'rejected'
                AND NULLIF(BTRIM(reason), '') IS NOT NULL
            )
            OR
            (
                decision = 'verified'
                AND reason IS NULL
            )
        )
);

CREATE INDEX idx_qualification_reviews_qualification
    ON doctor_qualification_reviews(
        qualification_id,
        reviewed_at,
        id
    );

CREATE INDEX idx_qualification_reviews_reviewer
    ON doctor_qualification_reviews(reviewer_id);

COMMIT;