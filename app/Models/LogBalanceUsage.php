<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LogBalanceUsage extends Model
{
    protected $table = 'log_balance_usage';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'type',
        'category',
        'amount',
        'beginning_balance',
        'last_balance',
        'description',
        'created_at',
    ];

    protected $casts = [
        'amount' => 'float',
        'beginning_balance' => 'float',
        'last_balance' => 'float',
    ];
}
