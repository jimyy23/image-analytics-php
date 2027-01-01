<?php
declare(strict_types=1);

// Command line only: refreshes the GeoLite databases and fills missing visitor results.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
define('IMAGE_ANALYTICS', true);
require __DIR__ . '/http.php';
require __DIR__ . '/visitors.php';
require __DIR__ . '/maxmind.php';

try {
    $config = require dirname(__DIR__) . '/config.php';
    $errors = maxmind_update($config);
    foreach ($errors as $error) {
        fwrite(STDERR, "Image Analytics MaxMind: $error\n");
    }
    $readers = maxmind_readers($config);
    if ($readers) {
        $db = database($config);
        maxmind_backfill($db, $readers);
        $builds = array_map(static fn ($reader): string => gmdate('Y-m-d', $reader->metadata()->buildEpoch), $readers);
        echo 'Image Analytics MaxMind: ', json_encode(['builds' => $builds] + maxmind_counts($db)), "\n";
    }
    exit($errors ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Image Analytics MaxMind run failed: ' . get_class($error) . "\n");
    exit(1);
}
