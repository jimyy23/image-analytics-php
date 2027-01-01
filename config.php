<?php
declare(strict_types=1);

// Edit these defaults on shared hosting. Compose supplies environment overrides.
return [
    'origin' => getenv('APP_ORIGIN') ?: 'https://images.example.com',
    'image_origins' => explode(',', getenv('APP_IMAGE_ORIGINS') ?: ''),
    'admin_path' => getenv('APP_ADMIN_PATH') ?: '/admin',
    // Lowercase SHA-256 of a random 32-byte token. Empty disables enrollment.
    'setup_hash' => getenv('APP_SETUP_HASH') ?: '',
    'db_host' => getenv('DB_HOST') ?: 'localhost',
    'db_port' => 3306,
    'db_name' => getenv('DB_NAME') ?: '',
    'db_user' => getenv('DB_USER') ?: '',
    'db_password' => getenv('DB_PASSWORD') ?: '',
    'trusted_tls_proxy' => getenv('APP_TRUSTED_TLS_PROXY') === '1',
    'traefik_backend_host' => getenv('APP_TRAEFIK_BACKEND_HOST') ?: '',
    'traefik_service' => getenv('APP_TRAEFIK_SERVICE') ?: '',
    'cloudflare' => getenv('APP_CLOUDFLARE') === '1',
    'upload_dir' => getenv('APP_UPLOAD_DIR') ?: __DIR__ . '/uploads',
    'dataset_dir' => getenv('APP_DATASET_DIR') ?: __DIR__ . '/network-data',
    'country_database' => getenv('APP_COUNTRY_DATABASE') ?: '',
    // Optional free GeoLite account. Keep real values out of version control.
    'maxmind_account_id' => getenv('APP_MAXMIND_ACCOUNT_ID') ?: '',
    'maxmind_license_key' => getenv('APP_MAXMIND_LICENSE_KEY') ?: '',
];
