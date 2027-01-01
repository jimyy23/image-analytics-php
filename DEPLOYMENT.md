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
2. Run `docker compose up --build -d --wait`. The bundled MySQL 8.4 service initializes the tables automatically when creating its data volume. Preserve all three named volumes across upgrades. MySQL uses `mysql` at `/var/lib/mysql`. The app uses `uploads` at `/var/www/image-analytics-private/uploads` for image bytes and `network` at `/var/www/image-analytics-private/network-data` for verified datasets.
3. For local development, visit `http://localhost:8080/admin` or your chosen port and path. For production, set `APP_ORIGIN` to the exact HTTPS origin, including any nondefault port and omitting the trailing slash. Put your HTTPS reverse proxy in front of the loopback-bound app, preserve the original Host header, and set `APP_TRUSTED_TLS_PROXY=1` only when that proxy is the sole ingress. Redirect public HTTP at the proxy. Keep the app port private and leave MySQL unpublished.

## Easypanel with the Dockerfile

1. Add a MySQL 8.4 service and database, then import `schema.sql` using the service’s MySQL console or your database administration tools. Preserve and back up the MySQL service’s `/var/lib/mysql` storage. Keep it on the project’s private network.
2. Add an App service with the repository as its Git source and select the root `Dockerfile` builder. Configure your HTTPS domain to target container port 80. Set `APP_ORIGIN`, `APP_ADMIN_PATH`, `APP_TRUSTED_TLS_PROXY=1` (with Easypanel as sole ingress), `APP_SETUP_HASH` for enrollment, and `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` in the service environment. Use the MySQL service’s internal hostname. A private File mount at `/var/www/image-analytics-private/config.php` is also supported.
3. Add two separate **Volume** mounts at `/var/www/image-analytics-private/uploads` and `/var/www/image-analytics-private/network-data`. Apache workers run as `www-data` (UID/GID 33 in the supplied image). Verify both mounted directories are owned by that user and writable, with mode 0700. If an empty mount is root-owned, use the container’s root console to set `chown 33:33` and `chmod 0700` on those directories. Keep a single app replica unless all replicas share the same uploads, dataset generations and PHP session storage. Do not publish the app’s HTTP listener or MySQL directly.
4. Back up the database and uploads together. Include network data and any private configuration in your recovery plan. Container recreation preserves data on these mounts. Sign in again if the PHP session was in the replaced container.

[Easypanel App service](https://easypanel.io/docs/services/app) · [Easypanel MySQL service](https://easypanel.io/docs/services/mysql)

## DirectAdmin with Apache

1. Use a dedicated domain or subdomain with Apache that honors the included `.htaccess`, including `mod_rewrite`, `AllowOverride` for the directives used, and 64-bit PHP 8.2 or newer. Enable PDO MySQL, PDO SQLite, cURL, zlib, OpenSSL, GD with JPEG/PNG/WebP, fileinfo and mbstring. Enable HTTPS and choose the same document root for HTTP and HTTPS if DirectAdmin presents that option. Check that PHP session storage is writable and private to your hosting account.
2. Download `image-analytics-directadmin.zip` from Releases. In DirectAdmin File Manager, extract it in the domain directory **above** `public_html`, for example `domains/images.example.com/`. The archive supplies `public_html/index.php` and its hidden `.htaccess`, plus a sibling `image-analytics-private/` with the application, configuration and production dependencies. Keep that sibling outside all document roots and accessible to PHP, including any `open_basedir` policy. Start with a dedicated clean document root. Remove a host-provided placeholder index page.
3. Create a database and database user. Import `image-analytics-private/schema.sql` into the database through phpMyAdmin, then edit `image-analytics-private/config.php` with the database details, exact HTTPS `origin`, custom `admin_path`, and `setup_hash`. Admin paths use one segment of letters, digits, underscores or hyphens, up to 64 characters. Reserve `/i` for image routes. Use a least-privilege runtime user with SELECT, INSERT, UPDATE and DELETE on this database.
4. Create private `uploads` and `network-data` directories next to `config.php`, owned by the PHP account and writable with mode 0700. The paths are configurable with `upload_dir` and `dataset_dir`. Keep them outside every document root and on a filesystem supporting atomic rename and hard links. Set `upload_max_filesize` to at least 5M, `post_max_size` to at least 6M and `memory_limit` to at least 128M. Disable PHP error display and HTTP TRACE at the server, and protect the private folder and configuration with account-appropriate file permissions.
5. Check that your admin path opens and that `/`, `/config.php`, `/.htaccess`, `/vendor/autoload.php`, and an unknown path each return HTTP 403 with zero response bytes. Probe from outside the hosting network before enrolling. If a proxy, host error handler, or web server intercepts a path before PHP, configure that layer to preserve the app's empty 403 behavior. Apache can reject some malformed paths before routing. For nginx-only, OpenLiteSpeed, or nginx+Apache with static-file interception, ask the provider to route all app requests through the front controller and validate the same checks.

[DirectAdmin web-server compatibility](https://docs.directadmin.com/custombuild/web-services.html) · [Apache rewrite flags](https://httpd.apache.org/docs/2.4/rewrite/flags.html)

## Cloudflare and caching

For a proxied hostname, enable Full (strict) TLS and create a Cache Rule matching the entire app hostname with **Cache eligibility → Bypass cache**. Remove conflicting cache overrides or order the bypass to take precedence. Disable Workers, image optimization or other features that intercept, cache, or rewrite app responses. Purge previously cached entries. Configure other proxies to bypass caching as well.

The app sends `Cache-Control: no-store`, `CDN-Cache-Control: no-store`, and `Cloudflare-CDN-Cache-Control: no-store` and omits validators for image responses. Verify repeated GET requests reach the origin and update the last-seen time for the same visitor and source. An embed platform that fetches and caches an image itself can still serve its own copy.

Set `cloudflare` to `true` in `config.php` or `APP_CLOUDFLARE=1` in Compose only when Apache receives connections directly from Cloudflare. The app compares Apache's underlying connection peer with the bundled Cloudflare IPv4/IPv6 ranges and accepts a single syntactically valid `CF-Connecting-IP` from a matched peer. Refresh `app/cloudflare-cidrs.txt` against Cloudflare's published ranges when they change. With an intervening reverse proxy, the recorded address is the immediate peer. Leave Cloudflare Pseudo IPv4 header overwrite disabled for normal IPv6 reporting.

[Cloudflare cache rules](https://developers.cloudflare.com/cache/how-to/cache-rules/) · [Origin cache control](https://developers.cloudflare.com/cache/concepts/cache-control/) · [Cloudflare request headers](https://developers.cloudflare.com/fundamentals/reference/http-headers/) · [Cloudflare IP ranges](https://www.cloudflare.com/ips/)

## Tracking and maintenance

Each canonical IPv4 or IPv6 address has one global visitor row, with mapped IPv6 folded into IPv4. For each image and source, the app retains first and last seen and the latest user agent and referrer. Repeated GET and HEAD requests update that association. Filters and totals count distinct matching IPs, including when a visitor has multiple sources. IPs can correspond to shared networks or devices and should not be read as counts of individual people.

In **Source settings**, configure allowed, case-sensitive UTM names using one name per line. Use up to 64 ASCII letters, digits, dots, underscores or hyphens, starting with a letter or digit. The share controls offer only configured names and, when permitted, an untagged option. The public image endpoint accepts a plain link or one exact `utm_source` parameter. Unsupported queries, malformed values, arrays and duplicate keys return an empty 403. Removing an allowed source immediately invalidates that share URL while keeping historical analytics. Protect database backups as they contain IP addresses and request metadata. Apply an appropriate retention period. Deleting an image removes its file and associated analytics; the global visitor record can remain for other images.

### Local network and country data

Sign in and expand **Network data**, then click **Fetch latest OpenASN and refresh visitors**. The updater downloads the rolling OpenASN **Tier A core** SQLite export and ASN catalog from the official fixed tag. It validates sizes, SHA-256 hashes and the SQLite contract against the same HTTPS manifest, then activates a complete immutable generation and refreshes visitor classifications in one MySQL transaction. The manifest currently has no upstream signature. A failed update keeps the active generation and visitor classifications. Allow outbound HTTPS to GitHub and its release asset CDN. Allow at least 200 MiB of free disk space for staging and retained generations, more if keeping several builds. Large visitor tables may need a longer HTTP/PHP timeout and a quiet maintenance window. After backup, remove obsolete generation directories manually during maintenance only. Preserve the active generation named in `network_dataset.generation`.

OpenASN supplies verdict, ASN, organization, ASN category, routing role and, when known, the ASN **operator’s base country**. For optional **IP geolocation** and **IP registered country**, obtain a licensed MaxMind GeoLite2 Country or GeoIP2 Country MMDB and place it in a private readable location. Set `country_database` or `APP_COUNTRY_DATABASE` to that absolute path, then run the same update action. For Compose, bind-mount the file read-only into the app via an override and set the container path. Refresh your licensed file independently, then use the admin action to activate it. Missing values stay unknown. All IP lookups are local. The country database is neither bundled nor fetched by the app.

[OpenASN build artifacts](https://github.com/openasn/openasn/releases/tag/latest) · [OpenASN export contract](https://github.com/openasn/openasn/blob/main/EXPORT_FORMATS.md) · [MaxMind country fields](https://dev.maxmind.com/geoip/docs/databases/city-and-country/)

## Optional MaxMind GeoLite data

GeoLite2-City and GeoLite2-ASN add MaxMind location, ASN, organization and matched networks to visitors. They are stored and labeled separately from Cloudflare and OpenASN data, which they never replace. The Human/Machine filter stays on OpenASN. Lookups read local files and no visitor address is sent to MaxMind.

For an existing deployment, back up the database, then import `migrations/2.7.0-maxmind.sql` before installing v2.7.0. This is required even if you do not use MaxMind. It only creates a new table.

Create a free GeoLite account and license key, then set `APP_MAXMIND_ACCOUNT_ID` and `APP_MAXMIND_LICENSE_KEY`, or `maxmind_account_id` and `maxmind_license_key` in your private `config.php`. Never commit them. Leave them empty to disable downloads.

Databases are kept in the `maxmind` directory under the private network-data directory. Updates check the build date first, download over HTTPS, verify the published SHA-256 and replace files atomically. A failed download keeps the current file. As the GeoLite license requires superseded copies to be destroyed within 30 days, a database older than 30 days is no longer used and is deleted at the next update. Each run also fills visitors that lack results for the installed builds. It resumes safely if interrupted. Visitor image requests never download anything.

- **Docker and Easypanel:** the container runs the updater after startup and every six hours (every 15 minutes after a failure). No extra setup is needed.
- **Shared hosting:** add a daily cron job in DirectAdmin, adjusting the PHP binary and path: `/usr/local/bin/php /home/USER/domains/DOMAIN/image-analytics-private/app/maxmind-cron.php`. Run it as the account that serves PHP. Without cron, use **Network data → Update MaxMind GeoLite** at least every few weeks.

This product includes GeoLite Data created by MaxMind, available from https://www.maxmind.com. Use is subject to the [GeoLite End User License Agreement](https://www.maxmind.com/en/geolite/eula). Geolocation is approximate and must not be used to identify a household, individual or street address. Do not redistribute the database files.

[Updating databases](https://dev.maxmind.com/geoip/updating-databases/)

## Upgrade from v1.0.0

1. Stop public traffic and writes. Back up the entire v1 database and keep an untouched copy until verification. Prepare the private uploads volume or directory and install the new code and dependencies while traffic stays offline.
2. Import the new `schema.sql` into the existing database, then run `migrations/2.0.0-from-1.0.0.sql` with a database administration account. It copies valid historical IPs into deduplicated visitors and associations. Rows without valid IPs remain only in the legacy table. Historical sources remain filterable and are never copied to the live allowlist.
3. Run `php migrations/export-v1-images.php` inside the private directory as the same user that serves PHP, with its normal config and uploads path. With Compose, use `docker compose run --rm --no-deps --user www-data app php migrations/export-v1-images.php` while MySQL is running. With DirectAdmin, use its terminal, SSH or ask the hosting provider to run the private CLI script. The exporter can be rerun and verifies every file against its original blob. A conflict stops the export and preserves the database.
4. Only after the exporter reports the expected verified file count and you back up those files, run `ALTER TABLE images DROP COLUMN data;`. Keep the original v1 database backup. Restart the site, verify an existing image and try a new upload. Configure allowed sources for existing tagged URLs explicitly. Leave the existing passkey and origin in place.
5. After verifying analytics, remove the legacy `image_requests` table if your retention policy calls for it. The migration preserves that old table for inspection. Do not rerun the migration after dropping it. On a fresh install, import only `schema.sql`.

For ongoing recovery, take a coordinated backup of the database and private uploads while writes are paused and keep a copy of the active network data and configuration. Restore matching backups together so image IDs and file contents stay aligned.

Authentication uses the [WebAuthn Framework](https://github.com/web-auth/webauthn-framework), exact origin matching, user verification, session-bound expiring challenges, and a rotated administrator session. State-changing requests require a session CSRF token and same-origin POST. Uploads are decoded and re-encoded with GD, stored out of the public filesystem, and served with a fixed image MIME type.

[W3C WebAuthn](https://www.w3.org/TR/webauthn-3/) · [OWASP file uploads](https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html) · [OWASP session management](https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html) · [OWASP CSRF prevention](https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html)

## Build the shared-hosting ZIP

From a committed checkout, run `composer install --no-dev --prefer-dist --classmap-authoritative`, then `./scripts/package.sh`. The script writes `dist/image-analytics-directadmin.zip` and uses the committed configuration template.

## Visitor search

Open **Visitor search** in the admin navigation to search across images and campaigns, including untagged traffic. Text search matches the image title, source, IP text, ASN organization, latest user agent and latest referrer. Advanced filters combine on the same image/source association. The UTC date range is inclusive and applies to the association's **last seen** timestamp. The app retains first and last seen times and cannot reconstruct visits between them.

Results count each matching canonical IP once. Every row shows up to five matching image/source associations, newest first. Human and Machine use local OpenASN network verdicts as a heuristic for likely traffic type. Human covers residential ISP, mobile, business, education and government. Machine covers hosting, datacenter, VPN, Tor and relay where those verdicts are available. Unknown, private, carrier-grade NAT and ambiguous enterprise gateways appear only in the unfiltered classification view. Network labels cannot determine who or what sent an individual request.

IP links open BGP Tools, IPFinal or IPLark and ASN links open BGP Tools, each in a new tab. The app sends no third-party lookup requests. Visiting a link shares the selected address or ASN with that provider.

## Screenshots, cropping and image privacy

In the uploader, select **Take screenshot** and choose an entire monitor, a window, or a tab from the browser's sharing prompt. Surface choices depend on the browser and operating system. Screen capture requires a secure context and a supported desktop browser. If capture is unavailable, denied, or blocked by policy, upload a screenshot file instead. **Crop selected file** also works on ordinary uploads. Capture shares no audio and stops once the first frame has been copied. Drag on the image or enter exact source pixel coordinates. Review the preview, choose **Use this crop**, then select **Upload**. Canceling a file crop leaves the selected file available for an ordinary upload.

Cropping runs locally. The prepared PNG contains only the selected pixels at their original raster dimensions, with fully transparent RGB cleared. The app does not persist a crop source or send it to the server. Cropping cannot remove sensitive details visible inside the selected area.

Every new upload, including direct multipart uploads, is decoded and saved as a single truecolor PNG. Supported EXIF orientation in JPEG, PNG and WebP is applied before writing. The encoder retains only the PNG header, image data and end marker. Embedded EXIF, GPS, comments, thumbnails, ICC profiles, optional color tags and other ancillary data are discarded. GD decodes to RGB without ICC color management, so wide-gamut colors may change. Animation is flattened to a still frame when supported by GD, or rejected if it cannot be decoded. The 5 MiB limit applies to both the source file and the clean PNG. Existing images retain their original stored bytes.

You can also drop one JPEG, PNG, or WebP file on the uploader or paste an image with Ctrl+V or Cmd+V. Focus the drop zone when pasting. Text fields keep their normal paste behavior. The **Paste image** button appears in browsers that support clipboard reads and requests access only when clicked. If the browser blocks access, use the keyboard shortcut or file picker. The app ignores dropped links and HTML. Review the local preview, crop or remove the image, and choose **Upload** when ready.

Country filtering defaults to **Any displayed country** on both visitor views. A code matches any labeled IP geolocation, IP registered country or ASN operator base value. Select a specific country basis to restrict the match to that field. Codes accept lowercase and surrounding spaces. Without a local country MMDB, the IP fields may be unavailable while OpenASN still supplies the ASN operator base. The app never uses that operator value as IP geolocation. Refresh the local datasets to populate available fields for historical visitors.

## Cloudflare visitor location

For an existing v2 deployment, import `migrations/2.4.0-cloudflare.sql` before rolling out v2.4.0. The migration only creates a new table. Fresh deployments already include it in `schema.sql`.

Enable Cloudflare's **Add visitor location headers** managed transform and keep the app's verified Cloudflare visitor-IP path enabled. Direct connections and unverified peers cannot supply these fields. A trusted EasyPanel setup must still route from Traefik directly to an app task and verify Traefik's appended peer. Keep Cloudflare in control of the location headers and avoid Workers or other rules that copy client input into them.

The admin shows Cloudflare's approximate IP estimate and its observation time separately from local MMDB and ASN countries. The latest valid snapshot per visitor can be used in either analytics view. Country search can include Cloudflare explicitly, and city and continent filters match Cloudflare's snapshot. Repeat visits can populate missing data. Older records have no inferred location, and a date filter applies to the association rather than the location snapshot. A request with no usable location fields leaves the last snapshot intact. Location estimates can be absent or inaccurate and do not identify a physical address. Include the new table in retention and backup decisions.

[Cloudflare managed transforms](https://developers.cloudflare.com/rules/transform/managed-transforms/reference/#add-visitor-location-headers)

## Multiple image domains

Keep `APP_ORIGIN` (or `origin` in a private config) on the original admin HTTPS origin so existing passkeys remain valid. Set `APP_IMAGE_ORIGINS` to comma-separated HTTPS origins, such as `https://images2.example.com,https://images3.example.com`. If you maintain a private `config.php`, set `image_origins` to an array of strings or omit the key to use the environment. Aliases accept exact DNS names with HTTPS on the default port, without paths or wildcards. Configure TLS and a cache bypass for each hostname. The uploader's share controls list these origins, and all image endpoints keep the same source rules.

The configured admin page on an alias redirects to the primary admin without copying query parameters. Admin POSTs and passkey endpoints on aliases return 403. The app never uses a forwarded Host header for origin selection.

For Apache shared hosting or a host-preserving proxy, point each alias at the same document root and preserve the actual Host. When an Easypanel custom destination replaces the Host, keep the primary route pointed directly at `http://tasks.<service>:80` and set each configured alias route to `http://tasks.<service>:8080`. The second listener requires the same verified Traefik task and configured backend host as the primary listener. Publish neither backend listener directly. Add only the explicitly configured aliases in Easypanel. The primary and alias routers keep their own public TLS configuration.

[WebAuthn origin and RP verification](https://www.w3.org/TR/webauthn-3/) · [Traefik entry points](https://doc.traefik.io/traefik/reference/install-configuration/entrypoints/)
