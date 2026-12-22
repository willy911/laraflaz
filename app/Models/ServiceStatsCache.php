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

    /** @var list<string> */
    protected $fillable = [
        'service_id',
        'average_time_text',
        'total_orders',
        'pending_count',
        'in_progress_count',
        'processing_count',
        'success_count',
        'partial_count',
        'error_count',
        'recent_success_json',
        'updated_at',
    ];
}
