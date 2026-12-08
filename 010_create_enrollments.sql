CREATE TABLE IF NOT EXISTS paez_hub.class_enrollments (
    id CHAR(36) NOT NULL,
    class_id CHAR(36) NOT NULL,
    student_id CHAR(36) NOT NULL,
    enrolled_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY unique_class_student (class_id, student_id),
    INDEX idx_enrollment_student (student_id),

    CONSTRAINT fk_enrollment_class
        FOREIGN KEY (class_id) REFERENCES paez_hub.classes(id),

    CONSTRAINT fk_enrollment_student
        FOREIGN KEY (student_id) REFERENCES paez_hub.users(id)
);