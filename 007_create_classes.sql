CREATE TABLE IF NOT EXISTS paez_hub.classes (
    id CHAR(36) NOT NULL,
    teacher_id CHAR(36) NOT NULL,
    subject VARCHAR(99) NOT NULL,
    grade VARCHAR(20) NOT NULL,
    strand VARCHAR(50) NOT NULL,
    section VARCHAR(40) NOT NULL,
    description VARCHAR(500) NOT NULL DEFAULT '',
    class_code VARCHAR(32) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY unique_class_code (class_code),
    INDEX idx_class_teacher (teacher_id),

    CONSTRAINT fk_class_teacher
        FOREIGN KEY (teacher_id) REFERENCES paez_hub.users(id)
);

CREATE TABLE IF NOT EXISTS paez_hub.class_schedules (
    id CHAR(36) NOT NULL,
    class_id CHAR(36) NOT NULL,
    day_of_week VARCHAR(10) NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,

    PRIMARY KEY (id),
    INDEX idx_schedule_class (class_id),

    CONSTRAINT fk_schedule_class
        FOREIGN KEY (class_id) REFERENCES paez_hub.classes(id)
        ON DELETE CASCADE
);