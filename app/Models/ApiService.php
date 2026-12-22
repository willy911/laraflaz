<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiService extends Model
{
    protected $table = 'api_service';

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
        'data_service_key',
        'service_id_key',
        'service_type_key',
        'category_key',
        'service_name_key',
        'description_key',
        'min_key',
        'max_key',
        'price_key',
        'refill_key',
        'cancel_key',
    ];
}
