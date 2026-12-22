<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesAdminOwner;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Admin pengguna (pelanggan): index/detail/create/edit/delete + status,
 * verifikasi, dan generate API key. Padanan CI admin/User
 * (index, form, delete, detail, status, verif, generate_api_key);
 * aksi hof tidak termasuk kontrak modul ini.
 *
 * Keamanan props: hanya kolom aman yang dipilih secara eksplisit.
 * password, pin, api_key, verification_key, log_token, token, dan
 * remember_token tidak pernah dikirim ke browser — termasuk di detail
 * (CI lama menampilkannya di detail, sengaja tidak dipertahankan).
 * Generate API key hanya menyimpan key baru; key tidak ditampilkan
 * di props halaman maupun flash.
 *
 * Perilaku mengikuti CI: delete menghapus user beserta data terkaitnya
 * (log login/register, deposit, order, cookie, log saldo, tiket) dalam
 * satu transaksi. Deviasi sadar dari CI: edit tidak lagi memaksa
 * status=1 dan tidak me-rotasi api_key/verification_key/created_at.
 */
class UserController extends Controller
{
    use AuthorizesAdminOwner;

    /** @var list<string> Kolom aman yang boleh tampil ke browser (admin). */
    private const SAFE_FIELDS = [
        'id',
        'username',
        'email',
        'full_name',
        'balance',
        'level',
        'status',
        'is_verif',
        'whatsapp_number',
        'created_at',
        'updated_at',
    ];

    private const LEVELS = ['Member', 'Agen', 'Reseller', 'Owner'];

    /** Tabel terkait yang ikut dihapus CI saat user dihapus: [tabel, kolom]. */
    private const CASCADE_TABLES = [
        'log_login_user',
        'log_register_user',
        'deposit',
        'order_list',
        'cookie',
        'log_balance_usage',
        'ticket',
    ];

    private const INDEX_URL = '/admin/user';

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $search = trim((string) $request->input('search', ''));
        $status = $request->input('status');
        $isVerif = $request->input('is_verif');
        $level = $request->input('level');

        $baseQuery = User::query()
            ->select(self::SAFE_FIELDS)
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('username', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%');
                });
            });

        $queries = [
            'total' => (clone $baseQuery)->count(),
            'active' => (clone $baseQuery)->where('status', 1)->count(),
            'inactive' => (clone $baseQuery)->where('status', 0)->count(),
            'verified' => (clone $baseQuery)->where('is_verif', 1)->count(),
            'unverified' => (clone $baseQuery)->where('is_verif', 0)->count(),
        ];

        $usersQuery = (clone $baseQuery)
            ->when($this->flagFilter($status) !== null, fn ($query) => $query->where('status', $this->flagFilter($status)))
            ->when($this->flagFilter($isVerif) !== null, fn ($query) => $query->where('is_verif', $this->flagFilter($isVerif)))
            ->when(is_string($level) && in_array($level, self::LEVELS, true), fn ($query) => $query->where('level', $level));

        $users = $this->applyTableSort($usersQuery, $request, 'id', 'desc', 'user')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('admin/users/Index', [
            'users' => $users,
            'queries' => $queries,
            'filters' => [
                'search' => $search,
                'status' => $status !== null && $status !== '' ? (string) $status : '',
                'is_verif' => $isVerif !== null && $isVerif !== '' ? (string) $isVerif : '',
                'level' => is_string($level) ? $level : '',
            ],
        ]);
    }

    public function show(int $id, ?Request $request = null): InertiaResponse|JsonResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $user = User::query()->select(self::SAFE_FIELDS)->findOrFail($id);

        $totalOrder = DB::table('order_list')
            ->where('user_id', $id)
            ->selectRaw('COALESCE(SUM(price), 0) AS rupiah, COUNT(*) AS total')
            ->first();

        $data = [
            'user' => $user,
            'totalOrder' => [
                'rupiah' => (float) ($totalOrder->rupiah ?? 0),
                'total' => (int) ($totalOrder->total ?? 0),
            ],
            // Hanya status keberadaan key; nilainya sendiri tidak pernah dikirim.
            'apiKeySet' => (bool) DB::table('user')->where('id', $id)->value('api_key'),
        ];

        $request ??= request();

        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('admin/users/Show', $data);
    }

    public function create(): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        return Inertia::render('admin/users/Create');
    }

    public function store(Request $request): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'username' => [
                'required', 'string', 'min:5', 'max:12',
                'regex:/^[A-Za-z0-9_]+$/',
                Rule::unique('user', 'username'),
            ],
            'email' => [
                'required', 'string', 'email', 'max:255',
                Rule::unique('user', 'email'),
            ],
            'full_name' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'min:5'],
            'balance' => ['nullable', 'numeric', 'min:0'],
            'level' => ['nullable', Rule::in(self::LEVELS)],
            'whatsapp_number' => ['nullable', 'string', 'min:10', 'max:17', 'regex:/^\+?[0-9]+$/'],
            'pin' => ['nullable', 'integer', 'min:0'],
            'status' => ['nullable', Rule::in([0, 1, '0', '1'])],
            'is_verif' => ['nullable', Rule::in([0, 1, '0', '1'])],
        ], [
            'username.unique' => 'Username sudah terdaftar ada di database.',
            'email.unique' => 'Email sudah terdaftar ada di database.',
        ]);

        $apiKey = $this->generateUniqueApiKey();

        $user = User::create([
            'username' => Str::lower(trim($validated['username'])),
            'password' => Hash::make($validated['password']),
            'full_name' => trim($validated['full_name']),
            'email' => Str::lower(trim($validated['email'])),
            'balance' => (float) ($validated['balance'] ?? 0),
            'level' => $validated['level'] ?? 'Member',
            'status' => isset($validated['status']) ? (int) $validated['status'] : 1,
            'api_key' => $apiKey,
            'whatsapp_number' => ! empty($validated['whatsapp_number']) ? trim($validated['whatsapp_number']) : null,
            // PIN disimpan apa adanya (kolom integer); tidak pernah ditampilkan.
            'pin' => (int) ($validated['pin'] ?? 0),
            'verification_key' => Str::random(40),
            'is_verif' => isset($validated['is_verif']) ? (int) $validated['is_verif'] : 1,
            // Kolom NOT NULL tanpa default di tabel lama.
            'whitelist_ip' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return redirect(self::INDEX_URL)
            ->with('responseSuccess', "Data #{$user->id} berhasil ditambahkan.");
    }

    public function edit(int $id): InertiaResponse|RedirectResponse
    {
        if ($denied = $this->ownerDenied()) {
            return $denied;
        }

        $user = User::query()->select(self::SAFE_FIELDS)->findOrFail($id);

        return Inertia::render('admin/users/Edit', [
            'user' => $user,
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $user = User::query()->findOrFail($id);

        $validated = $request->validate([
            'username' => [
                'required', 'string', 'min:5', 'max:12',
                'regex:/^[A-Za-z0-9_]+$/',
                Rule::unique('user', 'username')->ignore($user->id),
            ],
            'email' => [
                'required', 'string', 'email', 'max:255',
                Rule::unique('user', 'email')->ignore($user->id),
            ],
            'full_name' => ['required', 'string', 'max:100'],
            // Password kosong = tidak berubah (semantik CI edit).
            'password' => ['nullable', 'string', 'min:5'],
            'balance' => ['nullable', 'numeric', 'min:0'],
            'level' => ['nullable', Rule::in(self::LEVELS)],
            'whatsapp_number' => ['nullable', 'string', 'min:10', 'max:17', 'regex:/^\+?[0-9]+$/'],
            'pin' => ['nullable', 'integer', 'min:0'],
            'status' => ['nullable', Rule::in([0, 1, '0', '1'])],
            'is_verif' => ['nullable', Rule::in([0, 1, '0', '1'])],
        ], [
            'username.unique' => 'Username sudah terdaftar ada di database.',
            'email.unique' => 'Email sudah terdaftar ada di database.',
        ]);

        $data = [
            'username' => Str::lower(trim($validated['username'])),
            'full_name' => trim($validated['full_name']),
            'email' => Str::lower(trim($validated['email'])),
            'balance' => (float) ($validated['balance'] ?? $user->balance),
            'level' => $validated['level'] ?? $user->level,
            'whatsapp_number' => ! empty($validated['whatsapp_number']) ? trim($validated['whatsapp_number']) : $user->whatsapp_number,
            'updated_at' => now(),
        ];

        $originalEmail = (string) $user->email;
        $passwordChanged = false;

        if (! empty($validated['password'])) {
            $data['password'] = Hash::make($validated['password']);
            $data['token'] = '';
            $data['log_token'] = '';
            $passwordChanged = true;
        }

        if ($request->filled('pin')) {
            $data['pin'] = (int) $validated['pin'];
        }

        if (isset($validated['status'])) {
            $data['status'] = (int) $validated['status'];
        }

        if (isset($validated['is_verif'])) {
            $data['is_verif'] = (int) $validated['is_verif'];
        }

        $user->forceFill($data)->save();

        if ((int) $user->status !== 1) {
            $this->revokeUserSessions($user);
        }

        if ($passwordChanged && Schema::hasTable('password_reset_tokens')) {
            $emails = array_values(array_unique(array_filter(
                [$originalEmail, (string) $user->email],
                static fn (string $email): bool => $email !== ''
            )));

            if ($emails !== []) {
                DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
            }
        }

        return redirect(self::INDEX_URL)
            ->with('responseSuccess', "Data #{$user->id} berhasil diperbarui.");
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $user = User::query()->findOrFail($id);

        // Semantik CI delete(): user beserta data terkaitnya dihapus.
        DB::transaction(function () use ($user): void {
            foreach (self::CASCADE_TABLES as $table) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, 'user_id')) {
                    DB::table($table)->where('user_id', $user->id)->delete();
                }
            }

            $user->delete();
        });

        return redirect()->back(fallback: self::INDEX_URL)
            ->with('responseSuccess', "Data #{$id} berhasil dihapus.");
    }

    public function toggleStatus(Request $request, int $id): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $user = User::query()->findOrFail($id);
        $status = $this->toggleValue($request, (int) $user->status);

        $user->forceFill([
            'status' => $status,
            'updated_at' => now(),
        ])->save();

        if ((int) $user->status !== 1) {
            $this->revokeUserSessions($user);
        }

        return $this->respond($request, 'Status berhasil diubah.');
    }

    public function toggleVerif(Request $request, int $id): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $user = User::query()->findOrFail($id);
        $isVerif = $this->toggleValue($request, (int) $user->is_verif);

        $user->forceFill([
            'is_verif' => $isVerif,
            'updated_at' => now(),
        ])->save();

        return $this->respond($request, 'Verifikasi berhasil diubah.');
    }

    public function generateApiKey(Request $request, int $id): RedirectResponse|JsonResponse
    {
        if ($denied = $this->ownerDenied($request)) {
            return $denied;
        }

        $user = User::query()->findOrFail($id);

        $user->forceFill([
            'api_key' => $this->generateUniqueApiKey(),
            'updated_at' => now(),
        ])->save();

        // Key baru tidak ditampilkan di mana pun (props/flash/response):
        // admin hanya diberi tahu bahwa pembuatan ulang berhasil.
        return $this->respond($request, 'API key berhasil dibuat ulang.');
    }

    /**
     * Cabut akses user nonaktif: rotasi remember_token (membatalkan cookie
     * "remember me") dan hapus semua sesi database milik user. Pengecekan
     * schema defensif agar tetap aman bila tabel/kolom tidak tersedia.
     */
    private function revokeUserSessions(User $user): void
    {
        if (Schema::hasTable('user') && Schema::hasColumn('user', 'remember_token')) {
            $user->forceFill(['remember_token' => Str::random(60)])->save();
        }

        if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
    }

    private function generateUniqueApiKey(): string
    {
        do {
            $key = Str::random(32);
        } while (User::query()->where('api_key', $key)->exists());

        return $key;
    }

    private function toggleValue(Request $request, int $current): int
    {
        if ($request->filled('status') && in_array((string) $request->input('status'), ['0', '1'], true)) {
            return (int) $request->input('status');
        }

        return $current === 1 ? 0 : 1;
    }

    private function respond(Request $request, string $message): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return redirect()->back(fallback: self::INDEX_URL)->with('responseSuccess', $message);
    }

    private function flagFilter(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return in_array((string) $value, ['0', '1'], true) ? (int) $value : null;
    }
}
