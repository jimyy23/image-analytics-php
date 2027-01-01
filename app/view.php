<?php defined('IMAGE_ANALYTICS') || exit; ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Image Analytics</title>
    <link rel="stylesheet" href="<?= escape($admin) ?>/app.css">
    <script defer src="<?= escape($admin) ?>/app.js"></script>
</head>
<body>
<header class="top"><div class="wrap bar">
    <a class="brand" href="<?= escape($admin) ?>">Image Analytics</a>
    <?php if ($authenticated): ?>
        <nav class="actions" aria-label="Admin">
            <a href="<?= escape($admin) ?>" <?= !$global && !$image ? 'aria-current="page"' : '' ?>>Images</a>
            <a href="<?= escape($admin) ?>?view=search" <?= $global ? 'aria-current="page"' : '' ?>>Visitor search</a>
        </nav>
        <form method="post" action="<?= escape($admin) ?>">
            <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
            <button class="outline" name="action" value="logout">Sign out</button>
        </form>
    <?php endif ?>
</div></header>
<main class="wrap">
<?php if ($notice): ?><p class="notice" role="status"><?= escape($notice) ?></p><?php endif ?>
<?php if (!$authenticated): ?>
    <section class="card auth">
        <?php if ($generation === null && !preg_match('/\A[0-9a-f]{64}\z/D', $config['setup_hash'])): ?>
            <h1>Setup disabled</h1>
            <p>Set the setup token hash in the server configuration to enroll your passkey.</p>
        <?php else: ?>
            <h1><?= $generation === null ? 'Set up your passkey' : 'Sign in' ?></h1>
            <p><?= $generation === null ? 'Enter the one-time setup token and create your administrator passkey.' : 'Use your administrator passkey to continue.' ?></p>
            <form id="passkey" data-endpoint="<?= escape($admin) ?>/passkey" data-csrf="<?= escape($csrf) ?>">
                <?php if ($generation === null): ?>
                    <label for="token">Setup token</label>
                    <input id="token" type="password" required pattern="[0-9a-f]{64}" autocomplete="off" spellcheck="false">
                <?php endif ?>
                <button><?= $generation === null ? 'Create passkey' : 'Sign in with passkey' ?></button>
                <p id="passkey-status" role="status"></p>
            </form>
        <?php endif ?>
    </section>
<?php elseif ($global): ?>
    <h1>Visitor search</h1>
    <?php require __DIR__ . '/visitor-results.php'; ?>
<?php elseif (!$image): ?>
    <div class="list-heading"><h1>Images</h1><p class="muted"><?= number_format($globalVisitors) ?> distinct visitors across images</p></div>
    <details id="network-data" class="card dataset" <?= isset($_GET['network']) || ($_POST['action'] ?? '') === 'update_network' ? 'open' : '' ?>>
        <summary>Network data</summary>
        <p><?php if ($datasetStatus['build_id']): ?>
            OpenASN build <strong><?= escape($datasetStatus['build_id']) ?></strong> · refreshed <?= escape($datasetStatus['installed_at']) ?> UTC.
        <?php else: ?>No OpenASN build installed.<?php endif ?></p>
        <p class="hint"><?php if ($datasetStatus['country_build']): ?>
            Local country database dated <?= escape(gmdate('Y-m-d', (int) $datasetStatus['country_build'])) ?>.
        <?php else: ?>No local IP country database installed. Operator countries may still be available from OpenASN.<?php endif ?></p>
        <form method="post" action="<?= escape($admin) ?>">
            <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
            <button class="outline" name="action" value="update_network">Fetch latest OpenASN and refresh visitors</button>
        </form>
        <?php if (($_POST['action'] ?? '') === 'update_network' && $errorMessage): ?>
            <p class="error" role="alert"><?= escape($errorMessage) ?></p>
        <?php endif ?>
        <?php if ($maxmindConfigured || $maxmindBuilds): ?>
            <?php foreach (MAXMIND_EDITIONS as $kind => $edition): ?>
                <p class="hint"><?= $edition ?> · <?= isset($maxmindBuilds[$kind]) ? 'built ' . escape($maxmindBuilds[$kind]) : 'not installed' ?><?php
                    $state = $maxmindState[$edition] ?? []; ?><?= isset($state['checked_at']) ? ' · checked ' . escape(gmdate('Y-m-d H:i', (int) $state['checked_at'])) . ' UTC' : '' ?><?= isset($state['error']) ? ' · ' . escape((string) $state['error']) : '' ?></p>
            <?php endforeach ?>
            <form method="post" action="<?= escape($admin) ?>">
                <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
                <button class="outline" name="action" value="update_maxmind">Update MaxMind GeoLite</button>
            </form>
            <p class="hint">This product includes GeoLite Data created by MaxMind, available from https://www.maxmind.com.</p>
        <?php endif ?>
    </details>
    <section class="card">
        <h2>Upload an image</h2>
        <form class="upload" method="post" action="<?= escape($admin) ?>" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
            <div><label for="title">Title <span class="muted">(optional)</span></label>
                <input id="title" name="title" maxlength="180"></div>
            <div class="drop-zone" id="image-drop-zone" tabindex="0" role="group" aria-labelledby="image-label" aria-describedby="image-input-help">
                <label id="image-label" for="image">Image file</label>
                <p class="hint" id="image-input-help">Drop one image, choose a file, or paste an image with Ctrl+V or Cmd+V. JPEG, PNG or WebP up to 5 MiB.</p>
                <input id="image" name="image" type="file" accept="image/jpeg,image/png,image/webp" required>
                <div id="pending-image" class="pending-image" hidden>
                    <canvas id="pending-preview" aria-label="Preview of image ready to upload"></canvas>
                    <span id="pending-name"></span>
                    <button class="outline" type="button" id="remove-image">Remove image</button>
                </div>
            </div>
            <div class="actions crop-actions">
                <button class="outline" type="button" id="paste-image" hidden>Paste image</button>
                <button class="outline" type="button" id="take-screenshot">Take screenshot</button>
                <button class="outline" type="button" id="crop-file" disabled>Crop selected file</button>
                <button name="action" value="upload">Upload</button>
            </div>
        </form>
        <p id="crop-status" class="hint" role="status"></p>
        <?php require __DIR__ . "/crop-dialog.php"; ?>
        <?php if ($errorMessage && ($_POST['action'] ?? '') === 'upload'): ?><p class="error" role="alert"><?= escape($errorMessage) ?></p><?php endif ?>
    </section>
    <?php if ($images): ?>
        <div class="grid">
            <?php foreach ($images as $item): ?>
                <a class="card tile" href="<?= escape($admin) ?>?image=<?= escape($item['id']) ?>">
                    <img loading="lazy" alt="" src="<?= escape($admin) ?>/preview?id=<?= escape($item['id']) ?>">
                    <strong><?= escape($item['name']) ?></strong>
                    <span class="hint"><?= escape(substr($item['created_at'], 0, 10)) ?> UTC</span>
                </a>
            <?php endforeach ?>
        </div>
        <nav class="actions" aria-label="Images pages">
            <?php if ($page > 1): ?><a class="button outline" href="?page=<?= $page - 1 ?>">Previous</a><?php endif ?>
            <?php if ($moreImages): ?><a class="button outline" href="?page=<?= $page + 1 ?>">Next</a><?php endif ?>
        </nav>
    <?php else: ?>
        <p class="muted">No images on this page.</p>
        <?php if ($page > 1): ?><a class="button outline" href="?page=<?= $page - 1 ?>">Previous</a><?php endif ?>
    <?php endif ?>
<?php else: ?>
    <a class="back" href="<?= escape($admin) ?>">← All images</a>
    <h1><?= escape($image['name']) ?></h1>
    <div class="detail">
        <div class="card artwork"><img alt="" src="<?= escape($admin) ?>/preview?id=<?= escape($image['id']) ?>"></div>
        <section class="card">
            <h2>Share image</h2>
            <?php if (!$sourceRequired || $allowedSources): ?>
                <div id="sharing" data-url="<?= escape($origin . '/i/' . $image['id']) ?>">
                    <?php if (count($imageOrigins) > 1): ?>
                        <label for="share-domain">Share domain</label>
                        <select id="share-domain">
                            <?php foreach ($imageOrigins as $shareOrigin): ?>
                                <option value="<?= escape($shareOrigin) ?>"><?= escape(parse_url($shareOrigin, PHP_URL_HOST)) ?></option>
                            <?php endforeach ?>
                        </select>
                    <?php endif ?>
                    <label for="share-source">UTM source</label>
                    <select id="share-source">
                        <?php if (!$sourceRequired): ?><option value="">Untagged</option><?php endif ?>
                        <?php foreach ($allowedSources as $source): ?>
                            <option value="<?= escape($source) ?>"><?= escape($source) ?></option>
                        <?php endforeach ?>
                    </select>
                    <?php foreach (['url' => 'Image URL', 'markdown' => 'Markdown', 'html' => 'HTML'] as $kind => $label): ?>
                        <label for="share-<?= $kind ?>"><?= $label ?></label>
                        <div class="copy"><input id="share-<?= $kind ?>" readonly>
                            <button type="button" class="outline" data-copy="share-<?= $kind ?>" aria-label="Copy <?= $label ?>">Copy</button></div>
                    <?php endforeach ?>
                    <p id="copy-status" class="hint" role="status"></p>
                </div>
            <?php endif ?>
        </section>
    </div>
    <details class="card" <?= $errorMessage ? 'open' : '' ?>>
        <summary>Source settings</summary>
        <form method="post" action="<?= escape($admin) ?>">
            <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
            <input type="hidden" name="image" value="<?= escape($image['id']) ?>">
            <label for="allowed-sources">Allowed UTM sources</label>
            <textarea id="allowed-sources" name="sources" rows="3" maxlength="7000"
                aria-describedby="source-help"><?= escape(is_string($_POST['sources'] ?? null) ? $_POST['sources'] : implode("
", $allowedSources)) ?></textarea>
            <p id="source-help" class="hint">One source per line. Use letters, digits, dots, underscores or hyphens.</p>
            <label class="check"><input type="checkbox" name="require_source" value="1"
                <?= (isset($_POST['sources']) ? ($_POST['require_source'] ?? '') === '1' : $sourceRequired) ? 'checked' : '' ?>> Require a source to serve this image</label>
            <button name="action" value="sources">Save sources</button>
            <?php if ($errorMessage): ?><p class="error" role="alert"><?= escape($errorMessage) ?></p><?php endif ?>
        </form>
    </details>
    <?php require __DIR__ . '/visitor-results.php'; ?>
    <form class="delete" method="post" action="<?= escape($admin) ?>" data-delete>
        <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
        <input type="hidden" name="image" value="<?= escape($image['id']) ?>">
        <button class="danger" name="action" value="delete">Delete image and visitor associations</button>
    </form>
<?php endif ?>
</main>
</body>
</html>
