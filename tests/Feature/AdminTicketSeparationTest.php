<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Uji pemisahan endpoint detail tiket admin (show) dari balasan/chat
 * (showReply) dan dukungan updateStatus via JSON untuk dropdown tabel.
 *
 * WAJIB DB_DATABASE=fp_test_dev. Semua perubahan data di-rollback lewat
 * DatabaseTransactions (tabel InnoDB); tidak memakai RefreshDatabase/migrate.
 */
class AdminTicketSeparationTest extends TestCase
{
    use DatabaseTransactions;

    private Admin $admin;

    private int $userId;

    private int $ticketId;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('DB_DATABASE') !== 'fp_test_dev') {
            $this->markTestSkipped('AdminTicketSeparationTest requires DB_DATABASE=fp_test_dev.');
        }

        $selected = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
        $this->assertSame('fp_test_dev', $selected, 'Selected database must be fp_test_dev.');

        // Halaman Inertia diuji lewat komponen/props; jangan bergantung pada build Vite.
        $this->withoutVite();

        $suffix = Str::lower(Str::random(6));
        $adminUsername = 'zz_ticket_sep_admin_'.$suffix;
        $userUsername = 'zz_ticket_sep_user_'.$suffix;
        $now = now()->toDateTimeString();

        DB::table('admin')->insert([
            'username' => $adminUsername,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Ticket Separation Admin',
            'level' => 'owner',
        ]);

        $this->admin = Admin::query()->where('username', $adminUsername)->firstOrFail();

        $this->userId = (int) DB::table('user')->insertGetId([
            'username' => $userUsername,
            'password' => Hash::make(Str::random(32)),
            'full_name' => 'ZZ Ticket Separation User',
            'email' => $userUsername.'@test.local',
            'balance' => 0.0,
            'level' => 'Member',
            'status' => 1,
            'api_key' => Str::random(32),
            'whitelist_ip' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->ticketId = (int) DB::table('ticket')->insertGetId([
            'user_id' => $this->userId,
            'type' => 'order',
            'subject' => 'ZZ Ticket Separation disposable ticket',
            'status' => 'User Reply',
            'is_read_admin' => 0,
            'is_read_user' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Timestamp sengaja terbalik (user WIB lebih lambat dari admin UTC)
        // untuk membuktikan urutan balasan mengikuti insert id, bukan created_at.
        DB::table('ticket_reply')->insert([
            [
                'ticket_id' => $this->ticketId,
                'sender' => 'user',
                'msg' => 'Pertanyaan user pertama.',
                'created_at' => '2026-01-01 14:17:00',
            ],
            [
                'ticket_id' => $this->ticketId,
                'sender' => 'admin',
                'msg' => 'Balasan admin kedua.',
                'created_at' => '2026-01-01 10:19:00',
            ],
        ]);
    }

    public function test_show_json_returns_ticket_only_and_marks_read_admin(): void
    {
        $this->actingAs($this->admin, 'admin');

        $response = $this->getJson('/admin/ticket/'.$this->ticketId);

        $response->assertOk();

        $data = $response->json();
        $this->assertSame($this->ticketId, $data['ticket']['id'] ?? null);
        $this->assertArrayNotHasKey('replies', $data);
        $this->assertArrayNotHasKey('statuses', $data);
        $this->assertSame(1, (int) DB::table('ticket')->where('id', $this->ticketId)->value('is_read_admin'));
    }

    public function test_show_reply_json_returns_ticket_and_ordered_replies_and_marks_read_admin(): void
    {
        $this->actingAs($this->admin, 'admin');

        $response = $this->getJson('/admin/ticket/'.$this->ticketId.'/reply');

        $response->assertOk();

        $data = $response->json();
        $this->assertSame($this->ticketId, $data['ticket']['id'] ?? null);
        $this->assertArrayNotHasKey('statuses', $data);
        $this->assertIsArray($data['replies'] ?? null);
        $this->assertCount(2, $data['replies']);

        $first = $data['replies'][0];
        $second = $data['replies'][1];

        $this->assertSame('user', $first['sender']);
        $this->assertSame('User', $first['sender_label']);
        $this->assertSame('Pertanyaan user pertama.', $first['message']);
        $this->assertSame('Pertanyaan user pertama.', $first['msg']);
        $this->assertArrayHasKey('created_at', $first);

        $this->assertSame('admin', $second['sender']);
        $this->assertSame('Admin', $second['sender_label']);
        $this->assertSame('Balasan admin kedua.', $second['message']);
        $this->assertSame('Balasan admin kedua.', $second['msg']);

        $this->assertSame(1, (int) DB::table('ticket')->where('id', $this->ticketId)->value('is_read_admin'));
    }

    public function test_detail_and_reply_inertia_pages_render_expected_components(): void
    {
        $this->actingAs($this->admin, 'admin');

        $this->get('/admin/ticket/'.$this->ticketId)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/tickets/Show')
                ->where('ticket.id', $this->ticketId)
                ->missing('replies')
                ->missing('statuses')
            );

        $this->get('/admin/ticket/'.$this->ticketId.'/reply')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/tickets/Reply')
                ->where('ticket.id', $this->ticketId)
                ->has('replies', 2)
                ->where('replies.0.sender_label', 'User')
                ->where('replies.0.message', 'Pertanyaan user pertama.')
                ->where('replies.1.sender_label', 'Admin')
                ->where('replies.1.message', 'Balasan admin kedua.')
            );
    }

    public function test_show_and_show_reply_json_return_404_for_missing_ticket(): void
    {
        $this->actingAs($this->admin, 'admin');

        $missingId = (int) DB::table('ticket')->max('id') + 1000000;

        $this->getJson('/admin/ticket/'.$missingId)->assertNotFound();
        $this->getJson('/admin/ticket/'.$missingId.'/reply')->assertNotFound();
    }

    public function test_update_status_json_updates_ticket_and_returns_json_payload(): void
    {
        $this->actingAs($this->admin, 'admin');

        $oldUpdatedAt = '2020-01-01 00:00:00';
        DB::table('ticket')->where('id', $this->ticketId)->update([
            'status' => 'Waiting',
            'updated_at' => $oldUpdatedAt,
        ]);

        $response = $this->postJson('/admin/ticket/'.$this->ticketId.'/status', [
            'status' => 'Responded',
        ]);

        $response->assertOk()->assertJson([
            'status' => true,
            'message' => 'Data #'.$this->ticketId.' berhasil diubah.',
        ]);

        $data = $response->json();
        $this->assertSame($this->ticketId, $data['ticket']['id'] ?? null);
        $this->assertSame('Responded', $data['ticket']['status'] ?? null);
        $this->assertArrayHasKey('updated_at', $data['ticket']);
        $this->assertNotSame($oldUpdatedAt, (string) $data['ticket']['updated_at']);

        $row = DB::table('ticket')->where('id', $this->ticketId)->first();
        $this->assertSame('Responded', (string) $row->status);
        $this->assertNotSame($oldUpdatedAt, (string) $row->updated_at);
    }

    public function test_update_status_json_rejects_invalid_status_with_422_and_leaves_ticket_unchanged(): void
    {
        $this->actingAs($this->admin, 'admin');

        DB::table('ticket')->where('id', $this->ticketId)->update(['status' => 'Waiting']);

        $this->postJson('/admin/ticket/'.$this->ticketId.'/status', [
            'status' => 'Bogus',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status' => 'Status tidak valid.']);

        $this->assertSame('Waiting', (string) DB::table('ticket')->where('id', $this->ticketId)->value('status'));
    }

    public function test_update_status_non_json_keeps_redirect_and_flash(): void
    {
        $this->actingAs($this->admin, 'admin');

        $response = $this->post('/admin/ticket/'.$this->ticketId.'/status', [
            'status' => 'Closed',
        ]);

        $response->assertRedirect('/admin/ticket/'.$this->ticketId);
        $response->assertSessionHas('responseSuccess', 'Data #'.$this->ticketId.' berhasil diubah.');

        $this->assertSame('Closed', (string) DB::table('ticket')->where('id', $this->ticketId)->value('status'));
    }

    public function test_bulk_delete_json_deletes_selected_tickets_and_replies(): void
    {
        $this->actingAs($this->admin, 'admin');

        $now = now()->toDateTimeString();

        $extraId = (int) DB::table('ticket')->insertGetId([
            'user_id' => $this->userId,
            'type' => 'order',
            'subject' => 'ZZ Ticket Separation bulk extra ticket',
            'status' => 'Waiting',
            'is_read_admin' => 0,
            'is_read_user' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('ticket_reply')->insert([
            'ticket_id' => $extraId,
            'sender' => 'user',
            'msg' => 'Balasan untuk tiket tambahan.',
            'created_at' => $now,
        ]);

        $untouchedId = (int) DB::table('ticket')->insertGetId([
            'user_id' => $this->userId,
            'type' => 'deposit',
            'subject' => 'ZZ Ticket Separation untouched ticket',
            'status' => 'Waiting',
            'is_read_admin' => 0,
            'is_read_user' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('ticket_reply')->insert([
            'ticket_id' => $untouchedId,
            'sender' => 'user',
            'msg' => 'Balasan untuk tiket yang tidak dipilih.',
            'created_at' => $now,
        ]);

        $response = $this->postJson('/admin/ticket/bulk-delete', [
            'ids' => [$this->ticketId, $extraId],
        ]);

        $response->assertOk()->assertJson([
            'status' => true,
            'message' => '2 tiket berhasil dihapus.',
        ]);

        $this->assertSame(0, DB::table('ticket')->whereIn('id', [$this->ticketId, $extraId])->count());
        $this->assertSame(0, DB::table('ticket_reply')->whereIn('ticket_id', [$this->ticketId, $extraId])->count());
        $this->assertSame(1, DB::table('ticket')->where('id', $untouchedId)->count());
        $this->assertSame(1, DB::table('ticket_reply')->where('ticket_id', $untouchedId)->count());
    }

    public function test_bulk_delete_validation_rejects_empty_and_non_integer_ids(): void
    {
        $this->actingAs($this->admin, 'admin');

        $this->postJson('/admin/ticket/bulk-delete', ['ids' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ids' => 'Pilih minimal satu tiket.']);

        $this->postJson('/admin/ticket/bulk-delete', ['ids' => ['abc']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ids.0']);

        $this->postJson('/admin/ticket/bulk-delete', ['ids' => 'not-an-array'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ids']);

        $this->assertSame(1, DB::table('ticket')->where('id', $this->ticketId)->count());
        $this->assertSame(2, DB::table('ticket_reply')->where('ticket_id', $this->ticketId)->count());
    }

    public function test_bulk_delete_non_json_redirects_back_with_flash(): void
    {
        $this->actingAs($this->admin, 'admin');

        $response = $this->from('/admin/ticket')->post('/admin/ticket/bulk-delete', [
            'ids' => [$this->ticketId],
        ]);

        $response->assertRedirect('/admin/ticket');
        $response->assertSessionHas('responseSuccess', '1 tiket berhasil dihapus.');

        $this->assertSame(0, DB::table('ticket')->where('id', $this->ticketId)->count());
        $this->assertSame(0, DB::table('ticket_reply')->where('ticket_id', $this->ticketId)->count());
    }
}
