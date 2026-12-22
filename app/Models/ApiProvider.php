<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiProvider extends Model
{
    protected $table = 'api';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /**
     * Allowlist kolom nyata yang boleh diisi massal (`id` diatur database).
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'api_id',
        'api_key',
        'secret_key',
        'currency',
        'kurs',
        'profit_type',
        'profit',
        'is_auto_update',
        'balance',
        'status',
        'is_manual',
    ];

    protected $casts = [
        'kurs' => 'float',
        'balance' => 'float',
        'profit' => 'float',
        'status' => 'integer',
        'is_auto_update' => 'integer',
        'is_manual' => 'integer',
    ];
}
