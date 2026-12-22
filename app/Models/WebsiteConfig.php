<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteConfig extends Model
{
    protected $table = 'website_config';

    // CATATAN: PK tabel ini komposit (id, name). Eloquent hanya mendukung
    // satu kolom kunci; 'id' dipakai sebagai primaryKey karena merupakan
    // kolom auto_increment pertama dan unik secara praktis.
    protected $primaryKey = 'id';

    public $timestamps = false;

    /**
     * Allowlist kolom nyata yang boleh diisi massal (`id` diatur database).
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'value',
    ];
}
