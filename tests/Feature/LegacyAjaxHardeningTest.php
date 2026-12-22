<?php

namespace Tests\Feature;

use App\Http\Controllers\Ajax\LegacyServiceAjaxController;
use App\Http\Controllers\Ajax\LegacyWriteAjaxController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Uji hardening endpoint AJAX legacy:
 *  - R8: escape HTML name/description/type layanan pada LegacyServiceAjaxController.
 *  - R9: ticketReply menolak tiket Closed/Close (case-insensitive) dan
 *        membatasi panjang pesan tanpa membuat baris ticket_reply.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Seluruh data disposable berawalan "zzajh"
 * dibuat di dalam test dan dibersihkan di setUp + tearDown.
 */
class LegacyAjaxHardeningTest extends TestCase
{
    private const PREFIX = 'zzajh';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('Legacy AJAX hardening tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach ([
            'service', 'service_category', 'service_stats_cache',
            'ticket', 'ticket_reply', 'user',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('Legacy AJAX hardening tests require the fp_test_dev '.$table.' table.');
            }
        }

        $this->cleanupDisposableData();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDisposableData();
        } catch (\Throwable) {
            // Cleanup best-effort; jangan tutupi hasil test.
        } finally {
            parent::tearDown();
        }
    }

    public function test_service_html_outputs_escape_untrusted_name_description_and_type(): void
    {
        $categoryId = DB::table('service_category')->insertGetId([
            'slug' => self::PREFIX.'-cat-'.Str::lower(Str::random(6)),
            'name' => self::PREFIX.' Kategori',
        ]);

        $serviceId = DB::table('service')->insertGetId([
            'service_category_id' => $categoryId,
            'api_id' => 0,
            'api_service_id' => 0,
            'name' => self::PREFIX.' <script>alert(1)</script> Layanan',
            'description' => "Baris satu <script>alert(2)</script>\nBaris dua <img src=x onerror=alert(3)> & aman",
            'price' => 10000,
            'profit' => 0,
            'custom_profit' => 0,
            'min' => 100,
            'max' => 1000,
            'status' => 1,
            'api' => 0,
            'is_refill' => 0,
            'is_cancel' => 0,
            'is_auto_update' => 1,
            'type' => 'Default<script>alert(4)</script>',
            'time' => '1 Jam',
            'updated_at' => now()->toDateTimeString(),
        ]);

        $controller = app(LegacyServiceAjaxController::class);

        // CI Service::search
        $search = $controller->search($this->makeRequest('POST', ['id' => $serviceId], guest: true));
        $this->assertSame(200, $search->getStatusCode());
        $searchHtml = (string) $search->getData(true)['msg']['description'];
        $this->assertStringNotContainsString('<script', $searchHtml);
        $this->assertStringNotContainsString('<img', $searchHtml);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $searchHtml);
        $this->assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $searchHtml);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(3)&gt;', $searchHtml);
        $this->assertStringContainsString('Baris dua', $searchHtml);
        $this->assertStringContainsString('Harga : Rp. 10.000', $searchHtml);

        // CI Service::detail
        $detail = $controller->detail($this->makeRequest('POST', ['service' => $serviceId], guest: true));
        $this->assertSame(200, $detail->getStatusCode());
        $detailHtml = (string) $detail->getData(true)['msg']['description'];
        $this->assertStringNotContainsString('<script', $detailHtml);
        $this->assertStringNotContainsString('<img', $detailHtml);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $detailHtml);
        $this->assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $detailHtml);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(3)&gt;', $detailHtml);
        $this->assertStringContainsString('Deskripsi :', $detailHtml);
        $this->assertStringContainsString('Baris dua', $detailHtml);

        // CI Service::service_description
        $description = $controller->serviceDescription($this->makeRequest('GET', ['id' => $serviceId], guest: true));
        $this->assertSame(200, $description->getStatusCode());
        $descriptionData = $description->getData(true);

        foreach ([
            'html' => (string) $descriptionData['html'],
            'msg.description' => (string) $descriptionData['msg']['description'],
        ] as $label => $output) {
            $this->assertStringNotContainsString('<script', $output, $label.' must not contain raw script tags.');
            $this->assertStringNotContainsString('<img', $output, $label.' must not contain raw img tags.');
            $this->assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $output, $label.' must escape service description.');
            $this->assertStringContainsString('&lt;img src=x onerror=alert(3)&gt;', $output, $label.' must escape img payload.');
            $this->assertStringContainsString('Baris dua', $output, $label.' must keep normal description text.');
        }

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', (string) $descriptionData['html']);
        $this->assertStringContainsString('Default&lt;script&gt;alert(4)&lt;/script&gt;', (string) $descriptionData['html']);
        $this->assertStringContainsString('Statistik Pesanan', (string) $descriptionData['html']);
    }

    public function test_ticket_reply_rejects_closed_tickets_and_oversized_messages_without_creating_replies(): void
    {
        $user = $this->makeUser('closed');
        $controller = app(LegacyWriteAjaxController::class);

        $closedId = $this->makeTicket($user, 'Closed');
        $closeId = $this->makeTicket($user, 'cLoSe');
        $openId = $this->makeTicket($user, 'Waiting');

        foreach ([
            [$closedId, 'Closed'],
            [$closeId, 'cLoSe'],
        ] as [$ticketId, $originalStatus]) {
            $response = $controller->ticketReply($this->makeRequest('POST', [
                'id' => $ticketId,
                'msg' => 'Balasan untuk tiket yang sudah ditutup',
            ], $user));

            $this->assertSame(200, $response->getStatusCode());
            $data = $response->getData(true);
            $this->assertFalse($data['result']);
            $this->assertSame('alert', $data['type']);
            $this->assertIsString($data['msg']);
            $this->assertStringContainsString('ditutup', $data['msg']);
            $this->assertSame(0, DB::table('ticket_reply')->where('ticket_id', $ticketId)->count());
            $this->assertSame(
                $originalStatus,
                (string) DB::table('ticket')->where('id', $ticketId)->value('status'),
                'Status tiket tertutup tidak boleh berubah.'
            );
        }

        // Pesan melebihi batas 5000 karakter ditolak sebagai form-validation.
        $oversized = $controller->ticketReply($this->makeRequest('POST', [
            'id' => $openId,
            'msg' => str_repeat('a', 5001),
        ], $user));

        $this->assertSame(200, $oversized->getStatusCode());
        $oversizedData = $oversized->getData(true);
        $this->assertFalse($oversizedData['result']);
        $this->assertSame('form-validation', $oversizedData['type']);
        $this->assertIsArray($oversizedData['msg']);
        $this->assertArrayHasKey('msg', $oversizedData['msg']);
        $this->assertIsString($oversizedData['msg']['msg']);
        $this->assertSame(0, DB::table('ticket_reply')->where('ticket_id', $openId)->count());
        $this->assertSame('Waiting', (string) DB::table('ticket')->where('id', $openId)->value('status'));

        // Pesan kosong juga ditolak validasi min:1/required.
        $empty = $controller->ticketReply($this->makeRequest('POST', [
            'id' => $openId,
            'msg' => '',
        ], $user));

        $emptyData = $empty->getData(true);
        $this->assertFalse($emptyData['result']);
        $this->assertSame('form-validation', $emptyData['type']);
        $this->assertArrayHasKey('msg', $emptyData['msg']);
        $this->assertSame(0, DB::table('ticket_reply')->where('ticket_id', $openId)->count());
    }

    public function test_ticket_reply_succeeds_for_open_ticket_and_still_rejects_foreign_ticket(): void
    {
        $owner = $this->makeUser('owner');
        $other = $this->makeUser('other');
        $controller = app(LegacyWriteAjaxController::class);

        $openId = $this->makeTicket($owner, 'Waiting');

        $success = $controller->ticketReply($this->makeRequest('POST', [
            'id' => $openId,
            'msg' => 'Balasan valid untuk tiket terbuka',
        ], $owner));

        $this->assertSame(200, $success->getStatusCode());
        $successData = $success->getData(true);
        $this->assertTrue($successData['result'], (string) $success->getContent());
        $this->assertSame('alert', $successData['type']);
        $this->assertSame('Balasan berhasil dikirim!', $successData['msg']);
        $this->assertStringContainsString('/ticket/history', (string) $successData['redirect_url']);

        $replies = DB::table('ticket_reply')->where('ticket_id', $openId)->get();
        $this->assertCount(1, $replies);
        $this->assertSame('user', $replies[0]->sender);
        $this->assertSame('Balasan valid untuk tiket terbuka', $replies[0]->msg);

        $ticket = DB::table('ticket')->where('id', $openId)->first();
        $this->assertSame('User Reply', $ticket->status);
        $this->assertSame(0, (int) $ticket->is_read_admin);

        // Tiket milik user lain tetap ditolak tanpa menambah balasan.
        $foreign = $controller->ticketReply($this->makeRequest('POST', [
            'id' => $openId,
            'msg' => 'Percobaan membalas tiket milik orang lain',
        ], $other));

        $foreignData = $foreign->getData(true);
        $this->assertFalse($foreignData['result']);
        $this->assertSame('alert', $foreignData['type']);
        $this->assertSame('Tiket tidak tersedia', $foreignData['msg']);
        $this->assertSame(1, DB::table('ticket_reply')->where('ticket_id', $openId)->count());
        $this->assertSame('User Reply', (string) DB::table('ticket')->where('id', $openId)->value('status'));
    }

    private function makeRequest(string $method, array $parameters = [], ?User $user = null, bool $guest = false): Request
    {
        $request = Request::create('/request/ajax-legacy-hardening', $method, $parameters);

        if (! $guest) {
            $session = $this->app['session.store'];

            if (! $session->isStarted()) {
                $session->start();
            }

            $request->setLaravelSession($session);
            $this->app->instance('request', $request);

            // Resolver dipasang setelah instance('request') agar tidak
            // di-reset oleh rebinding container.
            if ($user) {
                $request->setUserResolver(fn (): User => $user);
            }
        }

        return $request;
    }

    private function makeUser(string $suffix): User
    {
        $username = self::PREFIX.$suffix.Str::lower(Str::random(3));
        $now = now()->toDateTimeString();

        $id = DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make('rahasia123'),
            'full_name' => 'ZZ Hardening '.$suffix,
            'email' => $username.'@example.test',
            'balance' => 0,
            'level' => 'Member',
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
        ]);

        return User::query()->findOrFail($id);
    }

    private function makeTicket(User $user, string $status): int
    {
        $now = now()->toDateTimeString();

        return DB::table('ticket')->insertGetId([
            'user_id' => $user->id,
            'type' => 'order',
            'subject' => self::PREFIX.' Ticket '.$status,
            'status' => $status,
            'is_read_admin' => 0,
            'is_read_user' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function cleanupDisposableData(): void
    {
        $userIds = DB::table('user')
            ->where('username', 'like', self::PREFIX.'%')
            ->pluck('id')
            ->all();

        if ($userIds !== []) {
            $ticketIds = DB::table('ticket')->whereIn('user_id', $userIds)->pluck('id')->all();

            if ($ticketIds !== []) {
                DB::table('ticket_reply')->whereIn('ticket_id', $ticketIds)->delete();
            }

            DB::table('ticket')->whereIn('user_id', $userIds)->delete();
            DB::table('user')->whereIn('id', $userIds)->delete();
        }

        $serviceIds = DB::table('service')
            ->where('name', 'like', self::PREFIX.'%')
            ->pluck('id')
            ->all();

        if ($serviceIds !== []) {
            DB::table('service_stats_cache')->whereIn('service_id', $serviceIds)->delete();
            DB::table('service')->whereIn('id', $serviceIds)->delete();
        }

        DB::table('service_category')->where('name', 'like', self::PREFIX.'%')->delete();
    }
}
