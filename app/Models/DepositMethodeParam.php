<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DepositMethodeParam extends Model
{
    protected $table = 'deposit_methode_param';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'pertama',
        'kedua',
        'rate_key',
        'methode_id',
        'type',
    ];

    protected $casts = [
        'rate_key' => 'float',
    ];
}
