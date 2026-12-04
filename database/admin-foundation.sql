ALTER TABLE users
    MODIFY COLUMN role ENUM('student', 'doctor', 'admin') NOT NULL,
    ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1;

CREATE TABLE admin_audit_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admin_id INT NOT NULL,
    admin_name VARCHAR(100) NOT NULL,
    action VARCHAR(60) NOT NULL,
    entity VARCHAR(60) NOT NULL,
    record_id INT NOT NULL,
    previous_value LONGTEXT NULL,
    updated_value LONGTEXT NULL,
    reason VARCHAR(500) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX audit_entity_record (entity, record_id),
    INDEX audit_admin_date (admin_id, created_at),
    CONSTRAINT audit_admin_fk FOREIGN KEY (admin_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
