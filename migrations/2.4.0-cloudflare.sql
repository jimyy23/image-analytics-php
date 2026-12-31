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
