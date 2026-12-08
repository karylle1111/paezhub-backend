CREATE TABLE paez_hub.service_heartbeats (
    service_name VARCHAR(80) NOT NULL,
    instance_id CHAR(32) NOT NULL,
    run_mode VARCHAR(16) NOT NULL,
    worker_state VARCHAR(16) NOT NULL,

    last_seen_at DATETIME NOT NULL,
    last_success_at DATETIME NULL,
    last_error_at DATETIME NULL,

    checked_count INT UNSIGNED NOT NULL DEFAULT 0,
    submitted_count INT UNSIGNED NOT NULL DEFAULT 0,
    failed_count INT UNSIGNED NOT NULL DEFAULT 0,

    PRIMARY KEY (service_name, instance_id),

    INDEX idx_service_heartbeat (
        service_name,
        run_mode,
        last_seen_at
    )
);

SHOW TABLES FROM paez_hub LIKE 'service_heartbeats';