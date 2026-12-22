<?php

namespace App\Models;

use App\Support\LegacyText;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class RefillList extends Model
{
    protected $table = 'refill_list';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'api_id',
        'user_id',
        'order_id',
        'service',
        'target',
        'status',
        'api_refill_id',
        'api_log_refill',
        'created_at',
        'updated_at',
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
}
