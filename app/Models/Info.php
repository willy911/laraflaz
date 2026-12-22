<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Info extends Model
{
    protected $table = 'info';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /**
     * Allowlist kolom nyata yang boleh diisi massal (`id` diatur database).
     *
     * @var list<string>
     */
    protected $fillable = [
        'category',
        'content',
        'created_at',
        'updated_at',
        'is_popup',
    ];

    protected $casts = [
        'is_popup' => 'integer',
    ];
}
