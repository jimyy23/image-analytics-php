<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;

function connection_peer(): string
{
    return $_SERVER['REDIRECT_APP_PEER'] ?? $_SERVER['APP_PEER'] ?? '';
}

function is_traefik_peer(string $service, string $peer): bool
{
    return $service !== '' && filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        && in_array($peer, gethostbynamel($service) ?: [], true);
}

function no_cache(): void
{
    header('Cache-Control: no-store, no-cache, private, max-age=0, must-revalidate');
    header('CDN-Cache-Control: no-store');
    header('Cloudflare-CDN-Cache-Control: no-store');
    header('Pragma: no-cache');
    header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
    header('X-Content-Type-Options: nosniff');
    header_remove('X-Powered-By');
}

function stop(int $status): never
{
    http_response_code($status);
    header('Content-Length: 0');
    exit;
}

function database(array $config): PDO
{
    foreach (['db_host', 'db_name'] as $field) {
        if (strpbrk($config[$field], ";\0") !== false) {
            throw new RuntimeException('Invalid DSN field');
        }
    }
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $config['db_host'], $config['db_port'], $config['db_name']);
    $db = new PDO($dsn, $config['db_user'], $config['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
    $db->exec("SET time_zone = '+00:00'");
    return $db;
}

function text_value(mixed $value, int $length): string
{
    if (!is_string($value)) {
        return '';
    }
    $utf8 = mb_scrub(substr($value, 0, $length * 4), 'UTF-8');
    $plain = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $utf8);
    return mb_substr(trim($plain), 0, $length, 'UTF-8');
}

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function image_id(mixed $value): string
{
    if (!is_string($value) || !preg_match('/\A[0-9a-f]{32}\z/D', $value)) {
        stop(403);
    }
    return $value;
}
