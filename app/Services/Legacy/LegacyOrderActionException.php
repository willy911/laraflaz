<?php

namespace App\Services\Legacy;

use RuntimeException;

/**
 * Kesalahan aksi order legacy (cancel/refill) yang pesannya aman
 * ditampilkan ke pengguna API (mengikuti teks CI Api::cancel/refill).
 */
class LegacyOrderActionException extends RuntimeException
{
}
