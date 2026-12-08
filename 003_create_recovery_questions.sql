CREATE TABLE IF NOT EXISTS paez_hub.user_recovery_questions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id CHAR(36) NOT NULL,
    question VARCHAR(255) NOT NULL,
    answer_hash VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY unique_user_question (user_id, question),

    CONSTRAINT fk_recovery_user
        FOREIGN KEY (user_id) REFERENCES paez_hub.users(id)
        ON DELETE CASCADE
);