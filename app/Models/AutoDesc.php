<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutoDesc extends Model
{
    protected $table = 'auto_desc';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /**
     * Allowlist kolom nyata yang boleh diisi massal (`id` diatur database).
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'description',
    ];
}
