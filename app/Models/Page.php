<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Page extends Model
{
    protected $table = 'page';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /**
     * Allowlist kolom nyata yang boleh diisi massal (`id` diatur database).
     *
     * @var list<string>
     */
    protected $fillable = [
        'title',
        'slug',
        'content',
        'created_at',
        'updated_at',
    ];
}
