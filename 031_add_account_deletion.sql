ALTER TABLE paez_hub.users
    ADD COLUMN deleted_at DATETIME NULL,
    ADD COLUMN deleted_by CHAR(36) NULL,
    ADD CONSTRAINT fk_user_deleted_by
        FOREIGN KEY (deleted_by)
        REFERENCES paez_hub.users(id);

ALTER TABLE paez_hub.account_status_audit
    MODIFY COLUMN action
        ENUM('Suspended', 'Resumed', 'Deleted', 'Restored')
        NOT NULL;