<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Log respon API provider upstream (tabel `service_provider_responses`).
 *
 * Tabel ini hanya punya kolom created_at (tanpa updated_at); UPDATED_AT = null
 * membuat Eloquent tidak menyentuh kolom updated_at yang tidak ada.
 */
class ServiceProviderResponse extends Model
{
    protected $table = 'service_provider_responses';

    protected $primaryKey = 'id';

    public $timestamps = true;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'logs' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function serviceProvider(): BelongsTo
    {
        return $this->belongsTo(ApiProvider::class, 'service_provider_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(OrderList::class, 'order_id');
    }

    public function orderRefill(): BelongsTo
    {
        return $this->belongsTo(RefillList::class, 'order_refill_id');
    }

    public function orderCancel(): BelongsTo
    {
        return $this->belongsTo(CancelList::class, 'order_cancel_id');
    }
}
