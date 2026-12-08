CREATE TABLE IF NOT EXISTS paez_hub.answer_recovery_requests (
    id CHAR(36) NOT NULL,
    attempt_id CHAR(36) NOT NULL,

    pending_answers JSON NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Pending',

    requested_at DATETIME NOT NULL,
    reviewed_at DATETIME NULL,
    reviewed_by CHAR(36) NULL,
    review_note VARCHAR(500) NOT NULL DEFAULT '',

    PRIMARY KEY (id),
    INDEX idx_recovery_attempt (attempt_id),
    INDEX idx_recovery_status (status),

    CONSTRAINT fk_answer_recovery_attempt
        FOREIGN KEY (attempt_id)
        REFERENCES paez_hub.assessment_attempts(id),

    CONSTRAINT fk_answer_recovery_reviewer
        FOREIGN KEY (reviewed_by)
        REFERENCES paez_hub.users(id)
);