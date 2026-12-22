<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DepositMethod extends Model
{
    protected $table = 'deposit_method';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'image',
        'name',
        'type',
        'category',
        'rate',
        'description',
        'min_deposit',
        'payment_gateway',
        'payment_gateway_code',
        'status',
    ];

    protected $casts = [
        'rate' => 'float',
        'min_deposit' => 'float',
        'status' => 'integer',
    ];

    /**
     * Normalisasi nama gateway pembayaran. Alias legacy DB 'paydisini'
     * (case-insensitive) dipetakan ke nama kanonik 'flazpay' (FlazPay Snap);
     * nilai lain di-trim apa adanya. Null/kosong dikembalikan apa adanya.
     */
    public static function normalizeGateway(?string $gateway): ?string
    {
        if ($gateway === null) {
            return null;
        }

        $trimmed = trim($gateway);

        if ($trimmed === '') {
            return $trimmed;
        }

        if (strtolower($trimmed) === 'paydisini') {
            return 'flazpay';
        }

        return $trimmed;
    }
}
