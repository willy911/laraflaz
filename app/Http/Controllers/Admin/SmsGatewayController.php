<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Gateway SMS (padanan CI admin/Sms_gateway: index, form, delete).
 *
 * Verifikasi skema (fp_test_dev, SHOW TABLES 2026-12-16): tabel
 * `sms_gateway` TIDAK ADA (hanya `log_sms`). Mengikuti brief, tabel
 * tidak dibuat/di-migrate oleh unit ini. Controller bersifat
 * dinamis:
 *  - Tabel tidak ada -> semua method kontrak redirect + flash
 *    responseError 'Modul belum tersedia'. Perilaku ini yang aktif
 *    pada database saat ini dan di-assert oleh test.
 *  - Tabel ada -> CRUD penuh atas kolom yang dikenal dari CI
 *    (index CI: id, target, msg, created_at, updated_at), ditambah
 *    kolom secret apa pun yang benar-benar ada di tabel dari daftar
 *    kandidat di bawah.
 *
 * Masking (pola WebsiteConfigController): kolom kandidat secret
 * yang ada di tabel tidak pernah dikirim mentah ke browser; props
 * hanya berisi placeholder '••••••••' bila terisi + flag filled.
 * Pada update, secret kosong/placeholder/tidak dikirim =
 * pertahankan nilai lama.
 *
 * Deviasi sadar dari CI: pengiriman SMS eksternal saat create
 * (curl ke smsgateway.me dengan header Authorization hardcoded di
 * controller CI) TIDAK diporting — kredensial hardcoded tidak
 * disalin dan tidak ada Http:: sama sekali di controller ini.
 * Selain itu edit CI lama salah memakai page_model/title/content;
 * di sini edit memakai kolom sms_gateway yang sama dengan store.
 *
 * Otorisasi route (auth:admin + level owner) diwiring mandor.
 */
class SmsGatewayController extends Controller
{
    use AuthorizesAdminOwner;

    private const INDEX_URL = '/admin/sms-gateways';

    /** Placeholder untuk secret yang terisi (bukan nilai asli). */
    private const MASK = '••••••••';

    /**
     * Kolom kandidat secret. Hanya yang benar-benar ada di tabel
     * yang dipakai; tidak ada kolom yang dikarang.
     *
     * @var list<string>
     */
    private const SECRET_COLUMN_CANDIDATES = [
        'token', 'api_key', 'secret_key', 'secret', 'password', 'authorization',
    ];

    /** Kolom non-secret yang dikenal dari CI. */
    private const KNOWN_COLUMNS = ['id', 'target', 'msg', 'created_at', 'updated_at'];

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        if (! $this->tableExists()) {
            return $this->unavailable();
        }

        $columns = $this->columns();
        $search = trim((string) $request->input('search', ''));

        $query = DB::table('sms_gateway');

        if ($search !== '') {
            $query->where(function ($query) use ($search, $columns): void {
                foreach (['target', 'msg'] as $column) {
                    if (in_array($column, $columns, true)) {
                        $query->orWhere($column, 'like', '%'.$search.'%');
                    }
                }
            });
        }

        $query = $this->applyTableSort($query, $request, 'id', 'desc', 'sms_gateway');

        $gateways = $query->paginate(30)
            ->withQueryString()
            ->through(fn (object $row): array => $this->present($row, $columns));

        return Inertia::render('admin/sms-gateways/Index', [
            'smsGateways' => $gateways,
            'filters' => ['search' => $search],
            'secretColumns' => $this->secretColumns($columns),
        ]);
    }

    public function create(): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        if (! $this->tableExists()) {
            return $this->unavailable();
        }

        return Inertia::render('admin/sms-gateways/Create', [
            'smsGateway' => null,
            'secretColumns' => $this->secretColumns(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        if (! $this->tableExists()) {
            return $this->unavailable();
        }

        $validated = $request->validate($this->rules());

        $id = DB::table('sms_gateway')->insertGetId($this->payload($validated, isUpdate: false));

        return redirect(self::INDEX_URL)
            ->with('responseSuccess', "Data #{$id} berhasil ditambahkan.");
    }

    public function edit(int $id): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        if (! $this->tableExists()) {
            return $this->unavailable();
        }

        $row = DB::table('sms_gateway')->where('id', $id)->first();

        abort_if($row === null, 404);

        return Inertia::render('admin/sms-gateways/Edit', [
            'smsGateway' => $this->present($row, $this->columns()),
            'secretColumns' => $this->secretColumns(),
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        if (! $this->tableExists()) {
            return $this->unavailable();
        }

        $existing = DB::table('sms_gateway')->where('id', $id)->first();

        abort_if($existing === null, 404);

        $validated = $request->validate($this->rules());

        DB::table('sms_gateway')
            ->where('id', $id)
            ->update($this->payload($validated, isUpdate: true));

        return redirect(self::INDEX_URL)
            ->with('responseSuccess', "Data #{$id} berhasil diperbarui.");
    }

    public function destroy(int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        if (! $this->tableExists()) {
            return $this->unavailable();
        }

        DB::table('sms_gateway')->where('id', $id)->delete();

        return redirect()->back(fallback: self::INDEX_URL)
            ->with('responseSuccess', "Data #{$id} berhasil dihapus.");
    }

    private function tableExists(): bool
    {
        return Schema::hasTable('sms_gateway');
    }

    private function unavailable(): RedirectResponse
    {
        return redirect()->back(fallback: self::INDEX_URL)
            ->with('responseError', 'Modul belum tersedia');
    }

    /** @return list<string> */
    private function columns(): array
    {
        return Schema::getColumnListing('sms_gateway');
    }

    /**
     * Kandidat secret yang benar-benar ada di tabel.
     *
     * @param  list<string>|null  $columns
     * @return list<string>
     */
    private function secretColumns(?array $columns = null): array
    {
        $columns ??= $this->columns();

        return array_values(array_intersect(self::SECRET_COLUMN_CANDIDATES, $columns));
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        $rules = [
            'target' => ['required', 'string', 'max:50'],
            'msg' => ['required', 'string'],
        ];

        foreach ($this->secretColumns() as $column) {
            $rules[$column] = ['nullable', 'string'];
        }

        return $rules;
    }

    /**
     * Susun payload hanya dari kolom yang ada di tabel. Secret
     * update: kosong/placeholder/tidak dikirim = pertahankan lama.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function payload(array $validated, bool $isUpdate): array
    {
        $columns = $this->columns();
        $payload = [];

        foreach (['target', 'msg'] as $column) {
            if (in_array($column, $columns, true) && array_key_exists($column, $validated)) {
                $payload[$column] = $validated[$column];
            }
        }

        foreach ($this->secretColumns($columns) as $column) {
            $incoming = $validated[$column] ?? null;

            if ($isUpdate && ($incoming === null || $incoming === '' || $incoming === self::MASK)) {
                continue;
            }

            $payload[$column] = $incoming === null ? '' : $incoming;
        }

        $now = now()->format('Y-m-d H:i:s');

        if (in_array('updated_at', $columns, true)) {
            $payload['updated_at'] = $now;
        }

        if (! $isUpdate && in_array('created_at', $columns, true)) {
            $payload['created_at'] = $now;
        }

        return $payload;
    }

    /**
     * Presenter aman: secret di-mask, tidak pernah mentah.
     *
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private function present(object $row, array $columns): array
    {
        $item = [];

        foreach (self::KNOWN_COLUMNS as $column) {
            if (in_array($column, $columns, true)) {
                $item[$column] = $row->{$column} ?? null;
            }
        }

        foreach ($this->secretColumns($columns) as $column) {
            $raw = (string) ($row->{$column} ?? '');
            $item[$column] = $raw !== '' ? self::MASK : '';
            $item[$column.'_filled'] = $raw !== '';
        }

        return $item;
    }
}
