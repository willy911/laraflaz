<?php

namespace App\Models;

use App\Support\LegacyText;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class CustomPrice extends Model
{
    protected $table = 'custom_price';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /**
     * Allowlist kolom nyata yang boleh diisi massal (`id` diatur database).
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'service_id',
        'price',
        'profit',
    ];

    protected $casts = [
        'price' => 'float',
        'profit' => 'float',
    ];

    /**
     * Alias hasil join `service.name as service_name`.
     */
    protected function serviceName(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?string => LegacyText::repairName($value),
        );
    }
}
