CREATE TABLE IF NOT EXISTS paez_hub.assessments (
    id CHAR(36) NOT NULL,
    teacher_id CHAR(36) NOT NULL,
    title VARCHAR(255) NOT NULL DEFAULT '',
    assessment_type VARCHAR(100) NOT NULL DEFAULT '',
    instructions TEXT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Draft',

    start_at DATETIME NULL,
    end_at DATETIME NULL,
    is_asynchronous BOOLEAN NOT NULL DEFAULT TRUE,
    time_limit_minutes INT UNSIGNED NULL,

    shuffle_questions BOOLEAN NOT NULL DEFAULT FALSE,
    shuffle_choices BOOLEAN NOT NULL DEFAULT FALSE,
    scoring VARCHAR(20) NOT NULL DEFAULT 'uniform',
    uniform_points INT UNSIGNED NOT NULL DEFAULT 1,

    score_release VARCHAR(20) NOT NULL DEFAULT 'immediate',
    release_at DATETIME NULL,
    released_at DATETIME NULL,

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    INDEX idx_assessment_teacher (teacher_id),

    CONSTRAINT fk_assessment_teacher
        FOREIGN KEY (teacher_id) REFERENCES paez_hub.users(id)
);

CREATE TABLE IF NOT EXISTS paez_hub.assessment_classes (
    assessment_id CHAR(36) NOT NULL,
    class_id CHAR(36) NOT NULL,

    PRIMARY KEY (assessment_id, class_id),
    INDEX idx_assessment_class (class_id),

    CONSTRAINT fk_assessment_classes_assessment
        FOREIGN KEY (assessment_id) REFERENCES paez_hub.assessments(id),

    CONSTRAINT fk_assessment_classes_class
        FOREIGN KEY (class_id) REFERENCES paez_hub.classes(id)
);

CREATE TABLE IF NOT EXISTS paez_hub.assessment_questions (
    id CHAR(36) NOT NULL,
    assessment_id CHAR(36) NOT NULL,
    position INT UNSIGNED NOT NULL,
    question_type VARCHAR(20) NOT NULL,
    question_text TEXT NOT NULL,
    choices JSON NOT NULL,
    correct_answer JSON NOT NULL,
    points INT UNSIGNED NOT NULL DEFAULT 1,

    PRIMARY KEY (id),
    UNIQUE KEY unique_assessment_position (assessment_id, position),

    CONSTRAINT fk_question_assessment
        FOREIGN KEY (assessment_id) REFERENCES paez_hub.assessments(id)
);