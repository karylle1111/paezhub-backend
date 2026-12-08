CREATE TABLE paez_hub.backup_jobs (
    id CHAR(36) NOT NULL PRIMARY KEY,
    requested_by CHAR(36) NOT NULL,

    status ENUM(
        'Queued',
        'Running',
        'Completed',
        'Failed'
    ) NOT NULL DEFAULT 'Queued',

    environment VARCHAR(30) NOT NULL DEFAULT 'Local Hub',

    archive_name VARCHAR(150) NULL,
    archive_bytes BIGINT UNSIGNED NULL,
    archive_sha256 CHAR(64) NULL,

    requested_at DATETIME NOT NULL,
    started_at DATETIME NULL,
    heartbeat_at DATETIME NULL,
    finished_at DATETIME NULL,

    error_code VARCHAR(80) NULL,

    INDEX idx_backup_queue (status, requested_at, id),
    INDEX idx_backup_requester (requested_by, requested_at),

    CONSTRAINT fk_backup_requester
        FOREIGN KEY (requested_by)
        REFERENCES paez_hub.users(id)
);

SHOW TABLES FROM paez_hub LIKE 'backup_jobs';