'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {chromium} = require('playwright');

const origin = process.env.TEST_ORIGIN || 'http://localhost:8080';
const token = readFileSync(process.env.TEST_TOKEN_FILE, 'utf8').trim();

async function run() {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({deviceScaleFactor: 2, viewport: {width: 900, height: 800}});
        const client = await page.context().newCDPSession(page);
        await client.send('WebAuthn.enable');
        await client.send('WebAuthn.addVirtualAuthenticator', {options: {
            protocol: 'ctap2', transport: 'internal', hasResidentKey: true,
            hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true,
        }});
        await page.addInitScript(() => {
            window.captures = [];
            navigator.mediaDevices.getDisplayMedia = async options => {
                if (window.deny) throw new DOMException('Denied', 'NotAllowedError');
                const canvas = document.createElement('canvas');
                canvas.width = 1600;
                canvas.height = 800;
                const ctx = canvas.getContext('2d');
                ctx.fillStyle = '#ff0000';
                ctx.fillRect(0, 0, 1600, 800);
                ctx.fillStyle = '#00ff00';
                ctx.fillRect(400, 200, 800, 400);
                const stream = canvas.captureStream(10);
                window.captures.push({options, tracks: stream.getTracks()});
                return stream;
            };
        });
        await page.goto(origin + '/admin');
        await page.getByLabel('Setup token').fill(token);
        await page.getByRole('button', {name: 'Create passkey'}).click();
        const screenshot = page.getByRole('button', {name: 'Take screenshot'});
        await screenshot.waitFor();
        const posts = [];
        page.on('request', request => {
            if (request.method() === 'POST') posts.push(request);
        });
        const inputEvent = (type, count, target = '#image-drop-zone', text = '') => page.evaluate(
            async ({type, count, target, text}) => {
                const board = new DataTransfer();
                const canvas = document.createElement('canvas');
                canvas.width = canvas.height = 8;
                canvas.getContext('2d').fillRect(0, 0, 8, 8);
                const blob = await new Promise(resolve => canvas.toBlob(resolve));
                for (let i = 0; i < count; i++) board.items.add(new File([blob], 'fixture.png', {type: 'image/png'}));
                if (text) board.setData('text/plain', text);
                const event = type === 'paste' ? new ClipboardEvent(type, {clipboardData: board, bubbles: true, cancelable: true})
                    : new DragEvent(type, {dataTransfer: board, bubbles: true, cancelable: true});
                return document.querySelector(target).dispatchEvent(event);
            }, {type, count, target, text});
        assert.equal(await inputEvent('paste', 0, '#title', 'normal text'), true);
        assert.equal(await inputEvent('paste', 1, '#title'), true);
        await inputEvent('drop', 2);
        await page.getByText('Choose one image at a time.').waitFor();
        await inputEvent('drop', 0, '#image-drop-zone', 'https://example.invalid/image.png');
        await page.getByText(/No image file found/).waitFor();
        assert.equal(await inputEvent('drop', 1), false);
        await page.getByText('Image ready. Crop it or select Upload.').waitFor();
        assert.equal(await page.locator('#image').evaluate(input => input.files.length), 1);
        await page.getByRole('button', {name: 'Remove image'}).click();
        assert.equal(await page.locator('#image').evaluate(input => input.files.length), 0);
        assert.equal(await inputEvent('paste', 1), false);
        await page.getByText('Image ready. Crop it or select Upload.').waitFor();
        await page.getByRole('button', {name: 'Crop selected file'}).click();
        await page.getByRole('dialog').waitFor();
        await page.getByRole('button', {name: 'Cancel', exact: true}).click();
        assert.equal(posts.length, 0);
        await page.getByRole('button', {name: 'Remove image'}).click();
        await page.evaluate(() => {
            navigator.clipboard.read = async () => {
                const canvas = document.createElement('canvas');
                const blob = await new Promise(resolve => canvas.toBlob(resolve));
                return [{types: ['image/png'], getType: async () => blob}];
            };
        });
        await page.getByRole('button', {name: 'Paste image', exact: true}).click();
        await page.getByText('Image ready. Crop it or select Upload.').waitFor();
        assert.equal(await page.locator('#image').evaluate(input => input.files[0].name), 'clipboard.png');
        await page.getByRole('button', {name: 'Remove image'}).click();
        assert.equal(posts.length, 0);
        await page.evaluate(() => { window.deny = true; });
        await screenshot.click();
        await page.getByText(/canceled or denied/).waitFor();
        await page.evaluate(() => { window.deny = false; });
        await screenshot.click();
        await page.getByRole('dialog').waitFor();
        await page.getByRole('button', {name: 'Retake screenshot'}).click();
        await page.getByRole('dialog').waitFor();
        await page.keyboard.press('Escape');
        await page.getByRole('dialog').waitFor({state: 'hidden'});
        assert.equal(posts.length, 0);
        await screenshot.click();
        await page.getByRole('dialog').waitFor();
        assert.equal(await page.evaluate(() => window.captures.length), 3);
        assert.ok(await page.evaluate(() => window.captures.every(c =>
            c.options.audio === false && c.tracks.every(track => track.readyState === 'ended'))));
        const bounds = await page.locator('#crop-source').boundingBox();
        assert.ok(bounds.width < 1600);
        await page.mouse.move(bounds.x + bounds.width * .3, bounds.y + bounds.height * .3);
        await page.mouse.down();
        await page.mouse.move(bounds.x + bounds.width * .7, bounds.y + bounds.height * .7);
        await page.mouse.up();
        assert.ok(Math.abs(Number(await page.locator('#crop-x').inputValue()) - 480) < 5);
        for (const [key, value] of Object.entries({x: 400, y: 200, w: 800, h: 400})) {
            await page.locator('#crop-' + key).fill(String(value));
        }
        await page.getByRole('button', {name: 'Use this crop'}).click();
        await page.getByText(/Crop ready/).waitFor();
        assert.equal(posts.length, 0);
        const file = await page.locator('#image').evaluate(async input => {
            const file = input.files[0];
            const bitmap = await createImageBitmap(file);
            const canvas = document.createElement('canvas');
            canvas.width = bitmap.width;
            canvas.height = bitmap.height;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(bitmap, 0, 0);
            const bytes = ctx.getImageData(0, 0, bitmap.width, bitmap.height).data;
            return [file.name, bitmap.width, bitmap.height, bytes.every((n, i) => n === [0, 255, 0, 255][i % 4])];
        });
        assert.deepEqual(file, ['cropped-image.png', 800, 400, true]);
        await page.evaluate(() => {
            document.querySelector('.upload').addEventListener('formdata', event => {
                const files = Array.from(event.formData.values()).filter(value => value instanceof File);
                sessionStorage.setItem('test-upload', JSON.stringify(files.map(file => [file.name, file.size])));
            });
        });
        await page.getByRole('button', {name: 'Upload', exact: true}).click();
        await page.getByLabel('Image URL', {exact: true}).waitFor();
        assert.equal(posts.length, 1);
        const image = await page.request.get(await page.getByLabel('Image URL', {exact: true}).inputValue());
        const body = await image.body();
        assert.equal(body.readUInt32BE(16), 800);
        assert.equal(body.readUInt32BE(20), 400);
        for (let i = 8; i < body.length; i += body.readUInt32BE(i) + 12) {
            assert.ok(['IHDR', 'IDAT', 'IEND'].includes(body.toString('ascii', i + 4, i + 8)));
        }
        const payload = await page.evaluate(() => JSON.parse(sessionStorage.getItem('test-upload')));
        assert.equal(payload.length, 1);
        assert.equal(payload[0][0], 'cropped-image.png');
        const servedGreen = await page.evaluate(async link => {
            const bitmap = await createImageBitmap(await (await fetch(link)).blob());
            const canvas = document.createElement('canvas');
            canvas.width = bitmap.width;
            canvas.height = bitmap.height;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(bitmap, 0, 0);
            return ctx.getImageData(0, 0, bitmap.width, bitmap.height).data
                .every((n, i) => n === [0, 255, 0, 255][i % 4]);
        }, await page.getByLabel('Image URL', {exact: true}).inputValue());
        assert.equal(servedGreen, true);
        if (process.env.TEST_METADATA_FIXTURES) {
            await page.goto(origin + '/admin');
            const csrf = await page.locator('.upload input[name=csrf]').inputValue();
            for (const [ext, mime] of [['jpg', 'image/jpeg'], ['png', 'image/png'], ['webp', 'image/webp']]) {
                const response = await page.request.post(origin + '/admin', {
                    headers: {Origin: origin}, maxRedirects: 0,
                    multipart: {action: 'upload', csrf, title: 'Metadata fixture', image: {
                        name: 'tag.' + ext, mimeType: mime,
                        buffer: readFileSync(process.env.TEST_METADATA_FIXTURES + '/tag.' + ext),
                    }},
                });
                assert.equal(response.status(), 303);
                const id = response.headers().location.split('image=')[1];
                const clean = await (await page.request.get(origin + '/i/' + id)).body();
                assert.equal(clean.readUInt32BE(16), 2);
                assert.equal(clean.readUInt32BE(20), 4);
                assert.equal(clean.includes(Buffer.from('PRIVATE_MARKER')), false);
                let end = 8;
                const chunks = [];
                for (; end < clean.length; end += clean.readUInt32BE(end) + 12) {
                    chunks.push(clean.toString('ascii', end + 4, end + 8));
                }
                assert.equal(end, clean.length);
                assert.equal(chunks[0], 'IHDR');
                assert.equal(chunks.at(-1), 'IEND');
                assert.ok(chunks.slice(1, -1).every(chunk => chunk === 'IDAT'));
                console.log(ext + ' direct multipart sanitized as upright pixel-only PNG: ' + id);
            }
        }
        await page.goto(origin + '/admin');
        await page.locator('#image').setInputFiles({name: 'original.png', mimeType: 'image/png', buffer: body});
        await page.getByRole('button', {name: 'Crop selected file'}).click();
        await page.locator('#crop-w').fill('25');
        await page.getByRole('button', {name: 'Use this crop'}).click();
        await page.getByText(/Crop ready/).waitFor();
        assert.equal(await page.locator('#image').evaluate(input => input.files[0].name), 'cropped-image.png');
        console.log('Passed simulated capture, retake, denial, cleanup, scaled selection, pixel privacy and file crop.');
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
