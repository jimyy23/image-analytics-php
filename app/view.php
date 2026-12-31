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
        <form method="post" action="<?= escape($admin) ?>">
            <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
            <button class="outline" name="action" value="logout">Sign out</button>
        </form>
    <?php endif ?>
</div></header>
<main class="wrap">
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
<?php elseif (!$image): ?>
    <h1>Images</h1>
    <section class="card">
        <h2>Upload an image</h2>
        <form class="upload" method="post" action="<?= escape($admin) ?>" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
            <div><label for="title">Title <span class="muted">(optional)</span></label>
                <input id="title" name="title" maxlength="180"></div>
            <div><label for="image">Image file</label>
                <input id="image" name="image" type="file" accept="image/jpeg,image/png,image/webp" required></div>
            <button name="action" value="upload">Upload</button>
        </form>
        <p class="hint">JPEG, PNG or WebP up to 5 MiB.</p>
        <?php if ($errorMessage): ?><p class="error" role="alert"><?= escape($errorMessage) ?></p><?php endif ?>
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
        <section class="card" id="sharing" data-url="<?= escape($origin . '/i/' . $image['id']) ?>">
            <h2>Share image</h2>
            <label for="share-source">UTM source <span class="muted">(optional)</span></label>
            <input id="share-source" maxlength="120" value="<?= escape(text_value($config['default_source'], 120)) ?>">
            <?php foreach (['url' => 'Image URL', 'markdown' => 'Markdown', 'html' => 'HTML'] as $kind => $label): ?>
                <label for="share-<?= $kind ?>"><?= $label ?></label>
                <div class="copy"><input id="share-<?= $kind ?>" readonly>
                    <button type="button" class="outline" data-copy="share-<?= $kind ?>" aria-label="Copy <?= $label ?>">Copy</button></div>
            <?php endforeach ?>
            <p id="copy-status" class="hint" role="status"></p>
        </section>
    </div>
    <section class="card">
        <h2>Requests</h2>
        <form class="filter" method="get" action="<?= escape($admin) ?>">
            <input type="hidden" name="image" value="<?= escape($image['id']) ?>">
            <div><label for="source">Filter by UTM source</label>
                <input name="source" id="source" maxlength="120" value="<?= escape($filter ?? '') ?>" placeholder="Blank matches untagged requests"></div>
            <button>Filter</button>
            <?php if ($filter !== null): ?><a class="button outline" href="?image=<?= escape($image['id']) ?>">Clear</a><?php endif ?>
        </form>
        <?php if ($requests): ?>
            <div class="scroll"><table>
                <thead><tr><th>Time (UTC)</th><th>Source</th><th>IP address</th><th>User agent</th><th>Referrer</th></tr></thead>
                <tbody>
                <?php foreach ($requests as $request): ?>
                    <tr>
                        <td><?= escape(substr($request['requested_at'], 0, 19)) ?></td>
                        <td><?= escape($request['source'] === '' ? '—' : $request['source']) ?></td>
                        <td><?= escape($request['ip'] === '' ? '—' : $request['ip']) ?></td>
                        <td><?= escape($request['user_agent'] === '' ? '—' : $request['user_agent']) ?></td>
                        <td><?= escape($request['referrer'] === '' ? '—' : $request['referrer']) ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table></div>
            <?php if ($older): ?><a class="button outline" href="<?= escape($older) ?>">Older requests</a><?php endif ?>
        <?php else: ?>
            <p class="muted">No matching requests.</p>
        <?php endif ?>
    </section>
    <form class="delete" method="post" action="<?= escape($admin) ?>" data-delete>
        <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
        <input type="hidden" name="image" value="<?= escape($image['id']) ?>">
        <button class="danger" name="action" value="delete">Delete image and requests</button>
    </form>
<?php endif ?>
</main>
</body>
</html>
