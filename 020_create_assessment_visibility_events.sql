CREATE TABLE IF NOT EXISTS paez_hub.assessment_visibility_events (
    id CHAR(36) NOT NULL,
    attempt_id CHAR(36) NOT NULL,

    event_type VARCHAR(10) NOT NULL,
    occurred_at DATETIME NOT NULL,
    received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    INDEX idx_visibility_attempt_received (attempt_id, received_at),

    CONSTRAINT fk_visibility_attempt
        FOREIGN KEY (attempt_id)
        REFERENCES paez_hub.assessment_attempts(id),

    CONSTRAINT chk_visibility_event_type
        CHECK (event_type IN ('hidden', 'visible'))
);