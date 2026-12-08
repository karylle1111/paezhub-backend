CREATE TABLE IF NOT EXISTS paez_hub.student_academic_details (
    user_id CHAR(36) NOT NULL,
    grade VARCHAR(20) NOT NULL,
    strand VARCHAR(50) NOT NULL,
    section VARCHAR(40) NOT NULL,

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (user_id),

    CONSTRAINT fk_student_academic_user
        FOREIGN KEY (user_id)
        REFERENCES paez_hub.users(id)
        ON DELETE CASCADE
);