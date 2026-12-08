CREATE TABLE IF NOT EXISTS paez_hub.assessment_exemption_requests (
    id CHAR(36) NOT NULL,
    assessment_id CHAR(36) NOT NULL,
    class_id CHAR(36) NOT NULL,
    student_id CHAR(36) NOT NULL,

    reason VARCHAR(500) NOT NULL,

    supporting_file_path VARCHAR(255) NULL,
    supporting_file_name VARCHAR(255) NULL,
    supporting_file_mime VARCHAR(100) NULL,
    supporting_file_size INT UNSIGNED NULL,

    status VARCHAR(20) NOT NULL DEFAULT 'Pending',
    requested_at DATETIME NOT NULL,
    reviewed_at DATETIME NULL,
    reviewed_by CHAR(36) NULL,
    review_note VARCHAR(500) NOT NULL DEFAULT '',

    PRIMARY KEY (id),
    UNIQUE KEY unique_student_exemption (assessment_id, student_id),
    INDEX idx_exemption_class_status (class_id, status),

    CONSTRAINT fk_exemption_assessment_class
        FOREIGN KEY (assessment_id, class_id)
        REFERENCES paez_hub.assessment_classes(assessment_id, class_id),

    CONSTRAINT fk_exemption_student
        FOREIGN KEY (student_id)
        REFERENCES paez_hub.users(id),

    CONSTRAINT fk_exemption_reviewer
        FOREIGN KEY (reviewed_by)
        REFERENCES paez_hub.users(id),

    CONSTRAINT chk_exemption_status
        CHECK (status IN ('Pending', 'Approved', 'Rejected'))
);