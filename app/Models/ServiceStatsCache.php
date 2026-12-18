<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceStatsCache extends Model
{
    protected $table = 'service_stats_cache';

    // PK tabel ini adalah service_id (bukan auto_increment).
    protected $primaryKey = 'service_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];
}
