<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class Admin extends Authenticatable
{
    protected $table = 'admin';

    protected $primaryKey = 'id';

    // Tabel admin tidak memiliki kolom created_at/updated_at.
    public $timestamps = false;

    /**
     * Allowlist kolom nyata yang boleh diisi massal. `id` dan
     * `remember_token` sengaja tidak termasuk.
     *
     * @var list<string>
     */
    protected $fillable = [
        'username',
        'password',
        'full_name',
        'level',
        'access',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];
}
