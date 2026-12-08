CREATE TABLE paez_hub.account_role_audit (
    id CHAR(36) NOT NULL PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    changed_by CHAR(36) NOT NULL,
    previous_role ENUM('Admin', 'Superadmin') NOT NULL,
    new_role ENUM('Student', 'Admin') NOT NULL,
    changed_at DATETIME NOT NULL,

    INDEX idx_account_role_history (user_id, changed_at),

    CONSTRAINT fk_account_role_user
        FOREIGN KEY (user_id)
        REFERENCES paez_hub.users(id),

    CONSTRAINT fk_account_role_actor
        FOREIGN KEY (changed_by)
        REFERENCES paez_hub.users(id)
);