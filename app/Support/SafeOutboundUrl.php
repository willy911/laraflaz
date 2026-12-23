<?php

namespace App\Support;

use InvalidArgumentException;
use Throwable;

/**
 * Validasi URL outbound yang dapat dikonfigurasi admin (endpoint provider
 * dan CDN) untuk mencegah SSRF.
 *
 * Aturan:
 *  - Hanya http/https, tanpa userinfo, tanpa whitespace/control character.
 *  - Host wajib; tolak localhost / *.localhost / localhost.localdomain /
 *    suffix .local, .internal, .home.arpa, metadata.google.internal.
 *  - Literal IP v4/v6 yang private/reserved/loopback/link-local/metadata
 *    ditolak (termasuk IPv4-mapped IPv6).
 *  - Hostname di-resolve (A/AAAA); SEMUA IP hasil resolve wajib publik.
 *    Tidak ada record = ditolak, KECUALI environment testing/phpunit untuk
 *    hostname berakhiran .test/.example (fixture test, tanpa DNS).
 *  - Allowlist opsional ($allowedHosts dan config flazpedia.outbound_allowed_hosts):
 *    host harus exact atau subdomain dari entry; wildcard (* / **) ditolak.
 *
 * Pesan exception generik dan tidak pernah memuat URL/secret.
 */
class SafeOutboundUrl
{
    /** @var list<string> */
    private const BLOCKED_V4_CIDRS = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '255.255.255.255/32',
    ];

    /** @var list<string> */
    private const BLOCKED_V6_CIDRS = [
        '::/128',
        '::/96',
        '::1/128',
        'fc00::/7',
        'fe80::/10',
        'ff00::/8',
        '2001:db8::/32',
    ];

    /** @var list<string> */
    private const BLOCKED_HOSTS = [
        'localhost',
        'localhost.localdomain',
        'metadata.google.internal',
        'home.arpa',
    ];

    /** @var list<string> */
    private const BLOCKED_HOST_SUFFIXES = [
        '.localhost',
        '.local',
        '.internal',
        '.home.arpa',
    ];

    private const GENERIC_ERROR = 'URL tidak valid atau tidak diizinkan.';

    /**
     * @param  list<string>  $allowedHosts
     */
    public static function isSafe(string $url, array $allowedHosts = []): bool
    {
        try {
            self::assertSafe($url, $allowedHosts);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @param  list<string>  $allowedHosts
     *
     * @throws InvalidArgumentException
     */
    public static function assertSafe(string $url, array $allowedHosts = []): string
    {
        return self::assertSafeResolved($url, $allowedHosts)['url'];
    }

    /**
     * Validasi URL outbound lalu kembalikan URL asli (trimmed) beserta host,
     * port, IP hasil resolusi yang sudah tervalidasi publik, dan opsi Guzzle
     * yang mem-pin koneksi ke IP tersebut (CURLOPT_RESOLVE) serta menonaktifkan
     * redirect. Resolusi DNS hanya dilakukan sekali di sini.
     *
     * @param  list<string>  $allowedHosts
     * @return array{url:string, host:string, port:int, ips:list<string>, options:array<string,mixed>}
     *
     * @throws InvalidArgumentException
     */
    public static function assertSafeResolved(string $url, array $allowedHosts = []): array
    {
        $trimmed = trim($url);

        if ($trimmed === '') {
            throw new InvalidArgumentException(self::GENERIC_ERROR);
        }

        if (preg_match('/[\x00-\x1F\x7F\s]/', $trimmed) === 1 || str_contains($trimmed, '\\')) {
            throw new InvalidArgumentException(self::GENERIC_ERROR);
        }

        $parsed = parse_url($trimmed);

        if (! is_array($parsed)) {
            throw new InvalidArgumentException(self::GENERIC_ERROR);
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException(self::GENERIC_ERROR);
        }

        // Tolak userinfo (user:pass@host) dalam bentuk apa pun.
        if (array_key_exists('user', $parsed) || array_key_exists('pass', $parsed)) {
            throw new InvalidArgumentException(self::GENERIC_ERROR);
        }

        $rawHost = (string) ($parsed['host'] ?? '');

        if ($rawHost === '') {
            throw new InvalidArgumentException(self::GENERIC_ERROR);
        }

        $host = strtolower($rawHost);
        $hostHasTrailingDot = str_ends_with($host, '.');

        if ($hostHasTrailingDot) {
            $host = rtrim($host, '.');
        }

        if ($host === '') {
            throw new InvalidArgumentException(self::GENERIC_ERROR);
        }

        $bareHost = $host;
        $bracketed = str_starts_with($host, '[') && str_ends_with($host, ']');

        if ($bracketed) {
            $bareHost = substr($host, 1, -1);
        }

        if (filter_var($bareHost, FILTER_VALIDATE_IP) !== false) {
            if (! $bracketed && filter_var($bareHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                // IPv6 literal tanpa bracket bukan URL valid.
                throw new InvalidArgumentException(self::GENERIC_ERROR);
            }

            if (self::isBlockedIp($bareHost)) {
                throw new InvalidArgumentException(self::GENERIC_ERROR);
            }

            $matchHost = $bareHost;
            $isLiteral = true;
            $ips = [$bareHost];
        } else {
            if ($bracketed || str_contains($host, '[') || str_contains($host, ']')) {
                throw new InvalidArgumentException(self::GENERIC_ERROR);
            }

            // Host numerik/hex (mis. 2130706433, 0x7f000001) bukan hostname publik.
            if (preg_match('/^(?:[0-9]+|0x[0-9a-f]+)$/i', $host) === 1) {
                throw new InvalidArgumentException(self::GENERIC_ERROR);
            }

            if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                throw new InvalidArgumentException(self::GENERIC_ERROR);
            }

            if (self::isBlockedHostname($host)) {
                throw new InvalidArgumentException(self::GENERIC_ERROR);
            }

            $isLiteral = false;
            $ips = [];

            if (self::isTestingFixtureHost($host)) {
                // Fixture test (.test/.example) diizinkan tanpa DNS hanya
                // saat environment testing/phpunit.
            } else {
                $resolved = self::resolveHostIps($host);

                if ($resolved === []) {
                    throw new InvalidArgumentException(self::GENERIC_ERROR);
                }

                foreach ($resolved as $ip) {
                    if (filter_var($ip, FILTER_VALIDATE_IP) === false || self::isBlockedIp($ip)) {
                        throw new InvalidArgumentException(self::GENERIC_ERROR);
                    }
                }

                $ips = array_values(array_unique($resolved));
            }

            $matchHost = $host;
        }

        self::assertAllowedHost($matchHost, $allowedHosts);

        $port = isset($parsed['port']) ? (int) $parsed['port'] : ($scheme === 'https' ? 443 : 80);

        // Host FQDN dengan trailing dot harus memakai bentuk yang sama dengan
        // kunci CURLOPT_RESOLVE; bila tidak, pinning tidak akan berlaku dan
        // cURL bebas me-resolve ulang DNS (celah DNS rebinding).
        $requestUrl = $trimmed;

        if ($hostHasTrailingDot) {
            $requestUrl = $scheme.'://'.$host;

            if (isset($parsed['port'])) {
                $requestUrl .= ':'.(int) $parsed['port'];
            }

            $requestUrl .= (string) ($parsed['path'] ?? '');

            if (array_key_exists('query', $parsed)) {
                $requestUrl .= '?'.$parsed['query'];
            }

            if (array_key_exists('fragment', $parsed)) {
                $requestUrl .= '#'.$parsed['fragment'];
            }
        }

        $options = ['allow_redirects' => false];

        if (! $isLiteral && $ips !== [] && defined('CURLOPT_RESOLVE')) {
            $targets = [];

            foreach ($ips as $ip) {
                $targets[] = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                    ? '['.$ip.']'
                    : $ip;
            }

            // Satu entri per host:port dengan semua IP tervalidasi (format
            // libcurl: HOST:PORT:ADDRESS[,ADDRESS]); entri duplikat akan
            // saling menimpa di cache DNS libcurl.
            $options['curl'] = [CURLOPT_RESOLVE => [$host.':'.$port.':'.implode(',', $targets)]];
        }

        return [
            'url' => $requestUrl,
            'host' => $isLiteral ? $bareHost : $host,
            'port' => $port,
            'ips' => $ips,
            'options' => $options,
        ];
    }

    private static function isBlockedHostname(string $host): bool
    {
        if (in_array($host, self::BLOCKED_HOSTS, true)) {
            return true;
        }

        foreach (self::BLOCKED_HOST_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    private static function isTestingFixtureHost(string $host): bool
    {
        if (! str_ends_with($host, '.test') && ! str_ends_with($host, '.example')) {
            return false;
        }

        if (! function_exists('app') || ! app()->bound('env')) {
            return false;
        }

        try {
            return app()->environment(['testing', 'phpunit']);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    private static function resolveHostIps(string $host): array
    {
        $ips = [];

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        if (is_array($records)) {
            foreach ($records as $record) {
                if (! is_array($record)) {
                    continue;
                }

                $ip = $record['ip'] ?? $record['ipv6'] ?? null;

                if (is_string($ip) && $ip !== '') {
                    $ips[] = $ip;
                }
            }
        }

        $v4 = @gethostbynamel($host);

        if (is_array($v4)) {
            foreach ($v4 as $ip) {
                if (is_string($ip) && $ip !== '') {
                    $ips[] = $ip;
                }
            }
        }

        return array_values(array_unique($ips));
    }

    private static function isBlockedIp(string $ip): bool
    {
        $ip = trim($ip);

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return true;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            foreach (self::BLOCKED_V4_CIDRS as $cidr) {
                if (self::ipInCidr($ip, $cidr)) {
                    return true;
                }
            }

            return false;
        }

        $packed = @inet_pton($ip);

        if (! is_string($packed) || strlen($packed) !== 16) {
            return true;
        }

        // IPv4-mapped ::ffff:0:0/96: periksa IP v4 yang dipetakan.
        if (substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $mapped = @inet_ntop(substr($packed, 12, 4));

            if (! is_string($mapped)) {
                return true;
            }

            return self::isBlockedIp($mapped);
        }

        foreach (self::BLOCKED_V6_CIDRS as $cidr) {
            if (self::ipInCidr($ip, $cidr)) {
                return true;
            }
        }

        return false;
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);

        if (count($parts) !== 2) {
            return false;
        }

        [$subnet, $bits] = $parts;
        $bits = (int) $bits;

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);

        if (! is_string($ipBin) || ! is_string($subnetBin) || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;

        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        $remaining = $bits % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        if ($remaining === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remaining)) & 0xFF;

        return (ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    private static function assertAllowedHost(string $host, array $allowedHosts): void
    {
        $entries = [];
        $candidates = array_merge($allowedHosts, self::configAllowedHosts());

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                throw new InvalidArgumentException(self::GENERIC_ERROR);
            }

            $entry = trim($candidate);

            if ($entry === '') {
                continue;
            }

            if (str_contains($entry, '*') || str_contains($entry, '/') || str_contains($entry, ':')) {
                throw new InvalidArgumentException(self::GENERIC_ERROR);
            }

            $entry = strtolower($entry);

            if (str_ends_with($entry, '.')) {
                $entry = rtrim($entry, '.');
            }

            if ($entry === '') {
                throw new InvalidArgumentException(self::GENERIC_ERROR);
            }

            $entries[] = $entry;
        }

        if ($entries === []) {
            return;
        }

        foreach ($entries as $entry) {
            if ($host === $entry || str_ends_with($host, '.'.$entry)) {
                return;
            }
        }

        throw new InvalidArgumentException(self::GENERIC_ERROR);
    }

    /**
     * @return list<string>
     */
    private static function configAllowedHosts(): array
    {
        if (! function_exists('config')) {
            return [];
        }

        try {
            $configured = config('flazpedia.outbound_allowed_hosts', []);
        } catch (Throwable) {
            return [];
        }

        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }

        if (! is_array($configured)) {
            return [];
        }

        return array_values($configured);
    }
}
