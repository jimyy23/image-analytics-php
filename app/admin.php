<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;

header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; media-src blob:; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');
header('Permissions-Policy: publickey-credentials-create=(self), publickey-credentials-get=(self), display-capture=(self)');
if ($https) {
    header('Strict-Transport-Security: max-age=31536000');
}
if ($method !== 'GET' && $method !== 'POST') {
    stop(403);
}
if ($method === 'POST' && ($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
    stop(403);
}

session_name($https ? '__Host-image_analytics' : 'image_analytics_local');
session_cache_limiter('');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $https,
    'httponly' => true,
    'samesite' => 'Strict',
]);
if (!session_start(['use_strict_mode' => 1, 'use_only_cookies' => 1, 'use_trans_sid' => 0])) {
    stop(500);
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

if ($method === 'POST') {
    $csrf = $path === "$admin/passkey" ? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '') : ($_POST['csrf'] ?? '');
    if (!is_string($csrf) || !hash_equals($_SESSION['csrf'], $csrf)) {
        stop(403);
    }
}

$db = database($config);
$generation = $db->query('SELECT generation FROM admin_passkey WHERE singleton = 1')->fetchColumn() ?: null;
$now = time();
$authenticated = $generation !== null && ($_SESSION['generation'] ?? '') === $generation
    && $now - ($_SESSION['active'] ?? 0) < 1_800
    && $now - ($_SESSION['signed_in'] ?? 0) < 28_800;
if ($authenticated) {
    $_SESSION['active'] = $now;
} elseif (isset($_SESSION['generation'])) {
    session_regenerate_id(true) || stop(500);
    $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
}

if ($path === "$admin/passkey") {
    if ($method !== 'POST' || $authenticated
        || strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
        stop(403);
    }
    require __DIR__ . '/passkeys.php';
    handle_passkey($db, $config, $rpId, $generation);
}

require __DIR__ . '/images.php';
require __DIR__ . '/visitors.php';
require __DIR__ . '/network.php';
require __DIR__ . '/maxmind.php';
require __DIR__ . '/analytics.php';
if ($path === "$admin/preview") {
    if (!$authenticated || $method !== 'GET') {
        stop(403);
    }
    session_write_close();
    $id = image_id($_GET['id'] ?? null);
    $db->beginTransaction();
    $find = $db->prepare('SELECT mime FROM images WHERE id = ? LOCK IN SHARE MODE');
    $find->execute([$id]);
    $preview = $find->fetch(PDO::FETCH_ASSOC);
    if (!$preview) {
        stop(403);
    }
    $file = open_image($config, $id);
    $db->commit();
    send_image($preview['mime'], $file, $method);
}

$errorMessage = '';
$notice = $_SESSION['notice'] ?? '';
unset($_SESSION['notice']);
if ($method === 'POST') {
    if (!$authenticated || $path !== $admin) {
        stop(403);
    }
    switch ($_POST['action'] ?? '') {
        case 'logout':
            $_SESSION = [];
            session_destroy();
            setcookie(session_name(), '', [
                'expires' => 1, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict',
            ]);
            header('Location: ' . $admin, true, 303);
            exit;
        case 'upload':
            try {
                $id = upload_image($db, $config, $_FILES['image'] ?? [], $_POST['title'] ?? '');
                header('Location: ' . $admin . '?image=' . $id, true, 303);
                exit;
            } catch (DomainException $error) {
                $errorMessage = $error->getMessage();
                http_response_code(422);
            }
            break;
        case 'sources':
            $id = image_id($_POST['image'] ?? null);
            try {
                save_image_sources($db, $id, $_POST['sources'] ?? null, ($_POST['require_source'] ?? '') === '1');
                $_SESSION['notice'] = 'Source settings saved.';
                header('Location: ' . $admin . '?image=' . $id, true, 303);
                exit;
            } catch (DomainException $error) {
                $errorMessage = $error->getMessage();
                $_GET['image'] = $id;
                http_response_code(422);
            }
            break;
        case 'update_network':
            require __DIR__ . '/update-network.php';
            session_write_close();
            ignore_user_abort(true);
            set_time_limit(360);
            try {
                update_network($db, $config);
            } catch (Throwable $error) {
                $errorMessage = get_class($error) === RuntimeException::class || $error instanceof DatasetTransferException
                    ? $error->getMessage() : 'Network update failed. The previous data remains active.';
                unset($_GET['image']);
                http_response_code(503);
                error_log('Image Analytics network update failed: ' . get_class($error) . ':' . $error->getLine());
            }
            if ($errorMessage === '') {
                header('Location: ' . $admin . '?network=1#network-data', true, 303);
                exit;
            }
            break;
        case 'update_maxmind':
            session_write_close();
            ignore_user_abort(true);
            set_time_limit(420);
            $started = time();
            $problems = maxmind_update($config);
            $complete = maxmind_backfill($db, maxmind_readers($config), $started + 240);
            session_start();
            $_SESSION['notice'] = $problems ? implode(' ', $problems)
                : ($complete ? 'MaxMind data is up to date.' : 'Databases updated. Run the update again to finish older visitors.');
            session_write_close();
            header('Location: ' . $admin . '?network=1#network-data', true, 303);
            exit;
        case 'delete':
            if (!delete_image($db, $config, image_id($_POST['image'] ?? null))) {
                $_SESSION['notice'] = 'The image was removed from the site. Its private file could not be deleted.';
            }
            header('Location: ' . $admin, true, 303);
            exit;
        default:
            stop(403);
    }
}

$csrf = $_SESSION['csrf'];
session_write_close();
$image = null;
$requests = [];
$images = [];
$global = $authenticated && ($_GET['view'] ?? '') === 'search';

if ($authenticated) {
    if ($global) {
        $selected = ($_GET['image'] ?? '') === '' ? '' : image_id($_GET['image']);
        $allowedSources = [];
        $filters = analytics_filters();
        $imageOptions = $db->query('SELECT id, name FROM images ORDER BY name, id')->fetchAll(PDO::FETCH_ASSOC);
        [$requests, $distinct, $previous, $next] = analytics($db, $selected, $filters, $admin, true);
    } elseif (isset($_GET['image'])) {
        $selected = image_id($_GET['image']);
        $find = $db->prepare('SELECT id, name, mime, created_at FROM images WHERE id = ?');
        $find->execute([$selected]);
        $image = $find->fetch(PDO::FETCH_ASSOC);
        if (!$image) {
            stop(403);
        }

        [$sourceRequired, $allowedSources] = image_source_settings($db, $selected);
        $filters = analytics_filters();
        [$requests, $distinct, $previous, $next] = analytics($db, $selected, $filters, $admin);
    } else {
        $datasetStatus = $db->query('SELECT build_id, country_build, installed_at FROM network_dataset WHERE singleton = 1')
            ->fetch(PDO::FETCH_ASSOC);
        $maxmindConfigured = maxmind_credentials($config) !== null;
        $maxmindState = maxmind_state($config);
        $maxmindBuilds = array_map(static fn ($reader): string => gmdate('Y-m-d', $reader->metadata()->buildEpoch), maxmind_readers($config));
        $globalVisitors = (int) $db->query('SELECT COUNT(DISTINCT visitor_id) FROM visitor_images')->fetchColumn();
        $page = filter_var($_GET['page'] ?? '1', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1_000_000]]);
        if ($page === false) {
            stop(403);
        }
        $list = $db->prepare('SELECT id, name, created_at FROM images ORDER BY created_at DESC, id DESC LIMIT 25 OFFSET ?');
        $list->bindValue(1, ($page - 1) * 24, PDO::PARAM_INT);
        $list->execute();
        $images = $list->fetchAll(PDO::FETCH_ASSOC);
        $moreImages = count($images) > 24;
        if ($moreImages) {
            array_pop($images);
        }
    }
}

header('Content-Type: text/html; charset=UTF-8');
require __DIR__ . '/view.php';
