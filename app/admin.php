<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;

header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');
header('Permissions-Policy: publickey-credentials-create=(self), publickey-credentials-get=(self)');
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
if ($path === "$admin/preview") {
    if (!$authenticated || $method !== 'GET') {
        stop(403);
    }
    session_write_close();
    $find = $db->prepare('SELECT mime, data FROM images WHERE id = ?');
    $find->execute([image_id($_GET['id'] ?? null)]);
    $preview = $find->fetch(PDO::FETCH_ASSOC);
    if (!$preview) {
        stop(403);
    }
    send_image($preview, $method);
}

$errorMessage = '';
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
                $id = upload_image($db, $_FILES['image'] ?? [], $_POST['title'] ?? '');
                header('Location: ' . $admin . '?image=' . $id, true, 303);
                exit;
            } catch (DomainException $error) {
                $errorMessage = $error->getMessage();
                http_response_code(422);
            }
            break;
        case 'delete':
            $delete = $db->prepare('DELETE FROM images WHERE id = ?');
            $delete->execute([image_id($_POST['image'] ?? null)]);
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
$filter = null;
$older = null;
$before = $_GET['before'] ?? '';
if ($authenticated) {
    if (isset($_GET['image'])) {
        $selected = image_id($_GET['image']);
        $find = $db->prepare('SELECT id, name, mime, created_at FROM images WHERE id = ?');
        $find->execute([$selected]);
        $image = $find->fetch(PDO::FETCH_ASSOC);
        if (!$image) {
            stop(403);
        }

        $query = 'SELECT id, requested_at, source, ip, user_agent, referrer FROM image_requests WHERE image_id = ?';
        $parameters = [$selected];
        if (array_key_exists('source', $_GET)) {
            if (!is_string($_GET['source'])) {
                stop(403);
            }
            $filter = text_value($_GET['source'], 120);
            $query .= ' AND source = ?';
            $parameters[] = $filter;
        }
        if ($before !== '') {
            if (!is_string($before) || !preg_match('/\A[1-9][0-9]{0,18}\z/D', $before)) {
                stop(403);
            }
            $query .= ' AND id < ?';
            $parameters[] = $before;
        }
        $logs = $db->prepare($query . ' ORDER BY id DESC LIMIT 101');
        $logs->execute($parameters);
        $requests = $logs->fetchAll(PDO::FETCH_ASSOC);
        if (count($requests) > 100) {
            array_pop($requests);
            $older = $admin . '?' . http_build_query(
                ['image' => $selected, 'source' => $filter, 'before' => end($requests)['id']], '', '&', PHP_QUERY_RFC3986
            );
        }
    } else {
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
