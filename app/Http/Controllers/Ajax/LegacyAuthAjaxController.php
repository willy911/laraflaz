<?php

namespace App\Http\Controllers\Ajax;

use App\Http\Controllers\Controller;
use App\Models\LogLoginUser;
use App\Models\LogRegisterUser;
use App\Models\User;
use App\Models\UserRefferal;
use App\Notifications\ResetPasswordMail;
use App\Rules\AllowedRegistrationEmailDomain;
use App\Services\Captcha\CaptchaVerifier;
use App\Support\UserSessionRevoker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * Porting endpoint AJAX tulis CI application/controllers/request/Auth.php:
 * login, pin, register, forgot_password, reset_password.
 *
 * Bentuk JSON dibekukan persis CI: {result: bool, type: 'alert' |
 * 'form-validation', msg: string | array<field, string>, redirect_url?}.
 * Semua respons HTTP 200; kegagalan divalidasi dibedakan lewat `type`,
 * seperti kebiasaan klien lama.
 *
 * Semantik mengikuti porting Laravel yang sudah ada:
 *  - login: UserAuthController (cek password lalu status aktif, lalu
 *    Auth::guard('web')->login). Gate is_verif khas CI TIDAK diterapkan
 *    agar sama dengan UserAuthController; lihat catatan di laporan unit.
 *  - register: UserAuthController (username/email di-lowercase, referral
 *    hanya bila referrer aktif, is_verif selalu 0).
 *  - forgot/reset: PasswordResetController (broker password_reset_tokens,
 *    anti-enumerasi: email/username tak dikenal dibalas sukses generik
 *    untuk forgot dan pesan generik untuk reset, tanpa membuat token).
 *
 * Adaptasi untuk kontrak legacy:
 *  - forgot menerima `username` (CI) maupun `email` (porting Laravel).
 *    Token reset hanya disimpan sebagai hash di password_reset_tokens
 *    (broker, kedaluwarsa 60 menit); user.token tidak lagi diisi plaintext.
 *  - reset menerima token dari route segment `token` atau input `token`,
 *    baik dengan email maupun token saja (dicocokkan ke hash broker),
 *    dan password minimal 8 mengikuti PasswordResetController.
 *  - Captcha diterapkan pada register, forgot_password, dan reset_password
 *    lewat CaptchaVerifier (ReCaptcha/Turnstile), sama seperti controller
 *    web; token diambil dari captcha_token lalu fallback field legacy
 *    g-recaptcha-response / cf-turnstile-response. Saat captcha nonaktif
 *    verifikasi lolos tanpa HTTP keluar.
 */
class LegacyAuthAjaxController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return $this->formValidation($validator);
        }

        $user = User::query()
            ->where('username', trim((string) $request->input('username')))
            ->first();

        // Anti-enumerasi: username tak dikenal dan password salah dibalas
        // persis sama.
        if (! $user || ! $user->password || ! Hash::check((string) $request->input('password'), (string) $user->password)) {
            return $this->json(false, 'alert', 'Username atau password tidak sesuai !!.');
        }

        if ((int) $user->status !== 1) {
            return $this->json(false, 'alert', 'Akun anda telah di nonaktifkan !!.');
        }

        Auth::guard('web')->login($user, $request->boolean('remember'));

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        // Jejak login ala CI: log_token diperbarui dan login dicatat.
        $user->forceFill(['log_token' => Str::random(60)])->save();

        LogLoginUser::query()->create([
            'user_id' => $user->id,
            'ip_address' => $request->ip(),
            'user_agent' => (string) ($request->userAgent() ?? ''),
            'created_at' => now(),
        ]);

        return $this->json(true, 'alert', 'Login berhasil !!.', url('/auth/index'));
    }

    public function pin(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return $this->json(false, 'alert', 'Silakan login terlebih dahulu.');
        }

        $validator = Validator::make($request->all(), [
            'pin' => ['required', 'numeric'],
        ]);

        if ($validator->fails()) {
            return $this->formValidation($validator);
        }

        // PIN tidak pernah dikembalikan dalam respons; hanya dicocokkan.
        $pinInput = (int) $request->input('pin');

        $matched = User::query()
            ->whereKey($user->id)
            ->where('pin', $pinInput)
            ->exists();

        if (! $matched) {
            return $this->json(false, 'form-validation', [
                'pin' => 'Pin Salah !',
            ]);
        }

        if ($request->hasSession()) {
            $request->session()->put('pin', md5(Str::random(20)));
        }

        return $this->json(true, 'alert', 'Authentikasi PIN Berhasil !!.', url('/auth/index'));
    }

    public function register(Request $request): JsonResponse
    {
        // CI memakai nama field confirm_password; terima juga nama itu.
        if ($request->has('confirm_password') && ! $request->has('password_confirmation')) {
            $request->merge(['password_confirmation' => $request->input('confirm_password')]);
        }

        $validator = Validator::make($request->all(), [
            'email' => ['required', 'string', 'email', 'max:255', new AllowedRegistrationEmailDomain()],
            'full_name' => ['required', 'string', 'max:100'],
            'username' => ['required', 'string', 'min:5', 'max:12', 'regex:/^[A-Za-z0-9_]+$/'],
            'password' => ['required', 'string', 'min:5'],
            'password_confirmation' => ['required', 'string', 'same:password'],
            'whatsapp_number' => ['required', 'string', 'min:10', 'max:17', 'regex:/^\+?[0-9]+$/'],
            'terms' => ['required'],
        ]);

        if ($validator->fails()) {
            return $this->formValidation($validator);
        }

        if (! $this->captchaPassed($request)) {
            return $this->captchaFailed();
        }

        $username = Str::lower(trim((string) $request->input('username')));
        $email = Str::lower(trim((string) $request->input('email')));
        $whatsapp = trim((string) $request->input('whatsapp_number'));

        // Urutan cek duplikat persis CI: username, email, whatsapp, prefix.
        if (User::query()->where('username', $username)->exists()) {
            return $this->json(false, 'form-validation', [
                'username' => 'Username sudah terdaftar !! Harap gunakan username lain.',
            ]);
        }

        if (User::query()->where('email', $email)->exists()) {
            return $this->json(false, 'form-validation', [
                'email' => 'Email sudah terdaftar !! Harap gunakan email lain.',
            ]);
        }

        if (User::query()->where('whatsapp_number', $whatsapp)->exists()) {
            return $this->json(false, 'form-validation', [
                'whatsapp_number' => 'Nomor whatsapp sudah terdaftar !!.',
            ]);
        }

        if (substr($whatsapp, 0, 2) !== '62') {
            return $this->json(false, 'form-validation', [
                'whatsapp_number' => 'Harap di awali dengan 62',
            ]);
        }

        $newUser = User::create([
            'username' => $username,
            'password' => Hash::make((string) $request->input('password')),
            'full_name' => trim((string) $request->input('full_name')),
            'email' => $email,
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(60),
            'whatsapp_number' => $whatsapp,
            'verification_key' => Str::random(200),
            // Kolom NOT NULL tanpa default di tabel lama; sama seperti
            // UserAuthController, verifikasi email tidak dilakukan di sini.
            'whitelist_ip' => '',
            'pin' => 0,
            'is_verif' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Referral dicatat setelah user dibuat (CI + UserAuthController):
        // username referrer tak dikenal/nonaktif dilewati diam-diam.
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

        LogRegisterUser::query()->create([
            'user_id' => $newUser->id,
            'ip_address' => $request->ip(),
            'user_agent' => (string) ($request->userAgent() ?? ''),
            'created_at' => now(),
        ]);

        if ($this->websiteConfigValue('register_verif') === 'on') {
            return $this->json(
                true,
                'alert',
                'Silakan cek email anda untuk melakukan verifikasi akun.',
                url('/auth/register')
            );
        }

        return $this->json(true, 'alert', 'Register berhasil !! Silahkan login.', url('/auth/login'));
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'username' => ['nullable', 'required_without:email', 'string', 'min:5', 'max:12', 'regex:/^[A-Za-z0-9_]+$/'],
            'email' => ['nullable', 'required_without:username', 'string', 'email', 'max:255'],
        ]);

        if ($validator->fails()) {
            return $this->formValidation($validator);
        }

        if (! $this->captchaPassed($request)) {
            return $this->captchaFailed();
        }

        if ($request->filled('email')) {
            $email = Str::lower(trim((string) $request->input('email')));
            $user = User::query()->where('email', $email)->first();
        } else {
            $username = trim((string) $request->input('username'));
            $user = User::query()->where('username', $username)->first();
        }

        // Anti-enumerasi: identitas tak dikenal dibalas sukses generik yang
        // sama, tanpa membuat token maupun mengirim notifikasi.
        if (! $user) {
            return $this->forgotPasswordSuccess();
        }

        // Broker menangani throttle 60 detik; status throttled tetap dibalas
        // sukses generik yang sama.
        Password::broker('users')->sendResetLink(
            ['email' => $user->email],
            function (User $user, string $token): void {
                $resetUrl = route('password.reset', [
                    'token' => $token,
                    'email' => (string) $user->getEmailForPasswordReset(),
                ], true);

                $notification = new ResetPasswordMail($token, $resetUrl);

                try {
                    Notification::send($user, $notification);
                } catch (Throwable) {
                    // Kegagalan transport email tidak mengubah kontrak JSON;
                    // token tetap bisa dipakai lewat form reset.
                    try {
                        Notification::route('mail', $user->email)->notify($notification);
                    } catch (Throwable) {
                        // Sengaja diabaikan: respons sukses tetap dikembalikan.
                    }
                }
            },
        );

        return $this->forgotPasswordSuccess();
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $token = $request->route('token') ?? $request->input('token');

        if (! is_string($token) || trim($token) === '') {
            return $this->json(false, 'alert', 'Request permintaan reset password tidak ditemukan.');
        }

        $token = trim($token);

        if ($request->has('confirm_password') && ! $request->has('password_confirmation')) {
            $request->merge(['password_confirmation' => $request->input('confirm_password')]);
        }

        $validator = Validator::make($request->all(), [
            'password' => ['required', 'string', 'min:8'],
            'password_confirmation' => ['required', 'string', 'same:password'],
        ]);

        if ($validator->fails()) {
            return $this->formValidation($validator);
        }

        if (! $this->captchaPassed($request)) {
            return $this->captchaFailed();
        }

        $password = (string) $request->input('password');

        // Jalur modern (email + token): persis PasswordResetController.
        if ($request->filled('email')) {
            $email = Str::lower(trim((string) $request->input('email')));

            $status = Password::broker('users')->reset([
                'email' => $email,
                'password' => $password,
                'token' => $token,
            ], function (User $user, string $password): void {
                $this->applyBrokerReset($user, $password);
            });

            if ($status === Password::PASSWORD_RESET) {
                return $this->json(true, 'alert', 'Reset password berhasil silahkan login.', url('/auth/login'));
            }

            // Anti-enumerasi: email tak dikenal dan token invalid memakai
            // pesan generik yang sama.
            return $this->json(false, 'alert', 'Request permintaan reset password tidak ditemukan.');
        }

        // Jalur legacy (token saja): hanya cocokkan hash token broker di
        // password_reset_tokens. Plaintext user.token tidak lagi diterima.
        if (DB::getSchemaBuilder()->hasTable('password_reset_tokens')) {
            foreach (DB::table('password_reset_tokens')->get(['email', 'token', 'created_at']) as $row) {
                if (! Hash::check($token, (string) $row->token)) {
                    continue;
                }

                $email = (string) $row->email;
                $status = Password::broker('users')->reset([
                    'email' => $email,
                    'password' => $password,
                    'token' => $token,
                ], function (User $user, string $password): void {
                    $this->applyBrokerReset($user, $password);
                });

                if ($status === Password::PASSWORD_RESET) {
                    return $this->json(true, 'alert', 'Reset password berhasil silahkan login.', url('/auth/login'));
                }

                break;
            }
        }

        return $this->json(false, 'alert', 'Request permintaan reset password tidak ditemukan.');
    }

    /**
     * Callback broker reset legacy: simpan password baru, kosongkan token
     * legacy, rotasi remember_token, dan cabut semua sesi user.
     */
    private function applyBrokerReset(User $user, string $password): void
    {
        $user->forceFill([
            'password' => Hash::make($password),
            'token' => '',
            'log_token' => '',
        ]);

        app(UserSessionRevoker::class)->revoke($user);
    }

    private function forgotPasswordSuccess(): JsonResponse
    {
        return $this->json(true, 'alert', 'Lupa password berhasil! Silakan cek email anda.', url('/auth/forgot-password'));
    }

    private function captchaPassed(Request $request): bool
    {
        return app(CaptchaVerifier::class)->verify($this->captchaToken($request), $request->ip());
    }

    private function captchaFailed(): JsonResponse
    {
        return $this->json(false, 'form-validation', [
            'captcha_token' => 'Harap mengisi captha dengan benar !!.',
        ]);
    }

    /**
     * Token captcha dari form Laravel baru, fallback nama field legacy
     * reCAPTCHA / Turnstile (sama seperti controller web).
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

    private function referralInput(Request $request): ?string
    {
        $value = $request->route('refferal') ?? $request->input('refferal') ?? $request->input('referral');

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function websiteConfigValue(string $key): ?string
    {
        try {
            $value = DB::table('website_config')->where('name', $key)->value('value');
        } catch (Throwable) {
            return null;
        }

        return $value === null ? null : trim((string) $value);
    }

    /**
     * @param  string|array<string, string>  $msg
     */
    private function json(bool $result, string $type, $msg, ?string $redirectUrl = null): JsonResponse
    {
        $payload = [
            'result' => $result,
            'type' => $type,
            'msg' => $msg,
        ];

        if ($redirectUrl !== null) {
            $payload['redirect_url'] = $redirectUrl;
        }

        return response()->json($payload);
    }

    private function formValidation(\Illuminate\Validation\Validator $validator): JsonResponse
    {
        $messages = [];

        foreach ($validator->errors()->toArray() as $field => $fieldMessages) {
            $messages[$field] = (string) ($fieldMessages[0] ?? '');
        }

        return $this->json(false, 'form-validation', $messages);
    }
}
