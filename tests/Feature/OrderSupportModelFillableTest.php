<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\DepositMethod;
use App\Models\DepositMethodeParam;
use App\Models\LogBalanceUsage;
use App\Models\LogLoginAdmin;
use App\Models\LogLoginUser;
use App\Models\LogRegisterUser;
use App\Models\LogSms;
use App\Models\OrderList;
use App\Models\RefillList;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceFavorit;
use App\Models\ServiceLog;
use App\Models\ServiceRecommended;
use App\Models\ServiceStatsCache;
use App\Models\ServiceStatsMeta;
use App\Models\Ticket;
use App\Models\TicketReply;
use App\Models\UserRefferal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Verifikasi allowlist `$fillable` model grup order/service/deposit/support:
 * tidak ada `$guarded = []`, fillable tidak kosong, `id` tidak termasuk, dan
 * setiap kolom fillable benar-benar ada di tabel (fp_test_dev). Tanpa membuat row.
 */
class OrderSupportModelFillableTest extends TestCase
{
    /** @return list<class-string<Model>> */
    private function models(): array
    {
        return [
            Deposit::class,
            DepositMethod::class,
            DepositMethodeParam::class,
            LogBalanceUsage::class,
            LogLoginAdmin::class,
            LogLoginUser::class,
            LogRegisterUser::class,
            LogSms::class,
            OrderList::class,
            RefillList::class,
            Service::class,
            ServiceCategory::class,
            ServiceFavorit::class,
            ServiceLog::class,
            ServiceRecommended::class,
            ServiceStatsCache::class,
            ServiceStatsMeta::class,
            Ticket::class,
            TicketReply::class,
            UserRefferal::class,
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('OrderSupportModelFillableTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    public function test_models_use_explicit_fillable_allowlist_of_real_columns(): void
    {
        foreach ($this->models() as $class) {
            $model = new $class();
            $label = class_basename($class);

            $this->assertNotSame(
                [],
                $model->getGuarded(),
                "{$label} masih memakai \$guarded kosong."
            );

            $fillable = $model->getFillable();

            $this->assertNotEmpty($fillable, "{$label} memiliki \$fillable kosong.");
            $this->assertNotContains('id', $fillable, "{$label} tidak boleh mengizinkan mass-assign id.");

            $columns = Schema::getColumnListing($model->getTable());

            $this->assertNotEmpty($columns, "Tabel {$model->getTable()} tidak ditemukan atau tanpa kolom.");

            foreach ($fillable as $column) {
                $this->assertContains(
                    $column,
                    $columns,
                    "{$label}: kolom fillable '{$column}' tidak ada di tabel {$model->getTable()}."
                );
            }

            $expected = array_values(array_diff($columns, ['id']));

            sort($expected);
            $actual = $fillable;
            sort($actual);

            $this->assertSame(
                $expected,
                $actual,
                "{$label}: \$fillable harus berisi seluruh kolom nyata kecuali id."
            );
        }
    }
}
