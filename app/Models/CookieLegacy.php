<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CookieLegacy extends Model
{
    protected $table = 'cookie';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /**
     * Allowlist kolom nyata yang boleh diisi massal (`id` diatur database).
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'cookie',
        'created_at',
    ];
}
