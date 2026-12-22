<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiCancel extends Model
{
    protected $table = 'api_cancel';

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
        'cancel_id_key',
    ];
}
