CREATE TABLE IF NOT EXISTS paez_hub.notification_states (
    user_id CHAR(36) NOT NULL,
    notification_hash BINARY(32) NOT NULL,
    notification_id VARCHAR(1024) NOT NULL,

    read_at DATETIME NULL,
    dismissed_at DATETIME NULL,

    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (user_id, notification_hash),

    CONSTRAINT fk_notification_state_user
        FOREIGN KEY (user_id)
        REFERENCES paez_hub.users(id)
        ON DELETE CASCADE
);