<?php

namespace App\Models;

use App\Support\LegacyText;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Service extends Model
{
    protected $table = 'service';

    protected $primaryKey = 'id';

    // Tabel service hanya punya updated_at (NOT NULL), tanpa created_at.
    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'service_category_id',
        'api_id',
        'api_service_id',
        'name',
        'description',
        'price',
        'profit',
        'custom_profit',
        'min',
        'max',
        'status',
        'api',
        'is_refill',
        'is_cancel',
        'is_auto_update',
        'type',
        'time',
        'updated_at',
    ];

    protected $casts = [
        'price' => 'float',
        'profit' => 'float',
        'status' => 'integer',
        'api' => 'integer',
        'is_refill' => 'integer',
        'is_cancel' => 'integer',
        'is_auto_update' => 'integer',
    ];

    /**
     * Nama layanan dibersihkan saat dibaca (mojibake + entitas HTML legacy).
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?string => LegacyText::repairName($value),
        );
    }

    /**
     * Alias hasil join `service_category.name as category_name`.
     */
    protected function categoryName(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?string => LegacyText::repairName($value),
        );
    }

    /**
     * Alias hasil join `service_category.name as service_category_name`.
     */
    protected function serviceCategoryName(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?string => LegacyText::repairName($value),
        );
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class, 'service_category_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ApiProvider::class, 'api_id');
    }
}
