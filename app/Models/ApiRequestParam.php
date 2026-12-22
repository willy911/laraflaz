<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiRequestParam extends Model
{
    protected $table = 'api_request_param';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /**
     * Allowlist kolom nyata yang boleh diisi massal (`id` diatur database).
     *
     * @var list<string>
     */
    protected $fillable = [
        'param_key',
        'param_value',
        'param_type',
        'api_type',
        'api_id',
    ];
}
