<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserRefferal;
use App\Rules\AllowedRegistrationEmailDomain;
use App\Services\Captcha\CaptchaVerifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class UserAuthController extends Controller
{
    public function showLogin(): RedirectResponse|InertiaResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect('/');
        }

        return Inertia::render('auth/login', [
            'googleAuthEnabled' => $this->googleAuthEnabled(),
        ]);
    }

    public function login(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('username', trim($validated['username']))->first();

        if (! $user || ! $user->password || ! Hash::check($validated['password'], $user->password)) {
            return back()
                ->withErrors(['username' => 'Username atau password tidak sesuai !!.'])
                ->with('responseError', 'Username atau password tidak sesuai !!.')
                ->withInput($request->except('password'));
        }

        if ((int) $user->status !== 1) {
            return back()
                ->withErrors(['username' => 'Akun anda telah di nonaktifkan !!.'])
                ->with('responseError', 'Akun anda telah di nonaktifkan !!.')
                ->withInput($request->except('password'));
        }

        Auth::guard('web')->login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        return redirect('/')->with('responseSuccess', 'Login berhasil !!.');
    }

    public function showRegister(Request $request): RedirectResponse|InertiaResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect('/');
        }

        return Inertia::render('auth/register', [
            // CI: link /auth/register/{refferal}; username referrer hanya
            // dipakai sebagai prop tampilan, relasi ditulis saat submit.
            'referrer' => $this->referrerUsername($request),
            'googleAuthEnabled' => $this->googleAuthEnabled(),
        ]);
    }

    public function register(Request $request): RedirectResponse
    {
        // CI memakai nama field confirm_password; terima juga nama itu.
        if ($request->has('confirm_password') && ! $request->has('password_confirmation')) {
            $request->merge(['password_confirmation' => $request->input('confirm_password')]);
        }

        $validated = $request->validate([
            'username' => [
                'required',
                'string',
                'min:5',
                'max:12',
                'regex:/^[A-Za-z0-9_]+$/',
                Rule::unique('user', 'username'),
            ],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                new AllowedRegistrationEmailDomain(),
                Rule::unique('user', 'email'),
            ],
            'full_name' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'min:5', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
            'whatsapp_number' => ['nullable', 'string', 'min:10', 'max:17', 'regex:/^\+?[0-9]+$/'],
        ], [
            'username.unique' => 'Username sudah terdaftar !! Harap gunakan username lain.',
            'email.unique' => 'Email sudah terdaftar !! Harap gunakan email lain.',
        ]);

        if (! app(CaptchaVerifier::class)->verify($this->captchaToken($request), $request->ip())) {
            $message = 'Harap mengisi captha dengan benar !!.';

            return back()
                ->withErrors(['captcha_token' => $message])
                ->with('responseError', $message)
                ->withInput($request->except([
                    'password',
                    'password_confirmation',
                    'captcha_token',
                    'g-recaptcha-response',
                    'cf-turnstile-response',
                ]));
        }

        $newUser = User::create([
            'username' => Str::lower(trim($validated['username'])),
            'password' => Hash::make($validated['password']),
            'full_name' => trim($validated['full_name']),
            'email' => Str::lower(trim($validated['email'])),
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(60),
            'whatsapp_number' => ! empty($validated['whatsapp_number'])
                ? trim($validated['whatsapp_number'])
                : null,
            // Kolom NOT NULL tanpa default di tabel lama.
            'whitelist_ip' => '',
            'is_verif' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // CI request/Auth.php: relasi referral dicatat SETELAH user dibuat,
        // user_id = pemilik link, user_refferal_id = user baru. Username yang
        // tidak ditemukan dilewati diam-diam (registrasi tetap berhasil).
        $referralUsername = $this->referralInput($request);

        if ($referralUsername !== null) {
            $referrer = User::query()
                ->where('username', $referralUsername)
                ->where('status', 1)
                ->first();

            if ($referrer) {
                UserRefferal::query()->create([
                    'user_id' => $referrer->id,
                    'user_refferal_id' => $newUser->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        return redirect('/login')->with('responseSuccess', 'Registrasi berhasil! Silahkan login.');
    }

    /**
     * Token captcha dari form Laravel baru, fallback nama field legacy
     * reCAPTCHA / Turnstile.
     */
    private function captchaToken(Request $request): ?string
    {
        foreach (['captcha_token', 'g-recaptcha-response', 'cf-turnstile-response'] as $field) {
            $value = $request->input($field);

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Username referral dari route (/register/{refferal}) atau input form.
     *
     * CI memakai segmen URL apa adanya; tidak ada validasi format referral
     * (hanya field form yang divalidasi).
     */
    private function referralInput(Request $request): ?string
    {
        $value = $request->route('refferal') ?? $request->input('refferal');

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Username referrer untuk prop halaman register, bila valid (aktif).
     * CI hanya get_row(['username' => $refferal]) tanpa cek status; brief
     * mensyaratkan referrer valid = status aktif, jadi pemilik link yang
     * nonaktif diperlakukan sama dengan username tak dikenal (prop null,
     * tanpa baris user_refferal, registrasi tetap berhasil).
     */
    private function referrerUsername(Request $request): ?string
    {
        $username = $this->referralInput($request);

        if ($username === null) {
            return null;
        }

        return User::query()
            ->where('username', $username)
            ->where('status', 1)
            ->value('username');
    }

    /**
     * Login dengan Google hanya ditampilkan bila kredensial OAuth lengkap.
     */
    private function googleAuthEnabled(): bool
    {
        $config = config('services.google');

        if (! is_array($config)) {
            return false;
        }

        return trim((string) ($config['client_id'] ?? '')) !== ''
            && trim((string) ($config['client_secret'] ?? '')) !== ''
            && trim((string) ($config['redirect'] ?? '')) !== '';
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/')->with('responseSuccess', 'Berhasil keluar! Sampai jumpa lagi...');
    }
}
