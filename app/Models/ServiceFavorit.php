<?php

namespace App\Models;

use App\Support\LegacyText;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class ServiceFavorit extends Model
{
    protected $table = 'service_favorit';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'category_id',
        'service_id',
        'user_id',
        'created_at',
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
