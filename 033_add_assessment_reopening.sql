ALTER TABLE paez_hub.assessment_attempts
    ADD COLUMN reopen_score_preserved_at DATETIME NULL;

CREATE TABLE paez_hub.assessment_reopen_audit (
    id CHAR(36) NOT NULL PRIMARY KEY,
    assessment_id CHAR(36) NOT NULL,
    reopened_by CHAR(36) NOT NULL,
    previous_end_at DATETIME NOT NULL,
    previous_closed_at DATETIME NULL,
    new_end_at DATETIME NOT NULL,
    reopened_at DATETIME NOT NULL,

    INDEX idx_assessment_reopen_history
        (assessment_id, reopened_at),

    CONSTRAINT fk_reopen_assessment
        FOREIGN KEY (assessment_id)
        REFERENCES paez_hub.assessments(id),

    CONSTRAINT fk_reopen_teacher
        FOREIGN KEY (reopened_by)
        REFERENCES paez_hub.users(id)
);