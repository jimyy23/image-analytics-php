# Image Analytics

Host JPEG, PNG, and WebP images and see when clients request them. A single administrator uses a passkey to upload, share, filter request history by UTM source, and delete images.

- Public image links work in Markdown and HTML. Each successful GET or HEAD at the origin records UTC time, UTM source, client address, user agent and referrer.
- Private previews leave tracking counts alone. Image bytes and logs live in MySQL. Deletion removes both together.
- Images are re-encoded from pixels. Uploads accept up to 5 MiB and 12 megapixels.

Use [Docker Compose or the DirectAdmin ZIP](DEPLOYMENT.md) to deploy. The shared-hosting release includes production PHP dependencies.

## Local verification

With a fresh, disposable Compose database and setup token, install Playwright and its Chromium browser, then run the end-to-end test. The suite enrolls the administrator and creates and deletes an image.

```sh
npm install --prefix /tmp/image-analytics-test playwright
/tmp/image-analytics-test/node_modules/.bin/playwright install chromium
NODE_PATH=/tmp/image-analytics-test/node_modules \
  TEST_TOKEN_FILE=/path/to/setup-token.txt node tests/e2e.cjs
```

Set `TEST_ORIGIN` and `TEST_ADMIN_PATH` to override `http://localhost:8080` and `/admin`. Set `TEST_SELF_SIGNED=1` only when exercising a local self-signed HTTPS deployment.
