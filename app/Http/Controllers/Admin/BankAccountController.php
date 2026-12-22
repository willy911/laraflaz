<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Throwable;

/**
 * Akun bank/emoney per gateway (tabel bank_account).
 * Padanan CI admin/Bank_account (index, borneo_gateway, cek_mutasi,
 * ovo; gopay/bca di CI adalah kode yang dikomentari).
 *
 * Skema nyata (DESCRIBE bank_account di fp_test_dev):
 * id, type enum('bank','emoney'), name, username (nullable),
 * pin (nullable), otp (text, nullable), token (text, nullable),
 * access_token (text, nullable), payment_gateway (default
 * 'borneo_gateway'). Tidak ada timestamp.
 *
 * Masking (pola WebsiteConfigController): pin/otp/token/
 * access_token tidak pernah dikirim mentah ke browser — props
 * hanya placeholder '••••••••' bila terisi + flag *_filled.
 * Token website_config (borneo_gateway_token/cekmutasi_token)
 * hanya dikirim sebagai flag filled. Pada update, secret
 * kosong/placeholder/tidak dikirim = pertahankan nilai lama.
 *
 * Aksi provider: borneoGateway/cekMutasi/gopay/ovo/bca berjalan normal
 * (tanpa gate). Http:: hanya muncul di gopay/ovo dan hanya memakai
 * kredensial runtime dari baris bank_account, tidak ada kredensial
 * yang disalin dari CI.
 *
 * Isi aksi mengikuti CI sejauh aman:
 *  - borneoGateway: simpan website_config borneo_gateway_token +
 *    access_token baris borneo_gateway (CI tidak memanggil HTTP).
 *  - cekMutasi: simpan website_config cekmutasi_token (key kanonis
 *    Laravel; getter CI yang tidak konsisten 'cek_mutasi_token'
 *    diterima sebagai alias baca) + username baris cekmutasi.
 *    Sinkronisasi mutasi eksternal adalah tugas cron yang sudah
 *    terporting, bukan aksi halaman ini.
 *  - gopay: CI menonaktifkan method ini; library Gopay CI memakai
 *    header client hardcoded (tidak disalin). Di sini hanya
 *    memeriksa riwayat transaksi dengan Bearer token runtime dari
 *    database.
 *  - ovo: alur OTP/login multi-langkah library Ovo CI memakai
 *    konstanta client-id/device-id hardcoded (tidak disalin).
 *    Di sini hanya memeriksa transaksi terakhir dengan Bearer
 *    token runtime dari database.
 *  - bca: TIDAK ada panggilan HTTP. Scraping sesi klikbca CI
 *    berbasis cookie tidak diporting, dan endpoint pihak ketiga
 *    pada kode CI yang dikomentari (mengirim PIN BCA ke domain
 *    tak dikenal) sengaja tidak diporting demi keamanan.
 *
 * Otorisasi route (auth:admin + level owner) diwiring mandor.
 * URL diasumsikan mengikuti route-map: /admin/bank-accounts
 * (+ /borneo-gateway, /cek-mutasi, /gopay, /ovo, /bca).
 */
class BankAccountController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_URL = '/admin/bank-accounts';

    /** Placeholder untuk secret yang terisi (bukan nilai asli). */
    private const MASK = '••••••••';

    /** @var list<string> */
    private const SECRET_COLUMNS = ['pin', 'otp', 'token', 'access_token'];

    /** @var list<string> */
    private const BORNEO_PROVIDERS = ['bca', 'bni', 'gopay', 'ovo'];

    /** @var list<string> */
    private const CEKMUTASI_PROVIDERS = ['bca', 'bri', 'mandiri', 'bni', 'mandiri_online', 'btpn_jenius'];

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->input('search', ''));

        $query = BankAccount::query()
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('payment_gateway', 'like', '%'.$search.'%')
                        ->orWhere('username', 'like', '%'.$search.'%');
                });
            });

        $accounts = $this->applyTableSort($query, $request, '', 'asc', 'bank_account')
            ->orderBy('payment_gateway')
            ->orderBy('name')
            ->paginate(30)
            ->withQueryString()
            ->through(fn (BankAccount $account): array => $this->present($account));

        $grouped = BankAccount::query()
            ->orderBy('name')
            ->get()
            ->groupBy('payment_gateway');

        $presentGroup = fn (string $gateway): array => ($grouped->get($gateway) ?? collect())
            ->map(fn (BankAccount $account): array => $this->present($account))
            ->values()
            ->all();

        return Inertia::render('admin/bank-accounts/Index', [
            'accounts' => $accounts,
            'borneoGateway' => [
                'token_filled' => $this->configFilled('borneo_gateway_token'),
                'providers' => self::BORNEO_PROVIDERS,
                'accounts' => $presentGroup('borneo_gateway'),
            ],
            'cekMutasi' => [
                'token_filled' => $this->configFilled('cekmutasi_token')
                    || $this->configFilled('cek_mutasi_token'),
                'providers' => self::CEKMUTASI_PROVIDERS,
                'accounts' => $presentGroup('cekmutasi'),
            ],
            'providerAccounts' => [
                'gopay' => $this->presentByName('gopay'),
                'ovo' => $this->presentByName('ovo'),
                'bca' => $this->presentByName('bca'),
            ],
            'filters' => ['search' => $search],
        ]);
    }

    public function create(): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        return Inertia::render('admin/bank-accounts/Create', [
            'bankAccount' => null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $this->validateAccount($request);

        $account = BankAccount::create($this->buildPayload($validated, null));

        return redirect(self::INDEX_URL)
            ->with('responseSuccess', "Data #{$account->id} berhasil ditambahkan.");
    }

    public function edit(int $id): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $account = BankAccount::query()->findOrFail($id);

        return Inertia::render('admin/bank-accounts/Edit', [
            'bankAccount' => $this->present($account),
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $account = BankAccount::query()->findOrFail($id);
        $validated = $this->validateAccount($request, $account);

        $account->forceFill($this->buildPayload($validated, $account))->save();

        return redirect(self::INDEX_URL)
            ->with('responseSuccess', "Data #{$id} berhasil diperbarui.");
    }

    public function destroy(int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $account = BankAccount::query()->findOrFail($id);
        $account->delete();

        return redirect()->back(fallback: self::INDEX_URL)
            ->with('responseSuccess', "Data #{$id} berhasil dihapus.");
    }

    /**
     * Simpan token Borneo Gateway + access_token per bank (CI
     * borneo_gateway). Lokal saja — CI tidak memanggil HTTP di sini.
     */
    public function borneoGateway(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $token = $this->stringInput($request, 'borneo_gateway_token');

        if ($token !== '' && $token !== self::MASK) {
            $this->storeWebsiteConfig('borneo_gateway_token', $token);
        }

        foreach (self::BORNEO_PROVIDERS as $name) {
            $value = $this->stringInput($request, 'borneo_gateway_'.$name);

            if ($value === '' || $value === self::MASK) {
                continue;
            }

            BankAccount::query()
                ->where('name', $name)
                ->where('payment_gateway', 'borneo_gateway')
                ->update([
                    'username' => null,
                    'pin' => null,
                    'otp' => null,
                    'token' => null,
                    'access_token' => $value,
                ]);
        }

        return back()->with('responseSuccess', 'Update Akun Bank Borneo Gateway Berhasil !!.');
    }

    /**
     * Simpan API signature CekMutasi + username (nomor akun) per
     * bank (CI cek_mutasi). Lokal saja — sinkronisasi mutasi
     * eksternal ada di cron, bukan di aksi halaman ini.
     */
    public function cekMutasi(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $token = $this->stringInput($request, 'cekmutasi_token');

        if ($token === '') {
            $token = $this->stringInput($request, 'cek_mutasi_token');
        }

        if ($token !== '' && $token !== self::MASK) {
            $this->storeWebsiteConfig('cekmutasi_token', $token);
        }

        foreach (self::CEKMUTASI_PROVIDERS as $name) {
            $value = $this->stringInput($request, 'cekmutasi_'.$name);

            if ($value === '' || $value === self::MASK) {
                continue;
            }

            BankAccount::query()
                ->where('name', $name)
                ->where('payment_gateway', 'cekmutasi')
                ->update([
                    'username' => $value,
                    'pin' => null,
                    'otp' => null,
                    'token' => null,
                    'access_token' => null,
                ]);
        }

        return back()->with('responseSuccess', 'Update Akun Bank Cek Mutasi Berhasil !!.');
    }

    /**
     * Periksa riwayat transaksi Gopay dengan Bearer token runtime
     * dari baris bank_account 'gopay'. Header client library CI
     * yang hardcoded tidak disalin.
     */
    public function gopay(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $token = (string) (BankAccount::query()->where('name', 'gopay')->first()?->access_token ?? '');

        if ($token === '') {
            return back()->with('responseError', 'Token akses Gopay belum terisi.');
        }

        try {
            $response = Http::timeout(15)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Authorization' => 'Bearer '.$token,
                ])
                ->get('https://customer.gopayapi.com/v1/users/transaction-history', [
                    'page' => 1,
                    'limit' => 20,
                ]);
        } catch (Throwable) {
            return back()->with('responseError', 'Terjadi kesalahan saat mengambil mutasi Gopay.');
        }

        if (! $response->successful()) {
            return back()->with('responseError', 'Terjadi kesalahan saat mengambil mutasi Gopay.');
        }

        return back()->with('responseSuccess', 'Mutasi Gopay berhasil diambil.');
    }

    /**
     * Periksa transaksi terakhir OVO dengan Bearer token runtime
     * dari baris bank_account 'ovo'. Konstanta client-id/device-id
     * library CI yang hardcoded tidak disalin; alur OTP/login
     * multi-langkahnya tidak diporting.
     */
    public function ovo(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $token = (string) (BankAccount::query()->where('name', 'ovo')->first()?->access_token ?? '');

        if ($token === '') {
            return back()->with('responseError', 'Token akses OVO belum terisi.');
        }

        try {
            $response = Http::timeout(15)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Authorization' => 'Bearer '.$token,
                ])
                ->get('https://api.ovo.id/wallet/transaction/last', ['limit' => 5]);
        } catch (Throwable) {
            return back()->with('responseError', 'Terjadi kesalahan saat mengambil mutasi OVO.');
        }

        if (! $response->successful()) {
            return back()->with('responseError', 'Terjadi kesalahan saat mengambil mutasi OVO.');
        }

        return back()->with('responseSuccess', 'Mutasi OVO berhasil diambil.');
    }

    /**
     * Aksi BCA. Sengaja tanpa Http::: scraping sesi klikbca CI
     * berbasis cookie tidak diporting, dan pengiriman PIN BCA ke
     * endpoint pihak ketiga pada kode CI yang dikomentari juga
     * tidak diporting.
     */
    public function bca(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        return back()->with('responseError', 'Aksi BCA belum diimplementasikan pada porting ini.');
    }

    private function stringInput(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? trim($value) : '';
    }

    private function storeWebsiteConfig(string $name, string $value): void
    {
        DB::table('website_config')->updateOrInsert(
            ['name' => $name],
            ['value' => $value]
        );
    }

    private function configFilled(string $name): bool
    {
        $stored = DB::table('website_config')->where('name', $name)->value('value');

        return $stored !== null && (string) $stored !== '';
    }

    /**
     * @return array<string, mixed>
     */
    private function validateAccount(Request $request, ?BankAccount $account = null): array
    {
        $gateway = trim((string) $request->input('payment_gateway', ''));

        if ($gateway === '') {
            $gateway = (string) ($account?->payment_gateway ?? 'borneo_gateway');
        }

        return $request->validate([
            'type' => ['required', Rule::in(['bank', 'emoney'])],
            'name' => [
                'required', 'string', 'max:50',
                Rule::unique('bank_account', 'name')
                    ->where(fn ($query) => $query->where('payment_gateway', $gateway))
                    ->ignore($account?->id),
            ],
            'payment_gateway' => ['nullable', 'string', 'max:50'],
            'username' => ['nullable', 'string', 'max:50'],
            'pin' => ['nullable', 'string'],
            'otp' => ['nullable', 'string'],
            'token' => ['nullable', 'string'],
            'access_token' => ['nullable', 'string'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function buildPayload(array $validated, ?BankAccount $account): array
    {
        $isUpdate = $account !== null;

        $payload = [
            'type' => $validated['type'],
            'name' => trim((string) $validated['name']),
            'payment_gateway' => ! empty($validated['payment_gateway'] ?? null)
                ? trim((string) $validated['payment_gateway'])
                : ($isUpdate ? (string) $account->payment_gateway : 'borneo_gateway'),
            'username' => $validated['username'] ?? ($isUpdate ? $account->username : null),
        ];

        foreach (self::SECRET_COLUMNS as $column) {
            $incoming = $validated[$column] ?? null;

            // Update: kosong/placeholder/tidak dikirim = pertahankan lama.
            if ($isUpdate && ($incoming === null || $incoming === '' || $incoming === self::MASK)) {
                continue;
            }

            $payload[$column] = $incoming;
        }

        return $payload;
    }

    /**
     * Presenter aman: secret di-mask, tidak pernah mentah.
     *
     * @return array<string, mixed>
     */
    private function present(BankAccount $account): array
    {
        $item = [
            'id' => (int) $account->id,
            'type' => (string) $account->type,
            'name' => (string) $account->name,
            'payment_gateway' => (string) $account->payment_gateway,
            'username' => (string) ($account->username ?? ''),
        ];

        foreach (self::SECRET_COLUMNS as $column) {
            $raw = (string) ($account->{$column} ?? '');
            $item[$column] = $raw !== '' ? self::MASK : '';
            $item[$column.'_filled'] = $raw !== '';
        }

        return $item;
    }

    /** @return array<string, mixed>|null */
    private function presentByName(string $name): ?array
    {
        $account = BankAccount::query()->where('name', $name)->first();

        return $account === null ? null : $this->present($account);
    }
}
