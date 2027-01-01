<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;
require_once __DIR__ . '/network.php';

// Optional GeoLite2 City and ASN data. Lookups are local. Only database files are downloaded.
const MAXMIND_URL = 'https://download.maxmind.com/geoip/databases/';
const MAXMIND_EDITIONS = ['city' => 'GeoLite2-City', 'asn' => 'GeoLite2-ASN'];
// The GeoLite license requires superseded databases to be destroyed within 30 days.
const MAXMIND_MAX_AGE = 30 * 86400;
const MAXMIND_RETRY_AFTER = 6 * 3600;
const MAXMIND_COLUMNS = [
    'city' => ['mm_city_build', 'mm_city_network', 'mm_continent', 'mm_continent_geoname_id', 'mm_country',
        'mm_country_geoname_id', 'mm_registered_country', 'mm_registered_geoname_id', 'mm_represented_country',
        'mm_represented_geoname_id', 'mm_subdivisions', 'mm_subdivision_codes', 'mm_subdivision_geoname_ids',
        'mm_city', 'mm_city_geoname_id', 'mm_postal_code', 'mm_latitude', 'mm_longitude', 'mm_accuracy_radius',
        'mm_time_zone'],
    'asn' => ['mm_asn_build', 'mm_asn_network', 'mm_asn', 'mm_as_org'],
];

function maxmind_credentials(array $config): ?array
{
    $account = trim((string) ($config['maxmind_account_id'] ?? getenv('APP_MAXMIND_ACCOUNT_ID')));
    $key = trim((string) ($config['maxmind_license_key'] ?? getenv('APP_MAXMIND_LICENSE_KEY')));
    return preg_match('/\A[0-9]{1,20}\z/D', $account) && preg_match('/\A[A-Za-z0-9_]{10,128}\z/D', $key)
        ? [$account, $key] : null;
}

function maxmind_dir(array $config): string
{
    return dataset_dir($config) . '/maxmind';
}

/** Readers for the installed databases which are valid and recent enough to use. */
function maxmind_readers(array $config): array
{
    $readers = [];
    foreach (MAXMIND_EDITIONS as $kind => $edition) {
        $file = maxmind_dir($config) . "/$edition.mmdb";
        if (!is_file($file)) {
            continue;
        }
        try {
            require_once dirname(__DIR__) . '/vendor/autoload.php';
            $reader = new MaxMind\Db\Reader($file);
            if ($reader->metadata()->databaseType === $edition
                && $reader->metadata()->buildEpoch >= time() - MAXMIND_MAX_AGE) {
                $readers[$kind] = $reader;
            }
        } catch (Throwable $error) {
            error_log('Image Analytics unreadable MaxMind database: ' . $edition);
        }
    }
    return $readers;
}

function maxmind_network(string $ip, int $prefix): string
{
    $network = '';
    foreach (str_split($ip) as $index => $byte) {
        $bits = max(0, min(8, $prefix - $index * 8));
        $network .= chr(ord($byte) & (0xff << (8 - $bits) & 0xff));
    }
    return inet_ntop($network) . '/' . $prefix;
}

/** Column values for one database, in MAXMIND_COLUMNS order. Absent values stay null. */
function maxmind_fields(string $kind, MaxMind\Db\Reader $reader, string $ip): array
{
    [$record, $prefix] = $reader->getWithPrefixLen(inet_ntop($ip));
    $fields = array_fill_keys(MAXMIND_COLUMNS[$kind], null);
    $fields["mm_{$kind}_build"] = $reader->metadata()->buildEpoch;
    if (!is_array($record)) {
        return array_values($fields);
    }
    $fields["mm_{$kind}_network"] = maxmind_network($ip, $prefix);
    $text = static fn (mixed $value, int $length): ?string => is_string($value) && text_value($value, $length) !== ''
        ? text_value($value, $length) : null;
    $id = static fn (mixed $value): ?int => is_int($value) && $value > 0 && $value <= 4294967295 ? $value : null;
    if ($kind === 'asn') {
        $fields['mm_asn'] = $id($record['autonomous_system_number'] ?? null);
        $fields['mm_as_org'] = $text($record['autonomous_system_organization'] ?? null, 128);
        return array_values($fields);
    }
    $fields['mm_continent'] = country_code($record['continent']['code'] ?? null);
    $fields['mm_continent_geoname_id'] = $id($record['continent']['geoname_id'] ?? null);
    foreach (['country' => ['mm_country', 'mm_country_geoname_id'],
        'registered_country' => ['mm_registered_country', 'mm_registered_geoname_id'],
        'represented_country' => ['mm_represented_country', 'mm_represented_geoname_id']] as $key => [$code, $geoname]) {
        $fields[$code] = country_code($record[$key]['iso_code'] ?? null);
        $fields[$geoname] = $id($record[$key]['geoname_id'] ?? null);
    }
    $names = $codes = $ids = [];
    foreach (is_array($record['subdivisions'] ?? null) ? $record['subdivisions'] : [] as $subdivision) {
        $names[] = $subdivision['names']['en'] ?? null;
        $codes[] = $subdivision['iso_code'] ?? null;
        $ids[] = $subdivision['geoname_id'] ?? null;
    }
    $fields['mm_subdivisions'] = $text(implode(', ', array_filter($names, 'is_string')), 255);
    $fields['mm_subdivision_codes'] = $text(implode(', ', array_filter($codes, 'is_string')), 32);
    $fields['mm_subdivision_geoname_ids'] = $text(implode(', ', array_filter($ids, 'is_int')), 64);
    $fields['mm_city'] = $text($record['city']['names']['en'] ?? null, 128);
    $fields['mm_city_geoname_id'] = $id($record['city']['geoname_id'] ?? null);
    $fields['mm_postal_code'] = $text($record['postal']['code'] ?? null, 32);
    foreach (['latitude' => 90, 'longitude' => 180] as $key => $limit) {
        $value = $record['location'][$key] ?? null;
        $fields["mm_$key"] = (is_float($value) || is_int($value)) && abs($value) <= $limit
            ? number_format((float) $value, 4, '.', '') : null;
    }
    $radius = $id($record['location']['accuracy_radius'] ?? null);
    $fields['mm_accuracy_radius'] = $radius <= 65535 ? $radius : null;
    $fields['mm_time_zone'] = $text($record['location']['time_zone'] ?? null, 64);
    return array_values($fields);
}

/** Writes only visitor_maxmind. Private and special addresses are never looked up. */
function maxmind_save(PDO $db, array $readers, string $visitor, string $ip): void
{
    if (!$readers || unknown_network($ip)[0] !== 'unknown') {
        return;
    }
    $columns = ['mm_visitor_id'];
    $values = [$visitor];
    foreach ($readers as $kind => $reader) {
        try {
            $fields = maxmind_fields($kind, $reader, $ip);
        } catch (Throwable $error) {
            error_log('Image Analytics MaxMind lookup failed: ' . get_class($error));
            continue;
        }
        array_push($columns, ...MAXMIND_COLUMNS[$kind]);
        array_push($values, ...$fields);
    }
    if (count($columns) === 1) {
        return;
    }
    $updates = implode(', ', array_map(static fn (string $column): string => "$column = VALUES($column)", array_slice($columns, 1)));
    $db->prepare('INSERT INTO visitor_maxmind (' . implode(', ', $columns) . ') VALUES ('
        . implode(', ', array_fill(0, count($columns), '?')) . ") ON DUPLICATE KEY UPDATE $updates")->execute($values);
}

/**
 * Looks up visitors which have no result for the installed builds. Committed per
 * batch, so an interrupted run resumes where it stopped. Returns false when time ran out.
 */
function maxmind_backfill(PDO $db, array $readers, ?int $deadline = null, int $batchSize = 500): bool
{
    if (!$readers) {
        return true;
    }
    $conditions = ['m.mm_visitor_id IS NULL'];
    $builds = [];
    foreach ($readers as $kind => $reader) {
        $conditions[] = "NOT (m.mm_{$kind}_build <=> ?)";
        $builds[] = $reader->metadata()->buildEpoch;
    }
    $list = $db->prepare('SELECT v.id, v.ip FROM visitors v LEFT JOIN visitor_maxmind m ON m.mm_visitor_id = v.id
        WHERE v.id > ? AND (' . implode(' OR ', $conditions) . ') ORDER BY v.id LIMIT ' . $batchSize);
    $after = '0';
    do {
        if ($deadline !== null && time() >= $deadline) {
            return false;
        }
        $list->execute([$after, ...$builds]);
        $batch = $list->fetchAll(PDO::FETCH_ASSOC);
        $db->beginTransaction();
        foreach ($batch as $visitor) {
            $after = $visitor['id'];
            maxmind_save($db, $readers, (string) $after, $visitor['ip']);
        }
        $db->commit();
    } while (count($batch) === $batchSize);
    return true;
}

function maxmind_counts(PDO $db): array
{
    $row = $db->query('SELECT COUNT(*) AS total,
        COALESCE(SUM(m.mm_city_network IS NOT NULL), 0) AS city_matched,
        COALESCE(SUM(m.mm_asn_network IS NOT NULL), 0) AS asn_matched,
        COALESCE(SUM(m.mm_city_network IS NULL AND m.mm_asn_network IS NULL), 0) AS unmatched,
        COALESCE(SUM(v.network_type IN (\'private\', \'cgnat\')), 0) AS private_or_special
        FROM visitors v LEFT JOIN visitor_maxmind m ON m.mm_visitor_id = v.id')->fetch(PDO::FETCH_ASSOC);
    return array_map('intval', $row);
}

/**
 * Performs one authenticated HTTPS request. cURL does not forward the basic
 * credentials to the other host that MaxMind redirects to.
 * Returns the status and the Last-Modified time.
 */
function maxmind_request(string $url, array $credentials, ?string $target, int $limit): array
{
    $file = $target === null ? null : fopen($target, 'wb');
    if ($target !== null && !$file) {
        throw new RuntimeException('Cannot write the MaxMind staging file.');
    }
    $curl = curl_init($url);
    $size = 0;
    try {
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $credentials[0] . ':' . $credentials[1],
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_FILETIME => true,
        ] + ($file ? [CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use ($file, &$size, $limit): int {
            $size += strlen($chunk);
            return $size <= $limit ? (int) fwrite($file, $chunk) : 0;
        }] : [CURLOPT_NOBODY => true]));
        $done = curl_exec($curl);
        return [$done === false ? 0 : curl_getinfo($curl, CURLINFO_RESPONSE_CODE), curl_getinfo($curl, CURLINFO_FILETIME)];
    } finally {
        curl_close($curl);
        if ($file) {
            fclose($file);
        }
    }
}

/** Extracts one named member of a tar.gz without the phar extension. */
function maxmind_extract(string $archive, string $name, string $target): void
{
    $input = gzopen($archive, 'rb');
    $read = static function (int $length) use ($input): string {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = gzread($input, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('MaxMind archive is incomplete.');
            }
            $data .= $chunk;
        }
        return $data;
    };
    try {
        while (true) {
            $header = $read(512);
            if (trim($header, "\0") === '') {
                throw new RuntimeException('MaxMind archive has no database.');
            }
            $size = octdec(trim(substr($header, 124, 12), " \0"));
            $padded = intdiv($size + 511, 512) * 512;
            if (!is_int($size) || $size > 256 * 1024 * 1024) {
                throw new RuntimeException('MaxMind archive member is too large.');
            }
            $wanted = basename(rtrim(substr($header, 0, 100), "\0")) === $name && in_array($header[156], ['0', "\0"], true);
            $output = $wanted ? fopen($target, 'wb') : null;
            for ($left = $padded, $data = $size; $left > 0; $left -= strlen($chunk)) {
                $chunk = $read(min($left, 65536));
                if ($output && $data > 0) {
                    $part = substr($chunk, 0, $data);
                    if (fwrite($output, $part) !== strlen($part)) {
                        throw new RuntimeException('Cannot write the MaxMind database.');
                    }
                    $data -= strlen($part);
                }
            }
            if ($output) {
                fclose($output);
                return;
            }
        }
    } finally {
        gzclose($input);
    }
}

function maxmind_state(array $config): array
{
    $state = json_decode((string) @file_get_contents(maxmind_dir($config) . '/state.json'), true);
    return is_array($state) ? $state : [];
}

function maxmind_install(string $dir, string $edition, array $credentials, callable $request): void
{
    $prefix = "$dir/.tmp-" . bin2hex(random_bytes(8));
    $url = MAXMIND_URL . $edition . '/download?suffix=tar.gz';
    try {
        [$status] = $request("$url.sha256", $credentials, "$prefix.sha256", 4096);
        if ($status !== 200 || !preg_match('/\A([0-9a-f]{64})\b/', (string) file_get_contents("$prefix.sha256"), $match)) {
            throw new RuntimeException("$edition checksum download failed (HTTP $status).");
        }
        [$status] = $request($url, $credentials, "$prefix.tar.gz", 256 * 1024 * 1024);
        if ($status !== 200) {
            throw new RuntimeException("$edition download failed (HTTP $status).");
        }
        if (!hash_equals($match[1], hash_file('sha256', "$prefix.tar.gz"))) {
            throw new RuntimeException("$edition checksum did not match.");
        }
        maxmind_extract("$prefix.tar.gz", "$edition.mmdb", "$prefix.mmdb");
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        $reader = new MaxMind\Db\Reader("$prefix.mmdb");
        if ($reader->metadata()->databaseType !== $edition || $reader->metadata()->buildEpoch < time() - MAXMIND_MAX_AGE) {
            throw new RuntimeException("$edition archive holds an unexpected or outdated database.");
        }
        $reader->get('8.8.8.8');
        $reader->get('2001:4860:4860::8888');
        $reader->close();
        if (!chmod("$prefix.mmdb", 0600) || !rename("$prefix.mmdb", "$dir/$edition.mmdb")) {
            throw new RuntimeException("Cannot publish $edition.");
        }
    } finally {
        foreach (glob("$prefix*") ?: [] as $file) {
            unlink($file);
        }
    }
}

/**
 * Downloads newer databases. A failure keeps the installed file, unless it has
 * passed the license's age limit. Returns error messages.
 */
function maxmind_update(array $config, ?callable $request = null): array
{
    $credentials = maxmind_credentials($config);
    if (!$credentials) {
        return [];
    }
    if (PHP_INT_SIZE < 8 || !extension_loaded('curl')) {
        return ['MaxMind updates require 64-bit PHP with cURL.'];
    }
    $request ??= 'maxmind_request';
    $dir = maxmind_dir($config);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return ['Cannot create the private MaxMind directory.'];
    }
    $lock = fopen("$dir/update.lock", 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return ['The MaxMind updater is busy or the directory is unwritable.'];
    }
    $errors = [];
    try {
        foreach (glob("$dir/.tmp-*") ?: [] as $file) {
            unlink($file);
        }
        $state = maxmind_state($config);
        foreach (MAXMIND_EDITIONS as $edition) {
            $entry = $state[$edition] ?? [];
            $file = "$dir/$edition.mmdb";
            try {
                [$status, $modified] = $request(MAXMIND_URL . $edition . '/download?suffix=tar.gz', $credentials, null, 0);
                if ($status !== 200 || $modified < 1) {
                    throw new RuntimeException("$edition update check failed (HTTP $status).");
                }
                if (!is_file($file) || ($entry['modified'] ?? 0) !== $modified) {
                    // Spare the daily download allowance after a recent failure.
                    if (($entry['failed_at'] ?? 0) > time() - MAXMIND_RETRY_AFTER) {
                        throw new RuntimeException($entry['error'] ?? "$edition download failed recently.");
                    }
                    try {
                        maxmind_install($dir, $edition, $credentials, $request);
                    } catch (Throwable $error) {
                        $entry['failed_at'] = time();
                        throw $error;
                    }
                }
                $entry = ['modified' => $modified, 'checked_at' => time()];
            } catch (Throwable $error) {
                $message = get_class($error) === RuntimeException::class ? $error->getMessage() : "$edition update failed.";
                $errors[] = $entry['error'] = $message;
            }
            $state[$edition] = $entry;
        }
        $usable = maxmind_readers($config);
        foreach (MAXMIND_EDITIONS as $kind => $edition) {
            if (!isset($usable[$kind]) && is_file("$dir/$edition.mmdb")) {
                unlink("$dir/$edition.mmdb");
            }
        }
        $temp = "$dir/.tmp-state";
        if (file_put_contents($temp, json_encode($state)) === false || !rename($temp, "$dir/state.json")) {
            $errors[] = 'Cannot save the MaxMind update state.';
        }
    } finally {
        fclose($lock);
    }
    return $errors;
}
