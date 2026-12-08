CREATE TABLE IF NOT EXISTS paez_hub.assessment_pins (
    id CHAR(36) NOT NULL,
    assessment_id CHAR(36) NOT NULL,
    class_id CHAR(36) NOT NULL,
    teacher_id CHAR(36) NOT NULL,

    pin_hash VARCHAR(255) NOT NULL,
    starts_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NULL,

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    INDEX idx_pin_assessment_class (assessment_id, class_id),
    INDEX idx_pin_teacher (teacher_id),

    CONSTRAINT fk_pin_assessment_class
        FOREIGN KEY (assessment_id, class_id)
        REFERENCES paez_hub.assessment_classes (assessment_id, class_id),

    CONSTRAINT fk_pin_teacher
        FOREIGN KEY (teacher_id)
        REFERENCES paez_hub.users (id)
);