<?php

namespace App\Providers;

use App\Support\LegacyText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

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
    }
}
