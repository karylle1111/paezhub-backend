CREATE TABLE IF NOT EXISTS paez_hub.assessment_pin_attempts (
    assessment_id CHAR(36) NOT NULL,
    class_id CHAR(36) NOT NULL,
    student_id CHAR(36) NOT NULL,

    failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (assessment_id, class_id, student_id),

    CONSTRAINT fk_pin_attempt_assessment_class
        FOREIGN KEY (assessment_id, class_id)
        REFERENCES paez_hub.assessment_classes (assessment_id, class_id),

    CONSTRAINT fk_pin_attempt_student
        FOREIGN KEY (student_id)
        REFERENCES paez_hub.users (id)
);