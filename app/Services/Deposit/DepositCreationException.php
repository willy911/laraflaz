<?php

namespace App\Services\Deposit;

use RuntimeException;

/**
 * Kesalahan pembuatan deposit yang pesannya aman ditampilkan ke pengguna
 * (mengikuti teks CI: metode tidak tersedia, deposit Pending lain,
 * jumlah minimal, 'Terjadi kesalahan. (CODE A400)' untuk gateway).
 */
class DepositCreationException extends RuntimeException
{
}
