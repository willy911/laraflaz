<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AccessController;
use App\Http\Controllers\Admin\BankAccountController;
use App\Http\Controllers\Admin\CustomPriceController;
use App\Http\Controllers\Admin\LocationUserController;
use App\Http\Controllers\Admin\SmsGatewayController;
use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Response as InertiaResponse;
use Tests\TestCase;

/**
 * Uji modul admin-access-pricing langsung ke controller (routing
 * diwiring mandor). WAJIB DB_DATABASE=fp_test_dev.
 *
 * Bukti skema (fp_test_dev, diverifikasi unit ini): tabel
 * custom_price & bank_account ADA; tabel access, sms_gateway, dan
 * location TIDAK ADA (`admin` juga tidak punya kolom sub_access).
 * Test untuk modul tanpa tabel meng-assert perilaku stub yang
 * dipilih controller (redirect + flash 'Modul belum tersedia');
 * bila tabel sms_gateway/location kelak dibuat, cabang CRUD/index
 * yang setara ikut teruji.
 *
 * Semua data disentuh adalah disposable dan dibersihkan di
 * tearDown (admin zz_admin_access, custom_price uji, bank_account
 * zz-bank-*). Nilai secret asli dari DB tidak pernah dicetak:
 * pemeriksaan memakai perbandingan substring boolean.
 */
class AdminAccessPricingTest extends TestCase
{
    private const TEST_USERNAME = 'zz_admin_access';

    private const BANK_NAME_PREFIX = 'zz-bank-';

    /** @var list<int> */
    private array $createdCustomPriceIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Admin access/pricing tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        $this->cleanupAll();
        $this->makeTestAdmin();

        $admin = Admin::query()->where('username', self::TEST_USERNAME)->first();
        $this->assertNotNull($admin);
        $this->actingAs($admin, 'admin');
        $this->assertTrue(auth('admin')->check());
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupAll();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test bila DB bermasalah.
        } finally {
            parent::tearDown();
        }
    }

    public function test_custom_price_create_update_destroy_with_real_user_and_service(): void
    {
        $user = DB::table('user')->orderBy('id')->first(['id', 'username']);
        $this->assertNotNull($user, 'A real user must exist in fp_test_dev.');

        $service = null;
        foreach (DB::table('service')->orderBy('id')->limit(100)->get(['id', 'name']) as $candidate) {
            $exists = DB::table('custom_price')
                ->where('user_id', (int) $user->id)
                ->where('service_id', (int) $candidate->id)
                ->exists();

            if (! $exists) {
                $service = $candidate;
                break;
            }
        }
        $this->assertNotNull($service, 'A real service without a custom_price pair must exist.');

        $controller = app(CustomPriceController::class);

        // Form create memuat opsi user/service nyata.
        $createPayload = $controller->create()
            ->toResponse($this->inertiaRequest('/admin/custom-prices/create'))
            ->getData(true);
        $this->assertSame('admin/custom-prices/Create', $createPayload['component'] ?? null);
        $this->assertNotEmpty($createPayload['props']['users'] ?? null);
        $this->assertNotEmpty($createPayload['props']['services'] ?? null);

        $storeRequest = Request::create('/admin/custom-prices', 'POST', [
            'user_id' => (int) $user->id,
            'service_id' => (int) $service->id,
            'price' => 9876.54,
            'profit' => 123.45,
        ]);
        $storeResponse = $controller->store($storeRequest);
        $this->assertSame(302, $storeResponse->getStatusCode());

        $row = DB::table('custom_price')
            ->where('user_id', (int) $user->id)
            ->where('service_id', (int) $service->id)
            ->first();
        $this->assertNotNull($row, 'Disposable custom_price must be created.');
        $id = (int) $row->id;
        $this->createdCustomPriceIds[] = $id;
        $this->assertEqualsWithDelta(9876.54, (float) $row->price, 0.001);

        try {
            // Index memuat baris baru dengan username/nama layanan.
            $indexPayload = $controller->index($this->inertiaRequest('/admin/custom-prices'))
                ->toResponse($this->inertiaRequest('/admin/custom-prices'))
                ->getData(true);
            $this->assertSame('admin/custom-prices/Index', $indexPayload['component'] ?? null);
            $items = $indexPayload['props']['customPrices']['data'] ?? [];
            $ids = array_map(fn ($item): int => (int) $item['id'], $items);
            $this->assertContains($id, $ids);

            // Update mengubah harga.
            $updateRequest = Request::create('/admin/custom-prices/'.$id, 'PUT', [
                'user_id' => (int) $user->id,
                'service_id' => (int) $service->id,
                'price' => 8765.43,
                'profit' => 222.5,
            ]);
            $updateResponse = $controller->update($updateRequest, $id);
            $this->assertSame(302, $updateResponse->getStatusCode());
            $updated = DB::table('custom_price')->where('id', $id)->first();
            $this->assertNotNull($updated);
            $this->assertEqualsWithDelta(8765.43, (float) $updated->price, 0.001);
            $this->assertEqualsWithDelta(222.5, (float) $updated->profit, 0.001);

            // Pasangan user+service yang sama tidak boleh dibuat dua kali.
            try {
                $controller->store(Request::create('/admin/custom-prices', 'POST', [
                    'user_id' => (int) $user->id,
                    'service_id' => (int) $service->id,
                    'price' => 1,
                    'profit' => 1,
                ]));
                $this->fail('Duplicate user+service custom_price must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('user_id', $exception->errors());
            }

            // Destroy menghapus baris disposable.
            $destroyResponse = $controller->destroy($id);
            $this->assertSame(302, $destroyResponse->getStatusCode());
            $this->assertSame(0, DB::table('custom_price')->where('id', $id)->count());
        } finally {
            DB::table('custom_price')->where('id', $id)->delete();
        }
    }

    public function test_sms_gateway_crud_when_table_exists_or_stub_when_missing(): void
    {
        $controller = app(SmsGatewayController::class);

        if (! Schema::hasTable('sms_gateway')) {
            // Bukti skema: tabel sms_gateway memang tidak ada di fp_test_dev.
            $this->assertFalse(Schema::hasTable('sms_gateway'));

            $responses = [
                $controller->index(Request::create('/admin/sms-gateways', 'GET')),
                $controller->create(),
                $controller->store(Request::create('/admin/sms-gateways', 'POST', [
                    'target' => 'zz0812345678',
                    'msg' => 'pesan uji',
                ])),
                $controller->edit(1),
                $controller->update(Request::create('/admin/sms-gateways/1', 'PUT', [
                    'target' => 'zz0812345678',
                    'msg' => 'pesan uji',
                ]), 1),
                $controller->destroy(1),
            ];

            foreach ($responses as $response) {
                $this->assertSame(302, $response->getStatusCode());
                $this->assertSame(
                    'Modul belum tersedia',
                    $response->getSession()->get('responseError')
                );
            }

            return;
        }

        $columns = Schema::getColumnListing('sms_gateway');
        $secretColumns = array_values(array_intersect(
            ['token', 'api_key', 'secret_key', 'secret', 'password', 'authorization'],
            $columns
        ));
        $secret = 'zz-sms-secret-'.Str::random(16);
        $target = 'zz'.Str::random(10);

        $storeParams = ['target' => $target, 'msg' => 'Pesan uji zz'];
        if ($secretColumns !== []) {
            $storeParams[$secretColumns[0]] = $secret;
        }

        $storeResponse = $controller->store(
            Request::create('/admin/sms-gateways', 'POST', $storeParams)
        );
        $this->assertSame(302, $storeResponse->getStatusCode());

        $row = DB::table('sms_gateway')->where('target', $target)->first();
        $this->assertNotNull($row, 'Disposable sms_gateway row must be created.');
        $id = (int) $row->id;

        try {
            // Props index tidak boleh memuat nilai secret mentah.
            $indexPayload = $controller->index($this->inertiaRequest('/admin/sms-gateways'))
                ->toResponse($this->inertiaRequest('/admin/sms-gateways'))
                ->getData(true);
            $this->assertSame('admin/sms-gateways/Index', $indexPayload['component'] ?? null);

            if ($secretColumns !== []) {
                $serialized = (string) json_encode($indexPayload['props'] ?? []);
                $this->assertFalse(
                    str_contains($serialized, $secret),
                    'Props must not contain the raw sms secret value.'
                );
            }

            $destroyResponse = $controller->destroy($id);
            $this->assertSame(302, $destroyResponse->getStatusCode());
            $this->assertSame(0, DB::table('sms_gateway')->where('id', $id)->count());
        } finally {
            DB::table('sms_gateway')->where('id', $id)->delete();
        }
    }

    public function test_bank_account_index_masks_secrets_and_crud_is_disposable(): void
    {
        $controller = app(BankAccountController::class);

        $indexPayload = $controller->index(Request::create('/admin/bank-accounts', 'GET'))
            ->toResponse($this->inertiaRequest('/admin/bank-accounts'))
            ->getData(true);
        $this->assertSame('admin/bank-accounts/Index', $indexPayload['component'] ?? null);
        $this->assertArrayHasKey('accounts', $indexPayload['props'] ?? []);
        $this->assertArrayHasKey('borneoGateway', $indexPayload['props'] ?? []);
        $this->assertArrayHasKey('cekMutasi', $indexPayload['props'] ?? []);

        // Tidak ada nilai secret nyata dari baris mana pun yang boleh
        // muncul di props (perbandingan substring boolean saja).
        $serialized = (string) json_encode($indexPayload['props'] ?? []);
        foreach (['pin', 'otp', 'token', 'access_token'] as $column) {
            $sample = DB::table('bank_account')
                ->whereNotNull($column)
                ->where($column, '<>', '')
                ->value($column);

            // Nilai sangat pendek (< 8 karakter) dapat muncul secara
            // kebetulan di JSON serialisasi (mis. token 2 karakter
            // pada data nyata), sehingga substring-check hanya
            // bermakna untuk nilai yang cukup panjang. Masking nilai
            // pendek tetap tercakup present() dan uji token disposable
            // sepanjang di bawah ini.
            if ($sample !== null && strlen((string) $sample) >= 8) {
                $this->assertFalse(
                    str_contains($serialized, (string) $sample),
                    "Props must not contain the raw bank_account {$column} value."
                );
            }
        }

        // Terlepas dari panjang nilai aslinya, setiap field secret
        // pada props harus berupa '' atau placeholder mask.
        foreach ($indexPayload['props']['accounts']['data'] ?? [] as $item) {
            foreach (['pin', 'otp', 'token', 'access_token'] as $column) {
                $this->assertContains(
                    $item[$column] ?? null,
                    ['', '••••••••'],
                    "bank_account {$column} prop must be empty or masked."
                );
            }
        }

        // CRUD disposable: create -> edit (masked) -> update
        // (secret kosong dipertahankan) -> destroy.
        $name = self::BANK_NAME_PREFIX.Str::lower(Str::random(8));
        $accessToken = 'zz-bank-token-'.Str::random(16);
        $pin = 'zz-bank-pin-'.Str::random(8);

        $storeResponse = $controller->store(Request::create('/admin/bank-accounts', 'POST', [
            'type' => 'bank',
            'name' => $name,
            'payment_gateway' => 'zz_test_gateway',
            'username' => 'zzuser',
            'pin' => $pin,
            'access_token' => $accessToken,
        ]));
        $this->assertSame(302, $storeResponse->getStatusCode());

        $row = DB::table('bank_account')->where('name', $name)->first();
        $this->assertNotNull($row, 'Disposable bank_account must be created.');
        $id = (int) $row->id;

        try {
            $editPayload = $controller->edit($id)
                ->toResponse($this->inertiaRequest('/admin/bank-accounts/'.$id.'/edit'))
                ->getData(true);
            $bankAccount = $editPayload['props']['bankAccount'] ?? [];
            $this->assertSame('••••••••', $bankAccount['access_token'] ?? null);
            $this->assertTrue($bankAccount['access_token_filled'] ?? false);
            $this->assertTrue($bankAccount['pin_filled'] ?? false);

            $editSerialized = (string) json_encode($editPayload['props'] ?? []);
            $this->assertFalse(str_contains($editSerialized, $accessToken));
            $this->assertFalse(str_contains($editSerialized, $pin));

            // Secret kosong pada update = pertahankan nilai lama.
            $controller->update(Request::create('/admin/bank-accounts/'.$id, 'PUT', [
                'type' => 'bank',
                'name' => $name,
                'payment_gateway' => 'zz_test_gateway',
                'username' => 'zzuser2',
                'pin' => '',
                'access_token' => '',
            ]), $id);

            $preserved = DB::table('bank_account')->where('id', $id)->first();
            $this->assertNotNull($preserved);
            $this->assertSame($accessToken, (string) $preserved->access_token);
            $this->assertSame($pin, (string) $preserved->pin);
            $this->assertSame('zzuser2', (string) $preserved->username);

            $destroyResponse = $controller->destroy($id);
            $this->assertSame(302, $destroyResponse->getStatusCode());
            $this->assertSame(0, DB::table('bank_account')->where('id', $id)->count());
        } finally {
            DB::table('bank_account')->where('id', $id)->delete();
        }
    }

    public function test_bank_account_provider_actions_run_with_faked_http(): void
    {
        $controller = app(BankAccountController::class);

        $cekmutasiBefore = DB::table('website_config')->where('name', 'cekmutasi_token')->value('value');

        Http::fake([
            'https://customer.gopayapi.com/*' => Http::response(['data' => []], 200),
            'https://api.ovo.id/*' => Http::response(['data' => []], 200),
        ]);

        DB::beginTransaction();

        try {
            // Pastikan baris gopay & ovo punya access_token runtime agar
            // aksi HTTP-nya benar-benar memanggil endpoint provider.
            $this->ensureBankAccountToken('gopay', 'emoney', 'gopay', 'zz-gopay-token-'.Str::random(8));
            $this->ensureBankAccountToken('ovo', 'emoney', 'ovo', 'zz-ovo-token-'.Str::random(8));

            $cekMutasiResponse = $controller->cekMutasi(Request::create('/admin/bank-accounts/cek-mutasi', 'POST', [
                'cekmutasi_token' => 'zz-cekmutasi-token-'.Str::random(8),
                'cekmutasi_bca' => 'zz-cekmutasi-account',
            ]));
            $this->assertSame(302, $cekMutasiResponse->getStatusCode());
            $this->assertSame(
                'Update Akun Bank Cek Mutasi Berhasil !!.',
                $cekMutasiResponse->getSession()->get('responseSuccess')
            );
            $this->assertNotSame(
                $cekmutasiBefore === null ? null : (string) $cekmutasiBefore,
                (string) DB::table('website_config')->where('name', 'cekmutasi_token')->value('value')
            );

            $borneoResponse = $controller->borneoGateway(Request::create('/admin/bank-accounts/borneo-gateway', 'POST', [
                'borneo_gateway_token' => 'zz-borneo-token-'.Str::random(8),
                'borneo_gateway_bca' => 'zz-borneo-account',
            ]));
            $this->assertSame(302, $borneoResponse->getStatusCode());
            $this->assertSame(
                'Update Akun Bank Borneo Gateway Berhasil !!.',
                $borneoResponse->getSession()->get('responseSuccess')
            );
            $this->assertSame(
                'zz-borneo-account',
                (string) DB::table('bank_account')
                    ->where('name', 'bca')
                    ->where('payment_gateway', 'borneo_gateway')
                    ->value('access_token')
            );

            $gopayResponse = $controller->gopay(Request::create('/admin/bank-accounts/gopay', 'POST'));
            $this->assertSame(302, $gopayResponse->getStatusCode());
            $this->assertSame(
                'Mutasi Gopay berhasil diambil.',
                $gopayResponse->getSession()->get('responseSuccess')
            );

            $ovoResponse = $controller->ovo(Request::create('/admin/bank-accounts/ovo', 'POST'));
            $this->assertSame(302, $ovoResponse->getStatusCode());
            $this->assertSame(
                'Mutasi OVO berhasil diambil.',
                $ovoResponse->getSession()->get('responseSuccess')
            );

            $bcaResponse = $controller->bca(Request::create('/admin/bank-accounts/bca', 'POST'));
            $this->assertSame(302, $bcaResponse->getStatusCode());
            $this->assertSame(
                'Aksi BCA belum diimplementasikan pada porting ini.',
                $bcaResponse->getSession()->get('responseError')
            );

            Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://customer.gopayapi.com/'));
            Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://api.ovo.id/'));
            Http::assertSentCount(2);
        } finally {
            DB::rollBack();
        }
    }

    private function ensureBankAccountToken(string $name, string $type, string $gateway, string $token): void
    {
        $exists = DB::table('bank_account')
            ->where('name', $name)
            ->where('payment_gateway', $gateway)
            ->exists();

        if ($exists) {
            DB::table('bank_account')
                ->where('name', $name)
                ->where('payment_gateway', $gateway)
                ->update(['access_token' => $token]);

            return;
        }

        DB::table('bank_account')->insert([
            'type' => $type,
            'name' => $name,
            'payment_gateway' => $gateway,
            'access_token' => $token,
        ]);
    }

    public function test_access_and_location_use_unavailable_stub_when_tables_missing(): void
    {
        // Access: tabel `access` tidak ada di fp_test_dev; pilihan
        // unit ini adalah stub redirect+flash pada semua method.
        $this->assertFalse(Schema::hasTable('access'), 'access table must not exist in fp_test_dev.');

        $access = app(AccessController::class);
        $accessResponses = [
            $access->index(Request::create('/admin/access', 'GET')),
            $access->create(),
            $access->store(Request::create('/admin/access', 'POST')),
            $access->edit(1),
            $access->update(Request::create('/admin/access/1', 'PUT'), 1),
            $access->destroy(1),
        ];

        foreach ($accessResponses as $response) {
            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame(
                'Modul belum tersedia',
                $response->getSession()->get('responseError')
            );
        }

        // LocationUser: hanya index; stub bila tabel location tidak ada.
        $locations = app(LocationUserController::class);
        $response = $locations->index(Request::create('/admin/location-users', 'GET'));

        if (! Schema::hasTable('location')) {
            $this->assertFalse(Schema::hasTable('location'), 'location table must not exist in fp_test_dev.');
            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame(
                'Modul belum tersedia',
                $response->getSession()->get('responseError')
            );
        } else {
            $this->assertInstanceOf(InertiaResponse::class, $response);
            $payload = $response->toResponse($this->inertiaRequest('/admin/location-users'))->getData(true);
            $this->assertSame('admin/locations/Index', $payload['component'] ?? null);
        }
    }

    private function inertiaRequest(string $uri): Request
    {
        return Request::create($uri, 'GET', server: ['HTTP_X_INERTIA' => 'true']);
    }

    private function makeTestAdmin(): void
    {
        DB::table('admin')->insert([
            'username' => self::TEST_USERNAME,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Admin Access Test',
            'level' => 'owner',
        ]);
    }

    private function cleanupAll(): void
    {
        if ($this->createdCustomPriceIds !== []) {
            DB::table('custom_price')->whereIn('id', $this->createdCustomPriceIds)->delete();
            $this->createdCustomPriceIds = [];
        }

        DB::table('bank_account')
            ->where('name', 'like', self::BANK_NAME_PREFIX.'%')
            ->delete();

        if (Schema::hasTable('sms_gateway')) {
            DB::table('sms_gateway')->where('target', 'like', 'zz%')->delete();
        }

        DB::table('admin')->where('username', self::TEST_USERNAME)->delete();
    }
}
