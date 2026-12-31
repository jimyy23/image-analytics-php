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
    </details>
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
    <section class="card">
        <div class="list-heading"><h2>Visitors</h2><p class="muted"><?= number_format($distinct) ?> distinct <?= $distinct === 1 ? 'visitor' : 'visitors' ?></p></div>
        <form class="filter" method="get" action="<?= escape($admin) ?>">
            <input type="hidden" name="image" value="<?= escape($image['id']) ?>">
            <div><label for="source">UTM source</label>
                <input list="configured-sources" name="source" id="source" maxlength="120" value="<?= escape($filters['source']) ?>" placeholder="Exact source">
                <datalist id="configured-sources">
                    <?php foreach ($allowedSources as $source): ?><option value="<?= escape($source) ?>"><?php endforeach ?>
                </datalist></div>
            <div><label for="tag">Tag status</label>
                <select name="tag" id="tag">
                    <?php foreach (['' => 'Any', 'untagged' => 'Untagged', 'tagged' => 'Tagged'] as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $filters['tag'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach ?>
                </select></div>
            <div><label for="type">Network type</label>
                <select name="type" id="type"><option value="">Any</option>
                    <?php foreach (NETWORK_TYPES as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $filters['type'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach ?>
                </select></div>
            <div><label for="asn">ASN number</label>
                <input id="asn" name="asn" inputmode="numeric" pattern="[0-9]{1,10}" maxlength="10" value="<?= escape($filters['asn']) ?>"></div>
            <div><label for="name">ASN organization</label>
                <input id="name" name="name" maxlength="96" value="<?= escape($filters['name']) ?>"></div>
            <div><label for="country">Country code</label>
                <input id="country" name="country" maxlength="2" pattern="[A-Z]{2}" placeholder="US" value="<?= escape($filters['country']) ?>"></div>
            <div><label for="country-basis">Country basis</label>
                <select id="country-basis" name="country_basis">
                    <?php foreach (['' => 'IP geolocation', 'registered' => 'IP registered country', 'operator' => 'ASN operator base'] as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $filters['country_basis'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach ?>
                </select></div>
            <div class="actions"><button>Filter</button><a class="button outline" href="?image=<?= escape($image['id']) ?>">Clear</a></div>
        </form>
        <?php if ($requests): ?>
            <div class="scroll"><table>
                <thead><tr><th>Visitor</th><th>Network</th><th>Country</th><th>Last source</th><th>Seen (UTC)</th><th>Request details</th></tr></thead>
                <tbody>
                <?php foreach ($requests as $request): ?>
                    <tr>
                        <td><?= escape(inet_ntop($request['ip'])) ?></td>
                        <td><strong><?= escape(NETWORK_TYPES[$request['network_type']] ?? 'Unknown') ?></strong>
                            <?php if ($request['asn'] !== null): ?><div>AS<?= escape((string) $request['asn']) ?> <?= escape($request['as_name'] ?? '') ?></div><?php endif ?>
                            <?php if ($request['as_category']): ?><div class="hint"><?= escape(str_replace('_', ' ', $request['as_category'])) ?><?= $request['network_role'] ? ' · ' . escape(str_replace('_', ' ', $request['network_role'])) : '' ?></div><?php endif ?>
                        </td>
                        <td>
                            <?php if ($request['geo_country']): ?><div>IP location · <?= escape($request['geo_country']) ?></div><?php endif ?>
                            <?php if ($request['registered_country']): ?><div>IP registered · <?= escape($request['registered_country']) ?></div><?php endif ?>
                            <?php if ($request['operator_country']): ?><div>ASN operator · <?= escape($request['operator_country']) ?></div><?php endif ?>
                            <?php if (!$request['geo_country'] && !$request['registered_country'] && !$request['operator_country']): ?>—<?php endif ?>
                        </td>
                        <td><?= escape($request['source'] === '' ? 'Untagged' : $request['source']) ?></td>
                        <td><div>First · <?= escape(substr($request['earliest_seen'], 0, 19)) ?></div><div>Last · <?= escape(substr($request['last_seen'], 0, 19)) ?></div></td>
                        <td><details><summary>Details</summary><p><?= escape($request['user_agent'] ?: '—') ?></p><p><?= escape($request['referrer'] ?: '—') ?></p></details></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table></div>
            <nav class="actions" aria-label="Visitor pages">
                <?php if ($previous): ?><a class="button outline" href="<?= escape($previous) ?>">Previous</a><?php endif ?>
                <?php if ($next): ?><a class="button outline" href="<?= escape($next) ?>">Next</a><?php endif ?>
            </nav>
        <?php else: ?>
            <p class="muted">No matching visitors.</p>
            <?php if ($previous): ?><a class="button outline" href="<?= escape($previous) ?>">Previous</a><?php endif ?>
        <?php endif ?>
    </section>
    <form class="delete" method="post" action="<?= escape($admin) ?>" data-delete>
        <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
        <input type="hidden" name="image" value="<?= escape($image['id']) ?>">
        <button class="danger" name="action" value="delete">Delete image and visitor associations</button>
    </form>
<?php endif ?>
</main>
</body>
</html>
