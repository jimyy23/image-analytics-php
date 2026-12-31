<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;

function client_ip(bool $cloudflare): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    // Apache's connection address bypasses mod_remoteip and user-supplied forwarded headers.
    $peer = $_SERVER['REDIRECT_APP_PEER'] ?? $_SERVER['APP_PEER'] ?? '';
    $direct = filter_var($peer, FILTER_VALIDATE_IP) ?: (filter_var($remote, FILTER_VALIDATE_IP) ?: '');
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

function serve_image(PDO $db, string $id, string $method, bool $cloudflare): never
{
    $db->beginTransaction();
    $find = $db->prepare('SELECT mime, data FROM images WHERE id = ? LOCK IN SHARE MODE');
    $find->execute([$id]);
    $image = $find->fetch(PDO::FETCH_ASSOC);
    $find->closeCursor();
    if (!$image) {
        $db->rollBack();
        stop(403);
    }
    $log = $db->prepare('INSERT INTO image_requests (image_id, source, ip, user_agent, referrer) VALUES (?, ?, ?, ?, ?)');
    $log->execute([
        $id,
        text_value($_GET['utm_source'] ?? '', 120),
        client_ip($cloudflare),
        text_value($_SERVER['HTTP_USER_AGENT'] ?? '', 512),
        text_value($_SERVER['HTTP_REFERER'] ?? '', 2048),
    ]);
    $db->commit();
    send_image($image, $method);
}

function send_image(array $image, string $method): never
{
    if (!in_array($image['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
        stop(500);
    }
    header('Content-Type: ' . $image['mime']);
    header('Content-Disposition: inline');
    header('Content-Length: ' . strlen($image['data']));
    if ($method === 'GET') {
        echo $image['data'];
    }
    exit;
}

function upload_image(PDO $db, array $file, mixed $title): string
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
    $insert = $db->prepare('INSERT INTO images (id, name, mime, data) VALUES (?, ?, ?, ?)');
    $insert->execute([$id, $name === '' ? 'Untitled image' : $name, $mime, $data]);
    return $id;
}
