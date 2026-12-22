<?php

namespace App\Services\Captcha;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Verifikasi captcha server-side untuk form auth (register, lupa password,
 * reset password). Mendukung ReCaptcha v2 dan Cloudflare Turnstile; bila
 * keduanya aktif (DB tidak konsisten) ReCaptcha diprioritaskan.
 *
 * Konfigurasi dibaca langsung dari website_config tanpa cache agar perubahan
 * admin langsung berlaku. Bila captcha nonaktif semua verifikasi lolos tanpa
 * memanggil HTTP. Bila konfigurasi gagal dibaca (query error), verifikasi
 * fail-closed: verify() mengembalikan false alih-alih menganggap captcha
 * nonaktif.
 */
class CaptchaVerifier
{
    private const RECAPTCHA_VERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    private const TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** @var list<string> */
    private const CONFIG_KEYS = [
        'captcha_is_true',
        'recaptcha_site_key',
        'recaptcha_secret_key',
        'turnstile_is_true',
        'turnstile_site_key',
        'turnstile_secret_key',
    ];

    /** @return 'recaptcha'|'turnstile'|null */
    public function type(): ?string
    {
        $config = $this->config();

        if ($config === null) {
            return null;
        }

        return $this->resolveType($config);
    }

    public function isEnabled(): bool
    {
        return $this->type() !== null;
    }

    public function siteKey(): ?string
    {
        $config = $this->config();

        if ($config === null) {
            return null;
        }

        $type = $this->resolveType($config);

        if ($type === 'recaptcha') {
            return (string) ($config['recaptcha_site_key'] ?? '');
        }

        if ($type === 'turnstile') {
            return (string) ($config['turnstile_site_key'] ?? '');
        }

        return null;
    }

    public function verify(?string $token, ?string $ip = null): bool
    {
        $config = $this->config();

        // Fail-closed: konfigurasi tidak tersedia berarti captcha tidak bisa
        // dipastikan nonaktif, jadi tolak alih-alih meloloskan.
        if ($config === null) {
            return false;
        }

        $type = $this->resolveType($config);

        if ($type === null) {
            return true;
        }

        $token = trim((string) $token);

        if ($token === '') {
            return false;
        }

        if ($type === 'recaptcha') {
            $url = self::RECAPTCHA_VERIFY_URL;
            $secret = (string) ($config['recaptcha_secret_key'] ?? '');
        } else {
            $url = self::TURNSTILE_VERIFY_URL;
            $secret = (string) ($config['turnstile_secret_key'] ?? '');
        }

        $payload = [
            'secret' => $secret,
            'response' => $token,
        ];

        if ($ip !== null && trim($ip) !== '') {
            $payload['remoteip'] = $ip;
        }

        try {
            $response = Http::asForm()
                ->timeout(10)
                ->post($url, $payload);

            $json = $response->json();

            return is_array($json) && (bool) ($json['success'] ?? false);
        } catch (Throwable $e) {
            Log::warning('Captcha verification request failed.', [
                'type' => $type,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @return array<string, mixed>|null null bila query konfigurasi gagal.
     */
    private function config(): ?array
    {
        try {
            return DB::table('website_config')
                ->whereIn('name', self::CONFIG_KEYS)
                ->pluck('value', 'name')
                ->all();
        } catch (Throwable $e) {
            Log::warning('Captcha configuration could not be loaded; failing closed.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @return 'recaptcha'|'turnstile'|null
     */
    private function resolveType(array $config): ?string
    {
        if ((string) ($config['captcha_is_true'] ?? '') === 'on') {
            return 'recaptcha';
        }

        if ((string) ($config['turnstile_is_true'] ?? '') === 'on') {
            return 'turnstile';
        }

        return null;
    }
}
