<?php

namespace Tests\Feature;

use App\Models\ApiCancel;
use App\Models\ApiOrder;
use App\Models\ApiProfile;
use App\Models\ApiProvider;
use App\Models\ApiRefill;
use App\Models\ApiRefillStatus;
use App\Models\ApiRequestParam;
use App\Models\ApiService;
use App\Models\ApiStatus;
use App\Models\AutoDesc;
use App\Models\BankAccount;
use App\Models\BankMutation;
use App\Models\Banner;
use App\Models\CancelList;
use App\Models\CookieLegacy;
use App\Models\CustomPrice;
use App\Models\Info;
use App\Models\Page;
use App\Models\ReplaceKeyword;
use App\Models\WebsiteConfig;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Allowlist $fillable untuk model grup konten/API.
 *
 * Test ini tidak membuat baris DB apa pun: hanya membaca daftar kolom dari
 * skema fp_test_dev dan memeriksa properti model. WAJIB dijalankan dengan
 * DB_DATABASE=fp_test_dev; test SKIP bila bukan.
 */
class ApiModelFillableTest extends TestCase
{
    /**
     * @var array<class-string<Model>, string>
     */
    private const MODELS = [
        ApiCancel::class => 'api_cancel',
        ApiOrder::class => 'api_order',
        ApiProfile::class => 'api_profile',
        ApiProvider::class => 'api',
        ApiRefill::class => 'api_refill',
        ApiRefillStatus::class => 'api_refill_status',
        ApiRequestParam::class => 'api_request_param',
        ApiService::class => 'api_service',
        ApiStatus::class => 'api_status',
        AutoDesc::class => 'auto_desc',
        BankAccount::class => 'bank_account',
        BankMutation::class => 'bank_mutation',
        Banner::class => 'banner',
        CancelList::class => 'cancel_list',
        CookieLegacy::class => 'cookie',
        CustomPrice::class => 'custom_price',
        Info::class => 'info',
        Page::class => 'page',
        ReplaceKeyword::class => 'replace_keyword',
        WebsiteConfig::class => 'website_config',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('ApiModelFillableTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');
    }

    public function test_group_models_use_explicit_fillable_allowlists(): void
    {
        foreach (self::MODELS as $modelClass => $table) {
            $model = new $modelClass;
            $reflection = new \ReflectionClass($model);

            $this->assertSame($table, $model->getTable(), "{$modelClass} harus memakai tabel {$table}.");

            $source = (string) file_get_contents((string) $reflection->getFileName());
            $this->assertDoesNotMatchRegularExpression(
                '/\$guarded\s*=\s*\[\s*\]/',
                $source,
                "{$modelClass} tidak boleh memakai \$guarded kosong."
            );
            $this->assertSame(
                Model::class,
                $reflection->getProperty('guarded')->getDeclaringClass()->getName(),
                "{$modelClass} tidak boleh mendeklarasikan ulang \$guarded."
            );

            $fillable = $model->getFillable();
            $this->assertNotEmpty($fillable, "{$modelClass}::\$fillable tidak boleh kosong.");
            $this->assertNotContains('id', $fillable, "{$modelClass}::\$fillable tidak boleh memuat id.");

            $columns = Schema::getColumnListing($model->getTable());
            $this->assertNotEmpty($columns, "Tabel {$table} harus punya kolom nyata.");

            foreach ($fillable as $column) {
                $this->assertContains(
                    $column,
                    $columns,
                    "{$modelClass}::\$fillable memuat kolom fiktif '{$column}' (tabel {$table})."
                );
            }

            $probe = new $modelClass(['id' => 999999999]);
            $this->assertNull($probe->getKey(), "{$modelClass} harus mengabaikan id saat mass assignment.");
        }
    }
}
