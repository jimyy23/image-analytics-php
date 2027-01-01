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
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    INDEX images_created (created_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS image_source_policy (
    image_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    require_source TINYINT UNSIGNED NOT NULL,
    FOREIGN KEY (image_id) REFERENCES images(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS image_allowed_sources (
    image_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source VARBINARY(64) NOT NULL,
    PRIMARY KEY (image_id, source),
    FOREIGN KEY (image_id) REFERENCES images(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS visitors (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip VARBINARY(16) NOT NULL,
    network_type VARCHAR(24) CHARACTER SET ascii NOT NULL DEFAULT 'unknown',
    asn INT UNSIGNED NULL,
    as_name VARCHAR(96) NULL,
    as_category VARCHAR(24) CHARACTER SET ascii NULL,
    network_role VARCHAR(24) CHARACTER SET ascii NULL,
    operator_country CHAR(2) CHARACTER SET ascii NULL,
    geo_country CHAR(2) CHARACTER SET ascii NULL,
    registered_country CHAR(2) CHARACTER SET ascii NULL,
    UNIQUE KEY visitor_ip (ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS visitor_images (
    image_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    visitor_id BIGINT UNSIGNED NOT NULL,
    source VARBINARY(480) NOT NULL,
    first_seen DATETIME(6) NOT NULL,
    last_seen DATETIME(6) NOT NULL,
    user_agent VARCHAR(512) NOT NULL,
    referrer VARCHAR(2048) NOT NULL,
    PRIMARY KEY (image_id, visitor_id, source),
    INDEX visitor_images_source (image_id, source, visitor_id),
    FOREIGN KEY (image_id) REFERENCES images(id) ON DELETE CASCADE,
    FOREIGN KEY (visitor_id) REFERENCES visitors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS network_dataset (
    singleton TINYINT UNSIGNED PRIMARY KEY,
    generation CHAR(64) CHARACTER SET ascii NULL,
    build_id VARCHAR(32) CHARACTER SET ascii NULL,
    country_build BIGINT UNSIGNED NULL,
    installed_at DATETIME NULL
) ENGINE=InnoDB;

INSERT IGNORE INTO network_dataset (singleton) VALUES (1);

CREATE TABLE IF NOT EXISTS visitor_cloudflare (
    visitor_id BIGINT UNSIGNED PRIMARY KEY,
    cf_country CHAR(2) CHARACTER SET ascii NULL,
    cf_continent CHAR(2) CHARACTER SET ascii NULL,
    cf_city VARCHAR(128) NULL,
    cf_region VARCHAR(128) NULL,
    cf_region_code VARCHAR(16) NULL,
    cf_metro_code VARCHAR(16) NULL,
    cf_postal_code VARCHAR(32) NULL,
    cf_timezone VARCHAR(64) NULL,
    cf_latitude DECIMAL(10,7) NULL,
    cf_longitude DECIMAL(10,7) NULL,
    cf_observed_at DATETIME(6) NOT NULL,
    FOREIGN KEY (visitor_id) REFERENCES visitors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS visitor_maxmind (
    mm_visitor_id BIGINT UNSIGNED PRIMARY KEY,
    mm_city_build BIGINT UNSIGNED NULL,
    mm_city_network VARCHAR(49) CHARACTER SET ascii NULL,
    mm_continent CHAR(2) CHARACTER SET ascii NULL,
    mm_continent_geoname_id INT UNSIGNED NULL,
    mm_country CHAR(2) CHARACTER SET ascii NULL,
    mm_country_geoname_id INT UNSIGNED NULL,
    mm_registered_country CHAR(2) CHARACTER SET ascii NULL,
    mm_registered_geoname_id INT UNSIGNED NULL,
    mm_represented_country CHAR(2) CHARACTER SET ascii NULL,
    mm_represented_geoname_id INT UNSIGNED NULL,
    mm_subdivisions VARCHAR(255) NULL,
    mm_subdivision_codes VARCHAR(32) NULL,
    mm_subdivision_geoname_ids VARCHAR(64) NULL,
    mm_city VARCHAR(128) NULL,
    mm_city_geoname_id INT UNSIGNED NULL,
    mm_postal_code VARCHAR(32) NULL,
    mm_latitude DECIMAL(8,4) NULL,
    mm_longitude DECIMAL(8,4) NULL,
    mm_accuracy_radius SMALLINT UNSIGNED NULL,
    mm_time_zone VARCHAR(64) NULL,
    mm_asn_build BIGINT UNSIGNED NULL,
    mm_asn_network VARCHAR(49) CHARACTER SET ascii NULL,
    mm_asn INT UNSIGNED NULL,
    mm_as_org VARCHAR(128) NULL,
    FOREIGN KEY (mm_visitor_id) REFERENCES visitors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
