<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DepositMethod extends Model
{
    protected $table = 'deposit_method';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'rate' => 'float',
        'min_deposit' => 'float',
        'status' => 'integer',
    ];
}
