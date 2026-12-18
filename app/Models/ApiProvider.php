<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiProvider extends Model
{
    protected $table = 'api';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'kurs' => 'float',
        'balance' => 'float',
        'profit' => 'float',
        'status' => 'integer',
        'is_auto_update' => 'integer',
        'is_manual' => 'integer',
    ];
}
