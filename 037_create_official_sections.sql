CREATE TABLE paez_hub.official_sections (
    id CHAR(36) NOT NULL PRIMARY KEY,
    name VARCHAR(40) NOT NULL,
    grade VARCHAR(20) NOT NULL,
    strand_id CHAR(36) NOT NULL,
    adviser_id CHAR(36) NOT NULL,
    created_by CHAR(36) NOT NULL,

    assignment_version INT UNSIGNED NOT NULL DEFAULT 1,
    deleted_at DATETIME NULL,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY unique_official_section (
        grade,
        strand_id,
        name
    ),

    INDEX idx_official_section_adviser (
        adviser_id,
        deleted_at
    ),

    CONSTRAINT fk_official_section_strand
        FOREIGN KEY (strand_id)
        REFERENCES paez_hub.strands(id),

    CONSTRAINT fk_official_section_adviser
        FOREIGN KEY (adviser_id)
        REFERENCES paez_hub.users(id),

    CONSTRAINT fk_official_section_creator
        FOREIGN KEY (created_by)
        REFERENCES paez_hub.users(id)
);

CREATE TABLE paez_hub.student_section_memberships (
    student_id CHAR(36) NOT NULL PRIMARY KEY,
    section_id CHAR(36) NOT NULL,

    verification_status ENUM('Pending', 'Verified')
        NOT NULL DEFAULT 'Pending',

    membership_version INT UNSIGNED NOT NULL DEFAULT 1,
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    verified_by CHAR(36) NULL,
    verified_at DATETIME NULL,

    INDEX idx_section_membership_review (
        section_id,
        verification_status,
        requested_at
    ),

    CONSTRAINT fk_section_membership_student
        FOREIGN KEY (student_id)
        REFERENCES paez_hub.users(id),

    CONSTRAINT fk_section_membership_section
        FOREIGN KEY (section_id)
        REFERENCES paez_hub.official_sections(id),

    CONSTRAINT fk_section_membership_verifier
        FOREIGN KEY (verified_by)
        REFERENCES paez_hub.users(id)
);