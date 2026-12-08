CREATE TABLE IF NOT EXISTS paez_hub.assessment_attempts (
    id CHAR(36) NOT NULL,
    assessment_id CHAR(36) NOT NULL,
    class_id CHAR(36) NOT NULL,
    student_id CHAR(36) NOT NULL,

    status VARCHAR(20) NOT NULL DEFAULT 'InProgress',
    started_at DATETIME NOT NULL,
    deadline_at DATETIME NOT NULL,
    submitted_at DATETIME NULL,

    score DECIMAL(10, 2) NULL,
    total_points DECIMAL(10, 2) NULL,

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY unique_student_assessment (assessment_id, student_id),
    INDEX idx_attempt_student (student_id),
    INDEX idx_attempt_class (class_id),

    CONSTRAINT fk_attempt_assessment
        FOREIGN KEY (assessment_id) REFERENCES paez_hub.assessments(id),

    CONSTRAINT fk_attempt_class
        FOREIGN KEY (class_id) REFERENCES paez_hub.classes(id),

    CONSTRAINT fk_attempt_student
        FOREIGN KEY (student_id) REFERENCES paez_hub.users(id)
);

CREATE TABLE IF NOT EXISTS paez_hub.attempt_answers (
    attempt_id CHAR(36) NOT NULL,
    question_id CHAR(36) NOT NULL,
    response JSON NOT NULL,

    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (attempt_id, question_id),

    CONSTRAINT fk_answer_attempt
        FOREIGN KEY (attempt_id) REFERENCES paez_hub.assessment_attempts(id),

    CONSTRAINT fk_answer_question
        FOREIGN KEY (question_id) REFERENCES paez_hub.assessment_questions(id)
);