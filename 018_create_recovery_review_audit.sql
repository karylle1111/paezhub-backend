CREATE TABLE IF NOT EXISTS paez_hub.recovery_review_audit (
    id CHAR(36) NOT NULL,
    request_id CHAR(36) NOT NULL,
    reviewer_id CHAR(36) NOT NULL,

    decision VARCHAR(20) NOT NULL,
    original_attempt_status VARCHAR(20) NOT NULL,
    original_answers JSON NOT NULL,
    original_score DECIMAL(10, 2) NULL,
    original_total_points DECIMAL(10, 2) NULL,
    original_correct_count INT UNSIGNED NULL,

    reviewed_at DATETIME NOT NULL,

    PRIMARY KEY (id),
    UNIQUE KEY unique_recovery_review (request_id),

    CONSTRAINT fk_recovery_audit_request
        FOREIGN KEY (request_id)
        REFERENCES paez_hub.answer_recovery_requests(id),

    CONSTRAINT fk_recovery_audit_reviewer
        FOREIGN KEY (reviewer_id)
        REFERENCES paez_hub.users(id)
);