<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;

// Tier A verdicts. Unclassified, private, CGNAT and enterprise gateways are ambiguous.
const VISITOR_CLASSES = [
    'human' => ['residential_isp', 'mobile', 'business', 'education', 'government'],
    'machine' => ['hosting', 'vpn', 'datacenter', 'tor', 'relay'],
];

const COUNTRY_FIELDS = [
    'cloudflare' => ['cf_country', 'Cloudflare IP estimate'],
    'geo' => ['geo_country', 'IP geolocation'],
    'registered' => ['registered_country', 'IP registered country'],
    'operator' => ['operator_country', 'ASN operator base'],
    'maxmind' => ['mm_country', 'MaxMind IP geolocation'],
    'maxmind_registered' => ['mm_registered_country', 'MaxMind registered country'],
    'maxmind_represented' => ['mm_represented_country', 'MaxMind represented country'],
];
const LOCATION_SOURCES = ['cloudflare' => 'Cloudflare', 'maxmind' => 'MaxMind'];
const ASN_SOURCES = ['openasn' => 'OpenASN', 'maxmind' => 'MaxMind'];

/** Inclusive address range for an IP or CIDR. */
function network_range(string $value): ?array
{
    [$address, $prefix] = array_pad(explode('/', $value, 2), 2, null);
    $ip = @inet_pton($address);
    if ($ip === false) {
        return null;
    }
    $bits = strlen($ip) * 8;
    if ($prefix !== null && (!preg_match('/\A[0-9]{1,3}\z/D', $prefix) || (int) $prefix > $bits)) {
        return null;
    }
    $prefix = $prefix === null ? $bits : (int) $prefix;
    $low = $high = '';
    foreach (str_split($ip) as $index => $byte) {
        $mask = 0xff << (8 - max(0, min(8, $prefix - $index * 8))) & 0xff;
        $low .= chr(ord($byte) & $mask);
        $high .= chr(ord($byte) & $mask | ~$mask & 0xff);
    }
    return [$low, $high];
}

function analytics_filters(): array
{
    $filters = [];
    foreach (['source', 'tag', 'type', 'asn', 'name', 'country', 'country_basis', 'city', 'continent', 'location_basis', 'asn_basis', 'network', 'ip', 'class', 'q', 'from', 'to'] as $key) {
        $value = $_GET[$key] ?? '';
        if (!is_string($value) || strlen($value) > 480 || !mb_check_encoding($value, 'UTF-8')) {
            stop(403);
        }
        $filters[$key] = $value;
    }
    $filters['country'] = strtoupper(trim($filters['country'], " \t\r\n"));
    $filters['continent'] = strtoupper(trim($filters['continent']));
    $filters['city'] = trim($filters['city']);
    $filters['network'] = trim($filters['network']);
    if (($filters['location_basis'] !== '' && !isset(LOCATION_SOURCES[$filters['location_basis']]))
        || ($filters['asn_basis'] !== '' && !isset(ASN_SOURCES[$filters['asn_basis']]))
        || ($filters['network'] !== '' && !network_range($filters['network']))) {
        stop(403);
    }
    if ($filters['continent'] !== '' && !in_array($filters['continent'], ['AF', 'AN', 'AS', 'EU', 'NA', 'OC', 'SA'], true)) {
        stop(403);
    }
    if (!in_array($filters['tag'], ['', 'untagged', 'tagged'], true)
        || ($filters['type'] !== '' && !isset(NETWORK_TYPES[$filters['type']]))
        || ($filters['asn'] !== '' && (!preg_match('/\A[0-9]{1,10}\z/D', $filters['asn']) || (int) $filters['asn'] > 4294967295))
        || ($filters['country'] !== '' && !country_code($filters['country']))
        || ($filters['country_basis'] !== '' && !isset(COUNTRY_FIELDS[$filters['country_basis']]))) {
        stop(403);
    }
    if ($filters['class'] !== '' && !isset(VISITOR_CLASSES[$filters['class']])) {
        stop(403);
    }
    if ($filters['ip'] !== '' && packed_ip($filters['ip']) === false) {
        stop(403);
    }
    foreach (['from', 'to'] as $key) {
        $date = $filters[$key];
        if ($date !== '' && (!preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/D', $date)
            || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)))) {
            stop(403);
        }
    }
    if ($filters['from'] !== '' && $filters['to'] !== '' && $filters['from'] > $filters['to']) {
        stop(403);
    }
    return $filters;
}

function analytics(PDO $db, string $image, array $filters, string $admin, bool $global = false): array
{
    $where = ['1 = 1'];
    $params = [];
    if ($image !== '') {
        $where[] = 'a.image_id = ?';
        $params[] = $image;
    }
    if ($filters['ip'] !== '') {
        $where[] = 'v.ip = ?';
        $params[] = packed_ip($filters['ip']);
    }
    if ($filters['class'] !== '') {
        $types = VISITOR_CLASSES[$filters['class']];
        $where[] = 'v.network_type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
        array_push($params, ...$types);
    }
    if ($filters['q'] !== '') {
        $where[] = 'GREATEST(LOCATE(?, i.name), LOCATE(?, CONVERT(a.source USING utf8mb4)),
            LOCATE(?, INET6_NTOA(v.ip)), LOCATE(?, COALESCE(v.as_name, \'\')), LOCATE(?, a.user_agent), LOCATE(?, a.referrer),
            LOCATE(?, COALESCE(mm.mm_as_org, \'\')), LOCATE(?, COALESCE(mm.mm_city, \'\')),
            LOCATE(?, COALESCE(mm.mm_city_network, \'\')), LOCATE(?, COALESCE(mm.mm_asn_network, \'\'))) > 0';
        array_push($params, ...array_fill(0, 10, $filters['q']));
    }
    if ($filters['from'] !== '') {
        $where[] = 'a.last_seen >= ?';
        $params[] = $filters['from'];
    }
    if ($filters['to'] !== '') {
        $where[] = 'a.last_seen <= ?';
        $params[] = $filters['to'] . ' 23:59:59.999999';
    }
    if ($filters['tag'] === 'untagged') {
        $where[] = "a.source = ''";
    } elseif ($filters['tag'] === 'tagged') {
        $where[] = "a.source <> ''";
    }
    if ($filters['source'] !== '') {
        $where[] = 'a.source = ?';
        $params[] = $filters['source'];
    }
    if ($filters['type'] !== '') {
        $where[] = 'v.network_type = ?';
        $params[] = $filters['type'];
    }
    // Each filter matches any selected source. Sources are never merged.
    $either = static function (array $columns, string $basis, string $test, mixed $value) use (&$where, &$params): void {
        $selected = $basis === '' ? array_values($columns) : [$columns[$basis]];
        $where[] = '(' . implode(' OR ', array_map(static fn (string $column): string => sprintf($test, $column), $selected)) . ')';
        array_push($params, ...array_fill(0, count($selected), $value));
    };
    if ($filters['asn'] !== '') {
        $either(['openasn' => 'v.asn', 'maxmind' => 'mm.mm_asn'], $filters['asn_basis'], '%s = ?', (int) $filters['asn']);
    }
    if ($filters['name'] !== '') {
        $either(['openasn' => 'v.as_name', 'maxmind' => 'mm.mm_as_org'], $filters['asn_basis'], 'LOCATE(?, %s) > 0', $filters['name']);
    }
    if ($filters['city'] !== '') {
        $either(['cloudflare' => 'cf.cf_city', 'maxmind' => 'mm.mm_city'], $filters['location_basis'], '%s = ?', $filters['city']);
    }
    if ($filters['continent'] !== '') {
        $either(['cloudflare' => 'cf.cf_continent', 'maxmind' => 'mm.mm_continent'], $filters['location_basis'], '%s = ?', $filters['continent']);
    }
    if ($filters['network'] !== '') {
        [$low, $high] = network_range($filters['network']);
        $where[] = '(LENGTH(v.ip) = ? AND v.ip >= ? AND v.ip <= ?)';
        array_push($params, strlen($low), $low, $high);
    }
    if ($filters['country'] !== '') {
        $fields = $filters['country_basis'] === ''
            ? array_column(COUNTRY_FIELDS, 0)
            : [COUNTRY_FIELDS[$filters['country_basis']][0]];
        $where[] = '(' . implode(' OR ', array_map(static fn (string $field): string => "$field = ?", $fields)) . ')';
        array_push($params, ...array_fill(0, count($fields), $filters['country']));
    }

    $page = filter_var($_GET['page'] ?? '1', FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 1_000_000],
    ]);
    if ($page === false) {
        stop(403);
    }
    $joined = ' FROM visitor_images a JOIN visitors v ON v.id = a.visitor_id JOIN images i ON i.id = a.image_id LEFT JOIN visitor_cloudflare cf ON cf.visitor_id = v.id LEFT JOIN visitor_maxmind mm ON mm.mm_visitor_id = v.id WHERE ' . implode(' AND ', $where);
    $db->beginTransaction();
    $count = $db->prepare('SELECT COUNT(DISTINCT a.visitor_id)' . $joined);
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $limit = 50;
    $offset = ($page - 1) * $limit;
    // Select one latest association per visitor, even when several sources match.
    $list = $db->prepare("SELECT * FROM (
        SELECT v.*, cf.*, mm.*, a.image_id, i.name AS image_name, a.first_seen, a.last_seen, a.source, a.user_agent, a.referrer,
               MIN(a.first_seen) OVER (PARTITION BY v.id) AS earliest_seen,
               ROW_NUMBER() OVER (PARTITION BY v.id ORDER BY a.last_seen DESC, a.image_id, a.source) AS rank_number
        $joined
        ) ranked WHERE rank_number = 1 ORDER BY last_seen DESC, id DESC LIMIT $limit OFFSET $offset");
    $list->execute($params);
    $rows = $list->fetchAll(PDO::FETCH_ASSOC);
    if ($global && $rows) {
        $ids = array_column($rows, 'id');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $contexts = $db->prepare("SELECT * FROM (
            SELECT a.visitor_id, a.image_id, i.name, a.source, COUNT(*) OVER (PARTITION BY v.id) AS matches,
                   ROW_NUMBER() OVER (PARTITION BY v.id ORDER BY a.last_seen DESC, a.image_id, a.source) AS position
            $joined AND v.id IN ($placeholders)
            ) context_rows WHERE position <= 5 ORDER BY visitor_id, position");
        $contexts->execute([...$params, ...$ids]);
        $byVisitor = [];
        foreach ($contexts->fetchAll(PDO::FETCH_ASSOC) as $context) {
            $byVisitor[$context['visitor_id']][] = $context;
        }
        foreach ($rows as &$row) {
            $row['contexts'] = $byVisitor[$row['id']] ?? [];
        }
        unset($row);
    }
    $db->commit();

    $query = ($global ? ['view' => 'search'] : []) + ($image !== '' ? ['image' => $image] : []) + array_filter($filters, static fn (string $value): bool => $value !== '');
    $pageUrl = static fn (int $number): string => $admin . '?' . http_build_query($query + ['page' => $number], '', '&', PHP_QUERY_RFC3986);
    return [$rows, $total, $page > 1 ? $pageUrl($page - 1) : null,
        $offset + $limit < $total ? $pageUrl($page + 1) : null];
}
