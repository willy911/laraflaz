<?php

namespace App\Services\Legacy;

use RuntimeException;

/**
 * Kesalahan aksi order legacy (cancel/refill) yang pesannya aman
 * ditampilkan ke pengguna API (mengikuti teks CI Api::cancel/refill).
 */
class LegacyOrderActionException extends RuntimeException
{
    /**
     * Log respon provider yang aman direkam ke ProviderResponseLogger
     * setelah transaksi rollback. Null untuk kegagalan di gerbang awal
     * (bukan respon provider).
     */
    public readonly mixed $providerLogs;

    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, mixed $providerLogs = null)
    {
        parent::__construct($message, $code, $previous);
        $this->providerLogs = $providerLogs;
    }
}
