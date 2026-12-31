<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;

function tiff_orientation(string $tiff): int
{
    if (str_starts_with($tiff, "Exif\0\0")) {
        $tiff = substr($tiff, 6);
    }
    $order = substr($tiff, 0, 2);
    if (!in_array($order, ['II', 'MM'], true) || strlen($tiff) < 8) {
        throw new DomainException('The image has invalid orientation metadata.');
    }
    $short = $order === 'II' ? 'v' : 'n';
    $long = $order === 'II' ? 'V' : 'N';
    $offset = unpack($long, $tiff, 4)[1];
    if (unpack($short, $tiff, 2)[1] !== 42 || $offset < 8 || $offset > strlen($tiff) - 2) {
        throw new DomainException('The image has invalid orientation metadata.');
    }
    $count = unpack($short, $tiff, $offset)[1];
    $start = $offset + 2;
    if ($count > intdiv(strlen($tiff) - $start, 12)) {
        throw new DomainException('The image has invalid orientation metadata.');
    }
    for ($i = 0; $i < $count; $i++) {
        $entry = $start + 12 * $i;
        if (unpack($short, $tiff, $entry)[1] !== 274) {
            continue;
        }
        $value = unpack($short, $tiff, $entry + 8)[1];
        if (unpack($short, $tiff, $entry + 2)[1] !== 3 || unpack($long, $tiff, $entry + 4)[1] !== 1
            || $value < 1 || $value > 8) {
            throw new DomainException('The image has invalid orientation metadata.');
        }
        return $value;
    }
    return 1;
}

function embedded_orientation(string $bytes, string $mime): int
{
    $size = strlen($bytes);
    if ($mime === 'image/jpeg') {
        $offset = 2;
        while ($offset < $size && $bytes[$offset] === "\xff") {
            while ($offset < $size && $bytes[$offset] === "\xff") {
                $offset++;
            }
            if ($offset >= $size - 2 || in_array(ord($bytes[$offset]), [0xda, 0xd9], true)) {
                break;
            }
            $kind = ord($bytes[$offset++]);
            $length = unpack('n', $bytes, $offset)[1];
            if ($length < 2 || $length > $size - $offset) {
                break;
            }
            if ($kind === 0xe1 && substr($bytes, $offset + 2, 6) === "Exif\0\0") {
                return tiff_orientation(substr($bytes, $offset + 2, $length - 2));
            }
            $offset += $length;
        }
        return 1;
    }
    $png = $mime === 'image/png';
    $end = $png ? $size : min($size, 8 + unpack('V', $bytes, 4)[1]);
    for ($offset = $png ? 8 : 12; $offset + ($png ? 12 : 8) <= $end;) {
        $kind = substr($bytes, $offset + ($png ? 4 : 0), 4);
        $length = unpack($png ? 'N' : 'V', $bytes, $offset + ($png ? 0 : 4))[1];
        $next = $offset + 8 + $length + ($png ? 4 : $length % 2);
        if ($next > $end || $kind === 'IEND') {
            break;
        }
        if ($kind === ($png ? 'eXIf' : 'EXIF')) {
            return tiff_orientation(substr($bytes, $offset + 8, $length));
        }
        $offset = $next;
    }
    return 1;
}

function pixel_only_png(GdImage $image): string
{
    if (!imageistruecolor($image) && !imagepalettetotruecolor($image)) {
        throw new DomainException('The image could not be converted to RGB.');
    }
    imagealphablending($image, false);
    imagesavealpha($image, true);
    $width = imagesx($image);
    $height = imagesy($image);
    $transparent = imagecolortransparent($image);
    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $pixel = imagecolorat($image, $x, $y);
            if ($pixel === $transparent || ($pixel & 0x7f000000) === 0x7f000000) {
                imagesetpixel($image, $x, $y, 0x7f000000);
            }
        }
    }
    ob_start();
    try {
        $ok = imagepng($image);
        $encoded = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    if (!$ok || !is_string($encoded) || !str_starts_with($encoded, "\x89PNG\r\n\x1a\n")) {
        throw new DomainException('Could not encode a clean PNG.');
    }

    $clean = substr($encoded, 0, 8);
    $size = strlen($encoded);
    for ($offset = 8; $offset + 12 <= $size;) {
        $length = unpack('N', $encoded, $offset)[1];
        $kind = substr($encoded, $offset + 4, 4);
        $next = $offset + 12 + $length;
        if ($next > $size) {
            break;
        }
        if (in_array($kind, ['IHDR', 'IDAT', 'IEND'], true)) {
            $clean .= substr($encoded, $offset, $next - $offset);
        } elseif (!ctype_lower($kind[0])) {
            throw new DomainException('Unexpected critical PNG chunk.');
        }
        if ($kind === 'IEND' && $length === 0 && $next === $size) {
            return $clean;
        }
        $offset = $next;
    }
    throw new DomainException('Could not validate the clean PNG.');
}

function sanitize_image(string $bytes, string $mime): string
{
    $orientation = embedded_orientation($bytes, $mime);
    $image = @imagecreatefromstring($bytes);
    if ($image === false) {
        throw new DomainException('The image could not be decoded.');
    }
    if (!imageistruecolor($image) && !imagepalettetotruecolor($image)) {
        throw new DomainException('The image could not be converted to RGB.');
    }
    imagealphablending($image, false);
    imagesavealpha($image, true);
    if (in_array($orientation, [2, 4, 5, 7], true)
        && !imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL)) {
        throw new DomainException('The image could not be oriented.');
    }
    $degrees = match ($orientation) {3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0};
    if ($degrees !== 0) {
        $image = imagerotate($image, $degrees, 0x7f000000);
        if ($image === false) {
            throw new DomainException('The image could not be oriented.');
        }
    }
    return pixel_only_png($image);
}
