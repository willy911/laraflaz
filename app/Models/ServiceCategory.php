<?php

namespace App\Models;

use App\Support\LegacyText;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ServiceCategory extends Model
{
    protected $table = 'service_category';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'slug',
        'name',
    ];

    /**
     * Nama kategori dibersihkan saat dibaca (mojibake + entitas HTML legacy)
     * tanpa mengubah data di database.
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?string => LegacyText::repairName($value),
        );
    }

    /**
     * Slug kategori dibersihkan saat dibaca: diturunkan dari nama mentah
     * (mojibake + entitas HTML dipulihkan lebih dulu) sehingga slug legacy
     * yang masih mengandung mojibake/&amp;/bracket/NULL tampil bersih.
     * Accessor get saja; nilai slug yang ditulis tetap milik pemanggil.
     */
    protected function slug(): Attribute
    {
        return Attribute::make(
            get: static function (?string $value, array $attributes): ?string {
                $rawName = $attributes['name'] ?? '';
                $derived = Str::slug((string) LegacyText::repairName((string) $rawName));

                if ($derived !== '') {
                    return $derived;
                }

                $fromRaw = Str::slug((string) LegacyText::repairName((string) $value));

                return $fromRaw !== '' ? $fromRaw : null;
            },
        );
    }
}
