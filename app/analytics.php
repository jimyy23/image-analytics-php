<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;

function analytics_filters(): array
{
    $filters = [];
    foreach (['source', 'tag', 'type', 'asn', 'name', 'country', 'country_basis'] as $key) {
        $value = $_GET[$key] ?? '';
        if (!is_string($value) || strlen($value) > 480 || !mb_check_encoding($value, 'UTF-8')) {
            stop(403);
        }
        $filters[$key] = $value;
    }
    if (!in_array($filters['tag'], ['', 'untagged', 'tagged'], true)
        || ($filters['type'] !== '' && !isset(NETWORK_TYPES[$filters['type']]))
        || ($filters['asn'] !== '' && (!preg_match('/\A[0-9]{1,10}\z/D', $filters['asn']) || (int) $filters['asn'] > 4294967295))
        || ($filters['country'] !== '' && !country_code($filters['country']))
        || !in_array($filters['country_basis'], ['', 'geo', 'registered', 'operator'], true)) {
        stop(403);
    }
    return $filters;
}

function analytics(PDO $db, string $image, array $filters, string $admin): array
{
    $where = ['a.image_id = ?'];
    $params = [$image];
    if ($filters['tag'] === 'untagged') {
        $where[] = "a.source = ''";
    } elseif ($filters['source'] !== '') {
        $where[] = 'a.source = ?';
        $params[] = $filters['source'];
    } elseif ($filters['tag'] === 'tagged') {
        $where[] = "a.source <> ''";
    }
    if ($filters['type'] !== '') {
        $where[] = 'v.network_type = ?';
        $params[] = $filters['type'];
    }
    if ($filters['asn'] !== '') {
        $where[] = 'v.asn = ?';
        $params[] = (int) $filters['asn'];
    }
    if ($filters['name'] !== '') {
        $where[] = 'LOCATE(?, v.as_name) > 0';
        $params[] = $filters['name'];
    }
    if ($filters['country'] !== '') {
        $field = match ($filters['country_basis']) {
            'registered' => 'registered_country',
            'operator' => 'operator_country',
            default => 'geo_country',
        };
        $where[] = "v.$field = ?";
        $params[] = $filters['country'];
    }

    $page = filter_var($_GET['page'] ?? '1', FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 1_000_000],
    ]);
    if ($page === false) {
        stop(403);
    }
    $joined = ' FROM visitor_images a JOIN visitors v ON v.id = a.visitor_id WHERE ' . implode(' AND ', $where);
    $db->beginTransaction();
    $count = $db->prepare('SELECT COUNT(DISTINCT a.visitor_id)' . $joined);
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $limit = 50;
    $offset = ($page - 1) * $limit;
    // Select one latest association per visitor, even when several sources match.
    $list = $db->prepare("SELECT * FROM (
        SELECT v.*, a.first_seen, a.last_seen, a.source, a.user_agent, a.referrer,
               MIN(a.first_seen) OVER (PARTITION BY v.id) AS earliest_seen,
               ROW_NUMBER() OVER (PARTITION BY v.id ORDER BY a.last_seen DESC, a.source) AS rank_number
        $joined
        ) ranked WHERE rank_number = 1 ORDER BY last_seen DESC, id DESC LIMIT $limit OFFSET $offset");
    $list->execute($params);
    $rows = $list->fetchAll(PDO::FETCH_ASSOC);
    $db->commit();

    $query = ['image' => $image] + array_filter($filters, static fn (string $value): bool => $value !== '');
    $pageUrl = static fn (int $number): string => $admin . '?' . http_build_query($query + ['page' => $number], '', '&', PHP_QUERY_RFC3986);
    return [$rows, $total, $page > 1 ? $pageUrl($page - 1) : null,
        $offset + $limit < $total ? $pageUrl($page + 1) : null];
}
