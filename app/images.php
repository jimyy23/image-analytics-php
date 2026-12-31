<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;
require_once __DIR__ . '/storage.php';

function client_ip(bool $cloudflare, string $traefikService = ''): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    $peer = $_SERVER['REDIRECT_APP_PEER'] ?? $_SERVER['APP_PEER'] ?? '';
    $direct = filter_var($peer, FILTER_VALIDATE_IP) ?: (filter_var($remote, FILTER_VALIDATE_IP) ?: '');
    if (is_traefik_peer($traefikService, $peer)) {
        // Traefik appends its connection peer as the final XFF entry.
        // Earlier entries may come from the client and are never trusted.
        $chain = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        $last = strrpos($chain, ',');
        $peer = trim($last === false ? $chain : substr($chain, $last + 1));
        $direct = filter_var($peer, FILTER_VALIDATE_IP) ?: '';
    }
    $forwarded = filter_var($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '', FILTER_VALIDATE_IP);
    if (!$cloudflare || !$forwarded || !filter_var($peer, FILTER_VALIDATE_IP)) {
        return $direct;
    }

    $address = inet_pton($peer);
    foreach (file(__DIR__ . '/cloudflare-cidrs.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $cidr) {
        [$network, $bits] = explode('/', $cidr);
        $network = inet_pton($network);
        if (strlen($address) !== strlen($network)) {
            continue;
        }
        $bytes = intdiv((int) $bits, 8);
        $remainder = (int) $bits % 8;
        if (substr($address, 0, $bytes) !== substr($network, 0, $bytes)) {
            continue;
        }
        if ($remainder === 0 || ((ord($address[$bytes]) ^ ord($network[$bytes])) >> (8 - $remainder)) === 0) {
            return $forwarded;
        }
    }
    return $direct;
}

function serve_image(PDO $db, string $id, string $method, string $source, array $config): never
{
    $db->beginTransaction();
    $find = $db->prepare('SELECT mime FROM images WHERE id = ? LOCK IN SHARE MODE');
    $find->execute([$id]);
    $image = $find->fetch(PDO::FETCH_ASSOC);
    $find->closeCursor();
    if (!$image) {
        $db->rollBack();
        stop(403);
    }
    [$required, $allowed] = image_source_settings($db, $id);
    if ($source === '' ? $required : !in_array($source, $allowed, true)) {
        $db->rollBack();
        stop(403);
    }
    $file = open_image($config, $id);
    $ip = packed_ip(client_ip($config['cloudflare'], $config['traefik_service'] ?? ''));
    if ($ip !== false) {
        track_visitor($db, $id, $source, $ip, $config);
    }
    $db->commit();
    send_image($image['mime'], $file, $method);
}

function open_image(array $config, string $id)
{
    $path = upload_path($config, $id);
    $file = !is_link($path) ? @fopen($path, 'rb') : false;
    if (!$file || (fstat($file)['mode'] & 0170000) !== 0100000) {
        throw new RuntimeException('Private image file is missing or invalid.');
    }
    return $file;
}

function send_image(string $mime, $file, string $method): never
{
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        stop(500);
    }
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline');
    header('Content-Length: ' . fstat($file)['size']);
    if ($method === 'GET') {
        fpassthru($file);
    }
    fclose($file);
    exit;
}

function upload_image(PDO $db, array $config, array $file, mixed $title): string
{
    $limit = 5 * 1024 * 1024;
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
        || !is_uploaded_file($file['tmp_name']) || $file['size'] < 1 || $file['size'] > $limit) {
        throw new DomainException('Choose an image up to 5 MiB.');
    }

    $tmp = $file['tmp_name'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        throw new DomainException('Choose a JPEG, PNG or WebP image.');
    }

    $size = @getimagesize($tmp);
    if (!$size || $size['mime'] !== $mime || $size[0] < 1 || $size[1] < 1
        || $size[0] > 6000 || $size[1] > 6000 || $size[0] * $size[1] > 12_000_000) {
        throw new DomainException('Use an image up to 6,000 pixels per side and 12 megapixels.');
    }

    $bitmap = @imagecreatefromstring(file_get_contents($tmp));
    if ($bitmap === false) {
        throw new DomainException('The image could not be decoded.');
    }

    // Encode only decoded pixels to strip application data, trailing bytes and metadata.
    imagesavealpha($bitmap, true);
    ob_start();
    try {
        $encoded = match ($mime) {
            'image/jpeg' => imagejpeg($bitmap, null, 90),
            'image/png' => imagepng($bitmap),
            'image/webp' => imagewebp($bitmap, null, 90),
        };
        $data = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    if (!$encoded || !$data || strlen($data) > $limit) {
        throw new DomainException('The processed image exceeds 5 MiB or could not be saved.');
    }

    $id = bin2hex(random_bytes(16));
    $name = text_value($title, 180) ?: text_value($file['name'] ?? '', 180);
    $path = upload_path($config, $id);
    store_bytes($path, $data);
    try {
        $insert = $db->prepare('INSERT INTO images (id, name, mime) VALUES (?, ?, ?)');
        $insert->execute([$id, $name === '' ? 'Untitled image' : $name, $mime]);
    } catch (PDOException $error) {
        // On a dropped connection the commit outcome may be unknown. Keep the
        // private file for recovery rather than possibly removing a live image.
        $sqlState = (string) $error->getCode();
        $driverCode = (int) ($error->errorInfo[1] ?? 0);
        if ($driverCode && !in_array($driverCode, [2006, 2013, 2055], true) && !str_starts_with($sqlState, '08')) {
            @unlink($path);
        }
        throw $error;
    }
    return $id;
}
