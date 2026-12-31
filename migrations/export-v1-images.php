<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

define('IMAGE_ANALYTICS', true);
require dirname(__DIR__) . '/app/http.php';
require dirname(__DIR__) . '/app/storage.php';
$config = require dirname(__DIR__) . '/config.php';

try {
    $db = database($config);
    $find = $db->prepare('SELECT id, data FROM images WHERE id > ? ORDER BY id LIMIT 1');
    $id = '';
    $count = 0;
    for (;;) {
        $find->execute([$id]);
        $image = $find->fetch(PDO::FETCH_ASSOC);
        $find->closeCursor();
        if (!$image) {
            break;
        }
        $id = $image['id'];
        $path = upload_path($config, $id);
        if (!file_exists($path) && !is_link($path)) {
            store_bytes($path, $image['data']);
        }
        if (!is_file($path) || is_link($path) || hash_file('sha256', $path) !== hash('sha256', $image['data'])) {
            throw new RuntimeException("Existing file for $id does not match the database blob.");
        }
        $count++;
    }
    fwrite(STDOUT, "Verified $count image files against their v1 database blobs. The database was unchanged.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Image export failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
