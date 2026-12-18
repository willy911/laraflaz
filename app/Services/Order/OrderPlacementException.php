<?php

namespace App\Services\Order;

use RuntimeException;

/**
 * Kesalahan penempatan order yang pesannya aman ditampilkan ke pengguna
 * (mengikuti teks CI: layanan tidak tersedia, jumlah tidak sesuai,
 * saldo tidak mencukupi, layanan sedang mengalami gangguan).
 */
class OrderPlacementException extends RuntimeException
{
}
