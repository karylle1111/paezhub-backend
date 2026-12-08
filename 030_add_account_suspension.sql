ALTER TABLE paez_hub.users
    ADD COLUMN suspended_at DATETIME NULL,
    ADD COLUMN suspended_by CHAR(36) NULL,
    ADD CONSTRAINT fk_user_suspended_by
        FOREIGN KEY (suspended_by)
        REFERENCES paez_hub.users(id);

CREATE TABLE paez_hub.account_status_audit (
    id CHAR(36) NOT NULL PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    changed_by CHAR(36) NOT NULL,
    action ENUM('Suspended', 'Resumed') NOT NULL,
    changed_at DATETIME NOT NULL,

    INDEX idx_account_status_history (user_id, changed_at),

    CONSTRAINT fk_account_status_user
        FOREIGN KEY (user_id)
        REFERENCES paez_hub.users(id),

    CONSTRAINT fk_account_status_actor
        FOREIGN KEY (changed_by)
        REFERENCES paez_hub.users(id)
);