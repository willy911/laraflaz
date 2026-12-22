<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReplaceKeyword extends Model
{
    protected $table = 'replace_keyword';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /**
     * Allowlist kolom nyata yang boleh diisi massal (`id` diatur database).
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'target',
    ];
}
