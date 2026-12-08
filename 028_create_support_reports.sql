CREATE TABLE IF NOT EXISTS paez_hub.support_reports (
    id CHAR(36) NOT NULL,
    report_number BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    reporter_id CHAR(36) NOT NULL,
    reporter_role VARCHAR(30) NOT NULL,
    section VARCHAR(40) NULL,

    kind VARCHAR(30) NOT NULL,
    summary VARCHAR(99) NOT NULL,
    description VARCHAR(500) NOT NULL,
    rating TINYINT UNSIGNED NULL,
    device VARCHAR(1024) NOT NULL DEFAULT '',
    environment VARCHAR(40) NOT NULL DEFAULT 'Local hub',

    status VARCHAR(20) NOT NULL DEFAULT 'Open',
    notes VARCHAR(500) NOT NULL DEFAULT '',
    submitted_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    updated_by CHAR(36) NULL,

    PRIMARY KEY (id),
    UNIQUE KEY unique_support_report_number (report_number),
    INDEX idx_support_reporter (reporter_id),
    INDEX idx_support_status (status, submitted_at),

    CONSTRAINT fk_support_reporter
        FOREIGN KEY (reporter_id)
        REFERENCES paez_hub.users(id),

    CONSTRAINT fk_support_report_updater
        FOREIGN KEY (updated_by)
        REFERENCES paez_hub.users(id),

    CONSTRAINT chk_support_kind
        CHECK (kind IN ('Technical issue', 'Assessment error', 'Feedback')),

    CONSTRAINT chk_support_status
        CHECK (status IN ('Open', 'In Progress', 'Resolved')),

    CONSTRAINT chk_support_rating
        CHECK (rating IS NULL OR rating BETWEEN 1 AND 5)
);

CREATE TABLE IF NOT EXISTS paez_hub.support_report_updates (
    id CHAR(36) NOT NULL,
    report_id CHAR(36) NOT NULL,
    change_type VARCHAR(10) NOT NULL,
    previous_value VARCHAR(500) NOT NULL,
    new_value VARCHAR(500) NOT NULL,
    changed_by CHAR(36) NOT NULL,
    changed_at DATETIME NOT NULL,

    PRIMARY KEY (id),
    INDEX idx_support_update_report (report_id, changed_at),

    CONSTRAINT fk_support_update_report
        FOREIGN KEY (report_id)
        REFERENCES paez_hub.support_reports(id),

    CONSTRAINT fk_support_update_actor
        FOREIGN KEY (changed_by)
        REFERENCES paez_hub.users(id),

    CONSTRAINT chk_support_change_type
        CHECK (change_type IN ('status', 'notes'))
);