<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Child;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Child panel milik user — port CI Childpanel::index() (halaman user).
 *
 * Child panel adalah salinan white-label panel utama dengan domain milik
 * user sendiri (lihat view CI public/childpanel/index): user membayar
 * biaya setup Rp 250.000 sekali, baris `child` berstatus 'Pending', lalu
 * admin mengaktifkannya ('Activated') sambil memberikan nameserver.
 * Provisioning eksternal (domain/nameserver/hosting) dilakukan manual di
 * luar aplikasi — di CI pun tidak ada integrasi eksternal, hanya baris DB,
 * pemotongan saldo, dan pesan "tunggu update nameserver dari admin".
 *
 * Perbedaan aman dari CI (sesuai mandat porting): CI menampilkan SEMUA
 * baris childpanel di halaman user; di sini user hanya melihat miliknya
 * sendiri (filter user_id), dan kolom child_pass (hash password admin
 * child) tidak pernah dikirim ke frontend.
 *
 * Batasan level: CI Childpanel konstruktor hanya mewajibkan login
 * (check_cookie + user()); tidak ada pembatasan level Member/Agen/
 * Reseller. Semua level user yang login boleh melihat dan memesan —
 * gerbangnya hanya saldo >= biaya setup. Perilaku itu dipertahankan.
 */
class ChildPanelController extends Controller
{
    /** Biaya setup persis CI Childpanel::index() dan Api case childpanel. */
    public const SETUP_PRICE = 250000;

    public function index(Request $request): InertiaResponse
    {
        $userId = $this->userId($request);

        $childpanels = Child::query()
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->paginate(20)
            ->through(fn (Child $child): array => $this->safeChild($child));

        return Inertia::render('user/childpanel/index', [
            'childpanels' => $childpanels,
            'setupPrice' => self::SETUP_PRICE,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $userId = $this->userId($request);

        // Rules persis CI: domain required; child_username alpha_numeric
        // 5-12; child_pass min 5; child_pass2 matches child_pass.
        $validated = $request->validate([
            'domain' => ['required', 'string', 'max:120'],
            'child_username' => ['required', 'alpha_num', 'min:5', 'max:12'],
            'child_pass' => ['required', 'string', 'min:5'],
            'child_pass2' => ['required', 'same:child_pass'],
        ], [
            'domain.required' => 'Domain wajib diisi.',
            'domain.max' => 'Domain maksimal 120 karakter.',
            'child_username.required' => 'Username admin wajib diisi.',
            'child_username.alpha_num' => 'Username admin hanya boleh huruf dan angka.',
            'child_username.min' => 'Username admin minimal 5 karakter.',
            'child_username.max' => 'Username admin maksimal 12 karakter.',
            'child_pass.required' => 'Password admin wajib diisi.',
            'child_pass.min' => 'Password admin minimal 5 karakter.',
            'child_pass2.required' => 'Konfirmasi password wajib diisi.',
            'child_pass2.same' => 'Konfirmasi password tidak sama dengan password admin.',
        ]);

        // CI men-lowercase-kan domain dan username sebelum menyimpan.
        $domain = strtolower(trim($validated['domain']));
        $childUsername = strtolower(trim($validated['child_username']));

        // Domain unik di seluruh tabel child (pesan persis CI).
        if (Child::query()->where('domain', $domain)->exists()) {
            throw ValidationException::withMessages([
                'domain' => 'Domain sudah terdaftar !! Harap gunakan domain lain.',
            ]);
        }

        $now = now()->toDateTimeString();

        $created = DB::transaction(function () use ($userId, $domain, $childUsername, $validated, $now) {
            $lockedUser = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();

            if ((float) $lockedUser->balance < self::SETUP_PRICE) {
                return null;
            }

            $child = Child::query()->create([
                'user_id' => $userId,
                'domain' => $domain,
                'child_username' => $childUsername,
                'child_pass' => Hash::make($validated['child_pass']),
                // Status default DB 'Pending'; ditulis eksplisit agar
                // tidak bergantung pada default kolom.
                'status' => 'Pending',
                'created_at' => $now,
                // Kolom updated_at NOT NULL tanpa default di skema nyata;
                // CI lama tidak mengisinya (mode non-strict). Di sini
                // diisi agar aman di mode strict.
                'updated_at' => $now,
            ]);

            $lockedUser->forceFill([
                'balance' => (float) $lockedUser->balance - self::SETUP_PRICE,
            ])->save();

            return $child;
        });

        if ($created === null) {
            return back(fallback: '/childpanel')
                ->with('responseError', 'Saldo anda tidak mencukupi untuk melakukan pesanan ini');
        }

        return back(fallback: '/childpanel')
            ->with('responseSuccess', 'Child panel berhasil dibuat. Tunggu Update Nameserver dari admin max 1x24 Jam');
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        if (! $user) {
            abort(401);
        }

        return (int) $user->getKey();
    }

    /** @return array<string, mixed> Tanpa child_pass/secret apa pun. */
    private function safeChild(Child $child): array
    {
        return [
            'id' => (int) $child->id,
            'user_id' => (int) $child->user_id,
            'domain' => $child->domain,
            'child_username' => $child->child_username,
            'status' => $child->status,
            'created_at' => $child->created_at,
            'updated_at' => $child->updated_at,
        ];
    }
}
