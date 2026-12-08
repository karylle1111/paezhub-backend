CREATE TABLE IF NOT EXISTS paez_hub.assessment_exemption_tokens (
    id CHAR(36) NOT NULL,
    request_id CHAR(36) NOT NULL,
    token_hash VARCHAR(255) NOT NULL,

    starts_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    created_by CHAR(36) NOT NULL,

    used_at DATETIME NULL,
    revoked_at DATETIME NULL,

    PRIMARY KEY (id),
    UNIQUE KEY unique_exemption_request_token (request_id),

    CONSTRAINT fk_exemption_token_request
        FOREIGN KEY (request_id)
        REFERENCES paez_hub.assessment_exemption_requests(id),

    CONSTRAINT fk_exemption_token_creator
        FOREIGN KEY (created_by)
        REFERENCES paez_hub.users(id),

    CONSTRAINT chk_exemption_token_window
        CHECK (expires_at > starts_at)
);

ALTER TABLE paez_hub.assessment_attempts
    ADD COLUMN exemption_token_id CHAR(36) NULL,
    ADD UNIQUE KEY unique_attempt_exemption_token (exemption_token_id),
    ADD CONSTRAINT fk_attempt_exemption_token
        FOREIGN KEY (exemption_token_id)
        REFERENCES paez_hub.assessment_exemption_tokens(id);