<?php
declare(strict_types=1);

define('IMAGE_ANALYTICS', true);
ini_set('display_errors', '0');
$private = dirname(__DIR__) . '/image-analytics-private';
require $private . '/app/http.php';
no_cache();

try {
    $config = require $private . '/config.php';
    [$path, $query] = array_pad(explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2), 2, '');
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $admin = $config['admin_path'];
    $origin = $config['origin'];
    if (!preg_match('~\A/[a-zA-Z0-9_-]{1,64}\z~D', $admin) || $admin === '/i'
        || !preg_match('~\Ahttps://([a-z0-9]+(?:[a-z0-9.-]*[a-z0-9])?)(?::([1-9][0-9]{0,4}))?\z~D', $origin, $parts)
            && !preg_match('~\Ahttp://(localhost)(?::([1-9][0-9]{0,4}))?\z~D', $origin, $parts)) {
        throw new RuntimeException('Invalid app origin or admin path');
    }
    $rpId = $parts[1];
    $host = substr($origin, strpos($origin, '://') + 3);
    $aliases = $config['image_origins'] ?? explode(',', getenv('APP_IMAGE_ORIGINS') ?: '');
    $imageOrigins = [$origin];
    foreach ($aliases as $alias) {
        $alias = trim($alias);
        if ($alias === '') {
            continue;
        }
        if (!preg_match('~\Ahttps://[a-z0-9.-]+\z~D', $alias)
            || !filter_var(substr($alias, 8), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || str_ends_with($alias, '.') || !str_contains($alias, '.')) {
            throw new RuntimeException('Invalid HTTPS image origin');
        }
        $imageOrigins[] = $alias;
    }
    $imageOrigins = array_values(array_unique($imageOrigins));
    $requestHost = strtolower($_SERVER['HTTP_HOST'] ?? '');
    $backendHost = $config['traefik_backend_host'] ?? '';
    $trustedBackend = $backendHost !== '' && is_traefik_peer($config['traefik_service'] ?? '', connection_peer());
    $aliasBackend = ($_SERVER['APP_ALIAS_ROUTE'] ?? '') === '1';
    if ($aliasBackend) {
        // The dedicated listener is only reachable through a verified Traefik task.
        if (!$trustedBackend || $requestHost !== $backendHost . ':8080' || count($imageOrigins) < 2) {
            stop(403);
        }
        $isAlias = true;
    } elseif ($requestHost === $host || ($trustedBackend && in_array($requestHost, [$backendHost, $backendHost . ':80'], true))) {
        $isAlias = false;
    } elseif (in_array('https://' . $requestHost, array_slice($imageOrigins, 1), true)) {
        $isAlias = true;
    } else {
        stop(403);
    }
    $https = str_starts_with($origin, 'https://');
    if ($https && !in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true)
        && !$config['trusted_tls_proxy']) {
        stop(403);
    }

    if (preg_match('~\A/i/([a-f0-9]{32})\z~D', $path, $image)) {
        if ($method !== 'GET' && $method !== 'HEAD') {
            stop(403);
        }
        require $private . '/app/images.php';
        require $private . '/app/visitors.php';
        $source = requested_source($query);
        serve_image(database($config), $image[1], $method, $source, $config);
    }

    if ($isAlias) {
        if ($method !== 'GET' || $path !== $admin) {
            stop(403);
        }
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $origin . $admin, true, 303);
        exit;
    }

    if (!in_array($path, [$admin, "$admin/passkey", "$admin/app.css", "$admin/app.js", "$admin/preview"], true)) {
        stop(403);
    }
    if ($method === 'GET' && ($path === "$admin/app.css" || $path === "$admin/app.js")) {
        header('Content-Type: ' . ($path === "$admin/app.css" ? 'text/css' : 'text/javascript') . '; charset=UTF-8');
        readfile($private . '/app/' . basename($path));
        exit;
    }

    require $private . '/app/admin.php';
} catch (Throwable $error) {
    // Keep configuration, request data and database values out of client output and error logs.
    error_log(sprintf('Image Analytics %s in %s:%d', get_class($error), basename($error->getFile()), $error->getLine()));
    stop(500);
}
