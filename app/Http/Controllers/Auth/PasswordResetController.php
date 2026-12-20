<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\ResetPasswordMail;
use App\Services\Captcha\CaptchaVerifier;
use App\Services\Mail\WebsiteConfigSmtp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class PasswordResetController extends Controller
{
    public function showForgot(): RedirectResponse|InertiaResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect('/');
        }

        return Inertia::render('auth/forgot');
    }

    public function sendResetLink(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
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

        $email = Str::lower(trim($validated['email']));

        $user = User::where('email', $email)->first();

        // CI (request/Auth::forgot_password) TIDAK anti-enumerasi: username
        // tak dikenal dibalas error form-validation 'Username tidak ditemukan
        // !!.'. Mirror CI untuk email: error yang sama, tanpa mengirim email.
        if (! $user) {
            return back()
                ->withErrors(['email' => 'Email tidak ditemukan !!.'])
                ->with('responseError', 'Email tidak ditemukan !!.')
                ->withInput($request->only('email'));
        }

        // Kirim lewat SMTP yang dikonfigurasi admin di website_config,
        // seperti CI MY_Controller::send_mail(). Bila smtp_host kosong,
        // konfigurasi mail default (mis. MAIL_MAILER log/array saat dev)
        // dibiarkan apa adanya.
        app(WebsiteConfigSmtp::class)->apply();

        $broker = Password::broker('users');
        $token = $broker->createToken($user);

        $resetUrl = route('password.reset', [
            'token' => $token,
            'email' => (string) $user->getEmailForPasswordReset(),
        ], true);

        $notification = new ResetPasswordMail($token, $resetUrl);

        // App\Models\User belum memakai trait Notifiable (model di luar scope
        // tugas ini), sehingga pada pengiriman nyata MailChannel melempar
        // BadMethodCallException dari routeNotificationFor(). Jalur utama
        // Notification::send tetap dipakai (tercatat sentTo user di bawah
        // Notification::fake); bila gagal karena trait itu, kirim on-demand
        // ke alamat email user agar email sungguhan tetap terkirim.
        try {
            Notification::send($user, $notification);
        } catch (\BadMethodCallException) {
            Notification::route('mail', $user->email)->notify($notification);
        }

        return back()
            ->with('responseSuccess', 'Lupa password berhasil! Silakan cek email anda.')
            ->withInput($request->only('email'));
    }

    public function showReset(Request $request): RedirectResponse|InertiaResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect('/');
        }

        return Inertia::render('auth/reset', [
            'token' => (string) $request->query('token', ''),
            'email' => (string) $request->query('email', ''),
        ]);
    }

    public function reset(Request $request): RedirectResponse
    {
        // CI memakai nama field confirm_password; terima juga nama itu.
        if ($request->has('confirm_password') && ! $request->has('password_confirmation')) {
            $request->merge(['password_confirmation' => $request->input('confirm_password')]);
        }

        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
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

        $email = Str::lower(trim($validated['email']));

        $user = User::where('email', $email)->first();

        if (! $user) {
            return back()
                ->withErrors(['email' => 'Email tidak ditemukan !!.'])
                ->with('responseError', 'Email tidak ditemukan !!.')
                ->withInput($request->except('password', 'password_confirmation'));
        }

        $broker = Password::broker('users');

        $status = $broker->reset([
            'email' => $email,
            'password' => $validated['password'],
            'token' => $validated['token'],
        ], function (User $user, string $password): void {
            $user->forceFill([
                'password' => Hash::make($password),
                'remember_token' => Str::random(60),
                'token' => '',
                'log_token' => '',
            ])->save();
        });

        if ($status === Password::PASSWORD_RESET) {
            return redirect('/login')
                ->with('responseSuccess', 'Reset password berhasil silahkan login.');
        }

        $message = match ($status) {
            Password::INVALID_USER => 'Email tidak ditemukan !!.',
            Password::INVALID_TOKEN => 'Token Reset Password tidak ditemukan atau sudah kedaluwarsa. Silakan meminta request baru.',
            default => 'Kesalahan tidak terduga.',
        };

        return back()
            ->withErrors(['email' => $message])
            ->with('responseError', $message)
            ->withInput($request->except('password', 'password_confirmation'));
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
}
