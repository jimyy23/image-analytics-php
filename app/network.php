<?php
declare(strict_types=1);

defined('IMAGE_ANALYTICS') || exit;

const NETWORK_TYPES = [
    'residential_isp' => 'Residential ISP',
    'mobile' => 'Mobile',
    'business' => 'Business',
    'hosting' => 'Hosting / datacenter',
    'vpn' => 'VPN',
    'enterprise_gateway' => 'Enterprise gateway',
    'education' => 'Education',
    'government' => 'Government',
    'private' => 'Private / special',
    'cgnat' => 'Carrier-grade NAT',
    'unknown' => 'Unknown',
];

function dataset_dir(array $config): string
{
    return rtrim($config['dataset_dir'], '/');
}

function unknown_network(string $ip): array
{
    // OpenASN lookup policy 1 short-circuits these ranges before the database lookup.
    $type = 'unknown';
    if (strlen($ip) === 4) {
        $value = unpack('N', $ip)[1];
        $type = match (true) {
            $value >> 22 === 0x191 => 'cgnat', // 100.64.0.0/10
            in_array($value >> 24, [0, 10, 127], true),
            in_array($value >> 16, [0xa9fe, 0xc0a8], true),
            $value >> 20 === 0xac1,
            $value >> 29 === 7 => 'private',
            default => 'unknown',
        };
    } elseif ($ip === str_repeat("\0", 15) . "\1"
        || (ord($ip[0]) & 0xfe) === 0xfc
        || (ord($ip[0]) === 0xfe && (ord($ip[1]) & 0xc0) === 0x80)) {
        $type = 'private';
    }
    return [$type, null, null, null, null, null, null, null];
}

function readonly_sqlite(string $path): PDO
{
    $sqlite = new PDO('sqlite:' . $path, options: [
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $sqlite->exec('PRAGMA trusted_schema = OFF');
    return $sqlite;
}

function country_code(mixed $value): ?string
{
    return is_string($value) && preg_match('/\A[A-Z]{2}\z/D', $value) ? $value : null;
}

final class NetworkLookup
{
    private array $queries;
    private PDOStatement $operators;
    private ?MaxMind\Db\Reader $countries = null;

    public function __construct(string $generation)
    {
        $db = readonly_sqlite($generation . '/openasn.sqlite');
        foreach ([4, 6] as $family) {
            $this->queries[$family] = $db->prepare("SELECT core_verdict, asn, as_org, category, network_role FROM (
                SELECT * FROM v$family WHERE start <= ? ORDER BY start DESC LIMIT 1
            ) AS candidate WHERE end >= ?");
        }
        $operators = readonly_sqlite($generation . '/operators.sqlite');
        $this->operators = $operators->prepare('SELECT country FROM operators WHERE asn = ?');

        if (is_file($generation . '/country.mmdb')) {
            require_once dirname(__DIR__) . '/vendor/autoload.php';
            $this->countries = new MaxMind\Db\Reader($generation . '/country.mmdb');
        }
    }

    public function lookup(string $ip): array
    {
        $network = unknown_network($ip);
        if ($network[0] !== 'unknown') {
            return $network;
        }

        $ipv4 = strlen($ip) === 4;
        $key = $ipv4 ? unpack('N', $ip)[1] : $ip;
        $type = $ipv4 ? PDO::PARAM_INT : PDO::PARAM_LOB;
        $query = $this->queries[$ipv4 ? 4 : 6];
        $query->bindValue(1, $key, $type);
        $query->bindValue(2, $key, $type);
        $query->execute();
        $result = $query->fetch(PDO::FETCH_NUM);
        $query->closeCursor();
        if ($result) {
            array_splice($network, 0, 5, $result);
            if ($network[1] !== null) {
                $this->operators->execute([$network[1]]);
                $network[5] = $this->operators->fetchColumn() ?: null;
                $this->operators->closeCursor();
            }
        }
        if ($this->countries) {
            $location = $this->countries->get(inet_ntop($ip));
            $network[6] = country_code($location['country']['iso_code'] ?? null);
            $network[7] = country_code($location['registered_country']['iso_code'] ?? null);
        }
        return $network;
    }
}
