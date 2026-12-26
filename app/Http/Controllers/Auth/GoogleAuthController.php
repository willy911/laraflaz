<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserRefferal;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

class GoogleAuthController extends Controller
{
    private const PROVIDER = 'google';

    private const ERROR_NOT_CONFIGURED = 'Login dengan Google belum dikonfigurasi.';

    private const ERROR_CANCELLED = 'Login dengan Google dibatalkan.';

    private const ERROR_GENERIC = 'Login dengan Google gagal. Silakan coba lagi.';

    private const ERROR_UNVERIFIED = 'Email akun Google belum terverifikasi.';

    private const ERROR_INVALID = 'Data akun Google tidak valid.';

    private const ERROR_INACTIVE = 'Akun anda telah di nonaktifkan !!.';

    private const SUCCESS = 'Login berhasil !!.';

    public function redirect(Request $request): RedirectResponse
    {
        if (! $this->isConfigured()) {
            return $this->fail(self::ERROR_NOT_CONFIGURED);
        }

        $referral = $request->query('refferal');

        if (is_string($referral)) {
            $referral = trim($referral);
        } else {
            $referral = '';
        }

        if ($referral !== '') {
            $request->session()->put('google_oauth_referral', mb_substr($referral, 0, 100));
        } else {
            $request->session()->forget('google_oauth_referral');
        }

        try {
            return Socialite::driver(self::PROVIDER)
                ->with(['prompt' => 'select_account'])
                ->redirect();
        } catch (Throwable $e) {
            return $this->fail(self::ERROR_GENERIC);
        }
    }

    public function callback(Request $request): RedirectResponse
    {
        if (! $this->isConfigured()) {
            return $this->fail(self::ERROR_NOT_CONFIGURED);
        }

        if ($request->query->has('error')) {
            return $this->fail(self::ERROR_CANCELLED);
        }

        try {
            $googleUser = Socialite::driver(self::PROVIDER)->user();
        } catch (Throwable $e) {
            return $this->fail(self::ERROR_GENERIC);
        }

        if (! $this->emailIsVerified($this->rawGoogleUser($googleUser))) {
            return $this->fail(self::ERROR_UNVERIFIED);
        }

        $googleId = $googleUser->getId();
        $email = $googleUser->getEmail();
        $name = $googleUser->getName();

        $googleId = is_scalar($googleId) ? trim((string) $googleId) : '';
        $email = is_scalar($email) ? Str::lower(trim((string) $email)) : '';
        $name = is_scalar($name) ? trim((string) $name) : '';

        if ($googleId === '' || strlen($googleId) > 255
            || $email === '' || strlen($email) > 255
            || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->fail(self::ERROR_INVALID);
        }

        $user = $this->findUserBySocial($googleId);

        if ($user === null) {
            $user = User::query()->where('email', $email)->first();

            if ($user !== null) {
                if ((int) $user->status !== 1) {
                    return $this->fail(self::ERROR_INACTIVE);
                }

                try {
                    SocialAccount::query()->create([
                        'user_id' => $user->id,
                        'provider' => self::PROVIDER,
                        'provider_user_id' => $googleId,
                        'email' => $email,
                    ]);
                } catch (QueryException $e) {
                    // Balapan dengan request lain: pakai baris yang sudah ada.
                    $user = $this->resolveAfterConflict($googleId, $email);

                    if ($user === null) {
                        return $this->fail(self::ERROR_GENERIC);
                    }
                }
            } else {
                $referral = $request->session()->pull('google_oauth_referral');
                $referralUsername = is_string($referral) ? trim($referral) : '';
                $referralUsername = $referralUsername === ''
                    ? null
                    : mb_substr($referralUsername, 0, 100);

                try {
                    $user = DB::transaction(function () use ($googleId, $email, $name, $referralUsername): User {
                        $newUser = User::query()->create([
                            'username' => $this->generateUniqueUsername($email, $name),
                            'password' => Hash::make(Str::random(48)),
                            'full_name' => $this->fullName($name, $email),
                            'email' => $email,
                            'balance' => 0,
                            'level' => 'Member',
                            'status' => 1,
                            'api_key' => Str::random(60),
                            'whatsapp_number' => null,
                            'whitelist_ip' => '',
                            'is_verif' => 1,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        SocialAccount::query()->create([
                            'user_id' => $newUser->id,
                            'provider' => self::PROVIDER,
                            'provider_user_id' => $googleId,
                            'email' => $email,
                        ]);

                        if ($referralUsername !== null) {
                            $referrer = User::query()
                                ->where('username', $referralUsername)
                                ->where('status', 1)
                                ->first();

                            if ($referrer !== null) {
                                UserRefferal::query()->create([
                                    'user_id' => $referrer->id,
                                    'user_refferal_id' => $newUser->id,
                                    'created_at' => now(),
                                    'updated_at' => now(),
                                ]);
                            }
                        }

                        return $newUser;
                    });
                } catch (QueryException $e) {
                    // Balapan email/social: coba pakai user/social yang sudah tersimpan.
                    $user = $this->resolveAfterConflict($googleId, $email);

                    if ($user === null) {
                        return $this->fail(self::ERROR_GENERIC);
                    }
                }
            }
        }

        if ((int) $user->status !== 1) {
            return $this->fail(self::ERROR_INACTIVE);
        }

        Auth::guard('web')->login($user, true);
        $request->session()->regenerate();

        return redirect('/')->with('responseSuccess', self::SUCCESS);
    }

    private function isConfigured(): bool
    {
        $config = config('services.google');

        if (! is_array($config)) {
            return false;
        }

        return trim((string) ($config['client_id'] ?? '')) !== ''
            && trim((string) ($config['client_secret'] ?? '')) !== ''
            && trim((string) ($config['redirect'] ?? '')) !== '';
    }

    private function fail(string $message): RedirectResponse
    {
        return redirect('/login')->with('responseError', $message);
    }

    /**
     * @return array<string, mixed>
     */
    private function rawGoogleUser(mixed $googleUser): array
    {
        if (is_object($googleUser)) {
            if (isset($googleUser->user) && is_array($googleUser->user)) {
                return $googleUser->user;
            }

            if (method_exists($googleUser, 'getRaw')) {
                $raw = $googleUser->getRaw();

                return is_array($raw) ? $raw : [];
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function emailIsVerified(array $raw): bool
    {
        foreach (['email_verified', 'verified_email'] as $key) {
            if (array_key_exists($key, $raw)) {
                return filter_var($raw[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }

        return false;
    }

    private function findUserBySocial(string $googleId): ?User
    {
        $social = SocialAccount::query()
            ->where('provider', self::PROVIDER)
            ->where('provider_user_id', $googleId)
            ->first();

        if ($social === null) {
            return null;
        }

        $user = User::query()->find($social->user_id);

        if ($user === null) {
            // Baris social orphan (user sudah dihapus) dibersihkan lalu lanjut.
            $social->delete();

            return null;
        }

        return $user;
    }

    private function resolveAfterConflict(string $googleId, string $email): ?User
    {
        $user = $this->findUserBySocial($googleId);

        if ($user !== null) {
            return $user;
        }

        return User::query()->where('email', $email)->first();
    }

    private function generateUniqueUsername(string $email, string $name): string
    {
        $local = Str::lower(Str::before($email, '@'));
        $seed = preg_replace('/[^a-z0-9_]/', '', $local) ?? '';

        if (strlen($seed) < 5) {
            $nameSeed = preg_replace('/[^a-z0-9_]/', '', Str::lower($name)) ?? '';

            if (strlen($nameSeed) > strlen($seed)) {
                $seed = $nameSeed;
            }
        }

        if (strlen($seed) < 5) {
            $seed = 'user';
        }

        $base = substr($seed, 0, 12);

        if (strlen($base) >= 5 && ! $this->usernameExists($base)) {
            return $base;
        }

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $suffix = (string) random_int(1000, 9999);
            $candidate = substr($base, 0, 8).$suffix;

            if (strlen($candidate) < 5) {
                $candidate = 'user'.$candidate;
            }

            $candidate = substr($candidate, 0, 12);

            if (! $this->usernameExists($candidate)) {
                return $candidate;
            }
        }

        for ($attempt = 0; $attempt < 100; $attempt++) {
            $candidate = substr('user'.Str::lower(Str::random(12)), 0, 12);

            if (! $this->usernameExists($candidate)) {
                return $candidate;
            }
        }

        return substr('user'.Str::lower(Str::random(12)), 0, 12);
    }

    private function usernameExists(string $username): bool
    {
        return User::query()->where('username', $username)->exists();
    }

    private function fullName(string $name, string $email): string
    {
        $fullName = trim($name);

        if ($fullName === '') {
            $fullName = Str::before($email, '@');
        }

        $fullName = mb_substr($fullName, 0, 100);

        return $fullName === '' ? 'Google User' : $fullName;
    }
}
