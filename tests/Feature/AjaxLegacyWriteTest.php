<?php

namespace Tests\Feature;

use App\Http\Controllers\Ajax\LegacyAuthAjaxController;
use App\Http\Controllers\Ajax\LegacyWriteAjaxController;
use App\Models\User;
use App\Notifications\ResetPasswordMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji endpoint AJAX tulis legacy CI (request/Auth, request/Deposit,
 * request/Order, request/Staff, request/Ticket) dengan memanggil
 * controller langsung — route /request/* diwiring mandor.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Semua user disposable berawalan
 * "zzajw" dan seluruh jejak tulisnya (order_list, deposit, ticket,
 * ticket_reply, log_balance_usage, user_refferal, log_login_user,
 * log_register_user, password_reset_tokens, cookie) dibersihkan di
 * setUp + tearDown.
 *
 * Provider/gateway dipanggil aktif; seluruh respons HTTP di-fake
 * deterministik lewat Http::fake() sehingga tidak ada jaringan nyata.
 */
class AjaxLegacyWriteTest extends TestCase
{
    private const USERNAME_PREFIX = 'zzajw';

    /** @var array<int, int> */
    private array $createdUserIds = [];

    private int $fakeSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Ajax legacy write tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach ([
            'user', 'order_list', 'deposit', 'deposit_method', 'ticket', 'ticket_reply',
            'log_balance_usage', 'user_refferal', 'log_login_user', 'log_register_user',
            'password_reset_tokens', 'service', 'website_config',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Ajax legacy write tests require the fp_test_dev '.$table.' table.');
            }
        }

        $this->fakeSequence = 0;

        // Provider/gateway dipanggil aktif: semua respons di-fake deterministik.
        Http::fake(function ($request) {
            $url = (string) $request->url();

            if (str_contains($url, 'flazpay.id')) {
                return Http::response([
                    'status' => true,
                    'data' => ['unique_code' => 'zz-dep-'.Str::lower(Str::random(8))],
                ], 200);
            }

            $this->fakeSequence++;

            return Http::response([
                'order' => 'zz-ord-'.$this->fakeSequence,
                'refill' => 'zz-ref-'.$this->fakeSequence,
                'cancel' => 'zz-can-'.$this->fakeSequence,
                'status' => 'Completed',
                'start_count' => 10,
                'remains' => 0,
            ], 200);
        });

        Notification::fake();

        $this->cleanupDisposableData();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test.
        } finally {
            $this->createdUserIds = [];
            parent::tearDown();
        }
    }

    public function test_login_success_and_failures_follow_ci_json(): void
    {
        $user = $this->makeUser('login', 'Member', 1000, [
            'password' => Hash::make('rahasia123'),
        ]);

        $controller = app(LegacyAuthAjaxController::class);

        $ok = $controller->login($this->makeRequest('POST', '/request/Auth/login', [
            'username' => $user->username,
            'password' => 'rahasia123',
        ]));

        $this->assertInstanceOf(JsonResponse::class, $ok);
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertTrue($ok->getData(true)['result']);
        $this->assertSame('alert', $ok->getData(true)['type']);
        $this->assertSame('Login berhasil !!.', $ok->getData(true)['msg']);
        $this->assertStringContainsString('/auth/index', (string) $ok->getData(true)['redirect_url']);

        // Password salah: pesan alert gabungan, bukan membocorkan username.
        $wrongPassword = $controller->login($this->makeRequest('POST', '/request/Auth/login', [
            'username' => $user->username,
            'password' => 'salah-total',
        ]));
        $this->assertFalse($wrongPassword->getData(true)['result']);
        $this->assertSame('alert', $wrongPassword->getData(true)['type']);
        $this->assertSame('Username atau password tidak sesuai !!.', $wrongPassword->getData(true)['msg']);

        // Username tak dikenal: respons generik identik dengan password salah.
        $unknown = $controller->login($this->makeRequest('POST', '/request/Auth/login', [
            'username' => 'zzajwtidakada',
            'password' => 'apa-saja',
        ]));
        $this->assertFalse($unknown->getData(true)['result']);
        $this->assertSame('alert', $unknown->getData(true)['type']);
        $this->assertSame('Username atau password tidak sesuai !!.', $unknown->getData(true)['msg']);
        $this->assertSame($wrongPassword->getData(true), $unknown->getData(true));

        // Akun nonaktif ditolak.
        DB::table('user')->where('id', $user->id)->update(['status' => 0]);
        $inactive = $controller->login($this->makeRequest('POST', '/request/Auth/login', [
            'username' => $user->username,
            'password' => 'rahasia123',
        ]));
        $this->assertFalse($inactive->getData(true)['result']);
        $this->assertSame('Akun anda telah di nonaktifkan !!.', $inactive->getData(true)['msg']);
    }

    public function test_pin_verification_never_leaks_pin(): void
    {
        $user = $this->makeUser('pin', 'Member', 0, ['pin' => 4321]);

        $controller = app(LegacyAuthAjaxController::class);

        $falsePin = $controller->pin($this->makeRequest('POST', '/request/Auth/pin', [
            'pin' => '9999',
        ], $user));

        $this->assertFalse($falsePin->getData(true)['result']);
        $this->assertSame('form-validation', $falsePin->getData(true)['type']);
        $this->assertSame('Pin Salah !', $falsePin->getData(true)['msg']['pin']);

        $ok = $controller->pin($this->makeRequest('POST', '/request/Auth/pin', [
            'pin' => '4321',
        ], $user));

        $this->assertTrue($ok->getData(true)['result']);
        $this->assertSame('alert', $ok->getData(true)['type']);
        $this->assertSame('Authentikasi PIN Berhasil !!.', $ok->getData(true)['msg']);
        $this->assertStringNotContainsString('4321', (string) $ok->getContent(), 'PIN must never be returned.');
        $this->assertArrayNotHasKey('pin', $ok->getData(true));
    }

    public function test_register_succeeds_and_duplicate_username_is_rejected(): void
    {
        $controller = app(LegacyAuthAjaxController::class);
        $username = 'zzajwreg'.Str::lower(Str::random(3));
        $whatsapp = '62'.random_int(1000000000, 9999999999);

        $payload = [
            'email' => $username.'@example.test',
            'full_name' => 'ZZ Ajax Register',
            'username' => $username,
            'password' => 'rahasia123',
            'confirm_password' => 'rahasia123',
            'whatsapp_number' => $whatsapp,
            'terms' => '1',
        ];

        $ok = $controller->register($this->makeRequest('POST', '/request/Auth/register', $payload));

        $this->assertTrue($ok->getData(true)['result'], (string) $ok->getContent());
        $this->assertSame('alert', $ok->getData(true)['type']);

        $created = User::query()->where('username', $username)->first();
        $this->assertNotNull($created);
        $this->createdUserIds[] = $created->id;
        $this->assertTrue(Hash::check('rahasia123', (string) $created->password));
        $this->assertSame('Member', $created->level);
        $this->assertSame(0, (int) $created->is_verif, 'CI register leaves is_verif = 0.');

        $duplicate = $controller->register($this->makeRequest('POST', '/request/Auth/register', $payload));
        $this->assertFalse($duplicate->getData(true)['result']);
        $this->assertSame('form-validation', $duplicate->getData(true)['type']);
        $this->assertSame(
            'Username sudah terdaftar !! Harap gunakan username lain.',
            $duplicate->getData(true)['msg']['username']
        );
    }

    public function test_register_route_is_post_only_and_post_still_works(): void
    {
        // GET ke endpoint register legacy tidak lagi diizinkan (route hanya POST).
        $this->get('/request/auth/register')->assertStatus(405);
        $this->get('/request/auth/register/zzajwref')->assertStatus(405);

        $register = function (string $suffix, ?string $referral = null): void {
            // Maks 12 karakter sesuai validasi username register legacy.
            $username = 'zzajw'.$suffix.Str::lower(Str::random(3));
            $payload = [
                'email' => $username.'@example.test',
                'full_name' => 'ZZ Route Register',
                'username' => $username,
                'password' => 'rahasia123',
                'confirm_password' => 'rahasia123',
                'whatsapp_number' => '62'.random_int(1000000000, 9999999999),
                'terms' => '1',
            ];

            $url = $referral === null
                ? '/request/auth/register'
                : '/request/auth/register/'.$referral;

            $response = $this->postJson($url, $payload);

            $response->assertOk()->assertJsonPath('result', true);
            $this->assertSame('alert', $response->json('type'));

            $created = User::query()->where('username', $username)->first();
            $this->assertNotNull($created, 'POST register harus tetap membuat user.');
            $this->createdUserIds[] = $created->id;
        };

        $register('rp');
        $register('rr', 'zzajwref');
    }

    public function test_forgot_password_unknown_email_returns_generic_success_without_token(): void
    {
        $controller = app(LegacyAuthAjaxController::class);
        $email = 'zzajwunknown'.Str::lower(Str::random(6)).'@example.test';

        $response = $controller->forgotPassword($this->makeRequest('POST', '/request/Auth/forgot_password', [
            'email' => $email,
        ]));

        $this->assertTrue($response->getData(true)['result']);
        $this->assertSame('alert', $response->getData(true)['type']);
        $this->assertSame('Lupa password berhasil! Silakan cek email anda.', $response->getData(true)['msg']);
        $this->assertSame(url('/auth/forgot-password'), $response->getData(true)['redirect_url']);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $email)->count(), 'No token for unknown email.');
        Notification::assertNothingSent();

        // Username tak dikenal juga dibalas generik yang sama.
        $unknownUsername = $controller->forgotPassword($this->makeRequest('POST', '/request/Auth/forgot_password', [
            'username' => 'zzajwnone',
        ]));

        $this->assertTrue($unknownUsername->getData(true)['result']);
        $this->assertSame('alert', $unknownUsername->getData(true)['type']);
        $this->assertSame('Lupa password berhasil! Silakan cek email anda.', $unknownUsername->getData(true)['msg']);
        $this->assertSame(url('/auth/forgot-password'), $unknownUsername->getData(true)['redirect_url']);
        Notification::assertNothingSent();
    }

    public function test_forgot_password_known_email_allows_reset_once(): void
    {
        $user = $this->makeUser('forgotok', 'Member', 0, [
            'password' => Hash::make('lama12345'),
            'token' => 'legacy-plain-before-zz',
            'log_token' => 'legacy-log-before-zz',
        ]);
        $controller = app(LegacyAuthAjaxController::class);

        $forgot = $controller->forgotPassword($this->makeRequest('POST', '/request/Auth/forgot_password', [
            'email' => $user->email,
        ]));

        $this->assertTrue($forgot->getData(true)['result'], (string) $forgot->getContent());
        $this->assertSame('Lupa password berhasil! Silakan cek email anda.', $forgot->getData(true)['msg']);

        $token = $this->captureResetToken($user);

        // Token broker TIDAK lagi ditulis plaintext ke user.token/updated_at.
        $this->assertSame(
            'legacy-plain-before-zz',
            (string) DB::table('user')->where('id', $user->id)->value('token')
        );
        $this->assertSame(
            'legacy-log-before-zz',
            (string) DB::table('user')->where('id', $user->id)->value('log_token')
        );

        $row = DB::table('password_reset_tokens')->where('email', $user->email)->first();
        $this->assertNotNull($row, 'Broker token row must exist after forgot.');
        $this->assertNotSame($token, (string) $row->token);
        $this->assertTrue(Hash::check($token, (string) $row->token));

        // Reset via broker (email + token): persis PasswordResetController.
        $reset = $controller->resetPassword($this->makeRequest('POST', '/request/Auth/reset_password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'BaruKuat123',
            'confirm_password' => 'BaruKuat123',
        ]));

        $this->assertTrue($reset->getData(true)['result'], (string) $reset->getContent());
        $this->assertSame('Reset password berhasil silahkan login.', $reset->getData(true)['msg']);

        $afterReset = DB::table('user')->where('id', $user->id)->first();
        $this->assertTrue(Hash::check('BaruKuat123', (string) $afterReset->password));
        $this->assertSame('', (string) $afterReset->token);
        $this->assertSame('', (string) $afterReset->log_token);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $user->email)->count());

        // Token yang sama tidak bisa dipakai kedua kali.
        $again = $controller->resetPassword($this->makeRequest('POST', '/request/Auth/reset_password', [
            'token' => $token,
            'password' => 'KeduaKali123',
            'confirm_password' => 'KeduaKali123',
        ]));

        $this->assertFalse($again->getData(true)['result']);
        $this->assertSame('Request permintaan reset password tidak ditemukan.', $again->getData(true)['msg']);
        $this->assertTrue(Hash::check('BaruKuat123', (string) DB::table('user')->where('id', $user->id)->value('password')));

        // Token-only valid: forgot kedua, lalu reset tanpa email.
        $forgotSecond = $controller->forgotPassword($this->makeRequest('POST', '/request/Auth/forgot_password', [
            'email' => $user->email,
        ]));

        $this->assertTrue($forgotSecond->getData(true)['result'], (string) $forgotSecond->getContent());

        $token2 = $this->captureResetToken($user);

        $this->assertNotSame($token, $token2);
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', $user->email)->count());

        DB::table('user')->where('id', $user->id)->update([
            'token' => 'sentinel-token-only-zz',
            'log_token' => 'sentinel-log-token-only-zz',
        ]);

        $tokenOnly = $controller->resetPassword($this->makeRequest('POST', '/request/Auth/reset_password', [
            'token' => $token2,
            'password' => 'TokenOnly123',
            'confirm_password' => 'TokenOnly123',
        ]));

        $this->assertTrue($tokenOnly->getData(true)['result'], (string) $tokenOnly->getContent());
        $this->assertSame('Reset password berhasil silahkan login.', $tokenOnly->getData(true)['msg']);

        $afterTokenOnly = DB::table('user')->where('id', $user->id)->first();
        $this->assertTrue(Hash::check('TokenOnly123', (string) $afterTokenOnly->password));
        $this->assertSame('', (string) $afterTokenOnly->token);
        $this->assertSame('', (string) $afterTokenOnly->log_token);
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $user->email)->count());
    }

    public function test_reset_password_unknown_email_returns_generic_error(): void
    {
        $response = app(LegacyAuthAjaxController::class)->resetPassword(
            $this->makeRequest('POST', '/request/Auth/reset_password', [
                'email' => 'zzajwnone'.Str::lower(Str::random(4)).'@example.test',
                'token' => 'zz-invalid-reset-token',
                'password' => 'BaruKuat123',
                'confirm_password' => 'BaruKuat123',
            ])
        );

        $this->assertFalse($response->getData(true)['result']);
        $this->assertSame('alert', $response->getData(true)['type']);
        $this->assertSame('Request permintaan reset password tidak ditemukan.', $response->getData(true)['msg']);
    }

    public function test_plaintext_user_token_is_not_accepted_for_reset(): void
    {
        $user = $this->makeUser('plainreset', 'Member', 0, [
            'password' => Hash::make('lama12345'),
            'token' => 'legacy-plain-token-zz',
        ]);

        DB::table('password_reset_tokens')->where('email', $user->email)->delete();

        $response = app(LegacyAuthAjaxController::class)->resetPassword(
            $this->makeRequest('POST', '/request/Auth/reset_password', [
                'token' => 'legacy-plain-token-zz',
                'password' => 'PlainBaru123',
                'confirm_password' => 'PlainBaru123',
            ])
        );

        $this->assertFalse($response->getData(true)['result']);
        $this->assertSame('alert', $response->getData(true)['type']);
        $this->assertSame('Request permintaan reset password tidak ditemukan.', $response->getData(true)['msg']);
        $this->assertTrue(Hash::check('lama12345', (string) DB::table('user')->where('id', $user->id)->value('password')));
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $user->email)->count());
    }

    public function test_expired_broker_reset_token_is_rejected_with_generic_message(): void
    {
        $user = $this->makeUser('expired', 'Member', 0, [
            'password' => Hash::make('lama12345'),
            'token' => 'legacy-plain-before-zz',
        ]);
        $controller = app(LegacyAuthAjaxController::class);

        $forgot = $controller->forgotPassword($this->makeRequest('POST', '/request/Auth/forgot_password', [
            'email' => $user->email,
        ]));
        $this->assertTrue($forgot->getData(true)['result'], (string) $forgot->getContent());

        $token = $this->captureResetToken($user);

        // Backdate token broker 2 jam: melewati expiry broker 60 menit.
        DB::table('password_reset_tokens')
            ->where('email', $user->email)
            ->update(['created_at' => now()->subHours(2)->toDateTimeString()]);

        $withoutEmail = $controller->resetPassword($this->makeRequest('POST', '/request/Auth/reset_password', [
            'token' => $token,
            'password' => 'ExpiredBaru123',
            'confirm_password' => 'ExpiredBaru123',
        ]));

        $this->assertFalse($withoutEmail->getData(true)['result']);
        $this->assertSame('alert', $withoutEmail->getData(true)['type']);
        $this->assertSame('Request permintaan reset password tidak ditemukan.', $withoutEmail->getData(true)['msg']);
        $this->assertStringNotContainsString('24 jam', (string) $withoutEmail->getData(true)['msg']);

        $withEmail = $controller->resetPassword($this->makeRequest('POST', '/request/Auth/reset_password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'ExpiredBaru123',
            'confirm_password' => 'ExpiredBaru123',
        ]));

        $this->assertFalse($withEmail->getData(true)['result']);
        $this->assertSame('Request permintaan reset password tidak ditemukan.', $withEmail->getData(true)['msg']);
        $this->assertStringNotContainsString('24 jam', (string) $withEmail->getData(true)['msg']);
        $this->assertTrue(Hash::check('lama12345', (string) DB::table('user')->where('id', $user->id)->value('password')));
    }

    public function test_order_single_calls_provider_and_debits_balance(): void
    {
        $service = $this->placeableService();

        if (! $service) {
            $this->markTestSkipped('fp_test_dev has no active Default service with positive price.');
        }

        $user = $this->makeUser('order', 'Member', 1000000);
        $controller = app(LegacyWriteAjaxController::class);
        $quantity = max(1, (int) $service->min);
        $balanceBefore = (float) $user->balance;

        $response = $controller->orderSingle($this->makeRequest('POST', '/request/Order/single', [
            'service' => $service->id,
            'target' => 'https://example.test/zzajw-order',
            'quantity' => $quantity,
            'custom_comments' => '',
            'custom_link' => '',
        ], $user));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['result'], (string) $response->getContent());
        $this->assertSame('Pesanan berhasil dibuat!', $response->getData(true)['msg']);
        $this->assertStringContainsString('/order/single', (string) $response->getData(true)['redirect_url']);

        $order = DB::table('order_list')
            ->where('user_id', $user->id)
            ->where('service_id', $service->id)
            ->first();

        $this->assertNotNull($order, 'Order must be stored locally.');
        $this->assertSame('Pending', $order->status);
        $this->assertStringStartsWith('zz-ord-', (string) $order->api_order_id);
        $this->assertSame((int) $service->api_id, (int) $order->api_id);

        $balanceAfter = (float) DB::table('user')->where('id', $user->id)->value('balance');
        $this->assertLessThan($balanceBefore, $balanceAfter);
        $this->assertEqualsWithDelta((float) $order->price, $balanceBefore - $balanceAfter, 0.01);

        // Saldo kurang ditolak JSON alert tanpa membuat order kedua.
        DB::table('user')->where('id', $user->id)->update(['balance' => 0]);
        $user->refresh();

        $insufficient = $controller->orderSingle($this->makeRequest('POST', '/request/Order/single', [
            'service' => $service->id,
            'target' => 'https://example.test/zzajw-order-2',
            'quantity' => $quantity,
        ], $user));

        $this->assertFalse($insufficient->getData(true)['result']);
        $this->assertSame('alert', $insufficient->getData(true)['type']);
        $this->assertSame('Saldo anda tidak mencukupi untuk melakukan pesanan ini', $insufficient->getData(true)['msg']);
        $this->assertSame(1, DB::table('order_list')->where('user_id', $user->id)->count());

        $endPoint = DB::table('api_order')->where('api_id', (int) $service->api_id)->value('end_point');
        $this->assertNotEmpty($endPoint);
        Http::assertSent(fn ($request) => $request->url() === $endPoint);
        Http::assertSentCount(1);
    }

    public function test_order_massal_calls_provider_for_each_valid_line(): void
    {
        $service = $this->placeableService();

        if (! $service) {
            $this->markTestSkipped('fp_test_dev has no active Default service with positive price.');
        }

        $user = $this->makeUser('massal', 'Member', 1000000);
        $quantity = max(1, (int) $service->min);

        $response = app(LegacyWriteAjaxController::class)->orderMassal(
            $this->makeRequest('POST', '/request/Order/massal', [
                'service' => $service->id,
                'data_order' => "https://example.test/zzajw-massal-1|{$quantity}\r\n"
                    ."https://example.test/zzajw-massal-2|{$quantity}\r\n"
                    .'baris-tanpa-pipa',
            ], $user)
        );

        $this->assertTrue($response->getData(true)['result'], (string) $response->getContent());
        $this->assertSame('Pesanan berhasil dibuat!', $response->getData(true)['msg']);
        $this->assertSame(2, DB::table('order_list')->where('user_id', $user->id)->count());

        $orders = DB::table('order_list')->where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(2, $orders);

        foreach ($orders as $order) {
            $this->assertStringStartsWith('zz-ord-', (string) $order->api_order_id);
            $this->assertSame((int) $service->api_id, (int) $order->api_id);
        }

        $endPoint = DB::table('api_order')->where('api_id', (int) $service->api_id)->value('end_point');
        $this->assertNotEmpty($endPoint);
        Http::assertSent(fn ($request) => $request->url() === $endPoint);
        Http::assertSentCount(2);
    }

    public function test_deposit_new_calls_gateway_and_creates_pending_deposit(): void
    {
        $method = $this->activeNonDirectMethod();

        if (! $method) {
            $this->markTestSkipped('fp_test_dev has no active non-direct deposit method.');
        }

        $user = $this->makeUser('deposit', 'Member', 0);
        $amount = max((float) $method->min_deposit, 10000.0);

        $response = app(LegacyWriteAjaxController::class)->depositNew(
            $this->makeRequest('POST', '/request/Deposit/new', [
                'method' => $method->id,
                'amount' => $amount,
                'phone_number' => '081200000000',
            ], $user)
        );

        $this->assertTrue($response->getData(true)['result'], (string) $response->getContent());
        $this->assertSame('Deposit berhasil dibuat!', $response->getData(true)['msg']);

        $deposit = DB::table('deposit')->where('user_id', $user->id)->first();
        $this->assertNotNull($deposit, 'Deposit must be stored locally.');
        $this->assertSame('Pending', $deposit->status);
        $this->assertSame((int) $method->id, (int) $deposit->deposit_method_id);
        $this->assertStringStartsWith('zz-dep-', (string) $deposit->reference);
        $this->assertStringContainsString('/deposit/invoice/'.$deposit->id, (string) $response->getData(true)['redirect_url']);

        $decoded = json_decode((string) $deposit->payment_gateway_response, true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['status'] ?? false);

        Http::assertSent(fn ($request) => $request->url() === 'https://flazpay.id/snap/v1/request/create');
        Http::assertSentCount(1);
    }

    public function test_staff_add_user_creates_user_with_referral_and_log(): void
    {
        $sender = $this->makeUser('staffadd', 'Reseller', 50000);
        $newUsername = 'zzajwnewusr';

        $response = app(LegacyWriteAjaxController::class)->staffAddUser(
            $this->makeRequest('POST', '/request/Staff/add_user', [
                'email' => $newUsername.'@example.test',
                'full_name' => 'ZZ Ajax New User',
                'username' => $newUsername,
                'password' => 'rahasia123',
                'level' => 'Member',
            ], $sender)
        );

        $this->assertTrue($response->getData(true)['result'], (string) $response->getContent());
        $this->assertSame('Pengguna berhasil didaftarkan!', $response->getData(true)['msg']);

        $created = User::query()->where('username', $newUsername)->first();
        $this->assertNotNull($created);
        $this->assertSame('Member', $created->level);
        $this->assertSame(1, (int) $created->is_verif);

        $this->assertTrue(
            DB::table('user_refferal')
                ->where('user_id', $sender->id)
                ->where('user_refferal_id', $created->id)
                ->exists(),
            'Staff-created user must be linked to the creator.'
        );

        $this->assertTrue(
            DB::table('log_balance_usage')
                ->where('user_id', $sender->id)
                ->where('category', 'add user')
                ->exists(),
            'Add user must be logged like CI.'
        );

        // Member tidak boleh memakai endpoint staff.
        $member = $this->makeUser('membertry', 'Member', 50000);
        $denied = app(LegacyWriteAjaxController::class)->staffAddUser(
            $this->makeRequest('POST', '/request/Staff/add_user', [
                'email' => 'zzajwdenied@example.test',
                'full_name' => 'ZZ Denied',
                'username' => 'zzajwdenied',
                'password' => 'rahasia123',
                'level' => 'Member',
            ], $member)
        );

        $this->assertFalse($denied->getData(true)['result']);
        $this->assertSame('Anda tidak memiliki akses ke fitur ini.', $denied->getData(true)['msg']);
    }

    public function test_staff_balance_transfer_writes_two_logs(): void
    {
        $sender = $this->makeUser('staffsend', 'Reseller', 50000);
        $receiver = $this->makeUser('staffrecv', 'Member', 1000);

        $response = app(LegacyWriteAjaxController::class)->staffBalanceTransfer(
            $this->makeRequest('POST', '/request/Staff/balance_transfer', [
                'username' => $receiver->username,
                'amount' => 10000,
            ], $sender)
        );

        $this->assertTrue($response->getData(true)['result'], (string) $response->getContent());
        $this->assertSame('Transfer saldo berhasil!', $response->getData(true)['msg']);

        $this->assertSame(40000.0, (float) DB::table('user')->where('id', $sender->id)->value('balance'));
        $this->assertSame(11000.0, (float) DB::table('user')->where('id', $receiver->id)->value('balance'));

        $logs = DB::table('log_balance_usage')
            ->whereIn('user_id', [$sender->id, $receiver->id])
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $logs, 'Transfer must write exactly two balance logs.');
        $senderLog = $logs->firstWhere('user_id', $sender->id);
        $receiverLog = $logs->firstWhere('user_id', $receiver->id);
        $this->assertSame('minus', $senderLog->type);
        $this->assertSame('balance transfer', $senderLog->category);
        $this->assertSame('plus', $receiverLog->type);
        $this->assertSame('deposit', $receiverLog->category);

        $this->assertTrue(
            DB::table('deposit')->where('user_id', $receiver->id)->where('status', 'Success')->exists(),
            'Recipient deposit row must be recorded.'
        );

        // Transfer melebihi saldo ditolak tanpa log tambahan.
        $rejected = app(LegacyWriteAjaxController::class)->staffBalanceTransfer(
            $this->makeRequest('POST', '/request/Staff/balance_transfer', [
                'username' => $receiver->username,
                'amount' => 999999,
            ], $sender)
        );

        $this->assertFalse($rejected->getData(true)['result']);
        $this->assertSame('Sisa saldo Anda tidak cukup untuk melakukan transfer saldo', $rejected->getData(true)['msg']);
        $this->assertSame(2, DB::table('log_balance_usage')
            ->whereIn('user_id', [$sender->id, $receiver->id])
            ->count());
    }

    public function test_ticket_new_and_reply_create_rows(): void
    {
        $user = $this->makeUser('ticket', 'Member', 0);
        $controller = app(LegacyWriteAjaxController::class);

        $created = $controller->ticketNew($this->makeRequest('POST', '/request/Ticket/new', [
            'type' => 'order',
            'subject' => 'ZZ Ajax Ticket',
            'msg' => 'Pesan tiket pertama',
        ], $user));

        $this->assertTrue($created->getData(true)['result'], (string) $created->getContent());
        $this->assertSame('Tiket berhasil dikirim!', $created->getData(true)['msg']);

        $ticket = DB::table('ticket')->where('user_id', $user->id)->first();
        $this->assertNotNull($ticket);
        $this->assertSame('Waiting', $ticket->status);
        $this->assertSame('order', $ticket->type);
        $this->assertSame(1, (int) $ticket->is_read_user);

        $this->assertSame(1, DB::table('ticket_reply')->where('ticket_id', $ticket->id)->count());

        $replied = $controller->ticketReply($this->makeRequest('POST', '/request/Ticket/reply', [
            'id' => $ticket->id,
            'msg' => 'Balasan tiket pertama',
        ], $user));

        $this->assertTrue($replied->getData(true)['result'], (string) $replied->getContent());
        $this->assertSame('Balasan berhasil dikirim!', $replied->getData(true)['msg']);

        $this->assertSame(2, DB::table('ticket_reply')->where('ticket_id', $ticket->id)->count());
        $updated = DB::table('ticket')->where('id', $ticket->id)->first();
        $this->assertSame('User Reply', $updated->status);
        $this->assertSame(0, (int) $updated->is_read_admin);

        // Tiket milik user lain tidak bisa dibalas.
        $other = $this->makeUser('ticket2', 'Member', 0);
        $foreign = $controller->ticketReply($this->makeRequest('POST', '/request/Ticket/reply', [
            'id' => $ticket->id,
            'msg' => 'Percobaan balas tiket orang lain',
        ], $other));

        $this->assertFalse($foreign->getData(true)['result']);
        $this->assertSame('Tiket tidak tersedia', $foreign->getData(true)['msg']);
        $this->assertSame(2, DB::table('ticket_reply')->where('ticket_id', $ticket->id)->count());
    }

    private function captureResetToken(User $user): string
    {
        $notification = Notification::sent($user, ResetPasswordMail::class)->last();

        $this->assertInstanceOf(ResetPasswordMail::class, $notification, 'ResetPasswordMail notification must be sent.');
        $this->assertNotSame('', (string) $notification->token, 'Reset token must not be empty.');

        return (string) $notification->token;
    }

    private function makeRequest(string $method, string $uri, array $parameters = [], ?User $user = null): Request
    {
        $request = Request::create($uri, $method, $parameters);

        $session = $this->app['session.store'];

        if (! $session->isStarted()) {
            $session->start();
        }

        $request->setLaravelSession($session);

        $this->app->instance('request', $request);

        // User resolver harus dipasang SETELAH instance('request'):
        // rebinding 'request' di container mengatur ulang resolver
        // ke guard auth default (null bila belum login).
        if ($user) {
            $request->setUserResolver(fn (): User => $user);
        }

        return $request;
    }

    private function placeableService(): ?object
    {
        return DB::table('service')
            ->where('status', 1)
            ->where('type', 'Default')
            ->where('price', '>', 0)
            ->where('min', '>', 0)
            ->whereColumn('max', '>=', 'min')
            ->whereIn('api_id', function ($query) {
                $query->select('api.id')
                    ->from('api')
                    ->join('api_order', 'api_order.api_id', '=', 'api.id')
                    ->where('api.is_manual', 0)
                    ->whereNotNull('api_order.end_point')
                    ->where('api_order.end_point', '<>', '');
            })
            ->orderBy('id')
            ->first();
    }

    private function activeNonDirectMethod(): ?object
    {
        return DB::table('deposit_method')
            ->where('status', 1)
            ->orderBy('id')
            ->get()
            ->first(function ($method) {
                return strtolower(trim((string) ($method->type ?? ''))) !== 'direct';
            });
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeUser(string $suffix, string $level, float $balance, array $overrides = []): User
    {
        $username = self::USERNAME_PREFIX.$suffix;
        $now = now()->toDateTimeString();

        $attributes = array_merge([
            'username' => $username,
            'password' => Hash::make('rahasia123'),
            'full_name' => 'ZZ Ajax '.$suffix,
            'email' => $username.'@example.test',
            'balance' => $balance,
            'level' => $level,
            'status' => 1,
            'api_key' => Str::random(40),
            'verification_key' => Str::random(40),
            'whatsapp_number' => null,
            'pin' => 0,
            'is_verif' => 1,
            'is_read_popup' => 0,
            'whitelist_ip' => '',
            'mode' => 'false',
            'layout' => 'preset-10',
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);

        $id = DB::table('user')->insertGetId($attributes);
        $this->createdUserIds[] = $id;

        return User::query()->findOrFail($id);
    }

    private function cleanupDisposableData(): void
    {
        $rows = DB::table('user')
            ->where('username', 'like', self::USERNAME_PREFIX.'%')
            ->get(['id', 'email']);

        if ($rows->isEmpty()) {
            return;
        }

        $ids = $rows->pluck('id')->all();
        $emails = $rows->pluck('email')->filter()->all();

        $ticketIds = DB::table('ticket')->whereIn('user_id', $ids)->pluck('id')->all();

        if ($ticketIds !== []) {
            DB::table('ticket_reply')->whereIn('ticket_id', $ticketIds)->delete();
        }

        DB::table('ticket')->whereIn('user_id', $ids)->delete();
        DB::table('order_list')->whereIn('user_id', $ids)->delete();
        DB::table('deposit')->whereIn('user_id', $ids)->delete();
        DB::table('log_balance_usage')->whereIn('user_id', $ids)->delete();
        DB::table('log_login_user')->whereIn('user_id', $ids)->delete();
        DB::table('log_register_user')->whereIn('user_id', $ids)->delete();
        DB::table('cookie')->whereIn('user_id', $ids)->delete();
        DB::table('user_refferal')->whereIn('user_id', $ids)->delete();
        DB::table('user_refferal')->whereIn('user_refferal_id', $ids)->delete();

        if ($emails !== []) {
            DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
        }

        DB::table('user')->whereIn('id', $ids)->delete();
    }
}
