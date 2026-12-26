<?php

namespace App\Providers;

use App\Support\LegacyText;
use App\Support\WebsiteTags;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Kunci root URL ke APP_URL agar Host / X-Forwarded-Host request tidak
        // bisa menyisipkan domain penyerang ke URL yang dihasilkan (mis. link
        // reset password di email).
        $appUrl = config('app.url');

        if (is_string($appUrl) && trim($appUrl) !== '') {
            $parts = parse_url(trim($appUrl));
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = $parts['host'] ?? null;

            if (is_string($host) && $host !== '' && in_array($scheme, ['http', 'https'], true)) {
                URL::forceRootUrl(rtrim(trim($appUrl), '/'));
                URL::forceScheme($scheme);
            }
        }

        // Perbaiki mojibake teks legacy secara global saat model dibaca dari DB
        // (read-time, tanpa menulis balik ke database).
        //
        // Event "retrieved" Eloquent dikirim dengan nama kelas konkret model
        // (mis. "eloquent.retrieved: App\Models\Page"), sehingga listener global
        // harus memakai wildcard. Model::retrieved() hanya mendengar kelas Model.
        Event::listen('eloquent.retrieved: *', static function (string $eventName, array $payload): void {
            $model = $payload[0] ?? null;

            if (! $model instanceof Model) {
                return;
            }

            $attributes = $model->getAttributes();
            $changed = false;

            foreach ($attributes as $key => $value) {
                if (! is_string($value) || $value === '') {
                    continue;
                }

                $repaired = LegacyText::repairMojibake($value);

                if ($repaired !== $value) {
                    $attributes[$key] = $repaired;
                    $changed = true;
                }
            }

            if ($changed) {
                // true = sinkronkan original, sehingga save() tanpa perubahan
                // tidak menulis balik nilai hasil repair ke database.
                $model->setRawAttributes($attributes, true);
            }
        });

        // Tag tambahan owner dirender server-side di root Blade (bukan
        // lewat shared props Inertia). Komponen admin dikecualikan.
        View::composer('app', static function ($view): void {
            $page = $view->getData()['page'] ?? null;
            $component = null;

            if (is_array($page)) {
                $component = $page['component'] ?? null;
            } elseif (is_object($page)) {
                $component = $page->component ?? null;
            }

            $view->with(
                'websiteTags',
                WebsiteTags::forComponent(is_string($component) ? $component : null)
            );
        });

        $this->configureRateLimiters();
    }

    /**
     * Named rate limiter untuk route auth, AJAX legacy, API, dan endpoint berat.
     *
     * Key selalu deterministik dan identifier/token di-hash agar nilai sensitif
     * tidak tersimpan mentah di cache.
     */
    private function configureRateLimiters(): void
    {
        RateLimiter::for('api', function (Request $request): Limit {
            $ip = $this->clientIp($request);
            $isRead = in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true);

            return $isRead
                ? Limit::perMinute(60)->by('read|'.$ip)
                : Limit::perMinute(20)->by('write|'.$ip);
        });

        RateLimiter::for('login', function (Request $request): array {
            $ip = $this->clientIp($request);
            $username = $this->normalizedInput($request, 'username');

            return [
                Limit::perMinute(5)->by('user|'.$ip.'|'.$this->hashKey($username)),
                Limit::perMinute(20)->by('ip|'.$ip),
            ];
        });

        RateLimiter::for('admin-login', function (Request $request): array {
            $ip = $this->clientIp($request);
            $username = $this->normalizedInput($request, 'username');

            return [
                Limit::perMinute(5)->by('user|'.$ip.'|'.$this->hashKey($username)),
                Limit::perMinute(20)->by('ip|'.$ip),
            ];
        });

        RateLimiter::for('register', function (Request $request): array {
            $ip = $this->clientIp($request);
            $email = $this->normalizedInput($request, 'email');
            $identifier = $email !== '-' ? $email : $this->normalizedInput($request, 'username');

            return [
                Limit::perMinute(5)->by('identifier|'.$ip.'|'.$this->hashKey($identifier)),
                Limit::perMinute(10)->by('ip|'.$ip),
            ];
        });

        RateLimiter::for('password-forgot', function (Request $request): array {
            $ip = $this->clientIp($request);
            $email = $this->normalizedInput($request, 'email');
            $identifier = $email !== '-' ? $email : $this->normalizedInput($request, 'username');

            return [
                Limit::perMinute(5)->by('identifier|'.$ip.'|'.$this->hashKey($identifier)),
                Limit::perMinute(10)->by('ip|'.$ip),
            ];
        });

        RateLimiter::for('password-reset', function (Request $request): array {
            $ip = $this->clientIp($request);
            $email = $this->normalizedInput($request, 'email');
            $token = $request->input('token');

            if (! is_string($token) || trim($token) === '') {
                $routeToken = $request->route('token');
                $token = is_string($routeToken) ? $routeToken : '';
            }

            $identifier = $email !== '-'
                ? $email
                : (trim($token) !== '' ? 'token:'.trim($token) : '-');

            return [
                Limit::perMinute(5)->by('identifier|'.$ip.'|'.$this->hashKey($identifier)),
                Limit::perMinute(20)->by('ip|'.$ip),
            ];
        });

        RateLimiter::for('pin', function (Request $request): array {
            $ip = $this->clientIp($request);
            $userId = $request->user()?->getAuthIdentifier();

            if ($userId === null || $userId === '') {
                $userId = $this->normalizedInput($request, 'username');
            }

            if ($userId === '-') {
                $userId = $ip;
            }

            return [
                Limit::perMinute(5)->by('user|'.$ip.'|'.$this->hashKey((string) $userId)),
                Limit::perMinute(20)->by('ip|'.$ip),
            ];
        });

        RateLimiter::for('legacy-request', function (Request $request): Limit {
            return Limit::perMinute(60)->by('ip|'.$this->clientIp($request));
        });

        RateLimiter::for('legacy-write', function (Request $request): Limit {
            return Limit::perMinute(20)->by('ip|'.$this->clientIp($request));
        });

        RateLimiter::for('mani-status', function (Request $request): Limit {
            return Limit::perMinute(10)->by('ip|'.$this->clientIp($request));
        });
    }

    private function clientIp(Request $request): string
    {
        $ip = $request->ip();

        return is_string($ip) && $ip !== '' ? $ip : 'unknown';
    }

    private function normalizedInput(Request $request, string $field): string
    {
        $value = $request->input($field);

        if (is_array($value) || is_object($value)) {
            return '-';
        }

        $normalized = Str::lower(trim((string) $value));

        return $normalized === '' ? '-' : $normalized;
    }

    private function hashKey(string $value): string
    {
        return substr(hash('sha256', $value), 0, 32);
    }
}
