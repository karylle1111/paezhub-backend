CREATE TABLE IF NOT EXISTS paez_hub.staff_invitations (
    id CHAR(36) NOT NULL,
    email VARCHAR(254) NOT NULL,
    role ENUM('Admin', 'Superadmin') NOT NULL,
    code_hash BINARY(32) NOT NULL,

    created_by CHAR(36) NOT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NULL,
    accepted_at DATETIME NULL,
    accepted_user_id CHAR(36) NULL,

    PRIMARY KEY (id),
    UNIQUE KEY unique_staff_invitation_email (email),
    UNIQUE KEY unique_staff_invitation_code (code_hash),
    INDEX idx_staff_invitation_expiry (expires_at),

    CONSTRAINT fk_staff_invitation_creator
        FOREIGN KEY (created_by)
        REFERENCES paez_hub.users(id),

    CONSTRAINT fk_staff_invitation_recipient
        FOREIGN KEY (accepted_user_id)
        REFERENCES paez_hub.users(id),

    CONSTRAINT chk_staff_invitation_window
        CHECK (expires_at > created_at),

    CONSTRAINT chk_staff_invitation_acceptance
        CHECK (
            (accepted_at IS NULL AND accepted_user_id IS NULL)
            OR
            (accepted_at IS NOT NULL AND accepted_user_id IS NOT NULL)
        )
);