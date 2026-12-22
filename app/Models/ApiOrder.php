<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiOrder extends Model
{
    protected $table = 'api_order';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /**
     * Allowlist kolom nyata yang boleh diisi massal (`id` diatur database).
     *
     * @var list<string>
     */
    protected $fillable = [
        'api_id',
        'end_point',
        'success_response',
        'method',
        'order_id_key',
    ];
}
