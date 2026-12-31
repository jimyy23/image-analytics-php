CREATE TABLE IF NOT EXISTS admin_passkey (
    singleton TINYINT UNSIGNED PRIMARY KEY,
    generation CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    credential JSON NOT NULL,
    CONSTRAINT single_admin CHECK (singleton = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS images (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    name VARCHAR(180) NOT NULL,
    mime VARCHAR(16) CHARACTER SET ascii NOT NULL,
    data MEDIUMBLOB NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    INDEX images_created (created_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS image_requests (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    image_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    requested_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    source VARCHAR(120) COLLATE utf8mb4_bin NOT NULL,
    ip VARCHAR(45) CHARACTER SET ascii NOT NULL,
    user_agent VARCHAR(512) NOT NULL,
    referrer VARCHAR(2048) NOT NULL,
    FOREIGN KEY (image_id) REFERENCES images(id) ON DELETE CASCADE,
    INDEX requests_image_id (image_id, id),
    INDEX requests_image_source (image_id, source, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
