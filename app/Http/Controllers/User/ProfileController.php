<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\LogBalanceUsage;
use App\Models\LogLoginUser;
use App\Models\User;
use App\Support\UserSessionRevoker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Profil & pengaturan akun user — port CI User::setting() + log_login()
 * + log_balance_usage() (versi ringkas di halaman yang sama).
 *
 * CI setting() adalah satu form: full_name (required|alpha_numeric_spaces|
 * max 20), whatsapp_number (unik bila berubah), layout (preset), password
 * saat ini (required, diverifikasi password_verify sebelum menyimpan apa
 * pun), new_password (min 5, opsional), confirm_new_password (matches).
 * Email & username readonly di view CI dan tidak pernah disimpan controller.
 *
 * Porting ini memecah form CI menjadi dua aksi (sesuai kontrak wiring):
 * update() untuk field profil dan updatePassword() untuk ganti password.
 * Keduanya tetap mewajibkan password saat ini yang benar (Hash::check,
 * mirror password_verify CI) — termasuk perubahan profil saja, persis
 * form tunggal CI.
 *
 * Keamanan props: index() hanya mengirim allowlist field publik lewat
 * safeProfile(). password, pin, api_key, token, log_token,
 * verification_key, dan remember_token tidak pernah ikut — termasuk
 * api_key milik sendiri yang di CI ditampilkan di halaman setting;
 * penampilannya sengaja dihilangkan dari props demi kontrak aman ini.
 */
class ProfileController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $user = $this->authenticatedUser($request);

        $loginLogs = LogLoginUser::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'user_id', 'ip_address', 'user_agent', 'created_at'])
            ->map(fn (LogLoginUser $log): array => [
                'id' => (int) $log->id,
                'user_id' => (int) $log->user_id,
                'ip_address' => $log->ip_address,
                'user_agent' => $log->user_agent,
                'created_at' => $log->created_at,
            ])
            ->values();

        $balanceLogs = LogBalanceUsage::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'user_id', 'type', 'category', 'amount', 'beginning_balance', 'last_balance', 'description', 'created_at'])
            ->map(fn (LogBalanceUsage $log): array => [
                'id' => (int) $log->id,
                'user_id' => (int) $log->user_id,
                'type' => $log->type,
                'category' => $log->category,
                'amount' => (float) $log->amount,
                'beginning_balance' => (float) $log->beginning_balance,
                'last_balance' => (float) $log->last_balance,
                'description' => $log->description,
                'created_at' => $log->created_at,
            ])
            ->values();

        return Inertia::render('user/profile/index', [
            'profile' => $this->safeProfile($user),
            'loginLogs' => $loginLogs,
            'balanceLogs' => $balanceLogs,
            'layouts' => PreferenceController::LAYOUTS,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $this->authenticatedUser($request);

        // CI: password (saat ini) required dan wajib benar sebelum form
        // setting menyimpan perubahan apa pun. Nama field CI "password"
        // diterima sebagai alias current_password.
        if (! $request->filled('current_password') && $request->filled('password')) {
            $request->merge(['current_password' => $request->input('password')]);
        }

        // CI: full_name required|alpha_numeric_spaces|max_length[20];
        // whatsapp_number hanya divalidasi unik bila berubah — aturan
        // unik kecuali milik sendiri ekuivalen. Email/username CI
        // readonly: field apa pun yang dikirim untuk email, username,
        // balance, level, dsb. diabaikan (allowlist di bawah).
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'full_name' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9 ]+$/'],
            'whatsapp_number' => [
                'nullable',
                'string',
                'max:50',
                'regex:/^\d+$/',
                Rule::unique('user', 'whatsapp_number')->ignore($user->id),
            ],
            'layout' => ['nullable', 'string', Rule::in(PreferenceController::LAYOUTS)],
        ], [
            'current_password.required' => 'Password saat ini wajib diisi.',
            'full_name.required' => 'Nama lengkap wajib diisi.',
            'full_name.max' => 'Nama lengkap maksimal 20 karakter.',
            'full_name.regex' => 'Nama lengkap hanya boleh berisi huruf, angka, dan spasi.',
            'whatsapp_number.regex' => 'Nomor WhatsApp hanya boleh berisi angka.',
            'whatsapp_number.max' => 'Nomor WhatsApp maksimal 50 karakter.',
            'whatsapp_number.unique' => 'Nomor whatsapp_number sudah tertaut dengan akun lain.',
            'layout.in' => 'Layout tidak valid.',
        ]);

        if (! Hash::check($validated['current_password'], (string) $user->password)) {
            return back()
                ->withErrors(['current_password' => 'Password salah.'])
                ->with('responseError', 'Password salah.')
                ->withInput($request->except(['current_password', 'password']));
        }

        $data = [
            'full_name' => trim($validated['full_name']),
        ];

        if ($request->exists('whatsapp_number')) {
            $whatsapp = isset($validated['whatsapp_number']) ? trim((string) $validated['whatsapp_number']) : '';
            $data['whatsapp_number'] = $whatsapp !== '' ? $whatsapp : null;
        }

        if (! empty($validated['layout'] ?? null)) {
            $data['layout'] = $validated['layout'];
        }

        $user->forceFill($data)->save();

        return back()->with('responseSuccess', 'Informasi akun Anda berhasil diperbaharui.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $user = $this->authenticatedUser($request);
        $this->normalizePasswordAliases($request);

        // CI: password (saat ini) required + password_verify wajib benar
        // sebelum password baru disimpan; new_password min_length[5],
        // confirm_new_password matches[new_password]. Nama field
        // Laravel: current_password + password + password_confirmation.
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:5', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
        ], [
            'current_password.required' => 'Password saat ini wajib diisi.',
            'password.required' => 'Password baru wajib diisi.',
            'password.min' => 'Password baru minimal 5 karakter.',
            'password.confirmed' => 'Konfirmasi password baru tidak cocok.',
            'password_confirmation.required' => 'Konfirmasi password baru wajib diisi.',
        ]);

        if (! Hash::check($validated['current_password'], (string) $user->password)) {
            return back()
                ->withErrors(['current_password' => 'Password salah.'])
                ->with('responseError', 'Password salah.')
                ->withInput($request->except(['current_password', 'password', 'password_confirmation', 'new_password', 'confirm_new_password']));
        }

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'token' => '',
            'log_token' => '',
        ])->save();

        // Hanguskan link reset yang mungkin masih aktif untuk email ini.
        if (Schema::hasTable('password_reset_tokens')) {
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        }

        // Rotasi remember_token dan cabut sesi lain; sesi saat ini tetap.
        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;
        app(UserSessionRevoker::class)->revoke($user, $currentSessionId);

        return back()->with('responseSuccess', 'Password berhasil diubah.');
    }

    /**
     * @return array<string, mixed> Field publik saja; tidak ada
     *                              password/pin/api_key/token/dll.
     */
    private function safeProfile(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'username' => $user->username,
            'full_name' => $user->full_name,
            'email' => $user->email,
            'whatsapp_number' => $user->whatsapp_number,
            'balance' => (float) $user->balance,
            'level' => $user->level,
            'status' => (int) $user->status,
            'is_verif' => (int) $user->is_verif,
            'is_read_popup' => (int) $user->is_read_popup,
            'mode' => (string) ($user->mode ?? 'false'),
            'layout' => $user->layout,
            'created_at' => $user->created_at,
            'updated_at' => $user->updated_at,
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();

        if (! $user) {
            abort(401);
        }

        // Ambil baris terbaru agar hash password & preferensi tidak basi
        // bila instance hasil resolver sudah termutasi request sebelumnya.
        return User::query()->findOrFail($user->getKey());
    }

    /**
     * Terima juga nama field form CI (password = saat ini,
     * new_password, confirm_new_password) sebagai alias.
     */
    private function normalizePasswordAliases(Request $request): void
    {
        if ($request->has('new_password')) {
            if (! $request->has('current_password') && $request->has('password')) {
                $request->merge(['current_password' => $request->input('password')]);
            }

            $request->merge(['password' => $request->input('new_password')]);
        }

        if (! $request->has('password_confirmation')) {
            if ($request->has('confirm_new_password')) {
                $request->merge(['password_confirmation' => $request->input('confirm_new_password')]);
            } elseif ($request->has('confirm_password')) {
                $request->merge(['password_confirmation' => $request->input('confirm_password')]);
            }
        }
    }
}
