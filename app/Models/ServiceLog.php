<?php

namespace App\Models;

use App\Support\LegacyText;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class ServiceLog extends Model
{
    protected $table = 'service_log';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'service_id',
        'name',
        'type',
        'note',
        'update_type',
        'updated_at',
    ];

    /**
     * Nama layanan pada log dibersihkan saat dibaca (mojibake + entitas HTML legacy)
     * dan disanitasi saat ditulis: kolom service_log.name ber-collation latin1,
     * sehingga karakter di luar Latin-1 (mis. emoji dari service.name utf8mb4)
     * harus dibuang agar insert tidak memicu SQLSTATE[22007].
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?string => LegacyText::repairName($value),
            set: static function (?string $value): ?string {
                if ($value === null) {
                    return null;
                }

                $value = LegacyText::repairName($value) ?? '';
                $sanitized = preg_replace('/[^\x{0000}-\x{00FF}]/u', '', $value);

                if ($sanitized === null) {
                    // Fallback aman bila string bukan UTF-8 valid.
                    $sanitized = preg_replace('/[^\x00-\xFF]/', '', $value) ?? '';
                }

                return $sanitized;
            },
        );
    }
}
