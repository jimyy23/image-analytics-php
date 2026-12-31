<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;

function cloudflare_location(array $headers): array
{
    $read = static function (string $key, int $limit, string $pattern) use ($headers): ?string {
        $value = $headers['HTTP_CF_' . $key] ?? null;
        if (!is_string($value) || strlen($value) > $limit * 4 || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $value = trim($value, ' ');
        return mb_strlen($value, 'UTF-8') <= $limit && preg_match($pattern, $value) ? $value : null;
    };
    $name = '/\A[\p{L}\p{M}\p{N} .\x27’()\-]+\z/uD';
    $country = $read('IPCOUNTRY', 2, '/\A[A-Z]{2}\z/D');
    $timezone = $read('TIMEZONE', 64, '~\A[A-Za-z0-9_+/-]+\z~D');
    $latitude = $read('IPLATITUDE', 16, '/\A-?\d{1,3}(?:\.\d{1,7})?\z/D');
    $longitude = $read('IPLONGITUDE', 16, '/\A-?\d{1,3}(?:\.\d{1,7})?\z/D');
    $fields = [
        'cf_country' => in_array($country, ['XX', 'T1', 'ZZ'], true) ? null : $country,
        'cf_continent' => $read('IPCONTINENT', 2, '/\A(?:AF|AN|AS|EU|NA|OC|SA)\z/D'),
        'cf_city' => $read('IPCITY', 128, $name),
        'cf_region' => $read('REGION', 128, $name),
        'cf_region_code' => $read('REGION_CODE', 16, '/\A[A-Za-z0-9-]+\z/D'),
        'cf_metro_code' => $read('METRO_CODE', 16, '/\A[0-9]+\z/D'),
        'cf_postal_code' => $read('POSTAL_CODE', 32, '/\A[A-Za-z0-9 -]+\z/D'),
        'cf_timezone' => in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) ? $timezone : null,
        'cf_latitude' => abs((float) $latitude) <= 90 ? $latitude : null,
        'cf_longitude' => abs((float) $longitude) <= 180 ? $longitude : null,
    ];
    return array_filter($fields, static fn ($value) => $value !== null) ? $fields : [];
}

function save_cloudflare_location(PDO $db, string $visitor, array $location): void
{
    // Replace the snapshot together so missing fields cannot combine different observations.
    $columns = array_keys($location);
    $names = implode(', ', $columns);
    $values = implode(', ', array_fill(0, count($columns), '?'));
    $assignments = implode(', ', array_map(static fn ($key) => "$key = ?", $columns));
    $save = $db->prepare("INSERT INTO visitor_cloudflare (visitor_id, $names, cf_observed_at)
        VALUES (?, $values, UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE $assignments, cf_observed_at = UTC_TIMESTAMP(6)");
    $save->execute([$visitor, ...array_values($location), ...array_values($location)]);
}
