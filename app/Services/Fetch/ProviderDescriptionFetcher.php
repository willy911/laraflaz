<?php

namespace App\Services\Fetch;

use App\Models\ApiService;
use App\Support\SafeOutboundUrl;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Pengambil deskripsi layanan provider dari endpoint deskripsi standar
 * Perfect Panel: {scheme}://{host}[:port]/services/get-service-description/{id}.
 *
 * Porting perilaku ProviderServicesFetcher (wuzzuser) tanpa menambah kolom
 * konfigurasi di schema api_service. Semua kegagalan HTTP/exception bersifat
 * non-fatal: pemanggil selalu menerima hasil parsial atau array kosong.
 */
class ProviderDescriptionFetcher
{
    public const MAX_REQUESTS = 300;

    public const CONCURRENCY = 20;

    public const TIMEOUT = 5;

    public const MAX_TOTAL_SECONDS = 15;

    public const SCRAPE_TIMEOUT = 20;

    public const MAX_SCRAPE_BYTES = 12000000;

    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';

    /**
     * Bangun template URL endpoint deskripsi per-layanan standar platform dari
     * base URL layanan provider. MURNI STATIS (tanpa DB/HTTP/model).
     *
     * Hanya scheme + host (+ port) yang dipertahankan; path (mis. versi API),
     * query, fragment, dan userinfo dibuang. Bentuk tanpa skema yang diawali
     * host diperlakukan sebagai https. Path relatif murni, skema selain
     * http/https, host kosong, dan string sampah ditolak (null) — tanpa
     * mengasumsikan domain/provider tertentu.
     *
     * @return string|null `{scheme}://{host}[:{port}]/services/get-service-description/{id}` atau null bila tidak valid.
     */
    public static function buildPerfectPanelDescriptionUrlTemplate(?string $endpoint): ?string
    {
        if ($endpoint === null) {
            return null;
        }

        $endpoint = trim($endpoint);

        if ($endpoint === '' || preg_match('/\s/', $endpoint)) {
            return null;
        }

        // Path relatif murni (termasuk bentuk protocol-relative) tidak punya host.
        if (str_starts_with($endpoint, '/')) {
            return null;
        }

        $candidate = $endpoint;
        $hadScheme = false;

        if (preg_match('#^([a-zA-Z][a-zA-Z0-9+.-]*)://#', $endpoint, $matches)) {
            $hadScheme = true;

            if (! in_array(strtolower($matches[1]), ['http', 'https'], true)) {
                return null;
            }
        } elseif (str_contains($endpoint, '://')) {
            return null;
        } else {
            // Tanpa skema hanya bentuk host[:port][/...] yang diterima. Titik dua
            // yang bukan pemisah port berarti skema tanpa "//" dan ditolak.
            if (preg_match('~^[a-zA-Z][a-zA-Z0-9+.-]*:(?!\d+(?:[/?#]|$))~', $endpoint)) {
                return null;
            }

            $candidate = 'https://'.$endpoint;
        }

        $parts = parse_url($candidate);

        if ($parts === false || empty($parts['host']) || empty($parts['scheme'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $port = $parts['port'] ?? null;

        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        $host = trim($parts['host']);
        $hostForUrl = null;

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $ip = substr($host, 1, -1);

            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }

            $hostForUrl = '['.strtolower($ip).']';
        } elseif (str_contains($host, ':')) {
            // parse_url dapat mengembalikan IPv6 tanpa kurung siku.
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }

            $hostForUrl = '['.strtolower($host).']';
        } else {
            $host = strtolower(rtrim($host, '.'));

            if ($host === '') {
                return null;
            }

            $isIp = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
            $isLocalhost = $host === 'localhost';
            $validHostname = preg_match(
                '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/',
                $host
            ) === 1;

            // Quad numerik yang bukan IP valid (mis. oktet di luar rentang) ditolak.
            if (! $isIp && preg_match('/^[\d.]+$/', $host)) {
                return null;
            }

            if (! $isIp && ! $validHostname) {
                return null;
            }

            // Bentuk tanpa skema wajib berupa host sungguhan: IP, localhost,
            // atau nama ber-titik — kata tunggal bukan host.
            if (! $hadScheme && ! $isIp && ! $isLocalhost && ! str_contains($host, '.')) {
                return null;
            }

            $hostForUrl = $host;
        }

        $portPart = $port !== null ? ':'.$port : '';

        return $scheme.'://'.$hostForUrl.$portPart.'/services/get-service-description/{id}';
    }

    /**
     * Bangun URL halaman daftar layanan provider (`/services`) dari base URL
     * layanan. MURNI STATIS (tanpa DB/HTTP/model).
     *
     * Scheme + host (+ port) dipertahankan dari template deskripsi standar
     * Perfect Panel; bila endpoint tidak valid/tidak bisa diturunkan => null.
     */
    public static function buildServicesPageUrl(?string $endpoint): ?string
    {
        $template = static::buildPerfectPanelDescriptionUrlTemplate($endpoint);
        $suffix = '/services/get-service-description/{id}';

        if ($template === null || ! str_ends_with($template, $suffix)) {
            return null;
        }

        return substr($template, 0, -strlen($suffix)).'/services';
    }

    /**
     * Apakah endpoint layanan bisa diturunkan menjadi template endpoint
     * deskripsi standar Perfect Panel. MURNI STATIS (tanpa DB/HTTP/model).
     */
    public static function supportsDescriptionFetch(?string $endpoint): bool
    {
        return static::buildPerfectPanelDescriptionUrlTemplate($endpoint) !== null;
    }

    /**
     * Payload endpoint deskripsi standar platform dianggap valid HANYA bila
     * berupa array dengan key `description` bernilai string (termasuk kosong)
     * atau null. MURNI STATIS (tanpa DB/HTTP/model).
     */
    public static function isPerfectPanelDescriptionPayload(mixed $payload): bool
    {
        return is_array($payload)
            && array_key_exists('description', $payload)
            && (is_string($payload['description']) || $payload['description'] === null);
    }

    /**
     * Normalisasi deskripsi dari provider menjadi teks polos dengan newline:
     * - Entity HTML umum di-decode (tanpa membuka celah tag baru).
     * - Tag <br>, <br/>, <br /> (case-insensitive, dengan atribut) -> newline.
     * - Tag <p>...</p> -> newline (paragraf).
     * - Maksimal satu baris kosong berurutan, whitespace per baris dirapikan.
     * - Null bila hasil akhir kosong.
     */
    public function normalizeDescription(?string $description): ?string
    {
        if ($description === null) {
            return null;
        }

        $text = $description;

        // Decode entity dulu agar &lt;br&gt; ikut tertangani; hanya entity aman
        // yang dikembalikan (htmlspecialchars dengan flag entitas dikutip).
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // <br> varian apa pun (+ whitespace/newline setelahnya) -> SATU newline,
        // agar "<br />\n" dari provider tidak menjadi baris kosong ganda.
        $text = preg_replace('/<br\s*\/?>\s*(?:\r\n|\r|\n)?/i', "\n", $text) ?? $text;

        // </p> atau <p> -> newline (paragraf).
        $text = preg_replace('/<\/p\s*>|<p\b[^>]*>/i', "\n", $text) ?? $text;

        // Lepas tag HTML lain yang tersisa (tag dibuang, bukan dieksekusi).
        $text = strip_tags($text);

        // Normalisasi whitespace per baris + newline maksimal ganda.
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $lines = array_map(fn ($line) => trim((string) $line), $lines);

        $result = [];
        $blank = 0;

        foreach ($lines as $line) {
            if ($line === '') {
                $blank++;

                if ($blank > 1) {
                    continue; // maksimal satu baris kosong berurutan
                }

                $result[] = '';

                continue;
            }

            $blank = 0;
            $result[] = $line;
        }

        $text = implode("\n", $result);

        return trim($text) === '' ? null : trim($text);
    }

    /**
     * Ekstrak map [service_id => deskripsi mentah] dari daftar layanan respons
     * API provider berdasarkan key konfigurasi layanan. MURNI STATIS (tanpa
     * DB/HTTP/model).
     *
     * Id dan deskripsi dibaca dari `$config->service_id_key` dan
     * `$config->description_key` (trim). Key id kosong/`-` -> tidak ada item
     * yang bisa diekstrak (array kosong). Key deskripsi kosong/`-` -> semua
     * deskripsi mentah null. Item bukan array atau tanpa id scalar valid
     * dilewati. Bila `$onlyIds` diisi, hanya id yang ada di daftar itu yang
     * diambil (perbandingan string setelah trim).
     *
     * @param  iterable<mixed>  $services
     * @param  array<int, mixed>|null  $onlyIds
     * @return array<string, string|null> map [string id => string|null]
     */
    public static function extractRawDescriptions(ApiService $config, iterable $services, ?array $onlyIds = null): array
    {
        $rawIdKey = $config->service_id_key;

        if (! is_scalar($rawIdKey)) {
            return [];
        }

        $idKey = trim((string) $rawIdKey);

        if ($idKey === '' || $idKey === '-') {
            return [];
        }

        $rawDescKey = $config->description_key;
        $descKey = is_scalar($rawDescKey) ? trim((string) $rawDescKey) : '';

        if ($descKey === '' || $descKey === '-') {
            $descKey = null;
        }

        $allowed = null;

        if ($onlyIds !== null) {
            $allowed = [];

            foreach ($onlyIds as $onlyId) {
                if (! is_scalar($onlyId)) {
                    continue;
                }

                $normalized = trim((string) $onlyId);

                if ($normalized === '') {
                    continue;
                }

                $allowed[$normalized] = true;
            }
        }

        $rawDescriptions = [];

        foreach ($services as $item) {
            if (! is_array($item)) {
                continue;
            }

            $rawId = $item[$idKey] ?? null;

            if (! is_scalar($rawId)) {
                continue;
            }

            $id = trim((string) $rawId);

            if ($id === '') {
                continue;
            }

            if ($allowed !== null && ! isset($allowed[$id])) {
                continue;
            }

            $description = $descKey !== null ? ($item[$descKey] ?? null) : null;

            $rawDescriptions[$id] = is_scalar($description) ? (string) $description : null;
        }

        return $rawDescriptions;
    }

    /**
     * Pintu tunggal resolusi deskripsi dari map deskripsi mentah: normalisasi
     * tiap deskripsi dan lengkapi yang kosong/placeholder `-` dari sumber
     * tambahan (scrape/config atau endpoint per-ID), dengan prioritas yang sama
     * seperti fillMissingDescriptions().
     *
     * @param  array<int|string, mixed>  $rawDescriptions  map [id => deskripsi mentah]
     * @return array<string, string> map [string id => deskripsi non-empty ternormalisasi]
     */
    public function resolveDescriptions(ApiService $config, array $rawDescriptions): array
    {
        $resolved = [];
        $missing = [];

        foreach ($rawDescriptions as $rawId => $rawDescription) {
            if (! is_scalar($rawId)) {
                continue;
            }

            $id = trim((string) $rawId);

            if ($id === '' || preg_match('/^\d+$/', $id) !== 1) {
                continue;
            }

            $normalized = $this->normalizeDescription(
                is_scalar($rawDescription) ? (string) $rawDescription : null
            );

            if ($normalized !== null && trim($normalized) !== '-') {
                $resolved[$id] = $normalized;
                unset($missing[$id]);

                continue;
            }

            if (! isset($resolved[$id])) {
                $missing[$id] = $id;
            }
        }

        if ($missing === []) {
            return $resolved;
        }

        $extra = $this->resolveMissingDescriptions($config, array_values($missing));

        foreach ($extra as $id => $description) {
            $key = is_scalar($id) ? trim((string) $id) : '';

            if (! isset($missing[$key]) || isset($resolved[$key])) {
                continue;
            }

            if (! is_string($description) || trim($description) === '' || trim($description) === '-') {
                continue;
            }

            $resolved[$key] = $description;
        }

        return $resolved;
    }

    /**
     * Pintu tunggal pre-pass deskripsi dari respons API: ekstrak deskripsi
     * mentah lalu normalisasi + lengkapi lewat resolveDescriptions().
     *
     * @param  iterable<mixed>  $services
     * @param  array<int, mixed>|null  $onlyIds
     * @return array<string, string> map [string id => deskripsi non-empty ternormalisasi]
     */
    public function resolveDescriptionsFromApi(ApiService $config, iterable $services, ?array $onlyIds = null): array
    {
        return $this->resolveDescriptions($config, static::extractRawDescriptions($config, $services, $onlyIds));
    }

    /**
     * Terapkan map deskripsi hasil resolusi ke item mapped berdasarkan
     * `service_id`. Hanya deskripsi string non-empty yang diterapkan.
     *
     * @param  array<int|string, mixed>  $mapped
     * @param  array<int|string, string>  $descriptions
     * @return int jumlah item mapped yang deskripsinya diperbarui.
     */
    public function applyResolvedDescriptions(array &$mapped, array $descriptions): int
    {
        $filled = 0;

        foreach ($mapped as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $rawId = $item['service_id'] ?? null;

            if (! is_scalar($rawId)) {
                continue;
            }

            $id = trim((string) $rawId);

            if ($id === '') {
                continue;
            }

            $description = $descriptions[$id] ?? null;

            if (! is_string($description) || trim($description) === '') {
                continue;
            }

            $mapped[$index]['description'] = $description;
            $filled++;
        }

        return $filled;
    }

    /**
     * Ambil deskripsi untuk daftar id layanan provider lewat endpoint standar
     * Perfect Panel secara batch (Http::pool) per chunk konkurensi.
     *
     * @param  array<int, mixed>  $serviceIds
     * @return array<int|string, string> map [service_id => deskripsi non-empty ternormalisasi]
     */
    public function descriptionsForIds(ApiService $config, array $serviceIds): array
    {
        $descriptions = [];

        try {
            $endpoint = $config->end_point;
            $template = static::buildPerfectPanelDescriptionUrlTemplate(
                is_string($endpoint) ? $endpoint : (is_scalar($endpoint) ? (string) $endpoint : null)
            );

            if ($template === null) {
                return [];
            }

            $ids = $this->normalizeServiceIds($serviceIds);

            if ($ids === []) {
                return [];
            }

            // Validasi SSRF sekali pada template (placeholder {id} hanya ada di
            // path); id yang dipakai hanya digit sehingga URL final selalu
            // mengikuti authority yang sudah divalidasi ini.
            $safeTemplate = SafeOutboundUrl::assertSafeResolved($template);
            $templateUrl = $safeTemplate['url'];
            $pinnedOptions = $safeTemplate['options'];

            // Deadline wall-clock mencegah fatal "Maximum execution time of 30
            // seconds exceeded" pada web server (max_execution_time=30) saat
            // provider lambat/rate-limit membuat banyak chunk berurutan.
            $startedAt = microtime(true);
            $deadline = $startedAt + self::MAX_TOTAL_SECONDS;

            if (defined('LARAVEL_START')) {
                $elapsed = $startedAt - (float) LARAVEL_START;

                // LARAVEL_START bisa stale (mis. test runner lama): hanya pakai
                // bila selisihnya masuk akal, dan sisakan headroom 6 detik.
                if ($elapsed >= 0 && $elapsed < 30) {
                    $deadline = min($deadline, (float) LARAVEL_START + 30 - 6);
                }
            }

            foreach (array_chunk($ids, self::CONCURRENCY) as $chunk) {
                $remaining = $deadline - microtime(true);

                if ($remaining < 1.0) {
                    break; // kembalikan hasil parsial yang sudah terkumpul
                }

                $chunkTimeout = min(self::TIMEOUT, max(1.0, $remaining));
                $urls = [];

                foreach ($chunk as $id) {
                    $urls[$id] = str_replace('{id}', (string) $id, $templateUrl);
                }

                try {
                    $responses = Http::pool(function ($pool) use ($urls, $chunkTimeout, $pinnedOptions): void {
                        foreach ($urls as $url) {
                            $pool->as($url)
                                ->withOptions($pinnedOptions)
                                ->withHeaders([
                                    'User-Agent' => self::USER_AGENT,
                                    'X-Requested-With' => 'XMLHttpRequest',
                                ])
                                ->withoutRedirecting()
                                ->timeout($chunkTimeout)
                                ->get($url);
                        }
                    });
                } catch (Throwable) {
                    continue;
                }

                foreach ($responses as $url => $response) {
                    if (! $response instanceof Response || ! $response->successful()) {
                        continue;
                    }

                    $id = array_search($url, $urls, true);

                    if ($id === false) {
                        continue;
                    }

                    $payload = $response->json();

                    if (! static::isPerfectPanelDescriptionPayload($payload)) {
                        continue;
                    }

                    $normalized = $this->normalizeDescription($payload['description']);

                    if ($normalized !== null) {
                        $descriptions[$id] = $normalized;
                    }
                }
            }
        } catch (Throwable) {
            // Non-fatal: hasil parsial yang sudah terkumpul tetap dikembalikan.
        }

        return $descriptions;
    }

    /**
     * Isi deskripsi item mapped yang masih kosong/null/'-' dari endpoint
     * deskripsi standar Perfect Panel. Item yang sudah punya deskripsi
     * non-empty tidak diubah dan tidak ikut di-request.
     *
     * @param  array<int|string, mixed>  $mapped
     * @return int jumlah item yang deskripsinya berhasil terisi.
     */
    public function fillMissingDescriptions(ApiService $config, array &$mapped): int
    {
        $pending = [];
        $missingIds = [];

        foreach ($mapped as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $description = $item['description'] ?? null;
            $isMissing = $description === null
                || (is_string($description) && in_array(trim($description), ['', '-'], true));

            if (! $isMissing) {
                continue;
            }

            $rawId = $item['service_id'] ?? null;

            if (! is_scalar($rawId)) {
                continue;
            }

            $id = trim((string) $rawId);

            if ($id === '' || preg_match('/^\d+$/', $id) !== 1) {
                continue;
            }

            $pending[$index] = $id;
            $missingIds[] = $id;
        }

        if ($pending === []) {
            return 0;
        }

        $descriptions = $this->resolveMissingDescriptions($config, $missingIds);

        return $this->applyDescriptions($mapped, $pending, $descriptions);
    }

    /**
     * Ambil deskripsi untuk id yang kosong dari sumber tambahan, urut prioritas:
     * 1. Scrape config provider (satu request, scrape-only) bila aktif.
     * 2. Endpoint standar Perfect Panel per-ID (descriptionsForIds) bila tidak.
     *
     * @param  array<int, mixed>  $missingIds
     * @return array<string, string> map [string id => deskripsi non-empty ternormalisasi]
     */
    private function resolveMissingDescriptions(ApiService $config, array $missingIds): array
    {
        // Scrape bulk mengembalikan seluruh layanan dalam satu request, jadi
        // jangan potong id ke MAX_REQUESTS di sini; batas itu hanya untuk
        // fallback per-ID (descriptionsForIds).
        $ids = $this->normalizeServiceIds($missingIds, null);

        if ($ids === []) {
            return [];
        }

        $scrapeConfig = $this->resolveScrapeConfig($config);

        if ($scrapeConfig !== null) {
            $wanted = array_flip($ids);
            $descriptions = [];

            foreach ($this->scrapeDescriptions($config, $scrapeConfig) as $rawId => $description) {
                $id = is_scalar($rawId) ? trim((string) $rawId) : '';

                if ($id === '' || ! isset($wanted[$id])) {
                    continue;
                }

                if (! is_string($description) || trim($description) === '' || trim($description) === '-') {
                    continue;
                }

                $descriptions[$id] = $description;
            }

            return $descriptions;
        }

        return $this->descriptionsForIds($config, array_slice($ids, 0, self::MAX_REQUESTS));
    }

    /**
     * Terapkan map deskripsi ke item mapped yang masih pending.
     *
     * @param  array<int|string, mixed>  $mapped
     * @param  array<int|string, string>  $pending  map [index mapped => id layanan]
     * @param  array<int|string, string>  $descriptions
     * @return int jumlah item yang deskripsinya berhasil terisi.
     */
    private function applyDescriptions(array &$mapped, array $pending, array $descriptions): int
    {
        $filled = 0;

        foreach ($pending as $index => $id) {
            $description = $descriptions[$id] ?? null;

            if (! is_string($description) || trim($description) === '') {
                continue;
            }

            $mapped[$index]['description'] = $description;
            $filled++;
        }

        return $filled;
    }

    /**
     * Resolve konfigurasi bulk scrape untuk provider. Map dibaca dari config
     * file lalu ditimpa oleh baris website_config `provider_description_scrape`
     * (JSON object). Entry dicari berdasarkan api_id, host end_point, lalu
     * end_point penuh. Null berarti provider memakai fallback per-ID.
     */
    private function resolveScrapeConfig(ApiService $config): ?array
    {
        $map = [];

        try {
            if (function_exists('config')) {
                $configured = config('flazpedia.provider_description_scrape', []);

                if (is_array($configured)) {
                    $map = $configured;
                }
            }
        } catch (Throwable) {
            $map = [];
        }

        try {
            $raw = DB::table('website_config')
                ->where('name', 'provider_description_scrape')
                ->value('value');

            if (is_string($raw) && trim($raw) !== '') {
                $decoded = json_decode($raw, true);

                if (is_array($decoded)) {
                    $map = array_replace($map, $decoded);
                }
            }
        } catch (Throwable) {
            // DB tidak tersedia / tabel belum ada: tetap pakai map config file.
        }

        if ($map === []) {
            return null;
        }

        $entry = $this->findScrapeEntry($map, $config);

        if ($entry === null) {
            return null;
        }

        if (array_key_exists('enabled', $entry) && ! filter_var($entry['enabled'], FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        return $this->normalizeScrapeConfig($entry, $config);
    }

    /**
     * Cari entry scrape array berdasarkan api_id, host end_point (lowercase),
     * lalu end_point trim.
     *
     * @param  array<int|string, mixed>  $map
     * @return array<string, mixed>|null
     */
    private function findScrapeEntry(array $map, ApiService $config): ?array
    {
        $candidates = [];
        $apiId = $config->api_id;

        if (is_scalar($apiId)) {
            $candidates[] = (string) $apiId;

            if (is_numeric($apiId)) {
                $candidates[] = (int) $apiId;
            }
        }

        $endpointRaw = $config->end_point;

        if (is_scalar($endpointRaw)) {
            $endpoint = trim((string) $endpointRaw);

            if ($endpoint !== '') {
                $host = $this->extractHostFromEndpoint($endpoint);

                if ($host !== null && $host !== '') {
                    $candidates[] = strtolower($host);
                }

                $candidates[] = $endpoint;
            }
        }

        foreach ($candidates as $key) {
            if (! array_key_exists($key, $map)) {
                continue;
            }

            $entry = $map[$key];

            if (is_array($entry)) {
                return $entry;
            }
        }

        return null;
    }

    private function extractHostFromEndpoint(string $endpoint): ?string
    {
        if (str_starts_with($endpoint, '/')) {
            return null;
        }

        $candidate = preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $endpoint)
            ? $endpoint
            : 'https://'.$endpoint;

        $host = parse_url($candidate, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : null;
    }

    /**
     * Normalisasi entry config scrape menjadi array siap pakai oleh
     * ProviderDescriptionScraper. Null bila konfigurasi tidak lengkap/tidak valid.
     *
     * @param  array<string, mixed>  $entry
     * @return array{url: string, mode: string, data_key: string, id_field: string, description_field: string, description_pattern: string, id_pattern: string}|null
     */
    private function normalizeScrapeConfig(array $entry, ApiService $config): ?array
    {
        $rawUrl = $entry['url'] ?? null;
        $url = is_scalar($rawUrl) ? trim((string) $rawUrl) : '';

        if ($url === '') {
            $endpoint = $config->end_point;
            $endpointString = is_string($endpoint)
                ? $endpoint
                : (is_scalar($endpoint) ? (string) $endpoint : null);
            $url = static::buildServicesPageUrl($endpointString);
        }

        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $url = trim($url);

        $rawDataKey = $entry['data_key'] ?? null;
        $dataKey = is_scalar($rawDataKey) ? trim((string) $rawDataKey) : '';

        $rawMode = $entry['mode'] ?? null;
        $mode = is_scalar($rawMode) ? strtolower(trim((string) $rawMode)) : '';

        if ($mode === '') {
            $mode = $dataKey !== '' ? 'json' : 'html';
        }

        if (! in_array($mode, ['json', 'html'], true)) {
            return null;
        }

        $rawIdField = $entry['id_field'] ?? null;
        $idField = is_scalar($rawIdField) ? trim((string) $rawIdField) : '';

        if ($idField === '') {
            $idField = 'id';
        }

        $rawDescriptionField = $entry['description_field'] ?? null;
        $descriptionField = is_scalar($rawDescriptionField) ? trim((string) $rawDescriptionField) : '';

        if ($descriptionField === '') {
            $descriptionField = 'description';
        }

        $rawDescriptionPattern = $entry['description_pattern'] ?? null;
        $descriptionPattern = is_scalar($rawDescriptionPattern) ? (string) $rawDescriptionPattern : '';

        $rawIdPattern = $entry['id_pattern'] ?? null;
        $idPattern = is_scalar($rawIdPattern) ? trim((string) $rawIdPattern) : '';

        if ($idPattern === '') {
            $idPattern = '\\d+';
        }

        if ($mode === 'json' && $dataKey === '') {
            return null;
        }

        if ($mode === 'html' && $descriptionPattern === '') {
            return null;
        }

        return [
            'url' => $url,
            'mode' => $mode,
            'data_key' => $dataKey,
            'id_field' => $idField,
            'description_field' => $descriptionField,
            'description_pattern' => $descriptionPattern,
            'id_pattern' => $idPattern,
        ];
    }

    /**
     * Scrape deskripsi seluruh layanan provider dalam SATU request ke halaman
     * `/services`, lalu normalisasi hasilnya menjadi map [id => deskripsi].
     * Semua kegagalan bersifat non-fatal (array kosong).
     *
     * @param  array{url: string, mode: string, data_key: string, id_field: string, description_field: string, description_pattern: string, id_pattern: string}  $scrapeConfig
     * @return array<int|string, string>
     */
    private function scrapeDescriptions(ApiService $config, array $scrapeConfig): array
    {
        try {
            $url = isset($scrapeConfig['url']) && is_scalar($scrapeConfig['url'])
                ? trim((string) $scrapeConfig['url'])
                : '';

            if ($url === '') {
                return [];
            }

            $safe = SafeOutboundUrl::assertSafeResolved($url);
            $url = $safe['url'];
            $pinnedOptions = $safe['options'];

            $timeout = (float) self::SCRAPE_TIMEOUT;

            if (defined('LARAVEL_START')) {
                $now = microtime(true);
                $elapsed = $now - (float) LARAVEL_START;

                if ($elapsed >= 0 && $elapsed < 30) {
                    $remaining = (float) LARAVEL_START + 30 - 6 - $now;

                    if ($remaining < 1.0) {
                        return [];
                    }

                    $timeout = max(1.0, min($timeout, $remaining));
                }
            }

            $response = Http::withOptions($pinnedOptions)->withHeaders([
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'text/html,application/json;q=0.9,*/*;q=0.8',
            ])
                ->withoutRedirecting()
                ->timeout($timeout)
                ->get($url);

            if (! $response->successful()) {
                return [];
            }

            $body = $response->body();

            if ($body === '' || strlen($body) > self::MAX_SCRAPE_BYTES) {
                return [];
            }

            $raw = ProviderDescriptionScraper::extractFromBody($body, $scrapeConfig);
            $descriptions = [];

            foreach ($raw as $rawId => $rawDescription) {
                if (! is_scalar($rawId)) {
                    continue;
                }

                $id = trim((string) $rawId);

                if ($id === '' || preg_match('/^\d+$/', $id) !== 1) {
                    continue;
                }

                if (! is_scalar($rawDescription)) {
                    continue;
                }

                $normalized = $this->normalizeDescription((string) $rawDescription);

                if ($normalized !== null) {
                    $descriptions[$id] = $normalized;
                }
            }

            return $descriptions;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Filter id unik berupa digit (^\d+$). Batasi ke $limit item bila limit
     * diisi (default MAX_REQUESTS); null berarti tanpa batas (dipakai scrape).
     *
     * @param  array<int, mixed>  $serviceIds
     * @return list<string>
     */
    private function normalizeServiceIds(array $serviceIds, ?int $limit = self::MAX_REQUESTS): array
    {
        $ids = [];
        $seen = [];

        foreach ($serviceIds as $rawId) {
            if (! is_scalar($rawId)) {
                continue;
            }

            $id = trim((string) $rawId);

            if ($id === '' || preg_match('/^\d+$/', $id) !== 1 || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $ids[] = $id;

            if ($limit !== null && count($ids) >= $limit) {
                break;
            }
        }

        return $ids;
    }
}
