ALTER TABLE paez_hub.users
    ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 1;