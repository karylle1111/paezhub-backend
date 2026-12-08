CREATE TABLE paez_hub.activity_logs (
    id CHAR(36) NOT NULL PRIMARY KEY,
    actor_id CHAR(36) NOT NULL,
    actor_role ENUM('Student', 'Admin', 'Superadmin') NOT NULL,
    action VARCHAR(80) NOT NULL,
    detail VARCHAR(500) NOT NULL DEFAULT '',
    environment VARCHAR(30) NOT NULL DEFAULT 'Local Hub',
    occurred_at DATETIME NOT NULL,

    INDEX idx_activity_time (occurred_at, id),
    INDEX idx_activity_actor (actor_id, occurred_at, id),
    INDEX idx_activity_role (actor_role, occurred_at, id),

    CONSTRAINT fk_activity_actor
        FOREIGN KEY (actor_id)
        REFERENCES paez_hub.users(id)
);