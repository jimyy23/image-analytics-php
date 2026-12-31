<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;

function upload_path(array $config, string $id): string
{
    if (!preg_match('/\A[0-9a-f]{32}\z/D', $id)) {
        throw new RuntimeException('Invalid image storage ID.');
    }
    return rtrim($config['upload_dir'], '/') . '/' . $id . '.image';
}

function store_bytes(string $path, string $data): void
{
    $directory = dirname($path);
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create the private uploads directory.');
    }
    $temp = $directory . '/.upload-' . bin2hex(random_bytes(16));
    $file = fopen($temp, 'xb');
    if (!$file) {
        throw new RuntimeException('Cannot stage the uploaded image.');
    }
    try {
        if (!chmod($temp, 0600) || fwrite($file, $data) !== strlen($data) || !fsync($file)) {
            throw new RuntimeException('Cannot write the uploaded image.');
        }
        fclose($file);
        // Publish an already complete file without overwriting a pre-existing destination.
        if (!link($temp, $path)) {
            throw new RuntimeException('Cannot publish the uploaded image.');
        }
    } finally {
        if (is_resource($file)) {
            fclose($file);
        }
        unlink($temp);
    }
}

function delete_image(PDO $db, array $config, string $id): bool
{
    $delete = $db->prepare('DELETE FROM images WHERE id = ?');
    $delete->execute([$id]);
    if ($delete->rowCount() !== 1) {
        return true;
    }
    $path = upload_path($config, $id);
    return !file_exists($path) || @unlink($path);
}
