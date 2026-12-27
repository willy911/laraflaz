<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji pemetaan subjek -> tipe tiket pada POST /ticket (user web).
 *
 * Subjek select wajib: 'Pesanan' -> 'order', 'Layanan' -> 'layanan',
 * 'Lainnya' -> 'lainnya'. Subjek teks bebas legacy tetap diterima dan
 * dipetakan ke 'lainnya' agar UserJourneyE2ETest tetap kompatibel.
 *
 * WAJIB DB_DATABASE=fp_test_dev (proses env). Di luar itu test di-skip
 * bersih di setUp dan tidak menulis apa pun ke fp_test. User disposable
 * berprefix `zz_utype_test` dan seluruh barisnya dibersihkan di tearDown.
 */
class UserTicketTypeTest extends TestCase
{
    private const USERNAME_PREFIX = 'zz_utype_test';

    private ?int $userId = null;

    private bool $databaseGuardPassed = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('User ticket type tests require DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        foreach (['user', 'ticket', 'ticket_reply'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped('User ticket type tests require the fp_test_dev ' . $table . ' table.');
            }
        }

        $this->databaseGuardPassed = true;

        // Bersihkan sisa run sebelumnya yang gagal di tengah jalan.
        $this->cleanupTestData();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->databaseGuardPassed) {
                $this->cleanupTestData();
            }
        } finally {
            $this->userId = null;
            $this->databaseGuardPassed = false;
            parent::tearDown();
        }
    }

    public function test_subject_pesanan_maps_to_order_type(): void
    {
        $this->assertTicketStoredForSubject('Pesanan', 'order');
    }

    public function test_subject_layanan_maps_to_layanan_type(): void
    {
        $this->assertTicketStoredForSubject('Layanan', 'layanan');
    }

    public function test_subject_lainnya_maps_to_lainnya_type(): void
    {
        $this->assertTicketStoredForSubject('Lainnya', 'lainnya');
    }

    public function test_legacy_free_text_subject_maps_to_lainnya_type(): void
    {
        $this->assertTicketStoredForSubject('E2E journey ticket', 'lainnya');
    }

    public function test_empty_subject_is_rejected_and_creates_no_ticket(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user, 'web');

        $before = DB::table('ticket')->where('user_id', $user->id)->count();

        $this->from('/ticket/create')
            ->post('/ticket', [
                'subject' => '',
                'message' => 'Pesan dengan subjek kosong.',
            ])
            ->assertRedirect('/ticket/create')
            ->assertSessionHasErrors('subject');

        $this->assertSame(
            $before,
            DB::table('ticket')->where('user_id', $user->id)->count(),
            'Ticket must not be created when subject is empty.'
        );
        $this->assertSame(0, DB::table('ticket_reply')->where('msg', 'Pesan dengan subjek kosong.')->count());
    }

    public function test_detail_orders_replies_by_id_when_timestamps_are_out_of_order(): void
    {
        $this->withoutVite();

        $user = $this->makeUser();
        $this->actingAs($user, 'web');

        $now = now()->toDateTimeString();
        $ticketId = (int) DB::table('ticket')->insertGetId([
            'user_id' => $user->id,
            'type' => 'order',
            'subject' => 'ZZ User Ticket Type ordering test',
            'status' => 'User Reply',
            'is_read_admin' => 0,
            'is_read_user' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Timestamp sengaja terbalik: balasan user lebih lambat (WIB) dari
        // balasan admin (UTC), tetapi urutan insert (id) user < admin.
        DB::table('ticket_reply')->insert([
            [
                'ticket_id' => $ticketId,
                'sender' => 'user',
                'msg' => 'Pertanyaan user pertama.',
                'created_at' => '2026-12-27 14:17:00',
            ],
            [
                'ticket_id' => $ticketId,
                'sender' => 'admin',
                'msg' => 'Balasan admin kedua.',
                'created_at' => '2026-12-27 10:19:00',
            ],
        ]);

        $this->get('/ticket/' . $ticketId)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('user/ticket/detail')
                ->has('replies', 2)
                ->where('replies.0.sender', 'user')
                ->where('replies.1.sender', 'admin')
            );
    }

    private function assertTicketStoredForSubject(string $subject, string $expectedType): void
    {
        $user = $this->makeUser();
        $this->actingAs($user, 'web');

        $message = 'Pesan uji tipe tiket ' . Str::random(8);

        $response = $this->post('/ticket', [
            'subject' => $subject,
            'message' => $message,
        ]);

        $response->assertSessionHas('responseSuccess', 'Tiket berhasil dibuat.');

        $location = (string) $response->headers->get('Location');
        $this->assertMatchesRegularExpression('#/ticket/(\d+)$#', $location);
        preg_match('#/ticket/(\d+)$#', $location, $matches);
        $ticketId = (int) $matches[1];
        $response->assertRedirect('/ticket/' . $ticketId);

        $ticket = DB::table('ticket')->where('id', $ticketId)->first();
        $this->assertNotNull($ticket, 'ticket row must exist after POST /ticket.');
        $this->assertSame((int) $user->id, (int) $ticket->user_id);
        $this->assertSame($subject, (string) $ticket->subject);
        $this->assertSame($expectedType, (string) $ticket->type);
        $this->assertSame('Waiting', (string) $ticket->status);
        $this->assertSame(1, (int) $ticket->is_read_user);
        $this->assertSame(0, (int) $ticket->is_read_admin);

        $this->assertDatabaseHas('ticket_reply', [
            'ticket_id' => $ticketId,
            'sender' => 'user',
            'msg' => $message,
        ]);
    }

    private function makeUser(): User
    {
        $username = self::USERNAME_PREFIX . '_' . Str::lower(Str::random(6));

        $this->userId = (int) DB::table('user')->insertGetId([
            'username' => $username,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ User Ticket Type Test',
            'email' => $username . '@example.test',
            'balance' => 0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whatsapp_number' => '081200000000',
            'pin' => 0,
            'is_verif' => 0,
            'whitelist_ip' => '',
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
            'is_read_popup' => 0,
            'mode' => 'false',
            'layout' => 'preset-10',
        ]);

        return User::query()->whereKey($this->userId)->firstOrFail();
    }

    private function cleanupTestData(): void
    {
        $userIds = DB::table('user')
            ->where('username', 'like', self::USERNAME_PREFIX . '%')
            ->pluck('id');

        if ($this->userId !== null) {
            $userIds = $userIds->push($this->userId)->unique();
        }

        if ($userIds->isEmpty()) {
            return;
        }

        $ticketIds = DB::table('ticket')->whereIn('user_id', $userIds)->pluck('id');

        if ($ticketIds->isNotEmpty()) {
            DB::table('ticket_reply')->whereIn('ticket_id', $ticketIds)->delete();
            DB::table('ticket')->whereIn('id', $ticketIds)->delete();
        }

        DB::table('user')->whereIn('id', $userIds)->delete();
    }
}
