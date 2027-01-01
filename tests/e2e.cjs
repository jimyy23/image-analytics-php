'use strict';

const assert = require('node:assert/strict');
const {readFileSync, writeFileSync} = require('node:fs');
const {chromium} = require('playwright');

const origin = process.env.TEST_ORIGIN || 'http://localhost:8080';
const admin = process.env.TEST_ADMIN_PATH || '/admin';
const setupToken = readFileSync(process.env.TEST_TOKEN_FILE, 'utf8').trim();
const pixel = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==', 'base64');

async function run() {
    const browser = await chromium.launch();
    try {
        const context = await browser.newContext({ignoreHTTPSErrors: process.env.TEST_SELF_SIGNED === '1'});
        const page = await context.newPage();
        const client = await context.newCDPSession(page);
        await client.send('WebAuthn.enable');
        await client.send('WebAuthn.addVirtualAuthenticator', {
            options: {
                protocol: 'ctap2',
                transport: 'internal',
                hasResidentKey: true,
                hasUserVerification: true,
                isUserVerified: true,
                automaticPresenceSimulation: true,
            },
        });

        const request = context.request;
        for (const path of ['/', '/config.php', '/index.php', '/app/', '/vendor/autoload.php', '/.htaccess',
            '/.git/config', '/schema.sql', '/image-analytics-private/config.php', '/unknown', '/i/' + '0'.repeat(32)]) {
            const denied = await request.get(origin + path);
            assert.equal(denied.status(), 403, path);
            assert.equal((await denied.body()).length, 0, path);
            assert.match(denied.headers()['cache-control'], /no-store/);
        }
        await page.goto(origin + admin);
        const form = page.locator('#passkey');
        const csrf = await form.getAttribute('data-csrf');
        const endpoint = origin + admin + '/passkey';
        const begin = {step: 'begin', token: setupToken};
        for (const [requestOrigin, requestCsrf, token] of [
            ['https://different.example', csrf, setupToken],
            [origin, 'bad-csrf', setupToken],
            [origin, csrf, '0'.repeat(64)],
        ]) {
            const result = await request.post(endpoint, {
                headers: {Origin: requestOrigin, 'X-CSRF-Token': requestCsrf},
                data: {...begin, token},
            });
            assert.equal(result.status(), 403);
            assert.equal((await result.body()).length, 0);
        }

        const unauthorizedUpdate = await request.post(origin + admin, {
            headers: {Origin: origin},
            form: {action: 'update_network', csrf},
        });
        assert.equal(unauthorizedUpdate.status(), 403);

        const oldCookie = (await context.cookies()).find(cookie => cookie.name.includes('image_analytics'));
        const registration = page.waitForRequest(req => req.url() === endpoint && req.postDataJSON()?.step === 'finish');
        await page.getByLabel('Setup token').fill(setupToken);
        await page.getByRole('button', {name: 'Create passkey'}).click();
        await page.getByRole('heading', {name: 'Upload an image'}).waitFor({timeout: 8_000});
        const registrationBody = (await registration).postDataJSON();
        const newCookie = (await context.cookies()).find(cookie => cookie.name.includes('image_analytics'));
        assert.notEqual(oldCookie.value, newCookie.value);
        assert.equal(newCookie.httpOnly, true);
        assert.equal(newCookie.sameSite, 'Strict');
        if (origin.startsWith('https:')) {
            assert.equal(newCookie.secure, true);
            assert.match(newCookie.name, /^__Host-/);
        }

        if (process.env.TEST_MIGRATED === '1') {
            const legacy = origin + admin + '?image=' + 'a'.repeat(32);
            assert.equal((await request.get(origin + '/i/' + 'a'.repeat(32) + '?utm_source=legacy-campaign')).status(), 403);
            await page.goto(legacy + '&source=legacy-campaign&type=hosting&asn=15169&name=Google&country=US&country_basis=operator');
            await page.getByText('1 distinct visitor', {exact: true}).waitFor();
            await page.getByText('ASN operator base · US', {exact: true}).waitFor();
            await page.goto(legacy + '&source=legacy-campaign&type=hosting&asn=15169&country=%20us%20');
            await page.getByText('1 distinct visitor', {exact: true}).waitFor();
            await page.goto(legacy + '&source=legacy-campaign&type=hosting&asn=15169&country=US&country_basis=geo');
            await page.getByText('0 distinct visitors', {exact: true}).waitFor();
            await page.goto(origin + admin);
        }

        await page.locator('#image').setInputFiles({
            name: 'invalid.png', mimeType: 'image/png', buffer: Buffer.from('This is not an image.'),
        });
        await page.getByRole('status').getByText('Choose a JPEG, PNG or WebP image.').waitFor();

        const title = 'Example <b>image</b>';
        await page.getByLabel('Title').fill(title);
        await page.locator('#image').setInputFiles({name: 'test.png', mimeType: 'image/png', buffer: pixel});
        await page.getByText('Image ready. Crop it or select Upload.').waitFor();
        await page.getByRole('button', {name: 'Upload', exact: true}).click();
        await page.getByRole('heading', {name: title}).waitFor({timeout: 8_000});
        assert.equal(await page.locator('h1 b').count(), 0);
        await page.getByText('No matching visitors.').waitFor();
        await page.getByText('Source settings', {exact: true}).click();
        await page.getByLabel('Allowed UTM sources').fill('launch\nlaunch');
        await page.getByRole('button', {name: 'Save sources'}).click();
        await page.getByRole('alert').getByText(/unique source names/).waitFor();
        await page.getByLabel('Allowed UTM sources').fill('launch\nnewsletter');
        await page.getByRole('button', {name: 'Save sources'}).click();
        await page.getByRole('status').getByText('Source settings saved.').waitFor();
        await page.getByLabel('UTM source', {exact: true}).first().selectOption('launch');
        const link = await page.getByLabel('Image URL', {exact: true}).inputValue();
        if (process.env.TEST_ALIAS_HOST) {
            const host = process.env.TEST_ALIAS_HOST;
            await page.getByLabel('Share domain').selectOption('https://' + host);
            const aliasLink = new URL(await page.getByLabel('Image URL', {exact: true}).inputValue());
            assert.equal(aliasLink.hostname, host);
            assert.equal(aliasLink.searchParams.get('utm_source'), 'launch');
            const headers = {Host: host};
            const aliasImage = await request.get(origin + aliasLink.pathname + aliasLink.search, {headers});
            assert.equal(aliasImage.status(), 200);
            assert.match(aliasImage.headers()['cache-control'], /no-store/);
            const adminRedirect = await request.get(origin + admin + '?secret=test', {headers, maxRedirects: 0});
            assert.equal(adminRedirect.status(), 303);
            assert.equal(adminRedirect.headers().location, origin + admin);
            assert.equal(adminRedirect.headers()['set-cookie'], undefined);
            assert.equal((await request.get(origin + admin + '/passkey', {headers})).status(), 403);
            assert.equal((await request.post(origin + admin, {headers, data: {test: true}})).status(), 403);
            assert.equal((await request.get(origin + aliasLink.pathname + '?utm_source=unknown', {headers})).status(), 403);
            const unknown = await request.get(origin + aliasLink.pathname, {headers: {
                Host: 'unconfigured.example.com', 'X-Forwarded-Host': host,
            }});
            assert.equal(unknown.status(), 403);
            assert.equal((await unknown.body()).length, 0);
            await page.getByLabel('Share domain').selectOption(origin);
        }
        const imageURL = new URL(link);
        assert.equal(imageURL.searchParams.get('utm_source'), 'launch');
        const embed = await page.getByLabel('HTML', {exact: true}).inputValue();
        assert.match(embed, /^<img src="[^"]+" alt="Image">$/);
        assert.ok((await page.getByLabel('Markdown', {exact: true}).inputValue()).includes(link));

        const plain = origin + imageURL.pathname;
        for (const query of ['utm_source=unknown', 'utm_source[]=launch', 'utm_source=', 'utm_source=launch&utm_source=launch',
            'utm_source=launch;utm_source=launch', 'utm_source=%3Csample%3E', 'utm_source=%ZZ']) {
            const invalid = await request.get(plain + '?' + query);
            assert.equal(invalid.status(), 403, query);
            assert.equal((await invalid.body()).length, 0, query);
        }

        const tracked = await Promise.all(Array.from({length: 16}, () => request.get(imageURL.href)));
        assert.ok(tracked.every(response => response.status() === 200));
        const image = await request.get(imageURL.href, {
            headers: {'CF-Connecting-IP': '203.0.113.1', 'Referer': 'https://referrer.example/', 'User-Agent': 'Image Analytics Test'},
        });
        assert.equal(image.status(), 200);
        assert.equal(image.headers()['content-type'], 'image/png');
        assert.match(image.headers()['cache-control'], /no-store/);
        assert.equal(image.headers()['cloudflare-cdn-cache-control'], 'no-store');
        assert.equal(image.headers()['etag'], undefined);
        assert.equal(image.headers()['last-modified'], undefined);
        assert.equal(image.headers()['set-cookie'], undefined);
        const head = await request.head(imageURL.href, {headers: {'If-None-Match': '*'}});
        assert.equal(head.status(), 200);
        assert.equal(head.headers()['content-length'], image.headers()['content-length']);
        assert.equal((await head.body()).length, 0);
        assert.equal((await request.get(plain)).status(), 200);
        assert.equal((await request.get(plain + '?utm_source=newsletter')).status(), 200);
        const deniedFile = await request.get(origin + '/uploads/' + imageURL.pathname.split('/').pop() + '.image');
        assert.equal(deniedFile.status(), 403);
        assert.equal((await deniedFile.body()).length, 0);

        const detailURL = page.url();
        await page.reload();
        assert.equal(await page.locator('tbody tr').count(), 1);
        assert.equal(await page.getByText('203.0.113.1', {exact: true}).count(), 0);
        const combined = new URL(detailURL);
        combined.searchParams.set('source', 'launch');
        combined.searchParams.set('tag', 'tagged');
        await page.goto(combined.href);
        await page.getByText('1 distinct visitor', {exact: true}).waitFor();
        assert.equal(await page.locator('tbody tr').count(), 1);
        await page.locator('tbody details summary').click();
        // The request details belong to the latest request with this association.
        await page.getByText('launch', {exact: true}).last().waitFor();

        await page.getByText('Source settings', {exact: true}).click();
        await page.getByLabel('Require a source').check();
        await page.getByRole('button', {name: 'Save sources'}).click();
        assert.equal((await request.get(plain)).status(), 403);
        assert.equal((await request.get(imageURL.href)).status(), 200);

        await page.getByRole('link', {name: 'Visitor search'}).click();
        await page.getByRole('heading', {name: 'Visitor search'}).waitFor();
        await page.getByLabel('Search visitor activity').fill(title);
        await page.getByRole('button', {name: 'Filter', exact: true}).click();
        await page.getByText('1 distinct visitor', {exact: true}).waitFor();
        assert.equal(await page.locator('tbody tr').count(), 1);
        assert.equal(await page.locator('tbody .result-context li').count(), 3);
        const bgp = page.getByRole('link', {name: 'BGP Tools'});
        assert.match(await bgp.getAttribute('href'), /^https:\/\/bgp\.tools\/prefix\/.+#dns$/);
        assert.equal(await bgp.getAttribute('rel'), 'noopener noreferrer');
        assert.match(await page.getByRole('link', {name: 'IPFinal'}).getAttribute('href'), /^https:\/\/ipfinal\.com\/ip\?q=/);
        const iplark = page.getByRole('link', {name: 'IPLark'});
        const visitorIp = await page.locator('tbody tr td strong').first().textContent();
        assert.equal(await iplark.getAttribute('href'), 'https://iplark.com/' + visitorIp);
        assert.equal(await iplark.getAttribute('target'), '_blank');
        assert.equal(await iplark.getAttribute('rel'), 'noopener noreferrer');
        await page.getByLabel('Visitor classification').selectOption('human');
        await page.getByRole('button', {name: 'Filter', exact: true}).click();
        await page.getByText('0 distinct visitors', {exact: true}).waitFor();

        if (process.env.TEST_PERSISTENCE_FILE) {
            writeFileSync(process.env.TEST_PERSISTENCE_FILE, JSON.stringify({url: imageURL.href, body: (await image.body()).toString('base64')}));
            return;
        }

        await page.getByRole('button', {name: 'Sign out'}).click();
        await page.getByRole('heading', {name: 'Sign in'}).waitFor();
        const loggedOutSearch = await request.get(origin + admin + '?view=search');
        assert.doesNotMatch(await loggedOutSearch.text(), /Search visitor activity|Example &lt;b&gt;/);
        assert.equal(await page.getByLabel('Setup token').count(), 0);
        const loginCsrf = await form.getAttribute('data-csrf');
        const replay = await request.post(endpoint, {
            headers: {Origin: origin, 'X-CSRF-Token': loginCsrf},
            data: registrationBody,
        });
        assert.equal(replay.status(), 403);
        await page.getByRole('button', {name: 'Sign in with passkey'}).click();
        await page.getByRole('heading', {name: 'Upload an image'}).waitFor({timeout: 8_000});

        if (process.env.TEST_FETCH_OPENASN === '1') {
            const adminCsrf = await page.locator('input[name=csrf]').first().inputValue();
            const rejected = await request.post(origin + admin, {
                headers: {Origin: origin},
                form: {action: 'update_network', csrf: 'invalid'},
            });
            assert.equal(rejected.status(), 403);
            await page.getByText('Network data', {exact: true}).click();
            const updated = await request.post(origin + admin, {
                headers: {Origin: origin},
                form: {action: 'update_network', csrf: adminCsrf},
                timeout: 150_000,
            });
            assert.equal(updated.status(), 200, (await updated.text()).match(/role="alert">([^<]+)/)?.[1]);
            assert.match(await updated.text(), /OpenASN build/);
        }

        await page.goto(detailURL);
        page.once('dialog', dialog => dialog.accept());
        await page.getByRole('button', {name: 'Delete image and visitor associations'}).click();
        await page.getByRole('heading', {name: 'Images', exact: true}).waitFor();
        const deleted = await request.get(imageURL.href);
        assert.equal(deleted.status(), 403);
        assert.equal((await deleted.body()).length, 0);
        console.log('Passed routing, setup protection, passkey enrollment and sign-in, session rotation, upload, share, tracking, filtering, and deletion.');
    } finally {
        await browser.close();
    }
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
