<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Deposit extends Model
{
    protected $table = 'deposit';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'deposit_method_id',
        'amount',
        'balance',
        'status',
        'phone_number',
        'payment_gateway',
        'payment_gateway_response',
        'payment_gateway_callback',
        'reference',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'amount' => 'float',
        'balance' => 'float',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(DepositMethod::class, 'deposit_method_id');
    }
}
