<?php

namespace App\Services\Mail;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Terapkan konfigurasi SMTP dari tabel website_config ke config mail
 * Laravel secara runtime (meniru CI MY_Controller::send_mail()).
 *
 * Pemetaan kunci website_config -> config('mail...'):
 *  - smtp_host       -> mail.mailers.smtp.host (+ mail.default = 'smtp')
 *  - smtp_port       -> mail.mailers.smtp.port (int)
 *  - smtp_encryption -> mail.mailers.smtp.encryption ('tls'|'ssl'|null),
 *                       diturunkan juga ke 'scheme' Laravel 12
 *                       ('smtps' untuk ssl, 'smtp' untuk tls/kosong)
 *                       dan 'auto_tls' (false bila tanpa enkripsi)
 *  - smtp_auth       -> mail.mailers.smtp.auth (bool; hanya
 *                       'on'/'1'/'true'/'yes' yang dianggap true,
 *                       seperti checkbox CI yang bernilai 'on')
 *  - smtp_username   -> mail.mailers.smtp.username (null bila auth false)
 *  - smtp_password   -> mail.mailers.smtp.password (null bila auth false)
 *  - smtp_from       -> mail.from.address (fallback: contact_email,
 *                       lalu nilai mail.from.address yang sudah ada)
 *  - title           -> mail.from.name (fallback: nama yang sudah ada;
 *                       nama From pada CI)
 *
 * Fallback aman: bila smtp_host kosong/tidak ada (atau tabel website_config
 * tidak terbaca), apply() tidak mengubah konfigurasi default sama sekali.
 *
 * Keamanan: nilai password SMTP tidak pernah ditulis ke log, response,
 * atau pesan exception oleh kelas ini.
 */
class WebsiteConfigSmtp
{
    /**
     * @var list<string>
     */
    private const KEYS = [
        'smtp_host',
        'smtp_port',
        'smtp_encryption',
        'smtp_username',
        'smtp_password',
        'smtp_auth',
        'smtp_from',
        'contact_email',
        'title',
    ];

    public function apply(): void
    {
        $values = $this->readValues();

        $host = trim((string) ($values['smtp_host'] ?? ''));

        if ($host === '') {
            return;
        }

        $encryptionRaw = strtolower(trim((string) ($values['smtp_encryption'] ?? '')));
        $encryption = in_array($encryptionRaw, ['tls', 'ssl'], true) ? $encryptionRaw : null;

        $port = (int) trim((string) ($values['smtp_port'] ?? ''));

        if ($port <= 0) {
            $port = $encryption === 'ssl' ? 465 : 25;
        }

        $authRaw = strtolower(trim((string) ($values['smtp_auth'] ?? '')));
        $auth = in_array($authRaw, ['on', '1', 'true', 'yes'], true);

        $username = null;
        $password = null;

        if ($auth) {
            $rawUsername = trim((string) ($values['smtp_username'] ?? ''));
            $username = $rawUsername === '' ? null : $rawUsername;

            $rawPassword = (string) ($values['smtp_password'] ?? '');
            $password = $rawPassword === '' ? null : $rawPassword;
        }

        $fromAddress = trim((string) ($values['smtp_from'] ?? ''));

        if ($fromAddress === '') {
            $fromAddress = trim((string) ($values['contact_email'] ?? ''));
        }

        if ($fromAddress === '') {
            $fromAddress = (string) config('mail.from.address', '');
        }

        $fromName = trim((string) ($values['title'] ?? ''));

        if ($fromName === '') {
            $fromName = (string) config('mail.from.name', '');
        }

        $existing = config('mail.mailers.smtp', []);
        $existing = is_array($existing) ? $existing : [];

        $smtp = array_merge($existing, [
            'transport' => 'smtp',
            'scheme' => $encryption === 'ssl' ? 'smtps' : 'smtp',
            'url' => null,
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption,
            // PHPMailer CI (SMTPAutoTLS default true) tetap mencoba
            // STARTTLS bila server mendukung, lalu lanjut tanpa TLS bila
            // tidak; perilaku Symfony dengan auto_tls=true sama.
            'auto_tls' => true,
            'username' => $username,
            'password' => $password,
            'auth' => $auth,
        ]);

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => $smtp,
            'mail.from.address' => $fromAddress,
            'mail.from.name' => $fromName,
        ]);

        // Bila mailer smtp sudah pernah di-resolve dalam proses yang sama
        // (mis. worker panjang), buang instance lamanya agar konfigurasi
        // runtime ini yang dipakai untuk pengiriman berikutnya.
        try {
            $manager = app('mail.manager');

            if (is_object($manager) && method_exists($manager, 'purge')) {
                $manager->purge('smtp');
            }
        } catch (Throwable) {
            // Konfigurasi di atas sudah ter-set; purge bersifat best-effort.
        }
    }

    /**
     * Baca website_config runtime. Helper website_config() dipakai bila
     * tersedia; bila tidak (kondisi proyek Laravel saat ini), baca tabel
     * website_config langsung seperti pola kode lain di repo ini.
     *
     * @return array<string, string|null>
     */
    private function readValues(): array
    {
        try {
            if (function_exists('website_config')) {
                $values = [];

                foreach (self::KEYS as $key) {
                    $value = \website_config($key);
                    $values[$key] = $value === null ? null : (string) $value;
                }

                return $values;
            }

            $rows = DB::table('website_config')
                ->whereIn('name', self::KEYS)
                ->pluck('value', 'name');

            $values = [];

            foreach (self::KEYS as $key) {
                $value = $rows->get($key);
                $values[$key] = $value === null ? null : (string) $value;
            }

            return $values;
        } catch (Throwable) {
            // Fallback aman: perlakukan sebagai tidak terkonfigurasi,
            // sehingga apply() membiarkan konfigurasi default apa adanya.
            return [];
        }
    }
}
