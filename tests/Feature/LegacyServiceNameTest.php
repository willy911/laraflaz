<?php

namespace Tests\Feature;

use App\Models\CancelList;
use App\Models\CustomPrice;
use App\Models\OrderList;
use App\Models\RefillList;
use App\Models\ServiceFavorit;
use App\Models\ServiceLog;
use App\Models\ServiceRecommended;
use App\Support\LegacyText;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Verifikasi read-time repair nama layanan legacy (model accessor + alias join).
 *
 * WAJIB DB_DATABASE=fp_test_dev. Test ini read-only terhadap database:
 * tidak membuat, mengubah, maupun menghapus baris apa pun.
 */
class LegacyServiceNameTest extends TestCase
{
    /** Pola sisa mojibake yang tidak boleh muncul pada nama bersih sampel. */
    private const MOJIBAKE_PATTERN = '/[ðâÃÄÅ]/u';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Legacy service name tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    public function test_order_list_service_attribute_and_service_name_alias_are_repaired(): void
    {
        $order = new OrderList;
        $order->setRawAttributes([
            'service' => 'TikTok PK BATTLE POÄ°NTS | ðŸ”¥',
            'service_name' => 'Threads Services [ MAÄ°N PROVÄ°DER ]',
        ]);

        $this->assertSame('TikTok PK BATTLE POINTS | 🔥', $order->service);
        $this->assertSame('TikTok PK BATTLE POINTS | 🔥', $order->getAttribute('service'));
        $this->assertSame('Threads Services [ MAIN PROVIDER ]', $order->service_name);
        $this->assertSame('Threads Services [ MAIN PROVIDER ]', $order->getAttribute('service_name'));

        $array = $order->toArray();
        $this->assertSame('TikTok PK BATTLE POINTS | 🔥', $array['service'] ?? null);
        $this->assertSame('Threads Services [ MAIN PROVIDER ]', $array['service_name'] ?? null);

        // Read-time: nilai mentah di model tidak diubah.
        $this->assertSame('TikTok PK BATTLE POÄ°NTS | ðŸ”¥', $order->getAttributes()['service']);
    }

    public function test_snapshot_models_service_attribute_are_repaired(): void
    {
        $refill = new RefillList;
        $refill->setRawAttributes([
            'service' => 'Tiktok Followers [ Almost Non Drop ] á´ºá´±áµ‚ &amp; ðŸ”¥',
        ]);
        $this->assertSame(
            'Tiktok Followers [ Almost Non Drop ] ᴺᴱᵂ & 🔥',
            $refill->service,
        );
        $this->assertSame($refill->service, $refill->toArray()['service'] ?? null);

        $cancel = new CancelList;
        $cancel->setRawAttributes([
            'service' => 'Threads Services [ MAÄ°N PROVÄ°DER ] | TikTok Video Views ðŸ”¥ âš¡',
        ]);
        $this->assertSame(
            'Threads Services [ MAIN PROVIDER ] | TikTok Video Views 🔥 ⚡',
            $cancel->service,
        );
        $this->assertSame($cancel->service, $cancel->toArray()['service'] ?? null);

        $log = new ServiceLog;
        $log->setRawAttributes([
            'name' => 'Instagram Likes [Indonesia ðŸ‡®ðŸ‡©] ðŸ”¥',
        ]);
        $this->assertSame(
            'Instagram Likes [Indonesia 🇮🇩] 🔥',
            $log->name,
        );
        $this->assertSame($log->name, $log->toArray()['name'] ?? null);

        // Nilai mentah tetap tersimpan apa adanya saat write.
        $fresh = new RefillList;
        $fresh->service = 'raw ðŸ”¥';
        $this->assertSame('raw ðŸ”¥', $fresh->getAttributes()['service']);
    }

    public function test_service_name_alias_accessors_on_join_models_are_repaired(): void
    {
        $models = [
            ServiceRecommended::class,
            CustomPrice::class,
            ServiceFavorit::class,
        ];

        foreach ($models as $modelClass) {
            $model = new $modelClass;
            $model->setRawAttributes([
                'service_name' => 'Threads Services [ MAÄ°N PROVÄ°DER ]',
            ]);

            $this->assertSame(
                'Threads Services [ MAIN PROVIDER ]',
                $model->getAttribute('service_name'),
                $modelClass.' alias service_name harus direpair saat dibaca.'
            );
            $this->assertSame(
                'Threads Services [ MAIN PROVIDER ]',
                $model->toArray()['service_name'] ?? null,
                $modelClass.' toArray() harus mengembalikan service_name bersih.'
            );
            $this->assertSame(
                'Threads Services [ MAÄ°N PROVÄ°DER ]',
                $model->getAttributes()['service_name'],
                'Nilai mentah tidak boleh berubah (read-time).'
            );
        }
    }

    public function test_real_order_list_sample_is_repaired_via_query_and_to_array(): void
    {
        $row = $this->findRawMojibakeRow('order_list', 'service');

        if ($row === null) {
            $this->markTestSkipped('fp_test_dev has no raw mojibake order_list.service sample.');
        }

        $raw = (string) $row->service;
        $expected = LegacyText::repairName($raw);
        $this->assertNotSame($raw, $expected);

        $order = OrderList::query()->findOrFail($row->id);
        $this->assertSame($expected, $order->service);
        $this->assertSame($expected, $order->getAttribute('service'));
        $this->assertSame($expected, $order->toArray()['service'] ?? null);
        $this->assertDoesNotMatchRegularExpression(self::MOJIBAKE_PATTERN, (string) $order->service);

        $queried = OrderList::query()->whereKey($row->id)->get()->toArray();
        $this->assertSame($expected, $queried[0]['service'] ?? null);
    }

    public function test_real_refill_list_sample_is_repaired(): void
    {
        $row = $this->findRawMojibakeRow('refill_list', 'service');

        if ($row === null) {
            $this->markTestSkipped('fp_test_dev has no raw mojibake refill_list.service sample.');
        }

        $raw = (string) $row->service;
        $expected = LegacyText::repairName($raw);
        $this->assertNotSame($raw, $expected);

        $refill = RefillList::query()->findOrFail($row->id);
        $this->assertSame($expected, $refill->service);
        $this->assertSame($expected, $refill->getAttribute('service'));
        $this->assertSame($expected, $refill->toArray()['service'] ?? null);
        $this->assertDoesNotMatchRegularExpression(self::MOJIBAKE_PATTERN, (string) $refill->service);
    }

    public function test_real_cancel_list_sample_is_repaired(): void
    {
        $row = $this->findRawMojibakeRow('cancel_list', 'service');

        if ($row === null) {
            $this->markTestSkipped('fp_test_dev has no raw mojibake cancel_list.service sample.');
        }

        $raw = (string) $row->service;
        $expected = LegacyText::repairName($raw);
        $this->assertNotSame($raw, $expected);

        $cancel = CancelList::query()->findOrFail($row->id);
        $this->assertSame($expected, $cancel->service);
        $this->assertSame($expected, $cancel->getAttribute('service'));
        $this->assertSame($expected, $cancel->toArray()['service'] ?? null);
        $this->assertDoesNotMatchRegularExpression(self::MOJIBAKE_PATTERN, (string) $cancel->service);
    }

    public function test_real_service_log_sample_is_repaired(): void
    {
        $row = $this->findRawMojibakeRow('service_log', 'name');

        if ($row === null) {
            $this->markTestSkipped('fp_test_dev has no raw mojibake service_log.name sample.');
        }

        $raw = (string) $row->name;
        $expected = LegacyText::repairName($raw);
        $this->assertNotSame($raw, $expected);

        $log = ServiceLog::query()->findOrFail($row->id);
        $this->assertSame($expected, $log->name);
        $this->assertSame($expected, $log->getAttribute('name'));
        $this->assertSame($expected, $log->toArray()['name'] ?? null);
        $this->assertDoesNotMatchRegularExpression(self::MOJIBAKE_PATTERN, (string) $log->name);
    }

    /**
     * Cari baris pertama (read-only) yang teks mentahnya masih mojibake.
     */
    private function findRawMojibakeRow(string $table, string $column): ?object
    {
        foreach (DB::table($table)->select(['id', $column])->lazyById(200) as $row) {
            $value = $row->{$column};

            if (is_string($value) && $value !== '' && LegacyText::repairMojibake($value) !== $value) {
                return $row;
            }
        }

        return null;
    }
}
