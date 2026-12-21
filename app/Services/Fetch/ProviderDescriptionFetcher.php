<?php

namespace App\Services\Fetch;

use App\Models\ApiService;
use App\Support\SafeOutboundUrl;
use Illuminate\Http\Client\Response;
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

            // Validasi SSRF sekali pada template dengan id probe; id yang dipakai
            // hanya digit sehingga URL final selalu mengikuti template ini.
            SafeOutboundUrl::assertSafe(str_replace('{id}', '1', $template));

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
                    $urls[$id] = str_replace('{id}', $id, $template);
                }

                try {
                    $responses = Http::pool(function ($pool) use ($urls, $chunkTimeout): void {
                        foreach ($urls as $url) {
                            $pool->as($url)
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

        $descriptions = $this->descriptionsForIds($config, $missingIds);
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
     * Filter id unik berupa digit (^\d+$) dan batasi MAX_REQUESTS per panggilan.
     *
     * @param  array<int, mixed>  $serviceIds
     * @return list<string>
     */
    private function normalizeServiceIds(array $serviceIds): array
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

            if (count($ids) >= self::MAX_REQUESTS) {
                break;
            }
        }

        return $ids;
    }
}
