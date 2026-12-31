<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;

const OPENASN_RELEASE = 'https://github.com/openasn/openasn/releases/download/latest/';
const SQLITE_EXPORT = 'openasn.sqlite.gz';
const OPERATOR_EXPORT = 'asn-categories.csv';

final class DatasetTransferException extends RuntimeException {}

function download_openasn(string $name, string $path, int $limit): void
{
    $file = fopen($path, 'wb');
    if (!$file) {
        throw new RuntimeException('Cannot write the staging file.');
    }
    $curl = curl_init(OPENASN_RELEASE . $name);
    $size = 0;
    try {
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_HTTPHEADER => ['Accept-Encoding: identity', 'Cache-Control: no-cache'],
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use ($file, &$size, $limit): int {
                $size += strlen($chunk);
                return $size <= $limit ? (int) fwrite($file, $chunk) : 0;
            },
        ]);
        if (!curl_exec($curl) || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new DatasetTransferException("Could not download $name from OpenASN.");
        }
        if (!fsync($file)) {
            throw new RuntimeException('Cannot flush the staging file.');
        }
    } finally {
        curl_close($curl);
        fclose($file);
    }
}

function asset_identity(array $asset, int $cap): bool
{
    return is_int($asset['bytes'] ?? null) && $asset['bytes'] > 0 && $asset['bytes'] <= $cap
        && is_string($asset['sha256'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/D', $asset['sha256']);
}

function verify_asset(string $path, array $asset): void
{
    clearstatcache(true, $path);
    if (filesize($path) !== $asset['bytes'] || !hash_equals($asset['sha256'], hash_file('sha256', $path))) {
        throw new DatasetTransferException('OpenASN asset size or checksum did not match its manifest.');
    }
}

function unpack_openasn(string $source, string $target, int $expectedBytes): void
{
    $input = fopen($source, 'rb');
    $output = fopen($target, 'wb');
    $inflater = inflate_init(ZLIB_ENCODING_GZIP);
    $bytes = 0;
    try {
        while (!feof($input)) {
            $chunk = fread($input, 4096);
            if ($chunk === '') {
                break;
            }
            $plain = @inflate_add($inflater, $chunk);
            if ($plain === false || ($bytes += strlen($plain)) > $expectedBytes
                || fwrite($output, $plain) !== strlen($plain)) {
                throw new RuntimeException('OpenASN gzip validation failed.');
            }
            if (inflate_get_status($inflater) === ZLIB_STREAM_END) {
                break;
            }
        }
        if (inflate_get_status($inflater) !== ZLIB_STREAM_END || inflate_get_read_len($inflater) !== filesize($source)
            || $bytes !== $expectedBytes || !fsync($output)) {
            throw new RuntimeException('OpenASN gzip stream is incomplete or contains trailing bytes.');
        }
    } finally {
        fclose($input);
        fclose($output);
    }
}

function stage_openasn(string $stage): array
{
    download_openasn('manifest.json', "$stage/manifest.json", 2 * 1024 * 1024);
    $manifest = json_decode(file_get_contents("$stage/manifest.json"), true, 32, JSON_THROW_ON_ERROR);
    $build = $manifest['build_id'] ?? '';
    if (!is_string($build) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $build)
        || ($manifest['edition'] ?? '') !== 'core' || !is_array($manifest['files'] ?? null)) {
        throw new RuntimeException('Unsupported OpenASN manifest.');
    }

    $files = [];
    foreach ($manifest['files'] as $entry) {
        $name = $entry['name'] ?? '';
        if ($name === SQLITE_EXPORT || $name === OPERATOR_EXPORT) {
            if (isset($files[$name]) || !asset_identity($entry, 128 * 1024 * 1024)) {
                throw new RuntimeException('Invalid OpenASN asset descriptor.');
            }
            $files[$name] = $entry;
        }
    }
    $sqlite = $files[SQLITE_EXPORT] ?? [];
    $export = $sqlite['export'] ?? [];
    $expanded = $export['uncompressed'] ?? [];
    $counts = $export['records_by_family'] ?? [];
    if (!isset($files[OPERATOR_EXPORT]) || ($export['format'] ?? '') !== 'sqlite'
        || ($export['content_encoding'] ?? '') !== 'gzip' || ($export['schema_version'] ?? null) !== 1
        || !is_int($export['schema_revision'] ?? null) || $export['schema_revision'] < 0
        || ($export['classification_profile'] ?? '') !== 'core-v1' || ($export['lookup_policy_version'] ?? null) !== 1
        || ($export['scope'] ?? '') !== 'tier_a' || ($export['tier_b_included'] ?? null) !== false
        || ($expanded['name'] ?? '') !== 'openasn.sqlite' || !asset_identity($expanded, 256 * 1024 * 1024)
        || !is_int($counts['ipv4'] ?? null) || !is_int($counts['ipv6'] ?? null) || min($counts['ipv4'], $counts['ipv6']) < 1
        || $counts['ipv4'] + $counts['ipv6'] !== ($sqlite['records'] ?? null)
        || !is_int($files[OPERATOR_EXPORT]['records'] ?? null) || $files[OPERATOR_EXPORT]['records'] < 1) {
        throw new RuntimeException('Unsupported OpenASN SQLite export contract.');
    }

    foreach ($files as $name => $file) {
        download_openasn($name, "$stage/$name", $file['bytes']);
        verify_asset("$stage/$name", $file);
    }
    unpack_openasn("$stage/" . SQLITE_EXPORT, "$stage/openasn.sqlite", $expanded['bytes']);
    verify_asset("$stage/openasn.sqlite", $expanded);
    validate_openasn_sqlite("$stage/openasn.sqlite", $build, $counts, $export['schema_revision']);
    import_operators("$stage/" . OPERATOR_EXPORT, "$stage/operators.sqlite", $files[OPERATOR_EXPORT]['records']);
    unlink("$stage/" . SQLITE_EXPORT);
    unlink("$stage/" . OPERATOR_EXPORT);
    return [$build, $expanded['sha256'], hash_file('sha256', "$stage/operators.sqlite")];
}

function validate_openasn_sqlite(string $file, string $build, array $counts, int $revision): void
{
    $db = readonly_sqlite($file);
    $meta = $db->query('SELECT k, v FROM meta')->fetchAll(PDO::FETCH_KEY_PAIR);
    $expected = [
        'schema_version' => '1', 'schema_revision' => (string) $revision, 'classification_profile' => 'core-v1',
        'lookup_policy_version' => '1', 'build_id' => $build, 'scope' => 'tier_a', 'edition' => 'core',
        'tier_b_included' => 'false', 'records_ipv4' => (string) $counts['ipv4'],
        'records_ipv6' => (string) $counts['ipv6'],
    ];
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() !== 1
        || array_intersect_key($meta, $expected) != $expected
        || $db->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok']) {
        throw new RuntimeException('OpenASN SQLite metadata or integrity check failed.');
    }
    foreach ([4, 6] as $family) {
        $columns = $db->query("PRAGMA table_info(v$family)")->fetchAll(PDO::FETCH_ASSOC);
        $columns = array_column($columns, null, 'name');
        $endpointType = $family === 4 ? 'INTEGER' : 'BLOB';
        if (($columns['start']['type'] ?? '') !== $endpointType || ($columns['end']['type'] ?? '') !== $endpointType
            || (int) ($columns['start']['pk'] ?? 0) !== 1
            || (int) $db->query("SELECT COUNT(*) FROM v$family")->fetchColumn() !== $counts["ipv$family"]) {
            throw new RuntimeException('OpenASN SQLite schema or row count did not match.');
        }
        $db->query("SELECT asn, as_org, category, network_role, core_verdict FROM v$family LIMIT 1");
    }
}

function import_operators(string $csv, string $target, int $expected): void
{
    $db = new PDO('sqlite:' . $target, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE operators (asn INTEGER PRIMARY KEY, country TEXT NOT NULL)');
    $db->beginTransaction();
    $insert = $db->prepare('INSERT INTO operators (asn, country) VALUES (?, ?)');
    $stream = fopen($csv, 'rb');
    $count = 0;
    $previous = -1;
    try {
        if (fgetcsv($stream, 0, ',', '"', '') !== ['asn', 'org', 'country', 'category', 'network_role', 'openasn_flags']) {
            throw new RuntimeException('Unsupported OpenASN ASN catalog.');
        }
        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            $asn = filter_var($row[0] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4294967295]]);
            if (count($row) !== 6 || $asn === false || $asn <= $previous || ++$count > $expected
                || ($row[2] !== '' && !country_code($row[2]))) {
                throw new RuntimeException('Invalid OpenASN ASN catalog record.');
            }
            $previous = $asn;
            if ($row[2] !== '') {
                $insert->execute([$asn, $row[2]]);
            }
        }
        if ($count !== $expected) {
            throw new RuntimeException('OpenASN ASN catalog row count did not match.');
        }
        $db->commit();
    } finally {
        fclose($stream);
    }
}

function install_country_file(array $config, string $stage): array
{
    $input = $config['country_database'];
    if ($input === '') {
        return ['', null];
    }
    $output = "$stage/country.mmdb";
    $size = @filesize($input);
    if (!$size || $size > 64 * 1024 * 1024 || !copy($input, $output) || filesize($output) !== $size) {
        throw new RuntimeException('Cannot copy the configured local country database.');
    }
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $reader = new MaxMind\Db\Reader($output);
    $meta = $reader->metadata();
    if (!in_array($meta->databaseType, ['GeoIP2-Country', 'GeoLite2-Country'], true)) {
        throw new RuntimeException('Use a GeoIP2 Country or GeoLite2 Country MMDB.');
    }
    $reader->get('8.8.8.8');
    $reader->get('2001:4860:4860::8888');
    $reader->close();
    return [hash_file('sha256', $output), $meta->buildEpoch];
}

function activate_network(PDO $db, string $dir, string $generation, string $build, ?int $countryBuild): void
{
    $lookup = new NetworkLookup("$dir/$generation");
    $db->beginTransaction();
    try {
        $db->query('SELECT singleton FROM network_dataset WHERE singleton = 1 FOR UPDATE')->closeCursor();
        $list = $db->prepare('SELECT id, ip FROM visitors WHERE id > ? ORDER BY id LIMIT 500');
        $refresh = $db->prepare('UPDATE visitors SET network_type = ?, asn = ?, as_name = ?, as_category = ?,
            network_role = ?, operator_country = ?, geo_country = ?, registered_country = ? WHERE id = ?');
        $after = '0';
        do {
            $list->execute([$after]);
            $batch = $list->fetchAll(PDO::FETCH_ASSOC);
            foreach ($batch as $visitor) {
                $after = $visitor['id'];
                $refresh->execute([...$lookup->lookup($visitor['ip']), $after]);
            }
        } while (count($batch) === 500);
        $set = $db->prepare('UPDATE network_dataset SET generation = ?, build_id = ?, country_build = ?,
            installed_at = UTC_TIMESTAMP() WHERE singleton = 1');
        $set->execute([$generation, $build, $countryBuild]);
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function update_network(PDO $db, array $config): string
{
    if (PHP_INT_SIZE < 8 || !extension_loaded('curl') || !extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('Network updates require 64-bit PHP with cURL and PDO SQLite.');
    }
    $dir = dataset_dir($config);
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
        throw new RuntimeException('Cannot create the private network-data directory.');
    }
    $lock = fopen("$dir/update.lock", 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('The network updater is busy or the directory is unwritable.');
    }

    $stage = "$dir/stage-" . bin2hex(random_bytes(16));
    try {
        if (!mkdir($stage, 0700)) {
            throw new RuntimeException('Cannot create the dataset staging directory.');
        }
        for ($attempt = 1; ; $attempt++) {
            try {
                [$build, $openasnHash, $countryCatalogHash] = stage_openasn($stage);
                break;
            } catch (DatasetTransferException $error) {
                if ($attempt === 3) {
                    throw $error;
                }
                sleep($attempt === 1 ? 2 : 5);
            }
        }
        [$geoHash, $countryBuild] = install_country_file($config, $stage);
        $generation = hash('sha256', "$build:$openasnHash:$countryCatalogHash:$geoHash");
        if (is_dir("$dir/$generation")) {
            $expectedFiles = ['openasn.sqlite' => $openasnHash, 'operators.sqlite' => $countryCatalogHash];
            if ($geoHash !== '') {
                $expectedFiles['country.mmdb'] = $geoHash;
            }
            foreach ($expectedFiles as $name => $hash) {
                $existing = "$dir/$generation/$name";
                if (!is_file($existing) || !hash_equals($hash, hash_file('sha256', $existing))) {
                    throw new RuntimeException('A retained network generation failed its checksum.');
                }
            }
        } elseif (!rename($stage, "$dir/$generation")) {
            throw new RuntimeException('Cannot finalize the verified network generation.');
        }
        // This transaction both changes the generation pointer and refreshes visitor rows.
        activate_network($db, $dir, $generation, $build, $countryBuild);
        return $build;
    } finally {
        if (is_dir($stage)) {
            foreach (glob("$stage/*") ?: [] as $file) {
                unlink($file);
            }
            rmdir($stage);
        }
        fclose($lock);
    }
}
