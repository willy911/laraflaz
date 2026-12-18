<?php

namespace App\Models;

use App\Support\LegacyText;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderList extends Model
{
    protected $table = 'order_list';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'price' => 'float',
        'profit' => 'float',
        'total_refund' => 'float',
        'is_api' => 'integer',
        'is_refund' => 'integer',
        'is_refill' => 'integer',
        'is_cancel' => 'integer',
    ];

    /**
     * Snapshot nama layanan dibersihkan saat dibaca (mojibake + entitas HTML legacy).
     */
    protected function service(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?string => LegacyText::repairName($value),
        );
    }

    /**
     * Alias hasil join `service.name as service_name`.
     */
    protected function serviceName(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?string => LegacyText::repairName($value),
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
