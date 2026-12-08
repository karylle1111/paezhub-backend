CREATE TABLE IF NOT EXISTS paez_hub.assessment_lock_events (
    id CHAR(36) NOT NULL,
    attempt_id CHAR(36) NOT NULL,
    lock_version INT UNSIGNED NOT NULL,
    locked_at DATETIME NOT NULL,

    PRIMARY KEY (id),
    UNIQUE KEY unique_attempt_lock_version (attempt_id, lock_version),
    INDEX idx_lock_event_time (locked_at),

    CONSTRAINT fk_lock_event_visibility
        FOREIGN KEY (id)
        REFERENCES paez_hub.assessment_visibility_events(id),

    CONSTRAINT fk_lock_event_attempt
        FOREIGN KEY (attempt_id)
        REFERENCES paez_hub.assessment_attempts(id)
);