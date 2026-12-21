<?php

namespace Tests\Feature;

use App\Models\DepositMethod;
use App\Models\Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * E2E HTTP perjalanan user utuh melawan clone tulis fp_test_dev:
 * register -> login -> buat order -> buat & balas tiket -> buat deposit
 * -> batalkan deposit -> logout.
 *
 * WAJIB dijalankan dengan DB_DATABASE=fp_test_dev (proses env). Di luar
 * itu test di-skip bersih di setUp dan tidak menulis apa pun. Provider &
 * gateway dipanggil aktif dengan respons HTTP di-fake deterministik via
 * Http::fake() sehingga tidak ada HTTP eksternal sungguhan.
 *
 * User disposable berprefix `zz_e2e_` (username maks. 12 karakter sesuai
 * validasi register) selalu dibersihkan TOTAL di tearDown — termasuk bila
 * journey gagal di tengah — dengan urutan aman FK: log_balance_usage,
 * ticket_reply + ticket, deposit, order_list, password_reset_tokens, user.
 * tearDown lalu mengasert tidak ada sisa baris test (count = 0).
 *
 * Field & redirect dikunci sesuai form React + controller existing:
 *  - register.jsx / UserAuthController@register: email, full_name,
 *    username, whatsapp_number, password, password_confirmation;
 *    redirect /login, TANPA auto-login.
 *  - login.jsx / @login: username, password, remember; redirect '/'.
 *  - order/single.jsx / OrderController@store: service_id, target,
 *    quantity, comments/custom_comments/custom_link/dst.; redirect
 *    /order/history/{id}.
 *  - ticket/new.jsx + detail.jsx / TicketController: subject, message;
 *    reply message; redirect /ticket/{id}.
 *  - deposit/new.jsx / DepositController: method_id, amount,
 *    phone_number; redirect /deposit/{id}/invoice. Cancel: password;
 *    redirect /deposit/history.
 *  - logout: redirect '/'.
 */
class UserJourneyE2ETest extends TestCase
{
    /** Password kuat khusus test (data disposable, bukan kredensial nyata). */
    private const TEST_PASSWORD = 'E2eJourney!2026';

    private const TEST_WHATSAPP = '6281234567890';

    private string $testUsername = '';

    private string $testEmail = '';

    private ?int $testUserId = null;

    private ?int $testTicketId = null;

    private string $gatewayUniqueCode = '';

    private int $fakeSequence = 0;

    private bool $databaseGuardPassed = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('User journey E2E tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'service', 'order_list', 'log_balance_usage', 'ticket', 'ticket_reply', 'deposit', 'deposit_method'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('User journey E2E tests require the fp_test_dev ' . $table . ' table.');
            }
        }

        $this->gatewayUniqueCode = '';
        $this->fakeSequence = 0;

        // Provider/gateway dipanggil aktif: semua respons di-fake deterministik.
        Http::fake(function ($request) {
            $url = (string) $request->url();

            if (str_contains($url, 'flazpay.id')) {
                $this->gatewayUniqueCode = 'zz-dep-'.Str::lower(Str::random(10));

                return Http::response([
                    'status' => true,
                    'data' => ['unique_code' => $this->gatewayUniqueCode],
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

        // Username: 'zz_e2e_' (7) + 5 digit = 12 karakter (maks. register).
        $this->testUsername = 'zz_e2e_' . random_int(10000, 99999);
        $this->testEmail = $this->testUsername . '@example.test';

        $this->databaseGuardPassed = true;

        // Bersihkan sisa run sebelumnya yang gagal di tengah jalan.
        $this->cleanupTestData();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->databaseGuardPassed) {
                $cleanupError = null;

                try {
                    $this->cleanupTestData();
                } catch (\Throwable $e) {
                    $cleanupError = $e;
                }

                $this->assertNoTestRowsRemain();

                if ($cleanupError !== null) {
                    $this->fail('Cleanup data test gagal: ' . $cleanupError->getMessage());
                }
            }
        } finally {
            $this->testUserId = null;
            $this->testTicketId = null;
            $this->gatewayUniqueCode = '';
            $this->fakeSequence = 0;
            $this->databaseGuardPassed = false;
            parent::tearDown();
        }
    }

    public function test_full_user_journey_register_login_order_ticket_deposit_cancel_logout(): void
    {
        // --- 1. Register (field persis register.jsx) ---------------------
        $this->post('/register', [
            'email' => $this->testEmail,
            'full_name' => 'E2E Journey Test',
            'username' => $this->testUsername,
            'whatsapp_number' => self::TEST_WHATSAPP,
            'password' => self::TEST_PASSWORD,
            'password_confirmation' => self::TEST_PASSWORD,
        ])
            ->assertRedirect('/login')
            ->assertSessionHas('responseSuccess', 'Registrasi berhasil! Silahkan login.');

        $this->assertDatabaseHas('user', [
            'username' => $this->testUsername,
            'email' => $this->testEmail,
        ]);

        $this->testUserId = (int) DB::table('user')->where('username', $this->testUsername)->value('id');
        $this->assertGreaterThan(0, $this->testUserId);

        // Register TIDAK auto-login (UserAuthController@register -> /login).
        $this->assertGuest('web');

        // --- 2. Login (field persis login.jsx) ---------------------------
        $this->post('/login', [
            'username' => $this->testUsername,
            'password' => self::TEST_PASSWORD,
            'remember' => true,
        ])
            ->assertRedirect('/')
            ->assertSessionHas('responseSuccess', 'Login berhasil !!.');

        $this->assertAuthenticated('web');
        $this->assertSame($this->testUserId, (int) auth('web')->id());

        // --- 3. Order -----------------------------------------------------
        $this->get('/order')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('user/order/single')
                ->has('services'));

        // Service aktif termurah yang memuat quantity 1000. Dibatasi type
        // 'Default' agar quantity TIDAK ditimpa derivation web khusus
        // (Package = max, Custom Comments, Mentions Custom List di
        // OrderPlacementService) sehingga harga ekspektasi persis.
        // User baru ini tidak punya custom price.
        $service = Service::query()
            ->where('status', 1)
            ->where('type', 'Default')
            ->where('min', '<=', 1000)
            ->where('max', '>=', 1000)
            ->where('price', '>', 0)
            ->whereIn('api_id', function ($query) {
                $query->select('api.id')
                    ->from('api')
                    ->join('api_order', 'api_order.api_id', '=', 'api.id')
                    ->where('api.is_manual', 0)
                    ->whereNotNull('api_order.end_point')
                    ->where('api_order.end_point', '<>', '');
            })
            ->orderBy('price')
            ->orderBy('id')
            ->first();

        $this->assertNotNull($service, 'fp_test_dev must have an active Default service containing quantity 1000.');

        $quantity = 1000;
        $expectedPrice = (int) $service->max === 1
            ? $quantity * (float) $service->price
            : $quantity * ((float) $service->price / 1000);

        // Saldo disposable diisi langsung via DB sebelum order.
        DB::table('user')->where('id', $this->testUserId)->update(['balance' => 1000000]);
        $balanceBefore = (float) DB::table('user')->where('id', $this->testUserId)->value('balance');
        $this->assertSame(1000000.0, $balanceBefore);

        $orderResponse = $this->post('/order', [
            'service_id' => $service->id,
            'target' => 'https://example.test/zz_e2e_journey',
            'quantity' => $quantity,
            'comments' => '',
            'custom_comments' => '',
            'custom_link' => '',
            'usernames' => '',
            'hashtags' => '',
            'hastag' => '',
            'poll' => '',
            'username' => '',
            'mentions_custom_list' => '',
            'comment_replies' => '',
        ]);

        $orderResponse
            ->assertSessionHas('responseSuccess', 'Pesanan berhasil dibuat!');

        $orderId = $this->idFromRedirectLocation($orderResponse->headers->get('Location'), '/order/history/');
        $orderResponse->assertRedirect('/order/history/' . $orderId);

        $order = DB::table('order_list')->where('id', $orderId)->first();
        $this->assertNotNull($order, 'order_list row must exist after POST /order.');
        $this->assertSame($this->testUserId, (int) $order->user_id);
        $this->assertSame((int) $service->id, (int) $order->service_id);
        $this->assertSame(0, (int) $order->is_api, 'Web order must have is_api=0.');
        $this->assertSame($quantity, (int) $order->quantity);
        $this->assertEqualsWithDelta($expectedPrice, (float) $order->price, 0.001);
        $this->assertStringStartsWith('zz-ord-', (string) $order->api_order_id);
        $this->assertSame((int) $service->api_id, (int) $order->api_id);

        $orderEndPoint = DB::table('api_order')->where('api_id', (int) $service->api_id)->value('end_point');
        $this->assertNotEmpty($orderEndPoint);
        Http::assertSent(fn ($request) => $request->url() === $orderEndPoint);

        $balanceAfter = (float) DB::table('user')->where('id', $this->testUserId)->value('balance');
        $this->assertEqualsWithDelta($balanceBefore - $expectedPrice, $balanceAfter, 0.001, 'Balance must decrease by the order price.');

        $log = DB::table('log_balance_usage')
            ->where('user_id', $this->testUserId)
            ->where('category', 'place order')
            ->first();
        $this->assertNotNull($log, 'log_balance_usage place order row must exist.');
        $this->assertEqualsWithDelta($expectedPrice, (float) $log->amount, 0.001);

        // --- 4. Ticket: buat lalu balas -----------------------------------
        $ticketResponse = $this->post('/ticket', [
            'subject' => 'E2E journey ticket',
            'message' => 'Halo, ini pesan tiket E2E disposable.',
        ]);

        $ticketResponse->assertSessionHas('responseSuccess', 'Tiket berhasil dibuat.');
        $this->testTicketId = $this->idFromRedirectLocation($ticketResponse->headers->get('Location'), '/ticket/');
        $ticketResponse->assertRedirect('/ticket/' . $this->testTicketId);

        $ticket = DB::table('ticket')->where('id', $this->testTicketId)->first();
        $this->assertNotNull($ticket, 'ticket row must exist after POST /ticket.');
        $this->assertSame($this->testUserId, (int) $ticket->user_id);
        $this->assertSame('Waiting', $ticket->status);

        $this->assertDatabaseHas('ticket_reply', [
            'ticket_id' => $this->testTicketId,
            'sender' => 'user',
            'msg' => 'Halo, ini pesan tiket E2E disposable.',
        ]);

        $this->post('/ticket/' . $this->testTicketId . '/reply', [
            'message' => 'Balasan E2E disposable dari user.',
        ])
            ->assertRedirect('/ticket/' . $this->testTicketId)
            ->assertSessionHas('responseSuccess', 'Balasan berhasil dikirim.');

        $this->assertDatabaseHas('ticket_reply', [
            'ticket_id' => $this->testTicketId,
            'sender' => 'user',
            'msg' => 'Balasan E2E disposable dari user.',
        ]);
        $this->assertSame(
            'User Reply',
            (string) DB::table('ticket')->where('id', $this->testTicketId)->value('status')
        );

        // --- 5. Deposit: buat lalu batalkan --------------------------------
        $method = DepositMethod::query()
            ->where('status', 1)
            ->where('type', '!=', 'direct')
            ->orderBy('id')
            ->first();

        $this->assertNotNull($method, 'fp_test_dev must have an active non-direct deposit method.');

        $amount = max((float) $method->min_deposit, 10000.0);

        $depositResponse = $this->post('/deposit', [
            'method_id' => $method->id,
            'amount' => $amount,
            'phone_number' => self::TEST_WHATSAPP,
        ]);

        $depositResponse->assertSessionHas('responseSuccess', 'Deposit berhasil dibuat. Silakan selesaikan pembayaran.');

        $depositId = $this->idFromRedirectLocation($depositResponse->headers->get('Location'), '/deposit/');
        $depositResponse->assertRedirect('/deposit/' . $depositId . '/invoice');

        $deposit = DB::table('deposit')->where('id', $depositId)->first();
        $this->assertNotNull($deposit, 'deposit row must exist after POST /deposit.');
        $this->assertSame($this->testUserId, (int) $deposit->user_id);
        $this->assertSame((int) $method->id, (int) $deposit->deposit_method_id);
        $this->assertSame('Pending', $deposit->status);
        $this->assertGreaterThanOrEqual((float) $method->min_deposit, (float) $deposit->amount);
        // Gateway flazpay aktif: reference = unique_code dari respons gateway.
        $this->assertSame('flazpay', trim((string) $deposit->payment_gateway));
        $this->assertNotEmpty($this->gatewayUniqueCode);
        $this->assertStringStartsWith('zz-dep-', (string) $deposit->reference);
        $this->assertSame($this->gatewayUniqueCode, (string) $deposit->reference);

        $gatewayResponse = json_decode((string) $deposit->payment_gateway_response, true);
        $this->assertIsArray($gatewayResponse);
        $this->assertTrue($gatewayResponse['status'] ?? false);

        Http::assertSent(fn ($request) => $request->url() === 'https://flazpay.id/snap/v1/request/create');

        $this->post('/deposit/' . $depositId . '/cancel', [
            'password' => self::TEST_PASSWORD,
        ])
            ->assertRedirect('/deposit/history')
            ->assertSessionHas('responseSuccess', 'Permintaan deposit berhasil dibatalkan.');

        $this->assertSame(
            'Canceled',
            (string) DB::table('deposit')->where('id', $depositId)->value('status')
        );

        // --- 6. Logout ------------------------------------------------------
        $this->post('/logout')
            ->assertRedirect('/')
            ->assertSessionHas('responseSuccess', 'Berhasil keluar! Sampai jumpa lagi...');

        $this->assertGuest('web');
    }

    private function idFromRedirectLocation(?string $location, string $pathPrefix): int
    {
        $this->assertNotNull($location, 'Redirect Location header must be present.');

        $pattern = '#' . preg_quote($pathPrefix, '#') . '(\d+)#';
        $matched = preg_match($pattern, (string) $location, $matches);

        $this->assertSame(1, $matched, 'Redirect Location must contain ' . $pathPrefix . '{id}.');

        return (int) $matches[1];
    }

    /**
     * Cleanup TOTAL berurutan aman FK: log_balance_usage milik user,
     * ticket_reply lalu ticket, deposit, order_list, password_reset_tokens
     * (email test, bila tabel ada), terakhir user. Menyapu juga sisa
     * berprefix zz_e2e_ dari run sebelumnya yang terputus.
     */
    private function cleanupTestData(): void
    {
        $userIds = DB::table('user')
            ->where('username', 'like', 'zz_e2e_%')
            ->when($this->testUsername !== '', fn ($q) => $q->orWhere('username', $this->testUsername))
            ->when($this->testEmail !== '', fn ($q) => $q->orWhere('email', $this->testEmail))
            ->pluck('id');

        if ($this->testUserId !== null) {
            $userIds = $userIds->push($this->testUserId)->unique();
        }

        $emails = $userIds->isNotEmpty()
            ? DB::table('user')->whereIn('id', $userIds)->pluck('email')
            : collect();

        if ($this->testEmail !== '') {
            $emails = $emails->push($this->testEmail)->unique();
        }

        if ($userIds->isNotEmpty()) {
            DB::table('log_balance_usage')->whereIn('user_id', $userIds)->delete();

            $ticketIds = DB::table('ticket')->whereIn('user_id', $userIds)->pluck('id');

            if ($this->testTicketId !== null) {
                $ticketIds = $ticketIds->push($this->testTicketId)->unique();
            }

            if ($ticketIds->isNotEmpty()) {
                DB::table('ticket_reply')->whereIn('ticket_id', $ticketIds)->delete();
            }

            DB::table('ticket')->whereIn('user_id', $userIds)->delete();
            DB::table('deposit')->whereIn('user_id', $userIds)->delete();
            DB::table('order_list')->whereIn('user_id', $userIds)->delete();
        } elseif ($this->testTicketId !== null) {
            DB::table('ticket_reply')->where('ticket_id', $this->testTicketId)->delete();
        }

        if (Schema::hasTable('password_reset_tokens') && $emails->isNotEmpty()) {
            DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
        }

        if ($userIds->isNotEmpty()) {
            DB::table('user')->whereIn('id', $userIds)->delete();
        }
    }

    private function assertNoTestRowsRemain(): void
    {
        $this->assertSame(
            0,
            DB::table('user')->where('username', 'like', 'zz_e2e_%')->count(),
            'Sisa baris user test zz_e2e_ di fp_test_dev harus 0 setelah cleanup.'
        );

        if ($this->testEmail !== '' && Schema::hasTable('password_reset_tokens')) {
            $this->assertSame(
                0,
                DB::table('password_reset_tokens')->where('email', $this->testEmail)->count(),
                'Sisa password_reset_tokens test harus 0 setelah cleanup.'
            );
        }

        if ($this->testUserId !== null) {
            $this->assertSame(0, DB::table('log_balance_usage')->where('user_id', $this->testUserId)->count(), 'Sisa log_balance_usage test harus 0.');
            $this->assertSame(0, DB::table('ticket')->where('user_id', $this->testUserId)->count(), 'Sisa ticket test harus 0.');
            $this->assertSame(0, DB::table('deposit')->where('user_id', $this->testUserId)->count(), 'Sisa deposit test harus 0.');
            $this->assertSame(0, DB::table('order_list')->where('user_id', $this->testUserId)->count(), 'Sisa order_list test harus 0.');
        }

        if ($this->testTicketId !== null) {
            $this->assertSame(0, DB::table('ticket_reply')->where('ticket_id', $this->testTicketId)->count(), 'Sisa ticket_reply test harus 0.');
        }
    }
}
