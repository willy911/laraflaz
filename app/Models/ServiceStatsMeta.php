<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceStatsMeta extends Model
{
    protected $table = 'service_stats_meta';

    // PK tabel ini adalah meta_key (varchar), bukan auto_increment.
    protected $primaryKey = 'meta_key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'meta_key',
        'meta_value',
        'updated_at',
    ];
}
