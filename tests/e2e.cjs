'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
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

        await page.getByLabel('Image file').setInputFiles({
            name: 'invalid.png', mimeType: 'image/png', buffer: Buffer.from('This is not an image.'),
        });
        await page.getByRole('button', {name: 'Upload', exact: true}).click();
        await page.getByRole('alert').getByText('Choose a JPEG, PNG or WebP image.').waitFor();

        const title = 'Example <b>image</b>';
        await page.getByLabel('Title').fill(title);
        await page.getByLabel('Image file').setInputFiles({name: 'test.png', mimeType: 'image/png', buffer: pixel});
        await page.getByRole('button', {name: 'Upload', exact: true}).click();
        await page.getByRole('heading', {name: title}).waitFor({timeout: 8_000});
        assert.equal(await page.locator('h1 b').count(), 0);
        await page.getByText('No matching requests.').waitFor();

        const source = `partner & "' <b>sample</b> é`;
        await page.getByLabel('UTM source (optional)').fill(source);
        const link = await page.getByLabel('Image URL', {exact: true}).inputValue();
        const imageURL = new URL(link);
        assert.equal(imageURL.searchParams.get('utm_source'), source);
        const embed = await page.getByLabel('HTML', {exact: true}).inputValue();
        assert.match(embed, /^<img src="[^"]+" alt="Image">$/);
        assert.ok((await page.getByLabel('Markdown', {exact: true}).inputValue()).includes(link));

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
        assert.equal((await request.get(origin + imageURL.pathname + '?utm_source[]=ignored')).status(), 200);

        const detailURL = page.url();
        await page.reload();
        assert.equal(await page.locator('tbody tr').count(), 3);
        assert.equal(await page.getByText('203.0.113.1', {exact: true}).count(), 0);
        await page.getByLabel('Filter by UTM source').fill(source);
        await page.getByRole('button', {name: 'Filter', exact: true}).click();
        await page.getByRole('link', {name: 'Clear'}).waitFor();
        assert.equal(await page.locator('tbody tr').count(), 2);
        assert.equal(await page.locator('tbody b').count(), 0);
        assert.ok((await page.locator('tbody').innerText()).includes('https://referrer.example/'));
        assert.ok((await page.locator('tbody').innerText()).includes('Image Analytics Test'));

        await page.getByRole('button', {name: 'Sign out'}).click();
        await page.getByRole('heading', {name: 'Sign in'}).waitFor();
        assert.equal(await page.getByLabel('Setup token').count(), 0);
        const loginCsrf = await form.getAttribute('data-csrf');
        const replay = await request.post(endpoint, {
            headers: {Origin: origin, 'X-CSRF-Token': loginCsrf},
            data: registrationBody,
        });
        assert.equal(replay.status(), 403);
        await page.getByRole('button', {name: 'Sign in with passkey'}).click();
        await page.getByRole('heading', {name: 'Upload an image'}).waitFor({timeout: 8_000});

        await page.goto(detailURL);
        page.once('dialog', dialog => dialog.accept());
        await page.getByRole('button', {name: 'Delete image and requests'}).click();
        await page.getByText('No images on this page.').waitFor();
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
