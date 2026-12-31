<?php
declare(strict_types=1);

// Edit these defaults on shared hosting. Compose supplies environment overrides.
return [
    'origin' => getenv('APP_ORIGIN') ?: 'https://images.example.com',
    'admin_path' => getenv('APP_ADMIN_PATH') ?: '/admin',
    // Lowercase SHA-256 of a random 32-byte token. Empty disables enrollment.
    'setup_hash' => getenv('APP_SETUP_HASH') ?: '',
    'db_host' => getenv('DB_HOST') ?: 'localhost',
    'db_port' => 3306,
    'db_name' => getenv('DB_NAME') ?: '',
    'db_user' => getenv('DB_USER') ?: '',
    'db_password' => getenv('DB_PASSWORD') ?: '',
    'default_source' => (string) getenv('APP_DEFAULT_SOURCE'),
    'trusted_tls_proxy' => getenv('APP_TRUSTED_TLS_PROXY') === '1',
    'cloudflare' => getenv('APP_CLOUDFLARE') === '1',
];
