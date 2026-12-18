<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DepositMethodeParam extends Model
{
    protected $table = 'deposit_methode_param';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'rate_key' => 'float',
    ];
}
