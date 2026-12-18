<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LogBalanceUsage extends Model
{
    protected $table = 'log_balance_usage';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'amount' => 'float',
        'beginning_balance' => 'float',
        'last_balance' => 'float',
    ];
}
