# Deployment

Use a dedicated hostname and deploy at its document root. Production visitors and administrators need HTTPS. Modern browsers with WebAuthn JSON helpers can enroll and use a passkey. Keep the enrolled passkey available on a trusted authenticator or through its synced passkey provider.

## Set up the first passkey

Generate a random setup token and its SHA-256 hash locally. The first command writes the raw token to a private file. The second prints the hash for configuration.

```sh
umask 077
openssl rand -hex 32 > setup-token.txt
tr -d '\n' < setup-token.txt | openssl dgst -sha256 -r | cut -d ' ' -f 1
```

Visit the configured admin path and paste the 64-character raw token into the setup form. Complete user verification on your authenticator. MySQL permits one administrator row, and the setup form becomes unavailable as soon as enrollment succeeds. Clear the configured hash and securely remove the token file after setup. For Compose, recreate the app after clearing `APP_SETUP_HASH`.

The passkey is scoped to the configured hostname. Maintain backups of the database and your passkey. To recover on the same hostname with database administrator access, temporarily take the site offline, create a fresh token and hash, delete the one row from `admin_passkey`, then reopen and enroll. Existing sessions become invalid when that row is removed. Clear the setup hash again afterward.

## Docker Compose

1. Copy `.env.example` to `.env`, restrict its permissions, and set `DB_PASSWORD` to a strong random value. Fill in `APP_SETUP_HASH` and choose `APP_ADMIN_PATH`.
2. Run `docker compose up --build -d --wait`. The bundled MySQL 8.4 service initializes the tables automatically when creating its data volume. Preserve that volume across upgrades.
3. For local development, visit `http://localhost:8080/admin` or your chosen port and path. For production, set `APP_ORIGIN` to the exact HTTPS origin, including any nondefault port and omitting the trailing slash. Put your HTTPS reverse proxy in front of the loopback-bound app, preserve the original Host header, and set `APP_TRUSTED_TLS_PROXY=1` only when that proxy is the sole ingress. Redirect public HTTP at the proxy. Keep the app port private and leave MySQL unpublished.

## DirectAdmin with Apache

1. Use a dedicated domain or subdomain with Apache that honors the included `.htaccess`, including `mod_rewrite`, `AllowOverride` for the directives used, and PHP 8.2 or newer. Enable PDO MySQL, OpenSSL, GD with JPEG/PNG/WebP, fileinfo and mbstring. Enable HTTPS and choose the same document root for HTTP and HTTPS if DirectAdmin presents that option. Check that PHP session storage is writable and private to your hosting account.
2. Download `image-analytics-directadmin.zip` from Releases. In DirectAdmin File Manager, extract it in the domain directory **above** `public_html`, for example `domains/images.example.com/`. The archive supplies `public_html/index.php` and its hidden `.htaccess`, plus a sibling `image-analytics-private/` with the application, configuration and production dependencies. Keep that sibling outside all document roots and accessible to PHP, including any `open_basedir` policy. Start with a dedicated clean document root. Remove a host-provided placeholder index page.
3. Create a database and database user. Import `image-analytics-private/schema.sql` into the database through phpMyAdmin, then edit `image-analytics-private/config.php` with the database details, exact HTTPS `origin`, custom `admin_path`, and `setup_hash`. Admin paths use one segment of letters, digits, underscores or hyphens, up to 64 characters. Reserve `/i` for image routes. Use a least-privilege runtime user with SELECT, INSERT, UPDATE and DELETE on this database.
4. Set `upload_max_filesize` to at least 5M, `post_max_size` to at least 6M, `memory_limit` to at least 128M, and DB `max_allowed_packet` to at least 16M. Disable PHP error display and HTTP TRACE at the server, and protect the private folder and configuration with account-appropriate file permissions.
5. Check that your admin path opens and that `/`, `/config.php`, `/.htaccess`, `/vendor/autoload.php`, and an unknown path each return HTTP 403 with zero response bytes. Probe from outside the hosting network before enrolling. If a proxy, host error handler, or web server intercepts a path before PHP, configure that layer to preserve the app's empty 403 behavior. Apache can reject some malformed paths before routing. For nginx-only, OpenLiteSpeed, or nginx+Apache with static-file interception, ask the provider to route all app requests through the front controller and validate the same checks.

[DirectAdmin web-server compatibility](https://docs.directadmin.com/custombuild/web-services.html) · [Apache rewrite flags](https://httpd.apache.org/docs/2.4/rewrite/flags.html)

## Cloudflare and caching

For a proxied hostname, enable Full (strict) TLS and create a Cache Rule matching the entire app hostname with **Cache eligibility → Bypass cache**. Remove conflicting cache overrides or order the bypass to take precedence. Disable Workers, image optimization or other features that intercept, cache, or rewrite app responses. Purge previously cached entries. Configure other proxies to bypass caching as well.

The app sends `Cache-Control: no-store`, `CDN-Cache-Control: no-store`, and `Cloudflare-CDN-Cache-Control: no-store` and omits validators for image responses. Verify repeated GET requests reach the origin and produce separate log rows. An embed platform that fetches and caches an image itself can still serve its own copy.

Set `cloudflare` to `true` in `config.php` or `APP_CLOUDFLARE=1` in Compose only when Apache receives connections directly from Cloudflare. The app compares Apache's underlying connection peer with the bundled Cloudflare IPv4/IPv6 ranges and accepts a single syntactically valid `CF-Connecting-IP` from a matched peer. Refresh `app/cloudflare-cidrs.txt` against Cloudflare's published ranges when they change. With an intervening reverse proxy, the recorded address is the immediate peer. Leave Cloudflare Pseudo IPv4 header overwrite disabled for normal IPv6 reporting.

[Cloudflare cache rules](https://developers.cloudflare.com/cache/how-to/cache-rules/) · [Origin cache control](https://developers.cloudflare.com/cache/concepts/cache-control/) · [Cloudflare request headers](https://developers.cloudflare.com/fundamentals/reference/http-headers/) · [Cloudflare IP ranges](https://www.cloudflare.com/ips/)

## Tracking and maintenance

Set `default_source` in `config.php` or `APP_DEFAULT_SOURCE` in Compose to prefill the optional source in the share controls. Every copy field uses the current value of the UTM source input. Direct image URLs are public to anyone with the link. Requests may include bots, and referrers depend on clients sending them. Protect database backups because they contain request metadata and image bytes. Set and apply a retention period appropriate for your deployment. Deleting an image also deletes its request history.

Authentication uses the [WebAuthn Framework](https://github.com/web-auth/webauthn-framework), exact origin matching, user verification, session-bound expiring challenges, and a rotated administrator session. State-changing requests require a session CSRF token and same-origin POST. Uploads are decoded and re-encoded with GD, stored out of the public filesystem, and served with a fixed image MIME type.

[W3C WebAuthn](https://www.w3.org/TR/webauthn-3/) · [OWASP file uploads](https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html) · [OWASP session management](https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html) · [OWASP CSRF prevention](https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html)

## Build the shared-hosting ZIP

From a committed checkout, run `composer install --no-dev --prefer-dist --classmap-authoritative`, then `./scripts/package.sh`. The script writes `dist/image-analytics-directadmin.zip` and uses the committed configuration template.
