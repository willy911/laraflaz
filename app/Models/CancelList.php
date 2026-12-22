<?php

namespace App\Models;

use App\Support\LegacyText;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class CancelList extends Model
{
    protected $table = 'cancel_list';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /**
     * Allowlist kolom nyata yang boleh diisi massal (`id` diatur database).
     *
     * @var list<string>
     */
    protected $fillable = [
        'api_id',
        'user_id',
        'order_id',
        'service',
        'target',
        'api_cancel_id',
        'api_log_cancel',
        'created_at',
        'updated_at',
    ];

    /**
     * Snapshot nama layanan dibersihkan saat dibaca (mojibake + entitas HTML legacy).
     * Saat ditulis, kolom varchar(111) utf8mb3 tidak menerima karakter > U+FFFF
     * (mis. emoji 4-byte hasil repair), jadi code point tersebut dibuang dulu.
     */
    protected function service(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?string => LegacyText::repairName($value),
            set: static fn (mixed $value): ?string => LegacyText::stripFourByteChars(
                $value === null ? null : (string) $value,
                111
            ),
        );
    }

    protected function target(): Attribute
    {
        return Attribute::make(
            set: static fn (mixed $value): ?string => LegacyText::stripFourByteChars(
                $value === null ? null : (string) $value,
                111
            ),
        );
    }

    protected function apiCancelId(): Attribute
    {
        return Attribute::make(
            set: static fn (mixed $value): ?string => LegacyText::stripFourByteChars(
                $value === null ? null : (string) $value,
                111
            ),
        );
    }

    protected function apiLogCancel(): Attribute
    {
        return Attribute::make(
            set: static fn (mixed $value): ?string => LegacyText::stripFourByteChars(
                $value === null ? null : (string) $value,
                111
            ),
        );
    }
}
