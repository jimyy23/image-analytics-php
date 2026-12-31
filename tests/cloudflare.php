<?php
declare(strict_types=1);

define('IMAGE_ANALYTICS', true);
require __DIR__ . '/../app/http.php';
require __DIR__ . '/../app/images.php';
require __DIR__ . '/../app/cloudflare.php';

$_SERVER = [
    'APP_PEER' => '127.0.0.1',
    'HTTP_X_FORWARDED_FOR' => '192.0.2.4, 173.245.48.1',
    'HTTP_CF_CONNECTING_IP' => '192.0.2.1',
    'HTTP_CF_IPCOUNTRY' => 'US',
    'HTTP_CF_IPCITY' => 'São Paulo',
    'HTTP_CF_IPCONTINENT' => 'NA',
    'HTTP_CF_REGION' => 'New York',
    'HTTP_CF_REGION_CODE' => 'NY',
    'HTTP_CF_METRO_CODE' => '501',
    'HTTP_CF_POSTAL_CODE' => '10001',
    'HTTP_CF_TIMEZONE' => 'America/New_York',
    'HTTP_CF_IPLATITUDE' => '0',
    'HTTP_CF_IPLONGITUDE' => '-180',
];
assert(client_ip(true, 'localhost', $verified) === '192.0.2.1' && $verified);
assert(count(array_filter(cloudflare_location($_SERVER), static fn ($v) => $v !== null)) === 10);
$_SERVER['HTTP_X_FORWARDED_FOR'] = '173.245.48.1, 192.0.2.4';
assert(client_ip(true, 'localhost', $verified) === '192.0.2.4' && !$verified);
$_SERVER['APP_PEER'] = '10.11.0.4';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '173.245.48.1';
assert(client_ip(true, 'localhost', $verified) === '10.11.0.4' && !$verified);
$_SERVER['APP_PEER'] = '2606:4700::1';
assert(client_ip(true, '', $verified) === '192.0.2.1' && $verified);
assert(client_ip(false, '', $verified) === '2606:4700::1' && !$verified);
$_SERVER['HTTP_CF_CONNECTING_IP'] = '192.0.2.1, 192.0.2.2';
assert(client_ip(true, '', $verified) === '2606:4700::1' && !$verified);
assert(cloudflare_location([
    'HTTP_CF_IPCITY' => "invalid\xff",
    'HTTP_CF_IPCOUNTRY' => 'XX',
    'HTTP_CF_IPCONTINENT' => 'ZZ',
    'HTTP_CF_REGION' => '<script>',
    'HTTP_CF_REGION_CODE' => ['bad'],
    'HTTP_CF_METRO_CODE' => '1,2',
    'HTTP_CF_POSTAL_CODE' => "12\n34",
    'HTTP_CF_TIMEZONE' => 'Not/AZone',
    'HTTP_CF_IPLATITUDE' => '90.01',
    'HTTP_CF_IPLONGITUDE' => '-180.01',
]) === []);
echo "Cloudflare trust and location tests passed.\n";
