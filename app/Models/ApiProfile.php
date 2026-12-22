<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiProfile extends Model
{
    protected $table = 'api_profile';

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
        'balance_key',
    ];
}
