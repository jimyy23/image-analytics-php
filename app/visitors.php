<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;

function packed_ip(string $address): string|false
{
    $binary = @inet_pton($address);
    if ($binary !== false && strlen($binary) === 16
        && substr($binary, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        return substr($binary, 12);
    }
    return $binary;
}

function valid_source(string $source): bool
{
    return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/D', $source) === 1;
}

function requested_source(string $query): string
{
    if ($query === '') {
        return '';
    }
    if (!preg_match('/\Autm_source=((?:[A-Za-z0-9._-]|%[0-9a-fA-F]{2}){1,64})\z/D', $query, $match)
        || !valid_source($source = rawurldecode($match[1]))) {
        stop(403);
    }
    return $source;
}

function track_visitor(PDO $db, string $imageId, string $source, string $ip, array $config, bool $verified): ?string
{
    $added = null;
    $dataset = $db->query('SELECT generation FROM network_dataset WHERE singleton = 1 LOCK IN SHARE MODE')->fetchColumn();
    $find = $db->prepare('SELECT id FROM visitors WHERE ip = ?');
    $find->execute([$ip]);
    $visitor = $find->fetchColumn();
    if ($visitor === false) {
        require_once __DIR__ . '/network.php';
        $network = $dataset ? new NetworkLookup(dataset_dir($config) . '/' . $dataset) : null;
        $fields = $network ? $network->lookup($ip) : unknown_network($ip);
        $save = $db->prepare('INSERT INTO visitors
            (ip, network_type, asn, as_name, as_category, network_role, operator_country, geo_country, registered_country)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)');
        $save->execute([$ip, ...$fields]);
        $visitor = $added = (string) $db->lastInsertId();
    }
    if ($verified) {
        require_once __DIR__ . '/cloudflare.php';
        $location = cloudflare_location($_SERVER);
        if ($location) {
            save_cloudflare_location($db, (string) $visitor, $location);
        }
    }
    $save = $db->prepare('INSERT INTO visitor_images
        (image_id, visitor_id, source, first_seen, last_seen, user_agent, referrer)
        VALUES (?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), ?, ?)
        ON DUPLICATE KEY UPDATE user_agent = IF(UTC_TIMESTAMP(6) >= last_seen, ?, user_agent),
            referrer = IF(UTC_TIMESTAMP(6) >= last_seen, ?, referrer), last_seen = GREATEST(last_seen, UTC_TIMESTAMP(6))');
    $agent = text_value($_SERVER['HTTP_USER_AGENT'] ?? '', 512);
    $referrer = text_value($_SERVER['HTTP_REFERER'] ?? '', 2048);
    $save->execute([$imageId, $visitor, $source, $agent, $referrer, $agent, $referrer]);
    return $added;
}

function image_source_settings(PDO $db, string $id): array
{
    $policy = $db->prepare('SELECT require_source FROM image_source_policy WHERE image_id = ?');
    $policy->execute([$id]);
    $sources = $db->prepare('SELECT source FROM image_allowed_sources WHERE image_id = ? ORDER BY source');
    $sources->execute([$id]);
    return [(bool) $policy->fetchColumn(), $sources->fetchAll(PDO::FETCH_COLUMN)];
}

function save_image_sources(PDO $db, string $id, mixed $input, bool $required): void
{
    if (!is_string($input) || strlen($input) > 7_000) {
        throw new DomainException('Enter up to 100 source names.');
    }
    $sources = preg_split('/\R/', trim($input), -1, PREG_SPLIT_NO_EMPTY);
    if (count($sources) > 100 || ($required && !$sources)) {
        throw new DomainException('Enter 1–100 source names when a source is required.');
    }
    $sourceKeys = [];
    foreach ($sources as $source) {
        if (!valid_source($source) || isset($sourceKeys[$source])) {
            throw new DomainException('Use unique source names, one per line, with up to 64 letters, digits, dots, underscores or hyphens. Start each name with a letter or digit.');
        }
        $sourceKeys[$source] = true;
    }

    $db->beginTransaction();
    $lock = $db->prepare('SELECT id FROM images WHERE id = ? FOR UPDATE');
    $lock->execute([$id]);
    if (!$lock->fetchColumn()) {
        $db->rollBack();
        stop(403);
    }
    $save = $db->prepare('INSERT INTO image_source_policy (image_id, require_source) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE require_source = ?');
    $save->execute([$id, (int) $required, (int) $required]);
    $delete = $db->prepare('DELETE FROM image_allowed_sources WHERE image_id = ?');
    $delete->execute([$id]);
    $insert = $db->prepare('INSERT INTO image_allowed_sources (image_id, source) VALUES (?, ?)');
    foreach ($sources as $source) {
        $insert->execute([$id, $source]);
    }
    $db->commit();
}
