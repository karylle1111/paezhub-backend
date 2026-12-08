CREATE TABLE IF NOT EXISTS paez_hub.strands (
    id CHAR(36) NOT NULL,
    name VARCHAR(50) NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY unique_strand_name (name)
);

INSERT INTO paez_hub.strands (id, name)
SELECT UUID(), 'Academic'
WHERE NOT EXISTS (
    SELECT 1 FROM paez_hub.strands WHERE name = 'Academic'
);

INSERT INTO paez_hub.strands (id, name)
SELECT UUID(), 'Technical-Professional'
WHERE NOT EXISTS (
    SELECT 1 FROM paez_hub.strands WHERE name = 'Technical-Professional'
);