<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Batasi pendaftaran manual ke domain email publik yang diizinkan.
 *
 * Domain diambil dari bagian setelah `@` terakhir, di-trim dan di-lowercase,
 * lalu dicocokkan exact terhadap allowlist. Subdomain dan domain mirip
 * (mis. notgmail.com, gmail.com.evil.com, googlemail.com) ditolak.
 */
class AllowedRegistrationEmailDomain implements ValidationRule
{
    /** @var list<string> */
    public const ALLOWED_DOMAINS = ['gmail.com', 'yahoo.com', 'outlook.com'];

    public const ERROR_MESSAGE = 'Email harus menggunakan domain @gmail.com, @yahoo.com, atau @outlook.com.';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail(self::ERROR_MESSAGE);

            return;
        }

        $email = strtolower(trim($value));
        $atPosition = strrpos($email, '@');

        if ($atPosition === false) {
            $fail(self::ERROR_MESSAGE);

            return;
        }

        $domain = substr($email, $atPosition + 1);

        if (! in_array($domain, self::ALLOWED_DOMAINS, true)) {
            $fail(self::ERROR_MESSAGE);
        }
    }
}
