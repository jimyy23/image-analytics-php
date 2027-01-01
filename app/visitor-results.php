<?php defined('IMAGE_ANALYTICS') || exit; ?>
    <section class="card">
        <div class="list-heading"><h2><?= $global ? 'Results' : 'Visitors' ?></h2><p class="muted"><?= number_format($distinct) ?> distinct <?= $distinct === 1 ? 'visitor' : 'visitors' ?></p></div>
        <form class="filter" method="get" action="<?= escape($admin) ?>">
            <?php if ($global): ?>
                <input type="hidden" name="view" value="search">
                <div class="search-text"><label for="q">Search visitor activity</label>
                    <input id="q" name="q" maxlength="120" value="<?= escape($filters['q']) ?>" placeholder="Image, source, IP, organization, user agent or referrer"></div>
                <div><label for="search-image">Image</label><select id="search-image" name="image">
                    <option value="">All images</option>
                    <?php foreach ($imageOptions as $option): ?>
                        <option value="<?= escape($option['id']) ?>" <?= $selected === $option['id'] ? 'selected' : '' ?>><?= escape($option['name']) ?></option>
                    <?php endforeach ?>
                </select></div>
                <div><label for="ip">Exact IP address</label><input id="ip" name="ip" maxlength="45" value="<?= escape($filters['ip']) ?>"></div>
                <div><label for="from">Last seen from (UTC)</label><input id="from" name="from" type="date" value="<?= escape($filters['from']) ?>"></div>
                <div><label for="to">Last seen through (UTC)</label><input id="to" name="to" type="date" value="<?= escape($filters['to']) ?>"></div>
            <?php else: ?>
                <input type="hidden" name="image" value="<?= escape($image['id']) ?>">
            <?php endif ?>
            <div><label for="visitor-class">Visitor classification</label>
                <select id="visitor-class" name="class" aria-describedby="visitor-class-help">
                    <?php foreach (['' => 'Any', 'human' => 'Human', 'machine' => 'Machine'] as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $filters['class'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach ?>
                </select>
                <small class="hint" id="visitor-class-help">OpenASN estimates: Human covers residential, mobile, business, education and government networks. Machine covers hosting, VPN and relay networks. Unknown or ambiguous networks appear under Any.</small>
            </div>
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
                <input id="country" name="country" maxlength="16" autocapitalize="characters" aria-describedby="country-help" placeholder="US" value="<?= escape($filters['country']) ?>"></div>
            <div><label for="country-basis">Country basis</label>
                <select id="country-basis" name="country_basis">
                    <?php foreach (['' => 'Any displayed country'] + array_map(static fn (array $field): string => $field[1], COUNTRY_FIELDS) as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $filters['country_basis'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach ?>
                </select>
                <small class="hint" id="country-help">Choose a specific country source for a narrower match. IP country fields require local country data.</small></div>
            <div><label for="city">Cloudflare city</label>
                <input id="city" name="city" maxlength="128" value="<?= escape($filters['city']) ?>"></div>
            <div><label for="continent">Cloudflare continent</label>
                <select id="continent" name="continent">
                    <?php foreach (['' => 'Any', 'AF' => 'Africa', 'AN' => 'Antarctica', 'AS' => 'Asia', 'EU' => 'Europe', 'NA' => 'North America', 'OC' => 'Oceania', 'SA' => 'South America'] as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $filters['continent'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach ?>
                </select></div>
            <div class="actions"><button>Filter</button><a class="button outline" href="<?= $global ? '?view=search' : '?image=' . escape($image['id']) ?>">Reset</a></div>
        </form>
        <?php if ($requests): ?>
            <div class="scroll"><table>
                <thead><tr><th>Visitor</th><th>Network</th><th>Country</th><th><?= $global ? 'Matching images and sources' : 'Last source' ?></th><th>Seen (UTC)</th><th>Request details</th></tr></thead>
                <tbody>
                <?php foreach ($requests as $request): ?>
                    <tr>
                        <td><?php $ip = inet_ntop($request['ip']); ?>
                            <?php if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP)): ?>
                                <strong><?= escape($ip) ?></strong>
                                <div class="lookup-links">
                                    <a href="https://bgp.tools/prefix/<?= escape($ip) ?>#dns" target="_blank" rel="noopener noreferrer">BGP Tools</a>
                                    <a href="https://ipfinal.com/ip?q=<?= rawurlencode($ip) ?>" target="_blank" rel="noopener noreferrer">IPFinal</a>
                                    <a href="https://iplark.com/<?= escape($ip) ?>" target="_blank" rel="noopener noreferrer">IPLark</a>
                                </div>
                            <?php endif ?>
                        </td>
                        <td><strong><?= escape(NETWORK_TYPES[$request['network_type']] ?? 'Unknown') ?></strong>
                            <?php $asn = filter_var($request['asn'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4294967295]]); ?>
                            <?php if ($asn !== false): ?><div><a class="lookup-link" href="https://bgp.tools/as/<?= $asn ?>#prefixes" target="_blank" rel="noopener noreferrer">AS<?= $asn ?></a> <?= escape($request['as_name'] ?? '') ?></div><?php endif ?>
                            <?php if ($request['as_category']): ?><div class="hint"><?= escape(str_replace('_', ' ', $request['as_category'])) ?><?= $request['network_role'] ? ' · ' . escape(str_replace('_', ' ', $request['network_role'])) : '' ?></div><?php endif ?>
                        </td>
                        <td>
                            <?php $hasCountry = false; ?>
                            <?php foreach (COUNTRY_FIELDS as [$field, $label]): ?>
                                <?php if (country_code($request[$field])): $hasCountry = true; ?>
                                    <div><?= escape($label) ?> · <?= escape($request[$field]) ?></div>
                                <?php endif ?>
                            <?php endforeach ?>
                            <?php if ($request['cf_observed_at'] !== null): $hasCountry = true; ?>
                                <details><summary>Approximate Cloudflare IP location</summary>
                                    <?php foreach (['cf_city' => 'City', 'cf_continent' => 'Continent', 'cf_region' => 'Region',
                                        'cf_region_code' => 'Region code', 'cf_metro_code' => 'Metro code', 'cf_postal_code' => 'Postal code',
                                        'cf_timezone' => 'Time zone', 'cf_latitude' => 'Latitude', 'cf_longitude' => 'Longitude'] as $key => $label): ?>
                                        <?php if ($request[$key] !== null): ?>
                                            <div><?= escape($label) ?> · <?= escape((string) $request[$key]) ?></div>
                                        <?php endif ?>
                                    <?php endforeach ?>
                                    <div class="hint">Observed <?= escape($request['cf_observed_at']) ?> UTC</div>
                                </details>
                            <?php endif ?>
                            <?php if (!$hasCountry): ?>—<?php endif ?>
                        </td>
                        <td>
                            <?php if ($global): ?>
                                <ul class="result-context">
                                    <?php foreach ($request['contexts'] as $context): ?>
                                        <li><a href="<?= escape($admin) ?>?image=<?= escape($context['image_id']) ?>"><?= escape($context['name']) ?></a>
                                            <span class="hint"> · <?= escape($context['source'] === '' ? 'Untagged' : $context['source']) ?></span></li>
                                    <?php endforeach ?>
                                </ul>
                                <?php $remaining = ($request['contexts'][0]['matches'] ?? 0) - count($request['contexts']); ?>
                                <?php if ($remaining > 0): ?><small class="hint">+<?= $remaining ?> more matching associations</small><?php endif ?>
                            <?php else: ?>
                                <?= escape($request['source'] === '' ? 'Untagged' : $request['source']) ?>
                            <?php endif ?>
                        </td>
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
