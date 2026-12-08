ALTER TABLE paez_hub.assessment_attempts
    ADD COLUMN visibility_hidden_count INT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN visibility_lock_version INT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN visibility_locked_at DATETIME NULL,
    ADD COLUMN visibility_unlocked_at DATETIME NULL,
    ADD COLUMN visibility_unlocked_by CHAR(36) NULL,
    ADD CONSTRAINT fk_attempt_visibility_unlocker
        FOREIGN KEY (visibility_unlocked_by)
        REFERENCES paez_hub.users(id);