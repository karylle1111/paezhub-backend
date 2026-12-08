CREATE TABLE IF NOT EXISTS paez_hub.modules (
    id CHAR(36) NOT NULL,
    teacher_id CHAR(36) NOT NULL,
    title VARCHAR(99) NOT NULL,
    description VARCHAR(500) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    INDEX idx_module_teacher (teacher_id),

    CONSTRAINT fk_module_teacher
        FOREIGN KEY (teacher_id) REFERENCES paez_hub.users(id)
);

CREATE TABLE IF NOT EXISTS paez_hub.module_classes (
    module_id CHAR(36) NOT NULL,
    class_id CHAR(36) NOT NULL,
    visible BOOLEAN NOT NULL DEFAULT TRUE,

    PRIMARY KEY (module_id, class_id),
    INDEX idx_module_class (class_id),

    CONSTRAINT fk_module_classes_module
        FOREIGN KEY (module_id) REFERENCES paez_hub.modules(id),

    CONSTRAINT fk_module_classes_class
        FOREIGN KEY (class_id) REFERENCES paez_hub.classes(id)
);

CREATE TABLE IF NOT EXISTS paez_hub.module_files (
    id CHAR(36) NOT NULL,
    module_id CHAR(36) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    storage_name VARCHAR(100) NOT NULL,
    file_size BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY unique_module_storage_name (storage_name),
    INDEX idx_module_files_module (module_id),

    CONSTRAINT fk_module_file_module
        FOREIGN KEY (module_id) REFERENCES paez_hub.modules(id)
);