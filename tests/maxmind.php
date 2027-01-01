<?php
declare(strict_types=1);

// Needs a disposable database with schema.sql. Writes and removes its own rows.
define('IMAGE_ANALYTICS', true);
$root = dirname(__DIR__);
foreach (['http', 'images', 'visitors', 'network', 'maxmind', 'analytics'] as $file) {
    require "$root/app/$file.php";
}
require "$root/vendor/autoload.php";

function check(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAILED: $label\n");
        exit(1);
    }
}

function encode(mixed $value): string
{
    $control = static function (int $type, int $size): string {
        [$bits, $extra] = $size < 29 ? [$size, ''] : [29, chr($size - 29)];
        return $type < 8 ? chr($type << 5 | $bits) . $extra : chr($bits) . chr($type - 7) . $extra;
    };
    if (is_string($value)) {
        return $control(2, strlen($value)) . $value;
    }
    if (is_float($value)) {
        return $control(3, 8) . pack('E', $value);
    }
    if (is_int($value)) {
        $bytes = ltrim(pack('J', $value), "\0");
        return $control($value > 0xffffffff ? 9 : 6, strlen($bytes)) . $bytes;
    }
    if (array_is_list($value)) {
        return $control(11, count($value)) . implode('', array_map('encode', $value));
    }
    $out = $control(7, count($value));
    foreach ($value as $key => $item) {
        $out .= encode((string) $key) . encode($item);
    }
    return $out;
}

/** A minimal IPv6-tree MMDB. IPv4 networks live under ::/96. */
function mmdb(string $type, array $networks, ?int $build = null): string
{
    $nodes = [[null, null]];
    $data = '';
    foreach ($networks as $cidr => $record) {
        [$address, $prefix] = explode('/', $cidr);
        $ip = inet_pton($address);
        if (strlen($ip) === 4) {
            $ip = str_repeat("\0", 12) . $ip;
            $prefix += 96;
        }
        $offset = strlen($data);
        $data .= encode($record);
        $node = 0;
        for ($bit = 0; $bit < $prefix; $bit++) {
            $side = ord($ip[intdiv($bit, 8)]) >> (7 - $bit % 8) & 1;
            if ($bit === $prefix - 1) {
                $nodes[$node][$side] = ['data', $offset];
            } else {
                if (!is_int($nodes[$node][$side])) {
                    $nodes[] = [null, null];
                    $nodes[$node][$side] = count($nodes) - 1;
                }
                $node = $nodes[$node][$side];
            }
        }
    }
    $count = count($nodes);
    $tree = '';
    foreach ($nodes as $node) {
        foreach ($node as $record) {
            $value = $record === null ? $count : (is_int($record) ? $record : $count + 16 + $record[1]);
            $tree .= substr(pack('N', $value), 1);
        }
    }
    return $tree . str_repeat("\0", 16) . $data . "\xab\xcd\xefMaxMind.com" . encode([
        'binary_format_major_version' => 2, 'binary_format_minor_version' => 0, 'build_epoch' => $build ?? time(),
        'database_type' => $type, 'description' => ['en' => 'Test'], 'ip_version' => 6, 'languages' => ['en'],
        'node_count' => $count, 'record_size' => 24,
    ]);
}

function tarball(string $name, string $data): string
{
    $header = str_pad($name, 100, "\0") . str_pad('', 24, "\0") . sprintf('%011o', strlen($data)) . "\0";
    $header = str_pad($header, 156, "\0") . '0';
    return gzencode(str_pad($header, 512, "\0") . str_pad($data, intdiv(strlen($data) + 511, 512) * 512, "\0")
        . str_repeat("\0", 1024));
}

$place = static fn (string $city, string $country, string $continent): array => [
    'city' => ['geoname_id' => 11, 'names' => ['en' => $city]],
    'continent' => ['code' => $continent, 'geoname_id' => 12],
    'country' => ['iso_code' => $country, 'geoname_id' => 13],
    'registered_country' => ['iso_code' => 'CA', 'geoname_id' => 14],
    'represented_country' => ['iso_code' => 'FR', 'geoname_id' => 15],
    'subdivisions' => [['iso_code' => 'AA', 'geoname_id' => 16, 'names' => ['en' => 'Upper']],
        ['iso_code' => 'BB', 'geoname_id' => 17, 'names' => ['en' => 'Lower']]],
    'postal' => ['code' => 'P1'],
    'location' => ['latitude' => 12.5, 'longitude' => -45.25, 'accuracy_radius' => 20, 'time_zone' => 'Etc/UTC'],
];
$city = mmdb('GeoLite2-City', ['192.0.2.0/24' => $place('<City>', 'DE', 'EU'),
    '2001:db8::/32' => $place('Sixtown', 'JP', 'AS'), '198.51.100.0/24' => ['country' => ['iso_code' => 'US']]]);
$asn = mmdb('GeoLite2-ASN', ['192.0.2.0/25' => ['autonomous_system_number' => 64500, 'autonomous_system_organization' => 'Mm Org'],
    '2001:db8::/48' => ['autonomous_system_number' => 64501]]);

$work = sys_get_temp_dir() . '/mm-test-' . bin2hex(random_bytes(8));
mkdir($work, 0700);
$config = require "$root/config.php";
$config['dataset_dir'] = $work;
$config['maxmind_account_id'] = '12345';
$config['maxmind_license_key'] = 'placeholder_test_key';
$dir = maxmind_dir($config);

// Without credentials or databases nothing happens.
check(maxmind_update(['dataset_dir' => $work, 'maxmind_account_id' => '', 'maxmind_license_key' => '']) === [], 'disabled');
check(maxmind_readers($config) === [] && !is_dir($dir), 'missing databases');

$server = ['GeoLite2-City' => $city, 'GeoLite2-ASN' => $asn];
$mode = 'ok';
$modified = 1000;
$downloads = 0;
$request = static function (string $url, array $auth, ?string $target, int $limit) use (&$server, &$mode, &$modified, &$downloads): array {
    check(str_starts_with($url, 'https://download.maxmind.com/') && !str_contains($url, $auth[1]), 'download URL');
    $edition = str_contains($url, 'GeoLite2-City') ? 'GeoLite2-City' : 'GeoLite2-ASN';
    if ($mode === 'offline') {
        return [0, -1];
    }
    if ($target === null) {
        return [200, $modified];
    }
    $downloads++;
    $archive = tarball("{$edition}_x/$edition.mmdb", $mode === 'corrupt' ? 'not a database' : $server[$edition]);
    if (str_ends_with($url, '.sha256')) {
        file_put_contents($target, ($mode === 'checksum' ? str_repeat('0', 64) : hash('sha256', $archive)) . "  $edition.tar.gz\n");
    } else {
        file_put_contents($target, $archive);
    }
    return [$mode === 'http' ? 500 : 200, $modified];
};
$forget = static fn () => @unlink("$dir/state.json");

check(maxmind_update($config, $request) === [], 'install');
check(array_keys(maxmind_readers($config)) === ['city', 'asn'] && $downloads === 4, 'installed');
check(maxmind_update($config, $request) === [] && $downloads === 4, 'unchanged build is not downloaded');
$good = hash_file('sha256', "$dir/GeoLite2-City.mmdb");
foreach (['http', 'checksum', 'corrupt', 'offline'] as $mode) {
    $modified++;
    $forget();
    check(count(maxmind_update($config, $request)) === 2, "$mode reports errors");
    check(hash_file('sha256', "$dir/GeoLite2-City.mmdb") === $good && !glob("$dir/.tmp-*"), "$mode keeps the old file");
}
$mode = 'http';
$forget();
maxmind_update($config, $request);
$before = $downloads;
maxmind_update($config, $request);
check($downloads === $before, 'recent failure is not retried');

file_put_contents("$dir/GeoLite2-ASN.mmdb", 'garbage');
check(array_keys(maxmind_readers($config)) === ['city'], 'corrupt database is ignored');
file_put_contents("$dir/GeoLite2-City.mmdb", mmdb('GeoLite2-City', [], time() - MAXMIND_MAX_AGE - 60));
$mode = 'offline';
check(maxmind_readers($config) === [], 'outdated database is unused');
maxmind_update($config, $request);
check(!is_file("$dir/GeoLite2-City.mmdb"), 'outdated database is deleted');
$mode = 'ok';
$forget();
check(maxmind_update($config, $request) === [], 'recovery');
$readers = maxmind_readers($config);

$db = database($config);
$addresses = ['192.0.2.9', '192.0.2.200', '2001:db8::5', '203.0.113.7', '10.11.0.4'];
$image = bin2hex(random_bytes(16));
$db->prepare('INSERT INTO images (id, name, mime) VALUES (?, ?, ?)')->execute([$image, 'MaxMind test', 'image/png']);
$ids = [];
try {
    foreach ($addresses as $address) {
        $db->prepare('INSERT INTO visitors (ip, network_type, asn, as_name, geo_country) VALUES (?, ?, 64999, ?, ?)')
            ->execute([packed_ip($address), str_starts_with($address, '10.') ? 'private' : 'unknown', 'Open Org', 'GB']);
        $ids[$address] = $db->lastInsertId();
        $db->prepare('INSERT INTO visitor_images VALUES (?, ?, \'\', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), \'agent\', \'\')')
            ->execute([$image, $ids[$address]]);
    }
    $snapshot = static fn (string $table): array => $db->query("SELECT * FROM $table ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC);
    $original = $snapshot('visitors');

    check(!maxmind_backfill($db, $readers, time() - 1), 'time budget');
    check(maxmind_backfill($db, $readers, null, 2), 'backfill');
    $first = $snapshot('visitor_maxmind');
    check(maxmind_backfill($db, $readers, null, 2) && $snapshot('visitor_maxmind') === $first, 'rerun is idempotent');
    check($snapshot('visitors') === $original, 'existing data is untouched');
    $row = static function (string $address) use ($db, $ids): array|false {
        $find = $db->prepare('SELECT * FROM visitor_maxmind WHERE mm_visitor_id = ?');
        $find->execute([$ids[$address]]);
        return $find->fetch(PDO::FETCH_ASSOC);
    };
    $v4 = $row('192.0.2.9');
    check($v4['mm_city_network'] === '192.0.2.0/24' && $v4['mm_asn_network'] === '192.0.2.0/25'
        && (int) $v4['mm_asn'] === 64500 && $v4['mm_as_org'] === 'Mm Org' && $v4['mm_country'] === 'DE'
        && $v4['mm_registered_country'] === 'CA' && $v4['mm_represented_country'] === 'FR'
        && $v4['mm_subdivisions'] === 'Upper, Lower' && $v4['mm_subdivision_codes'] === 'AA, BB'
        && $v4['mm_postal_code'] === 'P1' && $v4['mm_latitude'] === '12.5000' && (int) $v4['mm_accuracy_radius'] === 20
        && $v4['mm_time_zone'] === 'Etc/UTC' && (int) $v4['mm_city_geoname_id'] === 11, 'IPv4 fields');
    check($row('192.0.2.200')['mm_asn'] === null && $row('192.0.2.200')['mm_city'] === '<City>', 'partial match');
    $v6 = $row('2001:db8::5');
    check($v6['mm_city_network'] === '2001:db8::/32' && $v6['mm_asn_network'] === '2001:db8::/48'
        && $v6['mm_as_org'] === null, 'IPv6 fields');
    $none = $row('203.0.113.7');
    check($none && $none['mm_city_network'] === null && $none['mm_asn_network'] === null && $none['mm_country'] === null, 'no match');
    check($row('10.11.0.4') === false, 'private address is not looked up');

    // A partial reader set must not erase the other database's values.
    $db->exec('UPDATE visitor_maxmind SET mm_city_build = 1');
    check(maxmind_backfill($db, ['city' => $readers['city']]) && (int) $row('192.0.2.9')['mm_asn'] === 64500, 'partial refresh');
    maxmind_save($db, [], (string) $ids['192.0.2.9'], packed_ip('192.0.2.9'));

    $search = static function (array $get) use ($db, $image): array {
        $_GET = $get;
        [$rows] = analytics($db, $image, analytics_filters(), '/admin', true);
        $found = array_map(static fn (array $r): string => inet_ntop($r['ip']), $rows);
        sort($found);
        return $found;
    };
    $all = ['192.0.2.200', '192.0.2.9'];
    check($search(['city' => '<City>']) === $all, 'city');
    check($search(['city' => '<City>', 'location_basis' => 'cloudflare']) === [], 'city source');
    check($search(['continent' => 'as', 'location_basis' => 'maxmind']) === ['2001:db8::5'], 'continent');
    check($search(['country' => 'de']) === $all, 'country any');
    check($search(['country' => 'CA', 'country_basis' => 'maxmind_registered']) === ['192.0.2.200', '192.0.2.9', '2001:db8::5'], 'registered');
    check($search(['country' => 'DE', 'country_basis' => 'geo']) === [], 'country source');
    check($search(['asn' => '64500']) === ['192.0.2.9'], 'MaxMind ASN');
    check($search(['asn' => '64500', 'asn_basis' => 'openasn']) === [], 'ASN source');
    check(count($search(['asn' => '64999'])) === 5, 'OpenASN ASN');
    check($search(['name' => 'Mm Org']) === ['192.0.2.9'] && count($search(['name' => 'Open', 'asn_basis' => 'openasn'])) === 5, 'organization');
    check($search(['network' => '192.0.2.0/25']) === ['192.0.2.9'], 'IPv4 network');
    check($search(['network' => '2001:db8::/32']) === ['2001:db8::5'], 'IPv6 network');
    check($search(['network' => '203.0.113.7']) === ['203.0.113.7'], 'single address');
    check($search(['q' => 'Sixtown']) === ['2001:db8::5'] && $search(['q' => '192.0.2.0/25']) === ['192.0.2.9'], 'text search');
    foreach (['192.0.2.0/33', 'x', '1.2.3.4/', "1' OR 1"] as $bad) {
        check(network_range($bad) === null, 'invalid network');
    }

    $_GET = ['view' => 'search'];
    $global = true;
    $admin = '/admin';
    $selected = '';
    $allowedSources = $imageOptions = [];
    $filters = analytics_filters();
    [$requests, $distinct, $previous, $next] = analytics($db, $image, $filters, $admin, true);
    ob_start();
    require "$root/app/visitor-results.php";
    $html = ob_get_clean();
    check(str_contains($html, '&lt;City&gt;') && !str_contains($html, '<City>'), 'escaped output');
    check(str_contains($html, 'MaxMind location') && str_contains($html, 'created by MaxMind'), 'labels and attribution');
} finally {
    $db->prepare('DELETE FROM images WHERE id = ?')->execute([$image]);
    foreach ($ids as $id) {
        $db->prepare('DELETE FROM visitors WHERE id = ?')->execute([$id]);
    }
    foreach ([...glob("$dir/*"), ...glob("$dir/.tmp-*")] as $file) {
        unlink($file);
    }
    @rmdir($dir);
    rmdir($work);
}
echo "MaxMind lookup, update, backfill and filter tests passed.\n";
