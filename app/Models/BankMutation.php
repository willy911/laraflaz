<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BankMutation extends Model
{
    protected $table = 'bank_mutation';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /**
     * Allowlist kolom nyata yang boleh diisi massal (`id` diatur database).
     *
     * @var list<string>
     */
    protected $fillable = [
        'type',
        'name',
        'transaction_id',
        'sender',
        'amount',
        'description',
        'reference',
        'status',
        'payment_gateway',
        'created_at',
        'updated_at',
    ];

    // Kolom amount di skema bertipe varchar(50), bukan double,
    // sehingga sengaja tidak di-cast ke float (nilai dipertahankan persis).
    protected $casts = [
        'status' => 'integer',
    ];
}
