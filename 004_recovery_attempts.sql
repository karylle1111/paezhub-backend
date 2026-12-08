CREATE TABLE IF NOT EXISTS paez_hub.recovery_attempts (
    user_id CHAR(36) NOT NULL,
    failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (user_id),

    CONSTRAINT fk_recovery_attempts_user
        FOREIGN KEY (user_id) REFERENCES paez_hub.users(id)
        ON DELETE CASCADE
);