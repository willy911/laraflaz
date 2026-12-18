<?php

namespace App\Services\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Unggah gambar ke CDN S3-compatible (AWS S3 / Cloudflare R2) memakai
 * konfigurasi website_config. Request ditandatangani manual dengan AWS
 * Signature Version 4 (tidak menambah dependency SDK).
 *
 * Bila konfigurasi belum lengkap atau unggahan gagal, method upload()
 * mengembalikan null agar pemanggil dapat fallback ke storage lokal.
 * Secret/Authorization tidak pernah ditulis ke log atau URL.
 */
class ImageUploadService
{
    /** @var list<string> */
    private const REQUIRED_KEYS = [
        'cdn_url',
        'cdn_endpoint',
        'cdn_bucket',
        'cdn_access_key_id',
        'cdn_secret_access_key',
    ];

    public function isConfigured(): bool
    {
        return $this->configuration() !== null;
    }

    /**
     * Upload berkas ke CDN. Mengembalikan URL publik penuh bila berhasil,
     * atau null bila CDN belum dikonfigurasi / gagal (tanpa melempar).
     */
    public function upload(UploadedFile $file, string $directory): ?string
    {
        $config = $this->configuration();

        if ($config === null) {
            return null;
        }

        $key = '';

        try {
            $realPath = $file->getRealPath();

            if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
                return null;
            }

            $bytes = file_get_contents($realPath);

            if ($bytes === false) {
                return null;
            }

            $mime = $file->getMimeType() ?: 'application/octet-stream';

            $ext = strtolower((string) $file->getClientOriginalExtension());

            if ($ext === '' || preg_match('/^[a-z0-9]+$/', $ext) !== 1) {
                $ext = strtolower((string) $file->extension());
            }

            if ($ext === '' || preg_match('/^[a-z0-9]+$/', $ext) !== 1) {
                $ext = 'img';
            }

            $name = bin2hex(random_bytes(16)).'.'.$ext;
            $directory = trim(str_replace('\\', '/', $directory), '/');
            $key = $directory === '' ? $name : $directory.'/'.$name;

            $encodedKey = $this->encodeKey($key);
            $encodedBucket = rawurlencode($config['bucket']);

            $endpoint = rtrim($config['endpoint'], '/');
            $parsed = parse_url($endpoint);

            if (! is_array($parsed) || ! isset($parsed['host']) || $parsed['host'] === '') {
                return null;
            }

            $host = (string) $parsed['host'];

            if (isset($parsed['port'])) {
                $host .= ':'.(int) $parsed['port'];
            }

            $basePath = rtrim((string) ($parsed['path'] ?? ''), '/');
            $canonicalUri = $basePath.'/'.$encodedBucket.'/'.$encodedKey;
            $requestUrl = $endpoint.'/'.$encodedBucket.'/'.$encodedKey;

            $authorization = $this->authorization(
                $config,
                $host,
                $canonicalUri,
                $mime,
                $bytes
            );

            $payloadHash = hash('sha256', $bytes);

            $response = Http::withHeaders([
                'Authorization' => $authorization['header'],
                'x-amz-date' => $authorization['amzDate'],
                'x-amz-content-sha256' => $payloadHash,
                'Content-Type' => $mime,
            ])->withBody($bytes, $mime)->timeout(30)->put($requestUrl);

            if (! $response->successful()) {
                Log::warning('CDN image upload failed.', [
                    'status' => $response->status(),
                    'key' => $key,
                ]);

                return null;
            }

            return rtrim($config['url'], '/').'/'.$encodedKey;
        } catch (Throwable $exception) {
            Log::warning('CDN image upload error.', [
                'error' => $exception::class,
                'key' => $key,
            ]);

            return null;
        }
    }

    /**
     * @return array{url: string, endpoint: string, bucket: string, region: string, access_key: string, secret: string}|null
     */
    private function configuration(): ?array
    {
        try {
            $rows = DB::table('website_config')
                ->whereIn('name', array_merge(self::REQUIRED_KEYS, ['cdn_region']))
                ->pluck('value', 'name');
        } catch (Throwable) {
            return null;
        }

        $values = [];

        foreach (self::REQUIRED_KEYS as $key) {
            $value = $rows->get($key);
            $value = is_string($value) ? trim($value) : '';

            if ($value === '') {
                return null;
            }

            $values[$key] = $value;
        }

        $region = $rows->get('cdn_region');
        $region = is_string($region) ? trim($region) : '';

        return [
            'url' => $values['cdn_url'],
            'endpoint' => $values['cdn_endpoint'],
            'bucket' => $values['cdn_bucket'],
            'region' => $region !== '' ? $region : 'auto',
            'access_key' => $values['cdn_access_key_id'],
            'secret' => $values['cdn_secret_access_key'],
        ];
    }

    private function encodeKey(string $key): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $key)));
    }

    /**
     * Bangun header Authorization AWS SigV4 untuk PUT objek S3 path-style.
     *
     * @param  array{url: string, endpoint: string, bucket: string, region: string, access_key: string, secret: string}  $config
     * @return array{header: string, amzDate: string}
     */
    private function authorization(
        array $config,
        string $host,
        string $canonicalUri,
        string $mime,
        string $bytes
    ): array {
        $payloadHash = hash('sha256', $bytes);
        $amzDate = gmdate('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $region = $config['region'];
        $service = 's3';
        $scope = "{$date}/{$region}/{$service}/aws4_request";

        $headers = [
            'content-type' => trim($mime),
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];
        ksort($headers);

        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name.':'.$value."\n";
        }

        $signedHeaders = implode(';', array_keys($headers));

        $canonicalRequest = "PUT\n{$canonicalUri}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
        $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$scope}\n".hash('sha256', $canonicalRequest);

        $signingKey = hash_hmac('sha256', $date, 'AWS4'.$config['secret'], true);
        $signingKey = hash_hmac('sha256', $region, $signingKey, true);
        $signingKey = hash_hmac('sha256', $service, $signingKey, true);
        $signingKey = hash_hmac('sha256', 'aws4_request', $signingKey, true);

        $signature = hash_hmac('sha256', $stringToSign, $signingKey);

        $header = "AWS4-HMAC-SHA256 Credential={$config['access_key']}/{$scope}, "
            ."SignedHeaders={$signedHeaders}, Signature={$signature}";

        return ['header' => $header, 'amzDate' => $amzDate];
    }
}
